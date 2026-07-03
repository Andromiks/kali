<?php
/**
 * api/check_updates.php — GitHub-backed dashboard update check.
 *
 * GET (idempotent, no CSRF required). Returns JSON:
 *   {
 *     ok:            true|false,
 *     current:       "v10.7.5",           // from local VERSION file
 *     latest:        "v10.7.6",           // from GitHub
 *     is_newer:      true|false,          // semver comparison
 *     release_notes: "…",                 // from GitHub Release body
 *     html_url:      "https://…",         // release page on GitHub
 *     published_at:  "2026-07-15T…",      // ISO8601
 *     source:        "releases"|"tags"|"version_file"|"none",
 *     cached:        true|false,
 *     fetched_at:    1780000000
 *   }
 *
 * Result cached in workspace/dashboard/.update_check_cache.json for 24h.
 * Well under GitHub's 60/hour unauthenticated API rate limit.
 *
 * Fallback chain — releases API → tags API → raw VERSION file → give up.
 * Never fails loudly. Network errors and API failures return { ok: false }
 * quietly so the dashboard doesn't show a red banner for a transient outage.
 *
 * Force refresh: pass ?force=1 (bypasses cache).
 *
 * @author Andromiks (https://github.com/Andromiks)
 * @project Kali — https://github.com/Andromiks/kali
 */

require_once __DIR__ . '/../includes/version.php';
header('Content-Type: application/json');

// ─── Config ──────────────────────────────────────────────────────
$WORKSPACE  = dirname(__DIR__, 2);
$CACHE_FILE = __DIR__ . '/../.update_check_cache.json';
$CACHE_TTL  = 24 * 3600;
$USER_AGENT = 'Kali-Dashboard/' . KALI_VERSION;
$TIMEOUT    = 10;

$current    = KALI_VERSION;

// ─── Resolve upstream repo from provenance ───────────────────────
$prov = @json_decode(@file_get_contents($WORKSPACE . '/.kali_provenance.json'), true) ?: [];
$upstream = $prov['upstream_repo'] ?? 'https://github.com/Andromiks/kali';
if (!preg_match('#github\.com/([^/]+)/([^/]+?)(?:\.git)?/?$#', (string)$upstream, $m)) {
    echo json_encode(['ok' => false, 'error' => 'invalid upstream URL']);
    exit;
}
$owner = $m[1];
$repo  = $m[2];

// ─── Serve cached response if fresh ──────────────────────────────
$force = !empty($_GET['force']);
if (!$force && is_file($CACHE_FILE)) {
    $cache = @json_decode(@file_get_contents($CACHE_FILE), true);
    if (is_array($cache) && (int)($cache['fetched_at'] ?? 0) > time() - $CACHE_TTL) {
        // Re-evaluate is_newer in case the local VERSION was bumped after cache
        $cache['current']  = kali_norm_v($current);
        $cache['is_newer'] = kali_is_newer($cache['latest'] ?? '', $cache['current']);
        $cache['cached']   = true;
        echo json_encode($cache);
        exit;
    }
}

// ─── Fetch fresh from GitHub ─────────────────────────────────────
$latest        = null;
$release_notes = '';
$html_url      = "https://github.com/{$owner}/{$repo}/releases";
$published_at  = null;
$source        = 'none';

// 1. Releases API — richest, gives release notes + link
$rel = kali_gh_fetch("https://api.github.com/repos/{$owner}/{$repo}/releases/latest", $USER_AGENT, $TIMEOUT);
if ($rel && !empty($rel['tag_name'])) {
    $latest        = (string)$rel['tag_name'];
    $release_notes = (string)($rel['body'] ?? '');
    $html_url      = (string)($rel['html_url'] ?? $html_url);
    $published_at  = $rel['published_at'] ?? null;
    $source        = 'releases';
}

// 2. Tags API — bare-minimum version signal
if (!$latest) {
    $tags = kali_gh_fetch("https://api.github.com/repos/{$owner}/{$repo}/tags", $USER_AGENT, $TIMEOUT);
    if (is_array($tags) && !empty($tags[0]['name'])) {
        $latest = (string)$tags[0]['name'];
        $source = 'tags';
    }
}

// 3. Raw VERSION file — no API rate limit, requires main branch
if (!$latest) {
    $ctx = stream_context_create(['http' => [
        'timeout' => $TIMEOUT,
        'header'  => "User-Agent: {$USER_AGENT}\r\n",
    ]]);
    // Try main then master
    foreach (['main', 'master'] as $branch) {
        $raw = @file_get_contents(
            "https://raw.githubusercontent.com/{$owner}/{$repo}/{$branch}/VERSION",
            false, $ctx
        );
        if ($raw !== false && trim($raw) !== '') {
            $latest = trim($raw);
            $source = 'version_file';
            break;
        }
    }
}

if (!$latest) {
    echo json_encode([
        'ok'      => false,
        'error'   => 'could not reach GitHub',
        'current' => kali_norm_v($current),
        'source'  => $source,
    ]);
    exit;
}

$response = [
    'ok'            => true,
    'current'       => kali_norm_v($current),
    'latest'        => kali_norm_v($latest),
    'is_newer'      => kali_is_newer(kali_norm_v($latest), kali_norm_v($current)),
    'release_notes' => $release_notes,
    'html_url'      => $html_url,
    'published_at'  => $published_at,
    'source'        => $source,
    'fetched_at'    => time(),
    'cached'        => false,
];

// Persist cache. Write attempt is best-effort; failure is silent.
@file_put_contents($CACHE_FILE, json_encode($response, JSON_PRETTY_PRINT));
@chmod($CACHE_FILE, 0644);

echo json_encode($response);


// ─── Helpers ─────────────────────────────────────────────────────

/**
 * GET a JSON URL from GitHub API. Returns decoded array or null on failure.
 */
function kali_gh_fetch(string $url, string $ua, int $timeout): ?array
{
    $ctx = stream_context_create(['http' => [
        'timeout' => $timeout,
        'header'  => "User-Agent: {$ua}\r\nAccept: application/vnd.github+json\r\n",
        'ignore_errors' => true,
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) return null;
    $data = @json_decode($body, true);
    return is_array($data) ? $data : null;
}

/** Normalize version string to `vX.Y.Z` (leading 'v' guaranteed). */
function kali_norm_v(string $v): string
{
    return 'v' . ltrim(trim($v), 'vV');
}

/**
 * True if $a is a newer semver than $b. Ignores pre-release suffixes
 * (anything after '-'). Example: is_newer('v10.7.6', 'v10.7.5') === true.
 */
function kali_is_newer(string $a, string $b): bool
{
    if ($a === '' || $b === '') return false;
    $strip = static fn(string $x): string => explode('-', ltrim(trim($x), 'vV'))[0];
    $pa = array_map('intval', explode('.', $strip($a)));
    $pb = array_map('intval', explode('.', $strip($b)));
    $n  = max(count($pa), count($pb));
    for ($i = 0; $i < $n; $i++) {
        $x = $pa[$i] ?? 0;
        $y = $pb[$i] ?? 0;
        if ($x !== $y) return $x > $y;
    }
    return false;
}
