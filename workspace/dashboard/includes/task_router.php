<?php
require_once __DIR__ . '/settings_manager.php';
$_smcfg_w7 = sm_load_config();

/**
 * Task Model Routing Engine
 * Routes vision, coding, and other tasks to dedicated Ollama models.
 * Falls back to the Default Model when a task slot is disabled or unavailable.
 */

// Ollama server URLs
define('LOCAL_OLLAMA', 'http://127.0.0.1:11434');
define('HOST_OLLAMA', ($_smcfg_w7['ai_providers']['ollama_host']['base_url'] ?? 'http://127.0.0.1:11434'));

// Valid task types
define('TASK_TYPES', ['coding', 'image_analysis', 'custom_1']);

// Settings file path
define('TASK_ROUTER_SETTINGS_FILE', __DIR__ . '/../settings.json');

// Per-request cache for model availability
$_taskRouterCache = [];

/**
 * Get all task slot configurations from settings.json.
 *
 * @return array<string, array{model: string, source: string, enabled: bool}>
 */
function getTaskModelSlots(): array {
    $defaults = [
        'coding'         => ['model' => '', 'source' => 'host', 'enabled' => false],
        'image_analysis' => ['model' => '', 'source' => 'host', 'enabled' => false],
        'custom_1'       => ['model' => '', 'source' => 'host', 'enabled' => false],
    ];

    if (!file_exists(TASK_ROUTER_SETTINGS_FILE)) {
        return $defaults;
    }

    $settings = json_decode(file_get_contents(TASK_ROUTER_SETTINGS_FILE), true);
    if (!$settings || !isset($settings['task_models'])) {
        return $defaults;
    }

    $slots = [];
    foreach ($defaults as $type => $default) {
        $slot = $settings['task_models'][$type] ?? [];
        $slots[$type] = [
            'model'   => $slot['model'] ?? $default['model'],
            'source'  => in_array($slot['source'] ?? '', ['local', 'host']) ? $slot['source'] : $default['source'],
            'enabled' => !empty($slot['enabled']),
        ];
    }

    return $slots;
}


/**
 * Get the list of models available on an Ollama server (cached per-request).
 *
 * @param string $host Ollama server URL
 * @return array List of model name strings
 */
function _getOllamaModels(string $host): array {
    global $_taskRouterCache;
    $cacheKey = 'models_' . $host;

    if (isset($_taskRouterCache[$cacheKey])) {
        return $_taskRouterCache[$cacheKey];
    }

    $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);
    $resp = @file_get_contents("{$host}/api/tags", false, $ctx);

    if ($resp === false) {
        error_log("TASK_ROUTER: Ollama server unreachable at {$host}");
        $_taskRouterCache[$cacheKey] = [];
        return [];
    }

    $data = json_decode($resp, true);
    if (!$data || !isset($data['models'])) {
        error_log("TASK_ROUTER: Malformed response from {$host}/api/tags");
        $_taskRouterCache[$cacheKey] = [];
        return [];
    }

    $names = array_map(function ($m) {
        return $m['name'] ?? '';
    }, $data['models']);

    $_taskRouterCache[$cacheKey] = $names;
    return $names;
}

/**
 * Check if a model is available on an Ollama server.
 *
 * @param string $model Model name to check
 * @param string $host Ollama server URL
 * @return bool
 */
function isModelAvailable(string $model, string $host): bool {
    if (empty($model)) return false;

    $models = _getOllamaModels($host);
    if (empty($models)) return false;

    // Check exact match or match without tag (e.g., "qwen3-vl" matches "qwen3-vl:8b")
    foreach ($models as $name) {
        if ($name === $model) return true;
        // Match base name (before colon) if user didn't specify a tag
        if (strpos($model, ':') === false && strpos($name, $model . ':') === 0) return true;
    }

    return false;
}


/**
 * Get the default model info by reading from settings.json.
 *
 * @return array{model: string, host: string, isTaskModel: bool, source: string}
 */
function _getDefaultModelInfo(): array {
    $settings = file_exists(TASK_ROUTER_SETTINGS_FILE)
        ? (json_decode(file_get_contents(TASK_ROUTER_SETTINGS_FILE), true) ?: [])
        : [];

    $model = $settings['default_model'] ?? '';
    $source = $settings['default_source'] ?? 'host';
    $host = ($source === 'local') ? LOCAL_OLLAMA : HOST_OLLAMA;

    return [
        'model'       => $model,
        'host'        => $host,
        'isTaskModel' => false,
        'source'      => $source,
    ];
}

/**
 * Resolve the Ollama host URL from a source string.
 *
 * @param string $source 'local' or 'host'
 * @return string
 */
function _resolveHost(string $source): string {
    return ($source === 'local') ? LOCAL_OLLAMA : HOST_OLLAMA;
}

/**
 * Get the appropriate model configuration for a task type.
 * Falls back to Default_Model when the slot is disabled or the model is unavailable.
 * For image_analysis, maintains backward compatibility with legacy 'vision' key.
 *
 * @param string $taskType One of: 'coding', 'image_analysis'
 * @return array{model: string, host: string, isTaskModel: bool, source: string}
 */
function getModelForTask(string $taskType): array {
    $default = _getDefaultModelInfo();

    if (!in_array($taskType, TASK_TYPES)) {
        error_log("TASK_ROUTER: Unknown task type '{$taskType}', using default model");
        return $default;
    }

    $slots = getTaskModelSlots();
    $slot = $slots[$taskType] ?? null;

    // Image analysis backward compatibility: if task_models.image_analysis is absent,
    // check the legacy 'vision' key
    if ($taskType === 'image_analysis' && ($slot === null || empty($slot['model']))) {
        $settings = file_exists(TASK_ROUTER_SETTINGS_FILE)
            ? (json_decode(file_get_contents(TASK_ROUTER_SETTINGS_FILE), true) ?: [])
            : [];

        // Only use legacy if task_models.image_analysis is truly absent (not just empty model)
        if (!isset($settings['task_models']['image_analysis'])) {
            $vision = $settings['vision'] ?? [];
            if (!empty($vision['model'])) {
                $legacySource = $vision['source'] ?? 'host';
                $legacyHost = _resolveHost($legacySource);

                if (isModelAvailable($vision['model'], $legacyHost)) {
                    return [
                        'model'       => $vision['model'],
                        'host'        => $legacyHost,
                        'isTaskModel' => true,
                        'source'      => $legacySource,
                    ];
                }
                error_log("TASK_ROUTER: Legacy vision model '{$vision['model']}' unavailable, falling back to default");
                return $default;
            }
        }
    }

    // Slot disabled or no model configured
    if (!$slot || !$slot['enabled'] || empty($slot['model'])) {
        return $default;
    }

    $host = _resolveHost($slot['source']);

    // Check availability
    if (!isModelAvailable($slot['model'], $host)) {
        error_log("TASK_ROUTER: Task model '{$slot['model']}' for '{$taskType}' unavailable on {$host}, falling back to default");
        return $default;
    }

    return [
        'model'       => $slot['model'],
        'host'        => $host,
        'isTaskModel' => true,
        'source'      => $slot['source'],
    ];
}


/**
 * Send a prompt to a task-specific model and return the response.
 *
 * @param string $taskType The task type to route to
 * @param string $prompt The prompt to send
 * @param array $options Optional: 'images' (array of base64 strings), 'num_ctx' (int)
 * @return array{success: bool, response: string, model: string, tokens: int, duration: float}
 */
function callTaskModel(string $taskType, string $prompt, array $options = []): array {
    $resolved = getModelForTask($taskType);
    $model = $resolved['model'];
    $host = $resolved['host'];

    if (empty($model)) {
        return [
            'success'  => false,
            'response' => 'No model configured for task type: ' . $taskType,
            'model'    => '',
            'tokens'   => 0,
            'duration' => 0.0,
        ];
    }

    // Load context size from settings
    $settings = file_exists(TASK_ROUTER_SETTINGS_FILE)
        ? (json_decode(file_get_contents(TASK_ROUTER_SETTINGS_FILE), true) ?: [])
        : [];
    $numCtx = (int)($options['num_ctx'] ?? $settings['context_size'] ?? 4096);

    // Build message payload
    $message = ['role' => 'user', 'content' => $prompt];
    if (!empty($options['images'])) {
        $message['images'] = $options['images'];
    }

    $payload = json_encode([
        'model'   => $model,
        'messages' => [$message],
        'stream'  => false,
        'options' => ['num_ctx' => $numCtx],
    ]);

    error_log("TASK_ROUTER: Calling {$model} on {$host} for task '{$taskType}'");

    $ch = curl_init("{$host}/api/chat");
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 180,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response === false || $httpCode !== 200) {
        $errMsg = $curlError ?: "HTTP {$httpCode}";
        error_log("TASK_ROUTER: Call to {$model} failed — {$errMsg}");
        return [
            'success'  => false,
            'response' => "Model call failed: {$errMsg}",
            'model'    => $model,
            'tokens'   => 0,
            'duration' => 0.0,
        ];
    }

    $result = json_decode($response, true);
    if (!$result || !isset($result['message']['content'])) {
        error_log("TASK_ROUTER: Unexpected response from {$model}");
        return [
            'success'  => false,
            'response' => 'Unexpected response from model',
            'model'    => $model,
            'tokens'   => 0,
            'duration' => 0.0,
        ];
    }

    $tokens = $result['eval_count'] ?? 0;
    $duration = round(($result['total_duration'] ?? 0) / 1e9, 1);

    error_log("TASK_ROUTER: {$model} responded — {$tokens} tokens, {$duration}s");

    return [
        'success'  => true,
        'response' => trim($result['message']['content']),
        'model'    => $model,
        'tokens'   => $tokens,
        'duration' => $duration,
    ];
}


/**
 * Task type labels for message enrichment markers.
 */
define('TASK_LABELS', [
    'coding'         => 'Coding Analysis',
    'image_analysis' => 'Vision Analysis',
    'custom_1'       => 'Model Type 1',
]);

/**
 * Wrap task model output in labeled markers and append the original message.
 *
 * @param string $originalMessage The user's original message
 * @param string $taskType The task type
 * @param string $modelName The model that produced the response
 * @param string $taskResponse The task model's response text
 * @return string Enriched message with markers
 */
function enrichMessage(string $originalMessage, string $taskType, string $modelName, string $taskResponse): string {
    $label = TASK_LABELS[$taskType] ?? ucfirst(str_replace('_', ' ', $taskType));

    return "[{$label} by {$modelName}]\n{$taskResponse}\n[End {$label}]\n\n{$originalMessage}";
}

/**
 * Detect if a message has coding intent based on keyword/pattern matching.
 *
 * @param string $message The user's message
 * @return bool
 */
function hasCodingIntent(string $message): bool {
    // Check for code blocks
    if (strpos($message, '```') !== false) return true;

    $lower = strtolower($message);
    $keywords = [
        'write code', 'debug', 'fix this code', 'fix the code', 'fix this bug',
        'implement', 'refactor', 'write a function', 'write a class',
        'code review', 'pull request', 'syntax error', 'compile error',
        'write a script', 'programming', 'write me a',
    ];

    foreach ($keywords as $kw) {
        if (strpos($lower, $kw) !== false) return true;
    }

    return false;
}
