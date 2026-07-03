<?php
/**
 * Nervous System Status API
 * Returns current state, recent triggers, and settings for the dashboard.
 */
require_once __DIR__ . '/../config.php';
requireLogin();

header('Content-Type: application/json');

$action = $_GET['action'] ?? 'status';

$workspace = '/home/kali/.openclaw/workspace';
$memoryDb = $workspace . '/memory_system/kali_memory.db';
$stateFile = $workspace . '/.nervous_system_state.json';

if ($action === 'status') {
    $result = [];

    // Read state file
    if (file_exists($stateFile)) {
        $result['state'] = json_decode(file_get_contents($stateFile), true) ?: [];
    } else {
        $result['state'] = [];
    }

    // Get recent triggers from DB
    try {
        $db = new PDO("sqlite:$memoryDb");
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Today's triggers
        $stmt = $db->query("
            SELECT trigger_type, trigger_reason, triage_decision, triage_reasoning, action_taken, timestamp, delivered
            FROM kali_ns_triggers
            WHERE date(timestamp) = date('now', 'localtime')
            ORDER BY timestamp DESC
        ");
        $result['today_triggers'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Last 7 days summary
        $stmt = $db->query("
            SELECT trigger_type, triage_decision, COUNT(*) as count
            FROM kali_ns_triggers
            WHERE timestamp > datetime('now', '-7 days', 'localtime')
            GROUP BY trigger_type, triage_decision
            ORDER BY count DESC
        ");
        $result['weekly_summary'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Last silence info
        $stmt = $db->query("
            SELECT MAX(timestamp) as last_msg_time
            FROM messages WHERE role = 'user'
        ");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && $row['last_msg_time']) {
            $lastMsg = new DateTime($row['last_msg_time']);
            $now = new DateTime();
            $result['silence_minutes'] = round(($now->getTimestamp() - $lastMsg->getTimestamp()) / 60, 1);
            $result['last_master_message'] = $row['last_msg_time'];
        }

    } catch (Exception $e) {
        $result['db_error'] = $e->getMessage();
    }

    // Check if daemon thread is running (via alive status)
    $statusFile = $workspace . '/kali_status.json';
    if (file_exists($statusFile)) {
        $status = json_decode(file_get_contents($statusFile), true);
        $lastHeartbeat = $status['last_heartbeat'] ?? null;
        if ($lastHeartbeat) {
            $hbTime = new DateTime($lastHeartbeat);
            $now = new DateTime();
            $result['daemon_alive'] = ($now->getTimestamp() - $hbTime->getTimestamp()) < 120;
        }
    }

    echo json_encode(['success' => true] + $result);

} elseif ($action === 'triggers') {
    $limit = min(50, max(1, (int)($_GET['limit'] ?? 20)));
    try {
        $db = new PDO("sqlite:$memoryDb");
        $stmt = $db->prepare("
            SELECT * FROM kali_ns_triggers
            ORDER BY timestamp DESC
            LIMIT ?
        ");
        $stmt->execute([$limit]);
        echo json_encode(['success' => true, 'triggers' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }

} else {
    echo json_encode(['success' => false, 'error' => 'Unknown action']);
}
