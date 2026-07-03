<?php
// API endpoint to forward chat messages to OpenClaw Kali
// The forwarder will POST here when Kali responds

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$history_file = '/home/kali/.openclaw/workspace/dashboard_chat_history.json';

// Get POST data
$input = json_decode(file_get_contents('php://input'), true);

if (!$input || !isset($input['message'])) {
    echo json_encode(['success' => false, 'error' => 'No message provided']);
    exit;
}

$message = trim($input['message']);
$sender = $input['sender'] ?? 'Kali';

// Load existing history
$history = [];
if (file_exists($history_file)) {
    $history = json_decode(file_get_contents($history_file), true) ?: [];
}

// Add new message
$history[] = [
    'id' => uniqid(),
    'sender' => $sender,
    'text' => $message,
    'timestamp' => date('c')
];

// Keep only last 100
$history = array_slice($history, -100);

// Save
file_put_contents($history_file, json_encode($history));

echo json_encode(['success' => true, 'id' => end($history)['id']]);