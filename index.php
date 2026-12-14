<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/layout.php';

require_login();
$pdo = staff_db();

$tab = $_GET['tab'] ?? 'overview';
if (!in_array($tab, ['overview', 'map', 'summary'], true)) {
    $tab = 'overview';
}

function scalar_count(PDO $pdo, string $sql): int
{
    try {
        return (int) $pdo->query($sql)->fetchColumn();
    } catch (Throwable $e) {
        error_log('Dashboard scalar query error: ' . $e->getMessage());
        return 0;
    }
}

$pageTitles = [
    'overview' => 'Dashboard',
    'map'      => 'Illness Mapping',
    'summary'  => 'Summary Reports',
];

render_header($pageTitles[$tab]);

/* =========================================================
   TAB 1: DASHBOARD OVERVIEW (index.php)
========================================================= */
if ($tab === 'overview'):

    $residents = scalar_count($pdo, "SELECT COUNT(*) FROM residents");
    $reports   = scalar_count($pdo, "SELECT COUNT(*) FROM health_reports WHERE created_at >= CURRENT_DATE - INTERVAL '30 days'");
    $items     = scalar_count($pdo, "SELECT COUNT(*) FROM inventory");
    $alerts    = scalar_count($pdo, "SELECT COUNT(*) FROM inventory WHERE quantity <= reorder_level OR (expiry_date IS NOT NULL AND expiry_date <= CURRENT_DATE + INTERVAL '60 days')");
    $pending   = scalar_count($pdo, "SELECT COUNT(*) FROM health_reports WHERE status = 'Pending'");

    $purokReports = ['Purok 1' => 0, 'Purok 2' => 0, 'Purok 3' => 0];
    try {
        $stmt =$pdo->query("SELECT area, COUNT(*) AS total FROM health_reports WHERE area IN ('Purok 1', 'Purok 2', 'Purok 3') GROUP BY area");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {$purokReports[$row['area']] = (int)$row['total'];
        }
    } catch (Throwable $e) {}

    $recent =$pdo->query("
        SELECT report_type, area, status, created_at
        FROM health_reports
        ORDER BY created_at DESC, id DESC
        LIMIT 5
    ")->fetchAll(PDO::FETCH_ASSOC);

    $inventoryAlerts =$pdo->query("
        SELECT item_name, quantity, reorder_level, expiry_date
        FROM inventory
        WHERE quantity <= reorder_level
           OR (expiry_date IS NOT NULL AND expiry_date <= CURRENT_DATE + INTERVAL '60 days')
        ORDER BY expiry_date ASC NULLS LAST
        LIMIT 4
    ")->fetchAll(PDO::FETCH_ASSOC);

    $trendRows =$pdo->query("
        SELECT report_type, COUNT(*) AS total
        FROM health_reports
        WHERE created_at >= CURRENT_DATE - INTERVAL '6 months'
        GROUP BY report_type
        ORDER BY total DESC
        LIMIT 6
    ")->fetchAll(PDO::FETCH_ASSOC);

    $trendLabels = array_column($trendRows, 'report_type');
    $trendValues = array_map('intval', array_column($trendRows, 'total'));

    $monthRows =$pdo->query("
        SELECT
            TO_CHAR(created_at, 'Mon') AS month_label,
            COUNT(*) AS total
        FROM health_reports
        WHERE created_at >= CURRENT_DATE - INTERVAL '6 months'
        GROUP BY
            EXTRACT(YEAR FROM created_at),
            EXTRACT(MONTH FROM created_at),
            TO_CHAR(created_at, 'Mon')
        ORDER BY MIN(created_at)
    ")->fetchAll(PDO::FETCH_ASSOC);

    $monthLabels = array_column($monthRows, 'month_label');
    $monthValues = array_map('intval', array_column($monthRows, 'total'));
?>
<div class="dashboard-reference">
  <header class="dr-heading">
    <div>
      <div class="dr-eyebrow">AGAPBAYAN · COMMUNITY HEALTH</div>
      <h1>Population Health Overview</h1>
      <p>Monitor community health records, reports, and community resources.</p>
    </div>
    <a class="btn btn-primary dr-add" href="health-reports.php"><i class="fa-solid fa-plus"></i> Add health report</a>
  </header>

  <section class="dr-overview-grid">
    <div class="dr-stat-grid">
      <article class="dr-stat-card dr-green">
        <div class="dr-stat-top"><span class="dr-icon"><i class="fa-solid fa-users"></i></span><span class="dr-tag">Registry</span></div>
        <strong><?= number_format($residents) ?></strong>
        <b>Registered residents</b>
        <small>Records in the resident registry</small>
        <div class="dr-bars"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div>
      </article>
      <article class="dr-stat-card dr-red">
        <div class="dr-stat-top"><span class="dr-icon"><i class="fa-solid fa-notes-medical"></i></span><span class="dr-tag">Last 30 days</span></div>
        <strong><?= number_format($reports) ?></strong>
        <b>Health reports</b>
        <small><?= number_format($pending) ?> awaiting review</small>
        <div class="dr-bars"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div>
      </article>
      <article class="dr-stat-card dr-blue">
        <div class="dr-stat-top"><span class="dr-icon"><i class="fa-solid fa-boxes-stacked"></i></span><span class="dr-tag">Catalog</span></div>
        <strong><?= number_format($items) ?></strong>
        <b>Inventory items</b>
        <small>Medicines, vaccines &amp; supplies</small>
        <div class="dr-bars"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div>
      </article>
      <article class="dr-stat-card dr-amber">
        <div class="dr-stat-top"><span class="dr-icon"><i class="fa-solid fa-triangle-exclamation"></i></span><span class="dr-tag">Needs attention</span></div>
        <strong><?= number_format($alerts) ?></strong>
        <b>Inventory alerts</b>
        <small>Low stock or approaching expiry</small>
        <div class="dr-bars"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div>
      </article>
    </div>

    <article class="panel dr-surveillance">
      <div class="panel-heading">
        <div><h3>Disease surveillance</h3><p>Monthly community health reports</p></div>
        <div class="dr-chart-key"><span><i class="dr-key-red"></i>Report volume</span><span><i class="dr-key-blue"></i>Monthly trend</span></div>
      </div>
      <div class="chart-wrap dr-big-chart"><canvas id="trendChart"></canvas></div>
      <script>window.trendData={labels:<?= json_encode($monthLabels) ?>,values:<?= json_encode($monthValues) ?>};</script>
      <div class="dr-chart-foot">
        <span>Based on recorded health reports</span>
        <a href="index.php?tab=summary">View summary <i class="fa-solid fa-arrow-right"></i></a>
      </div>
    </article>
  </section>

  <style>
  .dashboard-reference .dr-main-grid.dr-spacious {grid-template-columns:minmax(0,1fr);gap:18px;}
  .dashboard-reference .dr-spacious .dr-insight-cards {gap:14px;}
  .dashboard-reference .dr-spacious .dr-lower-grid {grid-template-columns:minmax(0,3fr) minmax(0,2fr);gap:18px;align-items:stretch;}
  .dashboard-reference .dr-spacious .panel {padding:20px;min-width:0;}
  .dashboard-reference .dr-spacious .dr-map-panel .dr-map-box {height:400px;min-height:400px;flex:none;}
  .dashboard-reference .dr-spacious .map-foot {flex-wrap:wrap;gap:10px 18px;}
  .dashboard-reference .dr-spacious .panel-heading {gap:12px;flex-wrap:wrap;margin-bottom:16px;}
  .dashboard-reference .dr-spacious .panel-heading h3 {font-size:14px;}
  .dashboard-reference .dr-spacious .panel-heading p {font-size:11px;}
  .dashboard-reference .dr-spacious .dr-data-table th,.dashboard-reference .dr-spacious .dr-data-table td {padding:12px 10px;font-size:11px;}
  .dashboard-reference .dr-spacious .dr-data-table {min-width:390px;}
  .dashboard-reference .dr-spacious .dr-watch-row {gap:10px;padding:12px 0;flex-wrap:wrap;}
  .dashboard-reference .dr-spacious .dr-watch-row > div {flex:1;min-width:100px;overflow-wrap:anywhere;}
  .dashboard-reference .dr-spacious .dr-watch-row b,.dashboard-reference .dr-spacious .dr-watch-row small,.dashboard-reference .dr-spacious .dr-watch-row em {font-size:11px;}
  .dashboard-reference .dr-spacious .dr-watch-row em {margin-left:auto;white-space:nowrap;}
  .dashboard-reference .dr-spacious .dr-category-area {margin:0;padding:0;border:0;}
  .dashboard-reference .dr-spacious .dr-donut-line {display:grid;grid-template-columns:minmax(0,220px) minmax(0,1fr);gap:24px;align-items:center;}
  .dashboard-reference .dr-spacious .dr-donut {position:relative;width:100%;height:180px;}
  .dashboard-reference .dr-spacious .legend-list {min-width:0;overflow-wrap:anywhere;}
  @media(max-width:1100px){.dashboard-reference .dr-spacious .dr-lower-grid{grid-template-columns:minmax(0,1fr);}}
  @media(max-width:600px){.dashboard-reference .dr-spacious .dr-donut-line{grid-template-columns:minmax(0,1fr);}.dashboard-reference .dr-spacious .dr-map-panel .dr-map-box{height:300px;min-height:300px;}.dashboard-reference .dr-spacious .panel{padding:14px;}.dashboard-reference .dr-spacious .map-note{margin-left:0;}}
  </style>

  <section class="dr-main-grid dr-spacious">
    <section class="dr-insight-cards">
      <article class="panel dr-mini-panel"><div class="dr-mini-head"><span>Report categories</span><i class="fa-solid fa-chart-pie"></i></div><strong><?= count($trendLabels) ?></strong><p>Most frequently recorded concerns</p><a href="health-reports.php">View reports <i class="fa-solid fa-arrow-right"></i></a></article>
      <article class="panel dr-mini-panel"><div class="dr-mini-head"><span>Pending reviews</span><i class="fa-regular fa-clock"></i></div><strong><?= number_format($pending) ?></strong><p>Reports awaiting review</p><a href="health-reports.php">Review reports <i class="fa-solid fa-arrow-right"></i></a></article>
      <article class="panel dr-mini-panel"><div class="dr-mini-head"><span>Inventory alerts</span><i class="fa-solid fa-capsules"></i></div><strong><?= number_format($alerts) ?></strong><p>Items needing attention</p><a href="inventory.php">Manage stock <i class="fa-solid fa-arrow-right"></i></a></article>
    </section>

    <article class="panel dr-map-panel">
      <div class="panel-heading">
        <div><h3>Community risk map</h3><p>Report locations · Barangay San Francisco</p></div>
        <a class="text-link" href="index.php?tab=map">Open map <i class="fa-solid fa-arrow-right"></i></a>
      </div>
      <div id="dashboardMap" class="map-box dr-map-box"></div>
      <script>window.purokData = <?= json_encode($purokReports, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;</script>
      <div class="map-foot">
        <?php foreach ($purokReports as $purok =>$total): ?>
          <span>
            <i class="map-dot" style="background: <?= ['Purok 1' => '#3498db', 'Purok 2' => '#2ecc71', 'Purok 3' => '#f39c12'][$purok] ?>"></i>
            <?= htmlspecialchars($purok) ?>: <?= number_format($total) ?> reports
          </span>
        <?php endforeach; ?>
        <span class="map-note">Based on recorded reports</span>
      </div>
    </article>

    <section class="dr-lower-grid">
      <article class="panel dr-recent-panel">
        <div class="panel-heading"><div><h3>Recent community reports</h3><p>Latest submissions for review</p></div><a class="text-link" href="health-reports.php">See all</a></div>
        <div class="table-responsive"><table class="data-table dr-data-table"><thead><tr><th>Report</th><th>Area</th><th>Date</th><th>Status</th></tr></thead><tbody>
        <?php if (!$recent): ?><tr><td colspan="4" class="empty-state">No reports recorded yet.</td></tr><?php endif; ?>
        <?php foreach ($recent as $r): ?><tr><td><b><?= htmlspecialchars($r['report_type']) ?></b></td><td><?= htmlspecialchars($r['area'] ?: 'Not specified') ?></td><td><?= date('M d, Y', strtotime($r['created_at'])) ?></td><td><span class="status <?= strtolower(htmlspecialchars($r['status'])) ?>"><?= htmlspecialchars($r['status']) ?></span></td></tr><?php endforeach; ?>
        </tbody></table></div>
      </article>

      <article class="panel dr-watch-panel">
        <div class="panel-heading"><div><h3>Inventory watchlist</h3><p>Stock and expiry reminders</p></div><a class="text-link" href="inventory.php">Manage</a></div>
        <div class="dr-watch-list">
        <?php if (!$inventoryAlerts): ?><div class="empty-state">No items need attention.</div><?php endif; ?>
        <?php foreach ($inventoryAlerts as $it): ?><?php $low = $it['quantity'] <=$it['reorder_level']; ?><div class="dr-watch-row"><span class="dr-watch-icon <?= $low ? 'low' : 'expiry' ?>"><i class="fa-solid fa-capsules"></i></span><div><b><?= htmlspecialchars($it['item_name']) ?></b><small><?= (int)$it['quantity'] ?> in stock · Expires <?= $it['expiry_date'] ? date('M Y', strtotime($it['expiry_date'])) : 'Not set' ?></small></div><em><?=$low ? 'Low stock' : 'Check expiry' ?></em></div><?php endforeach; ?>
        </div>
      </article>
    </section>

    <article class="panel dr-category-panel">
      <div class="dr-category-area">
        <div class="dr-category-title"><b>Report category distribution</b><span>Last 6 months</span></div>
        <div class="dr-donut-line"><div class="dr-donut"><canvas id="categoryChart"></canvas></div><div class="legend-list" id="categoryLegend"></div></div>
      </div>
      <script>window.categoryData={labels:<?= json_encode($trendLabels) ?>,values:<?= json_encode($trendValues) ?>};</script>
    </article>
  </section>
</div>

<?php
/* =========================================================
   TAB 2: ILLNESS MAPPING (index.php?tab=map)
========================================================= */
elseif ($tab === 'map'):

    $rows =$pdo->query("
        SELECT id, report_type, area, description, created_at
        FROM health_reports
        WHERE area IN ('Purok 1', 'Purok 2', 'Purok 3')
        ORDER BY created_at DESC, id DESC
        LIMIT 100
    ")->fetchAll(PDO::FETCH_ASSOC);

    $purokReports = ['Purok 1' => 0, 'Purok 2' => 0, 'Purok 3' => 0];
    foreach ($pdo->query("SELECT area, COUNT(*) AS total FROM health_reports WHERE area IN ('Purok 1', 'Purok 2', 'Purok 3') GROUP BY area") as $row) {$purokReports[$row['area']] = (int)$row['total'];
    }
?>
<section class="welcome-row">
    <div>
        <div class="eyebrow">GEOGRAPHIC MONITORING</div>
        <h1>Illness &amp; community mapping</h1>
        <p>Explore report locations by barangay area. Exact household locations are intentionally not displayed.</p>
    </div>
    <span class="tiny-tag">Privacy-aware map</span>
</section>

<div class="notice-banner">
    <i class="fa-solid fa-location-dot"></i>
    <div>
        <b>Illustrative map data</b>
        <p>The pins below use sample coordinates for demonstration. Replace them with approved, generalized area coordinates; do not map identifiable patient addresses.</p>
    </div>
</div>

<div class="panel">
    <div class="panel-heading">
        <div>
            <h3>Community health map</h3>
            <p>Sample area markers for Barangay San Francisco, Santo Tomas, Batangas</p>
        </div>
    </div>

    <div id="fullMap" class="map-box map-large"></div>
    <script>window.purokData = <?= json_encode($purokReports, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>

    <div class="map-foot" style="flex-wrap:wrap;gap:12px 20px">
        <?php foreach ($purokReports as $area =>$total): ?>
            <span><?= htmlspecialchars($area) ?>: <?= number_format($total) ?> reports</span>
        <?php endforeach; ?>
        <span>Click a purok to view its report count.</span>
    </div>
</div>

<div class="panel">
    <div class="panel-heading">
        <div>
            <h3>Recent mapped reports</h3>
            <p>Area-level records only · Purok 1–3 · Latest 100 reports</p>
        </div>
    </div>

    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Category</th>
                    <th>Area</th>
                    <th>Recorded</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$rows): ?><tr><td colspan="3">No mapped reports yet.</td></tr><?php endif; ?>
                <?php foreach ($rows as$r): ?>
                    <tr>
                        <td><?= htmlspecialchars($r['report_type']) ?></td>
                        <td><?= htmlspecialchars($r['area']) ?></td>
                        <td><?= date('M d, Y', strtotime($r['created_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php
/* =========================================================
   TAB 3: SUMMARY REPORTS (index.php?tab=summary)
========================================================= */
elseif ($tab === 'summary'):

    $counts =$pdo->query("
        SELECT report_type, COUNT(*) AS total
        FROM health_reports
        GROUP BY report_type
        ORDER BY total DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $inventory =$pdo->query("
        SELECT category, COUNT(*) AS items, COALESCE(SUM(quantity), 0) AS units
        FROM inventory
        GROUP BY category
        ORDER BY category
    ")->fetchAll(PDO::FETCH_ASSOC);
?>
<section class="welcome-row">
    <div>
        <div class="eyebrow">DOCUMENTATION &amp; EXPORT</div>
        <h1>Health center reports</h1>
        <p>Printable summaries of recorded health concerns and inventory.</p>
    </div>

    <button class="btn btn-primary" onclick="window.print()">
        <i class="fa-solid fa-download"></i> Print / Save PDF
    </button>
</section>

<div class="dashboard-grid">
    <article class="panel">
        <div class="panel-heading">
            <div><h3>Health reports by category</h3><p>Current database totals</p></div>
        </div>
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>Category</th><th>Total reports</th></tr></thead>
                <tbody>
                    <?php if (!$counts): ?><tr><td colspan="2">No health reports recorded yet.</td></tr><?php endif; ?>
                    <?php foreach ($counts as$r): ?>
                        <tr>
                            <td><?= htmlspecialchars($r['report_type']) ?></td>
                            <td><b><?= (int) $r['total'] ?></b></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </article>

    <article class="panel">
        <div class="panel-heading">
            <div><h3>Inventory summary</h3><p>Current stock by category</p></div>
        </div>
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>Category</th><th>Items</th><th>Units</th></tr></thead>
                <tbody>
                    <?php if (!$inventory): ?><tr><td colspan="3">No inventory records yet.</td></tr><?php endif; ?>
                    <?php foreach ($inventory as$r): ?>
                        <tr>
                            <td><?= htmlspecialchars($r['category']) ?></td>
                            <td><?= (int) $r['items'] ?></td>
                            <td><?= (int) $r['units'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </article>
</div>
<?php
endif;

render_footer();