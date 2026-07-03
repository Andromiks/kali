<?php
/**
 * KALI LIVE STATUS API
 * Returns real-time data about Kali's mind, missions, learning
 */

header('Content-Type: application/json');

$workspace = '/home/kali/.openclaw/workspace';
$learning_db = $workspace . '/kali_learning.db';
$memory_db = $workspace . '/memory_system/kali_memory.db';
$status_file = $workspace . '/kali_autonomous_status.json';

function sql_query($db, $query) {
    $cmd = "sqlite3 " . escapeshellarg($db) . " \"" . str_replace('"', '\"', $query) . "\" 2>/dev/null";
    return trim(shell_exec($cmd) ?: '');
}

function sql_query_rows($db, $query) {
    $cmd = "sqlite3 -separator '|' " . escapeshellarg($db) . " \"" . str_replace('"', '\"', $query) . "\" 2>/dev/null";
    $output = shell_exec($cmd);
    if (!$output) return [];
    $rows = [];
    foreach (explode("\n", trim($output)) as $line) {
        if ($line) $rows[] = explode('|', $line);
    }
    return $rows;
}

$data = [
    'timestamp' => date('c'),
    'autonomous' => [],
    'learning' => [],
    'missions' => [],
    'thoughts' => [],
    'recent_actions' => [],
    'process_status' => []
];

// 1. Autonomous System Status
if (file_exists($status_file)) {
    $data['autonomous'] = json_decode(file_get_contents($status_file), true) ?: [];
}

// 2. Learning Statistics
if (file_exists($learning_db)) {
    $data['learning'] = [
        'total_actions' => (int)sql_query($learning_db, "SELECT COUNT(*) FROM actions"),
        'patterns_learned' => (int)sql_query($learning_db, "SELECT COUNT(*) FROM patterns WHERE confidence > 0.7"),
        'success_rate_24h' => (float)sql_query($learning_db, "SELECT ROUND(AVG(CASE WHEN success=1 THEN 100.0 ELSE 0.0 END), 1) FROM actions WHERE timestamp > datetime('now', '-1 day')"),
        'preferences_count' => (int)sql_query($learning_db, "SELECT COUNT(*) FROM preferences"),
        'improvements_suggested' => (int)sql_query($learning_db, "SELECT COUNT(*) FROM improvements WHERE implemented=0")
    ];
}

// 3. Active Missions
if (file_exists($learning_db)) {
    $mission_rows = sql_query_rows($learning_db, "SELECT mission, priority, learned_from, timestamp FROM missions WHERE status='active' ORDER BY priority DESC, timestamp DESC LIMIT 10");
    foreach ($mission_rows as $row) {
        $data['missions'][] = [
            'mission' => $row[0] ?? '',
            'priority' => (int)($row[1] ?? 5),
            'source' => $row[2] ?? '',
            'timestamp' => $row[3] ?? ''
        ];
    }
}

// 4. Recent Thoughts
if (file_exists($memory_db)) {
    $thought_rows = sql_query_rows($memory_db, "SELECT thought, category, created_at FROM kali_thoughts ORDER BY created_at DESC LIMIT 5");
    foreach ($thought_rows as $row) {
        $data['thoughts'][] = [
            'thought' => $row[0] ?? '',
            'category' => $row[1] ?? 'general',
            'timestamp' => $row[2] ?? ''
        ];
    }
}

// 5. Recent Actions (last 10)
if (file_exists($learning_db)) {
    $action_rows = sql_query_rows($learning_db, "SELECT action_type, success, timestamp FROM actions ORDER BY timestamp DESC LIMIT 10");
    foreach ($action_rows as $row) {
        $data['recent_actions'][] = [
            'type' => $row[0] ?? '',
            'success' => (bool)($row[1] ?? 0),
            'timestamp' => $row[2] ?? ''
        ];
    }
}

// 6. Process Status
$service_status = shell_exec('systemctl --user is-active kali-autonomous.service 2>/dev/null');
$data['process_status'] = [
    'autonomous_service' => trim($service_status) === 'active',
    'uptime' => shell_exec("systemctl --user show kali-autonomous.service -p ActiveEnterTimestamp --value 2>/dev/null") ?: 'unknown'
];

echo json_encode($data, JSON_PRETTY_PRINT);
