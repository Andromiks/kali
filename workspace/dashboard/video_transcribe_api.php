Ki<?php
/**
 * Video Transcription API
 * Accepts uploaded video files, extracts audio with ffmpeg, transcribes via Whisper Docker.
 * 
 * POST /video_transcribe_api.php
 *   multipart/form-data with 'video_file' field
 *   Returns: {"success": true, "text": "...", "filename": "...", "duration": 123, ...}
 */
require_once 'config.php';
requireLogin();

header('Content-Type: application/json');

$WHISPER_URL = ($_smcfg_w7['services']['whisper_asr']['base_url'] ?? 'http://127.0.0.1:6000');
$TEMP_DIR = '/tmp/video_transcribe/';
$MAX_FILE_SIZE = 500 * 1024 * 1024; // 500MB
$MAX_DURATION = 3600; // 1 hour

if (!is_dir($TEMP_DIR)) {
    mkdir($TEMP_DIR, 0777, true);
}

// Clean old temp files (older than 1 hour)
foreach (glob("$TEMP_DIR*") as $f) {
    if (is_file($f) && filemtime($f) < time() - 3600) {
        @unlink($f);
    }
}

// === POST: transcribe uploaded video ===
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'POST required']);
    exit;
}

// Check for base64 upload (from chat2.php JSON approach)
$jsonInput = json_decode(file_get_contents('php://input'), true);
if ($jsonInput && !empty($jsonInput['file_base64'])) {
    $fileData = base64_decode($jsonInput['file_base64']);
    $filename = $jsonInput['filename'] ?? 'video.mp4';
    $fileSize = strlen($fileData);
} elseif (!empty($_FILES['video_file'])) {
    $file = $_FILES['video_file'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'error' => 'Upload error: ' . $file['error']]);
        exit;
    }
    $fileData = file_get_contents($file['tmp_name']);
    $filename = $file['name'];
    $fileSize = $file['size'];
} else {
    echo json_encode(['success' => false, 'error' => 'No video file provided']);
    exit;
}

if ($fileSize > $MAX_FILE_SIZE) {
    $mb = round($fileSize / 1024 / 1024);
    echo json_encode(['success' => false, 'error' => "File too large ({$mb}MB). Max is " . ($MAX_FILE_SIZE / 1024 / 1024) . "MB"]);
    exit;
}

// Save to temp
$ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION)) ?: 'mp4';
$videoId = uniqid('vid_');
$videoPath = "$TEMP_DIR{$videoId}.{$ext}";
file_put_contents($videoPath, $fileData);
unset($fileData); // free memory

// Get duration with ffprobe
$escaped = escapeshellarg($videoPath);
$durationStr = trim(shell_exec("ffprobe -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 $escaped 2>/dev/null") ?? '');
$duration = (int)floatval($durationStr);

if ($duration > $MAX_DURATION) {
    @unlink($videoPath);
    $mins = round($duration / 60);
    echo json_encode(['success' => false, 'error' => "Video is {$mins} minutes — max is " . round($MAX_DURATION / 60) . " minutes"]);
    exit;
}

// Extract audio as WAV (16kHz mono for Whisper)
$wavPath = "$TEMP_DIR{$videoId}.wav";
$escapedWav = escapeshellarg($wavPath);
$ffmpegCmd = "ffmpeg -i $escaped -ar 16000 -ac 1 -vn -y $escapedWav 2>&1";
$ffmpegOut = shell_exec($ffmpegCmd);

@unlink($videoPath); // done with video file

if (!file_exists($wavPath)) {
    echo json_encode([
        'success' => false,
        'error' => 'Failed to extract audio from video',
        'detail' => substr($ffmpegOut ?? '', -500)
    ]);
    exit;
}

$audioSize = filesize($wavPath);
$audioMb = round($audioSize / 1024 / 1024, 1);

// Send to Whisper Docker
$whisperEndpoint = "$WHISPER_URL/asr?task=transcribe&language=en&output=json";
$ch = curl_init($whisperEndpoint);
$cfile = new CURLFile($wavPath, 'audio/wav', 'audio_file');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => ['audio_file' => $cfile],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 300,
    CURLOPT_CONNECTTIMEOUT => 5,
]);
$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlError = curl_error($ch);
curl_close($ch);

@unlink($wavPath); // cleanup

if ($response === false || $httpCode !== 200) {
    echo json_encode([
        'success' => false,
        'error' => $curlError ?: "Whisper returned HTTP $httpCode (is Docker container running?)"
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
    'filename' => $filename,
    'duration' => $duration,
    'duration_formatted' => $duration > 0 ? gmdate($duration >= 3600 ? 'H:i:s' : 'i:s', $duration) : 'unknown',
    'audio_size_mb' => $audioMb,
    'word_count' => str_word_count($text),
    'file_size_mb' => round($fileSize / 1024 / 1024, 1)
]);
