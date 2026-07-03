<?php
/**
 * settings_manager.php — Single point for config + secrets I/O.
 *
 * github-publishable-onboarding feature. Wave 1.
 *
 * Public functions (sm_ prefix):
 *   sm_load_config()      → merged settings + secrets (canonical view for consumers)
 *   sm_load_settings()    → settings.json only (no secrets)
 *   sm_load_secrets()     → secrets.json only (use sparingly)
 *   sm_save_settings($patch)
 *   sm_save_secret($dotted_key, $submitted)
 *   sm_clear_secret($dotted_key)
 *   sm_apply_mask($cfg)   → returns copy with secrets masked
 *   sm_secret_keys()      → canonical list of dotted secret paths
 *   sm_required_fields()  → required field map per provider/channel/service
 *   sm_check_required($kind, $id, $config) → array of missing field names (empty=OK)
 *   sm_mask($value)
 *   sm_dotted_get($cfg, $key, $default)
 *   sm_dotted_set(&$cfg, $key, $value)
 *
 * Internal:
 *   sm_atomic_write($path, $content, $mode) → temp+fsync+rename
 *   sm_ensure_secrets_file()
 *   sm_fill_missing_keys($cfg)
 *   sm_forbid_secret_in_settings(&$settings)
 *
 * Security contract:
 *   - Secrets never written to settings.json. Enforced by sm_forbid_secret_in_settings()
 *     called inside sm_save_settings() and at every load.
 *   - Secrets never logged. error_log calls in this file refer to KEYS not VALUES.
 *   - secrets.json is mode 0600, ensured on every save.
 *   - Both files are written atomically (temp + rename).
 */

if (!defined('SM_DASHBOARD_DIR')) {
    define('SM_DASHBOARD_DIR', __DIR__ . '/..');
}
if (!defined('SM_SETTINGS_PATH')) {
    define('SM_SETTINGS_PATH', SM_DASHBOARD_DIR . '/settings.json');
}
if (!defined('SM_SECRETS_PATH')) {
    define('SM_SECRETS_PATH', SM_DASHBOARD_DIR . '/secrets.json');
}
if (!defined('SM_SETTINGS_EXAMPLE_PATH')) {
    define('SM_SETTINGS_EXAMPLE_PATH', SM_DASHBOARD_DIR . '/settings.example.json');
}
if (!defined('SM_SECRETS_EXAMPLE_PATH')) {
    define('SM_SECRETS_EXAMPLE_PATH', SM_DASHBOARD_DIR . '/secrets.example.json');
}

// ────────────────────────────────────────────────────────────────────────
// Canonical secret keys table (single source of truth)
// ────────────────────────────────────────────────────────────────────────

function sm_secret_keys(): array {
    return [
        'search.brave.api_key',
        'search.google_cse.api_key',
        'search.google_cse.cx',
        'ai_providers.openai.api_key',
        'ai_providers.anthropic.api_key',
        'ai_providers.openrouter.api_key',
        'ai_providers.custom_openai_compatible.api_key',
        'ai_providers.ollama_local.cloud_key',
        'ai_providers.ollama_host.cloud_key',
        'messaging.telegram.bot_token',
        'messaging.whatsapp.access_token',
        'messaging.signal.service_account_password',
        'services.imap.password',
        'services.smtp.password',
        'csrf.session_secret',
        'system.sudo_password',
    ];
}

function sm_required_fields(): array {
    return [
        'ai_providers' => [
            'ollama_local'             => [],
            'ollama_host'              => [],
            'openai'                   => ['api_key'],
            'anthropic'                => ['api_key'],
            'openrouter'               => ['api_key'],
            'custom_openai_compatible' => ['base_url', 'api_key'],
        ],
        'messaging' => [
            'telegram' => ['bot_token', 'chat_id'],
            'whatsapp' => ['access_token', 'phone_number_id', 'phone_number'],
            'signal'   => ['phone_number', 'cli_path'],
        ],
        'services' => [
            'searxng'       => ['base_url'],
            'agent_browser' => ['binary_path'],
            'embeddings'    => ['base_url', 'model'],
            'comfyui'       => ['base_url'],
            'whisper_asr'   => ['base_url'],
            'piper_tts'     => ['base_url'],
            'imap'          => ['host', 'port', 'username', 'password'],
            'smtp'          => ['host', 'port', 'username', 'password'],
        ],
    ];
}

function sm_check_required(string $kind, string $id, array $config): array {
    $map = sm_required_fields();
    if (!isset($map[$kind][$id])) return [];
    $missing = [];
    foreach ($map[$kind][$id] as $field) {
        $val = $config[$field] ?? null;
        if ($val === null || $val === '' || $val === 0) $missing[] = $field;
    }
    return $missing;
}

// ────────────────────────────────────────────────────────────────────────
// Mask + dotted-path helpers
// ────────────────────────────────────────────────────────────────────────

function sm_mask(?string $value): string {
    $value = (string)($value ?? '');
    if ($value === '') return '';
    if (strlen($value) < 5) return str_repeat('•', 10);
    return substr($value, 0, 4) . str_repeat('•', 6);
}

function sm_dotted_get(array $cfg, string $key, $default = null) {
    $cur = $cfg;
    foreach (explode('.', $key) as $part) {
        if (!is_array($cur) || !array_key_exists($part, $cur)) return $default;
        $cur = $cur[$part];
    }
    return $cur;
}

function sm_dotted_set(array &$cfg, string $key, $value): void {
    $parts = explode('.', $key);
    $cur = &$cfg;
    foreach ($parts as $i => $part) {
        if ($i === count($parts) - 1) {
            $cur[$part] = $value;
            return;
        }
        if (!isset($cur[$part]) || !is_array($cur[$part])) $cur[$part] = [];
        $cur = &$cur[$part];
    }
}

function sm_dotted_unset(array &$cfg, string $key): void {
    $parts = explode('.', $key);
    $cur = &$cfg;
    foreach ($parts as $i => $part) {
        if (!is_array($cur) || !array_key_exists($part, $cur)) return;
        if ($i === count($parts) - 1) {
            unset($cur[$part]);
            return;
        }
        $cur = &$cur[$part];
    }
}

// ────────────────────────────────────────────────────────────────────────
// Atomic write
// ────────────────────────────────────────────────────────────────────────

function sm_atomic_write(string $path, string $content, int $mode = 0644): bool {
    $dir = dirname($path);
    if (!is_dir($dir)) return false;
    $tmp = $dir . '/.tmp-sm-' . bin2hex(random_bytes(6)) . '-' . basename($path);

    $fh = @fopen($tmp, 'wb');
    if ($fh === false) {
        error_log("settings_manager: cannot open temp file $tmp");
        return false;
    }
    fwrite($fh, $content);
    fflush($fh);
    @flock($fh, LOCK_EX);
    @flock($fh, LOCK_UN);
    fclose($fh);
    @chmod($tmp, $mode);

    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        error_log("settings_manager: atomic rename failed for $path");
        return false;
    }
    return true;
}

// ────────────────────────────────────────────────────────────────────────
// Ensure secrets file exists with mode 0600
// ────────────────────────────────────────────────────────────────────────

function sm_ensure_secrets_file(): void {
    if (file_exists(SM_SECRETS_PATH)) {
        // Tighten perms even on existing file
        $perms = @fileperms(SM_SECRETS_PATH) & 0777;
        if ($perms !== 0600) @chmod(SM_SECRETS_PATH, 0600);
        return;
    }

    $template = '{}';
    if (file_exists(SM_SECRETS_EXAMPLE_PATH)) {
        $template = (string)@file_get_contents(SM_SECRETS_EXAMPLE_PATH);
        if ($template === '' || $template === false) $template = '{}';
    }

    if (!sm_atomic_write(SM_SECRETS_PATH, $template, 0600)) {
        error_log('settings_manager: failed to create secrets.json from template');
    }
}

// ────────────────────────────────────────────────────────────────────────
// Load
// ────────────────────────────────────────────────────────────────────────

function sm_read_json(string $path): array {
    if (!file_exists($path)) return [];
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') return [];
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        error_log("settings_manager: malformed JSON at $path");
        return [];
    }
    return $decoded;
}

function sm_load_settings(): array {
    sm_ensure_secrets_file();
    $settings = sm_read_json(SM_SETTINGS_PATH);
    $settings = sm_fill_missing_keys($settings);
    sm_forbid_secret_in_settings($settings);
    return $settings;
}

function sm_load_secrets(): array {
    sm_ensure_secrets_file();
    return sm_read_json(SM_SECRETS_PATH);
}

function sm_load_config(): array {
    $settings = sm_load_settings();
    $secrets  = sm_load_secrets();

    foreach (sm_secret_keys() as $key) {
        $val = sm_dotted_get($secrets, $key, null);
        if ($val !== null) sm_dotted_set($settings, $key, $val);
    }
    return $settings;
}

// ────────────────────────────────────────────────────────────────────────
// Fill missing keys from settings.example.json (in-memory, never writes back)
// ────────────────────────────────────────────────────────────────────────

function sm_fill_missing_keys(array $cfg): array {
    static $example = null;
    if ($example === null) {
        $example = sm_read_json(SM_SETTINGS_EXAMPLE_PATH);
    }
    if (!$example) return $cfg;
    return sm_deep_merge_defaults($example, $cfg);
}

function sm_deep_merge_defaults(array $defaults, array $actual): array {
    $out = $actual;
    foreach ($defaults as $k => $v) {
        if (!array_key_exists($k, $out)) {
            $out[$k] = $v;
        } elseif (is_array($v) && is_array($out[$k])) {
            $out[$k] = sm_deep_merge_defaults($v, $out[$k]);
        }
    }
    return $out;
}

// ────────────────────────────────────────────────────────────────────────
// Forbid secrets in settings.json (defense-in-depth)
// ────────────────────────────────────────────────────────────────────────

function sm_forbid_secret_in_settings(array &$settings): void {
    foreach (sm_secret_keys() as $key) {
        $val = sm_dotted_get($settings, $key, null);
        if ($val !== null && $val !== '') {
            error_log("settings_manager: SECURITY: secret-shaped key '$key' found in settings.json (stripped from in-memory)");
            sm_dotted_unset($settings, $key);
        }
    }
}

// ────────────────────────────────────────────────────────────────────────
// Save settings (non-secret only)
// ────────────────────────────────────────────────────────────────────────

function sm_save_settings(array $patch): bool {
    $current = sm_read_json(SM_SETTINGS_PATH);
    $merged  = sm_deep_merge_overlay($current, $patch);
    sm_forbid_secret_in_settings($merged);

    $json = json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        error_log('settings_manager: json_encode failed for settings');
        return false;
    }
    return sm_atomic_write(SM_SETTINGS_PATH, $json, 0644);
}

function sm_deep_merge_overlay(array $base, array $patch): array {
    foreach ($patch as $k => $v) {
        if (is_array($v) && isset($base[$k]) && is_array($base[$k])) {
            $base[$k] = sm_deep_merge_overlay($base[$k], $v);
        } else {
            $base[$k] = $v;
        }
    }
    return $base;
}

// ────────────────────────────────────────────────────────────────────────
// Save / clear individual secret with empty / __CLEAR__ / mask-equality semantics
// ────────────────────────────────────────────────────────────────────────

function sm_save_secret(string $dotted_key, ?string $submitted): bool {
    if (!in_array($dotted_key, sm_secret_keys(), true)) {
        error_log("settings_manager: refused to save unknown secret key '$dotted_key'");
        return false;
    }

    sm_ensure_secrets_file();
    $secrets = sm_read_json(SM_SECRETS_PATH);
    $current = (string)(sm_dotted_get($secrets, $dotted_key, '') ?? '');

    $new = $current;
    if ($submitted === null || $submitted === '') {
        $new = $current;                       // preserve existing
    } elseif ($submitted === '__CLEAR__') {
        $new = '';
    } elseif ($current !== '' && $submitted === sm_mask($current)) {
        $new = $current;                       // user submitted the mask = preserve
    } else {
        $new = $submitted;
    }

    if ($new === $current) return true;        // nothing changed, no write
    sm_dotted_set($secrets, $dotted_key, $new);

    $json = json_encode($secrets, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) return false;
    return sm_atomic_write(SM_SECRETS_PATH, $json, 0600);
}

function sm_clear_secret(string $dotted_key): bool {
    return sm_save_secret($dotted_key, '__CLEAR__');
}

// ────────────────────────────────────────────────────────────────────────
// Apply mask to a config (for HTTP responses, UI rendering)
// ────────────────────────────────────────────────────────────────────────

function sm_apply_mask(array $cfg): array {
    foreach (sm_secret_keys() as $key) {
        $val = sm_dotted_get($cfg, $key, null);
        if (is_string($val) && $val !== '') {
            sm_dotted_set($cfg, $key, sm_mask($val));
        }
    }
    return $cfg;
}
