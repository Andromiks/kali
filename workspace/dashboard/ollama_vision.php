<?php
/**
 * Ollama Vision API - Direct image+text to vision models
 * Sends base64 images directly to Ollama /api/chat for models like qwen3-vl, llava, llama3.2-vision
 */
require_once 'config.php';
requireLogin();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'POST only']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$message = $input['message'] ?? 'What do you see in this image?';
$image_path = $input['image_path'] ?? '';
$model = $input['model'] ?? 'qwen3-vl:8b';

if (empty($image_path) || !file_exists($image_path)) {
    echo json_encode(['success' => false, 'error' => 'Image not found: ' . $image_path]);
    exit;
}

$image_data = file_get_contents($image_path);
if ($image_data === false) {
    echo json_encode(['success' => false, 'error' => 'Could not read image file']);
    exit;
}
$base64_image = base64_encode($image_data);

$is_cloud = strpos($model, ':cloud') !== false;
require_once __DIR__ . '/includes/settings_manager.php';
$_cfg = sm_load_config();
$_host_url = $_cfg['ai_providers']['ollama_host']['base_url'] ?? 'http://127.0.0.1:11434';
$ollama_host = $is_cloud ? 'http://127.0.0.1:11434' : $_host_url;
$model = preg_replace('/^ollama\//', '', $model);

// Load context size from settings
$settings_file = __DIR__ . '/settings.json';
$num_ctx = 4096;
if (file_exists($settings_file)) {
    $s = json_decode(file_get_contents($settings_file), true);
    if (!empty($s['context_size'])) $num_ctx = (int)$s['context_size'];
}

$payload = json_encode([
    'model' => $model,
    'messages' => [
        ['role' => 'user', 'content' => $message, 'images' => [$base64_image]]
    ],
    'stream' => false,
    'options' => ['num_ctx' => $num_ctx]
]);

$context = stream_context_create([
    'http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\n",
        'content' => $payload,
        'timeout' => 120,
        'ignore_errors' => true,
    ]
]);

$response = @file_get_contents("{$ollama_host}/api/chat", false, $context);

$http_code = 0;
if (isset($http_response_header)) {
    foreach ($http_response_header as $header) {
        if (preg_match('/HTTP\/\d\.\d\s+(\d+)/', $header, $m)) {
            $http_code = (int)$m[1];
        }
    }
}

if ($response === false) {
    echo json_encode(['success' => false, 'error' => "Connection failed to {$ollama_host}"]);
    exit;
}

if ($http_code !== 200) {
    echo json_encode(['success' => false, 'error' => "Ollama returned HTTP {$http_code}", 'details' => $response]);
    exit;
}

$result = json_decode($response, true);
if (!$result || !isset($result['message']['content'])) {
    echo json_encode(['success' => false, 'error' => 'Unexpected response from Ollama', 'raw' => $response]);
    exit;
}

echo json_encode([
    'success' => true,
    'response' => $result['message']['content'],
    'model' => $model,
    'tokens' => $result['eval_count'] ?? 0,
    'duration' => round(($result['total_duration'] ?? 0) / 1e9, 1)
]);
