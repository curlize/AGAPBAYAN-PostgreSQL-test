<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/layout.php';

require_login();
$pdo = staff_db();

$canManage = in_array(current_user()['role'] ?? '', ['admin', 'health_worker'], true);
$tab = $_GET['tab'] ?? 'services';
if (!in_array($tab, ['services', 'announcements'], true)) {
    $tab = 'services';
}

$csrf = $_SESSION['community_csrf'] ??= bin2hex(random_bytes(32));
$error = '';

function commEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/* =========================================================
   TAB 1: HEALTH SERVICES (community.php?tab=services)
========================================================= */
if ($tab === 'services') {
    $statuses = ['Available', 'Scheduled'];
    $icons = [
        'fa-heart-pulse'     => 'General health',
        'fa-stethoscope'     => 'Consultation',
        'fa-syringe'         => 'Immunization',
        'fa-person-pregnant' => 'Maternal health',
        'fa-person-dress'    => 'Maternal health (classic)',
        'fa-apple-alt'       => 'Nutrition (classic)',
        'fa-apple-whole'     => 'Nutrition',
        'fa-tooth'           => 'Dental care',
        'fa-kit-medical'     => 'Medical care',
    ];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$canManage) {
            http_response_code(403);
            exit('Access denied.');
        }

        $token = $_POST['csrf_token'] ?? '';
        if (!is_string($token) || !hash_equals($csrf, $token)) {
            $error = 'Invalid request. Refresh the page.';
        } else {
            $action = $_POST['action'] ?? '';
            $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);

            try {
                if ($action === 'delete' && $id > 0) {
                    $pdo->prepare('DELETE FROM health_services WHERE id = ?')->execute([$id]);
                } elseif ($action === 'add' || ($action === 'edit' && $id > 0)) {
                    $name = trim((string) ($_POST['service_name'] ?? ''));
                    $description = trim((string) ($_POST['description'] ?? ''));
                    $schedule = trim((string) ($_POST['schedule'] ?? ''));
                    $status = (string) ($_POST['status'] ?? '');
                    $icon = (string) ($_POST['icon'] ?? '');

                    if ($name === '' || $description === '' || !in_array($status, $statuses, true) || !isset($icons[$icon])) {
                        throw new InvalidArgumentException('Complete the required fields and select a valid status and icon.');
                    }

                    $values = [$name, $description, $schedule, $status, $icon];
                    if ($action === 'add') {
                        $pdo->prepare('INSERT INTO health_services (service_name, description, schedule, status, icon) VALUES (?, ?, ?, ?, ?)')->execute($values);
                    } else {
                        $values[] = $id;
                        $pdo->prepare('UPDATE health_services SET service_name=?, description=?, schedule=?, status=?, icon=? WHERE id=?')->execute($values);
                    }
                } else {
                    throw new InvalidArgumentException('Invalid action.');
                }

                $_SESSION['community_flash'] = 'Health services updated successfully.';
                header('Location: community.php?tab=services');
                exit;
            } catch (InvalidArgumentException $e) {
                $error = $e->getMessage();
            } catch (PDOException $e) {
                error_log('Health services error: ' . $e->getMessage());
                $error = 'Unable to save changes. Check the database structure.';
            }
        }
    }

    $success = $_SESSION['community_flash'] ?? '';
    unset($_SESSION['community_flash']);

    $rows = $pdo->query('SELECT * FROM health_services ORDER BY service_name')->fetchAll(PDO::FETCH_ASSOC);

    render_header('Health Services');
?>
<style>
.svc-page { container-type:inline-size; }
.svc-page .svc-heading { display:flex; align-items:center; justify-content:space-between; gap:18px; flex-wrap:wrap; }
.svc-page .svc-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:18px; align-items:stretch; }
.svc-page .svc-grid .svc-card { display:flex; flex-direction:column; gap:14px; padding:24px; margin:0; border-radius:14px; min-width:0; }
.svc-page .svc-top { display:flex; justify-content:space-between; align-items:center; gap:10px; }
.svc-page .svc-icon { display:grid; place-items:center; width:50px; height:50px; padding:0; border-radius:13px; background:#e8efe9; color:#245844; font-size:21px; }
.svc-page .svc-card h3 { font-size:17px; margin:0; }
.svc-page .svc-card p { margin:0; overflow-wrap:anywhere; line-height:1.65; }
.svc-page .svc-description { flex:1; }
.svc-page .svc-card .svc-schedule { margin-top:auto; padding-top:12px; border-top:1px solid #e3e7e2; color:#586b60; font-size:12px; }
.svc-page .svc-card .svc-actions { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:10px; margin:0; padding-top:12px; border-top:1px solid #e3e7e2; }
.svc-page .svc-actions form { margin:0; width:100%; }
.svc-page .svc-actions button { display:flex; align-items:center; justify-content:center; gap:8px; width:100%; min-height:42px; border:1px solid #d5e1d8; border-radius:8px; background:#fff; color:#245844; font-weight:700; cursor:pointer; }
.svc-page .svc-actions .svc-delete { color:#a64e43; border-color:#e5c9c4; }
.svc-page .svc-actions button:hover { background:#edf3ed; }
.svc-page .svc-actions .svc-delete:hover { background:#fff2ef; }
.svc-page .svc-pill { border-radius:30px; padding:6px 11px; background:#e8efe9; color:#245844; font-size:11px; font-weight:700; }
.svc-page .svc-pill.scheduled { background:#f5ead7; color:#76551f; }
.svc-page .svc-note { margin:0 0 20px; color:#586b60; }
.svc-page .svc-modal { position:fixed; inset:0; margin:auto; width:min(600px,calc(100% - 28px)); max-height:calc(100dvh - 32px); padding:0; overflow:auto; border:1px solid #dce5dd; border-radius:18px; background:#fffefb; color:#26342f; box-shadow:0 24px 80px #142d2250; }
.svc-modal::backdrop { background:rgba(16,35,27,.58); backdrop-filter:blur(4px); }
.svc-modal-head { display:flex; align-items:center; gap:14px; padding:24px; background:#183c30; color:#fff; border-bottom:3px solid #dfba83; }
.svc-modal-head h2 { margin:0; font:800 21px/1.3 Manrope,sans-serif; }
.svc-modal-head p { margin:5px 0 0; color:#d1ded4; font-size:12px; }
.svc-modal-head .svc-close { margin-left:auto; flex:none; width:36px; height:36px; border:1px solid #ffffff55; border-radius:9px; color:#fff; background:#ffffff12; cursor:pointer; }
.svc-modal-body { padding:24px; }
.svc-page .svc-modal .svc-fields { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:16px; margin:0; }
.svc-modal .svc-fields label { display:grid; gap:7px; min-width:0; font-weight:700; font-size:13px; }
.svc-modal .svc-fields input,.svc-modal .svc-fields select,.svc-modal .svc-fields textarea { width:100%; min-width:0; min-height:44px; padding:11px; border:1px solid #d5dfd6; border-radius:8px; background:#fff; color:#26342f; font:inherit; }
.svc-modal textarea { resize:vertical; }
.svc-modal .svc-wide { grid-column:1/-1; }
.svc-modal-footer { display:flex; justify-content:flex-end; gap:10px; padding:16px 24px; border-top:1px solid #e3e7e2; background:#f7f8f4; }
.svc-modal-footer .btn { min-height:42px; padding:10px 18px; }
@container (min-width:1000px) { .svc-page .svc-grid { grid-template-columns:repeat(3,minmax(0,1fr)); } }
@container (max-width:570px) { .svc-page .svc-grid { grid-template-columns:1fr; } }
@media(max-width:540px) { .svc-page .svc-modal .svc-fields { grid-template-columns:1fr; } .svc-modal-body,.svc-modal-head { padding:18px; } }
</style>

<div class="svc-page">
    <section class="welcome-row svc-heading">
        <div>
            <div class="eyebrow">PUBLIC HEALTH PROGRAMS</div>
            <h1>Health Services</h1>
            <p>Manage the public health service directory.</p>
        </div>
        <?php if ($canManage): ?>
            <button type="button" class="btn btn-primary" id="svcAdd"><i class="fa-solid fa-plus"></i> Add Service</button>
        <?php endif; ?>
    </section>

    <p class="svc-note"><i class="fa-solid fa-circle-info"></i> Saved changes appear on the guest portal when refreshed.</p>

    <?php if ($success): ?><div class="notice-banner" role="status"><?= commEscape($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= commEscape($error) ?></div><?php endif; ?>

    <div class="svc-grid">
        <?php foreach ($rows as $r): ?>
            <article class="panel svc-card">
                <div class="svc-top">
                    <span class="svc-icon"><i class="fa-solid <?= commEscape($r['icon'] ?: 'fa-heart-pulse') ?>"></i></span>
                    <span class="svc-pill <?= $r['status'] === 'Scheduled' ? 'scheduled' : '' ?>"><?= commEscape($r['status']) ?></span>
                </div>
                <h3><?= commEscape($r['service_name']) ?></h3>
                <p class="svc-description"><?= commEscape($r['description']) ?></p>
                <p class="svc-schedule"><i class="fa-regular fa-clock"></i> <?= commEscape($r['schedule'] ?: 'Contact health center') ?></p>

                <?php if ($canManage): ?>
                    <div class="svc-actions">
                        <button type="button" class="svc-edit" data-service="<?= commEscape(json_encode(array_intersect_key($r, array_flip(['id', 'service_name', 'description', 'schedule', 'status', 'icon'])), JSON_INVALID_UTF8_SUBSTITUTE)) ?>">
                            <i class="fa-solid fa-pen"></i> Edit
                        </button>
                        <form method="post" action="community.php?tab=services" onsubmit="return confirm('Delete this health service from the public directory?');">
                            <input type="hidden" name="csrf_token" value="<?= commEscape($csrf) ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                            <button type="submit" class="svc-delete"><i class="fa-solid fa-trash"></i> Delete</button>
                        </form>
                    </div>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
        <?php if (!$rows): ?><div class="panel svc-card">No health services yet.</div><?php endif; ?>
    </div>

    <?php if ($canManage): ?>
        <dialog id="svcModal" class="svc-modal" aria-labelledby="svcModalTitle">
            <div class="svc-modal-head">
                <div><h2 id="svcModalTitle">Edit Health Service</h2><p>Manage information displayed on the guest portal.</p></div>
                <button type="button" class="svc-close" aria-label="Close" data-svc-close><i class="fa-solid fa-xmark"></i></button>
            </div>
            <form method="post" action="community.php?tab=services" id="svcModalForm">
                <input type="hidden" name="csrf_token" value="<?= commEscape($csrf) ?>">
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="id" value="">
                <div class="svc-modal-body">
                    <div class="svc-fields">
                        <label class="svc-wide">Service name<input name="service_name" required autofocus placeholder="e.g. Dental Consultation"></label>
                        <label class="svc-wide">Description<textarea name="description" rows="4" required placeholder="Describe the health service"></textarea></label>
                        <label class="svc-wide">Schedule<input name="schedule" placeholder="e.g. Monday–Friday, 8 AM–4 PM"></label>
                        <label>Availability<select name="status"><?php foreach ($statuses as $s): ?><option value="<?= commEscape($s) ?>"><?= commEscape($s) ?></option><?php endforeach; ?></select></label>
                        <label>Service icon<select name="icon"><?php foreach ($icons as $key => $label): ?><option value="<?= commEscape($key) ?>"><?= commEscape($label) ?></option><?php endforeach; ?></select></label>
                    </div>
                </div>
                <div class="svc-modal-footer">
                    <button type="button" class="btn btn-secondary" data-svc-close>Cancel</button>
                    <button type="submit" class="btn btn-primary" id="svcSave">Save Changes</button>
                </div>
            </form>
        </dialog>

        <script>
        (() => {
            const modal = document.getElementById('svcModal');
            const form = document.getElementById('svcModalForm');
            const fields = form.elements;

            function openService(record = null) {
                form.reset();
                fields.namedItem('action').value = record ? 'edit' : 'add';
                fields.namedItem('id').value = record?.id ?? '';
                for (const key of ['service_name', 'description', 'schedule', 'status', 'icon']) {
                    if (record && record[key] != null) {
                        const field = fields.namedItem(key);
                        if (field.tagName === 'SELECT' && !Array.from(field.options).some(o => o.value === String(record[key]))) continue;
                        field.value = record[key];
                    }
                }
                document.getElementById('svcModalTitle').textContent = record ? 'Edit Health Service' : 'Add Health Service';
                document.getElementById('svcSave').textContent = record ? 'Save Changes' : 'Add Service';
                modal.showModal();
            }

            document.getElementById('svcAdd')?.addEventListener('click', () => openService());
            document.querySelectorAll('.svc-edit').forEach(btn => btn.addEventListener('click', () => openService(JSON.parse(btn.dataset.service))));
            modal.querySelectorAll('[data-svc-close]').forEach(btn => btn.addEventListener('click', () => modal.close()));
        })();
        </script>
    <?php endif; ?>
</div>
<?php

/* =========================================================
   TAB 2: ANNOUNCEMENTS (community.php?tab=announcements)
========================================================= */
} elseif ($tab === 'announcements') {

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$canManage) {
            http_response_code(403);
            exit('Access denied.');
        }

        $token = $_POST['csrf_token'] ?? '';
        if (!is_string($token) || !hash_equals($csrf, $token)) {
            $error = 'Invalid request. Please refresh the page.';
        } else {
            $action = $_POST['action'] ?? 'publish';
            try {
                if ($action === 'delete') {
                    $delId = (int) ($_POST['id'] ?? 0);
                    if ($delId > 0) {
                        $pdo->prepare('DELETE FROM announcements WHERE id = ?')->execute([$delId]);
                    }
                    header('Location: community.php?tab=announcements&deleted=1');
                    exit;
                }

                $title = trim((string) ($_POST['title'] ?? ''));
                $body = trim((string) ($_POST['body'] ?? ''));
                $pubDate = !empty($_POST['publish_date']) ? $_POST['publish_date'] : date('Y-m-d');

                if ($title === '' || $body === '') {
                    $error = 'Please enter both title and announcement details.';
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO announcements (title, body, publish_date, status)
                        VALUES (?, ?, ?, 'Published')
                    ");
                    $stmt->execute([$title, $body, $pubDate]);

                    header('Location: community.php?tab=announcements&saved=1');
                    exit;
                }
            } catch (Throwable $e) {
                error_log('Announcement error: ' . $e->getMessage());
                $error = 'Unable to save announcement. Please try again.';
            }
        }
    }

    $rows = $pdo->query("SELECT * FROM announcements ORDER BY publish_date DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);

    render_header('Announcements');
?>
<section class="welcome-row">
    <div>
        <div class="eyebrow">COMMUNITY COMMUNICATION</div>
        <h1>Announcements</h1>
        <p>Publish verified health center schedules, programs, and advisories.</p>
    </div>

    <?php if ($canManage): ?>
        <button class="btn btn-primary" type="button" onclick="document.getElementById('announcementForm').classList.toggle('hidden')">
            <i class="fa-solid fa-plus"></i> New announcement
        </button>
    <?php endif; ?>
</section>

<?php if (isset($_GET['saved'])): ?>
    <div class="alert alert-success">Announcement published.</div>
<?php endif; ?>

<?php if (isset($_GET['deleted'])): ?>
    <div class="alert alert-success">Announcement removed.</div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger"><?= commEscape($error) ?></div>
<?php endif; ?>

<?php if ($canManage): ?>
<div class="panel form-panel hidden" id="announcementForm">
    <h3>Create announcement</h3>
    <form method="post" action="community.php?tab=announcements" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?= commEscape($csrf) ?>">
        <input type="hidden" name="action" value="publish">

        <div>
            <label>Title</label>
            <input type="text" name="title" required>
        </div>

        <div>
            <label>Publish date</label>
            <input type="date" name="publish_date" value="<?= date('Y-m-d') ?>">
        </div>

        <div class="full-field">
            <label>Announcement details</label>
            <textarea name="body" rows="4" required></textarea>
        </div>

        <div class="full-field">
            <button type="submit" class="btn btn-primary">Publish</button>
        </div>
    </form>
</div>
<?php endif; ?>

<div class="announcement-grid">
    <?php foreach ($rows as $r): ?>
        <article class="panel announcement-card">
            <span class="announcement-icon"><i class="fa-solid fa-bullhorn"></i></span>
            <small><?= date('F d, Y', strtotime((string) $r['publish_date'])) ?></small>
            <h3><?= commEscape($r['title']) ?></h3>
            <p><?= nl2br(commEscape($r['body'])) ?></p>
            <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-top:12px;">
                <span class="status approved"><?= commEscape($r['status']) ?></span>
                <?php if ($canManage && isset($r['id'])): ?>
                    <form method="post" action="community.php?tab=announcements" onsubmit="return confirm('Delete this announcement?');">
                        <input type="hidden" name="csrf_token" value="<?= commEscape($csrf) ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                        <button type="submit" class="btn btn-secondary btn-small">Delete</button>
                    </form>
                <?php endif; ?>
            </div>
        </article>
    <?php endforeach; ?>

    <?php if (!$rows): ?>
        <div class="panel empty-state">No announcements yet.</div>
    <?php endif; ?>
</div>
<?php
}

render_footer();