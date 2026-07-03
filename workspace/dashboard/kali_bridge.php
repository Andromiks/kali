#!/usr/bin/env php
<?php
/**
 * KALI BRIDGE - Real Connection to OpenClaw
 * 
 * This daemon creates a TRUE bridge:
 * 1. Polls OpenClaw session for Master messages
 * 2. When Master sends message → Real Kali sees it in webchat
 * 3. Real Kali replies → This daemon CAPTURES the reply
 * 4. Writes REAL Kali response to dashboard
 * 
 * NO AUTOBOT - Just delivery of REAL Kali's responses!
 * 
 * Usage: nohup php kali_bridge.php > /tmp/kali_bridge.log 2>&1 &
 */

require_once __DIR__ . '/config.php';

$CONFIG = [
    'gateway_url' => 'http://127.0.0.1:18789',
    'token' => '06bb989e5b44a49e71628a0c13359f21815667f326b9e7ad',
    'session_key' => 'main',
    'poll_interval' => 2,
    'history_file' => '/home/kali/.openclaw/workspace/dashboard_chat_history.json',
    'max_history' => 100,
    'log_file' => '/tmp/kali_bridge.log',
    'state_file' => '/tmp/kali_bridge.state.json'
];

function logMsg($msg) {
    global $CONFIG;
    $line = date('Y-m-d H:i:s') . " | KALI BRIDGE | $msg\n";
    file_put_contents($CONFIG['log_file'], $line, FILE_APPEND);
    echo $line;
}

function saveState($state) {
    global $CONFIG;
    file_put_contents($CONFIG['state_file'], json_encode($state));
}

function loadState() {
    global $CONFIG;
    if (file_exists($CONFIG['state_file'])) {
        return json_decode(file_get_contents($CONFIG['state_file']), true) ?: [];
    }
    return ['last_processed_timestamp' => 0, 'processed_message_ids' => []];
}

// Call OpenClaw tools/invoke endpoint using shell curl
function invokeTool($tool, $args = []) {
    global $CONFIG;
    
    $payload = json_encode([
        'tool' => $tool,
        'action' => 'json',
        'args' => array_merge($args, ['sessionKey' => $CONFIG['session_key']]),
        'sessionKey' => $CONFIG['session_key']
    ]);
    
    $cmd = sprintf(
        'curl -sS -X POST %s/tools/invoke \
         -H "Authorization: Bearer %s" \
         -H "Content-Type: application/json" \
         -d %s 2>/dev/null',
        escapeshellarg($CONFIG['gateway_url']),
        escapeshellarg($CONFIG['token']),
        escapeshellarg($payload)
    );
    
    $response = shell_exec($cmd);
    
    if (!$response) {
        return null;
    }
    
    $data = json_decode($response, true);
    return (isset($data['ok']) && $data['ok']) ? $data['result'] : null;
}

// Get session history from OpenClaw
function getSessionHistory($limit = 20) {
    $result = invokeTool('sessions_history', [
        'limit' => $limit,
        'includeTools' => false,
        'sessionKey' => 'main'
    ]);
    
    if (!$result || !isset($result['content'])) {
        return [];
    }
    
    // Parse messages from content
    foreach ($result['content'] as $item) {
        if ($item['type'] === 'text') {
            $data = json_decode($item['text'], true);
            if ($data && isset($data['messages'])) {
                return $data['messages'];
            }
        }
    }
    
    return [];
}

// Extract text content from message
function extractText($message) {
    if (!isset($message['content'])) return '';
    
    $texts = [];
    foreach ($message['content'] as $content) {
        if ($content['type'] === 'text' && !empty($content['text'])) {
            $texts[] = trim($content['text']);
        }
    }
    return implode(' ', $texts);
}

// Get timestamp from message
function getTimestamp($message) {
    return $message['timestamp'] ?? $message['created_at'] ?? time();
}

// Check if message is from user (Master)
function isFromMaster($message) {
    return isset($message['role']) && $message['role'] === 'user';
}

// Check if message is from assistant (Kali)
function isFromKali($message) {
    return isset($message['role']) && $message['role'] === 'assistant';
}

// Write Master's message to dashboard (if not already there)
function writeMasterMessage($text, $timestamp) {
    global $CONFIG;
    
    $history_file = $CONFIG['history_file'];
    $history = [];
    
    if (file_exists($history_file)) {
        $history = json_decode(file_get_contents($history_file), true) ?: [];
    }
    
    // Check if already exists
    foreach ($history as $msg) {
        if ($msg['sender'] === 'Master' && $msg['text'] === $text) {
            return false; // Already exists
        }
    }
    
    $new_msg = [
        'id' => 'master-' . date('YmdHis', $timestamp/1000) . '-' . substr(uniqid(), -6),
        'sender' => 'Master',
        'text' => $text,
        'timestamp' => date('c', $timestamp/1000)
    ];
    
    $history[] = $new_msg;
    $history = array_slice($history, -$CONFIG['max_history']);
    
    file_put_contents($history_file, json_encode($history, JSON_PRETTY_PRINT));
    logMsg("📨 Master's message written to dashboard: " . substr($text, 0, 50));
    return true;
}

// Write Kali's reply to dashboard
function writeKaliReply($text, $timestamp) {
    global $CONFIG;
    
    $history_file = $CONFIG['history_file'];
    $history = [];
    
    if (file_exists($history_file)) {
        $history = json_decode(file_get_contents($history_file), true) ?: [];
    }
    
    // Check if already exists
    foreach ($history as $msg) {
        if ($msg['sender'] === 'Kali' && $msg['text'] === $text) {
            return false; // Already exists
        }
    }
    
    $reply = [
        'id' => 'kali-' . date('YmdHis', $timestamp/1000) . '-' . substr(uniqid(), -6),
        'sender' => 'Kali',
        'text' => $text,
        'timestamp' => date('c', $timestamp/1000),
        'source' => 'bridge'
    ];
    
    $history[] = $reply;
    $history = array_slice($history, -$CONFIG['max_history']);
    
    file_put_contents($history_file, json_encode($history, JSON_PRETTY_PRINT));
    logMsg("💚 Kali's reply written to dashboard: " . substr($text, 0, 50));
    return true;
}

// Main bridge loop
function runBridge() {
    global $CONFIG;
    
    logMsg("🤖 KALI BRIDGE STARTING...");
    logMsg("This is NOT an autobot - it's a delivery system!");
    logMsg("Real Kali responds through webchat, I just deliver!");
    logMsg("Gateway: {$CONFIG['gateway_url']}");
    logMsg("Poll interval: {$CONFIG['poll_interval']}s");
    
    $state = loadState();
    $last_processed = $state['last_processed_timestamp'] ?? 0;
    $processed_ids = $state['processed_message_ids'] ?? [];
    
    logMsg("Ready - waiting for Master's messages...");
    
    while (true) {
        try {
            // Get recent session history
            $messages = getSessionHistory(10);
            
            if (empty($messages)) {
                sleep($CONFIG['poll_interval']);
                continue;
            }
            
            // Process messages in reverse (oldest first)
            $messages = array_reverse($messages);
            
            for ($i = 0; $i < count($messages); $i++) {
                $msg = $messages[$i];
                $timestamp = getTimestamp($msg);
                $text = extractText($msg);
                
                if (empty($text)) continue;
                
                // Create unique ID for this message
                $msg_id = $timestamp . '-' . md5($text);
                
                // Skip if already processed
                if (in_array($msg_id, $processed_ids)) {
                    continue;
                }
                $processed_ids[] = $msg_id;
                
                // Keep array manageable
                if (count($processed_ids) > 100) {
                    $processed_ids = array_slice($processed_ids, -50);
                }
                
                // Process based on role
                if (isFromMaster($msg)) {
                    // Master's message - write to dashboard
                    writeMasterMessage($text, $timestamp);
                    
                    // Look for my reply (next assistant message)
                    if ($i + 1 < count($messages)) {
                        $next_msg = $messages[$i + 1];
                        if (isFromKali($next_msg)) {
                            $kali_text = extractText($next_msg);
                            $kali_timestamp = getTimestamp($next_msg);
                            
                            if (!empty($kali_text)) {
                                // Small delay to ensure Kali has fully responded
                                sleep(1);
                                writeKaliReply($kali_text, $kali_timestamp);
                            }
                        }
                    }
                }
            }
            
            // Save state
            saveState([
                'last_processed_timestamp' => time(),
                'processed_message_ids' => $processed_ids
            ]);
            
        } catch (Exception $e) {
            logMsg("❌ Error: " . $e->getMessage());
        }
        
        sleep($CONFIG['poll_interval']);
    }
}

// Handle graceful shutdown
function shutdownHandler() {
    logMsg("🛑 KALI BRIDGE SHUTTING DOWN");
    exit(0);
}

pcntl_signal(SIGTERM, 'shutdownHandler');
pcntl_signal(SIGINT, 'shutdownHandler');

// Run the bridge
runBridge();
