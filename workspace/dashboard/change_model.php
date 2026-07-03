<?php
require_once __DIR__ . '/includes/settings_manager.php';
$_smcfg_w7 = sm_load_config();

require_once 'config.php';
requireLogin();

header('Content-Type: application/json');

$input = json_decode(file_get_contents('php://input'), true);
$model = $input['model'] ?? '';
$source = $input['source'] ?? '';

if (empty($model)) {
    echo json_encode(['success' => false, 'error' => 'No model specified']);
    exit;
}

$fullModel = 'ollama/' . $model;
$escaped = escapeshellarg($fullModel);

// Determine Ollama server: explicit source > fallback to :cloud detection
$localBase = rtrim($_smcfg_w7['ai_providers']['ollama_local']['base_url'] ?? 'http://127.0.0.1:11434', '/');
$hostBase  = rtrim($_smcfg_w7['ai_providers']['ollama_host']['base_url']  ?? 'http://127.0.0.1:11434', '/');
$localBase = preg_replace('#/v1/?$#', '', $localBase);
$hostBase  = preg_replace('#/v1/?$#', '', $hostBase);

if ($source === 'local') {
    $baseUrl = "$localBase/v1";
} elseif ($source === 'host') {
    $baseUrl = "$hostBase/v1";
} else {
    // Fallback: cloud models route to local (Ollama Cloud relay), others to host
    $isCloud = strpos($model, ':cloud') !== false;
    $baseUrl = $isCloud ? "$localBase/v1" : "$hostBase/v1";
    $source  = $isCloud ? 'local' : 'host';
}

// Also update settings.json so dashboard stays in sync
$settingsFile = __DIR__ . '/settings.json';
$dashSettings = file_exists($settingsFile) ? (json_decode(file_get_contents($settingsFile), true) ?: []) : [];
$dashSettings['default_model'] = $model;
$dashSettings['default_source'] = $source;
file_put_contents($settingsFile, json_encode($dashSettings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

// Check if telegram override is active
$tgOverride = $dashSettings['task_models']['telegram'] ?? [];
$tgActive = !empty($tgOverride['enabled']) && !empty($tgOverride['model']);

if (!$tgActive) {
    // Native Kali config (only present on full installs — graceful skip on fresh VMs)
    if (is_executable('/home/kali/.kali/bin/kali')) {
        shell_exec("/home/kali/.kali/bin/kali config set models.providers.ollama.baseUrl " . escapeshellarg($baseUrl) . " 2>&1");
        shell_exec("/home/kali/.kali/bin/kali config set agents.defaults.model.primary {$escaped} 2>&1");
    }
    // Legacy gateway restart (only on installations where it exists)
    if (is_executable('/home/kali/.npm-global/bin/openclaw')) {
        shell_exec("/home/kali/.npm-global/bin/openclaw gateway restart 2>&1");
        sleep(3);
    }
} else {
    // Telegram override active — don't change primary model
    sleep(1);
}

$labelHostUrl = preg_replace('#^https?://#', '', rtrim($_smcfg_w7['ai_providers']['ollama_host']['base_url'] ?? '127.0.0.1:11434', '/'));
$locationLabel = ($source === 'local') ? 'VM (127.0.0.1)' : "Host ({$labelHostUrl})";
$note = $tgActive ? ' (Telegram using override: ' . $tgOverride['model'] . ')' : '';
echo json_encode(['success' => true, 'model' => $fullModel, 'source' => $source, 'location' => $locationLabel, 'note' => $note]);
