<?php
header('Content-Type: application/json');
$videoId = $_GET['v'] ?? '';
$title = $_GET['t'] ?? 'Video Player';

if (empty($videoId)) {
    echo json_encode(['ok' => false, 'error' => 'No video ID provided']);
    exit;
}

// Create the HTML file for the widget
$html = '<!DOCTYPE html><html><body style="margin:0;background:#000;height:100vh;">' . "\n";
$html .= '<iframe src="https://www.youtube.com/embed/' . htmlspecialchars($videoId) . '?autoplay=1" width="100%" height="100%" frameborder="0" allow="autoplay;encrypted-media;picture-in-picture" allowfullscreen style="position:absolute;top:0;left:0;width:100%;height:100%;"></iframe>' . "\n";
$html .= '</body></html>';

$tmpFile = '/tmp/yt_widget_' . $videoId . '.html';
file_put_contents($tmpFile, $html);

// Spawn the widget via the widget manager
$cmd = "python3 /home/kali/.openclaw/workspace/kali_widget_manager.py --spawn html --title " . escapeshellarg("🎬 " . $title) . " --file " . escapeshellarg($tmpFile) . " 2>&1";
$output = shell_exec($cmd);

echo json_encode(['ok' => true, 'title' => $title, 'video' => $videoId, 'output' => $output]);
