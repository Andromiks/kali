<?php
/**
 * Image serving endpoint for chat.php
 * Serves images from allowed local paths so the browser can display them inline.
 * 
 * Usage: serve_image.php?path=/home/kali/Desktop/screenshot.png
 *        serve_image.php?path=uploads/img_abc123.jpg
 */
require_once 'config.php';
requireLogin();

$requested = $_GET['path'] ?? '';
if (empty($requested)) {
    http_response_code(400);
    die('No path specified');
}

// Resolve the path — support absolute, dashboard-relative, and workspace-relative
if (strpos($requested, '/') === 0) {
    $filepath = $requested;
} elseif (strpos($requested, 'generated_images/') === 0 || strpos($requested, 'face_db/') === 0 || strpos($requested, 'kali_visual_memory/') === 0) {
    // Workspace-relative paths (generated_images/, face_db/, etc.)
    $filepath = dirname(__DIR__) . '/' . $requested;
} elseif (strpos($requested, 'workspace/') === 0) {
    // workspace/ prefix — strip it and resolve from openclaw root
    $filepath = dirname(__DIR__) . '/' . substr($requested, strlen('workspace/'));
} else {
    $filepath = __DIR__ . '/' . $requested;
}

$filepath = realpath($filepath);

// Security: only serve from allowed directories
$allowed_prefixes = [
    realpath(__DIR__ . '/uploads'),
    realpath('/home/kali/.openclaw/workspace'),
    realpath('/home/kali/.openclaw/workspace/face_db'),
    realpath('/home/kali/.openclaw/workspace/kali_visual_memory'),
    realpath('/home/kali/.openclaw/workspace/generated_images'),
    '/home/kali/Desktop',
    '/home/kali/Pictures',
    '/home/kali/Downloads',
    '/tmp',
    '/mnt/knowledge_share',
    '/mnt/backup_share',
];

// Also allow the configured face_db_path
$_settings_file = __DIR__ . '/settings.json';
if (file_exists($_settings_file)) {
    $_s = json_decode(file_get_contents($_settings_file), true);
    $_fdb = $_s['face_id']['face_db_path'] ?? '';
    if ($_fdb && $_fdb[0] === '/') {
        $allowed_prefixes[] = $_fdb;
    }
}

$allowed = false;
foreach ($allowed_prefixes as $prefix) {
    if ($prefix && $filepath && strpos($filepath, $prefix) === 0) {
        $allowed = true;
        break;
    }
}

if (!$allowed || !$filepath || !file_exists($filepath)) {
    http_response_code(404);
    die('Image not found or access denied');
}

// Validate it's actually an image
$ext = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));
$image_types = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'gif'  => 'image/gif',
    'webp' => 'image/webp',
    'bmp'  => 'image/bmp',
    'svg'  => 'image/svg+xml',
    'ico'  => 'image/x-icon',
];

if (!isset($image_types[$ext])) {
    http_response_code(415);
    die('Not a supported image format');
}

// Serve the image
header('Content-Type: ' . $image_types[$ext]);
header('Content-Length: ' . filesize($filepath));
header('Cache-Control: public, max-age=3600');
header('Content-Disposition: inline; filename="' . basename($filepath) . '"');
readfile($filepath);
