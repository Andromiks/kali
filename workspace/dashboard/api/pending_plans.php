<?php
/**
 * Pending Plans API
 * Handles approve/reject/list for Kali's plan approval system.
 */
require_once dirname(__DIR__) . '/config.php';
requireLogin();

header('Content-Type: application/json');

$dbPath = WORKSPACE_PATH . '/memory_system/kali_memory.db';
if (!file_exists($dbPath)) {
    echo json_encode(['success' => false, 'error' => 'Memory DB not found']);
    exit;
}

try {
    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Ensure table exists
    $db->exec("CREATE TABLE IF NOT EXISTS kali_pending_plans (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        plan_id TEXT UNIQUE NOT NULL,
        action TEXT NOT NULL,
        steps TEXT,
        reason TEXT,
        risks TEXT,
        reversible INTEGER DEFAULT 0,
        scope TEXT,
        status TEXT DEFAULT 'pending',
        master_note TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        resolved_at DATETIME,
        expires_at DATETIME
    )");

    $action = $_GET['action'] ?? ($_POST['action'] ?? '');

    // Also accept JSON body
    if (empty($action)) {
        $body = json_decode(file_get_contents('php://input'), true);
        $action = $body['action'] ?? '';
    } else {
        $body = [];
    }

    // ── List pending plans ──────────────────────────────────────────────────
    if ($action === 'list' || $action === '') {
        $status_filter = $_GET['status'] ?? ($body['status'] ?? 'pending');
        if ($status_filter === 'all') {
            $stmt = $db->query("SELECT * FROM kali_pending_plans ORDER BY created_at DESC LIMIT 50");
        } else {
            $stmt = $db->prepare("SELECT * FROM kali_pending_plans WHERE status = ? ORDER BY created_at DESC LIMIT 50");
            $stmt->execute([$status_filter]);
        }
        $plans = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Decode JSON fields
        foreach ($plans as &$p) {
            $p['steps'] = json_decode($p['steps'] ?? '[]', true) ?: [];
        }

        // Auto-expire old pending plans
        $db->exec("UPDATE kali_pending_plans SET status = 'expired', resolved_at = datetime('now')
                   WHERE status = 'pending' AND expires_at < datetime('now')");

        $pending_count = (int)$db->query("SELECT COUNT(*) FROM kali_pending_plans WHERE status = 'pending'")->fetchColumn();

        echo json_encode(['success' => true, 'plans' => $plans, 'pending_count' => $pending_count]);
        exit;
    }

    // ── Approve a plan ──────────────────────────────────────────────────────
    if ($action === 'approve') {
        $plan_id = $body['plan_id'] ?? ($_POST['plan_id'] ?? '');
        $note    = $body['note']    ?? ($_POST['note']    ?? '');
        if (empty($plan_id)) {
            echo json_encode(['success' => false, 'error' => 'plan_id required']);
            exit;
        }
        $stmt = $db->prepare("UPDATE kali_pending_plans
            SET status = 'approved', master_note = ?, resolved_at = datetime('now')
            WHERE plan_id = ? AND status = 'pending'");
        $stmt->execute([$note, $plan_id]);
        $changed = $stmt->rowCount();
        echo json_encode(['success' => $changed > 0, 'plan_id' => $plan_id]);
        exit;
    }

    // ── Reject a plan ───────────────────────────────────────────────────────
    if ($action === 'reject') {
        $plan_id = $body['plan_id'] ?? ($_POST['plan_id'] ?? '');
        $note    = $body['note']    ?? ($_POST['note']    ?? '');
        if (empty($plan_id)) {
            echo json_encode(['success' => false, 'error' => 'plan_id required']);
            exit;
        }
        $stmt = $db->prepare("UPDATE kali_pending_plans
            SET status = 'rejected', master_note = ?, resolved_at = datetime('now')
            WHERE plan_id = ? AND status = 'pending'");
        $stmt->execute([$note, $plan_id]);
        $changed = $stmt->rowCount();
        echo json_encode(['success' => $changed > 0, 'plan_id' => $plan_id]);
        exit;
    }

    // ── Get single plan ─────────────────────────────────────────────────────
    if ($action === 'get') {
        $plan_id = $body['plan_id'] ?? ($_GET['plan_id'] ?? '');
        $stmt = $db->prepare("SELECT * FROM kali_pending_plans WHERE plan_id = ?");
        $stmt->execute([$plan_id]);
        $plan = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($plan) {
            $plan['steps'] = json_decode($plan['steps'] ?? '[]', true) ?: [];
        }
        echo json_encode(['success' => (bool)$plan, 'plan' => $plan]);
        exit;
    }

    echo json_encode(['success' => false, 'error' => 'Unknown action: ' . $action]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
