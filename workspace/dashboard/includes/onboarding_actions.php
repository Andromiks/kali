<?php
/**
 * onboarding_actions.php — POST action dispatcher for the 5 new Settings tabs
 * introduced by the github-publishable-onboarding spec (Wave 3).
 *
 * Loaded near the top of settings.php. Handles its own POST actions (matched by
 * $action prefix `ob_`) and exits on match. Falls through silently otherwise so
 * the existing actions in settings.php still work.
 *
 * Actions:
 *   ob_get_config          → return masked merged config (for tab render)
 *   ob_save_search         → persist Search_Engine_Config + optional secret
 *   ob_save_provider       → persist AI_Provider_Config + optional secret
 *   ob_save_channel        → persist Messaging_Channel_Config + optional secret
 *   ob_save_service        → persist Service_Endpoint_Config + optional secret(s)
 *   ob_save_security       → persist security.allow_local_targets toggle
 *   ob_probe               → wrap probes.php (alternative to api/probe.php)
 *
 * Every POST verifies CSRF. Probes run AFTER persistence and the result is
 * returned inline so the UI can render green/yellow/red.
 *
 * Wave 3 of github-publishable-onboarding.
 */

if (defined('ONBOARDING_ACTIONS_LOADED')) return;
define('ONBOARDING_ACTIONS_LOADED', true);

require_once __DIR__ . '/settings_manager.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/probes.php';

// Only act on POST; only act on actions starting with ob_
if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
$_ob_input = json_decode((string)file_get_contents('php://input'), true) ?: [];
$_ob_action = (string)($_ob_input['action'] ?? '');
if (strpos($_ob_action, 'ob_') !== 0) return;

header('Content-Type: application/json');
csrf_verify($_ob_input['csrf'] ?? null);

// ────────────────────────────────────────────────────────────────────────
// ob_get_config — return masked merged config
// ────────────────────────────────────────────────────────────────────────
if ($_ob_action === 'ob_get_config') {
    $cfg = sm_load_config();
    echo json_encode(['ok' => true, 'config' => sm_apply_mask($cfg)]);
    exit;
}

// ────────────────────────────────────────────────────────────────────────
// Helpers shared by save handlers
// ────────────────────────────────────────────────────────────────────────
function _ob_run_probe(string $kind, string $id): array {
    $cfg = sm_load_config();
    switch ($kind) {
        case 'ai_providers': return probe_provider($id, $cfg);
        case 'messaging':    return probe_channel($id, $cfg);
        case 'services':     return probe_service($id, $cfg);
    }
    return ['ok' => false, 'code' => 'not_found', 'latency_ms' => 0,
            'detail' => "unknown probe kind: $kind", 'version' => null];
}

function _ob_save_secret_safe(string $key, $val): bool {
    if ($val === null) return true;  // unchanged is fine
    return sm_save_secret($key, (string)$val);
}

// ────────────────────────────────────────────────────────────────────────
// ob_save_search
// ────────────────────────────────────────────────────────────────────────
if ($_ob_action === 'ob_save_search') {
    $engine_type = (string)($_ob_input['engine_type'] ?? 'searxng');
    $base_url    = (string)($_ob_input['base_url']    ?? '');
    $valid = ['searxng', 'brave', 'duckduckgo', 'google_cse'];
    if (!in_array($engine_type, $valid, true)) {
        echo json_encode(['ok' => false, 'error' => 'invalid engine_type']);
        exit;
    }

    sm_save_settings(['search' => [
        'engine_type' => $engine_type,
        'base_url'    => $base_url,
        'options'     => is_array($_ob_input['options'] ?? null) ? $_ob_input['options'] : [],
    ]]);

    if ($engine_type === 'brave') {
        _ob_save_secret_safe('search.brave.api_key', $_ob_input['api_key'] ?? null);
    } elseif ($engine_type === 'google_cse') {
        _ob_save_secret_safe('search.google_cse.api_key', $_ob_input['api_key'] ?? null);
        _ob_save_secret_safe('search.google_cse.cx',      $_ob_input['cx']      ?? null);
    }

    // Probe the search engine via Service_Probe (searxng) or skip (brave/google_cse — no public probe yet)
    $vr = null;
    if ($engine_type === 'searxng') $vr = probe_service('searxng', sm_load_config());

    echo json_encode(['ok' => true, 'validator_result' => $vr]);
    exit;
}

// ────────────────────────────────────────────────────────────────────────
// ob_save_provider
// ────────────────────────────────────────────────────────────────────────
if ($_ob_action === 'ob_save_provider') {
    $provider = (string)($_ob_input['provider'] ?? '');
    $valid = ['ollama_local', 'ollama_host', 'openai', 'anthropic',
              'openrouter', 'custom_openai_compatible'];
    if (!in_array($provider, $valid, true)) {
        echo json_encode(['ok' => false, 'error' => 'invalid provider']);
        exit;
    }

    $enabled  = !empty($_ob_input['enabled']);
    $base_url = (string)($_ob_input['base_url'] ?? '');

    // Required-field check
    $cfg_for_check = ['enabled' => $enabled, 'base_url' => $base_url];
    if (isset($_ob_input['api_key'])) $cfg_for_check['api_key'] = (string)$_ob_input['api_key'];
    // For required check we look at the VALUE that will be in effect
    $current_secret = (string)(sm_dotted_get(sm_load_secrets(), "ai_providers.$provider.api_key") ?? '');
    $effective_key = (string)($_ob_input['api_key'] ?? '');
    if ($effective_key === '' || $effective_key === sm_mask($current_secret)) {
        $cfg_for_check['api_key'] = $current_secret;
    } else if ($effective_key === '__CLEAR__') {
        $cfg_for_check['api_key'] = '';
    }

    $missing = sm_check_required('ai_providers', $provider, $cfg_for_check);
    $force_disabled = ($enabled && $missing);

    sm_save_settings(['ai_providers' => [$provider => [
        'enabled'  => $force_disabled ? false : $enabled,
        'base_url' => $base_url,
    ]]]);

    if (in_array($provider, ['openai', 'anthropic', 'openrouter', 'custom_openai_compatible'], true)) {
        _ob_save_secret_safe("ai_providers.$provider.api_key", $_ob_input['api_key'] ?? null);
    }

    // Optional Ollama Cloud API key. Stored in secrets.json. The dashboard sends
    // `:cloud` model requests directly to https://ollama.com/api/chat with this
    // key as a Bearer token — the local Ollama daemon is bypassed entirely for
    // cloud-tagged models. (See chat2.php for the routing logic.)
    if (in_array($provider, ['ollama_local', 'ollama_host'], true) && isset($_ob_input['cloud_key'])) {
        $cloud_key = trim((string)$_ob_input['cloud_key']);
        if ($cloud_key !== '' && !str_starts_with($cloud_key, '••')) {
            _ob_save_secret_safe("ai_providers.$provider.cloud_key", $cloud_key);
            sm_save_settings(['ai_providers' => [$provider => ['cloud_key_set' => true]]]);
        }
    }

    $vr = _ob_run_probe('ai_providers', $provider);
    echo json_encode([
        'ok' => true,
        'validator_result' => $vr,
        'missing_fields'   => $missing,
        'force_disabled'   => $force_disabled,
    ]);
    exit;
}

// ────────────────────────────────────────────────────────────────────────
// ob_save_channel
// ────────────────────────────────────────────────────────────────────────
if ($_ob_action === 'ob_save_channel') {
    $channel = (string)($_ob_input['channel'] ?? '');
    if (!in_array($channel, ['telegram', 'whatsapp', 'signal'], true)) {
        echo json_encode(['ok' => false, 'error' => 'invalid channel']);
        exit;
    }

    $enabled = !empty($_ob_input['enabled']);
    $patch = ['messaging' => [$channel => ['enabled' => $enabled]]];

    // Channel-specific routing fields (non-secret)
    if ($channel === 'telegram') {
        $patch['messaging']['telegram']['chat_id'] = (string)($_ob_input['chat_id'] ?? '');
    } elseif ($channel === 'whatsapp') {
        $patch['messaging']['whatsapp']['phone_number']    = (string)($_ob_input['phone_number']    ?? '');
        $patch['messaging']['whatsapp']['phone_number_id'] = (string)($_ob_input['phone_number_id'] ?? '');
    } elseif ($channel === 'signal') {
        $patch['messaging']['signal']['phone_number'] = (string)($_ob_input['phone_number'] ?? '');
        $patch['messaging']['signal']['cli_path']     = (string)($_ob_input['cli_path']     ?? '/usr/local/bin/signal-cli');
    }

    // Determine effective credential for required-field check
    $secrets = sm_load_secrets();
    $cred_field_map = [
        'telegram' => ['bot_token'      => 'bot_token'],
        'whatsapp' => ['access_token'   => 'access_token'],
        'signal'   => [], // signal-cli auth lives outside the dashboard
    ];

    $cfg_for_check = $patch['messaging'][$channel];
    foreach ($cred_field_map[$channel] as $form_key => $secret_subkey) {
        $secret_path = "messaging.$channel.$secret_subkey";
        $current = (string)(sm_dotted_get($secrets, $secret_path) ?? '');
        $submitted = (string)($_ob_input[$form_key] ?? '');
        $effective = $current;
        if ($submitted === '__CLEAR__')                        $effective = '';
        elseif ($submitted !== '' && $submitted !== sm_mask($current)) $effective = $submitted;
        $cfg_for_check[$secret_subkey] = $effective;
    }

    $missing = sm_check_required('messaging', $channel, $cfg_for_check);
    $force_disabled = ($enabled && $missing);
    if ($force_disabled) $patch['messaging'][$channel]['enabled'] = false;

    sm_save_settings($patch);

    foreach ($cred_field_map[$channel] as $form_key => $secret_subkey) {
        if (isset($_ob_input[$form_key])) {
            sm_save_secret("messaging.$channel.$secret_subkey", (string)$_ob_input[$form_key]);
        }
    }

    // Probe only if not force-disabled (would always fail with empty creds)
    $vr = $force_disabled ? null : _ob_run_probe('messaging', $channel);
    echo json_encode([
        'ok' => true,
        'validator_result' => $vr,
        'missing_fields'   => $missing,
        'force_disabled'   => $force_disabled,
    ]);
    exit;
}

// ────────────────────────────────────────────────────────────────────────
// ob_save_service
// ────────────────────────────────────────────────────────────────────────
if ($_ob_action === 'ob_save_service') {
    $service = (string)($_ob_input['service'] ?? '');
    $valid = ['searxng', 'agent_browser', 'embeddings', 'comfyui',
              'whisper_asr', 'piper_tts', 'imap', 'smtp'];
    if (!in_array($service, $valid, true)) {
        echo json_encode(['ok' => false, 'error' => 'invalid service']);
        exit;
    }

    $patch = ['services' => [$service => []]];
    $secret_inputs = []; // dotted_key => submitted_value

    switch ($service) {
        case 'searxng':
        case 'comfyui':
        case 'whisper_asr':
        case 'piper_tts':
            $patch['services'][$service]['base_url'] = (string)($_ob_input['base_url'] ?? '');
            break;
        case 'embeddings':
            $patch['services']['embeddings']['base_url'] = (string)($_ob_input['base_url'] ?? '');
            $patch['services']['embeddings']['model']    = (string)($_ob_input['model']    ?? '');
            break;
        case 'agent_browser':
            $patch['services']['agent_browser']['binary_path'] = (string)($_ob_input['binary_path'] ?? '');
            break;
        case 'imap':
        case 'smtp':
            $patch['services'][$service]['host']       = (string)($_ob_input['host']       ?? '');
            $patch['services'][$service]['port']       = (int)($_ob_input['port']          ?? 0);
            $patch['services'][$service]['encryption'] = (string)($_ob_input['encryption'] ?? 'starttls');
            $patch['services'][$service]['username']   = (string)($_ob_input['username']   ?? '');
            if (isset($_ob_input['password'])) {
                $secret_inputs["services.$service.password"] = (string)$_ob_input['password'];
            }
            break;
    }

    sm_save_settings($patch);
    foreach ($secret_inputs as $k => $v) sm_save_secret($k, $v);

    // Required-field check (on the now-saved merged view)
    $cfg = sm_load_config();
    $service_cfg = $cfg['services'][$service] ?? [];
    if ($service === 'imap' || $service === 'smtp') {
        $service_cfg['password'] = (string)(sm_dotted_get($cfg, "services.$service.password") ?? '');
    }
    $missing = sm_check_required('services', $service, $service_cfg);

    // Run probe regardless (probe handles missing-field gracefully)
    $vr = _ob_run_probe('services', $service);
    echo json_encode([
        'ok' => true,
        'validator_result' => $vr,
        'missing_fields'   => $missing,
    ]);
    exit;
}

// ────────────────────────────────────────────────────────────────────────
// ob_save_security
// ────────────────────────────────────────────────────────────────────────
if ($_ob_action === 'ob_save_security') {
    $allow = !empty($_ob_input['allow_local_targets']);
    sm_save_settings(['security' => ['allow_local_targets' => $allow]]);
    echo json_encode(['ok' => true, 'security' => ['allow_local_targets' => $allow]]);
    exit;
}

// ────────────────────────────────────────────────────────────────────────
// ob_probe — convenience wrapper
// ────────────────────────────────────────────────────────────────────────
if ($_ob_action === 'ob_probe') {
    $kind = (string)($_ob_input['target_kind'] ?? '');
    $id   = (string)($_ob_input['target_id']   ?? '');
    if (!in_array($kind, ['ai_providers', 'messaging', 'services'], true)) {
        echo json_encode(['ok' => false, 'error' => 'invalid target_kind']);
        exit;
    }
    $vr = _ob_run_probe($kind, $id);

    // Mask any secret leaking into detail
    $secrets = sm_load_secrets();
    foreach (sm_secret_keys() as $skey) {
        $v = sm_dotted_get($secrets, $skey, null);
        if (is_string($v) && $v !== '' && strlen($v) >= 4 && strpos($vr['detail'], $v) !== false) {
            $vr['detail'] = str_replace($v, sm_mask($v), $vr['detail']);
        }
    }
    echo json_encode(['ok' => true, 'validator_result' => $vr]);
    exit;
}

// Fall through: unknown ob_* action
echo json_encode(['ok' => false, 'error' => "unknown action: $_ob_action"]);
exit;
