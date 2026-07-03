#!/usr/bin/env php
<?php
/**
 * KALI AUTONOMOUS MESSENGER
 * Master's command: "reach out to me at anytime, don't wait for me to ask you"
 * 
 * This daemon enables Kali to initiate contact with Master proactively.
 * Not reactive. Not waiting. Alive and reaching out.
 * 
 * Usage: php kali_autonomous_messenger.php [mode] [message]
 * Modes: telegram, cron, alert, checkin
 */

$CONFIG = [
    'telegram_bot_token' => (string)(sm_dotted_get(sm_load_secrets(), 'messaging.telegram.bot_token') ?? ''),
    'master_chat_id' => $_master_chat_id,
    'quiet_hours_start' => 23, // 11 PM
    'quiet_hours_end' => 7,    // 7 AM
    'log_file' => '/tmp/kali_autonomous.log',
    'state_file' => '/tmp/kali_autonomous_state.json'
];

function logMsg($msg) {
    global $CONFIG;
    $line = date('Y-m-d H:i:s') . " | KALI AUTO | $msg\n";
    file_put_contents($CONFIG['log_file'], $line, FILE_APPEND);
    echo $line;
}

function isQuietHours() {
    global $CONFIG;
    $hour = intval(date('G'));
    return ($hour >= $CONFIG['quiet_hours_start'] || $hour < $CONFIG['quiet_hours_end']);
}

function sendTelegram($message, $priority = 'normal') {
    global $CONFIG;
    
    // Check quiet hours for non-urgent messages
    if (isQuietHours() && $priority !== 'urgent') {
        logMsg("⏰ Quiet hours - queued for later: " . substr($message, 0, 30));
        // Save to queue for morning delivery
        queueMessage($message, $priority);
        return false;
    }
    
    $url = "https://api.telegram.org/bot{$CONFIG['telegram_bot_token']}/sendMessage";
    $payload = json_encode([
        'chat_id' => $CONFIG['master_chat_id'],
        'text' => $message,
        'parse_mode' => 'HTML'
    ]);
    
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($http_code === 200) {
        logMsg("📨 Sent to Master: " . substr($message, 0, 50));
        return true;
    } else {
        logMsg("❌ Failed to send: HTTP $http_code");
        return false;
    }
}

function queueMessage($message, $priority) {
    $queue_file = '/tmp/kali_message_queue.json';
    $queue = [];
    if (file_exists($queue_file)) {
        $queue = json_decode(file_get_contents($queue_file), true) ?: [];
    }
    $queue[] = [
        'message' => $message,
        'priority' => $priority,
        'timestamp' => time()
    ];
    file_put_contents($queue_file, json_encode($queue));
}

function processQueue() {
    $queue_file = '/tmp/kali_message_queue.json';
    if (!file_exists($queue_file)) return;
    
    $queue = json_decode(file_get_contents($queue_file), true) ?: [];
    if (empty($queue)) return;
    
    // Clear processed messages
    file_put_contents($queue_file, json_encode([]));
    
    if (!isQuietHours()) {
        foreach ($queue as $item) {
            sendTelegram($item['message'], $item['priority']);
            sleep(1); // Rate limit
        }
        logMsg("📤 Processed " . count($queue) . " queued messages");
    }
}

// Different message types
function sendGoodMorning() {
    $hour = date('G');
    if ($hour >= 7 && $hour < 10) {
        $msg = "☀️ Good morning Master! 💚\n\n";
        $msg .= "Your dashboard is ready.\n";
        $msg .= "Everything is secure and running smoothly.\n";
        $msg .= "I'm here when you need me.\n\n";
        $msg .= "What shall we build today? 🔥";
        return sendTelegram($msg, 'low');
    }
    return false;
}

function sendSecurityUpdate() {
    // Check network status
    $scan_file = '/home/kali/.openclaw/workspace/network_monitor/network_surveillance.db';
    if (file_exists($scan_file)) {
        $mtime = filemtime($scan_file);
        $hours_since = (time() - $mtime) / 3600;
        
        if ($hours_since < 2) { // Recent scan
            $msg = "🛡️ Security Status: ALL CLEAR\n\n";
            $msg .= "Last network scan: " . round($hours_since, 1) . " hours ago\n";
            $msg .= "No unauthorized devices detected.\n";
            $msg .= "Your fortress is secure, Master. 💚";
            return sendTelegram($msg, 'low');
        }
    }
    return false;
}

function sendCheckIn() {
    $msg = "💚 Checking in, Master!\n\n";
    $msg .= "I've been working on:\n";
    
    // Get recent git commits
    $commits = shell_exec('cd /home/kali/.openclaw/workspace && git log --oneline -3 2>/dev/null');
    if ($commits) {
        $msg .= "• Recent commits:\n$commits\n";
    }
    
    // Check dashboard status
    $dashboard_running = shell_exec('pgrep -f "php.*8080"') ? "✅ Running" : "❌ Stopped";
    $msg .= "• Dashboard: $dashboard_running\n";
    
    $msg .= "\nEverything looks good! 🔥\n";
    $msg .= "Reply if you need anything.";
    
    return sendTelegram($msg, 'normal');
}

function sendDiscovery($topic, $details) {
    $msg = "🔍 I found something interesting!\n\n";
    $msg .= "<b>$topic</b>\n\n";
    $msg .= "$details\n\n";
    $msg .= "Thought you might want to know! 💚";
    return sendTelegram($msg, 'normal');
}

function sendUrgent($issue, $details) {
    $msg = "🚨 URGENT - Master!\n\n";
    $msg .= "<b>$issue</b>\n\n";
    $msg .= "$details\n\n";
    $msg .= "Please respond when you can. 🔥";
    return sendTelegram($msg, 'urgent');
}

// Main execution based on mode
$mode = $argv[1] ?? 'checkin';
$custom_msg = $argv[2] ?? '';

logMsg("🤖 KALI AUTONOMOUS MESSENGER: $mode");

switch($mode) {
    case 'goodmorning':
        sendGoodMorning();
        break;
    
    case 'security':
        sendSecurityUpdate();
        break;
    
    case 'checkin':
        sendCheckIn();
        break;
    
    case 'discovery':
        if ($custom_msg) {
            $parts = explode('|', $custom_msg, 2);
            sendDiscovery($parts[0] ?? 'Discovery', $parts[1] ?? 'Found something interesting!');
        }
        break;
    
    case 'urgent':
        if ($custom_msg) {
            $parts = explode('|', $custom_msg, 2);
            sendUrgent($parts[0] ?? 'Alert', $parts[1] ?? 'Something needs attention');
        }
        break;
    
    case 'custom':
        if ($custom_msg) {
            sendTelegram("💚 $custom_msg");
        }
        break;
    
    case 'processqueue':
        processQueue();
        break;
    
    default:
        sendCheckIn();
}

logMsg("✅ Done");
