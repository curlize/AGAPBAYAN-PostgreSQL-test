<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/db.php';

$page = $_GET['page'] ?? 'home';
$allowedPages = ['home', 'services', 'schedule', 'announcements', 'report', 'track', 'health-info', 'faq', 'contact'];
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
        // Honeypot check
        if (!empty($_POST['website_url'])) {
            header('Location: guest.php?page=report&submitted=1');
            exit;
        }

        // Session rate-limit (max 5 submissions per 10 minutes)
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
            $_SESSION['guest_flash_error'] = 'Unable to submit report right now. Please try again later.';            header('Location: guest.php?page=report');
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

$navLinks = [
    'home'          => ['label' => 'Home',          'icon' => 'fa-house'],
    'services'      => ['label' => 'Services',      'icon' => 'fa-stethoscope'],
    'schedule'      => ['label' => 'Schedule',      'icon' => 'fa-calendar-days'],
    'announcements' => ['label' => 'Announcements', 'icon' => 'fa-bullhorn'],
    'report'        => ['label' => 'Report Concern','icon' => 'fa-comment-medical'],
    'track'         => ['label' => 'Track Reports', 'icon' => 'fa-magnifying-glass-location'],
    'health-info'   => ['label' => 'Health Info',   'icon' => 'fa-book-medical'],
    'faq'           => ['label' => 'FAQs',          'icon' => 'fa-circle-question'],
    'contact'       => ['label' => 'Contact',       'icon' => 'fa-phone'],
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#183c30">
    <title><?= g_escape($navLinks[$page]['label']) ?> | AGAPBAYAN Resident Portal</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <style>
        :root {
            --green: #245844;
            --green-dark: #183c30;
            --green-pale: #eaf1eb;
            --gold: #dfba83;
            --ink: #26342f;
            --muted: #66756e;
            --line: #dfe6df;
            --bg: #f4f6f1;
            --paper: #ffffff;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0; font-family: "DM Sans", Arial, sans-serif; background: var(--bg); color: var(--ink);
            line-height: 1.6; min-height: 100vh; display: flex; flex-direction: column;
        }
        a { color: inherit; text-decoration: none; }
        button, input, select, textarea { font: inherit; }

        /* Top Navigation */
        .g-header {
            background: var(--green-dark); color: #fff; border-bottom: 3px solid var(--gold);
            position: sticky; top: 0; z-index: 50;
        }
        .g-nav-wrap {
            max-width: 1180px; margin: 0 auto; padding: 14px 20px;
            display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap;
        }
        .g-brand { display: flex; align-items: center; gap: 11px; }
        .g-brand-mark {
            width: 40px; height: 40px; border-radius: 11px; display: grid; place-items: center;
            background: rgba(255,255,255,.12); color: var(--gold); font-size: 18px;
        }
        .g-brand strong { display: block; font: 800 16px/1.1 "Manrope", sans-serif; letter-spacing: .4px; }
        .g-brand small { display: block; font-size: 10px; color: #c4d5c8; letter-spacing: 1.2px; }
        .g-links { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
        .g-link {
            padding: 8px 12px; border-radius: 8px; font-size: 13px; font-weight: 600; color: #dce7df;
            display: inline-flex; align-items: center; gap: 7px; transition: background .15s, color .15s;
        }
        .g-link:hover { background: rgba(255,255,255,.1); color: #fff; }
        .g-link.active { background: var(--gold); color: var(--green-dark); font-weight: 700; }
        .g-staff-btn {
            padding: 8px 13px; border-radius: 8px; border: 1px solid rgba(255,255,255,.28);
            font-size: 12px; font-weight: 700; color: #fff; display: inline-flex; align-items: center; gap: 7px;
        }
        .g-staff-btn:hover { background: rgba(255,255,255,.12); }

        /* Main Container */
        .g-main { max-width: 1180px; width: 100%; margin: 0 auto; padding: 28px 20px 48px; flex: 1; }

        /* Hero */
        .g-hero {
            background: linear-gradient(135deg, #245844 0%, #183c30 70%); color: #fff;
            border-radius: 20px; padding: 38px 36px; margin-bottom: 26px;
            display: grid; grid-template-columns: 1.3fr .9fr; gap: 28px; align-items: center;
        }
        .g-eyebrow {
            display: inline-block; font-size: 11px; font-weight: 700; letter-spacing: 1.5px;
            text-transform: uppercase; color: var(--gold); margin-bottom: 10px;
        }
        .g-hero h1 { margin: 0 0 12px; font: 800 clamp(26px, 3.5vw, 38px)/1.15 "Manrope", sans-serif; }
        .g-hero p { margin: 0 0 22px; color: #d6e3da; font-size: 15px; }
        .g-hero-actions { display: flex; gap: 12px; flex-wrap: wrap; }
        .g-btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 8px;
            padding: 11px 18px; border-radius: 10px; font-weight: 700; font-size: 13px; border: 0; cursor: pointer;
        }
        .g-btn-gold { background: var(--gold); color: var(--green-dark); }
        .g-btn-primary { background: var(--green); color: #fff; }
        .g-btn-primary:hover { background: var(--green-dark); }
        .g-btn-outline { background: rgba(255,255,255,.12); color: #fff; border: 1px solid rgba(255,255,255,.25); }
        .g-btn-secondary { background: #fff; color: var(--green-dark); border: 1px solid var(--line); }

        .g-hero-card {
            background: rgba(255,255,255,.08); border: 1px solid rgba(255,255,255,.15);
            border-radius: 14px; padding: 20px;
        }
        .g-hero-card h3 { margin: 0 0 10px; font-size: 15px; color: var(--gold); }
        .g-hero-card ul { margin: 0; padding-left: 18px; color: #e2ece5; font-size: 13px; display: grid; gap: 7px; }

        /* Cards & Grids */
        .g-section-head {
            display: flex; align-items: flex-end; justify-content: space-between; gap: 16px;
            flex-wrap: wrap; margin-bottom: 18px;
        }
        .g-section-head h2 { margin: 0; font: 800 24px/1.2 "Manrope", sans-serif; color: var(--green-dark); }
        .g-section-head p { margin: 4px 0 0; color: var(--muted); font-size: 14px; }

        .g-grid-3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 18px; }
        .g-grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; }
        .g-card {
            background: var(--paper); border: 1px solid var(--line); border-radius: 14px; padding: 22px;
            display: flex; flex-direction: column; gap: 10px;
        }
        .g-card h3 { margin: 0; font: 700 17px/1.3 "Manrope", sans-serif; color: var(--green-dark); }
        .g-card p { margin: 0; color: var(--muted); font-size: 14px; }

        .g-pill {
            display: inline-block; width: fit-content; padding: 4px 11px; border-radius: 99px;
            font-size: 11px; font-weight: 700; background: var(--green-pale); color: var(--green);
        }
        .g-pill.scheduled { background: #f6ebd6; color: #7a571e; }
        .g-pill.pending { background: #fef3c7; color: #92400e; }
        .g-pill.reviewed { background: #e0f2fe; color: #075985; }
        .g-pill.resolved { background: #dcfce7; color: #166534; }
        .g-pill.rejected { background: #fee2e2; color: #991b1b; }

        .g-icon-badge {
            width: 44px; height: 44px; border-radius: 11px; display: grid; place-items: center;
            background: var(--green-pale); color: var(--green); font-size: 19px;
        }

        /* Forms & Alerts */
        .g-alert {
            padding: 13px 16px; border-radius: 10px; margin-bottom: 18px; font-size: 14px; font-weight: 600;
            display: flex; align-items: center; gap: 10px;
        }
        .g-alert-success { background: #e6f4ea; color: #1e6638; border: 1px solid #b7dfc3; }
        .g-alert-error { background: #fdecea; color: #9c2b23; border: 1px solid #f5c2be; }

        .g-form { display: grid; gap: 15px; }
        .g-field { display: grid; gap: 6px; }
        .g-field label { font-size: 13px; font-weight: 700; color: var(--green-dark); }
        .g-field input, .g-field select, .g-field textarea {
            width: 100%; padding: 11px 13px; border: 1px solid #cfd9d1; border-radius: 9px; background: #fff;
        }
        .g-field input:focus, .g-field select:focus, .g-field textarea:focus {
            outline: none; border-color: var(--green); box-shadow: 0 0 0 3px rgba(36, 88, 68, .12);
        }
        .hp-field { position: absolute; left: -9999px; opacity: 0; }

        /* Table */
        .g-table-wrap { overflow-x: auto; background: var(--paper); border: 1px solid var(--line); border-radius: 14px; }
        .g-table { width: 100%; border-collapse: collapse; min-width: 560px; }
        .g-table th, .g-table td { padding: 13px 16px; text-align: left; border-bottom: 1px solid var(--line); font-size: 13px; }
        .g-table th { background: #f8faf7; font-weight: 700; color: var(--green-dark); }

        /* Footer */
        .g-footer {
            background: var(--green-dark); color: #c7d6cb; padding: 24px 20px; font-size: 13px;
            border-top: 3px solid var(--gold);
        }
        .g-footer-inner {
            max-width: 1180px; margin: 0 auto; display: flex; justify-content: space-between;
            align-items: center; gap: 14px; flex-wrap: wrap;
        }

        @media (max-width: 900px) {
            .g-hero { grid-template-columns: 1fr; padding: 28px 22px; }
            .g-grid-3 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 620px) {
            .g-grid-3, .g-grid-2 { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>

<header class="g-header">
    <div class="g-nav-wrap">
        <a href="guest.php?page=home" class="g-brand">
            <span class="g-brand-mark"><i class="fa-solid fa-heart-pulse"></i></span>
            <span>
                <strong>AGAPBAYAN</strong>
                <small>BARANGAY SAN FRANCISCO HEALTH CENTER</small>
            </span>
        </a>

        <nav class="g-links" aria-label="Resident portal navigation">
            <?php foreach ($navLinks as $slug => $item): ?>
                <a href="guest.php?page=<?= g_escape($slug) ?>" class="g-link <?= $page === $slug ? 'active' : '' ?>">
                    <i class="fa-solid <?= g_escape($item['icon']) ?>"></i>
                    <span><?= g_escape($item['label']) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>

        <a href="login.php?staff=1" class="g-staff-btn">
            <i class="fa-solid fa-user-lock"></i>
            <span>Staff Sign In</span>
        </a>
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
       PAGE 1: HOME
    ========================================================= */
    if ($page === 'home') {
    ?>
        <section class="g-hero">
            <div>
                <span class="g-eyebrow">Resident Health &amp; Information Portal</span>
                <h1>Community care for Barangay San Francisco.</h1>
                <p>Check available health services, weekly immunization and check-up schedules, official advisories, or report a community health concern online.</p>
                <div class="g-hero-actions">
                    <a href="guest.php?page=report" class="g-btn g-btn-gold"><i class="fa-solid fa-comment-medical"></i> Report a Concern</a>
                    <a href="guest.php?page=services" class="g-btn g-btn-outline"><i class="fa-solid fa-stethoscope"></i> View Health Services</a>
                </div>
            </div>
            <div class="g-hero-card">
                <h3><i class="fa-regular fa-clock"></i> Health Center Hours</h3>
                <ul>
                    <li><strong>Monday – Friday:</strong> 8:00 AM – 5:00 PM</li>
                    <li><strong>Location:</strong> Barangay San Francisco, Santo Tomas, Batangas</li>
                    <li><strong>Emergency:</strong> Proceed immediately to the nearest hospital or call local emergency hotlines.</li>
                </ul>
            </div>
        </section>

        <div class="g-section-head">
            <div>
                <h2>Available Health Programs</h2>
                <p>Current services offered at the Barangay Health Center</p>
            </div>
            <a href="guest.php?page=services" class="g-btn g-btn-secondary">See all services</a>
        </div>

        <div class="g-grid-3" style="margin-bottom:32px;">
            <?php foreach (array_slice($services, 0, 3) as $svc): ?>
                <article class="g-card">
                    <div style="display:flex;justify-content:space-between;align-items:center;">
                        <span class="g-icon-badge"><i class="fa-solid <?= g_escape($svc['icon'] ?: 'fa-heart-pulse') ?>"></i></span>
                        <span class="g-pill <?= ($svc['status'] ?? '') === 'Scheduled' ? 'scheduled' : '' ?>"><?= g_escape($svc['status'] ?? 'Available') ?></span>
                    </div>
                    <h3><?= g_escape($svc['service_name']) ?></h3>
                    <p><?= g_escape($svc['description']) ?></p>
                    <small style="color:var(--green);font-weight:600;margin-top:auto;"><i class="fa-regular fa-clock"></i> <?= g_escape($svc['schedule'] ?: 'Walk-in during clinic hours') ?></small>
                </article>
            <?php endforeach; ?>
            <?php if (empty($services)): ?>
                <div class="g-card"><p>Health service directory is currently being updated.</p></div>
            <?php endif; ?>
        </div>

        <div class="g-section-head">
            <div>
                <h2>Latest Announcements</h2>
                <p>Official health advisories and community notices</p>
            </div>
            <a href="guest.php?page=announcements" class="g-btn g-btn-secondary">View all notices</a>
        </div>

        <div class="g-grid-2">
            <?php foreach (array_slice($announcements, 0, 2) as $ann): ?>
                <article class="g-card">
                    <span class="g-pill"><?= date('F d, Y', strtotime((string) $ann['publish_date'])) ?></span>
                    <h3><?= g_escape($ann['title']) ?></h3>
                    <p><?= nl2br(g_escape($ann['body'])) ?></p>
                </article>
            <?php endforeach; ?>
            <?php if (empty($announcements)): ?>
                <div class="g-card"><p>No published announcements at the moment.</p></div>
            <?php endif; ?>
        </div>

    <?php
    /* =========================================================
       PAGE 2: HEALTH SERVICES DIRECTORY
    ========================================================= */
    } elseif ($page === 'services') {
    ?>
        <div class="g-section-head">
            <div>
                <span class="g-eyebrow" style="color:var(--green);">PUBLIC DIRECTORY</span>
                <h2>Health Services</h2>
                <p>Browse primary care, maternal, immunization, and wellness services.</p>
            </div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <input type="search" id="guestSvcSearch" placeholder="Search services..." style="padding:9px 12px;border:1px solid var(--line);border-radius:9px;">
                <select id="guestSvcStatus" style="padding:9px 12px;border:1px solid var(--line);border-radius:9px;">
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
                <span class="g-eyebrow" style="color:var(--green);">CLINIC TIMETABLE</span>
                <h2>Weekly Health Center Schedule</h2>
                <p>Regular consultation and program days at Barangay San Francisco Health Center.</p>
            </div>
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
       PAGE 4: COMMUNITY ANNOUNCEMENTS
    ========================================================= */
    } elseif ($page === 'announcements') {
    ?>
        <div class="g-section-head">
            <div>
                <span class="g-eyebrow" style="color:var(--green);">OFFICIAL BULLETINS</span>
                <h2>Community Announcements</h2>
                <p>Updates on medical missions, vaccination drives, and health advisories.</p>
            </div>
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
                <span class="g-eyebrow" style="color:var(--green);">RESIDENT REPORTING</span>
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

            <div class="g-card" style="background:var(--green-pale);">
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
                <span class="g-eyebrow" style="color:var(--green);">RESIDENT TRACKING</span>
                <h2>Track My Submitted Reports</h2>
                <p>Use your registered name and 4–6 digit PIN to check the status of your reports.</p>
            </div>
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
                <span class="g-eyebrow" style="color:var(--green);">COMMUNITY EDUCATION</span>
                <h2>Health Information &amp; Prevention</h2>
                <p>Practical preventive health reminders for households in Barangay San Francisco.</p>
            </div>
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
       PAGE 8: FREQUENTLY ASKED QUESTIONS (FAQ)
    ========================================================= */
    } elseif ($page === 'faq') {
    ?>
        <div class="g-section-head">
            <div>
                <span class="g-eyebrow" style="color:var(--green);">HELP &amp; GUIDANCE</span>
                <h2>Frequently Asked Questions</h2>
                <p>Answers to common questions about health center visits and online reporting.</p>
            </div>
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

    <?php
    /* =========================================================
       PAGE 9: CONTACT & LOCATION
    ========================================================= */
    } elseif ($page === 'contact') {
    ?>
        <div class="g-section-head">
            <div>
                <span class="g-eyebrow" style="color:var(--green);">REACH US</span>
                <h2>Contact &amp; Location</h2>
                <p>Get in touch with Barangay San Francisco Health Center.</p>
            </div>
        </div>

        <div class="g-grid-2">
            <article class="g-card">
                <h3>Barangay San Francisco Health Center</h3>
                <p><i class="fa-solid fa-location-dot" style="color:var(--green);"></i> Barangay San Francisco, Santo Tomas, Batangas</p>
                <p><i class="fa-regular fa-clock" style="color:var(--green);"></i> Monday – Friday, 8:00 AM – 5:00 PM</p>
                <p><i class="fa-solid fa-notes-medical" style="color:var(--green);"></i> For non-urgent concerns, you may also <a href="guest.php?page=report" style="color:var(--green);font-weight:700;text-decoration:underline;">submit an online report</a>.</p>
            </article>
            <article class="g-card" style="background:var(--green-pale);">
                <h3>Emergency Reminders</h3>
                <p>For urgent medical emergencies outside clinic hours, please proceed directly to the nearest hospital emergency department in Santo Tomas, Batangas or contact the City Disaster Risk Reduction and Management Office (CDRRMO).</p>
            </article>
        </div>
    <?php } ?>
</main>

<footer class="g-footer">
    <div class="g-footer-inner">
        <span><strong>AGAPBAYAN</strong> · Barangay San Francisco Health Center, Santo Tomas, Batangas</span>
        <span>Public Resident Health Information Portal</span>
    </div>
</footer>

</body>
</html>