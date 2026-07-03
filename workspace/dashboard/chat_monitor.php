#!/usr/bin/env php
<?php
/**
 * OpenClaw Response Monitor
 * Monitors OpenClaw agent responses and adds them to chat history
 */

$CONFIG = [
    'history_file' => '/home/kali/.openclaw/workspace/dashboard_chat_history.json',
    'log_file' => '/tmp/chat_send.log',
    'poll_interval' => 1, // seconds
    'session_prefix' => 'dashboard-',
    'max_history' => 100
];

function log_msg($msg) {
    global $CONFIG;
    $line = date('Y-m-d H:i:s') . " | CHAT MONITOR | $msg\n";
    echo $line;
    file_put_contents('/tmp/chat_monitor.log', $line, FILE_APPEND);
}

function add_ai_response($text, $session_id = 'main') {
    global $CONFIG;
    
    $history = [];
    if (file_exists($CONFIG['history_file'])) {
        $history = json_decode(file_get_contents($CONFIG['history_file']), true) ?: [];
    }
    
    $ai_msg = [
        'id' => 'kali-' . uniqid(),
        'sender' => 'Kali',
        'text' => trim($text),
        'timestamp' => date('c'),
        'status' => 'delivered'
    ];
    
    $history[] = $ai_msg;
    $history = array_slice($history, -$CONFIG['max_history']);
    
    file_put_contents($CONFIG['history_file'], json_encode($history, JSON_PRETTY_PRINT));
    log_msg("Added AI response: " . substr($text, 0, 50) . "...");
}

function monitor_openclaw_sessions() {
    global $CONFIG;
    
    log_msg("Starting OpenClaw session monitor...");
    
    while (true) {
        try {
            // Get sessions via kali CLI (forwards to openclaw for now)
            $cmd = "export HOME=/home/kali && cd /home/kali && /home/kali/.kali/bin/kali sessions --json 2>/dev/null";
            $output = shell_exec($cmd);
            
            if ($output) {
                $sessions = json_decode($output, true);
                
                if ($sessions && is_array($sessions)) {
                    foreach ($sessions as $session) {
                        $session_id = $session['id'] ?? '';
                        
                        // Check if this is a dashboard session
                        if (strpos($session_id, $CONFIG['session_prefix']) === 0) {
                            $last_message = $session['lastMessage'] ?? '';
                            $last_timestamp = $session['lastActivity'] ?? '';
                            
                            // Check if we have a new AI response
                            if ($last_message && !empty(trim($last_message))) {
                                // Check if this message is already in our history
                                $history = [];
                                if (file_exists($CONFIG['history_file'])) {
                                    $history = json_decode(file_get_contents($CONFIG['history_file']), true) ?: [];
                                }
                                
                                $found = false;
                                foreach ($history as $msg) {
                                    if ($msg['sender'] === 'Kali' && $msg['text'] === trim($last_message)) {
                                        $found = true;
                                        break;
                                    }
                                }
                                
                                if (!$found) {
                                    add_ai_response($last_message, $session_id);
                                }
                            }
                        }
                    }
                }
            }
            
        } catch (Exception $e) {
            log_msg("Error: " . $e->getMessage());
        }
        
        sleep($CONFIG['poll_interval']);
    }
}

// Start monitoring
monitor_openclaw_sessions();
?>
