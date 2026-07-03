<?php
/**
 * User Management API
 * Actions: list, create, update, delete, unlock, change_password, reset_password, login_log
 */
require_once dirname(__DIR__) . '/config.php';

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    http_response_code(401);
    echo json_encode(['error' => 'Not authenticated']);
    exit;
}

header('Content-Type: application/json');

$db = getAuthDB();
if (!$db) {
    echo json_encode(['error' => 'Auth database unavailable']);
    exit;
}

// ── GET ──
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $action = $_GET['action'] ?? '';

    if ($action === 'list') {
        $users = $db->query("SELECT id, username, display_name, role, is_active, failed_attempts, locked_until, last_login, last_ip, created_at, updated_at FROM users ORDER BY created_at ASC")->fetchAll();
        echo json_encode(['success' => true, 'users' => $users, 'current_user_id' => $_SESSION['user_id'] ?? 0]);
        exit;
    }

    if ($action === 'get' && isset($_GET['id'])) {
        $stmt = $db->prepare("SELECT id, username, display_name, role, is_active, failed_attempts, last_login, last_ip, created_at FROM users WHERE id = ?");
        $stmt->execute([(int)$_GET['id']]);
        $user = $stmt->fetch();
        echo json_encode(['success' => (bool)$user, 'user' => $user]);
        exit;
    }

    if ($action === 'login_log') {
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = min(50, max(5, (int)($_GET['per_page'] ?? 10)));
        $offset = ($page - 1) * $perPage;

        $total = $db->query("SELECT COUNT(*) FROM login_log")->fetchColumn();
        $totalPages = max(1, ceil($total / $perPage));

        $stmt = $db->prepare("SELECT username, ip_address, user_agent, success, reason, created_at FROM login_log ORDER BY created_at DESC LIMIT ? OFFSET ?");
        $stmt->execute([$perPage, $offset]);
        echo json_encode(['success' => true, 'logs' => $stmt->fetchAll(), 'page' => $page, 'per_page' => $perPage, 'total' => (int)$total, 'total_pages' => $totalPages]);
        exit;
    }

    if ($action === 'stats') {
        $total = $db->query("SELECT COUNT(*) FROM users")->fetchColumn();
        $active = $db->query("SELECT COUNT(*) FROM users WHERE is_active = 1")->fetchColumn();
        $locked = $db->query("SELECT COUNT(*) FROM users WHERE failed_attempts >= 5")->fetchColumn();
        $logins_24h = $db->query("SELECT COUNT(*) FROM login_log WHERE success = 1 AND created_at > datetime('now', '-24 hours')")->fetchColumn();
        $failed_24h = $db->query("SELECT COUNT(*) FROM login_log WHERE success = 0 AND created_at > datetime('now', '-24 hours')")->fetchColumn();
        echo json_encode(['success' => true, 'stats' => compact('total', 'active', 'locked', 'logins_24h', 'failed_24h')]);
        exit;
    }

    echo json_encode(['error' => 'Unknown action']);
    exit;
}

// ── POST ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input) { echo json_encode(['error' => 'Invalid JSON']); exit; }

    $action = $input['action'] ?? '';

    // Create user
    if ($action === 'create') {
        $username = trim($input['username'] ?? '');
        $password = $input['password'] ?? '';
        $displayName = trim($input['display_name'] ?? '') ?: $username;
        $role = in_array($input['role'] ?? '', ['admin', 'viewer']) ? $input['role'] : 'viewer';

        if (strlen($username) < 2) { echo json_encode(['success' => false, 'error' => 'Username must be at least 2 characters']); exit; }
        if (strlen($password) < 6) { echo json_encode(['success' => false, 'error' => 'Password must be at least 6 characters']); exit; }

        echo json_encode(['success' => createUser($username, $password, $displayName, $role)]);
        exit;
    }

    // Update user details (username, display_name, role)
    if ($action === 'update') {
        $userId = (int)($input['user_id'] ?? 0);
        if ($userId <= 0) { echo json_encode(['success' => false, 'error' => 'Invalid user ID']); exit; }

        $fields = [];
        $params = [];

        if (isset($input['display_name'])) {
            $fields[] = "display_name = ?";
            $params[] = trim($input['display_name']);
        }
        if (isset($input['username'])) {
            $newUsername = trim($input['username']);
            if (strlen($newUsername) < 2) { echo json_encode(['success' => false, 'error' => 'Username too short']); exit; }
            // Check uniqueness
            $check = $db->prepare("SELECT id FROM users WHERE username = ? AND id != ?");
            $check->execute([$newUsername, $userId]);
            if ($check->fetch()) { echo json_encode(['success' => false, 'error' => 'Username already taken']); exit; }
            $fields[] = "username = ?";
            $params[] = $newUsername;
        }
        if (isset($input['role'])) {
            $newRole = in_array($input['role'], ['admin', 'viewer']) ? $input['role'] : 'viewer';
            // Don't allow demoting the last admin
            if ($newRole !== 'admin') {
                $adminCount = $db->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1")->fetchColumn();
                $current = $db->prepare("SELECT role FROM users WHERE id = ?"); $current->execute([$userId]);
                $cur = $current->fetch();
                if ($cur && $cur['role'] === 'admin' && $adminCount <= 1) {
                    echo json_encode(['success' => false, 'error' => 'Cannot demote the last admin']);
                    exit;
                }
            }
            $fields[] = "role = ?";
            $params[] = $newRole;
        }
        if (isset($input['is_active'])) {
            $fields[] = "is_active = ?";
            $params[] = $input['is_active'] ? 1 : 0;
        }

        if (empty($fields)) { echo json_encode(['success' => false, 'error' => 'Nothing to update']); exit; }

        $fields[] = "updated_at = ?";
        $params[] = date('Y-m-d H:i:s');
        $params[] = $userId;

        $sql = "UPDATE users SET " . implode(', ', $fields) . " WHERE id = ?";
        $db->prepare($sql)->execute($params);

        // Update session if editing self
        if ($userId === ($_SESSION['user_id'] ?? 0)) {
            if (isset($input['display_name'])) $_SESSION['display_name'] = trim($input['display_name']);
            if (isset($input['username'])) $_SESSION['username'] = trim($input['username']);
        }

        echo json_encode(['success' => true]);
        exit;
    }

    // Change own password
    if ($action === 'change_password') {
        $userId = $_SESSION['user_id'] ?? 0;
        if (!$userId) { echo json_encode(['success' => false, 'error' => 'No session']); exit; }
        echo json_encode(changePassword($userId, $input['current_password'] ?? '', $input['new_password'] ?? ''));
        exit;
    }

    // Admin reset password (no current password needed)
    if ($action === 'reset_password') {
        $userId = (int)($input['user_id'] ?? 0);
        $newPassword = $input['new_password'] ?? '';
        if ($userId <= 0) { echo json_encode(['success' => false, 'error' => 'Invalid user ID']); exit; }
        if (strlen($newPassword) < 6) { echo json_encode(['success' => false, 'error' => 'Password must be at least 6 characters']); exit; }

        $hash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]);
        $db->prepare("UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?")->execute([$hash, date('Y-m-d H:i:s'), $userId]);
        echo json_encode(['success' => true]);
        exit;
    }

    // Unlock
    if ($action === 'unlock') {
        $userId = (int)($input['user_id'] ?? 0);
        if ($userId <= 0) { echo json_encode(['success' => false, 'error' => 'Invalid user ID']); exit; }
        $db->prepare("UPDATE users SET failed_attempts = 0, locked_until = NULL WHERE id = ?")->execute([$userId]);
        echo json_encode(['success' => true]);
        exit;
    }

    // Toggle active
    if ($action === 'toggle_active') {
        $userId = (int)($input['user_id'] ?? 0);
        if ($userId <= 0) { echo json_encode(['success' => false, 'error' => 'Invalid user ID']); exit; }
        if ($userId === ($_SESSION['user_id'] ?? 0)) { echo json_encode(['success' => false, 'error' => 'Cannot deactivate yourself']); exit; }
        $db->prepare("UPDATE users SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END, updated_at = ? WHERE id = ?")->execute([date('Y-m-d H:i:s'), $userId]);
        echo json_encode(['success' => true]);
        exit;
    }

    // Delete
    if ($action === 'delete') {
        $userId = (int)($input['user_id'] ?? 0);
        if ($userId <= 0) { echo json_encode(['success' => false, 'error' => 'Invalid user ID']); exit; }
        if ($userId === ($_SESSION['user_id'] ?? 0)) { echo json_encode(['success' => false, 'error' => 'Cannot delete yourself']); exit; }
        $adminCount = $db->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1")->fetchColumn();
        $target = $db->prepare("SELECT role FROM users WHERE id = ?"); $target->execute([$userId]);
        $t = $target->fetch();
        if ($t && $t['role'] === 'admin' && $adminCount <= 1) { echo json_encode(['success' => false, 'error' => 'Cannot delete the last admin']); exit; }
        $db->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]);
        echo json_encode(['success' => true]);
        exit;
    }

    echo json_encode(['error' => 'Unknown action']);
}
