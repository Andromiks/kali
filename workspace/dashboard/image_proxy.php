<?php
/**
 * image_proxy.php — Fetches external http:// and https:// images and serves
 * them over the local HTTPS dashboard so the page avoids mixed-content errors.
 *
 * Usage: image_proxy.php?url=<encoded full URL>
 *
 * Caching:
 *   - Successful fetches cached to /tmp/kali_image_proxy/ (24h TTL)
 *   - Failed fetches cached as a negative marker (10 min TTL) so we don't
 *     hammer dead URLs on every page view.
 *
 * On failure we return a 1x1 transparent PNG with HTTP 200 so the browser
 * console stays clean and layout doesn't shift. The response carries an
 * X-Proxy-Status header so callers can still see what went wrong.
 */
require_once 'config.php';
requireLogin();

// ---- 1x1 transparent PNG, served on any fetch failure -----------------------
function serve_blank_png(string $reason): void {
    // 67-byte minimal transparent PNG
    static $png = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82";
    http_response_code(200);
    header('Content-Type: image/png');
    header('Cache-Control: public, max-age=600'); // 10 min — matches negative-cache TTL
    header('X-Proxy-Status: ' . substr(preg_replace('/[\r\n]+/', ' ', $reason), 0, 200));
    header('Content-Length: ' . strlen($png));
    echo $png;
    exit;
}

$url = $_GET['url'] ?? '';
if (!$url) { serve_blank_png('no url'); }

// Basic validation — only http/https allowed
if (!preg_match('/^https?:\/\/[^\/\s]+\/?/i', $url)) { serve_blank_png('bad url'); }

// Block obvious local/private hostnames to prevent SSRF to internal network
$parsed = parse_url($url);
$host = strtolower($parsed['host'] ?? '');
$blocked = ['localhost', '127.0.0.1', '0.0.0.0', '::1'];
if (in_array($host, $blocked, true)) { serve_blank_png('blocked host'); }
// Block RFC1918 private ranges
if (preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[0-1])\.)/', $host)) {
    serve_blank_png('private ip blocked');
}

$cacheDir = '/tmp/kali_image_proxy/';
if (!is_dir($cacheDir)) @mkdir($cacheDir, 0755, true);

$hash = md5($url);
$cacheFile = $cacheDir . $hash;
$cacheMeta = $cacheDir . $hash . '.meta';
$cacheFail = $cacheDir . $hash . '.fail';

// Negative cache: if we've recently failed to fetch this URL, skip the retry
if (file_exists($cacheFail) && (time() - filemtime($cacheFail)) < 600) {
    serve_blank_png('negative cache: ' . trim(@file_get_contents($cacheFail) ?: 'prior failure'));
}

// Serve from positive cache if fresh (< 24h)
if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 86400) {
    $mime = file_exists($cacheMeta) ? trim(file_get_contents($cacheMeta)) : 'image/jpeg';
    header('Content-Type: ' . $mime);
    header('Cache-Control: public, max-age=86400');
    header('Content-Length: ' . filesize($cacheFile));
    readfile($cacheFile);
    exit;
}

// Fetch — realistic UA + Accept header; some CDNs (Startpage, Bing) 4xx bare clients
$ua = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';
$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS => 3,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_USERAGENT => $ua,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_HEADER => false,
    CURLOPT_HTTPHEADER => [
        'Accept: image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
        'Accept-Language: en-US,en;q=0.9',
        'Referer: ' . (($parsed['scheme'] ?? 'https') . '://' . $host . '/'),
    ],
]);
$body = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$mime = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: 'image/jpeg';
$err  = curl_error($ch);
curl_close($ch);

if ($body === false || $code >= 400 || strpos($mime, 'image/') !== 0) {
    // Write negative-cache marker so we don't retry this URL for 10 min
    @file_put_contents($cacheFail, $err ?: "HTTP $code / mime $mime");
    serve_blank_png('fetch failed: ' . ($err ?: "HTTP $code / mime $mime"));
}

// Cache & serve
file_put_contents($cacheFile, $body);
file_put_contents($cacheMeta, $mime);
@unlink($cacheFail); // clear any stale failure marker
header('Content-Type: ' . $mime);
header('Cache-Control: public, max-age=86400');
header('Content-Length: ' . strlen($body));
echo $body;
