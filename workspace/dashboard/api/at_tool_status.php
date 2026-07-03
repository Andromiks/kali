<?php
/**
 * at_tool_status.php — Unified @ Tool Widget API
 * Returns live status for any @ tool: osint, trading, shopping, news, pentest
 */
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: no-cache, no-store, must-revalidate');

$tool = $_GET['tool'] ?? '';
$action = $_GET['action'] ?? 'status';

$statusFiles = [
    'osint'    => '/tmp/kali_osint_status.json',
    'trading'  => '/tmp/kali_trading_status.json',
    'shopping' => '/tmp/kali_shopping_status.json',
    'news'     => '/tmp/kali_news_status.json',
    'pentest'  => '/tmp/kali_pentest_status.json',
    'social'   => '/tmp/kali_social_status.json',
];

if (!$tool || !isset($statusFiles[$tool])) {
    echo json_encode(['ok' => false, 'error' => 'Unknown tool. Use: osint, trading, shopping, news, pentest, social']);
    exit;
}

$file = $statusFiles[$tool];

if ($action === 'status') {
    if (file_exists($file)) {
        $raw = file_get_contents($file);
        $status = json_decode($raw, true) ?: [];
    } else {
        $status = ['running' => false, 'completed' => false];
    }
    echo json_encode(['ok' => true, 'status' => $status]);
    exit;
}

if ($action === 'clear') {
    if (file_exists($file)) @unlink($file);
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'stop') {
    // Read PID from status file and kill the process tree
    $killed = false;
    if (file_exists($file)) {
        $status = json_decode(file_get_contents($file), true);
        $pid = intval($status['pid'] ?? 0);
        if ($pid > 0) {
            // Kill process group (catches child nmap/nikto/etc processes too)
            shell_exec("kill -TERM -$pid 2>/dev/null; kill -TERM $pid 2>/dev/null; pkill -P $pid 2>/dev/null");
            $killed = true;
        }
        // Mark status as stopped
        $status['running'] = false;
        $status['completed'] = true;
        $status['stopped'] = true;
        $status['timestamp'] = date('c');
        file_put_contents($file, json_encode($status));
    }
    echo json_encode(['ok' => true, 'killed' => $killed]);
    exit;
}

echo json_encode(['ok' => false, 'error' => 'Unknown action']);
