<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/layout.php';

require_login();
$pdo  = staff_db();
$user = current_user();
$isAdmin = (($user['role'] ?? '') === 'admin');

$tab = $_GET['tab'] ?? ($isAdmin ? 'users' : 'profile');
if ($tab === 'users' && !$isAdmin) {
    http_response_code(403);
    exit('Access denied. Admin only.');
}

if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['admin_csrf'];

$success = $_SESSION['admin_success'] ?? '';
$error   = $_SESSION['admin_error'] ?? '';
unset($_SESSION['admin_success'], $_SESSION['admin_error']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token  = (string) ($_POST['csrf_token'] ?? '');
    $action = (string) ($_POST['action'] ?? '');

    if (!hash_equals($csrf, $token)) {
        $_SESSION['admin_error'] = 'Invalid security token. Please try again.';
        header('Location: admin.php?tab=' . urlencode($tab));
        exit;
    }

    try {
        // 1. Create Staff Account (Admin Only)
        if ($action === 'create_user') {
            if (!$isAdmin) {
                throw new RuntimeException('Access denied.');
            }
            $name     = trim((string) ($_POST['name'] ?? ''));
            $email    = trim((string) ($_POST['email'] ?? ''));
            $role     = (string) ($_POST['role'] ?? 'health_worker');
            $password = (string) ($_POST['password'] ?? '');

            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 6) {
                throw new RuntimeException('Enter a valid name, email, and password (minimum 6 characters).');
            }
            if (!in_array($role, ['admin', 'health_worker'], true)) {
                throw new RuntimeException('Invalid role selected.');
            }

            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare('INSERT INTO public.users (name, email, password_hash, role) VALUES (?, ?, ?, ?)');
            $stmt->execute([$name, $email, $hash, $role]);

            $_SESSION['admin_success'] = 'Staff account created for ' . $name . '.';
            header('Location: admin.php?tab=users');
            exit;
        }

        // 2. Delete Staff Account (Admin Only)
        if ($action === 'delete_user') {
            if (!$isAdmin) {
                throw new RuntimeException('Access denied.');
            }
            $targetId = (int) ($_POST['user_id'] ?? 0);
            if ($targetId <= 0 || $targetId === (int) $user['id']) {
                throw new RuntimeException('You cannot delete your own active account.');
            }

            $stmt = $pdo->prepare('DELETE FROM public.users WHERE id = ?');
            $stmt->execute([$targetId]);

            $_SESSION['admin_success'] = 'Staff account removed.';
            header('Location: admin.php?tab=users');
            exit;
        }

        // 3. Update Own Profile & Password
        if ($action === 'update_profile') {
            $name        = trim((string) ($_POST['name'] ?? ''));
            $newPassword = (string) ($_POST['new_password'] ?? '');

            if ($name === '') {
                throw new RuntimeException('Display name cannot be empty.');
            }

            if ($newPassword !== '') {
                if (strlen($newPassword) < 6) {
                    throw new RuntimeException('New password must be at least 6 characters.');
                }
                $hash = password_hash($newPassword, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare('UPDATE public.users SET name = ?, password_hash = ? WHERE id = ?');
                $stmt->execute([$name, $hash, (int) $user['id']]);
            } else {
                $stmt = $pdo->prepare('UPDATE public.users SET name = ? WHERE id = ?');
                $stmt->execute([$name, (int) $user['id']]);
            }

            $_SESSION['user']['name'] = $name;
            $_SESSION['admin_success'] = 'Profile settings updated.';
            header('Location: admin.php?tab=profile');
            exit;
        }
    } catch (Throwable $e) {
        $_SESSION['admin_error'] = $e->getMessage();
        header('Location: admin.php?tab=' . urlencode($tab));
        exit;
    }
}

$staffList = [];
if ($isAdmin && $tab === 'users') {
    $staffList = $pdo->query('SELECT id, name, email, role FROM public.users ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
}

render_header($tab === 'users' ? 'User Management' : 'Settings');
?>

<div class="page-head" style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;flex-wrap:wrap;gap:12px;">
    <div>
        <h1 style="margin:0;font-size:24px;"><?= $tab === 'users' ? 'User Management' : 'Account Settings' ?></h1>
        <p style="margin:4px 0 0;color:#66756e;font-size:14px;">
            <?= $tab === 'users' ? 'Manage health center administrators and health worker accounts.' : 'Update your display name and sign-in password.' ?>
        </p>
    </div>
    <?php if ($isAdmin): ?>
        <div style="display:flex;gap:8px;">
            <a href="admin.php?tab=users" class="btn <?= $tab === 'users' ? 'btn-primary' : 'btn-secondary' ?>">User Management</a>
            <a href="admin.php?tab=profile" class="btn <?= $tab === 'profile' ? 'btn-primary' : 'btn-secondary' ?>">My Settings</a>
        </div>
    <?php endif; ?>
</div>

<?php if ($success !== ''): ?>
    <div style="padding:12px 16px;border-radius:10px;background:#e6f4ea;color:#1e6638;border:1px solid #b7dfc3;margin-bottom:16px;font-weight:600;">
        <?= htmlspecialchars($success) ?>
    </div>
<?php endif; ?>

<?php if ($error !== ''): ?>
    <div style="padding:12px 16px;border-radius:10px;background:#fdecea;color:#9c2b23;border:1px solid #f5c2be;margin-bottom:16px;font-weight:600;">
        <?= htmlspecialchars($error) ?>
    </div>
<?php endif; ?>

<?php if ($tab === 'users' && $isAdmin): ?>
    <div style="display:grid;grid-template-columns:1fr 1.6fr;gap:20px;align-items:start;">
        <div class="card" style="background:#fff;border:1px solid #dfe6df;border-radius:14px;padding:22px;">
            <h3 style="margin-top:0;">Add Staff Account</h3>
            <form method="POST" action="admin.php?tab=users" style="display:grid;gap:14px;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                <input type="hidden" name="action" value="create_user">

                <div>
                    <label style="display:block;font-size:13px;font-weight:700;margin-bottom:5px;">Full Name *</label>
                    <input type="text" name="name" required style="width:100%;padding:10px 12px;border:1px solid #cfd9d1;border-radius:8px;">
                </div>
                <div>
                    <label style="display:block;font-size:13px;font-weight:700;margin-bottom:5px;">Email Address *</label>
                    <input type="email" name="email" required style="width:100%;padding:10px 12px;border:1px solid #cfd9d1;border-radius:8px;">
                </div>
                <div>
                    <label style="display:block;font-size:13px;font-weight:700;margin-bottom:5px;">Role *</label>
                    <select name="role" style="width:100%;padding:10px 12px;border:1px solid #cfd9d1;border-radius:8px;">
                        <option value="health_worker">Health Worker</option>
                        <option value="admin">Admin</option>
                    </select>
                </div>
                <div>
                    <label style="display:block;font-size:13px;font-weight:700;margin-bottom:5px;">Temporary Password *</label>
                    <input type="password" name="password" minlength="6" required style="width:100%;padding:10px 12px;border:1px solid #cfd9d1;border-radius:8px;">
                </div>
                <button type="submit" class="btn btn-primary" style="padding:11px 16px;border-radius:9px;background:#245844;color:#fff;border:0;font-weight:700;cursor:pointer;">
                    Create Account
                </button>
            </form>
        </div>

        <div class="card" style="background:#fff;border:1px solid #dfe6df;border-radius:14px;padding:22px;overflow-x:auto;">
            <h3 style="margin-top:0;">Registered Staff</h3>
            <table style="width:100%;border-collapse:collapse;font-size:13.5px;">
                <thead>
                    <tr style="border-bottom:1px solid #dfe6df;text-align:left;">
                        <th style="padding:10px;">Name</th>
                        <th style="padding:10px;">Email</th>
                        <th style="padding:10px;">Role</th>
                        <th style="padding:10px;">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($staffList as $s): ?>
                        <tr style="border-bottom:1px solid #f0f3f0;">
                            <td style="padding:10px;"><strong><?= htmlspecialchars($s['name']) ?></strong></td>
                            <td style="padding:10px;"><?= htmlspecialchars($s['email']) ?></td>
                            <td style="padding:10px;"><?= htmlspecialchars(ucwords(str_replace('_', ' ', $s['role']))) ?></td>
                            <td style="padding:10px;">
                                <?php if ((int) $s['id'] !== (int) $user['id']): ?>
                                    <form method="POST" action="admin.php?tab=users" onsubmit="return confirm('Remove this staff account?');" style="margin:0;">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                                        <input type="hidden" name="action" value="delete_user">
                                        <input type="hidden" name="user_id" value="<?= (int) $s['id'] ?>">
                                        <button type="submit" style="background:#fdecea;color:#9c2b23;border:1px solid #f5c2be;padding:5px 10px;border-radius:6px;font-weight:700;cursor:pointer;">
                                            Remove
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <span style="color:#78847e;font-size:12px;">Current user</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php else: ?>
    <div class="card" style="max-width:520px;background:#fff;border:1px solid #dfe6df;border-radius:14px;padding:22px;">
        <h3 style="margin-top:0;">Profile &amp; Password</h3>
        <form method="POST" action="admin.php?tab=profile" style="display:grid;gap:14px;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action" value="update_profile">

            <div>
                <label style="display:block;font-size:13px;font-weight:700;margin-bottom:5px;">Display Name *</label>
                <input type="text" name="name" value="<?= htmlspecialchars((string) ($user['name'] ?? '')) ?>" required style="width:100%;padding:10px 12px;border:1px solid #cfd9d1;border-radius:8px;">
            </div>
            <div>
                <label style="display:block;font-size:13px;font-weight:700;margin-bottom:5px;">Email Address</label>
                <input type="email" value="<?= htmlspecialchars((string) ($user['email'] ?? '')) ?>" disabled style="width:100%;padding:10px 12px;border:1px solid #e3e8e2;border-radius:8px;background:#f7f9f7;color:#66756e;">
            </div>
            <div>
                <label style="display:block;font-size:13px;font-weight:700;margin-bottom:5px;">New Password (leave blank to keep current)</label>
                <input type="password" name="new_password" minlength="6" placeholder="••••••••" style="width:100%;padding:10px 12px;border:1px solid #cfd9d1;border-radius:8px;">
            </div>
            <button type="submit" style="padding:11px 16px;border-radius:9px;background:#245844;color:#fff;border:0;font-weight:700;cursor:pointer;">
                Save Changes
            </button>
        </form>
    </div>
<?php endif; ?>

<?php render_footer(); ?>