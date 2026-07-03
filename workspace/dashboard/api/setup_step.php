<?php
/**
 * api/setup_step.php — JSON endpoint for wizard step submissions.
 *
 * Wave 4 of github-publishable-onboarding.
 *
 * Request (POST, JSON body):
 *   {
 *     "csrf":   "<token>",
 *     "step":   2 | 3 | 4 | 5,
 *     "action": "save" | "skip",
 *     "data":   { ... step-specific payload ... }
 *   }
 *
 * Response:
 *   {
 *     "ok":               true | false,
 *     "next_step":        2..5 | null,
 *     "validator_result": { ... } | null,
 *     "redirect":         "/login.php" | null,
 *     "error":            "..." | null
 *   }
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

$body = json_decode((string)file_get_contents('php://input'), true) ?: [];
csrf_verify($body['csrf'] ?? null);

$step   = (int)($body['step']   ?? 0);
$action = (string)($body['action'] ?? '');
$data   = is_array($body['data'] ?? null) ? $body['data'] : [];

// Reset: rewind the wizard back to the welcome screen.
// We keep what was already saved (settings/secrets stay) but clear the
// per-step progress flags so the user is walked through again.
if ($action === 'reset') {
    sm_save_settings(['setup' => [
        'last_step'     => 1,
        'welcome_seen'  => false,
        'completed'     => false,
    ]]);
    echo json_encode(['ok' => true, 'next_step' => 1, 'redirect' => '/welcome.php?force=1']);
    exit;
}

if ($step < 1 || $step > 5) {
    echo json_encode(['ok' => false, 'error' => "invalid step: $step"]);
    exit;
}

// Skip: just advance last_step, no probe, no save
if ($action === 'skip') {
    sm_save_settings(['setup' => ['last_step' => max($step + 1, (int)(sm_load_settings()['setup']['last_step'] ?? 1))]]);
    echo json_encode(['ok' => true, 'next_step' => min(5, $step + 1), 'validator_result' => null]);
    exit;
}

if ($action !== 'save') {
    echo json_encode(['ok' => false, 'error' => "invalid action: $action"]);
    exit;
}

// ── Step 2: AI provider ───────────────────────────────────────────────
if ($step === 2) {
    $provider = (string)($data['provider'] ?? '');
    $valid = ['ollama_local', 'ollama_host', 'openai', 'anthropic',
              'openrouter', 'custom_openai_compatible'];
    if (!in_array($provider, $valid, true)) {
        echo json_encode(['ok' => false, 'error' => 'invalid provider']);
        exit;
    }
    sm_save_settings([
        'ai_providers' => [$provider => [
            'enabled'  => !empty($data['enabled']),
            'base_url' => (string)($data['base_url'] ?? ''),
        ]],
        'setup' => ['last_step' => 3],
    ]);

    // If the user picked an Ollama provider, they need to be able to reach
    // local-network targets (SearXNG, Whisper, ComfyUI, etc.) too. Flip the
    // SSRF guard to allow local targets — they explicitly asked for it.
    if (in_array($provider, ['ollama_local', 'ollama_host'], true)) {
        sm_save_settings(['security' => ['allow_local_targets' => true]]);
    }
    if (in_array($provider, ['openai', 'anthropic', 'openrouter', 'custom_openai_compatible'], true)
        && isset($data['api_key'])) {
        sm_save_secret("ai_providers.$provider.api_key", (string)$data['api_key']);
    }
    $vr = probe_provider($provider, sm_load_config());
    echo json_encode(['ok' => true, 'next_step' => 3, 'validator_result' => $vr]);
    exit;
}

// ── Step 3: Messaging channel ─────────────────────────────────────────
if ($step === 3) {
    $channel = (string)($data['channel'] ?? '');
    if (!in_array($channel, ['telegram', 'whatsapp', 'signal'], true)) {
        echo json_encode(['ok' => false, 'error' => 'invalid channel']);
        exit;
    }
    $patch = ['messaging' => [$channel => ['enabled' => !empty($data['enabled'])]],
              'setup'     => ['last_step' => 4]];
    if ($channel === 'telegram') {
        $patch['messaging']['telegram']['chat_id'] = (string)($data['chat_id'] ?? '');
    } elseif ($channel === 'whatsapp') {
        $patch['messaging']['whatsapp']['phone_number']    = (string)($data['phone_number']    ?? '');
        $patch['messaging']['whatsapp']['phone_number_id'] = (string)($data['phone_number_id'] ?? '');
    } elseif ($channel === 'signal') {
        $patch['messaging']['signal']['phone_number'] = (string)($data['phone_number'] ?? '');
        $patch['messaging']['signal']['cli_path']     = (string)($data['cli_path']     ?? '/usr/local/bin/signal-cli');
    }
    sm_save_settings($patch);

    if ($channel === 'telegram' && isset($data['bot_token']))
        sm_save_secret('messaging.telegram.bot_token', (string)$data['bot_token']);
    elseif ($channel === 'whatsapp' && isset($data['access_token']))
        sm_save_secret('messaging.whatsapp.access_token', (string)$data['access_token']);

    $vr = probe_channel($channel, sm_load_config());
    echo json_encode(['ok' => true, 'next_step' => 4, 'validator_result' => $vr]);
    exit;
}

// ── Step 4: Optional services ─────────────────────────────────────────
if ($step === 4) {
    $services = is_array($data['services'] ?? null) ? $data['services'] : [];
    $valid_ids = ['searxng','comfyui','whisper_asr','piper_tts','embeddings','agent_browser'];
    $patch = ['services' => [], 'setup' => ['last_step' => 5]];
    foreach ($services as $svc) {
        $sid = (string)($svc['service'] ?? '');
        if (!in_array($sid, $valid_ids, true)) continue;
        $entry = [];
        if ($sid === 'agent_browser') {
            $entry['binary_path'] = (string)($svc['binary_path'] ?? '');
        } elseif ($sid === 'embeddings') {
            $entry['base_url'] = (string)($svc['base_url'] ?? '');
            $entry['model']    = (string)($svc['model']    ?? 'qwen3-embedding:8b');
        } else {
            $entry['base_url'] = (string)($svc['base_url'] ?? '');
        }
        $patch['services'][$sid] = $entry;
    }
    sm_save_settings($patch);

    // Run probes in parallel-ish (sequential server-side, but very fast)
    $results = [];
    foreach ($services as $svc) {
        $sid = (string)($svc['service'] ?? '');
        if (!in_array($sid, $valid_ids, true)) continue;
        $results[$sid] = probe_service($sid, sm_load_config());
    }
    echo json_encode(['ok' => true, 'next_step' => 5, 'validator_results' => $results]);
    exit;
}

// ── Step 5: Finish ────────────────────────────────────────────────────
if ($step === 5) {
    sm_save_settings(['setup' => [
        'completed'    => true,
        'completed_at' => gmdate('c'),
        'last_step'    => 5,
    ]]);
    // Flag so the next successful login lands on Settings → AI Providers
    // instead of the dashboard home — the user needs to drop in their
    // cloud API key (e.g. Ollama Cloud) before chat works for :cloud models.
    if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
    $_SESSION['post_setup_redirect'] = 'settings.php#ai_providers';
    $_SESSION['post_setup_show_banner'] = true;
    echo json_encode([
        'ok'        => true,
        'next_step' => null,
        'redirect'  => 'login.php',
    ]);
    exit;
}
