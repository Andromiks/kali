<?php
/**
 * KALI HOME DATA API - Returns live stats for auto-refresh
 */
header('Content-Type: application/json');
header('Cache-Control: no-cache');

require_once __DIR__ . '/../includes/db.php';

$data = [
    'messages'       => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM messages") ?? 0),
    'active_devices' => 0,
    'missions'       => 0,
    'success_rate'   => 0,
    'actions_24h'    => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM dashboard_actions WHERE created_at >= datetime('now', '-24 hours')") ?? 0),
    'errors_24h'     => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM dashboard_actions WHERE status='error' AND created_at >= datetime('now', '-24 hours')") ?? 0),
    'model'          => getCurrentModel(),
    'timestamp'      => date('H:i:s'),
];

if (file_exists(DB_NETWORK)) {
    $data['active_devices'] = (int)(dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices WHERE status='active'") ?? 0);
}

if (file_exists(DB_LEARNING)) {
    $data['missions']     = (int)(dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM missions WHERE status='active'") ?? 0);
    $data['success_rate'] = round((float)(dbScalar(DB_LEARNING, "SELECT AVG(CASE WHEN success=1 THEN 100.0 ELSE 0.0 END) FROM actions WHERE timestamp > datetime('now', '-1 day')") ?? 0), 1);
}

echo json_encode($data);
