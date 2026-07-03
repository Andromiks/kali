<?php
/**
 * LIVE STATS API - For Kali Live page
 */
header('Content-Type: application/json');
header('Cache-Control: no-cache');

require_once __DIR__ . '/../includes/db.php';

$data = [
    'memory'        => round(memory_get_usage(true) / 1024 / 1024, 1),
    'cpu'           => 0,
    'actions_today' => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM dashboard_actions WHERE date(created_at) = date('now')") ?? 0),
    'agents'        => [],
    'thoughts'      => [],
    'model'         => getCurrentModel(),
];

// CPU load
$load = sys_getloadavg();
if ($load) $data['cpu'] = round($load[0] * 100 / max(1, (int)shell_exec('nproc 2>/dev/null')), 1);

// Recent thoughts
$rows = dbRows(DB_MEMORY, "SELECT thought FROM kali_thoughts ORDER BY created_at DESC LIMIT 3");
foreach ($rows as $row) {
    $t = $row['thought'];
    $data['thoughts'][] = mb_strlen($t) > 80 ? mb_substr($t, 0, 80) . '...' : $t;
}

// Active agents
$agent_file = WORKSPACE_PATH . '/active_agents.json';
if (file_exists($agent_file)) {
    $agents = json_decode(file_get_contents($agent_file), true);
    if (is_array($agents)) {
        foreach (array_slice($agents, 0, 3) as $a) {
            $data['agents'][] = ['name' => $a['label'] ?? 'Agent', 'status' => 'Running'];
        }
    }
}

echo json_encode($data);
