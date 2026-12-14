<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/db.php';

$page = $_GET['page'] ?? 'home';
$allowedPages = ['home', 'services', 'schedule', 'announcements', 'report', 'track', 'health-info', 'faq', 'contact', 'support'];
if (!in_array($page, $allowedPages, true)) {
    $page = 'home';
}

function g_escape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['guest_csrf'])) {
    $_SESSION['guest_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['guest_csrf'];

// Connect using PostgreSQL 'guest' role
try {
    $pdo = pg_db('guest');
} catch (Throwable $e) {
    error_log('Guest DB error: ' . $e->getMessage());
    $pdo = null;
}

$flashSuccess = $_SESSION['guest_flash_success'] ?? '';
$flashError   = $_SESSION['guest_flash_error'] ?? '';
unset($_SESSION['guest_flash_success'], $_SESSION['guest_flash_error']);

$residentAccount = $_SESSION['guest_resident'] ?? null;
$trackedReports  = [];

/* =========================================================
   HANDLE POST ACTIONS (REPORT SUBMISSION & RESIDENT TRACKING)
========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $pdo instanceof PDO) {
    $token  = (string) ($_POST['csrf_token'] ?? '');
    $action = (string) ($_POST['action'] ?? '');

    if (!hash_equals($csrf, $token)) {
        $_SESSION['guest_flash_error'] = 'Your session expired. Please refresh and try again.';
        header('Location: guest.php?page=' . urlencode($page));
        exit;
    }

    // 1. Resident PIN Login / Registration (for Track & Report)
    if ($action === 'resident_auth') {
        $mode     = (string) ($_POST['auth_mode'] ?? 'login');
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $purok    = trim((string) ($_POST['purok'] ?? ''));
        $pin      = trim((string) ($_POST['pin'] ?? ''));

        if ($fullName === '' || !preg_match('/^\d{4,6}$/', $pin)) {
            $_SESSION['guest_flash_error'] = 'Enter your full name and a 4 to 6 digit numeric PIN.';
            header('Location: guest.php?page=track');
            exit;
        }

        try {
            if ($mode === 'register') {
                if (!in_array($purok, ['Purok 1', 'Purok 2', 'Purok 3'], true)) {
                    $_SESSION['guest_flash_error'] = 'Please select your Purok (Purok 1–3).';
                    header('Location: guest.php?page=track');
                    exit;
                }
                $pinHash = password_hash($pin, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("
                    SELECT * FROM public.register_guest_resident(
                        CAST(? AS VARCHAR),
                        CAST(? AS VARCHAR),
                        CAST(? AS VARCHAR)
                    )
                ");
                $stmt->execute([$fullName, $purok, $pinHash]);
                $res = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($res && !empty($res['id'])) {
                    $_SESSION['guest_resident'] = [
                        'id'        => (int) $res['id'],
                        'full_name' => (string) $res['full_name'],
                        'purok'     => (string) $res['purok'],
                    ];
                    $_SESSION['guest_flash_success'] = 'Resident tracking profile created. You can now submit and track your reports.';
                } else {
                    $_SESSION['guest_flash_error'] = 'A resident profile with that name already exists. Please sign in with your PIN.';
                }
            } else {
                $stmt = $pdo->prepare("SELECT * FROM public.get_guest_resident(CAST(? AS VARCHAR))");
                $stmt->execute([$fullName]);
                $res = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($res && !empty($res['pin_hash']) && password_verify($pin, (string) $res['pin_hash'])) {
                    $_SESSION['guest_resident'] = [
                        'id'        => (int) $res['id'],
                        'full_name' => (string) $res['full_name'],
                        'purok'     => (string) $res['purok'],
                    ];
                    $_SESSION['guest_flash_success'] = 'Signed in to your resident tracking profile.';
                } else {
                    $_SESSION['guest_flash_error'] = 'No matching resident profile or incorrect PIN.';
                }
            }
        } catch (Throwable $e) {
            error_log('Guest resident auth error: ' . $e->getMessage());
            $_SESSION['guest_flash_error'] = 'Unable to verify resident profile right now.';
        }

        header('Location: guest.php?page=track');
        exit;
    }

    // 2. Resident Sign-out
    if ($action === 'resident_logout') {
        unset($_SESSION['guest_resident']);
        $_SESSION['guest_flash_success'] = 'Signed out from resident tracking.';
        header('Location: guest.php?page=track');
        exit;
    }

    // 3. Submit Community Health / Environmental Concern
    if ($action === 'submit_report') {
        if (!empty($_POST['website_url'])) {
            header('Location: guest.php?page=report&submitted=1');
            exit;
        }

        $now = time();
        $_SESSION['guest_report_times'] = array_filter(
            $_SESSION['guest_report_times'] ?? [],
            static fn ($t) => ($now - (int) $t) < 600
        );
        if (count($_SESSION['guest_report_times']) >= 5) {
            $_SESSION['guest_flash_error'] = 'Too many reports submitted recently. Please wait a few minutes before submitting again.';
            header('Location: guest.php?page=report');
            exit;
        }

        $reportType  = trim((string) ($_POST['report_type'] ?? ''));
        $area        = trim((string) ($_POST['area'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $residentId  = isset($_SESSION['guest_resident']['id']) ? (int) $_SESSION['guest_resident']['id'] : null;

        $validTypes = ['Fever', 'Cough', 'Flu-like symptoms', 'Diarrhea', 'Skin concern', 'Environmental concern', 'Other'];
        $validAreas = ['Purok 1', 'Purok 2', 'Purok 3'];

        if (!in_array($reportType, $validTypes, true) || !in_array($area, $validAreas, true) || mb_strlen($description) < 10) {
            $_SESSION['guest_flash_error'] = 'Please select a valid category, Purok, and provide a clear description (at least 10 characters).';
            header('Location: guest.php?page=report');
            exit;
        }

        try {
            $stmt = $pdo->prepare("
                CALL public.sp_submit_guest_report(
                    CAST(? AS VARCHAR),
                    CAST(? AS VARCHAR),
                    CAST(? AS TEXT),
                    CAST(? AS INTEGER)
                )
            ");
            $stmt->execute([$reportType, $area, $description, $residentId]);

            $_SESSION['guest_report_times'][] = $now;
            $_SESSION['guest_flash_success'] = 'Thank you! Your concern has been submitted to Barangay San Francisco Health Center for review.';
            header('Location: guest.php?page=report');
            exit;
        } catch (Throwable $e) {
            error_log('Guest submit report error: ' . $e->getMessage());
            $_SESSION['guest_flash_error'] = 'Unable to submit report right now. Please try again later.';
            header('Location: guest.php?page=report');
            exit;
        }
    }
}

/* =========================================================
   FETCH PUBLIC DATA FOR PAGES
========================================================= */
$services = [];
$announcements = [];

if ($pdo instanceof PDO) {
    try {
        $services = $pdo->query("SELECT * FROM public.get_public_health_services() ORDER BY service_name")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('Guest services fetch error: ' . $e->getMessage());
    }

    try {
        $announcements = $pdo->query("SELECT * FROM public.get_published_announcements() ORDER BY publish_date DESC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('Guest announcements fetch error: ' . $e->getMessage());
    }

    if ($page === 'track' && !empty($residentAccount['id'])) {
        try {
            $stmt = $pdo->prepare("SELECT * FROM public.get_resident_reports(CAST(? AS INTEGER))");
            $stmt->execute([(int) $residentAccount['id']]);
            $trackedReports = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('Guest track reports error: ' . $e->getMessage());
        }
    }
}

$pageTitles = [
    'home'          => 'Home',
    'services'      => 'Health Services',
    'schedule'      => 'Health Schedule',
    'announcements' => 'Announcements',
    'report'        => 'Report a Concern',
    'track'         => 'Track Reports',
    'health-info'   => 'Health Information',
    'faq'           => 'FAQs',
    'contact'       => 'Contact & Location',
    'support'       => 'Resident Support',
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#1e4736">
    <title><?= g_escape($pageTitles[$page] ?? 'Resident Portal') ?> | AGAPBAYAN</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <style>
        :root {
            --green: #1e4d3b;
            --green-mid: #4e7d63;
            --green-dark: #153b2c;
            --green-soft: #e6efe6;
            --green-tint: #eef4ee;
            --gold-line: #d6c39c;
            --gold-text: #8c6d3f;
            --cream-bg: #f6f4ef;
            --paper: #ffffff;
            --ink: #22302a;
            --muted: #65746d;
            --line: #e4e1d8;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: "DM Sans", Arial, sans-serif;
            background: var(--cream-bg);
            color: var(--ink);
            line-height: 1.6;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        a { color: inherit; text-decoration: none; }
        button, input, select, textarea { font: inherit; }

        /* Top Dark Utility Strip */
        .g-topbar {
            background: var(--green-dark);
            color: #d6e2dc;
            font-size: 12px;
            padding: 7px 20px;
        }
        .g-topbar-inner {
            max-width: 1140px;
            margin: 0 auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }
        .g-topbar span {
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .g-topbar i { color: #d6b67c; }

        /* Main White Navigation Bar */
        .g-header {
            background: #f9f8f4;
            border-bottom: 1.5px solid var(--gold-line);
            position: sticky;
            top: 0;
            z-index: 50;
        }
        .g-nav-wrap {
            max-width: 1140px;
            margin: 0 auto;
            padding: 14px 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            flex-wrap: wrap;
        }
        .g-brand {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .g-brand-mark {
            width: 42px;
            height: 42px;
            border-radius: 12px;
            display: grid;
            place-items: center;
            background: var(--green);
            color: #fff;
            font-size: 18px;
        }
        .g-brand-title {
            display: block;
            font: 800 18px/1.1 "Manrope", sans-serif;
            letter-spacing: 0.4px;
            color: var(--green);
        }
        .g-brand-title span {
            font-weight: 500;
            color: #5b7568;
        }
        .g-brand small {
            display: block;
            font-size: 11.5px;
            color: var(--muted);
            margin-top: 2px;
        }

        .g-nav-right {
            display: flex;
            align-items: center;
            gap: 22px;
            flex-wrap: wrap;
        }
        .g-links {
            display: flex;
            align-items: center;
            gap: 22px;
            flex-wrap: wrap;
        }
        .g-link {
            font-size: 13.5px;
            font-weight: 600;
            color: #4f5e57;
            padding: 6px 2px;
            border-bottom: 2px solid transparent;
            transition: color .15s, border-color .15s;
        }
        .g-link:hover { color: var(--green); }
        .g-link.active {
            color: var(--green);
            font-weight: 700;
            border-bottom-color: var(--green);
        }
        .g-exit-btn {
            background: var(--green);
            color: #fff;
            padding: 9px 16px;
            border-radius: 9px;
            font-size: 13px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: background .15s;
        }
        .g-exit-btn:hover { background: var(--green-dark); }

        /* Main Content */
        .g-main {
            max-width: 1140px;
            width: 100%;
            margin: 0 auto;
            padding: 32px 20px 56px;
            flex: 1;
        }

        /* Home Split Hero (Image 1 Layout) */
        .g-home-top {
            display: grid;
            grid-template-columns: 1.55fr 0.85fr;
            gap: 22px;
            margin-bottom: 38px;
            align-items: stretch;
        }
        .g-hero-soft {
            background: var(--green-soft);
            border: 1px solid #d7e4d7;
            border-radius: 18px;
            padding: 40px 38px;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }
        .g-eyebrow {
            display: inline-block;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 1.4px;
            text-transform: uppercase;
            color: var(--gold-text);
            margin-bottom: 10px;
        }
        .g-hero-soft h1 {
            margin: 0 0 14px;
            font: 800 clamp(27px, 3.2vw, 36px)/1.18 "Manrope", sans-serif;
            color: var(--ink);
        }
        .g-hero-soft h1 span {
            color: var(--green-mid);
        }
        .g-hero-soft p {
            margin: 0 0 24px;
            color: #53645c;
            font-size: 14.5px;
            max-width: 470px;
        }

        .g-bulletin-card {
            background: var(--paper);
            border: 1px solid var(--line);
            border-radius: 18px;
            padding: 26px 24px;
            box-shadow: 0 4px 18px rgba(24, 52, 40, 0.04);
            display: flex;
            flex-direction: column;
        }
        .g-bulletin-card h2 {
            margin: 0 0 16px;
            font: 800 18px/1.25 "Manrope", sans-serif;
            color: var(--ink);
            display: flex;
            align-items: center;
            gap: 9px;
        }
        .g-bulletin-card h2 i { color: #b5894c; }
        .g-bulletin-item {
            padding: 10px 0 14px;
            border-bottom: 1px solid #eceae2;
            margin-bottom: 12px;
        }
        .g-bulletin-item small {
            display: block;
            font-size: 11.5px;
            font-weight: 700;
            color: var(--gold-text);
            margin-bottom: 3px;
        }
        .g-bulletin-item strong {
            display: block;
            font-size: 14px;
            color: var(--ink);
        }
        .g-bulletin-link {
            margin-top: auto;
            padding-top: 12px;
            font-size: 13px;
            font-weight: 700;
            color: var(--green);
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .g-bulletin-link:hover { text-decoration: underline; }

        /* Buttons */
        .g-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 11px 18px;
            border-radius: 9px;
            font-weight: 700;
            font-size: 13.5px;
            border: 0;
            cursor: pointer;
            width: fit-content;
            transition: background .15s, transform .1s;
        }
        .g-btn-primary { background: var(--green); color: #fff; }
        .g-btn-primary:hover { background: var(--green-dark); }
        .g-btn-secondary { background: #fff; color: var(--green); border: 1px solid var(--line); }
        .g-btn-secondary:hover { background: #f3f2ed; }

        /* Resident Resources 4-Column Row (Image 1 Layout) */
        .g-resources-head { margin-bottom: 18px; }
        .g-resources-head h2 {
            margin: 0 0 4px;
            font: 800 23px/1.2 "Manrope", sans-serif;
            color: var(--ink);
        }
        .g-resources-head p {
            margin: 0;
            color: var(--muted);
            font-size: 13.5px;
        }
        .g-grid-4 {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 18px;
        }
        .g-resource-card {
            background: var(--paper);
            border: 1px solid var(--line);
            border-radius: 16px;
            padding: 22px 20px;
            box-shadow: 0 3px 14px rgba(24, 52, 40, 0.03);
            display: flex;
            flex-direction: column;
            gap: 10px;
            transition: transform .15s, box-shadow .15s, border-color .15s;
        }
        .g-resource-card:hover {
            transform: translateY(-2px);
            border-color: #c5d5c6;
            box-shadow: 0 8px 22px rgba(24, 52, 40, 0.07);
        }
        .g-resource-card h3 {
            margin: 4px 0 0;
            font: 700 16.5px/1.3 "Manrope", sans-serif;
            color: var(--ink);
        }
        .g-resource-card p {
            margin: 0;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.5;
        }
        .g-explore-link {
            margin-top: auto;
            padding-top: 10px;
            font-size: 13px;
            font-weight: 700;
            color: var(--green);
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        /* Shared Section & Card Styles for Sub-pages */
        .g-section-head {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
            margin-bottom: 20px;
        }
        .g-section-head h2 {
            margin: 0;
            font: 800 24px/1.2 "Manrope", sans-serif;
            color: var(--ink);
        }
        .g-section-head p {
            margin: 4px 0 0;
            color: var(--muted);
            font-size: 14px;
        }
        .g-grid-3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 18px; }
        .g-grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; }
        .g-card {
            background: var(--paper);
            border: 1px solid var(--line);
            border-radius: 16px;
            padding: 22px;
            display: flex;
            flex-direction: column;
            gap: 10px;
            box-shadow: 0 3px 14px rgba(24, 52, 40, 0.03);
        }
        .g-card h3 { margin: 0; font: 700 17px/1.3 "Manrope", sans-serif; color: var(--ink); }
        .g-card p { margin: 0; color: var(--muted); font-size: 14px; }

        .g-icon-badge {
            width: 42px;
            height: 42px;
            border-radius: 11px;
            display: grid;
            place-items: center;
            background: var(--green-tint);
            color: var(--green);
            font-size: 17px;
        }
        .g-pill {
            display: inline-block;
            width: fit-content;
            padding: 4px 11px;
            border-radius: 99px;
            font-size: 11px;
            font-weight: 700;
            background: var(--green-soft);
            color: var(--green);
        }
        .g-pill.scheduled { background: #f6ebd6; color: #7a571e; }
        .g-pill.pending { background: #fef3c7; color: #92400e; }
        .g-pill.reviewed { background: #e0f2fe; color: #075985; }
        .g-pill.resolved { background: #dcfce7; color: #166534; }
        .g-pill.rejected { background: #fee2e2; color: #991b1b; }

        /* Forms & Alerts */
        .g-alert {
            padding: 13px 16px;
            border-radius: 10px;
            margin-bottom: 18px;
            font-size: 14px;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .g-alert-success { background: #e6f4ea; color: #1e6638; border: 1px solid #b7dfc3; }
        .g-alert-error { background: #fdecea; color: #9c2b23; border: 1px solid #f5c2be; }

        .g-form { display: grid; gap: 15px; }
        .g-field { display: grid; gap: 6px; }
        .g-field label { font-size: 13px; font-weight: 700; color: var(--ink); }
        .g-field input, .g-field select, .g-field textarea {
            width: 100%;
            padding: 11px 13px;
            border: 1px solid #d5d2c8;
            border-radius: 9px;
            background: #fff;
        }
        .g-field input:focus, .g-field select:focus, .g-field textarea:focus {
            outline: none;
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(30, 77, 59, .12);
        }
        .hp-field { position: absolute; left: -9999px; opacity: 0; }

        /* Table */
        .g-table-wrap { overflow-x: auto; background: var(--paper); border: 1px solid var(--line); border-radius: 16px; }
        .g-table { width: 100%; border-collapse: collapse; min-width: 560px; }
        .g-table th, .g-table td { padding: 13px 16px; text-align: left; border-bottom: 1px solid var(--line); font-size: 13px; }
        .g-table th { background: #f8f7f2; font-weight: 700; color: var(--ink); }

        /* Dark Footer (Image 1 Layout) */
        .g-footer {
            background: var(--green-dark);
            color: #e6eee9;
            padding: 20px;
            text-align: center;
            font-size: 12.5px;
        }
        .g-footer strong { display: block; color: #fff; margin-bottom: 3px; }
        .g-footer small { color: #b7c8bf; font-size: 11.5px; }

        @media (max-width: 960px) {
            .g-home-top { grid-template-columns: 1fr; }
            .g-grid-4 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .g-grid-3 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 620px) {
            .g-grid-4, .g-grid-3, .g-grid-2 { grid-template-columns: 1fr; }
            .g-hero-soft { padding: 28px 22px; }
        }
    </style>
</head>
<body>

<div class="g-topbar">
    <div class="g-topbar-inner">
        <span><i class="fa-solid fa-location-dot"></i> Barangay San Francisco, Santo Tomas, Batangas</span>
        <span><i class="fa-solid fa-shield-halved"></i> Guest Access</span>
    </div>
</div>

<header class="g-header">
    <div class="g-nav-wrap">
        <a href="guest.php?page=home" class="g-brand">
            <span class="g-brand-mark"><i class="fa-solid fa-heart-pulse"></i></span>
            <span>
                <span class="g-brand-title">AGAP<span>BAYAN</span></span>
                <small>Community Health Information</small>
            </span>
        </a>

        <div class="g-nav-right">
            <nav class="g-links" aria-label="Resident portal navigation">
                <a href="guest.php?page=home" class="g-link <?= $page === 'home' ? 'active' : '' ?>">Home</a>
                <a href="guest.php?page=services" class="g-link <?= in_array($page, ['services', 'schedule'], true) ? 'active' : '' ?>">Health Services</a>
                <a href="guest.php?page=announcements" class="g-link <?= in_array($page, ['announcements', 'health-info'], true) ? 'active' : '' ?>">Announcements</a>
                <a href="guest.php?page=support" class="g-link <?= in_array($page, ['support', 'faq', 'contact', 'report', 'track'], true) ? 'active' : '' ?>">Support</a>
            </nav>

            <a href="login.php?staff=1" class="g-exit-btn">
                <i class="fa-solid fa-arrow-right-from-bracket"></i>
                <span>Exit Guest</span>
            </a>
        </div>
    </div>
</header>

<main class="g-main">
    <?php if ($flashSuccess !== ''): ?>
        <div class="g-alert g-alert-success" role="status">
            <i class="fa-solid fa-circle-check"></i>
            <span><?= g_escape($flashSuccess) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($flashError !== ''): ?>
        <div class="g-alert g-alert-error" role="alert">
            <i class="fa-solid fa-circle-exclamation"></i>
            <span><?= g_escape($flashError) ?></span>
        </div>
    <?php endif; ?>

    <?php
    /* =========================================================
       PAGE 1: HOME (MATCHES IMAGE 1 LAYOUT)
    ========================================================= */
    if ($page === 'home') {
    ?>
        <section class="g-home-top">
            <div class="g-hero-soft">
                <span class="g-eyebrow">YOUR BARANGAY · YOUR HEALTH</span>
                <h1>Better health begins with a <span>connected community.</span></h1>
                <p>Access local health services, schedules and community updates in one place.</p>
                <a href="guest.php?page=services" class="g-btn g-btn-primary">
                    Explore Health Services <i class="fa-solid fa-arrow-right"></i>
                </a>
            </div>

            <aside class="g-bulletin-card">
                <span class="g-eyebrow">COMMUNITY BULLETIN</span>
                <h2><i class="fa-solid fa-bullhorn"></i> Latest Announcements</h2>

                <?php if (!empty($announcements)): ?>
                    <?php foreach (array_slice($announcements, 0, 2) as $ann): ?>
                        <div class="g-bulletin-item">
                            <small><?= date('M d, Y', strtotime((string) $ann['publish_date'])) ?></small>
                            <strong><?= g_escape($ann['title']) ?></strong>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="g-bulletin-item">
                        <small><?= date('M d, Y') ?></small>
                        <strong>No published announcements yet</strong>
                    </div>
                <?php endif; ?>

                <a href="guest.php?page=announcements" class="g-bulletin-link">
                    View all announcements <i class="fa-solid fa-arrow-right"></i>
                </a>
            </aside>
        </section>

        <div class="g-resources-head">
            <span class="g-eyebrow">RESIDENT RESOURCES</span>
            <h2>How can we help you?</h2>
            <p>Choose a resource to get started.</p>
        </div>

        <section class="g-grid-4">
            <a href="guest.php?page=services" class="g-resource-card">
                <span class="g-icon-badge"><i class="fa-solid fa-stethoscope"></i></span>
                <h3>Health Services</h3>
                <p>Services and schedules</p>
                <span class="g-explore-link">Explore <i class="fa-solid fa-arrow-right"></i></span>
            </a>

            <a href="guest.php?page=announcements" class="g-resource-card">
                <span class="g-icon-badge"><i class="fa-solid fa-bullhorn"></i></span>
                <h3>Announcements</h3>
                <p>Community updates and health information</p>
                <span class="g-explore-link">Explore <i class="fa-solid fa-arrow-right"></i></span>
            </a>

            <a href="guest.php?page=report" class="g-resource-card">
                <span class="g-icon-badge"><i class="fa-solid fa-clipboard-list"></i></span>
                <h3>Report a Concern</h3>
                <p>Submit and track non-emergency concerns</p>
                <span class="g-explore-link">Explore <i class="fa-solid fa-arrow-right"></i></span>
            </a>

            <a href="guest.php?page=support" class="g-resource-card">
                <span class="g-icon-badge"><i class="fa-solid fa-circle-question"></i></span>
                <h3>Resident Support</h3>
                <p>FAQs, contact and location</p>
                <span class="g-explore-link">Explore <i class="fa-solid fa-arrow-right"></i></span>
            </a>
        </section>

    <?php
    /* =========================================================
       PAGE 2: HEALTH SERVICES DIRECTORY & SCHEDULE
    ========================================================= */
    } elseif ($page === 'services') {
    ?>
        <div class="g-section-head">
            <div>
                <span class="g-eyebrow">PUBLIC DIRECTORY</span>
                <h2>Health Services &amp; Schedules</h2>
                <p>Browse primary care, maternal, immunization, and wellness services.</p>
            </div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <a href="guest.php?page=schedule" class="g-btn g-btn-secondary"><i class="fa-regular fa-calendar"></i> Weekly Schedule</a>
                <input type="search" id="guestSvcSearch" placeholder="Search services..." style="padding:9px 12px;border:1px solid var(--line);border-radius:9px;background:#fff;">
                <select id="guestSvcStatus" style="padding:9px 12px;border:1px solid var(--line);border-radius:9px;background:#fff;">
                    <option value="">All statuses</option>
                    <option value="Available">Available</option>
                    <option value="Scheduled">Scheduled</option>
                </select>
            </div>
        </div>

        <div class="g-grid-3" id="guestSvcGrid">
            <?php foreach ($services as $svc): ?>
                <article class="g-card svc-item" data-status="<?= g_escape($svc['status'] ?? 'Available') ?>">
                    <div style="display:flex;justify-content:space-between;align-items:center;">
                        <span class="g-icon-badge"><i class="fa-solid <?= g_escape($svc['icon'] ?: 'fa-heart-pulse') ?>"></i></span>
                        <span class="g-pill <?= ($svc['status'] ?? '') === 'Scheduled' ? 'scheduled' : '' ?>"><?= g_escape($svc['status'] ?? 'Available') ?></span>
                    </div>
                    <h3><?= g_escape($svc['service_name']) ?></h3>
                    <p><?= g_escape($svc['description']) ?></p>
                    <small style="color:var(--green);font-weight:600;margin-top:auto;"><i class="fa-regular fa-clock"></i> <?= g_escape($svc['schedule'] ?: 'Contact health center') ?></small>
                </article>
            <?php endforeach; ?>
            <?php if (empty($services)): ?>
                <div class="g-card"><p>No health services listed yet.</p></div>
            <?php endif; ?>
        </div>

        <script>
        (() => {
            const search = document.getElementById('guestSvcSearch');
            const filter = document.getElementById('guestSvcStatus');
            const run = () => {
                const q = (search?.value || '').toLowerCase();
                const st = filter?.value || '';
                document.querySelectorAll('#guestSvcGrid .svc-item').forEach(card => {
                    const match = card.textContent.toLowerCase().includes(q) && (!st || card.dataset.status === st);
                    card.style.display = match ? '' : 'none';
                });
            };
            search?.addEventListener('input', run);
            filter?.addEventListener('change', run);
        })();
        </script>

    <?php
    /* =========================================================
       PAGE 3: WEEKLY HEALTH SCHEDULE
    ========================================================= */
    } elseif ($page === 'schedule') {
    ?>
        <div class="g-section-head">
            <div>
                <span class="g-eyebrow">CLINIC TIMETABLE</span>
                <h2>Weekly Health Center Schedule</h2>
                <p>Regular consultation and program days at Barangay San Francisco Health Center.</p>
            </div>
            <a href="guest.php?page=services" class="g-btn g-btn-secondary"><i class="fa-solid fa-arrow-left"></i> Back to Health Services</a>
        </div>

        <div class="g-table-wrap">
            <table class="g-table">
                <thead>
                    <tr>
                        <th>Day</th>
                        <th>Program / Service</th>
                        <th>Hours</th>
                        <th>Notes</th>
                    </tr>
                </thead>
                <tbody>
                    <tr><td><b>Monday</b></td><td>General Consultation &amp; Blood Pressure Monitoring</td><td>8:00 AM – 4:00 PM</td><td>Open to all residents</td></tr>
                    <tr><td><b>Tuesday</b></td><td>Prenatal &amp; Maternal Care Check-up</td><td>8:00 AM – 3:00 PM</td><td>Bring maternal health booklet</td></tr>
                    <tr><td><b>Wednesday</b></td><td>Child Immunization (EPI) &amp; Nutrition Weighing</td><td>8:00 AM – 12:00 PM</td><td>Bring baby book / immunization card</td></tr>
                    <tr><td><b>Thursday</b></td><td>Senior Citizen &amp; Maintenance Medicine Follow-up</td><td>8:00 AM – 4:00 PM</td><td>Subject to medicine availability</td></tr>
                    <tr><td><b>Friday</b></td><td>Family Planning, Dental &amp; Community Sanitation Desk</td><td>8:00 AM – 4:00 PM</td><td>Walk-in and scheduled visits</td></tr>
                </tbody>
            </table>
        </div>

    <?php
    /* =========================================================
       PAGE 4: COMMUNITY ANNOUNCEMENTS & HEALTH INFO
    ========================================================= */
    } elseif ($page === 'announcements') {
    ?>
        <div class="g-section-head">
            <div>
                <span class="g-eyebrow">OFFICIAL BULLETINS</span>
                <h2>Community Announcements</h2>
                <p>Updates on medical missions, vaccination drives, and health advisories.</p>
            </div>
            <a href="guest.php?page=health-info" class="g-btn g-btn-secondary"><i class="fa-solid fa-book-medical"></i> Preventive Health Tips</a>
        </div>

        <div class="g-grid-2">
            <?php foreach ($announcements as $ann): ?>
                <article class="g-card">
                    <span class="g-pill"><?= date('F d, Y', strtotime((string) $ann['publish_date'])) ?></span>
                    <h3><?= g_escape($ann['title']) ?></h3>
                    <p><?= nl2br(g_escape($ann['body'])) ?></p>
                </article>
            <?php endforeach; ?>
            <?php if (empty($announcements)): ?>
                <div class="g-card"><p>No published announcements yet.</p></div>
            <?php endif; ?>
        </div>

    <?php
    /* =========================================================
       PAGE 5: SUBMIT A HEALTH / ENVIRONMENTAL CONCERN
    ========================================================= */
    } elseif ($page === 'report') {
    ?>
        <div class="g-section-head">
            <div>
                <span class="g-eyebrow">RESIDENT REPORTING</span>
                <h2>Report a Health or Environmental Concern</h2>
                <p>Alert barangay health workers about symptoms, sanitation issues, or community health needs.</p>
            </div>
            <a href="guest.php?page=track" class="g-btn g-btn-secondary"><i class="fa-solid fa-magnifying-glass-location"></i> Track Submitted Reports</a>
        </div>

        <div class="g-grid-2">
            <div class="g-card">
                <h3>Submit Concern Form</h3>
                <?php if (!empty($residentAccount)): ?>
                    <p style="color:var(--green);font-weight:600;">
                        <i class="fa-solid fa-user-check"></i> Linked to Resident Profile: <?= g_escape($residentAccount['full_name']) ?> (<?= g_escape($residentAccount['purok']) ?>)
                    </p>
                <?php else: ?>
                    <p>Submitting anonymously. Want to track updates? <a href="guest.php?page=track" style="color:var(--green);text-decoration:underline;font-weight:700;">Sign in or create a Resident PIN</a> first.</p>
                <?php endif; ?>

                <form method="POST" action="guest.php?page=report" class="g-form">
                    <input type="hidden" name="csrf_token" value="<?= g_escape($csrf) ?>">
                    <input type="hidden" name="action" value="submit_report">
                    <div class="hp-field" aria-hidden="true">
                        <label>Leave blank <input type="text" name="website_url" tabindex="-1" autocomplete="off"></label>
                    </div>

                    <div class="g-field">
                        <label for="repType">Concern Category *</label>
                        <select id="repType" name="report_type" required>
                            <option value="">Select category</option>
                            <option>Fever</option>
                            <option>Cough</option>
                            <option>Flu-like symptoms</option>
                            <option>Diarrhea</option>
                            <option>Skin concern</option>
                            <option>Environmental concern</option>
                            <option>Other</option>
                        </select>
                    </div>

                    <div class="g-field">
                        <label for="repArea">Purok / Area *</label>
                        <select id="repArea" name="area" required>
                            <option value="">Select Purok</option>
                            <?php foreach (['Purok 1', 'Purok 2', 'Purok 3'] as $p): ?>
                                <option value="<?= $p ?>" <?= (($residentAccount['purok'] ?? '') === $p) ? 'selected' : '' ?>><?= $p ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="g-field">
                        <label for="repDesc">Details / Description *</label>
                        <textarea id="repDesc" name="description" rows="4" minlength="10" required placeholder="Describe the symptoms, environmental concern, or assistance needed..."></textarea>
                    </div>

                    <button type="submit" class="g-btn g-btn-primary"><i class="fa-solid fa-paper-plane"></i> Submit Concern</button>
                </form>
            </div>

            <div class="g-card" style="background:var(--green-soft);">
                <h3><i class="fa-solid fa-shield-heart"></i> Privacy &amp; Guidance</h3>
                <p>Reports are reviewed directly by authorized Barangay San Francisco health workers to coordinate outreach, environmental sanitation, or clinic follow-up.</p>
                <p><strong>Do not wait for online review in life-threatening emergencies</strong> (difficulty breathing, chest pain, severe bleeding, or high fever with convulsions). Seek immediate medical care.</p>
            </div>
        </div>

    <?php
    /* =========================================================
       PAGE 6: TRACK MY REPORTS (PIN-VERIFIED RESIDENT LOOKUP)
    ========================================================= */
    } elseif ($page === 'track') {
    ?>
        <div class="g-section-head">
            <div>
                <span class="g-eyebrow">RESIDENT TRACKING</span>
                <h2>Track My Submitted Reports</h2>
                <p>Use your registered name and 4–6 digit PIN to check the status of your reports.</p>
            </div>
            <a href="guest.php?page=report" class="g-btn g-btn-secondary"><i class="fa-solid fa-plus"></i> Report a Concern</a>
        </div>

        <?php if (empty($residentAccount)): ?>
            <div class="g-grid-2">
                <div class="g-card">
                    <h3>Sign In to Track Reports</h3>
                    <form method="POST" action="guest.php?page=track" class="g-form">
                        <input type="hidden" name="csrf_token" value="<?= g_escape($csrf) ?>">
                        <input type="hidden" name="action" value="resident_auth">
                        <input type="hidden" name="auth_mode" value="login">

                        <div class="g-field">
                            <label>Full Name *</label>
                            <input type="text" name="full_name" required placeholder="Juan Dela Cruz">
                        </div>
                        <div class="g-field">
                            <label>4–6 Digit PIN *</label>
                            <input type="password" name="pin" inputmode="numeric" pattern="\d{4,6}" maxlength="6" required placeholder="••••">
                        </div>
                        <button type="submit" class="g-btn g-btn-primary">View My Reports</button>
                    </form>
                </div>

                <div class="g-card">
                    <h3>Create a Resident Tracking PIN</h3>
                    <p>First time reporting? Create a simple PIN so you can check health worker responses later.</p>
                    <form method="POST" action="guest.php?page=track" class="g-form">
                        <input type="hidden" name="csrf_token" value="<?= g_escape($csrf) ?>">
                        <input type="hidden" name="action" value="resident_auth">
                        <input type="hidden" name="auth_mode" value="register">

                        <div class="g-field">
                            <label>Full Name *</label>
                            <input type="text" name="full_name" required placeholder="Juan Dela Cruz">
                        </div>
                        <div class="g-field">
                            <label>Purok *</label>
                            <select name="purok" required>
                                <option value="">Select Purok</option>
                                <option>Purok 1</option>
                                <option>Purok 2</option>
                                <option>Purok 3</option>
                            </select>
                        </div>
                        <div class="g-field">
                            <label>Choose a 4–6 Digit PIN *</label>
                            <input type="password" name="pin" inputmode="numeric" pattern="\d{4,6}" maxlength="6" required placeholder="4 to 6 numbers">
                        </div>
                        <button type="submit" class="g-btn g-btn-secondary">Create PIN &amp; Continue</button>
                    </form>
                </div>
            </div>
        <?php else: ?>
            <div class="g-card" style="margin-bottom:20px;flex-direction:row;justify-content:space-between;align-items:center;flex-wrap:wrap;">
                <div>
                    <strong><?= g_escape($residentAccount['full_name']) ?></strong> · <span><?= g_escape($residentAccount['purok']) ?></span>
                </div>
                <div style="display:flex;gap:10px;">
                    <a href="guest.php?page=report" class="g-btn g-btn-primary"><i class="fa-solid fa-plus"></i> Submit New Report</a>
                    <form method="POST" action="guest.php?page=track" style="margin:0;">
                        <input type="hidden" name="csrf_token" value="<?= g_escape($csrf) ?>">
                        <input type="hidden" name="action" value="resident_logout">
                        <button type="submit" class="g-btn g-btn-secondary">Sign Out</button>
                    </form>
                </div>
            </div>

            <div class="g-table-wrap">
                <table class="g-table">
                    <thead>
                        <tr>
                            <th>Report #</th>
                            <th>Category</th>
                            <th>Area</th>
                            <th>Description</th>
                            <th>Date</th>
                            <th>Status</th>
                            <th>Health Center Notes</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($trackedReports)): ?>
                            <tr><td colspan="7" style="text-align:center;">No reports linked to your profile yet.</td></tr>
                        <?php else: ?>
                            <?php foreach ($trackedReports as $tr): ?>
                                <?php $st = strtolower((string) ($tr['status'] ?? 'pending')); ?>
                                <tr>
                                    <td>#<?= (int) $tr['id'] ?></td>
                                    <td><b><?= g_escape($tr['report_type']) ?></b></td>
                                    <td><?= g_escape($tr['area']) ?></td>
                                    <td><?= g_escape($tr['description']) ?></td>
                                    <td><?= date('M d, Y', strtotime((string) $tr['created_at'])) ?></td>
                                    <td><span class="g-pill <?= g_escape($st) ?>"><?= g_escape($tr['status'] ?? 'Pending') ?></span></td>
                                    <td><?= g_escape($tr['resolution_notes'] ?? 'Awaiting review') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

    <?php
    /* =========================================================
       PAGE 7: HEALTH INFORMATION & PREVENTION TIPS
    ========================================================= */
    } elseif ($page === 'health-info') {
    ?>
        <div class="g-section-head">
            <div>
                <span class="g-eyebrow">COMMUNITY EDUCATION</span>
                <h2>Health Information &amp; Prevention</h2>
                <p>Practical preventive health reminders for households in Barangay San Francisco.</p>
            </div>
            <a href="guest.php?page=announcements" class="g-btn g-btn-secondary"><i class="fa-solid fa-arrow-left"></i> Back to Announcements</a>
        </div>

        <div class="g-grid-3">
            <article class="g-card">
                <span class="g-icon-badge"><i class="fa-solid fa-mosquito"></i></span>
                <h3>Dengue Prevention (4S)</h3>
                <p>Search and destroy mosquito breeding sites weekly, use self-protection measures, seek early consultation for fever lasting 2+ days, and support fogging in hotspot areas.</p>
            </article>
            <article class="g-card">
                <span class="g-icon-badge"><i class="fa-solid fa-hands-bubbles"></i></span>
                <h3>Hand Hygiene &amp; Safe Water</h3>
                <p>Wash hands regularly with soap and clean water, keep drinking water containers covered, and boil water if supply clarity changes after heavy rain.</p>
            </article>
            <article class="g-card">
                <span class="g-icon-badge"><i class="fa-solid fa-syringe"></i></span>
                <h3>Routine Immunization</h3>
                <p>Keep infants and children up to date with free routine vaccines every Wednesday morning at the Barangay Health Center.</p>
            </article>
        </div>

    <?php
    /* =========================================================
       PAGE 8 & 9: RESIDENT SUPPORT (COMBINES FAQs, CONTACT & TRACKING)
    ========================================================= */
    } elseif (in_array($page, ['support', 'faq', 'contact'], true)) {
    ?>
        <div class="g-section-head">
            <div>
                <span class="g-eyebrow">RESIDENT SUPPORT</span>
                <h2>FAQs, Contact &amp; Location</h2>
                <p>Get answers to common questions, find the health center, or track your submitted concerns.</p>
            </div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <a href="guest.php?page=report" class="g-btn g-btn-primary"><i class="fa-solid fa-clipboard-list"></i> Report a Concern</a>
                <a href="guest.php?page=track" class="g-btn g-btn-secondary"><i class="fa-solid fa-magnifying-glass-location"></i> Track Reports</a>
            </div>
        </div>

        <div class="g-grid-2" style="margin-bottom:24px;">
            <article class="g-card">
                <h3>Barangay San Francisco Health Center</h3>
                <p><i class="fa-solid fa-location-dot" style="color:var(--green);"></i> Barangay San Francisco, Santo Tomas, Batangas</p>
                <p><i class="fa-regular fa-clock" style="color:var(--green);"></i> Monday – Friday, 8:00 AM – 5:00 PM</p>
                <p><i class="fa-solid fa-notes-medical" style="color:var(--green);"></i> For non-urgent concerns, you may <a href="guest.php?page=report" style="color:var(--green);font-weight:700;text-decoration:underline;">submit an online report</a> anytime.</p>
            </article>
            <article class="g-card" style="background:var(--green-soft);">
                <h3>Emergency Reminders</h3>
                <p>For urgent medical emergencies outside clinic hours, please proceed directly to the nearest hospital emergency department in Santo Tomas, Batangas or contact the City Disaster Risk Reduction and Management Office (CDRRMO).</p>
            </article>
        </div>

        <div class="g-grid-2">
            <article class="g-card">
                <h3>Are consultations and medicines free?</h3>
                <p>Primary consultations, maternal check-ups, and routine childhood immunizations are free for Barangay San Francisco residents. Maintenance medicines are dispensed free while stocks last.</p>
            </article>
            <article class="g-card">
                <h3>Do I need an account to browse services or report a concern?</h3>
                <p>No. You can view services, schedules, and announcements or submit a concern without an account. Creating a 4–6 digit PIN is optional and only used to track your own report updates.</p>
            </article>
            <article class="g-card">
                <h3>What should I bring on my visit?</h3>
                <p>Please bring a valid ID or proof of residency in Barangay San Francisco, plus your maternal health booklet, child immunization card, or previous prescription if applicable.</p>
            </article>
            <article class="g-card">
                <h3>How soon are online concerns reviewed?</h3>
                <p>Barangay health workers review submitted concerns during regular clinic hours (Monday to Friday, 8:00 AM – 5:00 PM).</p>
            </article>
        </div>
    <?php } ?>
</main>

<footer class="g-footer">
    <strong>&copy; <?= date('Y') ?> AGAPBAYAN | Barangay San Francisco, Santo Tomas, Batangas</strong>
    <small>Community Health Information and Resource Management System</small>
</footer>

</body>
</html>