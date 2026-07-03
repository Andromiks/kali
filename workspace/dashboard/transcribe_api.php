<?php
require_once __DIR__ . '/includes/settings_manager.php';
$_smcfg_w7 = sm_load_config();

/**
 * Voice transcription API endpoint
 * Receives audio from browser, converts with ffmpeg, sends to
 * Whisper ASR Docker container on host PC (127.0.0.1:6000)
 */

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'POST required']);
    exit;
}

if (!isset($_FILES['audio'])) {
    echo json_encode(['success' => false, 'error' => 'No audio file']);
    exit;
}

$audio = $_FILES['audio'];

if ($audio['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['success' => false, 'error' => 'Upload failed: code ' . $audio['error']]);
    exit;
}

// Save uploaded file
$upload_dir = '/tmp/voice_transcribe/';
if (!is_dir($upload_dir)) {
    mkdir($upload_dir, 0755, true);
}

$ext = pathinfo($audio['name'], PATHINFO_EXTENSION) ?: 'webm';
$temp_file = $upload_dir . uniqid('voice_') . '.' . $ext;
move_uploaded_file($audio['tmp_name'], $temp_file);

// Send to Whisper ASR Docker on host PC
$ch = curl_init(rtrim($_smcfg_w7['services']['whisper_asr']['base_url'] ?? 'http://127.0.0.1:6000', '/') . '/asr?task=transcribe&language=en&output=json');
$cfile = new CURLFile($temp_file, 'audio/wav', 'audio_file');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => ['audio_file' => $cfile],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 30,
    CURLOPT_CONNECTTIMEOUT => 5,
]);
$response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curl_error = curl_error($ch);
curl_close($ch);

// Cleanup — keep last recording for debugging
@copy($temp_file, $upload_dir . 'last_recording.wav');
@unlink($temp_file);

if ($response === false || $http_code !== 200) {
    echo json_encode([
        'success' => false,
        'error' => $curl_error ?: 'Whisper ASR server error (is Docker container running?)'
    ]);
    exit;
}

$result = json_decode($response, true);
if ($result !== null && isset($result['text'])) {
    $text = trim($result['text']);
    echo json_encode([
        'success' => true,
        'text' => $text,
        'language' => $result['language'] ?? 'en',
        'duration' => 0
    ]);
} else {
    echo json_encode([
        'success' => false,
        'error' => 'Unexpected response from Whisper ASR'
    ]);
}
