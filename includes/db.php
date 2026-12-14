<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    session_start();
}

/* ==========================================
   1. POSTGRESQL ROLE-BASED CONNECTION
========================================== */

function pg_db(string $role = 'guest'): PDO
{
    static $connections = [];

    $allowedRoles = ['guest', 'auth', 'health_worker', 'admin'];
    if (!in_array($role, $allowedRoles, true)) {
        throw new InvalidArgumentException('Invalid database role.');
    }

    if (isset($connections[$role])) {
        return $connections[$role];
    }

    // Resolves to C:\xampp\agapbayan-private\database_credentials.php
    $credPath = dirname(__DIR__, 3) . '/agapbayan-private/database_credentials.php';
    if (!is_file($credPath)) {
        throw new RuntimeException('Database configuration not found at: ' . $credPath);
    }

    $config = require $credPath;
    if (!is_array($config)) {
        throw new RuntimeException('Invalid database configuration file.');
    }

    $roleData = $config['roles'][$role] ?? $config['users'][$role] ?? $config[$role] ?? null;
    $dbUser = is_array($roleData) ? ($roleData['user'] ?? $roleData['username'] ?? null) : ($config[$role . '_user'] ?? null);
    $dbPass = is_array($roleData) ? ($roleData['password'] ?? $roleData['pass'] ?? null) : ($config[$role . '_password'] ?? $config[$role . '_pass'] ?? null);

    if (empty($dbUser) || $dbPass === null) {
        throw new RuntimeException('Missing credentials for role "' . $role . '" in database_credentials.php.');
    }

    $dsn = sprintf(
        'pgsql:host=%s;port=%d;dbname=%s;options=--client_encoding=UTF8',
        $config['host'] ?? '127.0.0.1',
        (int) ($config['port'] ?? 5432),
        $config['dbname'] ?? $config['database'] ?? 'agapbayan'
    );

    $pdo = new PDO($dsn, (string) $dbUser, (string) $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $connections[$role] = $pdo;
    return $pdo;
}

/**
 * Returns the PDO connection matching the logged-in staff role ('admin' or 'health_worker').
 */
function staff_db(): PDO
{
    $user = current_user();
    if (!$user || ($user['auth_backend'] ?? '') !== 'postgresql') {
        header('Location: login.php?logout=1');
        exit;
    }

    $role = $user['role'] ?? '';
    if (!in_array($role, ['admin', 'health_worker'], true)) {
        http_response_code(403);
        exit('Access denied.');
    }

    return pg_db($role);
}

/* ==========================================
   2. SESSION & AUTHENTICATION GUARDS
========================================== */

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function is_guest(): bool
{
    return !empty($_SESSION['guest']) && empty($_SESSION['user']);
}

function start_guest_session(): void
{
    session_regenerate_id(true);
    unset($_SESSION['user']);
    $_SESSION['guest'] = [
        'role' => 'guest',
        'started_at' => time(),
    ];
}

function require_login(): void
{
    $user = current_user();
    if (
        empty($user) ||
        ($user['auth_backend'] ?? '') !== 'postgresql' ||
        !in_array($user['role'] ?? '', ['admin', 'health_worker'], true)
    ) {
        header('Location: login.php');
        exit;
    }
}

function require_admin(): void
{
    require_login();
    if ((current_user()['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit('Access denied. Admin only.');
    }
}

function authenticate_pg_staff(string $email, string $password): ?array
{
    $pdo = pg_db('auth');

    $stmt = $pdo->prepare('SELECT * FROM public.get_login_account(CAST(? AS VARCHAR))');
    $stmt->execute([$email]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$account || empty($account['password_hash'])) {
        return null;
    }

    if (!password_verify($password, (string) $account['password_hash'])) {
        return null;
    }

    if (!in_array($account['role'] ?? '', ['admin', 'health_worker'], true)) {
        return null;
    }

    return [
        'id' => (int) $account['id'],
        'name' => (string) $account['name'],
        'email' => (string) $account['email'],
        'role' => (string) $account['role'],
        'profile_picture' => $account['profile_picture'] ?? null,
        'auth_backend' => 'postgresql',
    ];
}

/* ==========================================
   3. INVENTORY EXPIRY ALERT CHECKER (PG)
========================================== */

function check_inventory_expiry_alerts(PDO $pdo): void
{
    $sql = "
        SELECT
            b.id AS batch_id,
            b.batch_number,
            b.quantity,
            b.expiry_date,
            i.id AS inventory_id,
            i.item_name,
            (b.expiry_date - CURRENT_DATE) AS days_remaining
        FROM inventory_batches b
        JOIN inventory i ON i.id = b.inventory_id
        WHERE b.quantity > 0
          AND b.expiry_date IS NOT NULL
          AND b.expiry_date <= (CURRENT_DATE + INTERVAL '15 days')
    ";

    $batches = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    if (empty($batches)) {
        return;
    }

    $staffIds = $pdo->query("SELECT id FROM users WHERE role IN ('admin', 'health_worker')")
                    ->fetchAll(PDO::FETCH_COLUMN);
    if (empty($staffIds)) {
        return;
    }

    $insertAlert = $pdo->prepare("
        INSERT INTO inventory_expiry_alerts (batch_id, alert_type, alert_date)
        VALUES (?, ?, CURRENT_DATE)
        ON CONFLICT DO NOTHING
    ");

    $insertNotif = $pdo->prepare("
        INSERT INTO notifications (user_id, type, title, message, link)
        VALUES (?, ?, ?, ?, 'inventory.php')
    ");

    foreach ($batches as $b) {
        $days = (int) $b['days_remaining'];
        $alertType = $days < 0 ? 'expired' : ($days <= 7 ? 'expiring_7d' : 'expiring_15d');

        $insertAlert->execute([(int) $b['batch_id'], $alertType]);
        if ($insertAlert->rowCount() === 0) {
            continue;
        }

        $title = $days < 0 ? 'Expired Inventory Batch' : 'Inventory Expiring Soon';
        $statusText = $days < 0
            ? 'expired on ' . date('M d, Y', strtotime($b['expiry_date']))
            : "expires in {$days} day(s) (" . date('M d, Y', strtotime($b['expiry_date'])) . ')';

        $message = "{$b['item_name']} (Batch {$b['batch_number']}, {$b['quantity']} units) {$statusText}.";

        foreach ($staffIds as $uid) {
            $insertNotif->execute([(int) $uid, $alertType, $title, $message]);
        }
    }
}