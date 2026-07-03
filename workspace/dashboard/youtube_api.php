<?php
require_once __DIR__ . '/includes/settings_manager.php';
$_smcfg_w7 = sm_load_config();

/**
 * YouTube Transcription API
 * Downloads audio from YouTube via yt-dlp, sends to Whisper Docker for transcription.
 * 
 * POST /youtube_api.php
 *   Body: {"url": "https://youtube.com/watch?v=...", "language": "en"}
 *   Returns: {"success": true, "text": "...", "title": "...", "duration": 123}
 * 
 * GET /youtube_api.php?action=status
 *   Returns: {"yt_dlp": true, "whisper": true}
 */
require_once 'config.php';
requireLogin();

header('Content-Type: application/json');

$WHISPER_URL = ($_smcfg_w7['services']['whisper_asr']['base_url'] ?? 'http://127.0.0.1:6000');
$YT_DLP = '/usr/local/bin/yt-dlp';
$TEMP_DIR = '/tmp/youtube_transcribe/';
$MAX_DURATION = 3600; // 1 hour max

if (!is_dir($TEMP_DIR)) {
    mkdir($TEMP_DIR, 0777, true);
}

// Ensure yt-dlp cache dir exists for www-data
$YT_CACHE_DIR = '/tmp/yt-dlp-cache';
if (!is_dir($YT_CACHE_DIR)) {
    mkdir($YT_CACHE_DIR, 0777, true);
}

// Clean old temp files (older than 1 hour)
foreach (glob("$TEMP_DIR*") as $f) {
    if (is_file($f) && filemtime($f) < time() - 3600) {
        @unlink($f);
    }
}

// === GET: status check ===
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $action = $_GET['action'] ?? '';
    
    if ($action === 'status') {
        // Check yt-dlp
        $yt_dlp_ok = file_exists($YT_DLP) && is_executable($YT_DLP);
        
        // Check Whisper Docker
        $ch = curl_init("$WHISPER_URL/");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
        ]);
        curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $whisper_ok = ($http_code > 0);
        
        echo json_encode([
            'success' => true,
            'yt_dlp' => $yt_dlp_ok,
            'yt_dlp_version' => $yt_dlp_ok ? trim(shell_exec("$YT_DLP --version 2>&1")) : null,
            'whisper' => $whisper_ok,
            'whisper_url' => $WHISPER_URL,
            'max_duration' => $MAX_DURATION
        ]);
        exit;
    }
    
    echo json_encode(['success' => false, 'error' => 'Unknown action']);
    exit;
}

// === POST: transcribe YouTube video ===
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'POST required']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$url = trim($input['url'] ?? '');
$language = $input['language'] ?? 'en';

if (empty($url)) {
    echo json_encode(['success' => false, 'error' => 'No URL provided']);
    exit;
}

// Validate URL looks like YouTube
if (!preg_match('/^https?:\/\/(www\.)?(youtube\.com|youtu\.be|m\.youtube\.com)\//', $url)) {
    echo json_encode(['success' => false, 'error' => 'Not a valid YouTube URL']);
    exit;
}

// Fix environment for Apache/www-data — yt-dlp needs HOME for cache/cookies
putenv('HOME=/tmp');
putenv('PATH=/usr/local/bin:/usr/bin:/bin');
putenv('PYTHONPATH=');
putenv('XDG_CACHE_HOME=/tmp/yt-dlp-cache');

// Helper: run command with proper env via bash (not sh/dash)
function run_cmd($cmd) {
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $env = [
        'HOME' => '/tmp',
        'PATH' => '/usr/local/bin:/usr/bin:/bin',
        'XDG_CACHE_HOME' => '/tmp/yt-dlp-cache',
        'LANG' => 'C.UTF-8',
    ];
    // Use bash explicitly — dash (default /bin/sh on Debian) chokes on %(ext)s
    $bash_cmd = '/bin/bash -c ' . escapeshellarg($cmd);
    $proc = proc_open($bash_cmd, $descriptors, $pipes, '/tmp', $env);
    if (!is_resource($proc)) return ['', 'proc_open failed', -1];
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    return [$stdout, $stderr, $exit];
}

// Step 1: Get video info (title, duration)
$escaped_url = escapeshellarg($url);
$info_cmd = "$YT_DLP --no-download --no-warnings --cache-dir /tmp/yt-dlp-cache --print title --print duration $escaped_url";
[$info_stdout, $info_stderr, $info_exit] = run_cmd($info_cmd);

$info_lines = array_values(array_filter(explode("\n", trim($info_stdout)), function($line) {
    return strlen(trim($line)) > 0;
}));

if (count($info_lines) < 2) {
    // Retry with full debug
    $debug_cmd = "$YT_DLP --no-download --verbose --cache-dir /tmp/yt-dlp-cache --print title --print duration $escaped_url";
    [$dbg_out, $dbg_err, $dbg_exit] = run_cmd($debug_cmd);
    echo json_encode([
        'success' => false,
        'error' => 'Could not fetch video info',
        'detail' => $dbg_out . "\n" . $dbg_err,
        'exit_code' => $dbg_exit
    ]);
    exit;
}

$title = $info_lines[0] ?? 'Unknown';
$duration = (int)($info_lines[1] ?? 0);

if ($duration > $MAX_DURATION) {
    $mins = round($duration / 60);
    $max_mins = round($MAX_DURATION / 60);
    echo json_encode(['success' => false, 'error' => "Video is {$mins} minutes — max is {$max_mins} minutes"]);
    exit;
}

// Step 2: Download audio only as WAV
$audio_id = uniqid('yt_');
$audio_file = "$TEMP_DIR{$audio_id}.wav";

$output_template = "$TEMP_DIR{$audio_id}.%(ext)s";
$dl_cmd = "$YT_DLP -x --audio-format wav --audio-quality 0 "
        . "--no-playlist --no-warnings "
        . "--cache-dir /tmp/yt-dlp-cache "
        . "--no-check-certificates "
        . "-o " . escapeshellarg($output_template) . " $escaped_url";

[$dl_stdout, $dl_stderr, $dl_exit] = run_cmd($dl_cmd);
$dl_output = $dl_stdout . "\n" . $dl_stderr;

// yt-dlp might output as .wav directly or need conversion
if (!file_exists($audio_file)) {
    // Check if it downloaded as another format
    $found = glob("$TEMP_DIR{$audio_id}.*");
    if (!empty($found)) {
        $src = $found[0];
        // Convert to WAV with ffmpeg
        $escaped_src = escapeshellarg($src);
        $escaped_wav = escapeshellarg($audio_file);
        run_cmd("ffmpeg -i $escaped_src -ar 16000 -ac 1 -y $escaped_wav");
        @unlink($src);
    }
}

if (!file_exists($audio_file)) {
    echo json_encode([
        'success' => false,
        'error' => 'Failed to download audio',
        'detail' => $dl_output,
        'exit_code' => $dl_exit,
        'cmd' => $dl_cmd
    ]);
    exit;
}

$file_size = filesize($audio_file);
$file_mb = round($file_size / 1024 / 1024, 1);

// Step 3: Send to Whisper Docker for transcription
$escaped_lang = urlencode($language);
$whisper_endpoint = "$WHISPER_URL/asr?task=transcribe&language=$escaped_lang&output=json";

$ch = curl_init($whisper_endpoint);
$cfile = new CURLFile($audio_file, 'audio/wav', 'audio_file');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => ['audio_file' => $cfile],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 300, // 5 min timeout for long videos
    CURLOPT_CONNECTTIMEOUT => 5,
]);
$response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curl_error = curl_error($ch);
curl_close($ch);

// Cleanup audio file
@unlink($audio_file);

if ($response === false || $http_code !== 200) {
    echo json_encode([
        'success' => false,
        'error' => $curl_error ?: "Whisper returned HTTP $http_code (is Docker container running?)"
    ]);
    exit;
}

$result = json_decode($response, true);
if ($result === null || !isset($result['text'])) {
    echo json_encode(['success' => false, 'error' => 'Unexpected response from Whisper']);
    exit;
}

$text = trim($result['text']);

echo json_encode([
    'success' => true,
    'text' => $text,
    'title' => $title,
    'duration' => $duration,
    'duration_formatted' => gmdate($duration >= 3600 ? 'H:i:s' : 'i:s', $duration),
    'language' => $language,
    'audio_size_mb' => $file_mb,
    'word_count' => str_word_count($text)
]);
