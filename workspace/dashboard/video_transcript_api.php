<?php
// KALI Video Transcript API — Downloads video, transcribes with whisper
header('Content-Type: application/json');
session_start();
require_once 'auth.php';

$input = json_decode(file_get_contents('php://input'), true);
$url   = $input['url'] ?? '';
$title = $input['title'] ?? 'video';

if (empty($url)) {
    echo json_encode(['status' => 'error', 'message' => 'No URL provided']);
    exit;
}

// Sanitize title
$safeTitle = preg_replace('/[^a-zA-Z0-9_-]/', '_', $title);
$safeTitle = substr($safeTitle, 0, 50);
$tmpDir = "/tmp/kali_transcript_{$safeTitle}_" . time();
mkdir($tmpDir, 0777, true);

// Run yt-dlp + whisper in background
$script = "#!/bin/bash
cd {$tmpDir}
yt-dlp -x --audio-format wav -o 'audio.%(ext)s' " . escapeshellarg($url) . " 2>&1
if [ -f audio.wav ]; then
    whisper audio.wav --model base --language en --output_format txt --output_dir . 2>&1
    # Copy transcript to knowledge
    cp audio.txt /home/kali/Desktop/KNOWLEDGE/youtube/ 2>/dev/null
fi
";
$scriptFile = "{$tmpDir}/transcribe.sh";
file_put_contents($scriptFile, $script);
chmod($scriptFile, 0755);

// Run in background
$cmd = "nohup bash {$scriptFile} > {$tmpDir}/log.txt 2>&1 &";
shell_exec($cmd);

echo json_encode([
    'status' => 'processing',
    'tmp_dir' => $tmpDir,
    'message' => 'Transcript is being generated. Check back in 2-5 minutes.'
]);
