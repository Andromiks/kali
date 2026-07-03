#!/usr/bin/env php
<?php
/**
 * CLI wrapper for Task Model Routing
 * Allows Kali to call task-specific models from any context (cron, Telegram, OpenClaw tools).
 *
 * Usage:
 *   php task_model_call.php --task=coding --prompt="Write a Python function to sort a list"
 *   php task_model_call.php --task=screen_reading --image=/path/to/screenshot.png --prompt="What's on screen?"
 *   php task_model_call.php --task=image_analysis --image=/path/to/photo.jpg
 *   php task_model_call.php --list   (show configured task models and their status)
 *
 * Output: JSON with {success, response, model, tokens, duration}
 */

require_once __DIR__ . '/includes/task_router.php';

// Parse CLI arguments
$options = getopt('', ['task:', 'prompt:', 'image:', 'list', 'help']);

if (isset($options['help']) || ($argc ?? 0) < 2) {
    fwrite(STDERR, "Task Model Router CLI\n\n");
    fwrite(STDERR, "Usage:\n");
    fwrite(STDERR, "  php task_model_call.php --task=<type> --prompt=\"<text>\" [--image=<path>]\n");
    fwrite(STDERR, "  php task_model_call.php --list\n\n");
    fwrite(STDERR, "Task types: screen_reading, coding, image_analysis, custom_1\n\n");
    fwrite(STDERR, "Examples:\n");
    fwrite(STDERR, "  php task_model_call.php --task=coding --prompt=\"Debug this Python error: IndexError\"\n");
    fwrite(STDERR, "  php task_model_call.php --task=screen_reading --image=/tmp/screen.png --prompt=\"What do you see?\"\n");
    fwrite(STDERR, "  php task_model_call.php --list\n");
    exit(1);
}

// --list: show configured task models
if (isset($options['list'])) {
    $slots = getTaskModelSlots();
    $output = [];

    foreach ($slots as $type => $slot) {
        $status = 'disabled';
        $available = false;

        if ($slot['enabled'] && !empty($slot['model'])) {
            $host = ($slot['source'] === 'local') ? LOCAL_OLLAMA : HOST_OLLAMA;
            $available = isModelAvailable($slot['model'], $host);
            $status = $available ? 'ready' : 'unavailable';
        }

        $output[$type] = [
            'model'     => $slot['model'] ?: '(none)',
            'source'    => $slot['source'],
            'enabled'   => $slot['enabled'],
            'status'    => $status,
            'available' => $available,
        ];
    }

    echo json_encode($output, JSON_PRETTY_PRINT) . "\n";
    exit(0);
}

// Validate task type
$taskType = $options['task'] ?? '';
if (!in_array($taskType, TASK_TYPES)) {
    fwrite(STDERR, "Error: Invalid task type '{$taskType}'. Must be one of: " . implode(', ', TASK_TYPES) . "\n");
    exit(1);
}

// Build prompt
$prompt = $options['prompt'] ?? '';
$imagePath = $options['image'] ?? '';
$callOptions = [];

if (!empty($imagePath)) {
    if (!file_exists($imagePath)) {
        fwrite(STDERR, "Error: Image file not found: {$imagePath}\n");
        exit(1);
    }
    $imageData = file_get_contents($imagePath);
    $callOptions['images'] = [base64_encode($imageData)];

    if (empty($prompt)) {
        $prompt = 'Describe this image in detail. If there is text, read it exactly.';
    }
}

if (empty($prompt)) {
    fwrite(STDERR, "Error: --prompt is required (or --image for vision tasks)\n");
    exit(1);
}

// Call the task model
$result = callTaskModel($taskType, $prompt, $callOptions);

echo json_encode($result, JSON_PRETTY_PRINT) . "\n";
exit($result['success'] ? 0 : 1);
