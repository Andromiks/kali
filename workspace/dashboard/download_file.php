<?php
require_once 'config.php';
requireLogin();

$filename = $_GET['file'] ?? '';
$filepath = __DIR__ . '/reports/' . basename($filename);

// Also check Inbox/Chat folder
if (!file_exists($filepath)) {
    $inbox_path = '/home/kali/Desktop/Inbox/Chat/' . basename($filename);
    if (file_exists($inbox_path)) {
        $filepath = $inbox_path;
    }
}

if (!file_exists($filepath)) {
    http_response_code(404);
    die('File not found');
}

$ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
$content_types = [
    'pdf' => 'application/pdf',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'csv' => 'text/csv'
];

header('Content-Type: ' . ($content_types[$ext] ?? 'application/octet-stream'));

// PDFs open in browser, others download
if ($ext === 'pdf') {
    header('Content-Disposition: inline; filename="' . basename($filename) . '"');
} else {
    header('Content-Disposition: attachment; filename="' . basename($filename) . '"');
}

header('Content-Length: ' . filesize($filepath));
readfile($filepath);
