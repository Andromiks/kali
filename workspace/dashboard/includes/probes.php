<?php
/**
 * probes.php — AI provider, messaging channel, and external service probes.
 *
 * Wave 2 of github-publishable-onboarding.
 *
 * Public API:
 *   probe_provider($provider_id, $cfg)  → Validator_Result
 *   probe_channel($channel_id, $cfg)    → Validator_Result
 *   probe_service($service_id, $cfg)    → Validator_Result
 *
 * Validator_Result shape:
 *   ['ok' => bool, 'code' => string, 'latency_ms' => int, 'detail' => string, 'version' => ?string]
 *
 * Codes: success | unreachable | auth_failed | bad_response | timeout
 *      | not_found | permission_denied | unknown_error
 *
 * Universal contract:
 *   - 10-second wall-clock budget per probe
 *   - Authorization headers, bot tokens, passwords NEVER logged
 *   - Local_Target guard via probe_check_target() honors security.allow_local_targets
 */

require_once __DIR__ . '/settings_manager.php';

if (!defined('PROBE_TIMEOUT_SEC'))     define('PROBE_TIMEOUT_SEC', 10);
if (!defined('PROBE_DETAIL_MAX_CHARS')) define('PROBE_DETAIL_MAX_CHARS', 240);

// ────────────────────────────────────────────────────────────────────────
// Validator_Result helpers
// ────────────────────────────────────────────────────────────────────────

function probe_result(bool $ok, string $code, int $latency_ms,
                      string $detail = '', ?string $version = null): array {
    if (strlen($detail) > PROBE_DETAIL_MAX_CHARS) {
        $detail = substr($detail, 0, PROBE_DETAIL_MAX_CHARS - 3) . '...';
    }
    return [
        'ok'         => $ok,
        'code'       => $code,
        'latency_ms' => $latency_ms,
        'detail'     => $detail,
        'version'    => $version,
    ];
}

// ────────────────────────────────────────────────────────────────────────
// Local_Target guard (SSRF protection)
// ────────────────────────────────────────────────────────────────────────

function probe_is_local_ip(string $ip): bool {
    if ($ip === '' || $ip === false) return false;
    // FILTER_FLAG_NO_PRIV_RANGE excludes 10/8, 172.16/12, 192.168/16, fc00::/7
    // FILTER_FLAG_NO_RES_RANGE excludes 127/8, ::1, link-local, broadcast, etc.
    return !filter_var(
        $ip,
        FILTER_VALIDATE_IP,
        FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
    );
}

function probe_check_target(?string $url): ?array {
    if (!$url) return null;  // exec-style probes (no URL) — caller skips guard
    $cfg = sm_load_settings();
    $allow = $cfg['security']['allow_local_targets'] ?? true;
    if ($allow) return null;  // user opted in: green-light all targets

    $host = parse_url($url, PHP_URL_HOST);
    if (!$host) return null;

    $ip = filter_var($host, FILTER_VALIDATE_IP);
    if ($ip === false) {
        // Not an IP literal — resolve. Fail-closed: if resolution fails, refuse.
        $ip = @gethostbyname($host);
        if ($ip === $host) {
            return probe_result(
                false, 'unreachable', 0,
                "DNS resolution failed for $host"
            );
        }
    }

    if (probe_is_local_ip($ip)) {
        return probe_result(
            false, 'permission_denied', 0,
            "local target $host ($ip) refused (security.allow_local_targets=false)"
        );
    }
    return null;
}

// ────────────────────────────────────────────────────────────────────────
// Universal HTTP helper. Curl-based, latency captured, never logs auth.
// ────────────────────────────────────────────────────────────────────────

function probe_http(string $method, string $url,
                    array $headers = [], ?string $body = null,
                    int $timeout = PROBE_TIMEOUT_SEC): array {
    $start = microtime(true);

    if (!function_exists('curl_init')) {
        return [
            'ok' => false, 'http_code' => 0, 'body' => '',
            'latency_ms' => 0, 'error' => 'curl extension not loaded',
        ];
    }

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT      => 'Kali-Dashboard-Probe/1.0',
    ]);
    if ($headers) {
        $hdr = [];
        foreach ($headers as $k => $v) $hdr[] = "$k: $v";
        curl_setopt($ch, CURLOPT_HTTPHEADER, $hdr);
    }
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }

    $resp     = curl_exec($ch);
    $http     = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err      = curl_error($ch);
    $errno    = curl_errno($ch);
    curl_close($ch);

    $latency  = (int)((microtime(true) - $start) * 1000);

    return [
        'ok'         => ($resp !== false && $http > 0),
        'http_code'  => $http,
        'body'       => is_string($resp) ? $resp : '',
        'latency_ms' => $latency,
        'error'      => $err,
        'errno'      => $errno,
    ];
}

function probe_classify_curl_error(int $errno, string $error): string {
    if ($errno === 0) return 'unknown_error';
    if ($errno === 28) return 'timeout';                    // CURLE_OPERATION_TIMEDOUT
    if (in_array($errno, [6, 7, 35, 60], true)) return 'unreachable';
    return 'unknown_error';
}

// ────────────────────────────────────────────────────────────────────────
// AI provider probes
// ────────────────────────────────────────────────────────────────────────

function probe_provider(string $provider_id, array $cfg): array {
    $base = trim((string)sm_dotted_get($cfg, "ai_providers.$provider_id.base_url", ''));
    $key  = trim((string)sm_dotted_get($cfg, "ai_providers.$provider_id.api_key", ''));

    if ($base === '') {
        return probe_result(false, 'bad_response', 0, "no base_url configured for $provider_id");
    }

    switch ($provider_id) {
        case 'ollama_local':
        case 'ollama_host':
            return probe_ollama($base);
        case 'openai':
        case 'openrouter':
        case 'custom_openai_compatible':
            return probe_openai_compatible($base, $key, $provider_id);
        case 'anthropic':
            return probe_anthropic($base, $key);
        default:
            return probe_result(false, 'not_found', 0, "unknown provider: $provider_id");
    }
}

function probe_ollama(string $base): array {
    $url = rtrim($base, '/') . '/api/tags';
    // NOTE: Ollama is intentionally local-network by design (loopback or LAN).
    // The SSRF guard does not apply here — refusing local IPs would break
    // the entire purpose of "Ollama on this/another machine".
    $r = probe_http('GET', $url);
    if (!$r['ok']) {
        $code = probe_classify_curl_error($r['errno'], $r['error']);
        return probe_result(false, $code, $r['latency_ms'],
                            $r['error'] ?: 'no response from Ollama');
    }
    if ($r['http_code'] >= 400) {
        return probe_result(false, 'bad_response', $r['latency_ms'],
                            "HTTP {$r['http_code']}");
    }
    $data = json_decode($r['body'], true);
    if (!is_array($data) || !isset($data['models'])) {
        return probe_result(false, 'bad_response', $r['latency_ms'],
                            'response was not Ollama /api/tags shape');
    }
    $count = count($data['models']);
    // Try to fetch version (best-effort)
    $version = null;
    $vurl = rtrim($base, '/') . '/api/version';
    $v = probe_http('GET', $vurl, [], null, 3);
    if ($v['ok'] && $v['http_code'] === 200) {
        $vd = json_decode($v['body'], true);
        if (is_array($vd) && isset($vd['version'])) $version = (string)$vd['version'];
    }
    $detail = "Ollama " . ($version ?: 'unknown') . ", $count models loaded";
    return probe_result(true, 'success', $r['latency_ms'], $detail, $version);
}

function probe_openai_compatible(string $base, string $key, string $provider_id): array {
    $url = rtrim($base, '/') . '/models';
    if ($g = probe_check_target($url)) return $g;
    $headers = [];
    if ($key !== '') $headers['Authorization'] = "Bearer $key";

    $r = probe_http('GET', $url, $headers);
    if (!$r['ok']) {
        $code = probe_classify_curl_error($r['errno'], $r['error']);
        return probe_result(false, $code, $r['latency_ms'],
                            $r['error'] ?: 'no response');
    }
    if ($r['http_code'] === 401 || $r['http_code'] === 403) {
        return probe_result(false, 'auth_failed', $r['latency_ms'],
                            "HTTP {$r['http_code']}: invalid api key");
    }
    if ($r['http_code'] >= 400) {
        return probe_result(false, 'bad_response', $r['latency_ms'],
                            "HTTP {$r['http_code']}");
    }
    $data = json_decode($r['body'], true);
    if (!is_array($data) || !isset($data['data']) || !is_array($data['data'])) {
        return probe_result(false, 'bad_response', $r['latency_ms'],
                            'response was not OpenAI /models shape');
    }
    $count = count($data['data']);
    return probe_result(true, 'success', $r['latency_ms'],
                        "$provider_id ok: $count models");
}

function probe_anthropic(string $base, string $key): array {
    if ($key === '') {
        return probe_result(false, 'auth_failed', 0, 'Anthropic requires an api_key');
    }
    // Anthropic doesn't have a cheap /models endpoint. Issue a minimal POST
    // to /messages — auth_failed=401, valid_key+bad_request=400 (still tells us auth ok).
    $url = rtrim($base, '/') . '/messages';
    if ($g = probe_check_target($url)) return $g;
    $body = json_encode([
        'model'      => 'claude-3-haiku-20240307',
        'max_tokens' => 1,
        'messages'   => [['role' => 'user', 'content' => 'ping']],
    ]);
    $headers = [
        'x-api-key'         => $key,
        'anthropic-version' => '2023-06-01',
        'content-type'      => 'application/json',
    ];
    $r = probe_http('POST', $url, $headers, $body);
    if (!$r['ok']) {
        $code = probe_classify_curl_error($r['errno'], $r['error']);
        return probe_result(false, $code, $r['latency_ms'],
                            $r['error'] ?: 'no response from Anthropic');
    }
    if ($r['http_code'] === 200) {
        return probe_result(true, 'success', $r['latency_ms'], 'Anthropic auth ok');
    }
    if ($r['http_code'] === 400) {
        // 400 = bad request (e.g. invalid model). Means auth was accepted.
        return probe_result(true, 'success', $r['latency_ms'],
                            'Anthropic auth ok (400 bad-request after auth)');
    }
    if ($r['http_code'] === 401 || $r['http_code'] === 403) {
        return probe_result(false, 'auth_failed', $r['latency_ms'],
                            "HTTP {$r['http_code']}: invalid api key");
    }
    return probe_result(false, 'bad_response', $r['latency_ms'],
                        "HTTP {$r['http_code']}");
}

// ────────────────────────────────────────────────────────────────────────
// Messaging channel probes
// ────────────────────────────────────────────────────────────────────────

function probe_channel(string $channel_id, array $cfg): array {
    switch ($channel_id) {
        case 'telegram':
            return probe_telegram($cfg);
        case 'whatsapp':
            return probe_whatsapp($cfg);
        case 'signal':
            return probe_signal($cfg);
        default:
            return probe_result(false, 'not_found', 0, "unknown channel: $channel_id");
    }
}

function probe_telegram(array $cfg): array {
    $token = trim((string)sm_dotted_get($cfg, 'messaging.telegram.bot_token', ''));
    if ($token === '') {
        return probe_result(false, 'auth_failed', 0, 'no bot_token configured');
    }
    $url = "https://api.telegram.org/bot$token/getMe";
    if ($g = probe_check_target($url)) return $g;
    $r = probe_http('GET', $url);
    if (!$r['ok']) {
        $code = probe_classify_curl_error($r['errno'], $r['error']);
        return probe_result(false, $code, $r['latency_ms'],
                            $r['error'] ?: 'no response from Telegram');
    }
    if ($r['http_code'] === 401 || $r['http_code'] === 404) {
        return probe_result(false, 'auth_failed', $r['latency_ms'], 'invalid bot_token');
    }
    if ($r['http_code'] !== 200) {
        return probe_result(false, 'bad_response', $r['latency_ms'],
                            "HTTP {$r['http_code']}");
    }
    $data = json_decode($r['body'], true);
    if (!is_array($data) || empty($data['ok']) || empty($data['result']['username'])) {
        return probe_result(false, 'bad_response', $r['latency_ms'],
                            'unexpected getMe response');
    }
    $username = $data['result']['username'];
    return probe_result(true, 'success', $r['latency_ms'],
                        "Telegram bot @$username ok", $username);
}

function probe_whatsapp(array $cfg): array {
    $token = trim((string)sm_dotted_get($cfg, 'messaging.whatsapp.access_token', ''));
    $phid  = trim((string)sm_dotted_get($cfg, 'messaging.whatsapp.phone_number_id', ''));
    if ($token === '' || $phid === '') {
        return probe_result(false, 'auth_failed', 0,
                            'access_token or phone_number_id missing');
    }
    $url = "https://graph.facebook.com/v18.0/$phid";
    if ($g = probe_check_target($url)) return $g;
    $r = probe_http('GET', $url, ['Authorization' => "Bearer $token"]);
    if (!$r['ok']) {
        $code = probe_classify_curl_error($r['errno'], $r['error']);
        return probe_result(false, $code, $r['latency_ms'],
                            $r['error'] ?: 'no response from WhatsApp Graph API');
    }
    if ($r['http_code'] === 401 || $r['http_code'] === 403) {
        return probe_result(false, 'auth_failed', $r['latency_ms'],
                            "HTTP {$r['http_code']}: bad access_token");
    }
    if ($r['http_code'] !== 200) {
        return probe_result(false, 'bad_response', $r['latency_ms'],
                            "HTTP {$r['http_code']}");
    }
    return probe_result(true, 'success', $r['latency_ms'], 'WhatsApp Business API ok');
}

function probe_signal(array $cfg): array {
    $cli = trim((string)sm_dotted_get($cfg, 'messaging.signal.cli_path', ''));
    if ($cli === '' || !is_executable($cli)) {
        return probe_result(false, 'not_found', 0,
                            "signal-cli not executable at " . ($cli ?: '(unset)'));
    }
    return probe_exec_version($cli, ['--version'], 'signal-cli');
}

// ────────────────────────────────────────────────────────────────────────
// Service endpoint probes
// ────────────────────────────────────────────────────────────────────────

function probe_service(string $service_id, array $cfg): array {
    switch ($service_id) {
        case 'searxng':
            return probe_searxng($cfg);
        case 'comfyui':
            return probe_comfyui($cfg);
        case 'whisper_asr':
            return probe_whisper($cfg);
        case 'piper_tts':
            return probe_piper($cfg);
        case 'embeddings':
            return probe_embeddings($cfg);
        case 'agent_browser':
            return probe_agent_browser($cfg);
        case 'imap':
            return probe_imap($cfg);
        case 'smtp':
            return probe_smtp($cfg);
        default:
            return probe_result(false, 'not_found', 0, "unknown service: $service_id");
    }
}

function probe_simple_get(string $url, string $service_label,
                          ?callable $body_validator = null): array {
    if ($g = probe_check_target($url)) return $g;
    $r = probe_http('GET', $url);
    if (!$r['ok']) {
        $code = probe_classify_curl_error($r['errno'], $r['error']);
        return probe_result(false, $code, $r['latency_ms'],
                            $r['error'] ?: "no response from $service_label");
    }
    if ($r['http_code'] >= 400) {
        return probe_result(false, 'bad_response', $r['latency_ms'],
                            "HTTP {$r['http_code']}");
    }
    if ($body_validator) {
        $err = $body_validator($r['body']);
        if ($err !== null) {
            return probe_result(false, 'bad_response', $r['latency_ms'], $err);
        }
    }
    return probe_result(true, 'success', $r['latency_ms'], "$service_label ok");
}

function probe_searxng(array $cfg): array {
    $base = trim((string)sm_dotted_get($cfg, 'services.searxng.base_url', ''));
    if ($base === '') return probe_result(false, 'bad_response', 0, 'no base_url');
    $url = rtrim($base, '/') . '/search?q=test&format=json';
    return probe_simple_get($url, 'SearXNG', function($body) {
        $d = json_decode($body, true);
        if (!is_array($d)) return 'response was not JSON';
        return null;
    });
}

function probe_comfyui(array $cfg): array {
    $base = trim((string)sm_dotted_get($cfg, 'services.comfyui.base_url', ''));
    if ($base === '') return probe_result(false, 'bad_response', 0, 'no base_url');
    $url = rtrim($base, '/') . '/system_stats';
    return probe_simple_get($url, 'ComfyUI');
}

function probe_whisper(array $cfg): array {
    $base = trim((string)sm_dotted_get($cfg, 'services.whisper_asr.base_url', ''));
    if ($base === '') return probe_result(false, 'bad_response', 0, 'no base_url');
    $url = rtrim($base, '/') . '/docs';
    return probe_simple_get($url, 'Whisper ASR');
}

function probe_piper(array $cfg): array {
    $base = trim((string)sm_dotted_get($cfg, 'services.piper_tts.base_url', ''));
    if ($base === '') return probe_result(false, 'bad_response', 0, 'no base_url');
    // Try /health first, fall back to /voices
    $url = rtrim($base, '/') . '/health';
    if ($g = probe_check_target($url)) return $g;
    $r = probe_http('GET', $url);
    if ($r['ok'] && $r['http_code'] >= 200 && $r['http_code'] < 400) {
        return probe_result(true, 'success', $r['latency_ms'], 'Piper TTS ok');
    }
    // fallback
    $url2 = rtrim($base, '/') . '/voices';
    return probe_simple_get($url2, 'Piper TTS');
}

function probe_embeddings(array $cfg): array {
    $base  = trim((string)sm_dotted_get($cfg, 'services.embeddings.base_url', ''));
    $model = trim((string)sm_dotted_get($cfg, 'services.embeddings.model', ''));
    if ($base === '') return probe_result(false, 'bad_response', 0, 'no base_url');
    if ($model === '') return probe_result(false, 'bad_response', 0, 'no embedding model');
    // Same endpoint as Ollama proper
    $r = probe_ollama($base);
    if (!$r['ok']) return $r;
    // Confirm the named model is present in the listing
    $listing = probe_http('GET', rtrim($base, '/') . '/api/tags');
    $found = false;
    if ($listing['ok'] && $listing['http_code'] === 200) {
        $d = json_decode($listing['body'], true);
        foreach (($d['models'] ?? []) as $m) {
            if (($m['name'] ?? '') === $model) { $found = true; break; }
        }
    }
    if (!$found) {
        return probe_result(false, 'not_found', $r['latency_ms'],
                            "embedding model '$model' not loaded on this Ollama instance");
    }
    return probe_result(true, 'success', $r['latency_ms'],
                        "embeddings model '$model' available", $r['version'] ?? null);
}

function probe_agent_browser(array $cfg): array {
    $bin = trim((string)sm_dotted_get($cfg, 'services.agent_browser.binary_path', ''));
    if ($bin === '') {
        return probe_result(false, 'not_found', 0, 'no binary_path');
    }
    if (!file_exists($bin)) {
        return probe_result(false, 'not_found', 0, "binary not found at $bin");
    }
    if (!is_executable($bin)) {
        return probe_result(false, 'permission_denied', 0,
                            "binary not executable: $bin");
    }
    return probe_exec_version($bin, ['--version'], 'agent-browser');
}

function probe_exec_version(string $bin, array $args, string $label): array {
    $start = microtime(true);
    $cmd = escapeshellcmd($bin);
    foreach ($args as $a) $cmd .= ' ' . escapeshellarg($a);

    $pipes = [];
    $proc = @proc_open(
        $cmd,
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($proc)) {
        return probe_result(false, 'unknown_error', 0, "failed to spawn $label");
    }
    $deadline = $start + PROBE_TIMEOUT_SEC;
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    while (true) {
        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);
        $status = proc_get_status($proc);
        if (!$status['running']) break;
        if (microtime(true) > $deadline) {
            proc_terminate($proc, 9);
            fclose($pipes[1]); fclose($pipes[2]);
            proc_close($proc);
            $latency = (int)((microtime(true) - $start) * 1000);
            return probe_result(false, 'timeout', $latency,
                                "$label --version exceeded " . PROBE_TIMEOUT_SEC . 's');
        }
        usleep(50000);
    }
    fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($proc);
    $latency = (int)((microtime(true) - $start) * 1000);

    if ($exit !== 0) {
        $err = trim($stderr) ?: trim($stdout) ?: "exit $exit";
        return probe_result(false, 'bad_response', $latency,
                            "$label --version failed: " . substr($err, 0, 100));
    }
    $version = trim(preg_replace('/\s+/', ' ', $stdout . ' ' . $stderr));
    // Extract a semver-ish substring if present
    if (preg_match('/(\d+\.\d+(?:\.\d+)?(?:[-+][\w.]+)?)/', $version, $m)) {
        $version = $m[1];
    } else {
        $version = substr($version, 0, 60);
    }
    return probe_result(true, 'success', $latency,
                        "$label $version", $version);
}

// ────────────────────────────────────────────────────────────────────────
// IMAP / SMTP probes — credentials never logged, only sent over wire
// ────────────────────────────────────────────────────────────────────────

function probe_imap(array $cfg): array {
    $host = trim((string)sm_dotted_get($cfg, 'services.imap.host', ''));
    $port = (int)sm_dotted_get($cfg, 'services.imap.port', 993);
    $enc  = (string)sm_dotted_get($cfg, 'services.imap.encryption', 'ssl');
    $user = (string)sm_dotted_get($cfg, 'services.imap.username', '');
    $pass = (string)sm_dotted_get($cfg, 'services.imap.password', '');

    if ($host === '' || $port <= 0 || $user === '' || $pass === '') {
        return probe_result(false, 'auth_failed', 0,
                            'host, port, username, or password missing');
    }
    $scheme_url = ($enc === 'ssl' ? 'https://' : 'http://') . $host;
    if ($g = probe_check_target($scheme_url)) return $g;

    $start = microtime(true);
    $errno = 0; $errstr = '';
    $remote = ($enc === 'ssl' ? "ssl://$host:$port" : "tcp://$host:$port");
    $sock = @stream_socket_client(
        $remote, $errno, $errstr,
        PROBE_TIMEOUT_SEC,
        STREAM_CLIENT_CONNECT
    );
    if (!$sock) {
        $latency = (int)((microtime(true) - $start) * 1000);
        return probe_result(false, 'unreachable', $latency,
                            "connect failed: $errstr");
    }
    stream_set_timeout($sock, PROBE_TIMEOUT_SEC);

    $greeting = (string)fgets($sock, 1024);
    $version = null;
    if (preg_match('/^\* OK (.+?)(?:\r?\n)?$/', $greeting, $m)) {
        $version = substr(trim($m[1]), 0, 80);
    }

    // Login. Quote password for IMAP (escape backslash and quote)
    $tag = 'A001';
    $u_q = '"' . addcslashes($user, '"\\') . '"';
    $p_q = '"' . addcslashes($pass, '"\\') . '"';
    fwrite($sock, "$tag LOGIN $u_q $p_q\r\n");

    $login_resp = '';
    $deadline = microtime(true) + PROBE_TIMEOUT_SEC;
    while (microtime(true) < $deadline) {
        $line = (string)fgets($sock, 4096);
        if ($line === '') break;
        $login_resp .= $line;
        if (strpos($line, $tag . ' ') === 0) break;
    }

    // Always log out cleanly
    @fwrite($sock, "A002 LOGOUT\r\n");
    @fclose($sock);

    $latency = (int)((microtime(true) - $start) * 1000);

    if (preg_match('/^A001 OK/m', $login_resp)) {
        return probe_result(true, 'success', $latency,
                            'IMAP login ok', $version);
    }
    if (preg_match('/^A001 NO/m', $login_resp)) {
        return probe_result(false, 'auth_failed', $latency,
                            'IMAP server rejected credentials');
    }
    return probe_result(false, 'bad_response', $latency,
                        'IMAP unexpected response');
}

function probe_smtp(array $cfg): array {
    $host = trim((string)sm_dotted_get($cfg, 'services.smtp.host', ''));
    $port = (int)sm_dotted_get($cfg, 'services.smtp.port', 587);
    $enc  = (string)sm_dotted_get($cfg, 'services.smtp.encryption', 'starttls');
    $user = (string)sm_dotted_get($cfg, 'services.smtp.username', '');
    $pass = (string)sm_dotted_get($cfg, 'services.smtp.password', '');

    if ($host === '' || $port <= 0 || $user === '' || $pass === '') {
        return probe_result(false, 'auth_failed', 0,
                            'host, port, username, or password missing');
    }
    $scheme_url = ($enc === 'ssl' ? 'https://' : 'http://') . $host;
    if ($g = probe_check_target($scheme_url)) return $g;

    $start = microtime(true);
    $errno = 0; $errstr = '';
    $remote = ($enc === 'ssl' ? "ssl://$host:$port" : "tcp://$host:$port");
    $sock = @stream_socket_client(
        $remote, $errno, $errstr,
        PROBE_TIMEOUT_SEC,
        STREAM_CLIENT_CONNECT
    );
    if (!$sock) {
        $latency = (int)((microtime(true) - $start) * 1000);
        return probe_result(false, 'unreachable', $latency,
                            "connect failed: $errstr");
    }
    stream_set_timeout($sock, PROBE_TIMEOUT_SEC);

    $version = null;
    $greet = '';
    while (true) {
        $line = (string)fgets($sock, 1024);
        if ($line === '') break;
        $greet .= $line;
        if (preg_match('/^\d{3} /', $line)) break;
    }
    if (preg_match('/^220[ -](.+?)[\r\n]/', $greet, $m)) {
        $version = substr(trim($m[1]), 0, 80);
    }

    // EHLO
    fwrite($sock, "EHLO localhost\r\n");
    $ehlo_resp = smtp_read_response($sock);

    // STARTTLS upgrade if needed
    if ($enc === 'starttls') {
        fwrite($sock, "STARTTLS\r\n");
        $tls_resp = smtp_read_response($sock);
        if (strpos($tls_resp, '220') !== 0) {
            @fwrite($sock, "QUIT\r\n");
            @fclose($sock);
            return probe_result(false, 'bad_response',
                                (int)((microtime(true) - $start) * 1000),
                                'STARTTLS not accepted');
        }
        if (!@stream_socket_enable_crypto(
                $sock, true,
                STREAM_CRYPTO_METHOD_TLS_CLIENT |
                STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT |
                STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT)) {
            @fclose($sock);
            return probe_result(false, 'bad_response',
                                (int)((microtime(true) - $start) * 1000),
                                'TLS handshake failed');
        }
        // EHLO again post-TLS
        fwrite($sock, "EHLO localhost\r\n");
        smtp_read_response($sock);
    }

    // AUTH LOGIN
    fwrite($sock, "AUTH LOGIN\r\n");
    smtp_read_response($sock);
    fwrite($sock, base64_encode($user) . "\r\n");
    smtp_read_response($sock);
    fwrite($sock, base64_encode($pass) . "\r\n");
    $auth_resp = smtp_read_response($sock);

    @fwrite($sock, "QUIT\r\n");
    @fclose($sock);

    $latency = (int)((microtime(true) - $start) * 1000);

    if (strpos($auth_resp, '235') === 0) {
        return probe_result(true, 'success', $latency, 'SMTP auth ok', $version);
    }
    if (strpos($auth_resp, '535') === 0) {
        return probe_result(false, 'auth_failed', $latency,
                            'SMTP server rejected credentials');
    }
    return probe_result(false, 'bad_response', $latency,
                        'SMTP AUTH unexpected: ' . substr(trim($auth_resp), 0, 80));
}

function smtp_read_response($sock): string {
    $resp = '';
    $deadline = microtime(true) + PROBE_TIMEOUT_SEC;
    while (microtime(true) < $deadline) {
        $line = (string)fgets($sock, 1024);
        if ($line === '') break;
        $resp .= $line;
        // Multi-line continuation: "250-..." continues, "250 ..." ends
        if (preg_match('/^\d{3} /', $line)) break;
    }
    return $resp;
}
