<?php
/**
 * File serving endpoint for Chat2
 * Serves files from allowed local paths so the browser can download/open them.
 * 
 * Usage: serve_file.php?path=/home/kali/Desktop/KNOWLEDGE/report.pdf
 *        serve_file.php?path=/home/kali/Desktop/KNOWLEDGE/report.pdf&download=1
 */
require_once 'config.php';
requireLogin();

$requested = $_GET['path'] ?? '';
$forceDownload = !empty($_GET['download']);

if (empty($requested)) {
    http_response_code(400);
    die('No path specified');
}

// Quick existence check (used by renderFileDownloads to verify before showing buttons)
$checkOnly = !empty($_GET['check']);

// Resolve path
if (strpos($requested, '/') === 0) {
    $filepath = $requested;
} elseif (strpos($requested, 'reports/') === 0) {
    $filepath = __DIR__ . '/' . $requested;
} else {
    $filepath = __DIR__ . '/' . $requested;
}

$filepath = realpath($filepath);

// Security: only serve from allowed directories
$allowed_prefixes = [
    realpath(__DIR__ . '/reports'),
    realpath(__DIR__ . '/uploads'),
    realpath('/home/kali/.openclaw/workspace'),
    '/home/kali/Desktop',
    '/home/kali/Documents',
    '/home/kali/Pictures',
    '/home/kali/Downloads',
    '/tmp',
    '/mnt/knowledge_share',
    '/mnt/backup_share',
];

$allowed = false;
foreach ($allowed_prefixes as $prefix) {
    if ($prefix && $filepath && strpos($filepath, $prefix) === 0) {
        $allowed = true;
        break;
    }
}

if (!$allowed || !$filepath || !file_exists($filepath)) {
    http_response_code(404);
    if ($checkOnly) {
        header('Content-Type: application/json');
        die(json_encode(['exists' => false]));
    }
    die('File not found or access denied');
}

// If just checking existence, return 200 OK
if ($checkOnly) {
    header('Content-Type: application/json');
    echo json_encode(['exists' => true, 'size' => filesize($filepath)]);
    exit;
}

$ext = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));
$content_types = [
    'pdf'  => 'application/pdf',
    'doc'  => 'application/msword',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xls'  => 'application/vnd.ms-excel',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'csv'  => 'text/csv',
    'txt'  => 'text/plain',
    'md'   => 'text/markdown',
    'json' => 'application/json',
    'xml'  => 'application/xml',
    'html' => 'text/html',
    'zip'  => 'application/zip',
    'tar'  => 'application/x-tar',
    'gz'   => 'application/gzip',
    'png'  => 'image/png',
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'gif'  => 'image/gif',
    'webp' => 'image/webp',
    'svg'  => 'image/svg+xml',
    'mp4'  => 'video/mp4',
    'mp3'  => 'audio/mpeg',
    'wav'  => 'audio/wav',
];

$contentType = $content_types[$ext] ?? 'application/octet-stream';
$basename = basename($filepath);

header('Content-Type: ' . $contentType);
header('Content-Length: ' . filesize($filepath));

// PDFs and images open inline by default, everything else downloads
$inlineTypes = ['pdf', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'txt', 'html', 'mp4', 'mp3', 'wav', 'ogg'];
if ($forceDownload || !in_array($ext, $inlineTypes)) {
    header('Content-Disposition: attachment; filename="' . $basename . '"');
} else {
    header('Content-Disposition: inline; filename="' . $basename . '"');
}

header('Cache-Control: public, max-age=3600');
readfile($filepath);
