<?php
/**
 * Kali Push Message API
 * Allows Kali to proactively send messages to the dashboard chat
 * without Master having to send a message first.
 * 
 * Usage (from CLI or curl):
 *   curl -sk -X POST https://localhost:8443/kali_push_message.php \
 *     -H "Content-Type: application/json" \
 *     -d '{"message": "Task complete!", "session": "session_xxx"}'
 * 
 * Or from shell:
 *   php /home/kali/.openclaw/workspace/dashboard/kali_push_message.php \
 *     --message "Task complete!" --session "session_xxx"
 */

require_once __DIR__ . '/ChatSessionManager.php';

date_default_timezone_set('America/Toronto');

$sessionManager = new ChatSessionManager();

// Handle CLI invocation
if (php_sapi_name() === 'cli') {
    $options = getopt('', ['message:', 'session:', 'type:']);
    $message = $options['message'] ?? '';
    $session_id = $options['session'] ?? '';
    $type = $options['type'] ?? 'response';
    
    if (empty($message)) {
        // Also try positional args
        global $argv;
        if (isset($argv[1])) $message = $argv[1];
        if (isset($argv[2])) $session_id = $argv[2];
    }
} else {
    // Handle HTTP POST
    header('Content-Type: application/json');
    header('Cache-Control: no-cache');
    
    // Only allow local requests
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!in_array($remote, ['127.0.0.1', '::1', 'localhost'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Local access only']);
        exit;
    }
    
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'POST only']);
        exit;
    }
    
    $input = json_decode(file_get_contents('php://input'), true);
    $message = trim($input['message'] ?? '');
    $session_id = $input['session'] ?? '';
    $type = $input['type'] ?? 'response';
}

// If no session specified, find the most recent active session
if (empty($session_id)) {
    $sessions = $sessionManager->getAllSessions();
    if (!empty($sessions)) {
        $session_id = $sessions[0]['id']; // Most recently updated
    }
}

if (empty($message)) {
    $result = ['success' => false, 'error' => 'No message provided'];
    if (php_sapi_name() === 'cli') {
        echo "Error: No message provided\n";
        echo "Usage: php kali_push_message.php --message \"your message\" [--session session_id]\n";
        exit(1);
    }
    echo json_encode($result);
    exit;
}

if (empty($session_id)) {
    $result = ['success' => false, 'error' => 'No session found'];
    if (php_sapi_name() === 'cli') {
        echo "Error: No active session found\n";
        exit(1);
    }
    echo json_encode($result);
    exit;
}

// Add Kali's message to the session
$kali_msg = [
    'id' => 'kali-push-' . uniqid(),
    'sender' => 'Kali',
    'type' => $type,
    'text' => $message,
    'timestamp' => date('c'),
    'status' => 'delivered'
];

$success = $sessionManager->addMessage($session_id, $kali_msg);

// Also write to proactive inbox for cross-session notification
$memDb = '/home/kali/.openclaw/workspace/memory_system/kali_memory.db';
if (file_exists($memDb)) {
    try {
        $db = new PDO('sqlite:' . $memDb);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // Ensure table exists
        $db->exec("CREATE TABLE IF NOT EXISTS kali_proactive_inbox (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            message TEXT NOT NULL,
            source TEXT DEFAULT 'push',
            source_id TEXT,
            target_session TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            read INTEGER DEFAULT 0,
            read_at DATETIME,
            dismissed INTEGER DEFAULT 0
        )");
        $stmt = $db->prepare("INSERT INTO kali_proactive_inbox (message, source, source_id, target_session) VALUES (?, 'push', ?, ?)");
        $stmt->execute([$message, $kali_msg['id'], $session_id]);
    } catch (Exception $e) {
        // Non-fatal
    }
}

$result = [
    'success' => $success,
    'session' => $session_id,
    'message_id' => $kali_msg['id'],
    'timestamp' => $kali_msg['timestamp']
];

if (php_sapi_name() === 'cli') {
    if ($success) {
        echo "Message pushed to session {$session_id}: {$kali_msg['id']}\n";
    } else {
        echo "Failed to push message to session {$session_id}\n";
        exit(1);
    }
} else {
    echo json_encode($result);
}
