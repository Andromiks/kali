#!/usr/bin/env php
<?php
/**
 * YouTube Transcription Bridge (background process)
 * Called by chat.php when a YouTube URL is detected.
 * Downloads audio, transcribes via Whisper, then sends enriched message to OpenClaw bridge.
 * 
 * Usage: php youtube_bridge.php <url> <original_message> <session_id>
 */

$yt_url = $argv[1] ?? '';
$original_message = $argv[2] ?? '';
$session_id = $argv[3] ?? '';

if (empty($yt_url) || empty($session_id)) {
    error_log("YT_BRIDGE: Missing arguments");
    exit(1);
}

error_log("YT_BRIDGE: Starting — URL={$yt_url}, session={$session_id}");

// === YouTube transcription (same logic as youtube_api.php) ===
$WHISPER_URL = ($_smcfg_w7['services']['whisper_asr']['base_url'] ?? 'http://127.0.0.1:6000');
$YT_DLP = '/usr/local/bin/yt-dlp';
$TEMP_DIR = '/tmp/youtube_transcribe/';
$MAX_DURATION = 3600;

if (!is_dir($TEMP_DIR)) {
    mkdir($TEMP_DIR, 0755, true);
}

// Step 1: Get video info
$escaped_url = escapeshellarg($yt_url);
$info_cmd = "$YT_DLP --no-download --no-warnings --print title --print duration $escaped_url 2>/dev/null";
$info_output = shell_exec($info_cmd);
$info_lines = array_values(array_filter(explode("\n", trim($info_output)), function($line) {
    return strlen(trim($line)) > 0;
}));

$title = 'Unknown';
$duration = 0;

if (count($info_lines) >= 2) {
    $title = $info_lines[0];
    $duration = (int)($info_lines[1] ?? 0);
}

error_log("YT_BRIDGE: Video info — title={$title}, duration={$duration}s");

if ($duration > $MAX_DURATION) {
    $enriched = "(YouTube video too long: " . round($duration/60) . " min, max " . round($MAX_DURATION/60) . " min)\n\n{$original_message}";
    sendToBridge($enriched, $session_id);
    exit;
}

// Step 2: Download audio
$audio_id = uniqid('yt_');
$audio_file = "$TEMP_DIR{$audio_id}.wav";
$escaped_output = escapeshellarg("$TEMP_DIR{$audio_id}");

$dl_cmd = "$YT_DLP -x --audio-format wav --audio-quality 0 "
        . "--no-playlist --no-warnings "
        . "-o {$escaped_output}.%(ext)s $escaped_url 2>&1";

error_log("YT_BRIDGE: Downloading audio...");
$dl_output = shell_exec($dl_cmd);

if (!file_exists($audio_file)) {
    $found = glob("$TEMP_DIR{$audio_id}.*");
    if (!empty($found)) {
        $src = $found[0];
        $escaped_src = escapeshellarg($src);
        $escaped_wav = escapeshellarg($audio_file);
        shell_exec("ffmpeg -i $escaped_src -ar 16000 -ac 1 -y $escaped_wav 2>&1");
        @unlink($src);
    }
}

if (!file_exists($audio_file)) {
    error_log("YT_BRIDGE: Download failed");
    $enriched = "(YouTube audio download failed)\n\n{$original_message}";
    sendToBridge($enriched, $session_id);
    exit;
}

$file_mb = round(filesize($audio_file) / 1024 / 1024, 1);
error_log("YT_BRIDGE: Audio downloaded — {$file_mb}MB");

// Step 3: Send to Whisper
$escaped_lang = urlencode('en');
$whisper_endpoint = "$WHISPER_URL/asr?task=transcribe&language=$escaped_lang&output=json";

error_log("YT_BRIDGE: Sending to Whisper...");
$ch = curl_init($whisper_endpoint);
$cfile = new CURLFile($audio_file, 'audio/wav', 'audio_file');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => ['audio_file' => $cfile],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 300,
    CURLOPT_CONNECTTIMEOUT => 5,
]);
$response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curl_error = curl_error($ch);
curl_close($ch);

@unlink($audio_file);

if ($response === false || $http_code !== 200) {
    error_log("YT_BRIDGE: Whisper failed — HTTP {$http_code}, error: " . ($curl_error ?: 'unknown'));
    $enriched = "(YouTube transcription failed: Whisper error)\n\n{$original_message}";
    sendToBridge($enriched, $session_id);
    exit;
}

$result = json_decode($response, true);
if (!isset($result['text'])) {
    error_log("YT_BRIDGE: Whisper returned unexpected response");
    $enriched = "(YouTube transcription failed: unexpected Whisper response)\n\n{$original_message}";
    sendToBridge($enriched, $session_id);
    exit;
}

$transcript = trim($result['text']);
$word_count = str_word_count($transcript);
$duration_fmt = gmdate($duration >= 3600 ? 'H:i:s' : 'i:s', $duration);

error_log("YT_BRIDGE: Transcription complete — {$word_count} words");

// Truncate very long transcripts
if (strlen($transcript) > 15000) {
    $transcript = substr($transcript, 0, 15000) . "\n\n[Transcript truncated — full video is {$word_count} words]";
}

$enriched = "[YouTube Transcript: {$title} ({$duration_fmt}, {$word_count} words)]\n{$transcript}\n[End YouTube Transcript]\n\n{$original_message}";

sendToBridge($enriched, $session_id);
error_log("YT_BRIDGE: Done — sent to bridge");

// === Helper: send enriched message to OpenClaw bridge ===
function sendToBridge($message, $session_id) {
    $msg_escaped = escapeshellarg($message);
    $bridge_script = __DIR__ . '/openclaw_bridge_fixed.sh';
    $cmd = "{$bridge_script} {$msg_escaped} {$session_id} > /dev/null 2>&1";
    shell_exec($cmd);
}
