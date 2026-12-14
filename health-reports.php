<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/layout.php';

require_login();
$pdo = staff_db();

$user = current_user();
$userId = (int) ($user['id'] ?? 0);
$canUpdate = in_array($user['role'] ?? '', ['admin', 'health_worker'], true);

if (empty($_SESSION['reports_csrf'])) {
    $_SESSION['reports_csrf'] = bin2hex(random_bytes(32));
}

$success = '';
$error = '';

// ==========================================
// HANDLE FORM SUBMISSIONS
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';

    if (!is_string($token) || !hash_equals($_SESSION['reports_csrf'], $token)) {
        $error = 'Invalid request. Please refresh the page.';
    } elseif (!$canUpdate) {
        $error = 'You do not have permission to modify reports.';
    } else {
        $action = $_POST['action'] ?? '';

        try {
            if ($action === 'add_report') {
                $reportType = trim($_POST['report_type'] ?? '');
                $area = trim($_POST['area'] ?? '');
                $description = trim($_POST['description'] ?? '');
                $reportSource = trim($_POST['report_source'] ?? 'Health worker');

                $stmt = $pdo->prepare("
                    CALL public.sp_create_health_report(
                        CAST(? AS VARCHAR),
                        CAST(? AS VARCHAR),
                        CAST(? AS TEXT),
                        CAST(? AS VARCHAR)
                    )
                ");
                $stmt->execute([$reportType, $area, $description, $reportSource]);

                header('Location: health-reports.php?saved=1');
                exit;
            } elseif ($action === 'update_status') {
                $reportId = (int) ($_POST['report_id'] ?? 0);
                $newStatus = trim($_POST['status'] ?? '');
                $notes = trim($_POST['resolution_notes'] ?? '');

                $stmt = $pdo->prepare("
                    CALL public.sp_update_report_status(
                        CAST(? AS INTEGER),
                        CAST(? AS VARCHAR),
                        CAST(? AS TEXT),
                        CAST(? AS INTEGER)
                    )
                ");
                $stmt->execute([$reportId, $newStatus, $notes, $userId]);

                header('Location: health-reports.php?updated=1&page=' . max(1, (int) ($_GET['page'] ?? 1)));
                exit;
            } else {
                $error = 'Invalid action.';
            }
        } catch (Throwable $e) {
            error_log('Community report error: ' . $e->getMessage());
            $error = 'Unable to process the report. Please check the required fields.';
        }
    }
}

// ==========================================
// PAGINATION & NOTIFICATION LINK LOOKUP
// ==========================================
$perPage = 100;
$page = max(1, (int) ($_GET['page'] ?? 1));

$totalReports = (int) $pdo->query("SELECT public.count_community_reports('', '', '')")->fetchColumn();
$totalPages = max(1, (int) ceil($totalReports / $perPage));
$page = min($page, $totalPages);

$linkedReportId = max(0, (int) ($_GET['report_id'] ?? 0));
if ($linkedReportId > 0) {
    $locate = $pdo->prepare("SELECT public.get_report_position(CAST(? AS INTEGER))");
    $locate->execute([$linkedReportId]);
    $position = $locate->fetchColumn();

    if ($position !== null && $position !== false) {
        $page = min($totalPages, 1 + intdiv((int) $position, $perPage));
    }
}

$offset = ($page - 1) * $perPage;

$stmt = $pdo->prepare("
    SELECT *
    FROM public.get_community_reports(
        CAST(? AS TEXT),
        CAST(? AS VARCHAR),
        CAST(? AS VARCHAR),
        CAST(? AS INTEGER),
        CAST(? AS INTEGER)
    )
");
$stmt->execute(['', '', '', $perPage, $offset]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$showingFrom = $totalReports > 0 ? $offset + 1 : 0;
$showingTo = min($offset + $perPage, $totalReports);

// ==========================================
// STATUS TOTALS & HISTORY
// ==========================================
$statusCounts = [
    'Pending'  => 0,
    'Reviewed' => 0,
    'Resolved' => 0,
    'Rejected' => 0,
];

$countRows = $pdo->query("SELECT * FROM public.get_report_status_counts()")->fetchAll(PDO::FETCH_ASSOC);
foreach ($countRows as $countRow) {
    if (isset($statusCounts[$countRow['status']])) {
        $statusCounts[$countRow['status']] = (int) $countRow['total'];
    }
}

$historyByReport = [];
if (!empty($rows)) {
    $historyStmt = $pdo->prepare("SELECT * FROM public.get_report_history(CAST(? AS INTEGER))");
    foreach ($rows as $row) {
        $rId = (int) $row['id'];
        $historyStmt->execute([$rId]);
        $historyByReport[$rId] = $historyStmt->fetchAll(PDO::FETCH_ASSOC);
        $historyStmt->closeCursor();
    }
}

render_header('Community Reports');
?>

<section class="welcome-row">
    <div>
        <div class="eyebrow">COMMUNITY MONITORING</div>
        <h1>Community reports</h1>
        <p>Review, monitor, and update community health concerns.</p>
    </div>

    <?php if ($canUpdate): ?>
        <button class="btn btn-primary" type="button" onclick="document.getElementById('reportForm').classList.toggle('hidden')">
            <i class="fa-solid fa-plus"></i> New report
        </button>
    <?php endif; ?>
</section>

<?php if (isset($_GET['saved'])): ?>
    <div class="alert alert-success">Report saved successfully.</div>
<?php endif; ?>

<?php if (isset($_GET['updated'])): ?>
    <div class="alert alert-success">Report status updated successfully.</div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<div class="report-status-summary">
    <div class="panel"><span>Total Reports</span><strong><?= number_format($totalReports) ?></strong></div>
    <div class="panel"><span>Pending</span><strong><?= number_format($statusCounts['Pending']) ?></strong></div>
    <div class="panel"><span>Reviewed</span><strong><?= number_format($statusCounts['Reviewed']) ?></strong></div>
    <div class="panel"><span>Resolved</span><strong><?= number_format($statusCounts['Resolved']) ?></strong></div>
    <div class="panel"><span>Rejected</span><strong><?= number_format($statusCounts['Rejected']) ?></strong></div>
</div>

<?php if ($canUpdate): ?>
<div class="panel form-panel hidden" id="reportForm">
    <h3>Add a community report</h3>
    <form method="POST" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['reports_csrf']) ?>">
        <input type="hidden" name="action" value="add_report">

        <div>
            <label>Report category</label>
            <select name="report_type" required>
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

        <div>
            <label>Area / Purok</label>
            <select name="area" required>
                <option value="">Select purok</option>
                <option>Purok 1</option>
                <option>Purok 2</option>
                <option>Purok 3</option>
            </select>
        </div>

        <div>
            <label>Report source</label>
            <select name="report_source">
                <option>Health worker</option>
                <option>Resident report</option>
                <option>Community observation</option>
            </select>
        </div>

        <div class="full-field">
            <label>Description</label>
            <textarea name="description" rows="3" required></textarea>
        </div>

        <div class="full-field">
            <button type="submit" class="btn btn-primary">Save report</button>
        </div>
    </form>
</div>
<?php endif; ?>

<div class="panel">
    <div class="panel-heading">
        <div>
            <h3>Recorded reports</h3>
            <p>Total reports: <strong><?= number_format($totalReports) ?></strong></p>
        </div>
        <input class="table-search" id="tableSearch" placeholder="Search current page...">
    </div>

    <div class="reports-summary">
        Showing <?= number_format($showingFrom) ?> to <?= number_format($showingTo) ?> of <?= number_format($totalReports) ?> reports
    </div>

    <div class="table-responsive">
        <table class="data-table searchable">
            <thead>
                <tr>
                    <th>Report ID</th>
                    <th>Category</th>
                    <th>Area</th>
                    <th>Description</th>
                    <th>Source</th>
                    <th>Date</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($rows)): ?>
                <tr><td colspan="8" style="text-align:center;">No community reports recorded yet.</td></tr>
            <?php else: ?>
                <?php foreach ($rows as $r): ?>
                    <?php
                    $reportHistory = $historyByReport[$r['id']] ?? [];
                    $modalData = [
                        'id' => $r['id'],
                        'type' => $r['report_type'],
                        'area' => $r['area'],
                        'description' => $r['description'],
                        'source' => $r['report_source'],
                        'date' => date('M d, Y h:i A', strtotime((string) $r['created_at'])),
                        'status' => $r['status'],
                        'notes' => $r['resolution_notes'] ?? '',
                        'history' => array_map(static function ($h) {
                            return [
                                'old' => $h['old_status'],
                                'new' => $h['new_status'],
                                'notes' => $h['notes'] ?? '',
                                'user' => $h['user_name'] ?? 'Unknown user',
                                'date' => date('M d, Y h:i A', strtotime((string) $h['created_at'])),
                            ];
                        }, $reportHistory),
                    ];
                    ?>
                    <tr>
                        <td>#<?= (int) $r['id'] ?></td>
                        <td><b><?= htmlspecialchars($r['report_type']) ?></b></td>
                        <td><?= htmlspecialchars($r['area']) ?></td>
                        <td><?= htmlspecialchars($r['description']) ?></td>
                        <td><?= htmlspecialchars($r['report_source'] ?? '') ?></td>
                        <td><?= date('M d, Y', strtotime((string) $r['created_at'])) ?></td>
                        <td><span class="status <?= strtolower(htmlspecialchars($r['status'] ?? 'pending')) ?>"><?= htmlspecialchars($r['status'] ?? 'Pending') ?></span></td>
                        <td>
                            <button
                                type="button"
                                class="btn btn-primary report-view-btn"
                                data-report-id="<?= (int) $r['id'] ?>"
                                data-report="<?= htmlspecialchars(json_encode($modalData, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG), ENT_QUOTES, 'UTF-8') ?>"
                            >View / Update</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalPages > 1): ?>
        <div class="reports-pagination">
            <?php if ($page > 1): ?>
                <a href="?page=<?= $page - 1 ?>" class="btn btn-secondary"><i class="fa-solid fa-chevron-left"></i> Previous</a>
            <?php endif; ?>
            <span>Page <?= number_format($page) ?> of <?= number_format($totalPages) ?></span>
            <?php if ($page < $totalPages): ?>
                <a href="?page=<?= $page + 1 ?>" class="btn btn-primary">Next <i class="fa-solid fa-chevron-right"></i></a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<div class="report-modal" id="reportModal" aria-hidden="true">
    <div class="report-modal-backdrop" data-close-modal></div>
    <div class="report-modal-card" role="dialog" aria-modal="true" aria-labelledby="modalReportTitle">
        <div class="report-modal-header">
            <div>
                <span class="eyebrow">COMMUNITY REPORT</span>
                <h2 id="modalReportTitle">Report Details</h2>
            </div>
            <button type="button" class="report-modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <div class="report-modal-body">
            <div class="report-detail-grid">
                <div><small>Category</small><strong id="modalType"></strong></div>
                <div><small>Area / Purok</small><strong id="modalArea"></strong></div>
                <div><small>Report source</small><strong id="modalSource"></strong></div>
                <div><small>Date reported</small><strong id="modalDate"></strong></div>
                <div><small>Current status</small><strong id="modalCurrentStatus"></strong></div>
            </div>
            <div class="report-detail-description"><small>Description</small><p id="modalDescription"></p></div>
            <div class="report-detail-description"><small>Previous notes</small><p id="modalPreviousNotes"></p></div>
            <div class="report-history"><h3>Status History</h3><div id="modalHistory"></div></div>

            <?php if ($canUpdate): ?>
                <form method="POST" class="report-update-form">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['reports_csrf']) ?>">
                    <input type="hidden" name="action" value="update_status">
                    <input type="hidden" name="report_id" id="modalReportId">

                    <label for="modalStatus">Update status</label>
                    <select name="status" id="modalStatus" required>
                        <option value="Pending">Pending</option>
                        <option value="Reviewed">Reviewed</option>
                        <option value="Resolved">Resolved</option>
                        <option value="Rejected">Rejected</option>
                    </select>

                    <label for="modalNotes">Resolution / Action Notes</label>
                    <textarea name="resolution_notes" id="modalNotes" rows="4" placeholder="Record the action taken, follow-up, or reason..."></textarea>
                    <p class="report-modal-hint">Notes are required when marking a report as Resolved or Rejected.</p>

                    <div class="report-modal-actions">
                        <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                        <button type="submit" class="btn btn-primary">Save Changes</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
(function () {
    const modal = document.getElementById('reportModal');
    if (!modal) return;

    const canUpdate = <?= $canUpdate ? 'true' : 'false' ?>;
    const setText = (id, value) => {
        const el = document.getElementById(id);
        if (el) el.textContent = value || 'Not provided';
    };

    function closeModal() {
        modal.classList.remove('active');
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('report-modal-open');
    }

    document.querySelectorAll('.report-view-btn').forEach(button => {
        button.addEventListener('click', () => {
            let report;
            try {
                report = JSON.parse(button.dataset.report);
            } catch (e) {
                alert('Unable to load report details.');
                return;
            }

            setText('modalReportTitle', 'Report #' + report.id);
            setText('modalType', report.type);
            setText('modalArea', report.area);
            setText('modalSource', report.source);
            setText('modalDate', report.date);
            setText('modalCurrentStatus', report.status);
            setText('modalDescription', report.description);
            setText('modalPreviousNotes', report.notes);

            const historyContainer = document.getElementById('modalHistory');
            historyContainer.replaceChildren();

            if (!report.history || report.history.length === 0) {
                const empty = document.createElement('p');
                empty.textContent = 'No status changes recorded yet.';
                historyContainer.appendChild(empty);
            } else {
                report.history.forEach(item => {
                    const entry = document.createElement('div');
                    entry.className = 'report-history-entry';
                    const title = document.createElement('strong');
                    title.textContent = item.old + ' → ' + item.new;
                    const details = document.createElement('small');
                    details.textContent = item.date + ' · ' + item.user;
                    const notes = document.createElement('p');
                    notes.textContent = item.notes || 'No notes provided.';
                    entry.append(title, details, notes);
                    historyContainer.appendChild(entry);
                });
            }

            if (canUpdate) {
                document.getElementById('modalReportId').value = report.id;
                document.getElementById('modalStatus').value = report.status;
                document.getElementById('modalNotes').value = report.notes || '';
            }

            modal.classList.add('active');
            modal.setAttribute('aria-hidden', 'false');
            document.body.classList.add('report-modal-open');
        });
    });

    const linkedId = new URLSearchParams(window.location.search).get('report_id');
    if (linkedId && /^\d+$/.test(linkedId)) {
        const linkedBtn = Array.from(document.querySelectorAll('.report-view-btn'))
            .find(b => b.dataset.reportId === linkedId);
        if (linkedBtn) linkedBtn.click();
    }

    modal.querySelectorAll('[data-close-modal]').forEach(btn => btn.addEventListener('click', closeModal));
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && modal.classList.contains('active')) closeModal();
    });
})();
</script>

<?php render_footer(); ?>