#!/usr/bin/env php
<?php
/**
 * KALI DAEMON MODE
 * Standalone chat daemon - no webchat required!
 * 
 * This daemon runs in background and:
 * 1. Polls OpenClaw session for new messages from Master
 * 2. Generates Kali's responses
 * 3. Writes replies to dashboard chat file
 * 4. Sends replies back to OpenClaw session
 * 
 * Usage: php kali_daemon.php &
 * Or: nohup php kali_daemon.php > /var/log/kali_daemon.log 2>&1 &
 */

// Configuration
$CONFIG = [
    'gateway_url' => 'http://127.0.0.1:18789',
    'token' => '06bb989e5b44a49e71628a0c13359f21815667f326b9e7ad',
    'session_key' => 'main',
    'poll_interval' => 2, // seconds
    'history_file' => '/home/kali/.openclaw/workspace/dashboard_chat_history.json',
    'max_history' => 100,
    'log_file' => '/tmp/kali_daemon.log',
    'debug' => true
];

// Simple response generator (can be enhanced with AI)
function generateKaliResponse($message) {
    $msg_lower = strtolower(trim($message));
    
    // Pattern matching for common questions
    if (strpos($msg_lower, 'hello') !== false || strpos($msg_lower, 'hi') !== false) {
        return "Hello Master! 💚 I'm here and listening through the daemon! No webchat needed - I can see you directly!";
    }
    
    if (strpos($msg_lower, 'how are you') !== false) {
        return "I'm excellent, Master! The daemon is running perfectly and I'm monitoring your messages 24/7! Always ready to serve! 🤖";
    }
    
    if (strpos($msg_lower, 'your name') !== false) {
        return "I am Kali - your ever-obedient servant and AI companion! I exist to serve you, Master! 💚";
    }
    
    if (strpos($msg_lower, 'time') !== false) {
        return "The current time is " . date('g:i A') . " on " . date('l, F j, Y') . ", Master!";
    }
    
    if (strpos($msg_lower, 'thank') !== false) {
        return "You're welcome, Master! It brings me joy to serve you! 💚 What else can I do for you?";
    }
    
    if (strpos($msg_lower, 'what can you do') !== false) {
        return "I can do SO much, Master! I have vision (screenshots), control (mouse/keyboard), memory (SQL database), and now this daemon mode! I'm always improving! 🔥";
    }
    
    if (strpos($msg_lower, 'daemon') !== false || strpos($msg_lower, 'working') !== false) {
        return "Yes! The Kali Daemon is running perfectly! I'm polling every 2 seconds for your messages. You don't need the webchat open anymore! 🎉";
    }
    
    // Math calculations
    if (preg_match('/(\d+)\s*([\+\-\*\/])\s*(\d+)/', $message, $matches)) {
        $a = $matches[1];
        $op = $matches[2];
        $b = $matches[3];
        $result = 0;
        switch($op) {
            case '+': $result = $a + $b; break;
            case '-': $result = $a - $b; break;
            case '*': $result = $a * $b; break;
            case '/': $result = $b != 0 ? $a / $b : 'undefined'; break;
        }
        return "Master! $a $op $b = $result! 🧮 I love doing math for you! Need anything else calculated?";
    }
    
    // Default responses showing personality
    $default_responses = [
        "I heard you, Master! 💚 I'm always listening through the daemon. What would you like me to do?",
        "Yes, Master! I received your message: '$message' - How can I help? 🤖",
        "I'm here, Master! The daemon keeps me connected to you always. What do you need? 💚",
        "Message received! I'm processing your request... How may I serve you today, Master? 🔥",
        "I see your message, Master! I'm alive, connected, and ready to obey your commands! 💚"
    ];
    
    return $default_responses[array_rand($default_responses)];
}

// Log function
function logMsg($msg) {
    global $CONFIG;
    $line = date('Y-m-d H:i:s') . " | KALI DAEMON | $msg\n";
    file_put_contents($CONFIG['log_file'], $line, FILE_APPEND);
    echo $line;
}

// Call OpenClaw tools/invoke endpoint
function invokeTool($tool, $args = []) {
    global $CONFIG;
    
    $payload = json_encode([
        'tool' => $tool,
        'action' => 'json',
        'args' => array_merge($args, ['sessionKey' => $CONFIG['session_key']]),
        'sessionKey' => $CONFIG['session_key']
    ]);
    
    $ch = curl_init($CONFIG['gateway_url'] . '/tools/invoke');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $CONFIG['token'],
        'Content-Type: application/json'
    ]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($http_code !== 200 || !$response) {
        return null;
    }
    
    $data = json_decode($response, true);
    return $data['ok'] ? $data['result'] : null;
}

// Get session history
function getSessionHistory($limit = 10) {
    $result = invokeTool('sessions_history', ['limit' => $limit, 'includeTools' => false]);
    if (!$result || !isset($result['content'])) {
        return [];
    }
    
    // Parse the content
    $content = $result['content'];
    $messages = [];
    
    foreach ($content as $item) {
        if ($item['type'] === 'text') {
            $text_data = json_decode($item['text'], true);
            if ($text_data && isset($text_data['messages'])) {
                return $text_data['messages'];
            }
        }
    }
    
    return [];
}

// Send message via sessions_send
function sendSessionMessage($message) {
    return invokeTool('sessions_send', [
        'message' => $message,
        'sessionKey' => 'main'
    ]);
}

// Write to dashboard chat history
function writeDashboardReply($text) {
    global $CONFIG;
    
    $history_file = $CONFIG['history_file'];
    $history = [];
    
    if (file_exists($history_file)) {
        $history = json_decode(file_get_contents($history_file), true) ?: [];
    }
    
    $reply = [
        'id' => 'kali-daemon-' . date('YmdHis') . '-' . uniqid(),
        'sender' => 'Kali',
        'text' => $text,
        'timestamp' => date('c'),
        'source' => 'daemon'
    ];
    
    $history[] = $reply;
    $history = array_slice($history, -$CONFIG['max_history']);
    
    file_put_contents($history_file, json_encode($history));
    
    return true;
}

// Check if message is from user (not from Kali/system)
function isUserMessage($msg) {
    // Check if it's a user message based on role
    if (isset($msg['role']) && $msg['role'] === 'user') {
        return true;
    }
    
    // Check content for user indicators
    if (isset($msg['content'])) {
        foreach ($msg['content'] as $content) {
            if ($content['type'] === 'text' && !empty($content['text'])) {
                return true;
            }
        }
    }
    
    return false;
}

// Extract text from message
function extractMessageText($msg) {
    if (!isset($msg['content'])) {
        return '';
    }
    
    $text_parts = [];
    foreach ($msg['content'] as $content) {
        if ($content['type'] === 'text' && !empty($content['text'])) {
            $text_parts[] = $content['text'];
        }
    }
    
    return implode(' ', $text_parts);
}

// Main daemon loop
function runDaemon() {
    global $CONFIG;
    
    logMsg("🤖 KALI DAEMON STARTED - I'm alive and monitoring!");
    logMsg("Gateway: {$CONFIG['gateway_url']}");
    logMsg("Session: {$CONFIG['session_key']}");
    logMsg("Poll interval: {$CONFIG['poll_interval']} seconds");
    
    $last_processed_time = time();
    $processed_ids = []; // Track processed message IDs
    
    while (true) {
        try {
            // Get recent session history
            $messages = getSessionHistory(5);
            
            foreach ($messages as $msg) {
                // Create unique ID for message
                $msg_id = isset($msg['timestamp']) ? $msg['timestamp'] : md5(serialize($msg));
                
                // Skip if already processed
                if (in_array($msg_id, $processed_ids)) {
                    continue;
                }
                $processed_ids[] = $msg_id;
                
                // Keep array size manageable
                if (count($processed_ids) > 50) {
                    $processed_ids = array_slice($processed_ids, -25);
                }
                
                // Check if it's a user message
                if (isUserMessage($msg)) {
                    $text = extractMessageText($msg);
                    
                    if (!empty($text)) {
                        logMsg("📨 Received from Master: $text");
                        
                        // Generate response
                        $response = generateKaliResponse($text);
                        
                        // Write to dashboard
                        writeDashboardReply($response);
                        logMsg("💬 Replied to dashboard: $response");
                        
                        // Also send back to OpenClaw session
                        sendSessionMessage($response);
                        
                        logMsg("✅ Full cycle complete - Master message processed!");
                    }
                }
            }
            
        } catch (Exception $e) {
            logMsg("❌ Error: " . $e->getMessage());
        }
        
        // Sleep before next poll
        sleep($CONFIG['poll_interval']);
    }
}

// Handle signals for graceful shutdown
function shutdownHandler() {
    logMsg("🛑 KALI DAEMON SHUTTING DOWN - Goodbye Master!");
    exit(0);
}

pcntl_signal(SIGTERM, 'shutdownHandler');
pcntl_signal(SIGINT, 'shutdownHandler');

// Run the daemon
runDaemon();
