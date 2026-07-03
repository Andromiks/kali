<?php
// Dashboard API - Receives Kali replies and broadcasts to dashboard
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$chat_file = '/home/kali/.openclaw/workspace/dashboard_chat_history.json';

// Handle POST - Kali sending reply back to dashboard
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if ($input && isset($input['text'])) {
        $text = trim($input['text']);
        $sender = $input['sender'] ?? 'Kali';
        
        if (!empty($text)) {
            // Load history
            $history = [];
            if (file_exists($chat_file)) {
                $history = json_decode(file_get_contents($chat_file), true) ?: [];
            }
            
            // Add Kali reply
            $history[] = [
                'id' => uniqid('kali-'),
                'sender' => $sender,
                'text' => $text,
                'timestamp' => date('c'),
                'source' => 'api'
            ];
            
            // Keep last 100
            $history = array_slice($history, -100);
            file_put_contents($chat_file, json_encode($history, JSON_PRETTY_PRINT));
            
            echo json_encode(['success' => true]);
            error_log("[Dashboard API] Added reply from $sender: " . substr($text, 0, 50));
            exit;
        }
    }
    
    echo json_encode(['success' => false, 'error' => 'Invalid request']);
    exit;
}

// Handle GET - Just return status
echo json_encode(['status' => 'ok', 'service' => 'dashboard-api']);
