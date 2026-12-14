<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/layout.php';

require_login();
$pdo = staff_db();

$currentUserId = (int) (current_user()['id'] ?? 0);
$csrf = $_SESSION['inventory_csrf'] ??= bin2hex(random_bytes(32));

$error = '';

function inventoryRedirect(): void
{
    header('Location: inventory.php?saved=1');
    exit;
}

function refreshInventoryQuantity(PDO $pdo, int $inventoryId): void
{
    $stmt = $pdo->prepare("
        SELECT
            COALESCE(SUM(quantity), 0) AS total_quantity,
            MIN(CASE
                WHEN quantity > 0 AND expiry_date IS NOT NULL
                THEN expiry_date
            END) AS nearest_expiry
        FROM inventory_batches
        WHERE inventory_id = ?
    ");
    $stmt->execute([$inventoryId]);
    $data = $stmt->fetch(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        UPDATE inventory
        SET quantity = ?, expiry_date = ?, updated_at = NOW()
        WHERE id = ?
    ");
    $stmt->execute([
        (int) ($data['total_quantity'] ?? 0),
        $data['nearest_expiry'] ?? null,
        $inventoryId,
    ]);
}

// ==========================================
// CSV EXPORT
// ==========================================
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $stmt = $pdo->query("
        SELECT
            i.id, i.item_name, i.category, i.dosage_strength, i.unit,
            i.quantity, i.reorder_level, i.expiry_date, i.manufacturer, i.storage_location
        FROM inventory i
        ORDER BY i.item_name
    ");

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=agapbayan-inventory-' . date('Y-m-d') . '.csv');

    $output = fopen('php://output', 'w');
    fputcsv($output, [
        'ID', 'Item', 'Category', 'Dosage/Strength', 'Unit',
        'Quantity', 'Reorder Level', 'Nearest Expiry',
        'Manufacturer', 'Storage Location',
    ]);

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($output, $row);
    }

    fclose($output);
    exit;
}

// ==========================================
// HANDLE ACTIONS
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($csrf, (string) ($_POST['csrf_token'] ?? ''))) {
            throw new RuntimeException('Invalid request. Please refresh the page.');
        }

        $action = $_POST['action'] ?? '';

        // ADD ITEM
        if ($action === 'add_item') {
            $name = trim((string) ($_POST['item_name'] ?? ''));
            $category = (string) ($_POST['category'] ?? 'Medicine');
            $quantity = filter_var($_POST['quantity'] ?? 0, FILTER_VALIDATE_INT);
            $reorder = filter_var($_POST['reorder_level'] ?? 0, FILTER_VALIDATE_INT);
            $unit = trim((string) ($_POST['unit'] ?? 'Piece'));
            $batchNumber = trim((string) ($_POST['batch_number'] ?? ''));
            $expiry = !empty($_POST['expiry_date']) ? $_POST['expiry_date'] : null;

            if (
                $name === '' ||
                !in_array($category, ['Medicine', 'Vaccine', 'Medical supply'], true) ||
                $quantity === false || $quantity < 0 ||
                $reorder === false || $reorder < 0 ||
                $unit === ''
            ) {
                throw new RuntimeException('Please enter valid item information.');
            }

            $check = $pdo->prepare("SELECT id FROM inventory WHERE item_name = ? AND category = ? LIMIT 1");
            $check->execute([$name, $category]);
            if ($check->fetchColumn()) {
                throw new RuntimeException('This item already exists in the inventory. Please use the Restock function instead.');
            }

            if ($quantity > 0 && $batchNumber === '') {
                throw new RuntimeException('Batch number is required when adding an initial quantity.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                INSERT INTO inventory (
                    item_name, category, quantity, reorder_level, expiry_date,
                    description, dosage_strength, unit, manufacturer,
                    storage_location, storage_instructions
                ) VALUES (?, ?, 0, ?, NULL, ?, ?, ?, ?, ?, ?)
                RETURNING id
            ");
            $stmt->execute([
                $name,
                $category,
                $reorder,
                trim((string) ($_POST['description'] ?? '')),
                trim((string) ($_POST['dosage_strength'] ?? '')),
                $unit,
                trim((string) ($_POST['manufacturer'] ?? '')),
                trim((string) ($_POST['storage_location'] ?? '')),
                trim((string) ($_POST['storage_instructions'] ?? '')),
            ]);
            $itemId = (int) $stmt->fetchColumn();

            if ($quantity > 0) {
                $supplierId = !empty($_POST['supplier_id']) ? (int) $_POST['supplier_id'] : null;

                $stmt = $pdo->prepare("
                    INSERT INTO inventory_batches
                    (inventory_id, supplier_id, batch_number, quantity, expiry_date, received_at)
                    VALUES (?, ?, ?, ?, ?, CURRENT_DATE)
                    RETURNING id
                ");
                $stmt->execute([$itemId, $supplierId, $batchNumber, $quantity, $expiry]);
                $batchId = (int) $stmt->fetchColumn();

                $stmt = $pdo->prepare("
                    INSERT INTO inventory_transactions
                    (inventory_id, batch_id, supplier_id, user_id, transaction_type,
                     quantity, quantity_before, quantity_after, notes)
                    VALUES (?, ?, ?, ?, 'Opening Balance', ?, 0, ?, 'Initial inventory registration')
                ");
                $stmt->execute([
                    $itemId,
                    $batchId,
                    $supplierId,
                    $currentUserId ?: null,
                    $quantity,
                    $quantity,
                ]);
            }

            refreshInventoryQuantity($pdo, $itemId);
            $pdo->commit();
            inventoryRedirect();
        }

        // EDIT ITEM
        elseif ($action === 'edit_item') {
            $id = (int) ($_POST['item_id'] ?? 0);
            $name = trim((string) ($_POST['item_name'] ?? ''));
            $category = (string) ($_POST['category'] ?? '');
            $reorder = filter_var($_POST['reorder_level'] ?? 0, FILTER_VALIDATE_INT);

            if (
                $id <= 0 ||
                $name === '' ||
                !in_array($category, ['Medicine', 'Vaccine', 'Medical supply'], true) ||
                $reorder === false || $reorder < 0
            ) {
                throw new RuntimeException('Please enter valid item information.');
            }

            $stmt = $pdo->prepare("
                UPDATE inventory SET
                    item_name = ?, category = ?, reorder_level = ?, description = ?,
                    dosage_strength = ?, unit = ?, manufacturer = ?,
                    storage_location = ?, storage_instructions = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([
                $name,
                $category,
                $reorder,
                trim((string) ($_POST['description'] ?? '')),
                trim((string) ($_POST['dosage_strength'] ?? '')),
                trim((string) ($_POST['unit'] ?? 'Piece')),
                trim((string) ($_POST['manufacturer'] ?? '')),
                trim((string) ($_POST['storage_location'] ?? '')),
                trim((string) ($_POST['storage_instructions'] ?? '')),
                $id,
            ]);

            inventoryRedirect();
        }

        // RESTOCK
        elseif ($action === 'restock') {
            $id = (int) ($_POST['item_id'] ?? 0);
            $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
            $batchNumber = trim((string) ($_POST['batch_number'] ?? ''));
            $expiry = !empty($_POST['expiry_date']) ? $_POST['expiry_date'] : null;
            $supplierId = !empty($_POST['supplier_id']) ? (int) $_POST['supplier_id'] : null;

            if ($id <= 0 || $quantity === false || $quantity <= 0 || $batchNumber === '') {
                throw new RuntimeException('Enter a valid quantity and batch number.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("SELECT quantity FROM inventory WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $before = $stmt->fetchColumn();

            if ($before === false) {
                throw new RuntimeException('Inventory item not found.');
            }

            $stmt = $pdo->prepare("
                INSERT INTO inventory_batches
                (inventory_id, supplier_id, batch_number, quantity, expiry_date, received_at)
                VALUES (?, ?, ?, ?, ?, CURRENT_DATE)
                RETURNING id
            ");
            $stmt->execute([$id, $supplierId, $batchNumber, $quantity, $expiry]);
            $batchId = (int) $stmt->fetchColumn();

            $after = (int) $before + $quantity;

            $stmt = $pdo->prepare("
                INSERT INTO inventory_transactions
                (inventory_id, batch_id, supplier_id, user_id, transaction_type,
                 quantity, quantity_before, quantity_after, reference_no, notes)
                VALUES (?, ?, ?, ?, 'Restock', ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $id,
                $batchId,
                $supplierId,
                $currentUserId ?: null,
                $quantity,
                (int) $before,
                $after,
                trim((string) ($_POST['reference_no'] ?? '')),
                trim((string) ($_POST['notes'] ?? 'New stock received')),
            ]);

            refreshInventoryQuantity($pdo, $id);
            $pdo->commit();
            inventoryRedirect();
        }

        // STOCK OUT (FEFO)
        elseif ($action === 'stock_out') {
            $id = (int) ($_POST['item_id'] ?? 0);
            $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
            $reason = trim((string) ($_POST['notes'] ?? ''));

            if ($id <= 0 || $quantity === false || $quantity <= 0 || $reason === '') {
                throw new RuntimeException('Enter a valid quantity and reason for stock out.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("SELECT quantity FROM inventory WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $before = $stmt->fetchColumn();

            if ($before === false) {
                throw new RuntimeException('Inventory item not found.');
            }

            $stmt = $pdo->prepare("
                SELECT id, quantity, expiry_date
                FROM inventory_batches
                WHERE inventory_id = ?
                  AND quantity > 0
                  AND (expiry_date IS NULL OR expiry_date >= CURRENT_DATE)
                ORDER BY
                    CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END,
                    expiry_date ASC,
                    received_at ASC,
                    id ASC
                FOR UPDATE
            ");
            $stmt->execute([$id]);
            $batches = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $available = array_sum(array_column($batches, 'quantity'));
            if ($available < $quantity) {
                throw new RuntimeException('Insufficient non-expired stock. Available quantity: ' . $available);
            }

            $remaining = $quantity;
            $runningTotal = (int) $before;

            foreach ($batches as $batch) {
                if ($remaining <= 0) break;

                $take = min($remaining, (int) $batch['quantity']);
                $newBatchQty = (int) $batch['quantity'] - $take;
                $newTotal = $runningTotal - $take;

                $pdo->prepare("UPDATE inventory_batches SET quantity = ? WHERE id = ?")
                    ->execute([$newBatchQty, $batch['id']]);

                $pdo->prepare("
                    INSERT INTO inventory_transactions
                    (inventory_id, batch_id, user_id, transaction_type,
                     quantity, quantity_before, quantity_after, reference_no, notes)
                    VALUES (?, ?, ?, 'Stock Out', ?, ?, ?, ?, ?)
                ")->execute([
                    $id,
                    $batch['id'],
                    $currentUserId ?: null,
                    $take,
                    $runningTotal,
                    $newTotal,
                    trim((string) ($_POST['reference_no'] ?? '')),
                    $reason,
                ]);

                $runningTotal = $newTotal;
                $remaining -= $take;
            }

            refreshInventoryQuantity($pdo, $id);
            $pdo->commit();
            inventoryRedirect();
        }

        // STOCK ADJUSTMENT
        elseif ($action === 'adjust_stock') {
            $batchId = (int) ($_POST['batch_id'] ?? 0);
            $newQuantity = filter_var($_POST['new_quantity'] ?? null, FILTER_VALIDATE_INT);
            $reason = trim((string) ($_POST['notes'] ?? ''));

            if ($batchId <= 0 || $newQuantity === false || $newQuantity < 0 || $reason === '') {
                throw new RuntimeException('Enter a valid count and adjustment reason.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT b.*, i.quantity AS item_quantity
                FROM inventory_batches b
                JOIN inventory i ON i.id = b.inventory_id
                WHERE b.id = ?
                FOR UPDATE
            ");
            $stmt->execute([$batchId]);
            $batch = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$batch) {
                throw new RuntimeException('Batch not found.');
            }

            $oldBatchQty = (int) $batch['quantity'];
            $difference = $newQuantity - $oldBatchQty;

            if ($difference === 0) {
                throw new RuntimeException('The new quantity is the same as the recorded quantity.');
            }

            $pdo->prepare("UPDATE inventory_batches SET quantity = ? WHERE id = ?")
                ->execute([$newQuantity, $batchId]);

            $before = (int) $batch['item_quantity'];
            $after = $before + $difference;

            $pdo->prepare("
                INSERT INTO inventory_transactions
                (inventory_id, batch_id, user_id, transaction_type,
                 quantity, quantity_before, quantity_after, notes)
                VALUES (?, ?, ?, 'Adjustment', ?, ?, ?, ?)
            ")->execute([
                $batch['inventory_id'],
                $batchId,
                $currentUserId ?: null,
                abs($difference),
                $before,
                $after,
                $reason . ' (Batch count: ' . $oldBatchQty . ' to ' . $newQuantity . ')',
            ]);

            refreshInventoryQuantity($pdo, (int) $batch['inventory_id']);
            $pdo->commit();
            inventoryRedirect();
        }

        // ADD SUPPLIER
        elseif ($action === 'add_supplier') {
            $supplierName = trim((string) ($_POST['supplier_name'] ?? ''));
            if ($supplierName === '') {
                throw new RuntimeException('Supplier name is required.');
            }

            $pdo->prepare("
                INSERT INTO inventory_suppliers (supplier_name, contact_person, phone, email, address)
                VALUES (?, ?, ?, ?, ?)
            ")->execute([
                $supplierName,
                trim((string) ($_POST['contact_person'] ?? '')),
                trim((string) ($_POST['phone'] ?? '')),
                trim((string) ($_POST['email'] ?? '')),
                trim((string) ($_POST['address'] ?? '')),
            ]);

            inventoryRedirect();
        } else {
            throw new RuntimeException('Unknown inventory action.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($e instanceof PDOException && $e->getCode() === '23505') {
            $error = 'This item already exists in the inventory. Please use the Restock function instead.';
        } else {
            $error = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Something went wrong. Please check your database and try again.';
            error_log('Inventory action error: ' . $e->getMessage());
        }
    }
}

// ==========================================
// EXPIRY NOTIFICATIONS & DATA FETCH
// ==========================================
try {
    check_inventory_expiry_alerts($pdo);
} catch (Throwable $e) {
    error_log('Inventory expiration check failed: ' . $e->getMessage());
}

$rows = $pdo->query("
    SELECT
        i.*,
        COALESCE(b.total_quantity, i.quantity, 0) AS batch_quantity,
        COALESCE(b.nearest_expiry, i.expiry_date) AS nearest_expiry,
        COALESCE(b.batch_count, 0) AS batch_count
    FROM inventory i
    LEFT JOIN (
        SELECT
            inventory_id,
            SUM(quantity) AS total_quantity,
            MIN(CASE WHEN quantity > 0 AND expiry_date IS NOT NULL THEN expiry_date END) AS nearest_expiry,
            COUNT(*) AS batch_count
        FROM inventory_batches
        GROUP BY inventory_id
    ) b ON b.inventory_id = i.id
    ORDER BY i.item_name
")->fetchAll(PDO::FETCH_ASSOC);

$suppliers = $pdo->query("SELECT id, supplier_name FROM inventory_suppliers ORDER BY supplier_name")->fetchAll(PDO::FETCH_ASSOC);

$totalItems = count($rows);
$lowStock = 0;
$outOfStock = 0;
$expiringSoon = 0;
$expiredItems = 0;
$totalUnits = 0;

foreach ($rows as $item) {
    $qty = (int) $item['batch_quantity'];
    $totalUnits += $qty;

    if ($qty <= 0) {
        $outOfStock++;
    } elseif ($qty <= (int) $item['reorder_level']) {
        $lowStock++;
    }

    if (!empty($item['nearest_expiry'])) {
        $days = (int) floor((strtotime((string) $item['nearest_expiry']) - strtotime(date('Y-m-d'))) / 86400);
        if ($days < 0) {
            $expiredItems++;
        } elseif ($days <= 60) {
            $expiringSoon++;
        }
    }
}

$transactions = $pdo->query("
    SELECT t.*, i.item_name, b.batch_number, s.supplier_name
    FROM inventory_transactions t
    JOIN inventory i ON i.id = t.inventory_id
    LEFT JOIN inventory_batches b ON b.id = t.batch_id
    LEFT JOIN inventory_suppliers s ON s.id = t.supplier_id
    ORDER BY t.transaction_date DESC, t.id DESC
    LIMIT 100
")->fetchAll(PDO::FETCH_ASSOC);

$batches = $pdo->query("
    SELECT b.*, s.supplier_name
    FROM inventory_batches b
    LEFT JOIN inventory_suppliers s ON s.id = b.supplier_id
    ORDER BY b.inventory_id, b.expiry_date ASC NULLS LAST
")->fetchAll(PDO::FETCH_ASSOC);

$batchesByItem = [];
foreach ($batches as $batch) {
    $batchesByItem[$batch['inventory_id']][] = $batch;
}

render_header('Inventory');
?>

<section class="welcome-row">
    <div>
        <div class="eyebrow">RESOURCE MANAGEMENT</div>
        <h1>Medicine &amp; vaccine inventory</h1>
        <p>Manage supplies, monitor stock levels, and track expiration dates.</p>
    </div>

    <div class="inventory-top-actions">
        <button class="btn btn-secondary" type="button" onclick="openModal('supplierModal')">
            <i class="fa-solid fa-truck"></i> Add supplier
        </button>
        <button class="btn btn-primary" type="button" onclick="openModal('addItemModal')">
            <i class="fa-solid fa-plus"></i> Add item
        </button>
    </div>
</section>

<?php if (isset($_GET['saved'])): ?>
    <div class="alert alert-success">Inventory changes saved successfully.</div>
<?php endif; ?>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<div class="inventory-summary">
    <div class="panel"><span>Total Items</span><strong><?= number_format($totalItems) ?></strong><small>Registered products</small></div>
    <div class="panel"><span>Total Units</span><strong><?= number_format($totalUnits) ?></strong><small>Recorded batch quantities</small></div>
    <div class="panel"><span>Low Stock</span><strong class="warning-text"><?= number_format($lowStock) ?></strong><small>At or below reorder level</small></div>
    <div class="panel"><span>Expiring Soon</span><strong class="warning-text"><?= number_format($expiringSoon) ?></strong><small>Within 60 days</small></div>
    <div class="panel"><span>Out of Stock</span><strong class="danger-text"><?= number_format($outOfStock) ?></strong><small>No recorded quantity</small></div>
    <div class="panel"><span>Expired Items</span><strong class="danger-text"><?= number_format($expiredItems) ?></strong><small>Nearest batch expiry passed</small></div>
</div>

<div class="panel">
    <div class="panel-heading inventory-heading">
        <div>
            <h3>Inventory records</h3>
            <p><?= number_format($totalItems) ?> items listed</p>
        </div>

        <div class="inventory-filters">
            <input type="search" id="inventorySearch" class="table-search" placeholder="Search inventory...">
            <select id="categoryFilter">
                <option value="">All categories</option>
                <option value="Medicine">Medicine</option>
                <option value="Vaccine">Vaccine</option>
                <option value="Medical supply">Medical supply</option>
            </select>
            <select id="statusFilter">
                <option value="">All statuses</option>
                <option value="Low Stock">Low Stock</option>
                <option value="Out of Stock">Out of Stock</option>
                <option value="Expiring Soon">Expiring Soon</option>
                <option value="Expired">Expired</option>
                <option value="In Stock">In Stock</option>
            </select>
            <a class="btn btn-secondary" href="inventory.php?export=csv"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
        </div>
    </div>

    <div class="table-responsive">
        <table class="data-table" id="inventoryTable">
            <thead>
                <tr>
                    <th>Item</th>
                    <th>Category</th>
                    <th>Quantity</th>
                    <th>Reorder Level</th>
                    <th>Nearest Expiry</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="7" style="text-align:center;">No inventory items found.</td></tr>
            <?php endif; ?>

            <?php foreach ($rows as $r): ?>
                <?php
                    $qty = (int) $r['batch_quantity'];
                    $nearest = $r['nearest_expiry'];
                    $days = $nearest ? (int) floor((strtotime((string) $nearest) - strtotime(date('Y-m-d'))) / 86400) : null;

                    $stockStatus = $qty <= 0 ? 'Out of Stock' : ($qty <= (int) $r['reorder_level'] ? 'Low Stock' : 'In Stock');
                    $expiryStatus = $days === null ? '' : ($days < 0 ? 'Expired' : ($days <= 60 ? 'Expiring Soon' : ''));
                    $displayStatus = $expiryStatus ?: $stockStatus;

                    $detail = [
                        'id' => (int) $r['id'],
                        'item_name' => $r['item_name'],
                        'category' => $r['category'],
                        'quantity' => $qty,
                        'reorder_level' => (int) $r['reorder_level'],
                        'expiry_date' => $nearest,
                        'description' => $r['description'] ?? '',
                        'dosage_strength' => $r['dosage_strength'] ?? '',
                        'unit' => $r['unit'] ?? 'Piece',
                        'manufacturer' => $r['manufacturer'] ?? '',
                        'storage_location' => $r['storage_location'] ?? '',
                        'storage_instructions' => $r['storage_instructions'] ?? '',
                        'batches' => array_map(static function ($b) {
                            return [
                                'id' => (int) $b['id'],
                                'batch_number' => $b['batch_number'],
                                'quantity' => (int) $b['quantity'],
                                'expiry_date' => $b['expiry_date'],
                                'supplier' => $b['supplier_name'] ?? 'Not specified',
                            ];
                        }, $batchesByItem[$r['id']] ?? []),
                    ];
                ?>
                <tr data-category="<?= htmlspecialchars($r['category']) ?>" data-status="<?= htmlspecialchars($displayStatus) ?>">
                    <td>
                        <b><?= htmlspecialchars($r['item_name']) ?></b>
                        <?php if (!empty($r['dosage_strength'])): ?>
                            <small class="inventory-subtext"><?= htmlspecialchars($r['dosage_strength']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td><?= htmlspecialchars($r['category']) ?></td>
                    <td><?= number_format($qty) ?> <?= htmlspecialchars($r['unit'] ?? 'Piece') ?></td>
                    <td><?= number_format((int) $r['reorder_level']) ?></td>
                    <td><?= $nearest ? date('M d, Y', strtotime((string) $nearest)) : '—' ?></td>
                    <td>
                        <span class="status <?= $displayStatus === 'In Stock' ? 'approved' : (in_array($displayStatus, ['Expired', 'Out of Stock'], true) ? 'rejected' : 'pending') ?>">
                            <?= htmlspecialchars($displayStatus) ?>
                        </span>
                        <?php if ($stockStatus === 'Low Stock' && $expiryStatus !== ''): ?>
                            <small class="inventory-subtext">Also low stock</small>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="inventory-row-actions">
                            <button type="button" class="btn btn-secondary btn-small" onclick='showItemDetails(<?= json_encode($detail, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'>View</button>
                            <button type="button" class="btn btn-primary btn-small" onclick='openRestock(<?= json_encode(['id' => (int) $r['id'], 'name' => $r['item_name'], 'quantity' => $qty, 'reorder_level' => (int) $r['reorder_level'], 'expiry_date' => $nearest, 'unit' => $r['unit'] ?? 'Piece', 'category' => $r['category']], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'>Restock</button>
                            <button type="button" class="btn btn-secondary btn-small" onclick='openStockOut(<?= (int) $r['id'] ?>, <?= json_encode($r['item_name'], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Stock Out</button>
                            <button type="button" class="btn btn-secondary btn-small" onclick='openEdit(<?= json_encode($detail, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'>Edit</button>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p id="noInventoryResults" class="inventory-empty hidden">No matching inventory items.</p>
    </div>
</div>

<div class="panel inventory-history-panel">
    <div class="panel-heading">
        <div>
            <h3>Recent transaction history</h3>
            <p>Latest 100 inventory movements</p>
        </div>
    </div>
    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Item</th>
                    <th>Batch</th>
                    <th>Transaction</th>
                    <th>Quantity</th>
                    <th>Before</th>
                    <th>After</th>
                    <th>Notes</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$transactions): ?>
                <tr><td colspan="8" style="text-align:center;">No transactions recorded yet.</td></tr>
            <?php else: ?>
                <?php foreach ($transactions as $t): ?>
                    <tr>
                        <td><?= date('M d, Y h:i A', strtotime((string) $t['transaction_date'])) ?></td>
                        <td><?= htmlspecialchars($t['item_name']) ?></td>
                        <td><?= htmlspecialchars($t['batch_number'] ?? '—') ?></td>
                        <td><?= htmlspecialchars($t['transaction_type']) ?></td>
                        <td><?= number_format((int) $t['quantity']) ?></td>
                        <td><?= number_format((int) $t['quantity_before']) ?></td>
                        <td><?= number_format((int) $t['quantity_after']) ?></td>
                        <td><?= htmlspecialchars($t['notes'] ?? '—') ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- ADD ITEM MODAL -->
<div class="inventory-modal" id="addItemModal">
    <div class="inventory-modal-backdrop" onclick="closeModals()"></div>
    <div class="inventory-modal-card">
        <div class="inventory-modal-header">
            <h2>Add inventory item</h2>
            <button type="button" class="modal-x" onclick="closeModals()">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action" value="add_item">
            <div class="inventory-form-grid">
                <div><label>Item name *</label><input name="item_name" required></div>
                <div>
                    <label>Category *</label>
                    <select name="category" required>
                        <option>Medicine</option>
                        <option>Vaccine</option>
                        <option>Medical supply</option>
                    </select>
                </div>
                <div><label>Dosage / Strength</label><input name="dosage_strength" placeholder="e.g. 500mg"></div>
                <div><label>Unit *</label><input name="unit" value="Piece" required placeholder="Tablet, vial, box..."></div>
                <div><label>Manufacturer / Brand</label><input name="manufacturer"></div>
                <div><label>Reorder level *</label><input type="number" name="reorder_level" min="0" value="0" required></div>
                <div><label>Initial quantity</label><input type="number" name="quantity" min="0" value="0"></div>
                <div><label>Initial batch number</label><input name="batch_number" placeholder="Required if quantity is above 0"></div>
                <div><label>Initial expiry date</label><input type="date" name="expiry_date"></div>
                <div>
                    <label>Supplier</label>
                    <select name="supplier_id">
                        <option value="">Not specified</option>
                        <?php foreach ($suppliers as $s): ?>
                            <option value="<?= (int) $s['id'] ?>"><?= htmlspecialchars($s['supplier_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div><label>Storage location</label><input name="storage_location" placeholder="e.g. Medicine cabinet"></div>
                <div><label>Storage instructions</label><input name="storage_instructions" placeholder="e.g. Keep refrigerated"></div>
                <div class="full-field"><label>Description</label><textarea name="description" rows="3"></textarea></div>
            </div>
            <div class="inventory-modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModals()">Cancel</button>
                <button type="submit" class="btn btn-primary">Save item</button>
            </div>
        </form>
    </div>
</div>

<!-- EDIT ITEM MODAL -->
<div class="inventory-modal" id="editItemModal">
    <div class="inventory-modal-backdrop" onclick="closeModals()"></div>
    <div class="inventory-modal-card">
        <div class="inventory-modal-header">
            <h2>Edit inventory item</h2>
            <button type="button" class="modal-x" onclick="closeModals()">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action" value="edit_item">
            <input type="hidden" name="item_id" id="editItemId">
            <div class="inventory-form-grid">
                <div><label>Item name *</label><input name="item_name" id="editName" required></div>
                <div>
                    <label>Category *</label>
                    <select name="category" id="editCategory">
                        <option>Medicine</option>
                        <option>Vaccine</option>
                        <option>Medical supply</option>
                    </select>
                </div>
                <div><label>Dosage / Strength</label><input name="dosage_strength" id="editDosage"></div>
                <div><label>Unit</label><input name="unit" id="editUnit"></div>
                <div><label>Manufacturer</label><input name="manufacturer" id="editManufacturer"></div>
                <div><label>Reorder level</label><input type="number" min="0" name="reorder_level" id="editReorder"></div>
                <div><label>Storage location</label><input name="storage_location" id="editLocation"></div>
                <div><label>Storage instructions</label><input name="storage_instructions" id="editStorage"></div>
                <div class="full-field"><label>Description</label><textarea name="description" id="editDescription" rows="3"></textarea></div>
            </div>
            <p class="inventory-note">Changing item details will not directly change its stock quantity. Use Restock, Stock Out, or Stock Adjustment for quantity changes.</p>
            <div class="inventory-modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModals()">Cancel</button>
                <button type="submit" class="btn btn-primary">Save changes</button>
            </div>
        </form>
    </div>
</div>

<!-- RESTOCK MODAL -->
<div class="inventory-modal" id="restockModal">
    <div class="inventory-modal-backdrop" onclick="closeModals()"></div>
    <div class="inventory-modal-card">
        <div class="inventory-modal-header">
            <h2>Restock item</h2>
            <button type="button" class="modal-x" onclick="closeModals()">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action" value="restock">
            <input type="hidden" name="item_id" id="restockItemId">
            <h3 id="restockItemName" class="inventory-selected-item"></h3>
            <h4>Current inventory information</h4>
            <div class="inventory-form-grid">
                <div><label>Current Quantity</label><input type="text" id="restockCurrentQty" readonly></div>
                <div><label>Reorder Level</label><input type="text" id="restockReorder" readonly></div>
                <div><label>Nearest Expiry</label><input type="text" id="restockNearestExpiry" readonly></div>
                <div><label>Category</label><input type="text" id="restockCategory" readonly></div>
            </div>
            <hr>
            <h4>New stock information</h4>
            <div class="inventory-form-grid">
                <div><label>Quantity to Add *</label><input type="number" id="restockQuantity" name="quantity" min="1" required></div>
                <div><label>Batch / Lot Number *</label><input type="text" name="batch_number" required></div>
                <div><label>New Expiry Date</label><input type="date" name="expiry_date"></div>
                <div>
                    <label>Supplier</label>
                    <select name="supplier_id">
                        <option value="">Not specified</option>
                        <?php foreach ($suppliers as $s): ?>
                            <option value="<?= (int) $s['id'] ?>"><?= htmlspecialchars($s['supplier_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div><label>Delivery Reference</label><input type="text" name="reference_no"></div>
                <div><label>Notes</label><input type="text" name="notes" placeholder="Delivery details"></div>
            </div>
            <p class="inventory-note" id="restockNewTotal">Enter quantity to see updated total.</p>
            <div class="inventory-modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModals()">Cancel</button>
                <button type="submit" class="btn btn-primary">Confirm Restock</button>
            </div>
        </form>
    </div>
</div>

<!-- STOCK OUT MODAL -->
<div class="inventory-modal" id="stockOutModal">
    <div class="inventory-modal-backdrop" onclick="closeModals()"></div>
    <div class="inventory-modal-card">
        <div class="inventory-modal-header">
            <h2>Stock out / Issue supplies</h2>
            <button type="button" class="modal-x" onclick="closeModals()">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action" value="stock_out">
            <input type="hidden" name="item_id" id="stockOutItemId">
            <p class="inventory-selected-item" id="stockOutItemName"></p>
            <div class="inventory-form-grid">
                <div><label>Quantity to release *</label><input type="number" name="quantity" min="1" required></div>
                <div><label>Reference number</label><input name="reference_no"></div>
                <div class="full-field"><label>Purpose / Reason *</label><textarea name="notes" rows="3" required placeholder="Indicate the purpose of issuance"></textarea></div>
            </div>
            <p class="inventory-note">The system will use eligible batches with the earliest expiration date first (FEFO). Expired batches cannot be issued.</p>
            <div class="inventory-modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModals()">Cancel</button>
                <button type="submit" class="btn btn-primary">Confirm stock out</button>
            </div>
        </form>
    </div>
</div>

<!-- STOCK ADJUSTMENT MODAL -->
<div class="inventory-modal" id="adjustModal">
    <div class="inventory-modal-backdrop" onclick="closeModals()"></div>
    <div class="inventory-modal-card">
        <div class="inventory-modal-header">
            <h2>Stock adjustment</h2>
            <button type="button" class="modal-x" onclick="closeModals()">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action" value="adjust_stock">
            <div class="inventory-form-grid">
                <div class="full-field">
                    <label>Select batch *</label>
                    <select name="batch_id" id="adjustBatchId" required>
                        <option value="">Choose a batch from View Details</option>
                        <?php foreach ($batches as $b): ?>
                            <option value="<?= (int) $b['id'] ?>">
                                <?= htmlspecialchars($b['batch_number']) ?> — <?= (int) $b['quantity'] ?> units (Item #<?= (int) $b['inventory_id'] ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div><label>Correct physical quantity *</label><input type="number" min="0" name="new_quantity" required></div>
                <div class="full-field"><label>Reason for adjustment *</label><textarea name="notes" rows="3" required></textarea></div>
            </div>
            <div class="inventory-modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModals()">Cancel</button>
                <button type="submit" class="btn btn-primary">Save adjustment</button>
            </div>
        </form>
    </div>
</div>

<!-- ITEM DETAILS MODAL -->
<div class="inventory-modal" id="detailsModal">
    <div class="inventory-modal-backdrop" onclick="closeModals()"></div>
    <div class="inventory-modal-card">
        <div class="inventory-modal-header">
            <h2 id="detailsTitle">Inventory details</h2>
            <button type="button" class="modal-x" onclick="closeModals()">&times;</button>
        </div>
        <div class="inventory-details-body">
            <div class="inventory-detail-grid" id="detailsFields"></div>
            <h3>Batch records</h3>
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>Batch</th><th>Quantity</th><th>Expiry</th><th>Supplier</th></tr></thead>
                    <tbody id="detailsBatches"></tbody>
                </table>
            </div>
            <button type="button" class="btn btn-secondary" id="detailsAdjustButton" onclick="openModal('adjustModal')">
                <i class="fa-solid fa-sliders"></i> Adjust selected batch
            </button>
        </div>
    </div>
</div>

<!-- SUPPLIER MODAL -->
<div class="inventory-modal" id="supplierModal">
    <div class="inventory-modal-backdrop" onclick="closeModals()"></div>
    <div class="inventory-modal-card">
        <div class="inventory-modal-header">
            <h2>Add supplier</h2>
            <button type="button" class="modal-x" onclick="closeModals()">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action" value="add_supplier">
            <div class="inventory-form-grid">
                <div><label>Supplier name *</label><input name="supplier_name" required></div>
                <div><label>Contact person</label><input name="contact_person"></div>
                <div><label>Phone</label><input name="phone"></div>
                <div><label>Email</label><input type="email" name="email"></div>
                <div class="full-field"><label>Address</label><textarea name="address" rows="2"></textarea></div>
            </div>
            <div class="inventory-modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModals()">Cancel</button>
                <button type="submit" class="btn btn-primary">Save supplier</button>
            </div>
        </form>
    </div>
</div>

<script>
function openModal(id) {
    closeModals();
    const modal = document.getElementById(id);
    if (modal) {
        modal.classList.add('active');
        document.body.classList.add('inventory-modal-open');
    }
}
function closeModals() {
    document.querySelectorAll('.inventory-modal').forEach(m => m.classList.remove('active'));
    document.body.classList.remove('inventory-modal-open');
}
function openRestock(item) {
    document.getElementById('restockItemId').value = item.id;
    document.getElementById('restockItemName').textContent = item.name;
    document.getElementById('restockCurrentQty').value = item.quantity + ' ' + item.unit;
    document.getElementById('restockReorder').value = item.reorder_level;
    document.getElementById('restockNearestExpiry').value = item.expiry_date || 'No expiry date';
    document.getElementById('restockCategory').value = item.category;

    const quantityInput = document.getElementById('restockQuantity');
    quantityInput.value = '';

    function updateRestockTotal() {
        const added = parseInt(quantityInput.value, 10) || 0;
        const total = item.quantity + added;
        document.getElementById('restockNewTotal').textContent = 'New total quantity: ' + total + ' ' + item.unit;
    }
    quantityInput.oninput = updateRestockTotal;
    updateRestockTotal();
    openModal('restockModal');
}
function openStockOut(id, name) {
    document.getElementById('stockOutItemId').value = id;
    document.getElementById('stockOutItemName').textContent = name;
    openModal('stockOutModal');
}
function openEdit(item) {
    document.getElementById('editItemId').value = item.id;
    document.getElementById('editName').value = item.item_name || '';
    document.getElementById('editCategory').value = item.category || 'Medicine';
    document.getElementById('editDosage').value = item.dosage_strength || '';
    document.getElementById('editUnit').value = item.unit || 'Piece';
    document.getElementById('editManufacturer').value = item.manufacturer || '';
    document.getElementById('editReorder').value = item.reorder_level || 0;
    document.getElementById('editLocation').value = item.storage_location || '';
    document.getElementById('editStorage').value = item.storage_instructions || '';
    document.getElementById('editDescription').value = item.description || '';
    openModal('editItemModal');
}
function showItemDetails(item) {
    document.getElementById('detailsTitle').textContent = item.item_name;
    const fields = [
        ['Category', item.category],
        ['Dosage / Strength', item.dosage_strength],
        ['Available quantity', item.quantity + ' ' + item.unit],
        ['Reorder level', item.reorder_level],
        ['Manufacturer', item.manufacturer],
        ['Storage location', item.storage_location],
        ['Storage instructions', item.storage_instructions],
        ['Description', item.description],
    ];
    const container = document.getElementById('detailsFields');
    container.replaceChildren();
    fields.forEach(([label, value]) => {
        const box = document.createElement('div');
        const small = document.createElement('small');
        const strong = document.createElement('strong');
        small.textContent = label;
        strong.textContent = value || 'Not specified';
        box.append(small, strong);
        container.appendChild(box);
    });

    const batchBody = document.getElementById('detailsBatches');
    batchBody.replaceChildren();
    if (!item.batches.length) {
        const tr = document.createElement('tr');
        const td = document.createElement('td');
        td.colSpan = 4;
        td.textContent = 'No batch records.';
        tr.appendChild(td);
        batchBody.appendChild(tr);
    } else {
        item.batches.forEach(batch => {
            const tr = document.createElement('tr');
            [batch.batch_number, batch.quantity, batch.expiry_date || 'No expiry date', batch.supplier].forEach(val => {
                const td = document.createElement('td');
                td.textContent = val;
                tr.appendChild(td);
            });
            batchBody.appendChild(tr);
        });
    }

    const adjustSelect = document.getElementById('adjustBatchId');
    adjustSelect.value = item.batches.length ? String(item.batches[0].id) : '';
    openModal('detailsModal');
}

document.getElementById('inventorySearch')?.addEventListener('input', filterInventory);
document.getElementById('categoryFilter')?.addEventListener('change', filterInventory);
document.getElementById('statusFilter')?.addEventListener('change', filterInventory);

function filterInventory() {
    const search = document.getElementById('inventorySearch').value.toLowerCase();
    const category = document.getElementById('categoryFilter').value;
    const status = document.getElementById('statusFilter').value;
    let visible = 0;

    document.querySelectorAll('#inventoryTable tbody tr').forEach(row => {
        const show = row.textContent.toLowerCase().includes(search) &&
                     (!category || row.dataset.category === category) &&
                     (!status || row.dataset.status === status);
        row.style.display = show ? '' : 'none';
        if (show) visible++;
    });

    document.getElementById('noInventoryResults').classList.toggle('hidden', visible !== 0);
}

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') closeModals();
});
</script>

<?php render_footer(); ?>