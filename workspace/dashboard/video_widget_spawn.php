<?php
// KALI Video Widget Spawner — Writes embed HTML and triggers widget manager
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$input = json_decode(file_get_contents('php://input'), true);
$title = $input['title'] ?? 'Video Player';
$html  = $input['html'] ?? '';

if (empty($html)) {
    echo json_encode(['ok' => false, 'error' => 'No HTML provided']);
    exit;
}

// Sanitize title for filename
$safeTitle = preg_replace('/[^a-zA-Z0-9_-]/', '_', $title);
$safeTitle = substr($safeTitle, 0, 50);
$widgetFile = "/tmp/widget_video_{$safeTitle}_" . time() . '.html';

file_put_contents($widgetFile, $html);

// Spawn the widget via kali_widget_manager.py
$wm = '/home/kali/.openclaw/workspace/kali_widget_manager.py';
$cmd = sprintf('python3 %s --spawn html --title %s --file %s 2>&1',
    escapeshellarg($wm),
    escapeshellarg('🎬 ' . $title),
    escapeshellarg($widgetFile)
);
$output = shell_exec($cmd);

// Extract widget ID from output
$widgetId = null;
if (preg_match('/spawned:\s*(\S+)/i', $output, $m)) {
    $widgetId = $m[1];
}

echo json_encode([
    'ok' => true,
    'widget_id' => $widgetId,
    'output' => trim($output)
]);
