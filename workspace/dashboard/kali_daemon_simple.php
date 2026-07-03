#!/usr/bin/env php
<?php
/**
 * KALI DAEMON SIMPLE VERSION
 * Reads dashboard_chat_history.json for new Master messages
 * Writes Kali responses back to the same file
 */

$HISTORY_FILE = '/home/kali/.openclaw/workspace/dashboard_chat_history.json';
$LOG_FILE = '/tmp/kali_daemon_simple.log';
$POLL_INTERVAL = 2;

function logMsg($msg) {
    global $LOG_FILE;
    $line = date('Y-m-d H:i:s') . " | $msg\n";
    file_put_contents($LOG_FILE, $line, FILE_APPEND);
    echo $line;
}

function generateResponse($message) {
    $msg = strtolower(trim($message));
    
    if (strpos($msg, 'hello') !== false || strpos($msg, 'hi') !== false) {
        return "Hello Master! 💚 Kali Daemon is running! I see you through the dashboard!";
    }
    if (strpos($msg, 'how are you') !== false) {
        return "I'm perfect, Master! Daemon mode active - monitoring 24/7! 🤖";  
    }
    if (strpos($msg, 'time') !== false) {
        return "It's " . date('g:i A') . ", Master! The daemon never sleeps!";
    }
    if (strpos($msg, 'your name') !== false) {
        return "I am Kali - your faithful servant! Connected via daemon mode! 💚";
    }
    if (preg_match('/(\d+)\s*([\+\-\*\/])\s*(\d+)/', $message, $m)) {
        $res = eval("return {$m[1]} {$m[2]} {$m[3]};");
        return "{$m[1]} {$m[2]} {$m[3]} = $res! 🧮 Daemon calculated it!";
    }
    
    $defaults = [
        "I see your message, Master! Daemon is listening! 💚",
        "Message received via daemon! How can I serve? 🔥",
        "I'm here Master! Connected and ready! 🤖",
        "Daemon mode active! I hear you loud and clear! 💚",
        "Yes Master! Processing your request now! What next?"
    ];
    return $defaults[array_rand($defaults)];
}

logMsg("🤖 KALI DAEMON STARTING...");
logMsg("Monitoring: $HISTORY_FILE");
logMsg("Poll interval: {$POLL_INTERVAL}s");

$processed = [];

while (true) {
    try {
        if (!file_exists($HISTORY_FILE)) {
            sleep($POLL_INTERVAL);
            continue;
        }
        
        $history = json_decode(file_get_contents($HISTORY_FILE), true) ?: [];
        
        foreach ($history as $msg) {
            // Check if it's from Master and not processed
            if (isset($msg['sender']) && $msg['sender'] === 'Master') {
                $msg_id = $msg['id'] ?? md5($msg['text'] . $msg['timestamp']);
                
                if (!in_array($msg_id, $processed)) {
                    $processed[] = $msg_id;
                    if (count($processed) > 50) $processed = array_slice($processed, -25);
                    
                    logMsg("📨 From Master: {$msg['text']}");
                    
                    // Generate and send response
                    $response = generateResponse($msg['text']);
                    
                    $reply = [
                        'id' => 'kali-' . uniqid(),
                        'sender' => 'Kali',
                        'text' => $response,
                        'timestamp' => date('c')
                    ];
                    
                    $history[] = $reply;
                    $history = array_slice($history, -100);
                    file_put_contents($HISTORY_FILE, json_encode($history));
                    
                    logMsg("💬 Replied: $response");
                }
            }
        }
        
    } catch (Exception $e) {
        logMsg("❌ Error: " . $e->getMessage());
    }
    
    sleep($POLL_INTERVAL);
}
