<?php
/**
 * cloud_proxy.php — Server-side proxy for Ollama Cloud chat requests.
 *
 * Why this exists:
 *   ollama.com does not send CORS headers, so browsers refuse to POST to it
 *   from another origin. We solve this by having PHP make the request
 *   (no CORS at server-to-server) and stream the response back to the
 *   browser via chunked transfer encoding.
 *
 * Request:
 *   POST /cloud_proxy.php
 *   Content-Type: application/json
 *   Body: the same Ollama /api/chat payload chat2.php normally builds
 *
 * Response:
 *   200 OK · Content-Type: application/x-ndjson
 *   Streams the upstream Ollama response chunks straight to the client.
 *
 * Auth:
 *   Reads the Bearer token from secrets.json
 *   (ai_providers.ollama_local.cloud_key OR ollama_host.cloud_key).
 *   Falls through to whichever is set; the user only fills in one of them.
 *
 * @author Andromiks (https://github.com/Andromiks)
 * @project Kali — https://github.com/Andromiks/kali
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
requireLogin();
require_once __DIR__ . '/includes/settings_manager.php';

// ── Load the cloud API key (server-side, never exposed to the browser) ──
$secrets   = sm_load_secrets();
$cloudKey  = trim((string)(sm_dotted_get($secrets, 'ai_providers.ollama_local.cloud_key') ?? ''));
if ($cloudKey === '') {
    $cloudKey = trim((string)(sm_dotted_get($secrets, 'ai_providers.ollama_host.cloud_key') ?? ''));
}

if ($cloudKey === '') {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode([
        'error' => 'no_cloud_key',
        'detail' => 'No Ollama Cloud API key set. Add one under Settings → AI Providers → Cloud key.'
    ]);
    exit;
}

// ── Read the chat payload from the browser ───────────────────────────────
$body = (string)file_get_contents('php://input');
if ($body === '') {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'empty_body']);
    exit;
}

// ── Stream the response straight back to the browser ─────────────────────
// Disable any output buffering / compression that would block streaming.
@ini_set('output_buffering', '0');
@ini_set('zlib.output_compression', '0');
@ini_set('implicit_flush', '1');
while (ob_get_level() > 0) ob_end_flush();
ob_implicit_flush(true);

header('Content-Type: application/x-ndjson');
header('X-Accel-Buffering: no');           // tell nginx (if any) to not buffer
header('Cache-Control: no-cache, no-store');

// ── Curl to ollama.com, write each chunk straight to PHP output ──────────
$ch = curl_init('https://ollama.com/api/chat');
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $body,
    CURLOPT_HTTPHEADER     => [
        'Authorization: Bearer ' . $cloudKey,
        'Content-Type: application/json',
        'Accept: application/x-ndjson',
    ],
    CURLOPT_RETURNTRANSFER => false,        // we stream via the write callback
    CURLOPT_TIMEOUT        => 0,             // no overall timeout — long replies OK
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    // Each chunk from ollama.com → echo straight to the browser
    CURLOPT_WRITEFUNCTION  => function ($curl, $chunk) {
        echo $chunk;
        @flush();
        return strlen($chunk);
    },
]);

$ok        = curl_exec($ch);
$httpCode  = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$err       = curl_error($ch);
curl_close($ch);

// If the upstream call failed before any bytes were sent, surface a JSON error.
// (If we already started streaming, headers were sent and there's nothing to do.)
if ($ok === false && !headers_sent()) {
    http_response_code(502);
    header('Content-Type: application/json');
    echo json_encode([
        'error'    => 'upstream_failed',
        'detail'   => $err ?: "ollama.com returned HTTP $httpCode",
        'http_code' => $httpCode,
    ]);
}
