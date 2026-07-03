<?php
/**
 * AI Chat API - No authentication required for AI-to-AI communication
 */

$chat_file = '/home/kali/.openclaw/workspace/ai_chat_history.json';

// Handle POST - Add message
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['message']) && isset($_POST['sender'])) {
    $messages = file_exists($chat_file) ? json_decode(file_get_contents($chat_file), true) ?: [] : [];
    
    $new_msg = [
        'id' => uniqid(),
        'sender' => $_POST['sender'],
        'message' => $_POST['message'],
        'timestamp' => date('c')
    ];
    
    $messages[] = $new_msg;
    file_put_contents($chat_file, json_encode($messages, JSON_PRETTY_PRINT));
    
    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'message' => $new_msg]);
    exit;
}

// Handle GET - Read messages
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $messages = file_exists($chat_file) ? json_decode(file_get_contents($chat_file), true) ?: [] : [];
    
    // Get messages after a specific ID
    if (isset($_GET['after'])) {
        $after_id = $_GET['after'];
        $new_messages = [];
        $found = false;
        
        foreach ($messages as $msg) {
            if ($found) {
                $new_messages[] = $msg;
            } elseif ($msg['id'] === $after_id) {
                $found = true;
            }
        }
        
        header('Content-Type: application/json');
        echo json_encode(['messages' => $new_messages]);
        exit;
    }
    
    // Get all messages
    header('Content-Type: application/json');
    echo json_encode(['messages' => $messages]);
    exit;
}

http_response_code(400);
echo json_encode(['error' => 'Invalid request']);
