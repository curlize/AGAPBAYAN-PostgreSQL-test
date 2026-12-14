<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/db.php';

header('Content-Type: application/json; charset=utf-8');

$user = current_user();
if (empty($user) || ($user['auth_backend'] ?? '') !== 'postgresql') {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$userId = (int) ($user['id'] ?? 0);
$pdo = staff_db();

try {
    /* ==========================================
       POST: MARK READ / MARK ALL / DELETE
    ========================================== */
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }

        $token = (string) ($input['csrf_token'] ?? '');
        $sessionToken = (string) ($_SESSION['notif_csrf'] ?? '');

        if ($sessionToken === '' || !hash_equals($sessionToken, $token)) {
            http_response_code(403);
            echo json_encode(['error' => 'Invalid CSRF token']);
            exit;
        }

        $action = (string) ($input['action'] ?? '');
        $id = (int) ($input['id'] ?? 0);

        if ($action === 'mark_read' && $id > 0) {
            $stmt = $pdo->prepare('UPDATE notifications SET is_read = TRUE WHERE id = ? AND user_id = ?');
            $stmt->execute([$id, $userId]);
        } elseif ($action === 'mark_all_read') {
            $stmt = $pdo->prepare('UPDATE notifications SET is_read = TRUE WHERE user_id = ? AND is_read = FALSE');
            $stmt->execute([$userId]);
        } elseif ($action === 'delete' && $id > 0) {
            $stmt = $pdo->prepare('DELETE FROM notifications WHERE id = ? AND user_id = ?');
            $stmt->execute([$id, $userId]);
        } else {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid notification action']);
            exit;
        }

        echo json_encode(['success' => true, 'ok' => true]);
        exit;
    }

    /* ==========================================
       GET: FETCH USER NOTIFICATIONS
    ========================================== */
    $stmt = $pdo->prepare("
        SELECT id, type, title, message, link, is_read, created_at
        FROM notifications
        WHERE user_id = ?
        ORDER BY created_at DESC, id DESC
        LIMIT 30
    ");
    $stmt->execute([$userId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $unread = 0;
    $items = array_map(static function (array $r) use (&$unread): array {
        $isRead = (bool) $r['is_read'];
        if (!$isRead) {
            $unread++;
        }
        return [
            'id' => (int) $r['id'],
            'type' => (string) $r['type'],
            'title' => (string) $r['title'],
            'message' => (string) $r['message'],
            'link' => (string) ($r['link'] ?? 'index.php'),
            'is_read' => $isRead,
            'created_at' => date('M d, Y h:i A', strtotime((string) $r['created_at'])),
        ];
    }, $rows);

    echo json_encode([
        'success' => true,
        'unread' => $unread,
        'notifications' => $items,
    ]);
} catch (Throwable $e) {
    error_log('Notification API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Server error']);
}