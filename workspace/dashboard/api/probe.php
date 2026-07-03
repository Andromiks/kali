<?php
/**
 * api/probe.php — JSON endpoint for running a single probe.
 *
 * Wave 2 of github-publishable-onboarding.
 *
 * Request (POST, JSON or form-encoded):
 *   {
 *     "csrf":        "<32-hex token>",
 *     "target_kind": "ai_providers" | "messaging" | "services",
 *     "target_id":   "openai" | "telegram" | "searxng" | ...
 *   }
 *
 * Response (always 200 except CSRF fail = 403):
 *   {
 *     "ok": true,
 *     "validator_result": {
 *       "ok":         true|false,
 *       "code":       "success|auth_failed|...",
 *       "latency_ms": 142,
 *       "detail":     "Ollama 0.5.7, 12 models loaded",
 *       "version":    "0.5.7"
 *     }
 *   }
 *
 * Security:
 *   - CSRF verified before any work
 *   - Any literal secret value found in validator_result.detail is masked
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/settings_manager.php';
require_once __DIR__ . '/../includes/probes.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST required']);
    exit;
}

// Accept JSON body or form post
$raw = file_get_contents('php://input');
$body = [];
if ($raw !== '' && $raw !== false) {
    $j = json_decode($raw, true);
    if (is_array($j)) $body = $j;
}
if (empty($body) && !empty($_POST)) $body = $_POST;

csrf_verify($body['csrf'] ?? null);

$target_kind = (string)($body['target_kind'] ?? '');
$target_id   = (string)($body['target_id']   ?? '');

if (!in_array($target_kind, ['ai_providers', 'messaging', 'services'], true)) {
    echo json_encode([
        'ok' => false,
        'error' => "invalid target_kind: $target_kind",
    ]);
    exit;
}
if (!preg_match('/^[a-z][a-z0-9_]*$/', $target_id)) {
    echo json_encode(['ok' => false, 'error' => 'invalid target_id']);
    exit;
}

$cfg = sm_load_config();

switch ($target_kind) {
    case 'ai_providers':
        $vr = probe_provider($target_id, $cfg);
        break;
    case 'messaging':
        $vr = probe_channel($target_id, $cfg);
        break;
    case 'services':
        $vr = probe_service($target_id, $cfg);
        break;
}

// Defense-in-depth: mask any secret value that leaked into detail
$secrets = sm_load_secrets();
foreach (sm_secret_keys() as $key) {
    $val = sm_dotted_get($secrets, $key, null);
    if (is_string($val) && $val !== '' && strlen($val) >= 4) {
        if (strpos($vr['detail'], $val) !== false) {
            $vr['detail'] = str_replace($val, sm_mask($val), $vr['detail']);
        }
    }
}

echo json_encode(['ok' => true, 'validator_result' => $vr]);
