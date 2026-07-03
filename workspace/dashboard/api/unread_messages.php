<?php
/**
 * Unread Messages API
 * Returns unread message count for Chat2 sessions.
 * Compares Kali's latest response timestamps against lastSeen from localStorage.
 */
header('Content-Type: application/json');
header('Cache-Control: no-cache');
date_default_timezone_set('America/Toronto');

$sessionsDir = '/home/kali/.openclaw/workspace/dashboard/chat_sessions/';
$lastSeen = $_GET['lastSeen'] ?? '0';
$lastSeenTs = is_numeric($lastSeen) ? (int)$lastSeen : 0;

$unread = 0;
$latestSession = '';
$latestTimestamp = 0;
$latestPreview = '';

$files = glob($sessionsDir . 'c2_*.json');
if ($files) {
    usort($files, function($a, $b) { return filemtime($b) - filemtime($a); });

    $checked = 0;
    foreach ($files as $file) {
        if (++$checked > 5) break;

        $mtime = filemtime($file);
        if ($mtime <= $lastSeenTs) continue;

        $data = json_decode(file_get_contents($file), true);
        if (!$data || empty($data['messages'])) continue;

        $messages = $data['messages'];
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            $msg = $messages[$i];
            if (($msg['sender'] ?? '') !== 'Kali') continue;
            if (($msg['type'] ?? '') === 'thinking') continue;

            $msgTs = strtotime($msg['timestamp'] ?? '0');
            if ($msgTs === false) continue;
            if ($msgTs <= $lastSeenTs) break;

            $unread++;
            if ($msgTs > $latestTimestamp) {
                $latestTimestamp = $msgTs;
                $latestSession = $data['id'] ?? basename($file, '.json');
                $latestPreview = substr(strip_tags($msg['text'] ?? ''), 0, 80);
            }
        }
    }
}

echo json_encode([
    'unread' => $unread,
    'session' => $latestSession,
    'preview' => $latestPreview,
    'timestamp' => $latestTimestamp,
]);
