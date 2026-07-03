<?php
/**
 * api/continuous_learning_trigger.php
 *
 * Fires the continuous-learning review for a given session as a detached
 * background subprocess. Returns immediately. The reviewer module
 * (kali_continuous_learning.py) handles its own threshold check, so calling
 * this on every assistant reply is safe — it's a no-op below threshold.
 *
 * Standalone endpoint, no dependency on chat2.php or any session manager.
 *
 * Wave 1.1 — May 15, 2026
 */

session_start();
header('Content-Type: application/json');

// Auth — same lightweight check the rest of the dashboard uses
if (empty($_SESSION['user_id']) && empty($_SESSION['authenticated'])) {
    // Allow loopback only for daemon callers
    $isLocal = ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1' || ($_SERVER['REMOTE_ADDR'] ?? '') === '::1';
    if (!$isLocal) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'unauthorized']);
        exit;
    }
}

$raw = file_get_contents('php://input');
$body = json_decode($raw ?: '{}', true) ?: [];

$session_id = trim($body['session_id'] ?? '');
$prefix     = trim($body['prefix'] ?? 'chat_window');  // chat_window | chat2 | telegram
$force      = !empty($body['force']);

if ($session_id === '' || strlen($session_id) > 200) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'missing or invalid session_id']);
    exit;
}

// Only accept safe characters in session id and prefix to avoid shell injection
if (!preg_match('/^[A-Za-z0-9_:.\\-]+$/', $session_id)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'session_id contains forbidden chars']);
    exit;
}
if (!preg_match('/^[a-z0-9_]{1,32}$/', $prefix)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'invalid prefix']);
    exit;
}

// Compose the session_key the way the unified_conversations table stores it
$session_key = $session_id;
if ($prefix === 'chat_window' || $prefix === 'chat2') {
    // The dashboard side stores session keys as "<prefix>:<id>"
    $session_key = $prefix . ':' . $session_id;
}
// telegram stores as raw "telegram_<chatid>" already

$pyScript = '/home/kali/.openclaw/workspace/kali_continuous_learning.py';
if (!is_file($pyScript)) {
    echo json_encode(['success' => false, 'error' => 'continuous_learning module not installed']);
    exit;
}

$forceFlag = $force ? '--force' : '';
$cmd = sprintf(
    'nohup python3 %s --review --session %s %s --json > /dev/null 2>&1 &',
    escapeshellarg($pyScript),
    escapeshellarg($session_key),
    $forceFlag
);

// Detached fire-and-forget
@shell_exec($cmd);

echo json_encode([
    'success'      => true,
    'session_key'  => $session_key,
    'queued'       => true,
    'note'         => 'review runs in background; threshold check applies unless force=true',
]);
