<?php
require_once '../config.php';
header('Content-Type: application/json');

$messages = [];
// Get from session or file
$history_file = '/home/kali/.openclaw/workspace/dashboard_chat_history.json';
if (file_exists($history_file)) {
    $messages = json_decode(file_get_contents($history_file), true) ?: [];
}

echo json_encode(['messages' => array_slice($messages, -50)]);
?>
