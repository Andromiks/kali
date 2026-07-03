<?php
/**
 * api/save_ai_name.php — Persist the user's chosen name for the AI.
 *
 * Called once after the first chat exchange so the user can rename
 * "Kali" to anything they like (or keep it). Writes to settings.json
 * under `ai_name` and `personality.assistant_name`. Also flips
 * `setup.named_ai = true` so the rename modal never re-shows.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config.php';
requireLogin();
require_once __DIR__ . '/../includes/settings_manager.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST required']);
    exit;
}

$body = json_decode((string)file_get_contents('php://input'), true) ?: [];
$name = trim((string)($body['name'] ?? ''));

// Validate: 1-30 chars, plain text — no markup, no funny business.
// Use byte-safe length checks (NOT mb_strlen) so this works without the
// php-mbstring extension. A 30-char limit in bytes is more permissive than
// in chars for multi-byte names, which is fine — names with emoji or non-ASCII
// will just hit the cap a bit sooner.
if ($name === '') {
    echo json_encode(['ok' => false, 'error' => 'name required']);
    exit;
}
if (strlen($name) > 60) {
    // Generous byte cap — accommodates multi-byte chars while still preventing abuse
    echo json_encode(['ok' => false, 'error' => 'name too long (max 30 chars)']);
    exit;
}
// Strip control characters and angle brackets to keep things safe in HTML.
// Use the /u flag so multi-byte chars survive the regex even without mbstring.
$name = preg_replace('/[<>\x00-\x1F\x7F]/u', '', $name);
$name = trim($name);
if ($name === '') {
    echo json_encode(['ok' => false, 'error' => 'name empty after sanitize']);
    exit;
}

$saved = sm_save_settings([
    'ai_name'     => $name,
    'personality' => ['assistant_name' => $name],
    'setup'       => ['named_ai' => true],
]);

if (!$saved) {
    echo json_encode(['ok' => false, 'error' => 'save failed — check settings.json is writable']);
    exit;
}

echo json_encode(['ok' => true, 'name' => $name]);
