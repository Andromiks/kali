<?php
// KALI Video Search API — Queries SearXNG for video results
header('Content-Type: application/json');

$query = isset($_GET['q']) ? trim($_GET['q']) : '';
$type = isset($_GET['type']) ? $_GET['type'] : 'youtube';

if (empty($query)) {
    echo json_encode(['videos' => []]);
    exit;
}

// Build SearXNG query based on platform
$categories = 'videos';
$extra = '';
switch ($type) {
    case 'youtube':    $extra = ' site:youtube.com'; break;
    case 'vimeo':       $extra = ' site:vimeo.com'; break;
    case 'rumble':      $extra = ' site:rumble.com'; break;
    case 'dailymotion': $extra = ' site:dailymotion.com'; break;
    case 'tiktok':      $extra = ' site:tiktok.com'; break;
    case 'all':         $extra = ''; break;
    default:            $extra = ''; break;
}

$searxng_base = '';
require_once __DIR__ . '/includes/settings_manager.php';
$_cfg_search = sm_load_config();
$searxng_base = $_cfg_search['services']['searxng']['base_url'] ?? 'http://127.0.0.1:8888';
$searxUrl = rtrim($searxng_base, '/') . '/search?' . http_build_query([
    'q' => $query . $extra,
    'format' => 'json',
    'categories' => $categories
]);

$ctx = stream_context_create(['http' => ['timeout' => 15]]);
$response = @file_get_contents($searxUrl, false, $ctx);

if ($response === false) {
    echo json_encode(['videos' => [], 'error' => 'SearXNG request failed']);
    exit;
}

$data = json_decode($response, true);
$videos = [];

if (!empty($data['results'])) {
    foreach ($data['results'] as $r) {
        $v = [
            'title'     => $r['title'] ?? 'Untitled',
            'url'       => $r['url'] ?? '',
            'thumbnail' => $r['thumbnail'] ?? '',
            'channel'   => $r['author'] ?? ($r['channel'] ?? ''),
            'duration'  => $r['duration'] ?? '',
            'views'     => $r['views'] ?? '',
            'published' => $r['publishedDate'] ?? '',
            'engine'    => $r['engine'] ?? '',
            'platform'  => $type
        ];

        // YouTube: construct thumbnail from video ID if missing
        if (empty($v['thumbnail']) && preg_match('/(?:v=|youtu\.be\/)([a-zA-Z0-9_-]{11})/', $v['url'], $m)) {
            $v['thumbnail'] = 'https://img.youtube.com/vi/' . $m[1] . '/hqdefault.jpg';
        }

        $videos[] = $v;
    }
}

echo json_encode(['videos' => $videos, 'count' => count($videos)]);
