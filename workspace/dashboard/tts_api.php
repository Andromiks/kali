<?php
require_once __DIR__ . '/includes/settings_manager.php';
$_smcfg_w7 = sm_load_config();

/**
 * Kali Text-to-Speech API — Piper + XTTS v2
 * 
 * Supports two TTS engines:
 *   - Piper: Fast local neural TTS (on VM)
 *   - XTTS: Natural human-like voice via Docker on host PC (GPU accelerated)
 * 
 * POST /tts_api.php
 *   Body: {"text": "Hello", "engine": "xtts", "voice": "en_US-amy-medium", "speed": 1.0}
 *   Returns: WAV audio file
 * 
 * GET /tts_api.php?action=voices
 *   Returns: JSON list of available voices
 * 
 * GET /tts_api.php?action=settings
 *   Returns: Current voice settings from settings.json
 * 
 * POST /tts_api.php  (action=set_engine in body)
 *   Body: {"action": "set_engine", "engine": "xtts"}
 *   Returns: JSON success
 */

session_start();

$voices_dir = __DIR__ . '/voices';
$settings_file = __DIR__ . '/settings.json';
$cache_dir = '/tmp/kali_tts_cache';

// XTTS Docker config — host PC
$XTTS_HOST = (parse_url($_smcfg_w7['services']['embeddings']['base_url'] ?? 'http://127.0.0.1', PHP_URL_SCHEME).'://'.parse_url($_smcfg_w7['services']['embeddings']['base_url'] ?? 'http://127.0.0.1', PHP_URL_HOST));
$XTTS_PORT = 6100;
$XTTS_URL = "$XTTS_HOST:$XTTS_PORT";

// Piper voice metadata
$VOICE_META = [
    'en_US-lessac-medium' => [
        'name' => 'Lessac',
        'accent' => 'US English',
        'gender' => 'Female',
        'quality' => 'Medium',
        'description' => 'Clear, natural American female voice',
        'sample_rate' => 22050
    ],
    'en_US-lessac-high' => [
        'name' => 'Lessac HD',
        'accent' => 'US English',
        'gender' => 'Female',
        'quality' => 'High',
        'description' => 'Premium quality American female voice',
        'sample_rate' => 22050
    ],
    'en_US-amy-medium' => [
        'name' => 'Amy',
        'accent' => 'US English',
        'gender' => 'Female',
        'quality' => 'Medium',
        'description' => 'Warm, friendly American female voice',
        'sample_rate' => 22050
    ],
    'en_GB-jenny_dioco-medium' => [
        'name' => 'Jenny',
        'accent' => 'UK English (Irish)',
        'gender' => 'Female',
        'quality' => 'Medium',
        'description' => 'Soft, warm British-Irish female voice',
        'sample_rate' => 22050
    ],
    'en_GB-alba-medium' => [
        'name' => 'Alba',
        'accent' => 'UK English (Scottish)',
        'gender' => 'Female',
        'quality' => 'Medium',
        'description' => 'Elegant British female voice with Scottish tone',
        'sample_rate' => 22050
    ],
    'en_GB-cori-medium' => [
        'name' => 'Cori',
        'accent' => 'UK English',
        'gender' => 'Female',
        'quality' => 'Medium',
        'description' => 'Refined, articulate British female voice',
        'sample_rate' => 22050
    ]
];

// Ensure cache directory exists
if (!is_dir($cache_dir)) {
    mkdir($cache_dir, 0755, true);
}

// Clean old cache files (older than 1 hour)
foreach (glob("$cache_dir/*.wav") as $f) {
    if (filemtime($f) < time() - 3600) {
        @unlink($f);
    }
}

// Load voice settings from settings.json
function getVoiceSettings() {
    global $settings_file;
    $defaults = [
        'enabled' => true,
        'engine' => 'piper',
        'voice' => 'en_US-lessac-medium',
        'speed' => 1.0,
        'sentence_pause' => 0.3,
        'clean_mode' => true
    ];
    
    if (file_exists($settings_file)) {
        $settings = json_decode(file_get_contents($settings_file), true);
        $voice = $settings['voice'] ?? [];
        return array_merge($defaults, $voice);
    }
    return $defaults;
}

// Save engine preference to settings.json
function saveEngine($engine) {
    global $settings_file;
    $settings = [];
    if (file_exists($settings_file)) {
        $settings = json_decode(file_get_contents($settings_file), true) ?: [];
    }
    if (!isset($settings['voice'])) {
        $settings['voice'] = [];
    }
    $settings['voice']['engine'] = $engine;
    file_put_contents($settings_file, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

// Clean text for speech (shared by both engines)
function cleanTextForSpeech($text) {
    $text = preg_replace('/\*\*([^*]+)\*\*/', '$1', $text);
    $text = preg_replace('/\*([^*]+)\*/', '$1', $text);
    $text = preg_replace('/`[^`]+`/', '', $text);
    $text = preg_replace('/```[\s\S]*?```/', '', $text);
    $text = preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $text);
    $text = preg_replace('/^#+\s*/m', '', $text);
    $text = preg_replace('/^[-*]\s+/m', '', $text);
    $text = preg_replace('/MEDIA:\/[^\s]+\s*/i', '', $text);
    $text = preg_replace('/[\x{1F300}-\x{1F9FF}\x{2600}-\x{26FF}\x{2700}-\x{27BF}]/u', '', $text);
    $text = preg_replace('/\s+/', ' ', $text);
    return trim($text);
}

// Generate speech via XTTS Docker on host PC
function generateXTTS($text, $language = 'en') {
    global $XTTS_URL, $cache_dir;
    
    // Cache check
    $hash = md5($text . 'xtts' . $language);
    $output_file = "$cache_dir/xtts_$hash.wav";
    if (file_exists($output_file)) {
        return $output_file;
    }
    
    // The coqui-ai/xtts-streaming-server exposes /tts_to_audio
    // POST JSON: {text, speaker_wav, language}
    // speaker_wav is a path on the server — we use the default sample
    $payload = json_encode([
        'text' => $text,
        'speaker_wav' => 'default.wav',
        'language' => $language
    ]);
    
    $ch = curl_init("$XTTS_URL/tts_to_audio");
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $content_type = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $curl_error = curl_error($ch);
    curl_close($ch);
    
    if ($response === false || $http_code !== 200) {
        return ['error' => $curl_error ?: "XTTS server error (HTTP $http_code). Is Docker container running?"];
    }
    
    // Check if response is audio (not JSON error)
    if (strpos($content_type, 'audio') === false && strpos($content_type, 'octet') === false) {
        $err = json_decode($response, true);
        return ['error' => $err['detail'] ?? 'XTTS returned non-audio response'];
    }
    
    // Save to cache
    file_put_contents($output_file, $response);
    return $output_file;
}

// Generate speech via Piper (local)
function generatePiper($text, $voice_id, $speed, $pause) {
    global $voices_dir, $cache_dir;
    
    $model_path = "$voices_dir/$voice_id.onnx";
    if (!file_exists($model_path)) {
        return ['error' => "Voice model not found: $voice_id"];
    }
    
    $length_scale = max(0.5, min(2.0, 1.0 / $speed));
    $hash = md5($text . $voice_id . $speed);
    $output_file = "$cache_dir/tts_$hash.wav";
    
    if (file_exists($output_file)) {
        return $output_file;
    }
    
    $escaped_model = escapeshellarg($model_path);
    $escaped_output = escapeshellarg($output_file);
    $escaped_length = escapeshellarg(number_format($length_scale, 2));
    $escaped_pause = escapeshellarg(number_format($pause, 2));
    
    $cmd = "echo " . escapeshellarg($text) . " | python3 -m piper"
         . " --model $escaped_model"
         . " --length-scale $escaped_length"
         . " --sentence-silence $escaped_pause"
         . " --output_file $escaped_output 2>&1";
    
    $result = shell_exec($cmd);
    
    if (!file_exists($output_file)) {
        return ['error' => 'Piper TTS generation failed', 'detail' => $result];
    }
    
    return $output_file;
}

// === Handle GET requests ===
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Content-Type: application/json');
    
    $action = $_GET['action'] ?? '';
    
    if ($action === 'voices') {
        global $VOICE_META;
        $available = [];
        
        foreach ($VOICE_META as $id => $meta) {
            $onnx = "$voices_dir/$id.onnx";
            if (file_exists($onnx)) {
                $meta['id'] = $id;
                $meta['size_mb'] = round(filesize($onnx) / 1024 / 1024, 1);
                $meta['installed'] = true;
                $available[] = $meta;
            }
        }
        
        echo json_encode(['success' => true, 'voices' => $available]);
        exit;
    }
    
    if ($action === 'settings') {
        echo json_encode(['success' => true, 'voice' => getVoiceSettings()]);
        exit;
    }
    
    // Check if XTTS Docker is reachable
    if ($action === 'xtts_status') {
        global $XTTS_URL;
        $ch = curl_init("$XTTS_URL/");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($ch);
        curl_close($ch);
        
        $online = ($http_code > 0 && $curl_error === '');
        echo json_encode([
            'success' => true,
            'online' => $online,
            'url' => $XTTS_URL,
            'http_code' => $http_code,
            'error' => $online ? null : ($curl_error ?: 'Server not responding')
        ]);
        exit;
    }
    
    echo json_encode(['success' => false, 'error' => 'Unknown action']);
    exit;
}

// === Handle POST — generate speech ===
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    
    $text = trim($input['text'] ?? '');
    if (empty($text)) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'No text provided']);
        exit;
    }
    
    // Get voice settings (can be overridden per-request)
    $vs = getVoiceSettings();
    $engine = $input['engine'] ?? $vs['engine'];
    $voice_id = $input['voice'] ?? $vs['voice'];
    $speed = floatval($input['speed'] ?? $vs['speed']);
    $pause = floatval($input['sentence_pause'] ?? $vs['sentence_pause']);
    $clean = $input['clean_mode'] ?? $vs['clean_mode'];
    
    // Clean text for speech
    if ($clean) {
        $text = cleanTextForSpeech($text);
    }
    
    if (empty($text)) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Text is empty after cleaning']);
        exit;
    }
    
    // Truncate very long text
    if (strlen($text) > 2000) {
        $text = substr($text, 0, 2000) . '...';
    }
    
    // Route to the right engine
    error_log("TTS request — engine: $engine (from " . (isset($input['engine']) ? 'request' : 'settings') . ")");
    if ($engine === 'xtts') {
        $result = generateXTTS($text);
        
        if (is_array($result) && isset($result['error'])) {
            // XTTS failed — fall back to Piper
            error_log("XTTS failed: " . $result['error'] . " — falling back to Piper");
            header('X-TTS-Fallback-Reason: ' . $result['error']);
            $result = generatePiper($text, $voice_id, $speed, $pause);
            
            if (is_array($result) && isset($result['error'])) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => $result['error'], 'detail' => $result['detail'] ?? '']);
                exit;
            }
            
            // Return with fallback header
            header('X-TTS-Engine: piper-fallback');
        } else {
            header('X-TTS-Engine: xtts');
        }
    } else {
        // Piper engine
        $result = generatePiper($text, $voice_id, $speed, $pause);
        
        if (is_array($result) && isset($result['error'])) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => $result['error'], 'detail' => $result['detail'] ?? '']);
            exit;
        }
        
        header('X-TTS-Engine: piper');
    }
    
    // Return the WAV file
    $output_file = $result;
    $filesize = filesize($output_file);
    header('Content-Type: audio/wav');
    header('Content-Length: ' . $filesize);
    header('Cache-Control: public, max-age=3600');
    header('X-TTS-Voice: ' . ($engine === 'xtts' ? 'xtts-v2' : $voice_id));
    header('X-TTS-Speed: ' . $speed);
    readfile($output_file);
    exit;
}
