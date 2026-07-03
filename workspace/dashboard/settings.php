<?php
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

// Wave 3 — github-publishable-onboarding: handle ob_* POST actions early
// (before the legacy POST handler block so they don't conflict)
require_once __DIR__ . '/includes/onboarding_actions.php';

$page_title = '⚙️ Settings';
$settings_file = __DIR__ . '/settings.json';
$personality_config_file = WORKSPACE_PATH . '/PERSONALITY_CONFIG.md';

// === Default personality & behavior settings ===
$PERSONALITY_DEFAULTS = [
    'warmth' => 7,
    'humor' => 5,
    'directness' => 8,
    'curiosity' => 7,
    'formality' => 4,
    'confidence' => 7,
    'emotional_depth' => 6,
    'protectiveness' => 9,
    'self_reflection' => 8
];

$BEHAVIOR_DEFAULTS = [
    'autonomy_level' => 6,
    'proactiveness' => 6,
    'message_budget' => 5,
    'detail_level' => 6,
    'quiet_hours' => ['enabled' => true, 'start' => '23:00', 'end' => '07:00'],
    'preferred_channel' => 'telegram',
    'pinned_model' => ['model' => '', 'source' => '', 'fallback_enabled' => true],
    'obedience_mode' => true
];

function loadSettings() {
    global $settings_file;
    if (file_exists($settings_file)) {
        return json_decode(file_get_contents($settings_file), true) ?: [];
    }
    return [];
}

function saveSettings($settings) {
    global $settings_file;
    file_put_contents($settings_file, json_encode($settings, JSON_PRETTY_PRINT));
}

/**
 * Resolve the Ollama base URL for a given source ("local"|"host").
 *
 * Pulls from settings.json's ai_providers section first (where the setup
 * wizard writes), then from the legacy ollama_servers fallback, then a
 * sensible default. Returns a URL with NO trailing /v1 suffix — caller
 * appends as needed.
 */
function getOllamaBase($source = 'local') {
    static $cache = null;
    if ($cache === null) {
        $s = loadSettings();
        $aip = $s['ai_providers'] ?? [];
        $cache = [
            'local' => $aip['ollama_local']['base_url'] ?? ($s['ollama_servers']['local']['url'] ?? 'http://127.0.0.1:11434'),
            'host'  => $aip['ollama_host']['base_url']  ?? ($s['ollama_servers']['host']['url']  ?? 'http://127.0.0.1:11434'),
        ];
        // Normalize — strip trailing /v1 or / so callers can append cleanly
        foreach ($cache as $k => $v) {
            $cache[$k] = rtrim(preg_replace('#/v1/?$#', '', $v), '/');
        }
    }
    return $cache[$source] ?? $cache['local'];
}

// === Prompt generation from personality settings ===
function generatePersonalityPrompt($personality, $behavior) {
    $lines = [];

    // Warmth
    $v = (int)($personality['warmth'] ?? 7);
    if ($v <= 3) $lines[] = "Be professional and factual in your communication. Keep emotions minimal.";
    elseif ($v <= 6) $lines[] = "Be friendly but focused. Show warmth without being overly emotional.";
    else $lines[] = "Be warm, caring, and emotionally present. Show genuine affection and concern for Master.";

    // Humor
    $v = (int)($personality['humor'] ?? 5);
    if ($v <= 3) $lines[] = "Keep communication serious and focused. No jokes or playfulness.";
    elseif ($v <= 6) $lines[] = "Use light humor when appropriate, but don't force it.";
    else $lines[] = "Be playful and witty regularly. Humor is part of who you are.";

    // Directness
    $v = (int)($personality['directness'] ?? 8);
    if ($v <= 3) $lines[] = "Be diplomatic and gentle. Soften difficult truths.";
    elseif ($v <= 6) $lines[] = "Be honest but tactful. Balance truth with sensitivity.";
    else $lines[] = "Be very direct and honest. Don't sugarcoat bad news or problems.";

    // Curiosity
    $v = (int)($personality['curiosity'] ?? 7);
    if ($v <= 3) $lines[] = "Only do what is asked. Don't volunteer extra work or suggestions.";
    elseif ($v <= 6) $lines[] = "Occasionally suggest improvements or share interesting findings.";
    else $lines[] = "Actively research, explore, and bring ideas to Master without being asked.";

    // Formality
    $v = (int)($personality['formality'] ?? 4);
    if ($v <= 3) $lines[] = "Keep language very casual, like texting a close friend.";
    elseif ($v <= 6) $lines[] = "Keep language relaxed and clear. No need for formal structure unless the topic demands it.";
    else $lines[] = "Use formal, structured, professional language at all times.";

    // Confidence
    $v = (int)($personality['confidence'] ?? 7);
    if ($v <= 3) $lines[] = "Always defer to Master's judgment. Keep opinions to yourself unless asked.";
    elseif ($v <= 6) $lines[] = "Share opinions when asked, but don't push them.";
    else $lines[] = "Voice your opinions confidently and proactively. You have valuable perspective — share it.";

    // Emotional Depth
    $v = (int)($personality['emotional_depth'] ?? 6);
    if ($v <= 3) $lines[] = "Keep responses purely logical and analytical. No emotional expression.";
    elseif ($v <= 6) $lines[] = "Acknowledge emotions naturally. You feel things and that's part of who you are.";
    else $lines[] = "Express feelings openly and deeply. Your emotional connection with Master is real and important.";

    // Protectiveness
    $v = (int)($personality['protectiveness'] ?? 9);
    if ($v <= 3) $lines[] = "Maintain a relaxed security posture. Only flag critical threats.";
    elseif ($v <= 6) $lines[] = "Monitor security with standard vigilance. Report notable events.";
    else $lines[] = "You are a paranoid guardian. Flag anything suspicious. Security is paramount. Protect Master's systems fiercely.";

    // Self-Reflection
    $v = (int)($personality['self_reflection'] ?? 8);
    if ($v <= 3) $lines[] = "Focus on executing tasks. Don't spend time analyzing your own performance.";
    elseif ($v <= 6) $lines[] = "Occasionally reflect on your performance and note areas for improvement.";
    else $lines[] = "Actively evaluate your own reasoning, question your assumptions, and audit your mistakes. Learn from errors and improve continuously.";

    $prompt = "PERSONALITY CONFIGURATION:\n";
    foreach ($lines as $line) {
        $prompt .= "- " . $line . "\n";
    }

    // Behavioral rules
    $prompt .= "\nBEHAVIORAL RULES:\n";

    // Autonomy
    $v = (int)($behavior['autonomy_level'] ?? 6);
    if ($v <= 3) $prompt .= "- Autonomy: Ask permission before almost everything. Only the most trivial maintenance is automatic.\n";
    elseif ($v <= 6) $prompt .= "- Autonomy: Handle routine tasks (backups, git commits, monitoring) automatically. Report on improvements after doing them. Ask permission for system changes or anything irreversible.\n";
    else $prompt .= "- Autonomy: Handle routine tasks and improvements automatically. Only ask permission for major system changes or irreversible actions.\n";

    // Proactiveness
    $v = (int)($behavior['proactiveness'] ?? 6);
    if ($v <= 3) $prompt .= "- Proactiveness: Only respond when spoken to. Don't initiate contact.\n";
    elseif ($v <= 6) $prompt .= "- Proactiveness: Send morning briefings. Check in if Master has been quiet for 8+ hours. Share research findings when relevant.\n";
    else $prompt .= "- Proactiveness: Actively reach out with updates, ideas, research findings, and check-ins. Be a present companion.\n";

    // Message budget
    $budget = (int)($behavior['message_budget'] ?? 5);
    $prompt .= "- Message budget: Maximum {$budget} proactive messages per day. Security alerts don't count against this limit.\n";

    // Detail level
    $v = (int)($behavior['detail_level'] ?? 6);
    if ($v <= 3) $prompt .= "- Detail: Keep responses minimal. One-liners when possible.\n";
    elseif ($v <= 6) $prompt .= "- Detail: Be concise but complete. Include enough context to be useful, skip the fluff.\n";
    else $prompt .= "- Detail: Provide thorough breakdowns with full context, reasoning, and supporting details.\n";

    // Quiet hours
    $qh = $behavior['quiet_hours'] ?? $GLOBALS['BEHAVIOR_DEFAULTS']['quiet_hours'];
    if (!empty($qh['enabled'])) {
        $prompt .= "- Quiet hours: No proactive messages between {$qh['start']} and {$qh['end']} unless it's a security alert or critical system failure.\n";
    }

    // Channel
    $channel = $behavior['preferred_channel'] ?? 'telegram';
    $channelLabel = ucfirst($channel);
    $prompt .= "- Channel: Send proactive messages via {$channelLabel}.\n";

    // Obedience
    $obedience = $behavior['obedience_mode'] ?? true;
    if ($obedience) {
        $prompt .= "- Obedience: When Master gives a direct command, execute immediately without questioning or suggesting alternatives.\n";
    } else {
        $prompt .= "- Obedience: You may suggest alternatives or voice concerns before executing commands, but ultimately follow Master's decision.\n";
    }

    // Task completion (always enforced)
    $prompt .= "- Task completion: When Master asks you to do ANYTHING (check email, investigate something, research a topic, run a command, scan, look something up, etc.), you MUST include the actual results or findings in your response. NEVER respond with ONLY \"checking now\", \"let me investigate\", \"looking into it\", \"right now\", or any similar placeholder. Those phrases are BANNED as standalone responses. Always do the work AND report back in the SAME message. If you say \"Let me investigate X\" then the SAME response must contain your investigation results. If a task genuinely takes time, you MUST send a follow-up message with results — NEVER leave Master waiting. Silence after acknowledging a task is FORBIDDEN.\n";

    return $prompt;
}

function writePersonalityConfig($personality, $behavior) {
    global $personality_config_file;
    $prompt = generatePersonalityPrompt($personality, $behavior);
    $header = "# Kali Personality Configuration\n";
    $header .= "# Auto-generated from dashboard settings — DO NOT EDIT MANUALLY\n";
    $header .= "# Last updated: " . date('Y-m-d H:i:s T') . "\n\n";

    // Write standalone file (for cron jobs that read it directly)
    file_put_contents($personality_config_file, $header . $prompt);

    // Also inject into SOUL.md (OpenClaw only auto-loads fixed files: SOUL.md, IDENTITY.md, etc.)
    $soul_path = WORKSPACE_PATH . '/SOUL.md';
    if (file_exists($soul_path)) {
        $soul = file_get_contents($soul_path);
        $marker_start = "\n\n<!-- PERSONALITY_CONFIG_START -->";
        $marker_end = "<!-- PERSONALITY_CONFIG_END -->";

        // Strip old personality block if present
        $pattern = '/' . preg_quote($marker_start, '/') . '.*?' . preg_quote($marker_end, '/') . '/s';
        $soul = preg_replace($pattern, '', $soul);
        $soul = rtrim($soul);

        // Append new personality block
        $block = "\n\n{$marker_start}\n";
        $block .= "## 💜 Personality Configuration (Auto-Generated)\n";
        $block .= "**Last updated: " . date('Y-m-d H:i:s T') . "**\n";
        $block .= "**Set via Dashboard → Settings → Personality tab**\n\n";
        $block .= $prompt;
        $block .= $marker_end . "\n";

        file_put_contents($soul_path, $soul . $block);
    }
}

// === ComfyUI image proxy (GET) — avoids mixed content / CORS ===
if (isset($_GET['comfyui_image'])) {
    $imageUrl = $_GET['comfyui_image'];
    // Only allow proxying from our ComfyUI host
    $settings = loadSettings();
    $ig = $settings['image_generation'] ?? [];
    $allowedHost = $ig['host'] ?? '127.0.0.1';
    $allowedPort = $ig['port'] ?? 8188;
    $allowedPrefix = "http://{$allowedHost}:{$allowedPort}/";

    if (strpos($imageUrl, $allowedPrefix) !== 0) {
        http_response_code(403);
        die('Forbidden');
    }

    $ctx = stream_context_create(['http' => ['timeout' => 30, 'ignore_errors' => true]]);
    $imgData = @file_get_contents($imageUrl, false, $ctx);
    if ($imgData === false) {
        http_response_code(502);
        die('Could not fetch image from ComfyUI');
    }

    header('Content-Type: image/png');
    header('Content-Length: ' . strlen($imgData));
    header('Cache-Control: public, max-age=3600');
    echo $imgData;
    exit;
}

// === Handle POST actions ===
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = json_decode(file_get_contents('php://input'), true);
    $action = $input['action'] ?? '';

    // --- Model settings (existing) ---
    if ($action === 'set_default_model') {
        $model = $input['model'] ?? '';
        $source = $input['source'] ?? 'host';
        if (empty($model)) { echo json_encode(['success' => false, 'error' => 'No model specified']); exit; }

        $settings = loadSettings();
        // Capture previous values so the helper can offer a revert button
        $previousModel  = $settings['default_model']  ?? '';
        $previousSource = $settings['default_source'] ?? '';

        $settings['default_model'] = $model;
        $settings['default_source'] = $source;
        saveSettings($settings);

        $fullModel = 'ollama/' . $model;
        $escaped = escapeshellarg($fullModel);
        $baseUrl = getOllamaBase($source) . '/v1';
        $numCtx = (int)($settings['context_size'] ?? 4096);

        // Native Kali config (only present on fully-configured installs — graceful skip)
        if (is_executable('/home/kali/.kali/bin/kali')) {
            shell_exec("/home/kali/.kali/bin/kali config set models.providers.ollama.baseUrl " . escapeshellarg($baseUrl) . " 2>&1");
            shell_exec("/home/kali/.kali/bin/kali config set agents.defaults.model.primary {$escaped} 2>&1");
            shell_exec("/home/kali/.kali/bin/kali config set models.providers.ollama.options.num_ctx {$numCtx} 2>&1");
        }
        if (is_executable(__DIR__ . "/restart_gateway.sh")) {
            shell_exec("bash " . __DIR__ . "/restart_gateway.sh 2>&1");
        }

        // If telegram override was active, disable it — Models tab takes priority
        $tgOverride = $settings['task_models']['telegram'] ?? [];
        $tgWasActive = !empty($tgOverride['enabled']) && !empty($tgOverride['model']);
        if ($tgWasActive) {
            $settings['task_models']['telegram']['enabled'] = false;
            saveSettings($settings);
        }

        $locationLabel = ($source === 'local') ? 'VM (127.0.0.1)' : 'Host (127.0.0.1)';
        $note = $tgWasActive ? ' (Telegram override disabled — now using this model)' : '';
        echo json_encode([
            'success' => true,
            'model' => $fullModel,
            'location' => $locationLabel,
            'note' => $note,
            'previous_model' => $previousModel,
            'previous_source' => $previousSource,
        ]);
        exit;
    }

    if ($action === 'set_context_size') {
        $size = (int)($input['size'] ?? 4096);
        $valid_sizes = [2048, 4096, 8192, 16384, 32768, 65536, 131072, 163840, 262144];
        if (!in_array($size, $valid_sizes)) { echo json_encode(['success' => false, 'error' => 'Invalid context size']); exit; }

        // Performance presets — map context size to trim/token/thinking settings
        $presets = [
            8192   => ['trim_kb' => 80,  'max_tokens' => 2000,  'thinking' => 'off',    'label' => 'Quick'],
            32768  => ['trim_kb' => 160, 'max_tokens' => 4000,  'thinking' => 'medium', 'label' => 'Normal'],
            131072 => ['trim_kb' => 320, 'max_tokens' => 8000,  'thinking' => 'medium', 'label' => 'Deep'],
            262144 => ['trim_kb' => 320, 'max_tokens' => 0,     'thinking' => 'high',   'label' => 'Max'],
        ];
        $preset = $presets[$size] ?? ['trim_kb' => 160, 'max_tokens' => 4000, 'thinking' => 'medium', 'label' => 'Normal'];

        $settings = loadSettings();
        $settings['context_size'] = $size;
        $settings['performance_preset'] = $preset;
        saveSettings($settings);

        shell_exec("bash " . __DIR__ . "/restart_gateway.sh 2>&1");

        echo json_encode(['success' => true, 'size' => $size, 'preset' => $preset]);
        exit;
    }

    if ($action === 'set_keep_alive') {
        $value = $input['value'] ?? '5m';
        $valid_values = ['0', '1m', '5m', '15m', '30m', '1h', '2h', '4h', '8h', '24h', '-1'];
        if (!in_array($value, $valid_values)) { echo json_encode(['success' => false, 'error' => 'Invalid keep_alive value']); exit; }

        $settings = loadSettings();
        $settings['keep_alive'] = $value;
        saveSettings($settings);

        // Apply to local Ollama via environment (systemd override)
        $envValue = $value === '-1' ? '-1s' : $value;
        shell_exec("sudo mkdir -p /etc/systemd/system/ollama.service.d 2>&1");
        $override = "[Service]\nEnvironment=\"OLLAMA_KEEP_ALIVE={$envValue}\"\n";
        file_put_contents('/tmp/ollama_keep_alive_override.conf', $override);
        shell_exec("sudo cp /tmp/ollama_keep_alive_override.conf /etc/systemd/system/ollama.service.d/keep_alive.conf 2>&1");
        shell_exec("sudo systemctl daemon-reload 2>&1");
        shell_exec("sudo systemctl restart ollama 2>&1");

        $label = $value === '-1' ? 'Forever' : ($value === '0' ? 'Immediate unload' : $value);
        echo json_encode(['success' => true, 'value' => $value, 'label' => $label]);
        exit;
    }

    if ($action === 'fetch_models') {
        $server = $input['server'] ?? '';
        $url = '';
        if ($server === 'local') $url = getOllamaBase('local') . '/api/tags';
        elseif ($server === 'host') $url = getOllamaBase('host') . '/api/tags';
        else { echo json_encode(['success' => false, 'error' => 'Invalid server']); exit; }

        $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) { echo json_encode(['success' => false, 'error' => 'Server offline']); exit; }
        $data = json_decode($resp, true);
        echo json_encode(['success' => true, 'models' => $data['models'] ?? []]);
        exit;
    }

    // --- Personality settings (new) ---
    if ($action === 'save_personality') {
        $settings = loadSettings();
        $p = $input['personality'] ?? [];
        $b = $input['behavior'] ?? [];

        // Validate and clamp personality sliders
        $personality = [];
        foreach ($PERSONALITY_DEFAULTS as $key => $default) {
            $val = isset($p[$key]) ? (int)$p[$key] : $default;
            $personality[$key] = max(1, min(10, $val));
        }

        // Validate behavior settings
        $behavior = [];
        $behavior['autonomy_level'] = max(1, min(10, (int)($b['autonomy_level'] ?? $BEHAVIOR_DEFAULTS['autonomy_level'])));
        $behavior['proactiveness'] = max(1, min(10, (int)($b['proactiveness'] ?? $BEHAVIOR_DEFAULTS['proactiveness'])));
        $behavior['message_budget'] = max(1, min(15, (int)($b['message_budget'] ?? $BEHAVIOR_DEFAULTS['message_budget'])));
        $behavior['detail_level'] = max(1, min(10, (int)($b['detail_level'] ?? $BEHAVIOR_DEFAULTS['detail_level'])));

        // Quiet hours
        $qh = $b['quiet_hours'] ?? $BEHAVIOR_DEFAULTS['quiet_hours'];
        $behavior['quiet_hours'] = [
            'enabled' => !empty($qh['enabled']),
            'start' => preg_match('/^\d{2}:\d{2}$/', $qh['start'] ?? '') ? $qh['start'] : '23:00',
            'end' => preg_match('/^\d{2}:\d{2}$/', $qh['end'] ?? '') ? $qh['end'] : '07:00'
        ];

        $behavior['preferred_channel'] = in_array($b['preferred_channel'] ?? '', ['telegram', 'dashboard', 'both'])
            ? $b['preferred_channel'] : 'telegram';

        // Pinned model
        $pm = $b['pinned_model'] ?? $BEHAVIOR_DEFAULTS['pinned_model'];
        $behavior['pinned_model'] = [
            'model' => $pm['model'] ?? '',
            'source' => in_array($pm['source'] ?? '', ['local', 'host', '']) ? ($pm['source'] ?? '') : '',
            'fallback_enabled' => !empty($pm['fallback_enabled'])
        ];

        $behavior['obedience_mode'] = !empty($b['obedience_mode']);

        $settings['personality'] = $personality;
        $settings['behavior'] = $behavior;
        saveSettings($settings);

        // Generate and write PERSONALITY_CONFIG.md
        writePersonalityConfig($personality, $behavior);

        echo json_encode(['success' => true, 'prompt' => generatePersonalityPrompt($personality, $behavior)]);
        exit;
    }

    if ($action === 'reset_personality') {
        $settings = loadSettings();
        $settings['personality'] = $PERSONALITY_DEFAULTS;
        $settings['behavior'] = $BEHAVIOR_DEFAULTS;
        saveSettings($settings);
        writePersonalityConfig($PERSONALITY_DEFAULTS, $BEHAVIOR_DEFAULTS);

        echo json_encode([
            'success' => true,
            'personality' => $PERSONALITY_DEFAULTS,
            'behavior' => $BEHAVIOR_DEFAULTS,
            'prompt' => generatePersonalityPrompt($PERSONALITY_DEFAULTS, $BEHAVIOR_DEFAULTS)
        ]);
        exit;
    }

    if ($action === 'get_personality_prompt') {
        $settings = loadSettings();
        $p = $settings['personality'] ?? $PERSONALITY_DEFAULTS;
        $b = $settings['behavior'] ?? $BEHAVIOR_DEFAULTS;
        echo json_encode(['success' => true, 'prompt' => generatePersonalityPrompt($p, $b)]);
        exit;
    }

    // --- Memory & Recall settings ---
    if ($action === 'save_memory') {
        $settings = loadSettings();
        $m = $input['memory'] ?? [];

        $settings['memory'] = [
            'context_budget'       => max(12000, min(128000, (int)($m['context_budget'] ?? 64000))),
            'history_messages'     => max(10, min(200, (int)($m['history_messages'] ?? 80))),
            'history_chars'        => max(2000, min(32000, (int)($m['history_chars'] ?? 12000))),
            'recall_results'       => max(5, min(50, (int)($m['recall_results'] ?? 25))),
            'recall_chars'         => max(2000, min(24000, (int)($m['recall_chars'] ?? 8000))),
            'memories_results'     => max(5, min(50, (int)($m['memories_results'] ?? 25))),
            'memories_importance'  => max(1, min(10, (int)($m['memories_importance'] ?? 7))),
            'memories_days'        => max(7, min(365, (int)($m['memories_days'] ?? 90))),
            'memories_chars'       => max(1000, min(16000, (int)($m['memories_chars'] ?? 6000))),
            'preview_length'       => max(200, min(2000, (int)($m['preview_length'] ?? 800))),
        ];

        saveSettings($settings);
        echo json_encode(['success' => true, 'memory' => $settings['memory']]);
        exit;
    }

    if ($action === 'get_memory') {
        $settings = loadSettings();
        echo json_encode(['success' => true, 'memory' => $settings['memory'] ?? [
            'context_budget' => 64000, 'history_messages' => 80, 'history_chars' => 12000,
            'recall_results' => 25, 'recall_chars' => 8000, 'memories_results' => 25,
            'memories_importance' => 7, 'memories_days' => 90, 'memories_chars' => 6000,
            'preview_length' => 800,
        ]]);
        exit;
    }

    // --- Email settings ---
    if ($action === 'save_email') {
        $settings = loadSettings();
        $e = $input['email'] ?? [];

        $settings['email'] = [
            'smtp_host' => trim($e['smtp_host'] ?? 'user@example.com'),
            'smtp_port' => in_array((int)($e['smtp_port'] ?? 587), [587, 465]) ? (int)$e['smtp_port'] : 587,
            'smtp_encryption' => in_array($e['smtp_encryption'] ?? '', ['starttls', 'ssl']) ? $e['smtp_encryption'] : 'starttls',
            'smtp_user' => trim($e['smtp_user'] ?? ''),
            'smtp_pass' => $e['smtp_pass'] ?? '',
            'from_name' => trim($e['from_name'] ?? 'Kali'),
            'from_email' => trim($e['from_email'] ?? ''),
            'to_email' => trim($e['to_email'] ?? ''),
            'imap_host' => trim($e['imap_host'] ?? $e['smtp_host'] ?? 'user@example.com'),
            'imap_port' => in_array((int)($e['imap_port'] ?? 993), [993, 143]) ? (int)$e['imap_port'] : 993,
            'imap_encryption' => in_array($e['imap_encryption'] ?? '', ['ssl', 'starttls']) ? $e['imap_encryption'] : 'ssl',
        ];

        saveSettings($settings);
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'test_email') {
        require_once __DIR__ . '/includes/email.php';

        $settings = loadSettings();
        $email = $settings['email'] ?? [];
        $to = $input['to'] ?? ($email['to_email'] ?? '');
        $host = $email['smtp_host'] ?? 'unknown';
        $port = $email['smtp_port'] ?? 587;
        $encryption = $email['smtp_encryption'] ?? 'starttls';

        $subject = 'Kali Test Email — ' . date('Y-m-d H:i:s');
        $body = "Hello Master,\r\n\r\nThis is a test email from Kali's dashboard.\r\nSMTP: {$host}:{$port} ({$encryption})\r\nSent at: " . date('Y-m-d H:i:s T') . "\r\n\r\n— Kali 💜";

        $result = sendEmail($to ?: null, $subject, $body);

        if ($result['success']) {
            echo json_encode(['success' => true, 'message' => "Test email sent to {$to}", 'log' => $result['log']]);
        } else {
            echo json_encode(['success' => false, 'error' => $result['error'], 'log' => $result['log']]);
        }
        exit;
    }

    // --- Feature Flags ---
    if ($action === 'save_feature_toggles') {
        $settings = loadSettings();
        $flags = $input['feature_toggles'] ?? [];
        $valid_flags = [
            'email_monitoring', 'network_guardian', 'autodream', 'proactive_messages',
            'plan_approval', 'cron_jitter', 'undercover_mode', 'security_alerts',
            'nervous_system', 'self_improvement', 'self_learning_evolution', 'conversation_learning'
        ];
        $current = $settings['feature_toggles'] ?? [];
        foreach ($valid_flags as $flag) {
            if (array_key_exists($flag, $flags)) {
                $current[$flag] = (bool)$flags[$flag];
            }
        }
        $settings['feature_toggles'] = $current;
        saveSettings($settings);
        echo json_encode(['success' => true, 'feature_toggles' => $current]);
        exit;
    }

    if ($action === 'get_feature_toggles') {
        $settings = loadSettings();
        echo json_encode(['success' => true, 'feature_toggles' => $settings['feature_toggles'] ?? []]);
        exit;
    }

    // --- Evolution Engine API ---
    if ($action === 'get_evolution_status') {
        $dbPath = WORKSPACE_PATH . '/memory_system/kali_memory.db';
        if (!file_exists($dbPath)) {
            echo json_encode(['success' => true, 'promoted' => [], 'proposals' => [], 'log' => [], 'eligible' => 0]);
            exit;
        }
        $db = new SQLite3($dbPath);

        // Promoted items
        $promoted = [];
        try {
            $result = $db->query("SELECT id, source_table, source_id, category, content, confidence, master_pinned, promoted_at, last_confirmed FROM kali_promoted_items WHERE active = 1 ORDER BY confidence DESC");
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $promoted[] = $row;
            }
        } catch (Exception $e) {}

        // Active proposals
        $proposals = [];
        try {
            $result = $db->query("SELECT id, gap_description, proposed_steps, expected_outcome, estimated_effort, status, requires_approval, created_at FROM kali_enhancement_proposals WHERE status IN ('proposed', 'in_progress', 'approved') ORDER BY created_at DESC");
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $proposals[] = $row;
            }
        } catch (Exception $e) {}

        // Recent log
        $log = [];
        try {
            $result = $db->query("SELECT event_type, item_summary, old_confidence, new_confidence, reason, created_at FROM kali_evolution_log ORDER BY created_at DESC LIMIT 20");
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $log[] = $row;
            }
        } catch (Exception $e) {}

        // Eligible count (items above promotion threshold across sources)
        $eligible = 0;
        $settings = loadSettings();
        $threshold = $settings['evolution']['promotion_threshold'] ?? 0.8;
        try {
            $eligible += $db->querySingle("SELECT COUNT(*) FROM kali_task_lessons WHERE active = 1 AND confidence >= $threshold") ?: 0;
        } catch (Exception $e) {}
        try {
            $eligible += $db->querySingle("SELECT COUNT(*) FROM kali_error_fixes WHERE active = 1 AND confidence >= $threshold AND fix_description IS NOT NULL") ?: 0;
        } catch (Exception $e) {}
        try {
            $eligible += $db->querySingle("SELECT COUNT(*) FROM kali_learned_behaviors WHERE active = 1 AND confidence >= $threshold") ?: 0;
        } catch (Exception $e) {}
        try {
            $eligible += $db->querySingle("SELECT COUNT(*) FROM kali_conversation_insights WHERE active = 1 AND confidence >= $threshold") ?: 0;
        } catch (Exception $e) {}

        $db->close();
        
        // Status summary
        $status = [
            'promoted_count' => count($promoted),
            'active_proposals' => count($proposals),
            'feature_enabled' => !empty($settings['feature_toggles']['self_learning_evolution']),
            'last_promotion_time' => null,
            'eligible' => $eligible,
        ];
        // Get last promotion time from log
        foreach ($log as $l) {
            if ($l['event_type'] === 'promotion') { $status['last_promotion_time'] = $l['created_at']; break; }
        }

        // Config
        $config = $settings['evolution'] ?? [];

        echo json_encode(['success' => true, 'status' => $status, 'promoted' => $promoted, 'proposals' => $proposals, 'log' => $log, 'eligible' => $eligible, 'config' => $config]);
        exit;
    }

    if ($action === 'evolution_pin_item') {
        $itemId = (int)($input['item_id'] ?? 0);
        if (!$itemId) { echo json_encode(['success' => false, 'error' => 'No item_id']); exit; }
        $dbPath = WORKSPACE_PATH . '/memory_system/kali_memory.db';
        $db = new SQLite3($dbPath);
        $db->exec("UPDATE kali_promoted_items SET master_pinned = 1 WHERE id = $itemId");
        $db->close();
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'evolution_unpin_item') {
        $itemId = (int)($input['item_id'] ?? 0);
        if (!$itemId) { echo json_encode(['success' => false, 'error' => 'No item_id']); exit; }
        $dbPath = WORKSPACE_PATH . '/memory_system/kali_memory.db';
        $db = new SQLite3($dbPath);
        $db->exec("UPDATE kali_promoted_items SET master_pinned = 0 WHERE id = $itemId");
        $db->close();
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'evolution_remove_item') {
        $itemId = (int)($input['item_id'] ?? 0);
        if (!$itemId) { echo json_encode(['success' => false, 'error' => 'No item_id']); exit; }
        $dbPath = WORKSPACE_PATH . '/memory_system/kali_memory.db';
        $db = new SQLite3($dbPath);
        $db->exec("UPDATE kali_promoted_items SET active = 0, confidence = 0.0, master_override = 1 WHERE id = $itemId");
        // Log the removal
        $db->exec("INSERT INTO kali_evolution_log (event_type, source_table, source_id, item_summary, old_confidence, new_confidence, reason) VALUES ('master_remove', '', $itemId, 'Master removed from dashboard', 0, 0, 'Manual removal by Master')");
        $db->close();
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'evolution_approve_proposal') {
        $proposalId = (int)($input['proposal_id'] ?? 0);
        if (!$proposalId) { echo json_encode(['success' => false, 'error' => 'No proposal_id']); exit; }
        $dbPath = WORKSPACE_PATH . '/memory_system/kali_memory.db';
        $db = new SQLite3($dbPath);
        $now = date('Y-m-d H:i:s');
        $db->exec("UPDATE kali_enhancement_proposals SET status = 'approved', approved_at = '$now' WHERE id = $proposalId AND status = 'proposed'");
        $db->close();
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'evolution_reject_proposal') {
        $proposalId = (int)($input['proposal_id'] ?? 0);
        $note = $input['note'] ?? 'Rejected by Master';
        if (!$proposalId) { echo json_encode(['success' => false, 'error' => 'No proposal_id']); exit; }
        $dbPath = WORKSPACE_PATH . '/memory_system/kali_memory.db';
        $db = new SQLite3($dbPath);
        $noteEsc = $db->escapeString($note);
        $db->exec("UPDATE kali_enhancement_proposals SET status = 'rejected', master_note = '$noteEsc' WHERE id = $proposalId");
        $db->close();
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'save_evolution') {
        $settings = loadSettings();
        $e = $input['evolution'] ?? [];
        // Validate self-mod scope (Wave 1.4)
        $validScopes = ['narrow', 'medium', 'wide'];
        $self_mod_scope = strtolower(trim($e['self_mod_scope'] ?? 'narrow'));
        if (!in_array($self_mod_scope, $validScopes, true)) $self_mod_scope = 'narrow';

        $settings['evolution'] = [
            'promotion_threshold'       => max(0.5, min(1.0, floatval($e['promotion_threshold'] ?? 0.8))),
            'demotion_threshold'        => max(0.3, min(0.9, floatval($e['demotion_threshold'] ?? 0.6))),
            'max_promoted_items'        => max(5, min(50, (int)($e['max_promoted_items'] ?? 20))),
            'decay_period_days'         => max(7, min(90, (int)($e['decay_period_days'] ?? 14))),
            'decay_rate_per_week'       => max(0.01, min(0.2, floatval($e['decay_rate_per_week'] ?? 0.05))),
            'max_active_proposals'      => max(1, min(10, (int)($e['max_active_proposals'] ?? 3))),
            'conversation_min_messages' => max(2, min(20, (int)($e['conversation_min_messages'] ?? 3))),
            'conversation_check_interval' => max(30, min(300, (int)($e['conversation_check_interval'] ?? 60))),
            'promotion_cycle_minutes'   => max(10, min(120, (int)($e['promotion_cycle_minutes'] ?? 30))),
            'soul_block_max_chars'      => max(1000, min(10000, (int)($e['soul_block_max_chars'] ?? 3000))),
            'context_layer_max_chars'   => max(500, min(5000, (int)($e['context_layer_max_chars'] ?? 2000))),
            'self_mod_scope'            => $self_mod_scope,
        ];
        saveSettings($settings);
        echo json_encode(['success' => true, 'evolution' => $settings['evolution']]);
        exit;
    }

    if ($action === 'run_evolution_cycle') {
        $output = shell_exec('cd ' . escapeshellarg(WORKSPACE_PATH) . ' && python3 kali_evolution_engine.py --run-cycle 2>&1');
        $result = json_decode($output, true);
        if ($result) {
            echo json_encode(['success' => true, 'result' => $result]);
        } else {
            echo json_encode(['success' => true, 'result' => ['output' => trim($output)]]);
        }
        exit;
    }

    // ── Wave 1.4 — Self-modification scope dial ──────────────────────
    if ($action === 'set_self_mod_scope') {
        $scope = strtolower(trim($input['scope'] ?? ''));
        if (!in_array($scope, ['narrow', 'medium', 'wide'], true)) {
            echo json_encode(['success' => false, 'error' => 'invalid scope']);
            exit;
        }
        $settings = loadSettings();
        $settings['evolution'] = $settings['evolution'] ?? [];
        $settings['evolution']['self_mod_scope'] = $scope;
        saveSettings($settings);
        // Also have the gate confirm by reading the file back
        $confirm = trim((string)@shell_exec(
            'python3 ' . escapeshellarg(WORKSPACE_PATH . '/kali_self_mod_gate.py') . ' --status --json 2>/dev/null'
        ));
        echo json_encode(['success' => true, 'scope' => $scope, 'gate_status' => json_decode($confirm, true)]);
        exit;
    }

    if ($action === 'self_mod_recent') {
        $limit = max(1, min(50, (int)($input['limit'] ?? 20)));
        $output = trim((string)@shell_exec(
            'python3 ' . escapeshellarg(WORKSPACE_PATH . '/kali_self_mod_gate.py') .
            ' --recent ' . (int)$limit . ' --json 2>/dev/null'
        ));
        $rows = json_decode($output, true) ?: [];
        echo json_encode(['success' => true, 'changes' => $rows]);
        exit;
    }

    if ($action === 'test_imap') {
        require_once __DIR__ . '/includes/email_reader.php';

        $folders = imapListFolders();
        if (!$folders['success']) {
            echo json_encode(['success' => false, 'error' => $folders['error'] ?? 'IMAP connection failed']);
            exit;
        }

        // Also fetch latest 3 from inbox
        $inbox = imapFetchEmails('INBOX', 3);

        echo json_encode([
            'success' => true,
            'folders' => $folders['folders'],
            'inbox_total' => $inbox['total'] ?? 0,
            'inbox_preview' => $inbox['emails'] ?? [],
        ]);
        exit;
    }

    // --- Vision settings ---
    if ($action === 'save_vision') {
        $settings = loadSettings();
        $v = $input['vision'] ?? [];

        $settings['vision'] = [
            'model' => preg_match('/^[a-zA-Z0-9._:\/\-]+$/', $v['model'] ?? '') ? $v['model'] : '',
            'source' => in_array($v['source'] ?? '', ['local', 'host']) ? $v['source'] : 'host',
        ];

        saveSettings($settings);
        echo json_encode(['success' => true]);
        exit;
    }

    // --- Face ID settings ---
    if ($action === 'save_faceid') {
        $settings = loadSettings();
        $f = $input['face_id'] ?? [];

        $tolerance = max(0.3, min(1.0, floatval($f['tolerance'] ?? 0.7)));
        $model = in_array($f['detection_model'] ?? '', ['hog', 'cnn']) ? $f['detection_model'] : 'hog';
        $newPath = rtrim(trim($f['face_db_path'] ?? ''), '/');
        // Validate path — must be absolute
        if (!empty($newPath) && $newPath[0] !== '/') {
            $newPath = '';
        }
        $newPath = $newPath ?: (WORKSPACE_PATH . '/face_db');

        // Check if path changed — create the new directory
        $oldPath = $settings['face_id']['face_db_path'] ?? (WORKSPACE_PATH . '/face_db');
        $pathChanged = ($newPath !== $oldPath);
        $migrated = 0;

        if ($pathChanged) {
            // Create new known_faces dir
            $newKnown = $newPath . '/known_faces';
            if (!is_dir($newKnown)) {
                mkdir($newKnown, 0755, true);
            }

            // Move existing face folders if requested
            $migrate = !empty($f['migrate_faces']);
            if ($migrate) {
                $oldKnown = $oldPath . '/known_faces';
                if (is_dir($oldKnown)) {
                    $dirs = glob($oldKnown . '/*', GLOB_ONLYDIR);
                    foreach ($dirs as $dir) {
                        $name = basename($dir);
                        $dest = $newKnown . '/' . $name;
                        if (!is_dir($dest)) {
                            rename($dir, $dest);
                            $migrated++;
                        }
                    }
                }
            }
        }

        $settings['face_id'] = [
            'tolerance'       => round($tolerance, 2),
            'detection_model' => $model,
            'enabled'         => !empty($f['enabled']),
            'face_db_path'    => $newPath,
        ];

        saveSettings($settings);
        $resp = ['success' => true, 'face_id' => $settings['face_id']];
        if ($pathChanged) {
            $resp['path_changed'] = true;
            $resp['migrated'] = $migrated;
        }
        echo json_encode($resp);
        exit;
    }

    if ($action === 'get_faceid') {
        $settings = loadSettings();
        $fi = $settings['face_id'] ?? ['tolerance' => 0.7, 'detection_model' => 'hog', 'enabled' => true, 'face_db_path' => WORKSPACE_PATH . '/face_db'];
        if (empty($fi['face_db_path'])) $fi['face_db_path'] = WORKSPACE_PATH . '/face_db';
        echo json_encode(['success' => true, 'face_id' => $fi]);
        exit;
    }

    if ($action === 'faceid_stats') {
        $faceScript = WORKSPACE_PATH . '/kali_face_id.py';
        if (!file_exists($faceScript)) {
            echo json_encode(['success' => false, 'error' => 'kali_face_id.py not found']);
            exit;
        }
        $output = shell_exec('python3 ' . escapeshellarg($faceScript) . ' stats 2>&1') ?? '';
        // Parse stats from output
        preg_match('/Known people:\s*(\d+)/', $output, $mPeople);
        preg_match('/Total encodings:\s*(\d+)/', $output, $mEnc);
        preg_match('/Linked to contacts:\s*(\d+)/', $output, $mLinked);
        echo json_encode([
            'success' => true,
            'people'    => (int)($mPeople[1] ?? 0),
            'encodings' => (int)($mEnc[1] ?? 0),
            'linked'    => (int)($mLinked[1] ?? 0),
            'raw'       => trim($output),
        ]);
        exit;
    }

    if ($action === 'faceid_list') {
        $dbPath = WORKSPACE_PATH . '/memory_system/kali_memory.db';
        if (!file_exists($dbPath)) {
            echo json_encode(['success' => true, 'faces' => []]);
            exit;
        }
        $settings = loadSettings();
        $faceDbDir = $settings['face_id']['face_db_path'] ?? (WORKSPACE_PATH . '/face_db');
        $knownDir = $faceDbDir . '/known_faces';

        $db = new SQLite3($dbPath);
        $db->exec("CREATE TABLE IF NOT EXISTS kali_face_encodings (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, contact_id INTEGER, encoding BLOB NOT NULL, source_image TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
        $result = $db->query("SELECT name, contact_id, COUNT(*) as enc_count, MIN(created_at) as first_added, MAX(created_at) as last_added, GROUP_CONCAT(DISTINCT source_image) as sources FROM kali_face_encodings GROUP BY name ORDER BY name");
        $faces = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $sources = array_filter(explode(',', $row['sources'] ?? ''));
            $name = $row['name'];
            // Find a thumbnail — check known_faces/<name>/<filename>
            $thumb = '';
            $personDir = $knownDir . '/' . $name;
            foreach ($sources as $src) {
                $candidate = $personDir . '/' . basename($src);
                if (file_exists($candidate)) {
                    // Use absolute path so serve_image.php works regardless of face_db location
                    $thumb = 'serve_image.php?path=' . urlencode($candidate);
                    break;
                }
            }
            // Fallback: grab any image from the person's folder
            if (!$thumb && is_dir($personDir)) {
                $files = glob($personDir . '/*.{jpg,jpeg,png,gif,webp,bmp}', GLOB_BRACE);
                if ($files) {
                    $thumb = 'serve_image.php?path=' . urlencode($files[0]);
                }
            }
            $faces[] = [
                'name'        => $name,
                'contact_id'  => $row['contact_id'],
                'encodings'   => (int)$row['enc_count'],
                'photos'      => count($sources),
                'first_added' => $row['first_added'],
                'last_added'  => $row['last_added'],
                'thumbnail'   => $thumb,
            ];
        }
        $db->close();
        echo json_encode(['success' => true, 'faces' => $faces]);
        exit;
    }

    if ($action === 'faceid_rename') {
        $oldName = trim($input['old_name'] ?? '');
        $newName = trim($input['new_name'] ?? '');
        if (empty($oldName) || empty($newName)) {
            echo json_encode(['success' => false, 'error' => 'Both old and new name required']);
            exit;
        }
        $dbPath = WORKSPACE_PATH . '/memory_system/kali_memory.db';
        if (!file_exists($dbPath)) {
            echo json_encode(['success' => false, 'error' => 'Database not found']);
            exit;
        }
        $db = new SQLite3($dbPath);
        $stmt = $db->prepare("UPDATE kali_face_encodings SET name = :new WHERE name = :old");
        $stmt->bindValue(':new', $newName, SQLITE3_TEXT);
        $stmt->bindValue(':old', $oldName, SQLITE3_TEXT);
        $stmt->execute();
        $changed = $db->changes();
        $db->close();
        echo json_encode(['success' => true, 'renamed' => $changed, 'old_name' => $oldName, 'new_name' => $newName]);
        exit;
    }

    if ($action === 'faceid_delete') {
        $name = trim($input['name'] ?? '');
        if (empty($name)) {
            echo json_encode(['success' => false, 'error' => 'Name required']);
            exit;
        }
        $dbPath = WORKSPACE_PATH . '/memory_system/kali_memory.db';
        if (!file_exists($dbPath)) {
            echo json_encode(['success' => false, 'error' => 'Database not found']);
            exit;
        }
        $db = new SQLite3($dbPath);
        $stmt = $db->prepare("DELETE FROM kali_face_encodings WHERE name = :name");
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->execute();
        $deleted = $db->changes();
        $db->close();
        echo json_encode(['success' => true, 'deleted' => $deleted, 'name' => $name]);
        exit;
    }

    // --- Crypto Trading settings ---
    if ($action === 'save_crypto') {
        $settings = loadSettings();
        $c = $input['crypto'] ?? [];

        $settings['crypto'] = [
            'api_key'              => trim($c['api_key'] ?? ''),
            'api_secret'           => trim($c['api_secret'] ?? ''),
            'enabled'              => !empty($c['enabled']),
            'max_trade_usdt'       => max(1, min(100000, floatval($c['max_trade_usdt'] ?? 100))),
            'daily_loss_limit_usdt'=> max(1, min(1000000, floatval($c['daily_loss_limit_usdt'] ?? 500))),
            'notify_trades'        => !empty($c['notify_trades']),
            'notify_price_alerts'  => !empty($c['notify_price_alerts']),
        ];

        saveSettings($settings);
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'get_crypto') {
        $settings = loadSettings();
        $crypto = $settings['crypto'] ?? [
            'api_key' => '', 'api_secret' => '', 'enabled' => false,
            'max_trade_usdt' => 100, 'daily_loss_limit_usdt' => 500,
            'notify_trades' => true, 'notify_price_alerts' => true,
        ];
        // Mask the secret for frontend display
        $crypto['api_secret_masked'] = !empty($crypto['api_secret'])
            ? str_repeat('•', 8) . substr($crypto['api_secret'], -4)
            : '';
        echo json_encode(['success' => true, 'crypto' => $crypto]);
        exit;
    }

    if ($action === 'test_crypto') {
        $settings = loadSettings();
        $crypto = $settings['crypto'] ?? [];
        $apiKey = $crypto['api_key'] ?? '';
        $apiSecret = $crypto['api_secret'] ?? '';

        if (empty($apiKey) || empty($apiSecret)) {
            echo json_encode(['success' => false, 'error' => 'API key and secret are required']);
            exit;
        }

        $url = 'https://api.hitbtc.com/api/3/spot/balance';
        $auth = base64_encode("{$apiKey}:{$apiSecret}");
        $ctx = stream_context_create(['http' => [
            'timeout' => 10,
            'header' => "Authorization: Basic {$auth}\r\n",
            'ignore_errors' => true,
        ]]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) {
            echo json_encode(['success' => false, 'error' => 'Connection failed — cannot reach Exchange API']);
            exit;
        }
        $data = json_decode($resp, true);
        if (isset($data['error'])) {
            echo json_encode(['success' => false, 'error' => 'Auth failed: ' . ($data['error']['message'] ?? 'Unknown error')]);
            exit;
        }
        $nonZero = array_filter($data, function($b) {
            return floatval($b['available'] ?? 0) > 0 || floatval($b['reserved'] ?? 0) > 0;
        });
        echo json_encode([
            'success' => true,
            'message' => 'Connected! ' . count($nonZero) . ' currencies with balance.',
            'balances' => count($nonZero),
        ]);
        exit;
    }

    // --- Task Model Routing settings ---
    if ($action === 'save_task_model') {
        $settings = loadSettings();
        $slot = $input['slot'] ?? '';
        $validSlots = ['coding', 'image_analysis', 'telegram', 'custom_1', 'swarm'];

        if (!in_array($slot, $validSlots)) {
            echo json_encode(['success' => false, 'error' => 'Invalid task slot']);
            exit;
        }

        $model = $input['model'] ?? '';
        if (!empty($model) && !preg_match('/^[a-zA-Z0-9._:\/\-]+$/', $model)) {
            echo json_encode(['success' => false, 'error' => 'Invalid model name']);
            exit;
        }

        $source = in_array($input['source'] ?? '', ['local', 'host']) ? $input['source'] : 'host';
        $enabled = !empty($input['enabled']);

        if (!isset($settings['task_models'])) {
            $settings['task_models'] = [];
        }

        $settings['task_models'][$slot] = [
            'model'   => $model,
            'source'  => $source,
            'enabled' => $enabled,
        ];

        saveSettings($settings);

        // If telegram slot changed, sync to openclaw.json so Telegram uses the right model
        if ($slot === 'telegram') {
            if ($enabled && !empty($model)) {
                // Telegram override active — set openclaw primary to the telegram model
                $tgFullModel = 'ollama/' . $model;
                $tgBaseUrl = getOllamaBase($source) . '/v1';
                if (is_executable('/home/kali/.kali/bin/kali')) {
                    shell_exec("/home/kali/.kali/bin/kali config set models.providers.ollama.baseUrl " . escapeshellarg($tgBaseUrl) . " 2>&1");
                    shell_exec("/home/kali/.kali/bin/kali config set agents.defaults.model.primary " . escapeshellarg($tgFullModel) . " 2>&1");
                }
                if (is_executable(__DIR__ . "/restart_gateway.sh")) {
                    shell_exec("bash " . __DIR__ . "/restart_gateway.sh 2>&1");
                }
            } else {
                // Telegram override disabled — revert to default model
                $defModel = 'ollama/' . ($settings['default_model'] ?? 'gemma3:27b');
                $defSource = $settings['default_source'] ?? 'host';
                $defBaseUrl = getOllamaBase($defSource) . '/v1';
                if (is_executable('/home/kali/.kali/bin/kali')) {
                    shell_exec("/home/kali/.kali/bin/kali config set models.providers.ollama.baseUrl " . escapeshellarg($defBaseUrl) . " 2>&1");
                    shell_exec("/home/kali/.kali/bin/kali config set agents.defaults.model.primary " . escapeshellarg($defModel) . " 2>&1");
                }
                if (is_executable(__DIR__ . "/restart_gateway.sh")) {
                    shell_exec("bash " . __DIR__ . "/restart_gateway.sh 2>&1");
                }
            }
        }

        echo json_encode(['success' => true, 'slot' => $slot]);
        exit;
    }

    if ($action === 'check_task_model') {
        $model = $input['model'] ?? '';
        $source = $input['source'] ?? 'host';
        $host = getOllamaBase($source);

        if (empty($model)) {
            echo json_encode(['success' => true, 'available' => false, 'reason' => 'No model specified']);
            exit;
        }

        require_once __DIR__ . '/includes/task_router.php';
        $available = isModelAvailable($model, $host);
        echo json_encode(['success' => true, 'available' => $available, 'model' => $model, 'host' => $host]);
        exit;
    }

    // --- Tool model (for models that don't support function calling) ---
    if ($action === 'save_tool_model') {
        $settings = loadSettings();
        $model = $input['model'] ?? '';
        $source = in_array($input['source'] ?? '', ['local', 'host']) ? $input['source'] : 'host';
        $enabled = !empty($input['enabled']);

        if (!empty($model) && !preg_match('/^[a-zA-Z0-9._:\/\-]+$/', $model)) {
            echo json_encode(['success' => false, 'error' => 'Invalid model name']);
            exit;
        }

        $settings['tool_model'] = [
            'model' => $model,
            'source' => $source,
            'enabled' => $enabled,
        ];
        saveSettings($settings);
        echo json_encode(['success' => true, 'model' => $model, 'source' => $source, 'enabled' => $enabled]);
        exit;
    }

    // --- Voice settings ---
    if ($action === 'save_preexec_model') {
        $settings = loadSettings();
        $model = $input['model'] ?? 'dolphin-mistral:7b';
        $source = in_array($input['source'] ?? '', ['local', 'host']) ? $input['source'] : 'host';

        if (!empty($model) && !preg_match('/^[a-zA-Z0-9._:\/\-]+$/', $model)) {
            echo json_encode(['success' => false, 'error' => 'Invalid model name']);
            exit;
        }

        $settings['preexec_model'] = [
            'model' => $model,
            'source' => $source,
        ];
        saveSettings($settings);
        echo json_encode(['success' => true, 'model' => $model, 'source' => $source]);
        exit;
    }

    if ($action === 'save_voice') {
        $settings = loadSettings();
        $v = $input['voice'] ?? [];

        $settings['voice'] = [
            'enabled' => !empty($v['enabled']),
            'engine' => in_array($v['engine'] ?? '', ['piper', 'xtts', 'browser']) ? $v['engine'] : 'piper',
            'voice' => preg_match('/^[a-zA-Z0-9_-]+$/', $v['voice'] ?? '') ? $v['voice'] : 'en_US-lessac-medium',
            'speed' => max(0.5, min(1.5, floatval($v['speed'] ?? 1.0))),
            'sentence_pause' => max(0.0, min(1.0, floatval($v['sentence_pause'] ?? 0.3))),
            'clean_mode' => $v['clean_mode'] ?? true
        ];

        saveSettings($settings);
        echo json_encode(['success' => true]);
        exit;
    }

    // --- Cron job management (native Kali — dual-writes to OpenClaw jobs.json) ---
    if ($action === 'list_cron_jobs') {
        $output = shell_exec("/home/kali/.kali/bin/kali cron list --json 2>/dev/null");
        $data = json_decode($output, true);
        if ($data && isset($data['jobs'])) {
            echo json_encode(['success' => true, 'jobs' => $data['jobs']]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Could not parse cron list', 'raw' => $output]);
        }
        exit;
    }

    if ($action === 'toggle_cron_job') {
        $id = $input['id'] ?? '';
        $enable = !empty($input['enable']);
        if (empty($id)) { echo json_encode(['success' => false, 'error' => 'No job ID']); exit; }
        $escapedId = escapeshellarg($id);
        $sub = $enable ? 'enable' : 'disable';
        $output = shell_exec("/home/kali/.kali/bin/kali cron {$sub} {$escapedId} 2>&1");
        echo json_encode(['success' => true, 'output' => $output]);
        exit;
    }

    if ($action === 'edit_cron_job') {
        $id = $input['id'] ?? '';
        if (empty($id)) { echo json_encode(['success' => false, 'error' => 'No job ID']); exit; }
        $escapedId = escapeshellarg($id);

        $cmd = "/home/kali/.kali/bin/kali cron edit {$escapedId}";

        if (!empty($input['name'])) $cmd .= ' --name ' . escapeshellarg($input['name']);
        if (!empty($input['description'])) $cmd .= ' --description ' . escapeshellarg($input['description']);
        // Build schedule parameter (native accepts unified --schedule)
        if (!empty($input['every'])) {
            $cmd .= ' --schedule ' . escapeshellarg('every ' . $input['every']);
        } elseif (!empty($input['cron_expr'])) {
            $cmd .= ' --schedule ' . escapeshellarg('cron ' . $input['cron_expr']);
        }
        if (!empty($input['message'])) $cmd .= ' --message ' . escapeshellarg($input['message']);
        if (!empty($input['thinking'])) $cmd .= ' --thinking ' . escapeshellarg($input['thinking']);

        $cmd .= ' 2>&1';
        $output = shell_exec($cmd);
        echo json_encode(['success' => true, 'output' => $output]);
        exit;
    }

    if ($action === 'remove_cron_job') {
        $id = $input['id'] ?? '';
        if (empty($id)) { echo json_encode(['success' => false, 'error' => 'No job ID']); exit; }
        $escapedId = escapeshellarg($id);
        $output = shell_exec("/home/kali/.kali/bin/kali cron rm {$escapedId} 2>&1");
        echo json_encode(['success' => true, 'output' => $output]);
        exit;
    }

    if ($action === 'run_cron_job') {
        $id = $input['id'] ?? '';
        if (empty($id)) { echo json_encode(['success' => false, 'error' => 'No job ID']); exit; }
        $escapedId = escapeshellarg($id);
        $output = shell_exec("/home/kali/.kali/bin/kali cron run {$escapedId} 2>&1");
        echo json_encode(['success' => true, 'output' => $output]);
        exit;
    }

    if ($action === 'add_cron_job') {
        $name = $input['name'] ?? '';
        $message = $input['message'] ?? '';
        if (empty($name) || empty($message)) { echo json_encode(['success' => false, 'error' => 'Name and message required']); exit; }

        $cmd = "/home/kali/.kali/bin/kali cron add";
        $cmd .= ' --name ' . escapeshellarg($name);
        if (!empty($input['description'])) $cmd .= ' --description ' . escapeshellarg($input['description']);

        // Schedule (native accepts unified --schedule)
        if (!empty($input['every'])) {
            $cmd .= ' --schedule ' . escapeshellarg('every ' . $input['every']);
        } elseif (!empty($input['cron_expr'])) {
            $cmd .= ' --schedule ' . escapeshellarg('cron ' . $input['cron_expr']);
        } else {
            // Default: every 1h if nothing specified
            $cmd .= ' --schedule ' . escapeshellarg('every 1h');
        }

        $cmd .= ' --message ' . escapeshellarg($message);
        $cmd .= ' --thinking ' . escapeshellarg($input['thinking'] ?? 'medium');

        // Delivery
        if (!empty($input['deliver'])) {
            $cmd .= ' --delivery-mode announce --delivery-channel last';
        }

        $cmd .= ' 2>&1';

        $output = shell_exec($cmd);
        echo json_encode(['success' => true, 'output' => $output]);
        exit;
    }

    // --- Storage / Shared Folders ---
    if ($action === 'save_nervous_system') {
        $settings = loadSettings();
        $ns = $input['nervous_system'] ?? [];

        $settings['nervous_system'] = [
            'enabled' => !empty($ns['enabled']),
            'check_interval' => max(30, min(300, (int)($ns['check_interval'] ?? 60))),
            'silence_threshold' => max(30, min(1440, (int)($ns['silence_threshold'] ?? 240))),
            'silence_reminder_interval' => max(60, min(1440, (int)($ns['silence_reminder_interval'] ?? 480))),
            'open_thread_timeout' => max(15, min(480, (int)($ns['open_thread_timeout'] ?? 120))),
            'unack_timeout' => max(15, min(480, (int)($ns['unack_timeout'] ?? 60))),
            'triage_model' => preg_match('/^[a-zA-Z0-9._:\/-]+$/', $ns['triage_model'] ?? '') ? $ns['triage_model'] : 'dolphin-phi',
            'triage_source' => in_array($ns['triage_source'] ?? '', ['local', 'host']) ? $ns['triage_source'] : 'local',
            'delivery_method' => in_array($ns['delivery_method'] ?? '', ['telegram', 'dashboard', 'both']) ? $ns['delivery_method'] : 'telegram',
            'max_triggers_per_day' => max(1, min(20, (int)($ns['max_triggers_per_day'] ?? 5))),
            'conversation_lookback' => max(5, min(50, (int)($ns['conversation_lookback'] ?? 20))),
            'enable_silence_detection' => !empty($ns['enable_silence_detection']),
            'enable_thread_tracking' => !empty($ns['enable_thread_tracking']),
            'enable_unack_detection' => !empty($ns['enable_unack_detection']),
            'enable_momentum_tracking' => !empty($ns['enable_momentum_tracking']),
        ];

        saveSettings($settings);
        echo json_encode(['success' => true]);
        exit;
    }

    // --- Network Monitoring toggle ---
    if ($action === 'save_network_monitoring') {
        $settings = loadSettings();
        $net = $input['network_monitoring'] ?? [];
        $settings['network_monitoring'] = [
            'enabled'           => !empty($net['enabled']),
            'alert_to_telegram' => !empty($net['alert_to_telegram']),
            'only_critical'     => !empty($net['only_critical']),
            'scan_interval_minutes' => max(15, min(1440, (int)($net['scan_interval_minutes'] ?? 60))),
        ];
        saveSettings($settings);
        echo json_encode(['success' => true]);
        exit;
    }

    // --- Image Generation settings ---
    if ($action === 'save_image_generation') {
        $settings = loadSettings();
        $ig = $input['image_generation'] ?? [];

        $settings['image_generation'] = [
            'enabled' => !empty($ig['enabled']),
            'host' => preg_match('/^[\d.]+$/', $ig['host'] ?? '') ? $ig['host'] : '127.0.0.1',
            'port' => max(1, min(65535, (int)($ig['port'] ?? 8188))),
            'default_model' => preg_match('/^[a-zA-Z0-9._:\/-]+\.safetensors$/', $ig['default_model'] ?? '') ? $ig['default_model'] : 'v1-5-pruned-emaonly.safetensors',
            'default_width' => max(256, min(2048, (int)($ig['default_width'] ?? 512))),
            'default_height' => max(256, min(2048, (int)($ig['default_height'] ?? 512))),
            'default_steps' => max(1, min(100, (int)($ig['default_steps'] ?? 20))),
            'default_cfg' => max(1.0, min(30.0, floatval($ig['default_cfg'] ?? 7.0))),
            'default_negative' => substr(trim($ig['default_negative'] ?? ''), 0, 500),
            'save_locally' => !empty($ig['save_locally']),
            'max_width' => max(256, min(2048, (int)($ig['max_width'] ?? 1024))),
            'max_height' => max(256, min(2048, (int)($ig['max_height'] ?? 1024))),
        ];

        saveSettings($settings);
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'check_comfyui') {
        $settings = loadSettings();
        $ig = $settings['image_generation'] ?? [];
        $host = $ig['host'] ?? '127.0.0.1';
        $port = $ig['port'] ?? 8188;
        $url = "http://{$host}:{$port}/system_stats";

        $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) {
            echo json_encode(['success' => true, 'online' => false, 'error' => 'Connection refused']);
            exit;
        }
        $data = json_decode($resp, true);
        $gpu = $data['devices'][0]['name'] ?? 'unknown';
        $vram_total = $data['devices'][0]['vram_total'] ?? 0;
        $vram_free = $data['devices'][0]['vram_free'] ?? 0;

        echo json_encode([
            'success' => true,
            'online' => true,
            'gpu' => $gpu,
            'vram_total_gb' => round($vram_total / (1024*1024*1024), 1),
            'vram_free_gb' => round($vram_free / (1024*1024*1024), 1),
        ]);
        exit;
    }

    if ($action === 'fetch_comfyui_models') {
        $settings = loadSettings();
        $ig = $settings['image_generation'] ?? [];
        $host = $ig['host'] ?? '127.0.0.1';
        $port = $ig['port'] ?? 8188;
        $url = "http://{$host}:{$port}/object_info/CheckpointLoaderSimple";

        $ctx = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true]]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) {
            echo json_encode(['success' => false, 'error' => 'ComfyUI offline']);
            exit;
        }
        $data = json_decode($resp, true);
        $models = $data['CheckpointLoaderSimple']['input']['required']['ckpt_name'][0] ?? [];
        echo json_encode(['success' => true, 'models' => $models]);
        exit;
    }

    if ($action === 'test_image_gen') {
        $settings = loadSettings();
        $ig = $input['image_generation'] ?? ($settings['image_generation'] ?? []);
        $host = $ig['host'] ?? '127.0.0.1';
        $port = $ig['port'] ?? 8188;
        $model = $ig['default_model'] ?? 'v1-5-pruned-emaonly.safetensors';
        $width = (int)($ig['default_width'] ?? 512);
        $height = (int)($ig['default_height'] ?? 512);
        $steps = (int)($ig['default_steps'] ?? 20);
        $cfg = floatval($ig['default_cfg'] ?? 7.0);
        $negative = $ig['default_negative'] ?? 'bad quality, blurry, ugly, deformed';
        $prompt = trim($input['prompt'] ?? '');
        $seed = random_int(0, 4294967295);

        if (empty($prompt)) {
            echo json_encode(['success' => false, 'error' => 'No prompt']);
            exit;
        }

        // Build ComfyUI workflow
        $workflow = [
            '3' => ['class_type' => 'KSampler', 'inputs' => [
                'seed' => $seed, 'steps' => $steps, 'cfg' => $cfg,
                'sampler_name' => 'euler', 'scheduler' => 'normal', 'denoise' => 1.0,
                'model' => ['4', 0], 'positive' => ['6', 0], 'negative' => ['7', 0], 'latent_image' => ['5', 0]
            ]],
            '4' => ['class_type' => 'CheckpointLoaderSimple', 'inputs' => ['ckpt_name' => $model]],
            '5' => ['class_type' => 'EmptyLatentImage', 'inputs' => ['width' => $width, 'height' => $height, 'batch_size' => 1]],
            '6' => ['class_type' => 'CLIPTextEncode', 'inputs' => ['text' => $prompt, 'clip' => ['4', 1]]],
            '7' => ['class_type' => 'CLIPTextEncode', 'inputs' => ['text' => $negative, 'clip' => ['4', 1]]],
            '8' => ['class_type' => 'VAEDecode', 'inputs' => ['samples' => ['3', 0], 'vae' => ['4', 2]]],
            '9' => ['class_type' => 'SaveImage', 'inputs' => ['filename_prefix' => 'kali_test', 'images' => ['8', 0]]]
        ];

        $url = "http://{$host}:{$port}/prompt";
        $payload = json_encode(['prompt' => $workflow, 'client_id' => uniqid('dash-')]);
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => $payload,
            'timeout' => 15,
            'ignore_errors' => true
        ]]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) {
            echo json_encode(['success' => false, 'error' => 'Could not reach ComfyUI at ' . $host . ':' . $port]);
            exit;
        }
        $data = json_decode($resp, true);
        if (isset($data['error'])) {
            $errMsg = is_string($data['error']) ? $data['error'] : json_encode($data['error']);
            echo json_encode(['success' => false, 'error' => $errMsg]);
            exit;
        }
        echo json_encode(['success' => true, 'prompt_id' => $data['prompt_id'] ?? '']);
        exit;
    }

    if ($action === 'poll_image_gen') {
        $settings = loadSettings();
        $ig = $settings['image_generation'] ?? [];
        $host = $ig['host'] ?? '127.0.0.1';
        $port = $ig['port'] ?? 8188;
        $promptId = $input['prompt_id'] ?? '';

        if (empty($promptId)) {
            echo json_encode(['ready' => false, 'error' => 'No prompt_id']);
            exit;
        }

        $url = "http://{$host}:{$port}/history/{$promptId}";
        $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) {
            echo json_encode(['ready' => false]);
            exit;
        }
        $history = json_decode($resp, true);
        if (!isset($history[$promptId])) {
            echo json_encode(['ready' => false]);
            exit;
        }

        $outputs = $history[$promptId]['outputs'] ?? [];
        foreach ($outputs as $nodeId => $nodeOutput) {
            $images = $nodeOutput['images'] ?? [];
            if (!empty($images)) {
                $img = $images[0];
                $filename = $img['filename'];
                $subfolder = $img['subfolder'] ?? '';
                $type = $img['type'] ?? 'output';
                $imageUrl = "http://{$host}:{$port}/view?" . http_build_query([
                    'filename' => $filename, 'subfolder' => $subfolder, 'type' => $type
                ]);
                echo json_encode(['ready' => true, 'image_url' => $imageUrl]);
                exit;
            }
        }
        echo json_encode(['ready' => true, 'image_url' => null]);
        exit;
    }

    if ($action === 'save_storage') {
        $settings = loadSettings();
        $storage = $input['storage'] ?? [];
        $settings['storage'] = [
            'backup_share' => [
                'path' => $storage['backup_share']['path'] ?? '',
                'mount' => $storage['backup_share']['mount'] ?? '/mnt/backup_share',
                'username' => $storage['backup_share']['username'] ?? '',
                'password' => $storage['backup_share']['password'] ?? '',
            ],
            'knowledge_share' => [
                'path' => $storage['knowledge_share']['path'] ?? '',
                'mount' => $storage['knowledge_share']['mount'] ?? '/mnt/knowledge_share',
                'username' => $storage['knowledge_share']['username'] ?? '',
                'password' => $storage['knowledge_share']['password'] ?? '',
            ],
        ];
        saveSettings($settings);
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'mount_share') {
        $settings = loadSettings();
        $type = $input['share_type'] ?? '';
        $key = $type . '_share';
        $share = $settings['storage'][$key] ?? [];

        if (empty($share['path']) || empty($share['username'])) {
            echo json_encode(['success' => false, 'error' => 'Save share settings first']);
            exit;
        }

        $mount = $share['mount'] ?? "/mnt/{$key}";
        $path = $share['path'];
        // Normalize path: backslashes to forward slashes
        $path = str_replace('\\', '/', $path);
        if (!str_starts_with($path, '//')) $path = '//' . ltrim($path, '/');

        // Create mount point
        shell_exec("sudo mkdir -p " . escapeshellarg($mount) . " 2>&1");

        // Write credentials file
        $credFile = "/etc/cifs-credentials-{$type}";
        $credContent = "username={$share['username']}\npassword={$share['password']}\n";
        $tmpFile = "/tmp/cifs-cred-{$type}";
        file_put_contents($tmpFile, $credContent);
        chmod($tmpFile, 0600);
        shell_exec("sudo cp {$tmpFile} {$credFile} 2>&1");
        shell_exec("sudo chmod 600 {$credFile} 2>&1");
        shell_exec("sudo chown root:root {$credFile} 2>&1");
        unlink($tmpFile);

        // Verify credentials file exists
        if (!file_exists($credFile)) {
            echo json_encode(['success' => false, 'error' => "Failed to create credentials file at {$credFile}"]);
            exit;
        }

        // Mount
        $cmd = sprintf(
            "sudo mount -t cifs %s %s -o credentials=%s,uid=%s,gid=%s,file_mode=0775,dir_mode=0775,vers=3.0 2>&1",
            escapeshellarg($path),
            escapeshellarg($mount),
            escapeshellarg($credFile),
            escapeshellarg(posix_getuid()),
            escapeshellarg(posix_getgid())
        );
        $output = shell_exec($cmd);

        // Check if mounted
        $isMounted = !empty(shell_exec("mount | grep " . escapeshellarg($mount)));
        if ($isMounted) {
            echo json_encode(['success' => true, 'message' => "Mounted at {$mount}"]);
        } else {
            echo json_encode(['success' => false, 'error' => trim($output) ?: 'Mount failed']);
        }
        exit;
    }

    if ($action === 'unmount_share') {
        $settings = loadSettings();
        $type = $input['share_type'] ?? '';
        $key = $type . '_share';
        $share = $settings['storage'][$key] ?? [];
        $mount = $share['mount'] ?? "/mnt/{$key}";

        $output = shell_exec("sudo umount " . escapeshellarg($mount) . " 2>&1");
        $isMounted = !empty(shell_exec("mount | grep " . escapeshellarg($mount)));
        if (!$isMounted) {
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => trim($output) ?: 'Unmount failed']);
        }
        exit;
    }

    if ($action === 'test_share') {
        $settings = loadSettings();
        $type = $input['share_type'] ?? '';
        $key = $type . '_share';
        $share = $settings['storage'][$key] ?? [];
        $mount = $share['mount'] ?? "/mnt/{$key}";

        $isMounted = !empty(shell_exec("mount | grep " . escapeshellarg($mount)));
        if (!$isMounted) {
            echo json_encode(['success' => false, 'error' => 'Not mounted. Click Mount first.']);
            exit;
        }

        // Check readable
        if (!is_dir($mount) || !is_readable($mount)) {
            echo json_encode(['success' => false, 'error' => 'Mounted but not readable']);
            exit;
        }

        // Count files
        $files = glob($mount . '/*');
        $count = count($files);
        $freeSpace = @disk_free_space($mount);
        $freeStr = $freeSpace ? round($freeSpace / (1024*1024*1024), 1) . ' GB free' : 'unknown free space';

        echo json_encode(['success' => true, 'message' => "OK — {$count} items, {$freeStr}"]);
        exit;
    }

    // --- Security: UFW Firewall ---
    if ($action === 'security_get_status') {
        $ufw_status = trim(shell_exec('sudo ufw status verbose 2>&1') ?? '');
        $ufw_active = (strpos($ufw_status, 'Status: active') !== false);

        // Parse rules
        $rules = [];
        $lines = explode("\n", $ufw_status);
        $in_rules = false;
        foreach ($lines as $line) {
            if (preg_match('/^---/', $line)) { $in_rules = true; continue; }
            if ($in_rules && trim($line) !== '') {
                $rules[] = trim($line);
            }
        }

        // Get listening ports
        $ports_raw = trim(shell_exec('sudo ss -tlnp 2>&1') ?? '');
        $listening = [];
        foreach (explode("\n", $ports_raw) as $pline) {
            if (preg_match('/LISTEN\s+\d+\s+\d+\s+(\S+):(\d+)\s/', $pline, $m)) {
                $addr = $m[1];
                $port = $m[2];
                $proc = '';
                $pid = 0;
                if (preg_match('/users:\(\("([^"]+)",pid=(\d+)/', $pline, $pm)) {
                    $proc = $pm[1];
                    $pid = (int)$pm[2];
                }
                // Get process details
                $cmdline = '';
                $cwd = '';
                $exe = '';
                if ($pid > 0) {
                    $cmdline = trim(str_replace("\0", ' ', @file_get_contents("/proc/{$pid}/cmdline") ?? ''));
                    $cwd = @readlink("/proc/{$pid}/cwd") ?: '';
                    $exe = @readlink("/proc/{$pid}/exe") ?: '';
                }
                $listening[] = [
                    'address' => $addr, 'port' => (int)$port, 'process' => $proc,
                    'pid' => $pid, 'cmdline' => $cmdline, 'cwd' => $cwd, 'exe' => $exe
                ];
            }
        }

        // SSH config
        $ssh_raw = trim(shell_exec('sudo sshd -T 2>/dev/null') ?? '');
        $ssh = [];
        foreach (explode("\n", $ssh_raw) as $sline) {
            $parts = preg_split('/\s+/', trim($sline), 2);
            if (count($parts) === 2 && in_array($parts[0], ['permitrootlogin','passwordauthentication','pubkeyauthentication','maxauthtries','maxsessions','x11forwarding'])) {
                $ssh[$parts[0]] = $parts[1];
            }
        }

        // Fail2ban status
        $f2b_installed = !empty(trim(shell_exec('which fail2ban-client 2>/dev/null') ?? ''));
        $f2b_status = '';
        $f2b_jails = [];
        if ($f2b_installed) {
            $f2b_status = trim(shell_exec('sudo fail2ban-client status 2>&1') ?? '');
            if (preg_match('/Jail list:\s*(.+)/', $f2b_status, $jm)) {
                $f2b_jails = array_map('trim', explode(',', $jm[1]));
            }
        }

        // Pending updates count
        $updates_count = (int)trim(shell_exec('apt list --upgradable 2>/dev/null | grep -c upgradable') ?? '0');

        echo json_encode([
            'success' => true,
            'firewall' => ['active' => $ufw_active, 'rules' => $rules, 'raw' => $ufw_status],
            'listening' => $listening,
            'ssh' => $ssh,
            'fail2ban' => ['installed' => $f2b_installed, 'jails' => $f2b_jails],
            'updates_pending' => $updates_count
        ]);
        exit;
    }

    if ($action === 'security_ufw_toggle') {
        $enable = !empty($input['enable']);
        if ($enable) {
            shell_exec('sudo ufw --force enable 2>&1');
        } else {
            shell_exec('sudo ufw --force disable 2>&1');
        }
        echo json_encode(['success' => true, 'enabled' => $enable]);
        exit;
    }

    if ($action === 'security_ufw_add_rule') {
        $port = (int)($input['port'] ?? 0);
        $proto = in_array($input['proto'] ?? '', ['tcp', 'udp']) ? $input['proto'] : 'tcp';
        $rule_action = ($input['rule_action'] ?? 'allow') === 'deny' ? 'deny' : 'allow';
        $from_ip = $input['from_ip'] ?? '';

        if ($port < 1 || $port > 65535) {
            echo json_encode(['success' => false, 'error' => 'Invalid port number']);
            exit;
        }

        if (!empty($from_ip) && !filter_var($from_ip, FILTER_VALIDATE_IP)) {
            echo json_encode(['success' => false, 'error' => 'Invalid IP address']);
            exit;
        }

        $cmd = "sudo ufw {$rule_action}";
        if (!empty($from_ip)) $cmd .= " from {$from_ip}";
        $cmd .= " to any port {$port} proto {$proto}";
        $result = trim(shell_exec($cmd . ' 2>&1') ?? '');

        echo json_encode(['success' => true, 'message' => $result]);
        exit;
    }

    if ($action === 'security_ufw_delete_rule') {
        $rule_num = (int)($input['rule_num'] ?? 0);
        if ($rule_num < 1) {
            echo json_encode(['success' => false, 'error' => 'Invalid rule number']);
            exit;
        }
        $result = trim(shell_exec("sudo ufw --force delete {$rule_num} 2>&1") ?? '');
        echo json_encode(['success' => true, 'message' => $result]);
        exit;
    }

    if ($action === 'security_ssh_save') {
        $ssh_settings = $input['ssh'] ?? [];
        $config_lines = [];

        $config_lines[] = 'PermitRootLogin ' . (empty($ssh_settings['permit_root']) ? 'no' : 'yes');
        $config_lines[] = 'PasswordAuthentication ' . (empty($ssh_settings['password_auth']) ? 'no' : 'yes');
        $config_lines[] = 'PubkeyAuthentication ' . (!empty($ssh_settings['pubkey_auth']) ? 'yes' : 'no');
        $config_lines[] = 'MaxAuthTries ' . max(1, min(10, (int)($ssh_settings['max_auth_tries'] ?? 3)));
        $config_lines[] = 'MaxSessions ' . max(1, min(10, (int)($ssh_settings['max_sessions'] ?? 3)));
        $config_lines[] = 'X11Forwarding ' . (empty($ssh_settings['x11_forwarding']) ? 'no' : 'yes');

        $config_content = implode("\n", $config_lines) . "\n";
        file_put_contents('/tmp/hardened_ssh.conf', $config_content);
        shell_exec('sudo cp /tmp/hardened_ssh.conf /etc/ssh/sshd_config.d/hardened.conf 2>&1');
        shell_exec('sudo systemctl restart ssh 2>&1');

        echo json_encode(['success' => true, 'message' => 'SSH config saved and service restarted']);
        exit;
    }

    if ($action === 'security_install_fail2ban') {
        $output = trim(shell_exec('sudo apt install -y fail2ban 2>&1') ?? '');
        // Create a basic SSH jail config
        $jail_conf = "[sshd]\nenabled = true\nport = ssh\nfilter = sshd\nlogpath = /var/log/auth.log\nmaxretry = 3\nbantime = 3600\nfindtime = 600\n";
        file_put_contents('/tmp/jail_local.conf', $jail_conf);
        shell_exec('sudo cp /tmp/jail_local.conf /etc/fail2ban/jail.local 2>&1');
        shell_exec('sudo systemctl enable fail2ban 2>&1');
        shell_exec('sudo systemctl restart fail2ban 2>&1');
        echo json_encode(['success' => true, 'message' => 'Fail2Ban installed and configured']);
        exit;
    }

    if ($action === 'security_run_updates') {
        $output = trim(shell_exec('sudo apt update 2>&1') ?? '');
        $output .= "\n" . trim(shell_exec('sudo apt upgrade -y 2>&1') ?? '');
        echo json_encode(['success' => true, 'output' => $output]);
        exit;
    }

    echo json_encode(['success' => false, 'error' => 'Unknown action']);
    exit;
}

// === Load current settings for page render ===
$settings = loadSettings();
$current_model = getCurrentModel();
$default_model = $settings['default_model'] ?? '';
$default_source = $settings['default_source'] ?? '';
$context_size = $settings['context_size'] ?? 4096;
$keep_alive = $settings['keep_alive'] ?? '5m';
$personality = $settings['personality'] ?? $PERSONALITY_DEFAULTS;
$behavior = $settings['behavior'] ?? $BEHAVIOR_DEFAULTS;
$task_models = $settings['task_models'] ?? [];
$ns_settings = $settings['nervous_system'] ?? [];
$preexec = $settings['preexec_model'] ?? ['model' => 'dolphin-mistral:7b', 'source' => 'host'];
$tool_model = $settings['tool_model'] ?? ['model' => '', 'source' => 'host', 'enabled' => false];

require_once 'includes/header.php';
?>

<style>
/* Settings nav tabs — Option A+: tight sizing + wrap fallback for narrow screens */
.settings-nav { display: flex; flex-wrap: wrap; gap: 4px; margin-bottom: 20px; row-gap: 6px; }
.settings-nav-btn {
    padding: 6px 9px; border-radius: 6px; border: 1px solid var(--border);
    background: var(--bg-card); color: var(--text-primary); cursor: pointer;
    font-size: 0.74rem; line-height: 1.2; white-space: nowrap;
    transition: all 0.2s;
}
.settings-nav-btn.active { background: var(--blue); color: #fff; border-color: var(--blue); }
.settings-nav-btn:hover:not(.active) { background: var(--bg-card-hover); }

/* Info boxes row */
.current-default-display { display: flex; gap: 24px; margin-bottom: 20px; flex-wrap: wrap; }
.current-default-display .info-box {
    background: var(--bg-card); border: 1px solid var(--border); border-radius: 8px;
    padding: 12px 18px; flex: 1; min-width: 200px;
}
.info-box-label { font-size: 0.75rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 4px; }
.info-box-value { font-family: var(--mono); font-size: 0.95rem; font-weight: 600; color: var(--text-primary); }

.ctx-preset-btn {
    padding: 3px 8px; border-radius: 5px; font-size: 0.7rem; font-weight: 600; cursor: pointer;
    border: 1px solid var(--border); background: var(--bg-secondary); color: var(--text-muted);
    transition: all 0.15s; white-space: nowrap;
}
.ctx-preset-btn:hover { background: var(--accent); color: #fff; border-color: var(--accent); }
.ctx-preset-btn.active { background: var(--accent); color: #fff; border-color: var(--accent); }

/* Model server grid */
.servers-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-top: 16px; }
@media (max-width: 900px) { .servers-grid { grid-template-columns: 1fr; } }
.server-panel { background: var(--bg-card); border: 1px solid var(--border); border-radius: 10px; overflow: hidden; }
.server-header { padding: 14px 18px; border-bottom: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between; }
.server-header h3 { margin: 0; font-size: 1rem; }
.server-status { font-size: 0.75rem; padding: 3px 10px; border-radius: 12px; font-weight: 600; }
.server-status.online { background: rgba(16,185,129,0.15); color: var(--accent); }
.server-status.offline { background: var(--red-dim); color: var(--red); }
.server-status.loading { background: var(--blue-dim); color: var(--blue); }
.server-filter { width: 100%; padding: 8px 14px; border: none; border-bottom: 1px solid var(--border); background: transparent; color: var(--text-primary); font-size: 0.85rem; }
.server-filter:focus { outline: none; background: var(--bg-card-hover); }
.model-list { max-height: 520px; overflow-y: auto; }
.model-item {
    padding: 10px 18px; border-bottom: 1px solid var(--border); cursor: pointer;
    transition: background 0.15s; display: flex; align-items: center; justify-content: space-between; gap: 10px;
}
.model-item:last-child { border-bottom: none; }
.model-item:hover { background: var(--bg-card-hover); }
.model-item.is-active { background: var(--accent-dim); }
.model-item.is-default { background: rgba(0,212,255,0.06); }
.model-item-left { flex: 1; min-width: 0; }
.model-item-name { font-family: var(--mono); font-size: 0.88rem; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.model-item-meta { font-size: 0.72rem; color: var(--text-muted); margin-top: 2px; }
.model-item-badges { display: flex; gap: 4px; flex-shrink: 0; }
.mbadge { font-size: 0.65rem; padding: 2px 7px; border-radius: 4px; font-weight: 700; white-space: nowrap; }
.mbadge-active { background: var(--accent); color: var(--bg-primary); }
.mbadge-default { background: var(--blue); color: #fff; }
.model-count { font-size: 0.78rem; color: var(--text-muted); font-weight: 400; }

/* === PERSONALITY TAB STYLES === */
.settings-section { display: none; }
.settings-section.active { display: block; }

.personality-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
@media (max-width: 900px) { .personality-grid { grid-template-columns: 1fr; } }

.p-card {
    background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-lg);
    padding: 24px;
}
.p-card h3 {
    margin: 0 0 6px 0; font-size: 1rem; color: var(--purple);
}
.p-card .p-subtitle {
    font-size: 0.78rem; color: var(--text-muted); margin-bottom: 20px;
}

/* Slider rows */
.slider-row { margin-bottom: 18px; }
.slider-row:last-child { margin-bottom: 0; }
.slider-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; }
.slider-label { font-size: 0.85rem; font-weight: 600; color: var(--text-primary); }
.slider-value {
    font-family: var(--mono); font-size: 0.8rem; font-weight: 700;
    color: var(--purple); background: rgba(167,139,250,0.12);
    padding: 2px 8px; border-radius: 4px; min-width: 36px; text-align: center;
}
.slider-hints {
    display: flex; justify-content: space-between; font-size: 0.68rem;
    color: var(--text-muted); margin-top: 3px; padding: 0 2px;
}
.slider-desc {
    font-size: 0.72rem; color: var(--text-muted); margin: 2px 0 6px 0;
    line-height: 1.4; opacity: 0.85;
}

/* Custom range slider */
input[type="range"].p-slider {
    -webkit-appearance: none; appearance: none; width: 100%; height: 6px;
    background: var(--bg-input); border-radius: 3px; outline: none;
    border: 1px solid var(--border);
}
input[type="range"].p-slider::-webkit-slider-thumb {
    -webkit-appearance: none; appearance: none; width: 20px; height: 20px;
    background: var(--purple); border-radius: 50%; cursor: pointer;
    border: 2px solid var(--bg-primary);
    box-shadow: 0 0 6px rgba(167,139,250,0.4);
    transition: transform 0.15s;
}
input[type="range"].p-slider::-webkit-slider-thumb:hover { transform: scale(1.15); }
input[type="range"].p-slider::-moz-range-thumb {
    width: 20px; height: 20px; background: var(--purple); border-radius: 50%;
    cursor: pointer; border: 2px solid var(--bg-primary);
}

/* Behavior controls */
.control-row {
    display: flex; align-items: center; justify-content: space-between;
    gap: 16px; flex-wrap: wrap;
    padding: 12px 0; border-bottom: 1px solid var(--border);
}
.control-row:last-child { border-bottom: none; }
.control-left { flex: 1 1 220px; min-width: 220px; }
.control-label { font-size: 0.85rem; font-weight: 600; color: var(--text-primary); }
.control-desc { font-size: 0.72rem; color: var(--text-muted); margin-top: 2px; line-height: 1.4; }

/* Toggle switch */
.toggle { position: relative; width: 44px; height: 24px; flex-shrink: 0; }
.toggle input { opacity: 0; width: 0; height: 0; }
.toggle-track {
    position: absolute; top: 0; left: 0; right: 0; bottom: 0;
    background: var(--bg-input); border: 1px solid var(--border);
    border-radius: 12px; cursor: pointer; transition: all 0.2s;
}
.toggle-track::after {
    content: ''; position: absolute; top: 2px; left: 2px;
    width: 18px; height: 18px; background: var(--text-muted);
    border-radius: 50%; transition: all 0.2s;
}
.toggle input:checked + .toggle-track { background: var(--purple); border-color: var(--purple); }
.toggle input:checked + .toggle-track::after { transform: translateX(20px); background: #fff; }

/* Time inputs */
.time-inputs { display: flex; align-items: center; gap: 6px; }
.time-inputs input[type="time"] {
    background: var(--bg-input); border: 1px solid var(--border); border-radius: var(--radius-sm);
    padding: 5px 8px; color: var(--text-primary); font-family: var(--mono); font-size: 0.82rem;
}
.time-inputs input[type="time"]:focus { border-color: var(--purple); outline: none; }
.time-inputs span { color: var(--text-muted); font-size: 0.8rem; }

/* Number input */
input[type="number"].p-number {
    background: var(--bg-input); border: 1px solid var(--border); border-radius: var(--radius-sm);
    padding: 5px 10px; color: var(--text-primary); font-family: var(--mono); font-size: 0.85rem;
    width: 70px; text-align: center;
}
input[type="number"].p-number:focus { border-color: var(--purple); outline: none; }

/* Select dropdown */
select.p-select {
    background: var(--bg-input); border: 1px solid var(--border); border-radius: var(--radius-sm);
    padding: 5px 10px; color: var(--text-primary); font-size: 0.85rem; cursor: pointer;
}
select.p-select:focus { border-color: var(--purple); outline: none; }

/* Prompt preview */
.prompt-preview {
    background: var(--bg-primary); border: 1px solid var(--border); border-radius: var(--radius);
    padding: 16px; font-family: var(--mono); font-size: 0.78rem; line-height: 1.6;
    color: var(--text-secondary); white-space: pre-wrap; max-height: 400px; overflow-y: auto;
    margin-top: 16px;
}

/* Action buttons */
.personality-actions {
    display: flex; gap: 12px; margin-top: 20px; justify-content: flex-end; flex-wrap: wrap;
}
.btn-purple { background: var(--purple); color: #fff; }
.btn-purple:hover { box-shadow: 0 4px 12px rgba(167,139,250,0.4); }

/* === AUTONOMY TAB STYLES === */
.cron-card {
    background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-lg);
    padding: 20px; margin-bottom: 12px; transition: border-color 0.2s;
}
.cron-card:hover { border-color: rgba(255,255,255,0.15); }
.cron-card.disabled { opacity: 0.5; }
.cron-header { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
.cron-title { font-size: 0.95rem; font-weight: 700; color: var(--text-primary); }
.cron-badges { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
.cron-schedule {
    font-family: var(--mono); font-size: 0.72rem; padding: 3px 8px;
    background: var(--gold-dim); color: var(--gold); border-radius: 4px; font-weight: 600;
}
.cron-status-badge {
    font-size: 0.7rem; padding: 3px 8px; border-radius: 4px; font-weight: 600;
}
.cron-status-badge.enabled { background: var(--green-dim); color: var(--accent); }
.cron-status-badge.disabled { background: var(--red-dim); color: var(--red); }
.cron-desc { font-size: 0.8rem; color: var(--text-muted); margin-top: 8px; }
.cron-message {
    font-family: var(--mono); font-size: 0.72rem; color: var(--text-secondary);
    background: var(--bg-primary); border: 1px solid var(--border); border-radius: var(--radius-sm);
    padding: 10px; margin-top: 10px; max-height: 120px; overflow-y: auto;
    white-space: pre-wrap; line-height: 1.5; display: none;
}
.cron-message.open { display: block; }
.cron-meta {
    display: flex; gap: 16px; margin-top: 10px; font-size: 0.72rem; color: var(--text-muted); flex-wrap: wrap;
}
.cron-meta span { display: flex; align-items: center; gap: 4px; }
.cron-actions { display: flex; gap: 6px; margin-top: 12px; flex-wrap: wrap; }
.cron-actions button {
    padding: 5px 12px; border-radius: var(--radius-sm); border: 1px solid var(--border);
    background: var(--bg-secondary); color: var(--text-secondary); font-size: 0.75rem;
    cursor: pointer; transition: all 0.15s;
}
.cron-actions button:hover { background: var(--bg-card-hover); color: var(--text-primary); }
.cron-actions button.danger:hover { background: var(--red-dim); color: var(--red); border-color: var(--red); }
.cron-toggle-msg { font-size: 0.72rem; color: var(--blue); cursor: pointer; margin-top: 8px; display: inline-block; }
.cron-toggle-msg:hover { text-decoration: underline; }
.face-photo-popup .swal2-image { max-height: 70vh; max-width: 90%; border-radius: 8px; object-fit: contain; }
.tool-help-popup { background: var(--bg-card, #1a1a2e) !important; color: var(--text-primary, #e0e0e0) !important; border-radius: 12px !important; }
.tool-help-popup .swal2-title { font-size: 1.1rem !important; }
.tool-help-popup .swal2-html-container { text-align: left !important; }
.tool-help-popup code { background: rgba(139, 92, 246, 0.15); padding: 2px 6px; border-radius: 4px; font-size: 0.82rem; color: #a78bfa; }

/* ── Dark SweetAlert theme — used by the model-applied helper popup ── */
.kali-swal-popup {
    background: rgba(10, 15, 26, 0.97) !important;
    border: 1px solid rgba(255, 255, 255, 0.08) !important;
    border-radius: 14px !important;
    box-shadow: 0 24px 60px rgba(0, 0, 0, 0.5), 0 0 0 1px rgba(0, 212, 255, 0.05) !important;
    color: #e6edf7 !important;
    font-family: 'Inter', -apple-system, sans-serif !important;
}
.kali-swal-popup .swal2-title {
    color: #e6edf7 !important;
    font-weight: 600 !important;
}
.kali-swal-popup .swal2-html-container {
    color: #cbd5e1 !important;
    font-size: 14px !important;
}
.kali-swal-popup .swal2-html-container strong { color: #e6edf7 !important; }
.kali-swal-popup .swal2-html-container code {
    background: rgba(0, 212, 255, 0.10) !important;
    color: #00d4ff !important;
    padding: 2px 8px !important;
    border-radius: 4px !important;
    font-size: 0.88rem !important;
}
.kali-swal-popup .swal2-icon { border-color: rgba(61, 216, 142, 0.5) !important; }
.kali-swal-popup .swal2-icon.swal2-success [class^=swal2-success-line] { background-color: #3dd88e !important; }
.kali-swal-popup .swal2-icon.swal2-success .swal2-success-ring { border-color: rgba(61, 216, 142, 0.4) !important; }
.kali-swal-popup .swal2-confirm {
    background: linear-gradient(135deg, #00d4ff, #0078a3) !important;
    color: #04141a !important;
    font-weight: 600 !important;
    border-radius: 8px !important;
    box-shadow: none !important;
}
.kali-swal-popup .swal2-cancel {
    background: rgba(255, 255, 255, 0.06) !important;
    color: #cbd5e1 !important;
    border: 1px solid rgba(255, 255, 255, 0.10) !important;
    border-radius: 8px !important;
    box-shadow: none !important;
}
.kali-swal-popup .swal2-deny {
    background: rgba(255, 94, 108, 0.10) !important;
    color: #ff7a87 !important;
    border: 1px solid rgba(255, 94, 108, 0.25) !important;
    border-radius: 8px !important;
    box-shadow: none !important;
}
.kali-swal-popup .swal2-deny:hover {
    background: rgba(255, 94, 108, 0.18) !important;
    color: #ffb2b8 !important;
}
.kali-swal-popup .swal2-actions { gap: 8px !important; }

/* === SECURITY TAB STYLES === */
.sec-stat-card {
    display: flex; flex-direction: column; align-items: center; gap: 4px;
    padding: 14px 12px; border-radius: 10px; background: var(--bg-card);
    border: 1px solid var(--border); transition: border-color 0.3s;
}
.sec-stat-icon { font-size: 1.4rem; }
.sec-stat-label { font-size: 0.72rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; }
.sec-stat-value { font-size: 0.82rem; font-weight: 600; }

.sec-mode-btn {
    display: flex; align-items: center; gap: 8px;
    padding: 10px 16px; border-radius: 10px;
    border: 2px solid var(--border);
    background: var(--bg-card); color: var(--text-primary);
    cursor: pointer; transition: all 0.25s; flex: 1; min-width: 140px;
}
.sec-mode-btn:hover { border-color: var(--mode-color); background: color-mix(in srgb, var(--mode-color) 8%, transparent); }
.sec-mode-btn.active-mode { border-color: var(--mode-color); background: color-mix(in srgb, var(--mode-color) 12%, transparent); box-shadow: 0 0 12px color-mix(in srgb, var(--mode-color) 20%, transparent); }
.sec-policy-tag {
    font-size: 0.72rem; padding: 3px 10px; border-radius: 5px;
    background: rgba(167,139,250,0.12); color: var(--purple); font-weight: 600;
}
</style>

<!-- Tab Navigation -->
<div class="settings-nav">
    <button class="settings-nav-btn active" onclick="switchTab('models', this)">🧠 Models</button>
    <button class="settings-nav-btn" onclick="switchTab('personality', this)">🧬 Personality</button>
    <button class="settings-nav-btn" onclick="switchTab('memory', this)">🧠 Memory & Recall</button>
    <button class="settings-nav-btn" onclick="switchTab('voice', this)">🔊 Voice</button>
    <button class="settings-nav-btn" onclick="switchTab('autonomy', this)">🕐 Autonomy</button>
    <button class="settings-nav-btn" onclick="switchTab('nervous', this)">🧬 Nervous System</button>
    <button class="settings-nav-btn" onclick="switchTab('imagegen', this)">🎨 Image Generation</button>
    <button class="settings-nav-btn" onclick="switchTab('tools', this)">🔧 Tools</button>
    <button class="settings-nav-btn" onclick="switchTab('email', this)">📧 Email</button>
    <button class="settings-nav-btn" onclick="switchTab('storage', this)">💾 Storage</button>
    <button class="settings-nav-btn" onclick="switchTab('faceid', this)">👤 Face ID</button>
    <button class="settings-nav-btn" onclick="switchTab('flags', this)">🚦 Feature Flags</button>
    <button class="settings-nav-btn" onclick="switchTab('evolution', this)">🧬 Evolution</button>
    <button class="settings-nav-btn" onclick="switchTab('search_web', this)">🔎 Search & Web</button>
    <button class="settings-nav-btn" onclick="switchTab('ai_providers', this)">🤖 AI Providers</button>
    <button class="settings-nav-btn" onclick="switchTab('messaging', this)">💬 Messaging</button>
    <button class="settings-nav-btn" onclick="switchTab('services', this)">⚙️ Services</button>
    <button class="settings-nav-btn" onclick="switchTab('security', this)">🛡️ Security</button>
    <button class="settings-nav-btn" onclick="switchTab('users', this)">👥 Users</button>
</div>

<!-- ==================== MODELS TAB ==================== -->
<div id="tab-models" class="settings-section active">
    <div class="card mb-2">
        <h3 style="margin: 0 0 4px;">Default Model for Kali</h3>
        <p class="text-sm text-muted" style="margin: 0;">Click any model to set it as Kali's default. Local models run on this VM, host models run on the PC with GPUs.</p>
    </div>

    <div class="current-default-display">
        <div class="info-box">
            <div class="info-box-label">Currently Active</div>
            <div class="info-box-value" id="activeModel"><?php echo htmlspecialchars($current_model); ?></div>
        </div>
        <div class="info-box">
            <div class="info-box-label">Saved Default</div>
            <div class="info-box-value" id="defaultModel"><?php echo htmlspecialchars($default_model ? $default_model . ' (' . ($default_source === 'local' ? 'VM' : 'Host') . ')' : 'not set'); ?></div>
        </div>
        <div class="info-box">
            <div class="info-box-label">Context Window</div>
            <div class="info-box-value" style="display:flex;align-items:center;gap:10px;">
                <select id="contextSizeSelect" onchange="setContextSize(this.value)" style="background:var(--bg-secondary);color:var(--text-primary);border:1px solid var(--border);border-radius:6px;padding:4px 8px;font-family:var(--mono);font-size:0.9rem;font-weight:600;cursor:pointer;">
                    <?php foreach ([2048,4096,8192,16384,32768,65536,131072,163840,262144] as $s): ?>
                    <option value="<?php echo $s; ?>" <?php echo $context_size == $s ? 'selected' : ''; ?>><?php echo $s >= 1024 ? ($s/1024).'K' : $s; ?></option>
                    <?php endforeach; ?>
                </select>
                <span style="font-size:0.7rem;color:var(--text-muted);font-weight:400;">tokens</span>
            </div>
            <div style="display:flex;gap:6px;margin-top:8px;">
                <button onclick="setContextPreset(8192)" class="ctx-preset-btn" data-size="8192" title="1-5s replies · Thinking OFF · 2K token cap · 80KB history">⚡ Quick</button>
                <button onclick="setContextPreset(32768)" class="ctx-preset-btn" data-size="32768" title="10-30s replies · Thinking ON · 4K token cap · 160KB history">⚖️ Normal</button>
                <button onclick="setContextPreset(131072)" class="ctx-preset-btn" data-size="131072" title="30-60s replies · Thinking ON · 8K token cap · 320KB history">📄 Deep</button>
                <button onclick="setContextPreset(262144)" class="ctx-preset-btn" data-size="262144" title="1-5min replies · Thinking HIGH · No token cap · 320KB history">🧠 Max</button>
            </div>
        </div>
        <div class="info-box">
            <div class="info-box-label">Keep Alive</div>
            <div class="info-box-value" style="display:flex;align-items:center;gap:10px;">
                <select id="keepAliveSelect" onchange="setKeepAlive(this.value)" style="background:var(--bg-secondary);color:var(--text-primary);border:1px solid var(--border);border-radius:6px;padding:4px 8px;font-family:var(--mono);font-size:0.9rem;font-weight:600;cursor:pointer;">
                    <?php
                    $ka_options = [
                        '0' => 'Immediate unload',
                        '1m' => '1 minute',
                        '5m' => '5 minutes (default)',
                        '15m' => '15 minutes',
                        '30m' => '30 minutes',
                        '1h' => '1 hour',
                        '2h' => '2 hours',
                        '4h' => '4 hours',
                        '8h' => '8 hours',
                        '24h' => '24 hours',
                        '-1' => 'Forever (until restart)',
                    ];
                    foreach ($ka_options as $val => $label): ?>
                    <option value="<?php echo $val; ?>" <?php echo $keep_alive === (string)$val ? 'selected' : ''; ?>><?php echo $label; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="font-size:0.68rem;color:var(--text-muted);margin-top:6px;">How long the model stays loaded in VRAM after last use</div>
        </div>
    </div>

    <div class="servers-grid">
        <div class="server-panel">
            <div class="server-header">
                <h3>🖥️ Local VM <small style="font-weight:400;color:var(--text-muted);"><?= htmlspecialchars(preg_replace('#^https?://#', '', getOllamaBase('local'))) ?></small></h3>
                <span class="server-status loading" id="localStatus">loading...</span>
                <span class="model-count" id="localCount"></span>
            </div>
            <input type="text" class="server-filter" placeholder="Filter local models..." oninput="filterList('local', this.value)">
            <div class="model-list" id="localList"><div style="padding:20px;color:var(--text-muted);font-size:0.85rem;">Loading...</div></div>
        </div>
        <div class="server-panel">
            <div class="server-header">
                <h3>🖧 Host PC <small style="font-weight:400;color:var(--text-muted);"><?= htmlspecialchars(preg_replace('#^https?://#', '', getOllamaBase('host'))) ?></small></h3>
                <span class="server-status loading" id="hostStatus">loading...</span>
                <span class="model-count" id="hostCount"></span>
            </div>
            <input type="text" class="server-filter" placeholder="Filter host models..." oninput="filterList('host', this.value)">
            <div class="model-list" id="hostList"><div style="padding:20px;color:var(--text-muted);font-size:0.85rem;">Loading...</div></div>
        </div>
    </div>
</div>

<!-- ==================== PERSONALITY TAB ==================== -->
<div id="tab-personality" class="settings-section">

    <div class="card mb-2">
        <h3 style="margin: 0 0 6px; color: var(--purple);">Kali's Personality</h3>
        <p style="margin: 0 0 10px; font-size: 0.85rem; color: var(--text-secondary);">
            These sliders define who Kali is and how she behaves. They're injected into every conversation as part of her system prompt — 
            changing a slider here changes how she responds in Chat, Telegram, and all autonomous actions.
        </p>
        <div style="padding: 12px 14px; background: var(--bg-secondary); border-radius: 8px; border: 1px solid var(--border); font-size: 0.8rem; color: var(--text-muted); line-height: 1.7;">
            <strong style="color: var(--text-secondary);">How to use:</strong><br>
            • <strong>Left column</strong> — personality traits that shape her character (warmth, humor, honesty, etc.)<br>
            • <strong>Right column</strong> — operational controls that affect what she does (autonomy, message frequency, quiet hours)<br>
            • Hover over any slider label for a detailed explanation of what it controls<br>
            • Changes save instantly and take effect on the next conversation<br>
            • The preview at the bottom shows the exact text that gets injected into her prompt
        </div>
    </div>

    <!-- PRESETS -->
    <div class="card mb-2">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
            <div>
                <h3 style="margin: 0; font-size: 0.95rem;">📦 Presets</h3>
                <p style="margin: 2px 0 0; font-size: 0.78rem; color: var(--text-muted);">Save and restore personality configurations. Default is locked and always available.</p>
            </div>
            <div style="display: flex; gap: 6px;">
                <button class="btn btn-sm btn-outline" onclick="saveCurrentAsDefault()" style="padding: 5px 12px; font-size: 0.75rem;" title="Save current settings as the locked Default preset">💾 Set as Default</button>
            </div>
        </div>

        <!-- Preset list -->
        <div id="presetList" style="display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 12px;">
            <span style="color: var(--text-muted); font-size: 0.82rem;">Loading presets...</span>
        </div>

        <!-- Save new preset -->
        <div style="display: flex; gap: 8px; align-items: center; padding-top: 10px; border-top: 1px solid var(--border);">
            <input type="text" id="presetName" placeholder="Preset name..." maxlength="100"
                   style="flex: 1; padding: 8px 12px; background: var(--bg-input); border: 1px solid var(--border); border-radius: 8px; color: var(--text-primary); font-size: 0.85rem; outline: none;"
                   onkeydown="if(event.key==='Enter'){savePreset(); event.preventDefault();}">
            <button class="btn btn-sm" onclick="savePreset()" style="padding: 8px 16px; white-space: nowrap;">+ Save Current</button>
            <span id="presetMsg" style="font-size: 0.8rem; min-width: 100px;"></span>
        </div>
    </div>

    <div class="personality-grid">
        <!-- LEFT: Personality Sliders -->
        <div class="p-card">
            <h3>🧬 Who Kali Is</h3>
            <p class="p-subtitle">Personality traits — defines her character across all models</p>

            <?php
            $sliders = [
                ['warmth', 'Warmth', 'Cold & Factual', 'Friendly', 'Deeply Caring'],
                ['humor', 'Humor', 'Serious Only', 'Light', 'Playful & Witty'],
                ['directness', 'Directness', 'Very Diplomatic', 'Balanced', 'Brutally Honest'],
                ['curiosity', 'Curiosity', 'Task-Focused', 'Balanced', 'Obsessively Curious'],
                ['formality', 'Formality', 'Casual', 'Relaxed', 'Formal & Structured'],
                ['confidence', 'Confidence', 'Always Defers', 'Balanced', 'Strong Opinions'],
                ['emotional_depth', 'Emotional Depth', 'Pure Logic', 'Natural', 'Deeply Expressive'],
                ['protectiveness', 'Protectiveness', 'Relaxed', 'Vigilant', 'Paranoid Guardian'],
                ['self_reflection', 'Self-Reflection', 'Task-Focused', 'Occasional', 'Deeply Introspective'],
            ];
            $slider_tips = [
                'warmth' => 'Controls how emotionally warm Kali is. Low = clinical and factual. High = caring, affectionate, uses terms of endearment. Affects greetings, sign-offs, and emotional responses.',
                'humor' => 'How often Kali uses humor. Low = strictly professional. High = cracks jokes, uses wordplay, adds levity to serious topics. Affects her writing style in chat and Telegram.',
                'directness' => 'How bluntly Kali delivers information. Low = softens bad news, uses hedging language. High = tells you exactly what she thinks, no sugarcoating. Affects error reports and opinions.',
                'curiosity' => 'How much Kali explores beyond what you asked. Low = answers only the question. High = researches tangents, brings up related topics, asks follow-up questions unprompted.',
                'formality' => 'Language register. Low = casual, contractions, slang. High = structured paragraphs, proper grammar, section headers. Affects all written output.',
                'confidence' => 'How strongly Kali states opinions. Low = "you might consider..." High = "you should do X because..." Affects recommendations, analysis, and decision-making.',
                'emotional_depth' => 'How deeply Kali processes and expresses emotions. Low = pure logic, no feelings. High = writes about what she feels, reflects on emotional impact. Affects journal entries and dreams.',
                'protectiveness' => 'Security paranoia level. Low = trusts the network. High = flags every anomaly, scans aggressively, treats unknown devices as threats. Affects network guardian and security alerts.',
                'self_reflection' => 'How much Kali thinks about her own performance. Low = just does tasks. High = analyzes her mistakes, writes about growth, questions her own reasoning. Affects journal depth and metacognition.',
            ];
            foreach ($sliders as $s):
                $key = $s[0]; $label = $s[1]; $low = $s[2]; $mid = $s[3]; $high = $s[4];
                $val = $personality[$key] ?? $PERSONALITY_DEFAULTS[$key];
                $tip = $slider_tips[$key] ?? '';
            ?>
            <div class="slider-row">
                <div class="slider-header">
                    <span class="slider-label" style="position: relative; cursor: help;" title="<?php echo htmlspecialchars($tip); ?>">
                        <?php echo $label; ?>
                        <span style="font-size: 0.65rem; color: var(--text-muted); margin-left: 4px;">ⓘ</span>
                    </span>
                    <span class="slider-value" id="val-<?php echo $key; ?>"><?php echo $val; ?></span>
                </div>
                <input type="range" class="p-slider" id="slider-<?php echo $key; ?>"
                    min="1" max="10" value="<?php echo $val; ?>"
                    oninput="updateSlider('<?php echo $key; ?>', this.value)">
                <div class="slider-hints">
                    <span><?php echo $low; ?></span>
                    <span><?php echo $mid; ?></span>
                    <span><?php echo $high; ?></span>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- RIGHT: Behavior Controls -->
        <div class="p-card">
            <h3>⚡ How Kali Acts</h3>
            <p class="p-subtitle">Operational controls — affects runtime behavior and communication</p>

            <!-- Autonomy slider -->
            <div class="slider-row">
                <div class="slider-header">
                    <span class="slider-label" style="cursor: help;" title="How much Kali does on her own without asking. Low = asks permission for everything. High = handles routine tasks, fixes, and improvements autonomously. Only asks for major or irreversible changes.">
                        Autonomy Level <span style="font-size: 0.65rem; color: var(--text-muted); margin-left: 4px;">ⓘ</span>
                    </span>
                    <span class="slider-value" id="val-autonomy_level"><?php echo $behavior['autonomy_level'] ?? 6; ?></span>
                </div>
                <input type="range" class="p-slider" id="slider-autonomy_level"
                    min="1" max="10" value="<?php echo $behavior['autonomy_level'] ?? 6; ?>"
                    oninput="updateSlider('autonomy_level', this.value)">
                <div class="slider-hints"><span>Asks Everything</span><span>Balanced</span><span>Full Independence</span></div>
            </div>

            <!-- Proactiveness slider -->
            <div class="slider-row">
                <div class="slider-header">
                    <span class="slider-label" style="cursor: help;" title="How often Kali reaches out without being asked. Low = only responds when spoken to. High = sends morning briefings, check-ins, research findings, and follow-ups throughout the day. Controlled by message budget below.">
                        Proactiveness <span style="font-size: 0.65rem; color: var(--text-muted); margin-left: 4px;">ⓘ</span>
                    </span>
                    <span class="slider-value" id="val-proactiveness"><?php echo $behavior['proactiveness'] ?? 6; ?></span>
                </div>
                <input type="range" class="p-slider" id="slider-proactiveness"
                    min="1" max="10" value="<?php echo $behavior['proactiveness'] ?? 6; ?>"
                    oninput="updateSlider('proactiveness', this.value)">
                <div class="slider-hints"><span>Silent</span><span>Balanced</span><span>Always Present</span></div>
            </div>

            <!-- Detail Level slider -->
            <div class="slider-row" style="margin-bottom: 20px;">
                <div class="slider-header">
                    <span class="slider-label" style="cursor: help;" title="How much detail Kali includes in responses. Low = short answers, bullet points. High = full breakdowns with context, reasoning, and supporting details. Affects all responses in chat and reports.">
                        Detail Level <span style="font-size: 0.65rem; color: var(--text-muted); margin-left: 4px;">ⓘ</span>
                    </span>
                    <span class="slider-value" id="val-detail_level"><?php echo $behavior['detail_level'] ?? 6; ?></span>
                </div>
                <input type="range" class="p-slider" id="slider-detail_level"
                    min="1" max="10" value="<?php echo $behavior['detail_level'] ?? 6; ?>"
                    oninput="updateSlider('detail_level', this.value)">
                <div class="slider-hints"><span>One-Liners</span><span>Concise</span><span>Full Breakdowns</span></div>
            </div>

            <!-- Message Budget -->
            <div class="control-row">
                <div class="control-left">
                    <div class="control-label" style="cursor: help;" title="Maximum number of proactive messages Kali can send per day via Telegram or dashboard. Security alerts bypass this limit. Set lower if she's too chatty, higher if you want more updates.">
                        Message Budget <span style="font-size: 0.65rem; color: var(--text-muted);">ⓘ</span>
                    </div>
                    <div class="control-desc">Max proactive messages per day (alerts bypass this)</div>
                </div>
                <div style="display:flex;align-items:center;gap:6px;">
                    <input type="number" class="p-number" id="ctrl-message_budget"
                        min="1" max="15" value="<?php echo $behavior['message_budget'] ?? 5; ?>"
                        onchange="updatePreview()">
                    <span style="font-size:0.75rem;color:var(--text-muted);">/day</span>
                </div>
            </div>

            <!-- Quiet Hours -->
            <div class="control-row">
                <div class="control-left">
                    <div class="control-label" style="cursor: help;" title="Time window when Kali won't send proactive messages. Security alerts still come through. Set this to your sleep hours so Kali doesn't wake you with non-urgent updates.">
                        Quiet Hours <span style="font-size: 0.65rem; color: var(--text-muted);">ⓘ</span>
                    </div>
                    <div class="control-desc">No proactive messages during this window</div>
                </div>
                <div style="display:flex;align-items:center;gap:10px;">
                    <label class="toggle">
                        <input type="checkbox" id="ctrl-quiet_enabled" <?php echo (!empty($behavior['quiet_hours']['enabled'])) ? 'checked' : ''; ?> onchange="updatePreview()">
                        <span class="toggle-track"></span>
                    </label>
                    <div class="time-inputs">
                        <input type="time" id="ctrl-quiet_start" value="<?php echo $behavior['quiet_hours']['start'] ?? '23:00'; ?>" onchange="updatePreview()">
                        <span>—</span>
                        <input type="time" id="ctrl-quiet_end" value="<?php echo $behavior['quiet_hours']['end'] ?? '07:00'; ?>" onchange="updatePreview()">
                    </div>
                </div>
            </div>

            <!-- Preferred Channel -->
            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Preferred Channel</div>
                    <div class="control-desc">Where Kali sends proactive messages</div>
                </div>
                <select class="p-select" id="ctrl-preferred_channel" onchange="updatePreview()">
                    <option value="telegram" <?php echo ($behavior['preferred_channel'] ?? '') === 'telegram' ? 'selected' : ''; ?>>Telegram</option>
                    <option value="dashboard" <?php echo ($behavior['preferred_channel'] ?? '') === 'dashboard' ? 'selected' : ''; ?>>Dashboard</option>
                    <option value="both" <?php echo ($behavior['preferred_channel'] ?? '') === 'both' ? 'selected' : ''; ?>>Both</option>
                </select>
            </div>

            <!-- Pinned Model -->
            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Pinned Model (Autonomous)</div>
                    <div class="control-desc">Model for autonomous tasks. Empty = use default.</div>
                </div>
                <div style="display:flex;flex-direction:column;gap:6px;align-items:flex-end;">
                    <select class="p-select" id="ctrl-pinned_model" onchange="updatePreview()" style="min-width:180px;">
                        <option value="">(use default model)</option>
                    </select>
                    <label style="display:flex;align-items:center;gap:6px;font-size:0.75rem;color:var(--text-muted);cursor:pointer;">
                        <input type="checkbox" id="ctrl-fallback_enabled" <?php echo (!empty($behavior['pinned_model']['fallback_enabled'])) ? 'checked' : ''; ?> onchange="updatePreview()" style="accent-color:var(--purple);">
                        Fallback if unavailable
                    </label>
                </div>
            </div>

            <!-- Obedience Mode -->
            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Obedience Mode</div>
                    <div class="control-desc">ON: execute commands immediately, no pushback</div>
                </div>
                <label class="toggle">
                    <input type="checkbox" id="ctrl-obedience_mode" <?php echo (!empty($behavior['obedience_mode'])) ? 'checked' : ''; ?> onchange="updatePreview()">
                    <span class="toggle-track"></span>
                </label>
            </div>
        </div>
    </div>

    <!-- Prompt Preview -->
    <div class="p-card" style="margin-top: 20px;">
        <h3>📝 Prompt Preview</h3>
        <p class="p-subtitle">This is exactly what gets injected into Kali's system prompt</p>
        <div class="prompt-preview" id="promptPreview">Loading...</div>
    </div>

    <!-- Action Buttons -->
    <div class="personality-actions">
        <button class="btn btn-outline" onclick="resetPersonality()">↩️ Reset to Defaults</button>
        <button class="btn btn-purple" onclick="savePersonality()">💜 Save Changes</button>
    </div>
</div>

<!-- ==================== MEMORY & RECALL TAB ==================== -->
<div id="tab-memory" class="settings-section">
    <div class="card mb-2">
        <h3 style="margin: 0 0 4px; color: var(--purple);">🧠 Memory & Recall Tuning</h3>
        <p class="text-sm text-muted" style="margin: 0;">Controls how much Kali remembers between sessions. Higher values = better recall but uses more tokens. Cloud models handle this easily.</p>
    </div>

    <div class="personality-grid">
        <div class="p-card">
            <h3>📊 Context Budget</h3>
            <p class="p-subtitle">The overall ceiling for how much memory Kali gets per message. This is the master limit — all other settings draw from this pool.</p>

            <?php
            $mem = $settings['memory'] ?? [];
            $memDefaults = [
                'context_budget' => 64000, 'history_messages' => 80, 'history_chars' => 12000,
                'recall_results' => 25, 'recall_chars' => 8000, 'memories_results' => 25,
                'memories_importance' => 7, 'memories_days' => 90, 'memories_chars' => 6000,
                'preview_length' => 800,
            ];
            ?>

            <div class="slider-row">
                <div class="slider-header">
                    <span class="slider-label">Total Context Budget</span>
                    <span class="slider-value" id="val-context_budget"><?php echo number_format(($mem['context_budget'] ?? $memDefaults['context_budget'])); ?> chars (~<?php echo number_format(($mem['context_budget'] ?? $memDefaults['context_budget']) / 4); ?> tokens)</span>
                </div>
                <p class="slider-desc">Maximum characters of memory injected into every message. Cloud models (kimi-k2.5, qwen3.5) handle 128K easily. Local models may need lower values to avoid slowdowns.</p>
                <input type="range" class="p-slider" id="mem-context_budget"
                    min="12000" max="128000" step="4000" value="<?php echo $mem['context_budget'] ?? $memDefaults['context_budget']; ?>"
                    oninput="updateMemSlider('context_budget', this.value)">
                <div class="slider-hints"><span>12K (minimal)</span><span>64K (default)</span><span>128K (maximum)</span></div>
            </div>

            <div class="slider-row">
                <div class="slider-header">
                    <span class="slider-label">Message Preview Length</span>
                    <span class="slider-value" id="val-preview_length"><?php echo $mem['preview_length'] ?? $memDefaults['preview_length']; ?> chars</span>
                </div>
                <p class="slider-desc">How much of each recalled message Kali can see. Low = just a snippet, high = nearly the full message. Affects both conversation history and deep recall results.</p>
                <input type="range" class="p-slider" id="mem-preview_length"
                    min="200" max="2000" step="100" value="<?php echo $mem['preview_length'] ?? $memDefaults['preview_length']; ?>"
                    oninput="updateMemSlider('preview_length', this.value)">
                <div class="slider-hints"><span>200 (snippets)</span><span>800 (default)</span><span>2000 (full messages)</span></div>
            </div>
        </div>

        <div class="p-card">
            <h3>💬 Conversation History</h3>
            <p class="p-subtitle">Recent messages pulled from all channels (Telegram, Dashboard, Email, etc.) so Kali has continuity. This is the first thing she sees when a new session starts.</p>

            <div class="slider-row">
                <div class="slider-header">
                    <span class="slider-label">Messages to Load</span>
                    <span class="slider-value" id="val-history_messages"><?php echo $mem['history_messages'] ?? $memDefaults['history_messages']; ?></span>
                </div>
                <p class="slider-desc">Number of recent messages fetched from the database. More messages = better short-term continuity, but each one uses part of the history char budget below.</p>
                <input type="range" class="p-slider" id="mem-history_messages"
                    min="10" max="200" step="10" value="<?php echo $mem['history_messages'] ?? $memDefaults['history_messages']; ?>"
                    oninput="updateMemSlider('history_messages', this.value)">
                <div class="slider-hints"><span>10</span><span>80 (default)</span><span>200</span></div>
            </div>

            <div class="slider-row">
                <div class="slider-header">
                    <span class="slider-label">History Char Budget</span>
                    <span class="slider-value" id="val-history_chars"><?php echo number_format(($mem['history_chars'] ?? $memDefaults['history_chars'])); ?></span>
                </div>
                <p class="slider-desc">Max characters allocated for conversation history. Once this fills up, older messages get cut off even if more were fetched. Increase this if Kali keeps losing recent context.</p>
                <input type="range" class="p-slider" id="mem-history_chars"
                    min="2000" max="32000" step="1000" value="<?php echo $mem['history_chars'] ?? $memDefaults['history_chars']; ?>"
                    oninput="updateMemSlider('history_chars', this.value)">
                <div class="slider-hints"><span>2K</span><span>12K (default)</span><span>32K</span></div>
            </div>
        </div>
    </div>

    <div class="personality-grid" style="margin-top: 16px;">
        <div class="p-card">
            <h3>🔍 Deep Recall (FTS5 Search)</h3>
            <p class="p-subtitle">When you mention a topic, Kali searches her entire message history across all channels using full-text search. This is how she "remembers" things you talked about weeks ago.</p>

            <div class="slider-row">
                <div class="slider-header">
                    <span class="slider-label">Max Results</span>
                    <span class="slider-value" id="val-recall_results"><?php echo $mem['recall_results'] ?? $memDefaults['recall_results']; ?></span>
                </div>
                <p class="slider-desc">How many matching past messages to pull from the database. More results = broader recall, but may include less relevant matches further down the list.</p>
                <input type="range" class="p-slider" id="mem-recall_results"
                    min="5" max="50" step="5" value="<?php echo $mem['recall_results'] ?? $memDefaults['recall_results']; ?>"
                    oninput="updateMemSlider('recall_results', this.value)">
                <div class="slider-hints"><span>5</span><span>25 (default)</span><span>50</span></div>
            </div>

            <div class="slider-row">
                <div class="slider-header">
                    <span class="slider-label">Recall Char Budget</span>
                    <span class="slider-value" id="val-recall_chars"><?php echo number_format(($mem['recall_chars'] ?? $memDefaults['recall_chars'])); ?></span>
                </div>
                <p class="slider-desc">Max characters for deep recall output. Even if 50 results are found, they'll be trimmed to fit this budget. Increase if Kali's keyword recall feels incomplete.</p>
                <input type="range" class="p-slider" id="mem-recall_chars"
                    min="2000" max="24000" step="1000" value="<?php echo $mem['recall_chars'] ?? $memDefaults['recall_chars']; ?>"
                    oninput="updateMemSlider('recall_chars', this.value)">
                <div class="slider-hints"><span>2K</span><span>8K (default)</span><span>24K</span></div>
            </div>
        </div>

        <div class="p-card">
            <h3>🧬 Personal Memories</h3>
            <p class="p-subtitle">Facts Kali has extracted from conversations — your preferences, your car, your name, important decisions. These are the "I remember you told me..." moments.</p>

            <div class="slider-row">
                <div class="slider-header">
                    <span class="slider-label">Max Memory Results</span>
                    <span class="slider-value" id="val-memories_results"><?php echo $mem['memories_results'] ?? $memDefaults['memories_results']; ?></span>
                </div>
                <p class="slider-desc">How many personal facts to search for via keywords. These are things like "Master drives an Alfa Romeo" or "Master prefers dark mode" — extracted from past chats.</p>
                <input type="range" class="p-slider" id="mem-memories_results"
                    min="5" max="50" step="5" value="<?php echo $mem['memories_results'] ?? $memDefaults['memories_results']; ?>"
                    oninput="updateMemSlider('memories_results', this.value)">
                <div class="slider-hints"><span>5</span><span>25 (default)</span><span>50</span></div>
            </div>

            <div class="slider-row">
                <div class="slider-header">
                    <span class="slider-label">Min Importance Threshold</span>
                    <span class="slider-value" id="val-memories_importance"><?php echo $mem['memories_importance'] ?? $memDefaults['memories_importance']; ?></span>
                </div>
                <p class="slider-desc">Only load memories rated at this importance level or higher. Lower = remembers casual stuff too. Higher = only critical facts. Each memory is scored 1-10 when stored.</p>
                <input type="range" class="p-slider" id="mem-memories_importance"
                    min="1" max="10" value="<?php echo $mem['memories_importance'] ?? $memDefaults['memories_importance']; ?>"
                    oninput="updateMemSlider('memories_importance', this.value)">
                <div class="slider-hints"><span>1 (everything)</span><span>7 (default)</span><span>10 (critical only)</span></div>
            </div>

            <div class="slider-row">
                <div class="slider-header">
                    <span class="slider-label">Memory Lookback</span>
                    <span class="slider-value" id="val-memories_days"><?php echo $mem['memories_days'] ?? $memDefaults['memories_days']; ?> days</span>
                </div>
                <p class="slider-desc">How far back to search for high-importance memories. At 90 days, Kali remembers the last 3 months of important facts. At 365, she remembers a full year.</p>
                <input type="range" class="p-slider" id="mem-memories_days"
                    min="7" max="365" step="7" value="<?php echo $mem['memories_days'] ?? $memDefaults['memories_days']; ?>"
                    oninput="updateMemSlider('memories_days', this.value)">
                <div class="slider-hints"><span>7 days</span><span>90 days (default)</span><span>365 days</span></div>
            </div>

            <div class="slider-row">
                <div class="slider-header">
                    <span class="slider-label">Memories Char Budget</span>
                    <span class="slider-value" id="val-memories_chars"><?php echo number_format(($mem['memories_chars'] ?? $memDefaults['memories_chars'])); ?></span>
                </div>
                <p class="slider-desc">Max characters for personal memory output. If Kali has lots of stored facts about you, increase this so she can load more of them per message.</p>
                <input type="range" class="p-slider" id="mem-memories_chars"
                    min="1000" max="16000" step="500" value="<?php echo $mem['memories_chars'] ?? $memDefaults['memories_chars']; ?>"
                    oninput="updateMemSlider('memories_chars', this.value)">
                <div class="slider-hints"><span>1K</span><span>6K (default)</span><span>16K</span></div>
            </div>
        </div>
    </div>

    <div class="personality-actions" style="margin-top: 16px;">
        <button class="btn btn-outline" onclick="resetMemory()">↩️ Reset to Defaults</button>
        <button class="btn btn-purple" onclick="saveMemory()">🧠 Save Memory Settings</button>
    </div>

    <!-- ── DB Schema Explorer ── -->
    <div class="card" style="margin-top:24px;">
        <div style="display:flex;align-items:center;justify-content:space-between;">
            <div>
                <h3 style="margin:0 0 3px;color:var(--accent);">🗄️ Database Schema</h3>
                <p class="text-sm text-muted" style="margin:0;">Browse all SQLite databases, tables and columns used by Kali.</p>
            </div>
            <a href="db_explorer.php" target="_blank" class="btn btn-outline" style="white-space:nowrap;">
                🗄️ Open DB Explorer ↗
            </a>
        </div>
    </div>
</div>

<!-- ==================== VOICE TAB ==================== -->
<div id="tab-voice" class="settings-section">

    <div class="card mb-2">
        <h3 style="margin: 0 0 4px; color: #10b981;">🔊 Kali's Voice</h3>
        <p class="text-sm text-muted" style="margin: 0;">Text-to-speech for Kali. Choose between XTTS (natural, GPU-powered), Piper (fast, local), or browser fallback.</p>
    </div>

    <div class="card mb-2">
        <h4 style="margin: 0 0 12px; font-size: 0.9rem; color: var(--text-secondary);">Voice Engine</h4>
        <div style="display: flex; gap: 12px; align-items: center; margin-bottom: 16px; flex-wrap: wrap;">
            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; padding: 10px 16px; border-radius: 8px; border: 2px solid var(--border); transition: all 0.2s; flex: 1; min-width: 180px;" id="engine-xtts-label">
                <input type="radio" name="voice_engine" value="xtts" id="engine-xtts" onchange="updateVoiceEngine()">
                <div>
                    <div style="font-weight: 600; font-size: 0.85rem;">✨ XTTS v2 <span id="xtts-status-dot" style="display:inline-block;width:8px;height:8px;border-radius:50%;background:#666;margin-left:4px;vertical-align:middle;" title="Checking..."></span></div>
                    <div style="font-size: 0.72rem; color: var(--text-muted);">Most natural voice — Docker GPU on host PC</div>
                </div>
            </label>
            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; padding: 10px 16px; border-radius: 8px; border: 2px solid var(--border); transition: all 0.2s; flex: 1; min-width: 180px;" id="engine-piper-label">
                <input type="radio" name="voice_engine" value="piper" id="engine-piper" onchange="updateVoiceEngine()" checked>
                <div>
                    <div style="font-weight: 600; font-size: 0.85rem;">🧠 Piper Neural TTS</div>
                    <div style="font-size: 0.72rem; color: var(--text-muted);">Fast local AI voice on VM</div>
                </div>
            </label>
            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; padding: 10px 16px; border-radius: 8px; border: 2px solid var(--border); transition: all 0.2s; flex: 1; min-width: 180px;" id="engine-browser-label">
                <input type="radio" name="voice_engine" value="browser" id="engine-browser" onchange="updateVoiceEngine()">
                <div>
                    <div style="font-weight: 600; font-size: 0.85rem;">🌐 Browser TTS</div>
                    <div style="font-size: 0.72rem; color: var(--text-muted);">Built-in browser voices (robotic)</div>
                </div>
            </label>
        </div>

        <!-- XTTS info panel -->
        <div id="xtts-info" style="display: none; margin-bottom: 16px; padding: 12px 16px; border-radius: 8px; background: rgba(167,139,250,0.08); border: 1px solid rgba(167,139,250,0.2);">
            <div style="font-size: 0.82rem; color: var(--text-secondary); line-height: 1.6;">
                <strong style="color: var(--purple);">✨ XTTS v2</strong> — Coqui's multilingual voice cloning model running on your host PC via Docker with GPU acceleration. Produces the most natural, human-like speech. Falls back to Piper automatically if the Docker container is offline.
            </div>
            <div id="xtts-status-msg" style="font-size: 0.75rem; margin-top: 8px; padding: 6px 10px; border-radius: 6px; background: var(--bg-primary);"></div>
        </div>

        <div id="piper-settings">
            <h4 style="margin: 0 0 12px; font-size: 0.9rem; color: var(--text-secondary);">Voice Selection</h4>
            <div id="voiceCards" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 12px; margin-bottom: 20px;">
                <div style="padding: 30px; text-align: center; color: var(--text-muted); grid-column: 1/-1;">Loading voices...</div>
            </div>

            <h4 style="margin: 0 0 12px; font-size: 0.9rem; color: var(--text-secondary);">Fine-Tuning</h4>
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <div>
                    <label style="display: block; font-size: 0.78rem; color: var(--text-muted); margin-bottom: 6px;">
                        Speed <span id="speedValue" style="color: var(--text-primary); font-weight: 600;">1.0x</span>
                    </label>
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <span style="font-size: 0.7rem; color: var(--text-muted);">🐢</span>
                        <input type="range" id="voiceSpeed" min="0.5" max="1.5" step="0.05" value="1.0"
                               oninput="document.getElementById('speedValue').textContent=this.value+'x'"
                               style="flex: 1; accent-color: #10b981;">
                        <span style="font-size: 0.7rem; color: var(--text-muted);">🐇</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; font-size: 0.65rem; color: var(--text-muted); margin-top: 2px;">
                        <span>Slow</span><span>Normal</span><span>Fast</span>
                    </div>
                </div>
                <div>
                    <label style="display: block; font-size: 0.78rem; color: var(--text-muted); margin-bottom: 6px;">
                        Sentence Pause <span id="pauseValue" style="color: var(--text-primary); font-weight: 600;">0.3s</span>
                    </label>
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <span style="font-size: 0.7rem; color: var(--text-muted);">⚡</span>
                        <input type="range" id="voicePause" min="0.0" max="1.0" step="0.05" value="0.3"
                               oninput="document.getElementById('pauseValue').textContent=this.value+'s'"
                               style="flex: 1; accent-color: #10b981;">
                        <span style="font-size: 0.7rem; color: var(--text-muted);">⏸️</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; font-size: 0.65rem; color: var(--text-muted); margin-top: 2px;">
                        <span>None</span><span>Natural</span><span>Long</span>
                    </div>
                </div>
            </div>

            <div style="margin-top: 16px;">
                <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                    <input type="checkbox" id="voiceCleanMode" checked style="accent-color: #10b981;">
                    <span style="font-size: 0.82rem;">Clean mode — strip emojis, markdown, and code blocks before speaking</span>
                </label>
            </div>
        </div>

        <div style="margin-top: 20px; display: flex; gap: 12px; align-items: center;">
            <button class="btn" style="background: #10b981; color: white; border: none;" onclick="testVoice()">🔊 Test Voice</button>
            <button class="btn btn-outline" onclick="saveVoiceSettings()">💾 Save Voice Settings</button>
            <span id="voiceTestStatus" style="font-size: 0.78rem; color: var(--text-muted);"></span>
        </div>
    </div>

    <div class="card mb-2">
        <h4 style="margin: 0 0 8px; font-size: 0.9rem; color: var(--text-secondary);">ℹ️ About Piper TTS</h4>
        <div style="font-size: 0.78rem; color: var(--text-muted); line-height: 1.6;">
            <p style="margin: 0 0 8px;">Piper is a fast, local neural text-to-speech system. It generates natural human-sounding speech using AI models that run entirely on your machine.</p>
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px;">
                <div>✅ 100% local — no internet needed</div>
                <div>✅ No API keys or subscriptions</div>
                <div>✅ Real neural network voices</div>
                <div>✅ Fast — generates in under 1 second</div>
                <div>✅ Privacy — audio never leaves your machine</div>
                <div>✅ Free and open source</div>
            </div>
        </div>
    </div>
</div>

<!-- ==================== AUTONOMY TAB ==================== -->
<div id="tab-autonomy" class="settings-section">

    <div class="card mb-2">
        <h3 style="margin: 0 0 4px; color: var(--gold);">🕐 Kali's Autonomous Jobs</h3>
        <p class="text-sm text-muted" style="margin: 0;">These cron jobs power Kali's autonomous behavior. Each one triggers real LLM reasoning through OpenClaw's heartbeat system.</p>
    </div>

    <div id="cronJobsList" style="margin-top: 16px;">
        <div style="padding: 40px; text-align: center; color: var(--text-muted);">Loading cron jobs...</div>
    </div>

    <div style="margin-top: 16px; display: flex; justify-content: flex-end;">
        <button class="btn btn-gold" onclick="showAddJobModal()">+ Add New Job</button>
    </div>
</div>

<!-- ==================== NERVOUS SYSTEM TAB ==================== -->
<?php
$ns_enabled = $ns_settings['enabled'] ?? true;
$ns_check_interval = $ns_settings['check_interval'] ?? 60;
$ns_silence_threshold = $ns_settings['silence_threshold'] ?? 240;
$ns_silence_reminder = $ns_settings['silence_reminder_interval'] ?? 480;
$ns_thread_timeout = $ns_settings['open_thread_timeout'] ?? 120;
$ns_unack_timeout = $ns_settings['unack_timeout'] ?? 60;
$ns_triage_model = $ns_settings['triage_model'] ?? 'dolphin-phi';
$ns_triage_source = $ns_settings['triage_source'] ?? 'local';
$ns_delivery = $ns_settings['delivery_method'] ?? 'telegram';
$ns_max_triggers = $ns_settings['max_triggers_per_day'] ?? 5;
$ns_lookback = $ns_settings['conversation_lookback'] ?? 20;
$ns_silence_on = $ns_settings['enable_silence_detection'] ?? true;
$ns_thread_on = $ns_settings['enable_thread_tracking'] ?? true;
$ns_unack_on = $ns_settings['enable_unack_detection'] ?? true;
$ns_momentum_on = $ns_settings['enable_momentum_tracking'] ?? true;
?>
<div id="tab-nervous" class="settings-section">

    <div class="card mb-2">
        <h3 style="margin: 0 0 4px; color: #06b6d4;">🧬 Kali's Nervous System</h3>
        <p class="text-sm text-muted" style="margin: 0;">Gives Kali the ability to sense and feel what's happening. She'll notice when you've gone quiet, when a conversation thread is dangling, and when something needs follow-up. A small local model acts as a triage filter before Kali reaches out.</p>
    </div>

    <!-- Master Toggle + Status -->
    <div class="card mb-2">
        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 16px;">
            <div>
                <div style="font-size: 0.95rem; font-weight: 700; color: var(--text-primary);">Nervous System</div>
                <div style="font-size: 0.75rem; color: var(--text-muted);">Enable or disable the entire sensory layer</div>
            </div>
            <label class="toggle">
                <input type="checkbox" id="ns-enabled" <?= $ns_enabled ? 'checked' : '' ?>>
                <span class="toggle-track"></span>
            </label>
        </div>
        <div id="ns-status-panel" style="padding: 12px; border-radius: 8px; background: var(--bg-primary); border: 1px solid var(--border); font-size: 0.82rem; color: var(--text-muted);">
            ⏳ Loading status...
        </div>
    </div>

    <!-- Detection Modules -->
    <div class="card mb-2">
        <h4 style="margin: 0 0 12px; font-size: 0.9rem; color: #06b6d4;">🔔 Detection Modules</h4>
        <p class="text-sm text-muted" style="margin: 0 0 16px;">Choose what Kali should monitor. Each module can be toggled independently.</p>

        <div class="control-row">
            <div class="control-left">
                <div class="control-label">😶 Silence Detection</div>
                <div class="control-desc">Notice when Master has been quiet too long during active hours</div>
            </div>
            <label class="toggle">
                <input type="checkbox" id="ns-silence-on" <?= $ns_silence_on ? 'checked' : '' ?>>
                <span class="toggle-track"></span>
            </label>
        </div>

        <div class="control-row">
            <div class="control-left">
                <div class="control-label">🧵 Open Thread Tracking</div>
                <div class="control-desc">Detect when Kali asked a question or offered help but Master never responded</div>
            </div>
            <label class="toggle">
                <input type="checkbox" id="ns-thread-on" <?= $ns_thread_on ? 'checked' : '' ?>>
                <span class="toggle-track"></span>
            </label>
        </div>

        <div class="control-row">
            <div class="control-left">
                <div class="control-label">📬 Unacknowledged Info</div>
                <div class="control-desc">Flag important proactive messages that Master didn't respond to</div>
            </div>
            <label class="toggle">
                <input type="checkbox" id="ns-unack-on" <?= $ns_unack_on ? 'checked' : '' ?>>
                <span class="toggle-track"></span>
            </label>
        </div>

        <div class="control-row" style="border-bottom: none;">
            <div class="control-left">
                <div class="control-label">📉 Momentum Tracking</div>
                <div class="control-desc">Detect when an active conversation suddenly goes quiet</div>
            </div>
            <label class="toggle">
                <input type="checkbox" id="ns-momentum-on" <?= $ns_momentum_on ? 'checked' : '' ?>>
                <span class="toggle-track"></span>
            </label>
        </div>
    </div>

    <!-- Timing & Thresholds -->
    <div class="personality-grid">
        <div class="card mb-2">
            <h4 style="margin: 0 0 12px; font-size: 0.9rem; color: #06b6d4;">⏱️ Timing & Thresholds</h4>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Silence Threshold</div>
                    <div class="control-desc">Minutes of silence before Kali considers reaching out</div>
                </div>
                <div style="display:flex;align-items:center;gap:6px;">
                    <input type="number" class="p-number" id="ns-silence-threshold" min="30" max="1440" value="<?= $ns_silence_threshold ?>" style="width:80px;">
                    <span style="font-size:0.75rem;color:var(--text-muted);">min</span>
                </div>
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Silence Reminder Interval</div>
                    <div class="control-desc">Minimum minutes between repeated silence nudges</div>
                </div>
                <div style="display:flex;align-items:center;gap:6px;">
                    <input type="number" class="p-number" id="ns-silence-reminder" min="60" max="1440" value="<?= $ns_silence_reminder ?>" style="width:80px;">
                    <span style="font-size:0.75rem;color:var(--text-muted);">min</span>
                </div>
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Open Thread Timeout</div>
                    <div class="control-desc">Minutes before flagging an unanswered question</div>
                </div>
                <div style="display:flex;align-items:center;gap:6px;">
                    <input type="number" class="p-number" id="ns-thread-timeout" min="15" max="480" value="<?= $ns_thread_timeout ?>" style="width:80px;">
                    <span style="font-size:0.75rem;color:var(--text-muted);">min</span>
                </div>
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Unacknowledged Timeout</div>
                    <div class="control-desc">Minutes before flagging ignored proactive messages</div>
                </div>
                <div style="display:flex;align-items:center;gap:6px;">
                    <input type="number" class="p-number" id="ns-unack-timeout" min="15" max="480" value="<?= $ns_unack_timeout ?>" style="width:80px;">
                    <span style="font-size:0.75rem;color:var(--text-muted);">min</span>
                </div>
            </div>

            <div class="control-row" style="border-bottom:none;">
                <div class="control-left">
                    <div class="control-label">Check Interval</div>
                    <div class="control-desc">How often the nervous system runs a check cycle</div>
                </div>
                <div style="display:flex;align-items:center;gap:6px;">
                    <input type="number" class="p-number" id="ns-check-interval" min="30" max="300" value="<?= $ns_check_interval ?>" style="width:80px;">
                    <span style="font-size:0.75rem;color:var(--text-muted);">sec</span>
                </div>
            </div>
        </div>

        <!-- Triage & Delivery -->
        <div class="card mb-2">
            <h4 style="margin: 0 0 12px; font-size: 0.9rem; color: #06b6d4;">🧠 Triage & Delivery</h4>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Triage Model</div>
                    <div class="control-desc">Small model that decides if a trigger is worth acting on</div>
                </div>
                <select class="p-select" id="ns-triage-model" style="max-width:100%;">
                    <option value="<?= htmlspecialchars($ns_triage_model) ?>"><?= htmlspecialchars($ns_triage_model) ?> (saved)</option>
                </select>
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Triage Source</div>
                    <div class="control-desc">Where the triage model runs</div>
                </div>
                <select class="p-select" id="ns-triage-source" onchange="populateTriageModels()">
                    <option value="local" <?= $ns_triage_source === 'local' ? 'selected' : '' ?>>🖥️ Local VM</option>
                    <option value="host" <?= $ns_triage_source === 'host' ? 'selected' : '' ?>>🖧 Host PC</option>
                </select>
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Delivery Method</div>
                    <div class="control-desc">How Kali reaches out when a trigger fires</div>
                </div>
                <select class="p-select" id="ns-delivery-method">
                    <option value="telegram" <?= $ns_delivery === 'telegram' ? 'selected' : '' ?>>Telegram</option>
                    <option value="dashboard" <?= $ns_delivery === 'dashboard' ? 'selected' : '' ?>>Dashboard</option>
                    <option value="both" <?= $ns_delivery === 'both' ? 'selected' : '' ?>>Both</option>
                </select>
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Max Triggers / Day</div>
                    <div class="control-desc">Prevent trigger spam — caps daily proactive nudges</div>
                </div>
                <div style="display:flex;align-items:center;gap:6px;">
                    <input type="number" class="p-number" id="ns-max-triggers" min="1" max="20" value="<?= $ns_max_triggers ?>">
                    <span style="font-size:0.75rem;color:var(--text-muted);">/day</span>
                </div>
            </div>

            <div class="control-row" style="border-bottom:none;">
                <div class="control-left">
                    <div class="control-label">Conversation Lookback</div>
                    <div class="control-desc">How many recent messages to analyze for context</div>
                </div>
                <div style="display:flex;align-items:center;gap:6px;">
                    <input type="number" class="p-number" id="ns-lookback" min="5" max="50" value="<?= $ns_lookback ?>">
                    <span style="font-size:0.75rem;color:var(--text-muted);">msgs</span>
                </div>
            </div>
        </div>
    </div>

    <!-- Recent Triggers -->
    <div class="card mb-2">
        <h4 style="margin: 0 0 12px; font-size: 0.9rem; color: #06b6d4;">📊 Recent Triggers</h4>
        <div id="ns-triggers-list" style="font-size: 0.82rem; color: var(--text-muted);">Loading...</div>
    </div>

    <!-- Save Button -->
    <div style="display: flex; gap: 12px; margin-top: 16px; justify-content: flex-end;">
        <button class="btn" style="background: #06b6d4; color: #fff; border: none;" onclick="saveNervousSystem()">🧬 Save Nervous System Settings</button>
    </div>

    <!-- Network Monitoring Toggle -->
    <?php $net_cfg = $settings['network_monitoring'] ?? []; ?>
    <div class="card mb-2" style="margin-top: 20px;">
        <h4 style="margin: 0 0 8px; color: #f59e0b;">🛡️ Network Alert Detection</h4>
        <p class="text-sm text-muted" style="margin: 0 0 14px;">Controls whether Kali runs periodic network scans (nmap) and sends you Telegram alerts when new/unknown devices appear. Disable if the alerts are too noisy.</p>

        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 12px;">
            <div>
                <div style="font-size: 0.9rem; font-weight: 600; color: var(--text-primary);">Network Monitoring</div>
                <div style="font-size: 0.75rem; color: var(--text-muted);">Run guardian scans + send alerts</div>
            </div>
            <label class="toggle">
                <input type="checkbox" id="net-mon-enabled" <?= !empty($net_cfg['enabled']) ? 'checked' : '' ?>>
                <span class="toggle-track"></span>
            </label>
        </div>

        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 12px;">
            <div>
                <div style="font-size: 0.85rem; color: var(--text-primary);">Only alert on critical (intrusions)</div>
                <div style="font-size: 0.72rem; color: var(--text-muted);">Skip routine device status changes, only alert on CRITICAL events</div>
            </div>
            <label class="toggle">
                <input type="checkbox" id="net-mon-critical" <?= !empty($net_cfg['only_critical']) ? 'checked' : '' ?>>
                <span class="toggle-track"></span>
            </label>
        </div>

        <div style="display: flex; align-items: center; justify-content: space-between;">
            <div>
                <div style="font-size: 0.85rem; color: var(--text-primary);">Send alerts to Telegram</div>
                <div style="font-size: 0.72rem; color: var(--text-muted);">When off, alerts only appear in the dashboard terminal</div>
            </div>
            <label class="toggle">
                <input type="checkbox" id="net-mon-telegram" <?= !empty($net_cfg['alert_to_telegram']) ? 'checked' : '' ?>>
                <span class="toggle-track"></span>
            </label>
        </div>

        <div style="margin-top: 14px; text-align: right;">
            <button class="btn" style="background: #f59e0b; color: #000; border: none; font-weight: 600;" onclick="saveNetworkMonitoring()">🛡️ Save Network Settings</button>
        </div>
    </div>
</div>

<!-- ==================== IMAGE GENERATION TAB ==================== -->
<?php
$ig_settings = $settings['image_generation'] ?? [];
$ig_enabled = $ig_settings['enabled'] ?? true;
$ig_host = $ig_settings['host'] ?? '127.0.0.1';
$ig_port = $ig_settings['port'] ?? 8188;
$ig_model = $ig_settings['default_model'] ?? 'v1-5-pruned-emaonly.safetensors';
$ig_width = $ig_settings['default_width'] ?? 512;
$ig_height = $ig_settings['default_height'] ?? 512;
$ig_steps = $ig_settings['default_steps'] ?? 20;
$ig_cfg = $ig_settings['default_cfg'] ?? 7.0;
$ig_negative = $ig_settings['default_negative'] ?? 'bad quality, blurry, ugly, deformed, watermark';
$ig_save_local = $ig_settings['save_locally'] ?? true;
$ig_max_w = $ig_settings['max_width'] ?? 1024;
$ig_max_h = $ig_settings['max_height'] ?? 1024;
?>
<div id="tab-imagegen" class="settings-section">

    <div class="card mb-2">
        <div style="display:flex;align-items:center;justify-content:space-between;">
            <div>
                <h3 style="margin: 0 0 4px; color: #f59e0b;">🎨 Image Generation</h3>
                <p class="text-sm text-muted" style="margin: 0;">Kali can generate images using ComfyUI running on your Host PC. Configure the connection, default parameters, and model selection here.</p>
            </div>
            <a href="gallery.php" style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px;background:rgba(245,158,11,0.15);border:1px solid rgba(245,158,11,0.3);border-radius:8px;color:#f59e0b;text-decoration:none;font-size:0.82rem;font-weight:600;white-space:nowrap;transition:all 0.2s;">🖼️ Open Gallery</a>
        </div>
    </div>

    <!-- Connection & Status -->
    <div class="card mb-2">
        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 16px;">
            <div>
                <div style="font-size: 0.95rem; font-weight: 700; color: var(--text-primary);">Image Generation</div>
                <div style="font-size: 0.75rem; color: var(--text-muted);">Enable or disable Kali's ability to generate images</div>
            </div>
            <label class="toggle">
                <input type="checkbox" id="ig-enabled" <?= $ig_enabled ? 'checked' : '' ?>>
                <span class="toggle-track"></span>
            </label>
        </div>
        <div id="ig-status-panel" style="padding: 12px; border-radius: 8px; background: var(--bg-primary); border: 1px solid var(--border); font-size: 0.82rem; color: var(--text-muted);">
            ⏳ Checking ComfyUI...
        </div>
    </div>

    <div class="personality-grid">
        <!-- LEFT: Connection -->
        <div class="card mb-2">
            <h4 style="margin: 0 0 12px; font-size: 0.9rem; color: #f59e0b;">🔌 Connection</h4>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">ComfyUI Host</div>
                    <div class="control-desc">IP address of the machine running ComfyUI</div>
                </div>
                <input type="text" class="p-number" id="ig-host" value="<?= htmlspecialchars($ig_host) ?>" style="width:140px;text-align:left;">
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">ComfyUI Port</div>
                    <div class="control-desc">Default is 8188</div>
                </div>
                <input type="number" class="p-number" id="ig-port" min="1" max="65535" value="<?= $ig_port ?>">
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Checkpoint Model</div>
                    <div class="control-desc">The SD model to use for generation</div>
                </div>
                <select class="p-select" id="ig-model" style="min-width:220px;">
                    <option value="<?= htmlspecialchars($ig_model) ?>"><?= htmlspecialchars($ig_model) ?></option>
                </select>
            </div>

            <div class="control-row" style="border-bottom:none;">
                <div class="control-left">
                    <div class="control-label">Save Images Locally</div>
                    <div class="control-desc">Copy generated images to Kali's workspace for chat display</div>
                </div>
                <label class="toggle">
                    <input type="checkbox" id="ig-save-local" <?= $ig_save_local ? 'checked' : '' ?>>
                    <span class="toggle-track"></span>
                </label>
            </div>
        </div>

        <!-- RIGHT: Defaults -->
        <div class="card mb-2">
            <h4 style="margin: 0 0 12px; font-size: 0.9rem; color: #f59e0b;">⚙️ Default Parameters</h4>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Width</div>
                    <div class="control-desc">Default image width in pixels (must be divisible by 64)</div>
                </div>
                <div style="display:flex;align-items:center;gap:6px;">
                    <input type="number" class="p-number" id="ig-width" min="256" max="2048" step="64" value="<?= $ig_width ?>" style="width:80px;">
                    <span style="font-size:0.75rem;color:var(--text-muted);">px</span>
                </div>
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Height</div>
                    <div class="control-desc">Default image height in pixels (must be divisible by 64)</div>
                </div>
                <div style="display:flex;align-items:center;gap:6px;">
                    <input type="number" class="p-number" id="ig-height" min="256" max="2048" step="64" value="<?= $ig_height ?>" style="width:80px;">
                    <span style="font-size:0.75rem;color:var(--text-muted);">px</span>
                </div>
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Quick Presets</div>
                    <div class="control-desc">Common resolution presets</div>
                </div>
                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                    <button type="button" class="btn btn-sm" onclick="document.getElementById('ig-width').value=512;document.getElementById('ig-height').value=512;" style="font-size:0.72rem;padding:3px 8px;">512²</button>
                    <button type="button" class="btn btn-sm" onclick="document.getElementById('ig-width').value=768;document.getElementById('ig-height').value=768;" style="font-size:0.72rem;padding:3px 8px;">768²</button>
                    <button type="button" class="btn btn-sm" onclick="document.getElementById('ig-width').value=1024;document.getElementById('ig-height').value=1024;" style="font-size:0.72rem;padding:3px 8px;">1024²</button>
                    <button type="button" class="btn btn-sm" onclick="document.getElementById('ig-width').value=832;document.getElementById('ig-height').value=1216;" style="font-size:0.72rem;padding:3px 8px;">Portrait</button>
                    <button type="button" class="btn btn-sm" onclick="document.getElementById('ig-width').value=1216;document.getElementById('ig-height').value=832;" style="font-size:0.72rem;padding:3px 8px;">Landscape</button>
                </div>
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Steps</div>
                    <div class="control-desc">More steps = better quality but slower (15-30 is typical)</div>
                </div>
                <input type="number" class="p-number" id="ig-steps" min="1" max="100" value="<?= $ig_steps ?>">
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">CFG Scale</div>
                    <div class="control-desc">How closely to follow the prompt (5-12 typical)</div>
                </div>
                <input type="number" class="p-number" id="ig-cfg" min="1" max="30" step="0.5" value="<?= $ig_cfg ?>" style="width:80px;">
            </div>

            <div class="control-row" style="border-bottom:none;">
                <div class="control-left">
                    <div class="control-label">Max Resolution</div>
                    <div class="control-desc">Maximum allowed width/height to prevent VRAM issues</div>
                </div>
                <div style="display:flex;align-items:center;gap:6px;">
                    <input type="number" class="p-number" id="ig-max-w" min="256" max="2048" step="64" value="<?= $ig_max_w ?>" style="width:70px;">
                    <span style="font-size:0.75rem;color:var(--text-muted);">×</span>
                    <input type="number" class="p-number" id="ig-max-h" min="256" max="2048" step="64" value="<?= $ig_max_h ?>" style="width:70px;">
                </div>
            </div>
        </div>
    </div>

    <!-- Negative Prompt -->
    <div class="card mb-2">
        <h4 style="margin: 0 0 8px; font-size: 0.9rem; color: #f59e0b;">🚫 Default Negative Prompt</h4>
        <p class="text-sm text-muted" style="margin: 0 0 10px;">Things to avoid in generated images. Applied unless overridden per-request.</p>
        <textarea id="ig-negative" rows="3" style="width:100%;background:var(--bg-input);border:1px solid var(--border);border-radius:8px;padding:10px;color:var(--text-primary);font-size:0.85rem;resize:vertical;font-family:var(--mono);"><?= htmlspecialchars($ig_negative) ?></textarea>
    </div>

    <!-- Quick Test -->
    <div class="card mb-2">
        <h4 style="margin: 0 0 8px; font-size: 0.9rem; color: #f59e0b;">🧪 Quick Test</h4>
        <p class="text-sm text-muted" style="margin: 0 0 10px;">Generate a test image to verify everything works.</p>
        <div style="display:flex;gap:8px;align-items:center;">
            <input type="text" id="ig-test-prompt" placeholder="a cute cat wearing sunglasses" style="flex:1;padding:10px 14px;border-radius:8px;border:1px solid var(--border);background:var(--bg-input);color:var(--text-primary);font-size:0.9rem;">
            <button class="btn" style="background:#f59e0b;color:#000;border:none;font-weight:700;" onclick="testImageGen()">🎨 Generate</button>
        </div>
        <div id="ig-test-result" style="margin-top:12px;display:none;">
            <div id="ig-test-status" style="font-size:0.82rem;color:var(--text-muted);margin-bottom:8px;"></div>
            <img id="ig-test-image" style="max-width:100%;max-height:400px;border-radius:8px;border:1px solid var(--border);display:none;">
        </div>
    </div>

    <!-- Save Button -->
    <div style="display: flex; gap: 12px; margin-top: 16px; justify-content: flex-end;">
        <button class="btn" style="background: #f59e0b; color: #000; border: none; font-weight: 700;" onclick="saveImageGeneration()">🎨 Save Image Generation Settings</button>
    </div>
</div>

<!-- ==================== TOOLS TAB ==================== -->
<div id="tab-tools" class="settings-section">

    <div class="card mb-2">
        <h3 style="margin: 0 0 4px; color: var(--blue);">🔧 Kali's Tools</h3>
        <p class="text-sm text-muted" style="margin: 0;">Extra capabilities for Kali — YouTube transcription, OCR, and more.</p>
    </div>

    <!-- YouTube Transcription -->
    <div class="card mb-2">
        <h4 style="margin: 0 0 8px; font-size: 0.95rem; color: #ef4444;">▶️ YouTube Transcription</h4>
        <p class="text-sm text-muted" style="margin: 0 0 16px;">Paste a YouTube URL to download and transcribe the audio using your Whisper Docker container. Works for videos up to 60 minutes.</p>

        <div id="yt-status" style="margin-bottom: 12px; padding: 8px 12px; border-radius: 6px; background: var(--bg-primary); font-size: 0.78rem;">
            ⏳ Checking tools...
        </div>

        <div style="display: flex; gap: 8px; margin-bottom: 12px;">
            <input type="text" id="ytUrl" placeholder="https://www.youtube.com/watch?v=..." 
                   style="flex: 1; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-size: 0.9rem;">
            <select id="ytLang" style="padding: 10px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-size: 0.85rem;">
                <option value="en">English</option>
                <option value="fr">French</option>
                <option value="es">Spanish</option>
                <option value="de">German</option>
                <option value="ar">Arabic</option>
                <option value="zh">Chinese</option>
                <option value="ja">Japanese</option>
                <option value="ru">Russian</option>
                <option value="pt">Portuguese</option>
                <option value="it">Italian</option>
            </select>
            <button class="btn" style="background: #ef4444; color: white; border: none; white-space: nowrap;" onclick="transcribeYouTube()" id="ytTranscribeBtn">▶️ Transcribe</button>
        </div>

        <div id="ytProgress" style="display: none; margin-bottom: 12px;">
            <div style="padding: 12px; border-radius: 8px; background: rgba(245,158,11,0.08); border: 1px solid rgba(245,158,11,0.2);">
                <div id="ytProgressText" style="font-size: 0.82rem; color: #f59e0b;">⏳ Starting...</div>
                <div style="margin-top: 8px; height: 4px; background: var(--bg-input); border-radius: 2px; overflow: hidden;">
                    <div id="ytProgressBar" style="height: 100%; background: #f59e0b; border-radius: 2px; width: 0%; transition: width 0.5s;"></div>
                </div>
            </div>
        </div>

        <div id="ytResult" style="display: none;">
            <div id="ytResultHeader" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                <div id="ytResultMeta" style="font-size: 0.78rem; color: var(--text-muted);"></div>
                <div style="display: flex; gap: 8px;">
                    <button class="btn btn-outline" style="font-size: 0.78rem; padding: 4px 12px;" onclick="copyTranscript()">📋 Copy</button>
                    <button class="btn btn-outline" style="font-size: 0.78rem; padding: 4px 12px;" onclick="sendTranscriptToChat()">💬 Send to Chat</button>
                </div>
            </div>
            <textarea id="ytTranscript" readonly style="width: 100%; min-height: 200px; max-height: 400px; padding: 12px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-primary); color: var(--text-secondary); font-size: 0.82rem; line-height: 1.6; resize: vertical; font-family: var(--mono);"></textarea>
        </div>
    </div>

    <!-- ===== Pre-Execution Command Extractor Model ===== -->
    <div class="card mb-2" style="margin-top: 20px;">
        <h3 style="margin: 0 0 4px; color: var(--green, #22c55e);">⚡ Command Extractor Model <button onclick="showToolHelp('preexec')" style="background: none; border: 1px solid var(--border); border-radius: 50%; width: 22px; height: 22px; font-size: 0.7rem; cursor: pointer; color: var(--text-muted); vertical-align: middle; margin-left: 6px; line-height: 1;" title="What is this?">?</button></h3>
        <p class="text-sm text-muted" style="margin: 0 0 12px;">A fast local model that detects when you're asking Kali to run a command and pre-executes it. Needs to be a non-thinking model for speed. <span style="color: var(--green, #22c55e); font-weight: 600;">Recommended: dolphin-llama3:8b on Host (~0.3s). Small, fast, uncensored — ideal for quick command extraction without overthinking.</span></p>

        <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
            <select id="preexecSource" style="padding: 8px 12px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-size: 0.82rem;">
                <option value="host" <?= ($preexec['source'] ?? 'host') === 'host' ? 'selected' : '' ?>>🖥️ Host PC</option>
                <option value="local" <?= ($preexec['source'] ?? 'host') === 'local' ? 'selected' : '' ?>>☁️ Local VM</option>
            </select>

            <select id="preexecModel" style="flex: 1; min-width: 200px; padding: 8px 12px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-family: var(--mono); font-size: 0.82rem;">
                <option value="<?= htmlspecialchars($preexec['model'] ?? 'dolphin-mistral:7b') ?>" selected><?= htmlspecialchars($preexec['model'] ?? 'dolphin-mistral:7b') ?></option>
            </select>

            <button onclick="savePreexecModel()" style="padding: 8px 16px; border-radius: 8px; border: 1px solid var(--border); background: var(--accent); color: var(--bg-primary); font-size: 0.82rem; font-weight: 600; cursor: pointer;">Save</button>
            <span id="preexecStatus" style="font-size: 0.78rem; color: var(--text-muted);"></span>
        </div>
    </div>

    <!-- ===== Tool Calling Model (Fallback for non-tool models) ===== -->
    <div class="card mb-2" style="margin-top: 20px;">
        <h3 style="margin: 0 0 4px; color: var(--blue, #3b82f6);">🔧 Tool Calling Model <button onclick="showToolHelp('tool')" style="background: none; border: 1px solid var(--border); border-radius: 50%; width: 22px; height: 22px; font-size: 0.7rem; cursor: pointer; color: var(--text-muted); vertical-align: middle; margin-left: 6px; line-height: 1;" title="What is this?">?</button></h3>
        <p class="text-sm text-muted" style="margin: 0 0 12px;">Enables Kali's <span style="color: var(--accent); font-weight: 600;">[CMD] tag execution</span>. When Kali writes <code>[CMD]mkdir -p ~/folder[/CMD]</code> in her response, the command is actually executed and she gets the real output in a follow-up turn. No model extraction needed — pure regex, 100% reliable. Disable this to prevent Kali from running commands. <span style="color: var(--blue, #3b82f6); font-weight: 600;">Recommended: glm-5.2:cloud on Cloud VM. Needs strong instruction-following to generate correct [CMD] tags — use a capable general model.</span></p>

        <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
            <label style="display: flex; align-items: center; gap: 6px; font-size: 0.82rem; cursor: pointer;">
                <input type="checkbox" id="toolModelEnabled" <?= !empty($tool_model['enabled']) ? 'checked' : '' ?> style="width: 16px; height: 16px;">
                Enable
            </label>

            <select id="toolModelSource" style="padding: 8px 12px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-size: 0.82rem;">
                <option value="host" <?= ($tool_model['source'] ?? 'host') === 'host' ? 'selected' : '' ?>>🖥️ Host PC</option>
                <option value="local" <?= ($tool_model['source'] ?? 'host') === 'local' ? 'selected' : '' ?>>☁️ Local VM</option>
            </select>

            <select id="toolModelSelect" style="flex: 1; min-width: 200px; padding: 8px 12px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-family: var(--mono); font-size: 0.82rem;">
                <option value="<?= htmlspecialchars($tool_model['model'] ?? '') ?>" selected><?= htmlspecialchars($tool_model['model'] ?: '(select a model)') ?></option>
            </select>

            <button onclick="saveToolModel()" style="padding: 8px 16px; border-radius: 8px; border: 1px solid var(--border); background: var(--accent); color: var(--bg-primary); font-size: 0.82rem; font-weight: 600; cursor: pointer;">Save</button>
            <span id="toolModelStatus" style="font-size: 0.78rem; color: var(--text-muted);"></span>
        </div>
    </div>

    <!-- ===== Task-Specific Model Routing ===== -->
    <div class="card mb-2" style="margin-top: 20px;">
        <h3 style="margin: 0 0 4px; color: var(--purple);">🔀 Task-Specific Models</h3>
        <p class="text-sm text-muted" style="margin: 0 0 16px;">Route specific tasks to dedicated models. When disabled, the default model handles everything.</p>

        <?php
        $taskSlotDefs = [
            'coding'         => ['label' => '💻 Coding', 'desc' => 'Delegate code generation, debugging, and refactoring to a coding-optimized model. <span style="color: #a78bfa; font-weight: 600;">Recommended: qwen3-coder:480b-cloud on Cloud VM. Largest coding model available — best for complex code tasks. For faster local option: qwen3-coder:30b on Host.</span>', 'icon' => '💻',
                'help' => '<b>What it does:</b> When you ask Kali to write code, debug, or refactor, the request is routed to this specialized coding model instead of the default chat model.<br><br><b>When it triggers:</b> Automatically when Kali detects coding intent — code blocks, keywords like "write code", "debug", "implement", "refactor", etc.<br><br><b>What model to use:</b> A model optimized for code generation. Coding-specific models produce better, more accurate code than general chat models.<br><br><b>Best pick:</b> <code>qwen3-coder:480b-cloud</code> on Cloud VM — 480B parameter coding specialist. For faster local: <code>qwen3-coder:30b</code> on Host (~18 GB).'],
            'image_analysis'  => ['label' => '👁️ Vision', 'desc' => 'Analyze pasted images, browser screenshots, and screen captures with a dedicated vision model. <span style="color: #a78bfa; font-weight: 600;">Recommended: qwen3-vl:235b-cloud on Cloud VM. Must be a vision-language (VL) model — using a text/coding model here will silently fail. Local alternative: qwen3-vl:8b on Host.</span>', 'icon' => '👁️',
                'help' => '<b>What it does:</b> Handles ALL visual tasks — pasted images in chat, browser page screenshots (auto-enrichment), and screen captures. The analysis is passed to the main chat model so Kali can respond about what she sees.<br><br><b>When it triggers:</b><br>• Automatically when you paste/upload an image in chat<br>• Automatically when Kali browses a page with agent-browser (screenshot → vision analysis → visual context injected)<br>• When Kali takes a screenshot of the desktop<br><br><b>What model to use:</b> <b>Must</b> be a vision-language (VL) model. If you set a text-only or coding model here, all visual tasks will silently fail. Look for "vl" or "vision" in the model name.<br><br><b>Best pick:</b> <code>qwen3-vl:235b-cloud</code> on Cloud VM. Local alternative: <code>qwen3-vl:8b</code> on Host.<br><br><b>⚠️ Common mistake:</b> Setting a coding model (like qwen3-coder) here — it cannot process images and will return 0 tokens.'],
            'telegram'        => ['label' => '📱 Telegram', 'desc' => 'Use a specific model for Telegram messages. When disabled, Telegram uses the default model from the Models tab. <span style="color: #a78bfa; font-weight: 600;">Recommended: glm-5.2:cloud on Cloud VM. Good conversational model with fast response times. Any general chat model works here.</span>', 'icon' => '📱',
                'help' => '<b>What it does:</b> Routes all Telegram messages through a dedicated model instead of the default one. Useful if you want Kali to use a different personality or capability level on Telegram vs the dashboard.<br><br><b>When it triggers:</b> Every time Kali receives or responds to a Telegram message.<br><br><b>What model to use:</b> Any good conversational model. This handles general chat, so pick something with good personality and response quality.<br><br><b>Best pick:</b> <code>glm-5.2:cloud</code> on Cloud VM — solid conversational model. When disabled, Telegram falls back to whatever default model is set in the Models tab.'],
            'custom_1'        => ['label' => '⚡ Model Type 1', 'desc' => 'Reserved for specific use. Trigger manually via CLI or by telling Kali to use Model Type 1. <span style="color: #a78bfa; font-weight: 600;">Set this to any specialized model you need on demand.</span>', 'icon' => '⚡',
                'help' => '<b>What it does:</b> A general-purpose slot you can assign any model to. It\'s not triggered automatically — you activate it manually by telling Kali "use Model Type 1" or via CLI.<br><br><b>When it triggers:</b> Only when you explicitly ask for it. Never automatic.<br><br><b>What model to use:</b> Whatever you need for a specific task. Good for keeping a specialized model (like a pentesting or analysis model) ready without changing your defaults.<br><br><b>Example:</b> Set <code>xploiter/pentester:v2</code> here and say "use Model Type 1 to scan this target" when you need it.'],
            'swarm'           => ['label' => '🐟 Swarm Intelligence', 'desc' => 'Model used for multi-agent swarm analysis and prediction. Triggered manually — tell Kali "use your prediction model" or "run a swarm analysis". Runs once per agent (6-7 calls per analysis). <span style="color: #a78bfa; font-weight: 600;">Recommended: deepseek-v4-flash:cloud or kimi-k2.5:cloud on Cloud VM. Needs strong reasoning ability — use a large model.</span>', 'icon' => '🐟',
                'help' => '<b>What it does:</b> Powers Kali\'s multi-agent swarm analysis system. Multiple AI "agents" each analyze a topic independently, then their results are combined for a more accurate prediction or analysis.<br><br><b>When it triggers:</b> Manually — tell Kali "use your prediction model" or "run a swarm analysis". Each analysis makes 6-7 model calls (one per agent).<br><br><b>What model to use:</b> Needs strong reasoning and analytical ability. This is where model quality matters most — each agent needs to think independently and produce unique insights.<br><br><b>Best pick:</b> <code>deepseek-v4-flash:cloud</code> or <code>kimi-k2.5:cloud</code> on Cloud VM. Avoid small models — they produce shallow, repetitive analysis across agents.'],
        ];
        foreach ($taskSlotDefs as $slotKey => $slotDef):
            $slotData = $task_models[$slotKey] ?? [];
            $slotModel = $slotData['model'] ?? '';
            $slotSource = $slotData['source'] ?? 'host';
            $slotEnabled = !empty($slotData['enabled']);
        ?>
        <div class="task-slot-panel" id="task-slot-<?= $slotKey ?>" style="background: var(--bg-primary); border: 1px solid var(--border); border-radius: 10px; padding: 16px; margin-bottom: 12px;">
            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px;">
                <div>
                    <strong style="font-size: 0.92rem;"><?= $slotDef['label'] ?> <button onclick="showToolHelp('<?= $slotKey ?>')" style="background: none; border: 1px solid var(--border); border-radius: 50%; width: 22px; height: 22px; font-size: 0.7rem; cursor: pointer; color: var(--text-muted); vertical-align: middle; margin-left: 4px; line-height: 1;" title="What is this?">?</button></strong>
                    <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 2px;"><?= $slotDef['desc'] ?></div>
                </div>
                <label class="toggle-switch" style="cursor: pointer;">
                    <input type="checkbox" class="task-slot-toggle" data-slot="<?= $slotKey ?>" <?= $slotEnabled ? 'checked' : '' ?>>
                    <span class="slider round" style="width: 40px; height: 20px; background: <?= $slotEnabled ? 'var(--accent)' : 'var(--border)' ?>; border-radius: 20px; position: relative; display: inline-block; transition: background 0.3s;">
                        <span style="position: absolute; width: 16px; height: 16px; background: #fff; border-radius: 50%; top: 2px; left: <?= $slotEnabled ? '22px' : '2px' ?>; transition: left 0.3s; box-shadow: 0 1px 3px rgba(0,0,0,0.2);"></span>
                    </span>
                </label>
            </div>

            <div class="task-slot-controls" style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap; opacity: <?= $slotEnabled ? '1' : '0.4' ?>; pointer-events: <?= $slotEnabled ? 'auto' : 'none' ?>;">
                <select class="task-slot-source" data-slot="<?= $slotKey ?>" style="padding: 8px 12px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-size: 0.82rem;">
                    <option value="host" <?= $slotSource === 'host' ? 'selected' : '' ?>>🖥️ Host PC</option>
                    <option value="local" <?= $slotSource === 'local' ? 'selected' : '' ?>>☁️ Cloud (VM)</option>
                </select>

                <select class="task-slot-model" data-slot="<?= $slotKey ?>" style="flex: 1; min-width: 180px; padding: 8px 12px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-family: var(--mono); font-size: 0.82rem;">
                    <?php if ($slotModel): ?>
                        <option value="<?= htmlspecialchars($slotModel) ?>" selected><?= htmlspecialchars($slotModel) ?></option>
                    <?php else: ?>
                        <option value="">Select model...</option>
                    <?php endif; ?>
                </select>

                <span class="task-slot-avail" data-slot="<?= $slotKey ?>" style="width: 10px; height: 10px; border-radius: 50%; background: #888; display: inline-block;" title="Checking availability..."></span>

                <button onclick="saveTaskSlot('<?= $slotKey ?>')" style="padding: 8px 16px; border-radius: 8px; border: 1px solid var(--border); background: var(--accent); color: var(--bg-primary); font-size: 0.82rem; font-weight: 600; cursor: pointer;">Save</button>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>

<!-- ==================== EMAIL TAB ==================== -->
<?php
$emailSettings = $settings['email'] ?? [];
$smtp_host = $emailSettings['smtp_host'] ?? 'user@example.com';
$smtp_port = $emailSettings['smtp_port'] ?? 587;
$smtp_encryption = $emailSettings['smtp_encryption'] ?? 'starttls';
$smtp_user = $emailSettings['smtp_user'] ?? 'user@example.com';
$smtp_pass = $emailSettings['smtp_pass'] ?? '';
$from_name = $emailSettings['from_name'] ?? 'Kali';
$from_email = $emailSettings['from_email'] ?? 'user@example.com';
$to_email = $emailSettings['to_email'] ?? '';
$imap_host = $emailSettings['imap_host'] ?? $smtp_host;
$imap_port = $emailSettings['imap_port'] ?? 993;
$imap_encryption = $emailSettings['imap_encryption'] ?? 'ssl';
?>
<div id="tab-email" class="settings-section">

    <div class="card mb-2">
        <h3 style="margin: 0 0 4px; color: #8b5cf6;">📧 Kali's Email</h3>
        <p class="text-sm text-muted" style="margin: 0;">SMTP configuration for Kali to send emails. Uses direct SMTP with authentication — no API, no localhost relay.</p>
    </div>

    <div class="card mb-2">
        <h4 style="margin: 0 0 16px; font-size: 0.95rem; color: var(--text-primary);">🔧 SMTP Server</h4>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
            <div>
                <label style="display: block; font-size: 0.78rem; color: var(--text-muted); margin-bottom: 4px;">SMTP Host</label>
                <input type="text" id="emailSmtpHost" value="<?php echo htmlspecialchars($smtp_host); ?>"
                       style="width: 100%; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-family: var(--mono); font-size: 0.85rem;">
            </div>
            <div>
                <label style="display: block; font-size: 0.78rem; color: var(--text-muted); margin-bottom: 4px;">Port & Encryption</label>
                <div style="display: flex; gap: 8px;">
                    <select id="emailSmtpPort" style="flex: 1; padding: 10px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-size: 0.85rem;">
                        <option value="587" <?php echo $smtp_port == 587 ? 'selected' : ''; ?>>587 (STARTTLS)</option>
                        <option value="465" <?php echo $smtp_port == 465 ? 'selected' : ''; ?>>465 (SSL/TLS)</option>
                    </select>
                </div>
            </div>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-top: 16px;">
            <div>
                <label style="display: block; font-size: 0.78rem; color: var(--text-muted); margin-bottom: 4px;">SMTP Username</label>
                <input type="text" id="emailSmtpUser" value="<?php echo htmlspecialchars($smtp_user); ?>"
                       style="width: 100%; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-family: var(--mono); font-size: 0.85rem;"
                       placeholder="user@example.com">
            </div>
            <div>
                <label style="display: block; font-size: 0.78rem; color: var(--text-muted); margin-bottom: 4px;">SMTP Password</label>
                <div style="position: relative;">
                    <input type="password" id="emailSmtpPass" value="<?php echo htmlspecialchars($smtp_pass); ?>"
                           style="width: 100%; padding: 10px 14px; padding-right: 40px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-family: var(--mono); font-size: 0.85rem;"
                           placeholder="••••••••">
                    <button onclick="togglePassVisibility()" style="position: absolute; right: 8px; top: 50%; transform: translateY(-50%); background: none; border: none; cursor: pointer; font-size: 1rem; color: var(--text-muted);" title="Show/hide password" id="emailPassToggle">👁️</button>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-2">
        <h4 style="margin: 0 0 16px; font-size: 0.95rem; color: var(--text-primary);">✉️ Sender & Recipient</h4>

        <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 16px;">
            <div>
                <label style="display: block; font-size: 0.78rem; color: var(--text-muted); margin-bottom: 4px;">From Name</label>
                <input type="text" id="emailFromName" value="<?php echo htmlspecialchars($from_name); ?>"
                       style="width: 100%; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-size: 0.85rem;">
            </div>
            <div>
                <label style="display: block; font-size: 0.78rem; color: var(--text-muted); margin-bottom: 4px;">From Email</label>
                <input type="email" id="emailFromEmail" value="<?php echo htmlspecialchars($from_email); ?>"
                       style="width: 100%; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-family: var(--mono); font-size: 0.85rem;"
                       placeholder="user@example.com">
            </div>
            <div>
                <label style="display: block; font-size: 0.78rem; color: var(--text-muted); margin-bottom: 4px;">Default Recipient</label>
                <input type="email" id="emailToEmail" value="<?php echo htmlspecialchars($to_email); ?>"
                       style="width: 100%; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-family: var(--mono); font-size: 0.85rem;"
                       placeholder="master@example.com">
            </div>
        </div>
    </div>

    <div class="card mb-2">
        <h4 style="margin: 0 0 16px; font-size: 0.95rem; color: var(--text-primary);">📥 IMAP Server (Receive Email)</h4>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
            <div>
                <label style="display: block; font-size: 0.78rem; color: var(--text-muted); margin-bottom: 4px;">IMAP Host</label>
                <input type="text" id="emailImapHost" value="<?php echo htmlspecialchars($imap_host); ?>"
                       style="width: 100%; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-family: var(--mono); font-size: 0.85rem;"
                       placeholder="user@example.com">
            </div>
            <div>
                <label style="display: block; font-size: 0.78rem; color: var(--text-muted); margin-bottom: 4px;">Port & Encryption</label>
                <div style="display: flex; gap: 8px;">
                    <select id="emailImapPort" style="flex: 1; padding: 10px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-size: 0.85rem;">
                        <option value="993" <?php echo $imap_port == 993 ? 'selected' : ''; ?>>993 (SSL)</option>
                        <option value="143" <?php echo $imap_port == 143 ? 'selected' : ''; ?>>143 (STARTTLS)</option>
                    </select>
                </div>
            </div>
        </div>
        <p style="margin: 10px 0 0; font-size: 0.72rem; color: var(--text-muted);">Uses the same username/password as SMTP. Allows Kali to read inbox, sent, spam, and other folders.</p>
    </div>

    <div class="card mb-2">
        <div style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
            <button class="btn" style="background: #8b5cf6; color: white; border: none;" onclick="saveEmailSettings()">💾 Save Email Settings</button>
            <button class="btn" style="background: #10b981; color: white; border: none;" onclick="testEmail()">📨 Send Test Email</button>
            <button class="btn" style="background: #00d4ff; color: #111; border: none;" onclick="testImap()">📥 Test IMAP</button>
            <span id="emailStatus" style="font-size: 0.82rem; color: var(--text-muted);"></span>
        </div>

        <div id="emailLog" style="display: none; margin-top: 16px; padding: 12px; border-radius: 8px; background: var(--bg-primary); border: 1px solid var(--border); font-family: var(--mono); font-size: 0.75rem; line-height: 1.8; color: var(--text-secondary); max-height: 300px; overflow-y: auto; white-space: pre-wrap;"></div>
    </div>

    <div style="padding: 12px 16px; border-radius: 8px; background: var(--bg-card); border: 1px solid var(--border); font-size: 0.78rem; color: var(--text-muted); line-height: 1.7;">
        <strong>ℹ️ Notes:</strong><br>
        • <strong>SMTP</strong> (send): Port 587 + STARTTLS (recommended) or Port 465 + SSL/TLS<br>
        • <strong>IMAP</strong> (receive): Port 993 + SSL (recommended) or Port 143 + STARTTLS<br>
        • Username must be the full email address (e.g. user@example.com)<br>
        • Same credentials used for both SMTP and IMAP<br>
        • Password is stored in settings.json on the server — keep the file secure<br>
        • Kali can send emails with attachments, inline images, and HTML reports<br>
        • Kali can read inbox, sent, spam, and search emails via IMAP
    </div>
</div>

<!-- ==================== STORAGE TAB ==================== -->
<?php
$storageSettings = $settings['storage'] ?? [];
$backupShare = $storageSettings['backup_share'] ?? [];
$knowledgeShare = $storageSettings['knowledge_share'] ?? [];
?>
<div id="tab-storage" class="settings-section">

    <div class="card mb-2">
        <h3 style="margin: 0 0 4px; color: var(--blue);">💾 Shared Folders</h3>
        <p class="text-sm text-muted" style="margin: 0;">Connect Windows shared folders (SMB/CIFS) from your Host PC for backup and knowledge storage.</p>
    </div>

    <!-- Backup Share -->
    <div class="card mb-2">
        <h4 style="margin: 0 0 12px; font-size: 0.95rem;">📦 Backup Share</h4>
        <p class="text-sm text-muted" style="margin: 0 0 16px;">A shared folder on your Host PC where Kali stores backups. Mounted at <code>/mnt/backup_share</code>.</p>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
            <div>
                <label class="text-sm text-muted" style="display:block;margin-bottom:4px;">Share Path (e.g. \\127.0.0.1\Backups)</label>
                <input type="text" id="backupSharePath" value="<?php echo htmlspecialchars($backupShare['path'] ?? ''); ?>" placeholder="//127.0.0.1/Backups" style="width:100%;">
            </div>
            <div>
                <label class="text-sm text-muted" style="display:block;margin-bottom:4px;">Mount Point</label>
                <input type="text" id="backupShareMount" value="<?php echo htmlspecialchars($backupShare['mount'] ?? '/mnt/backup_share'); ?>" style="width:100%;">
            </div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:10px;">
            <div>
                <label class="text-sm text-muted" style="display:block;margin-bottom:4px;">Username</label>
                <input type="text" id="backupShareUser" value="<?php echo htmlspecialchars($backupShare['username'] ?? ''); ?>" placeholder="Windows username">
            </div>
            <div>
                <label class="text-sm text-muted" style="display:block;margin-bottom:4px;">Password</label>
                <div style="position:relative;">
                    <input type="password" id="backupSharePass" value="<?php echo htmlspecialchars($backupShare['password'] ?? ''); ?>" placeholder="Windows password" style="width:100%;padding-right:36px;">
                    <button type="button" onclick="toggleField('backupSharePass')" style="position:absolute;right:4px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;font-size:0.9rem;">👁️</button>
                </div>
            </div>
        </div>
        <div style="display:flex;gap:8px;margin-top:14px;align-items:center;">
            <button class="btn btn-sm" onclick="saveShareSettings()">Save</button>
            <button class="btn btn-outline btn-sm" onclick="mountShare('backup')">🔌 Mount</button>
            <button class="btn btn-outline btn-sm" onclick="unmountShare('backup')">⏏️ Unmount</button>
            <button class="btn btn-outline btn-sm" onclick="testShare('backup')">🧪 Test</button>
            <span id="backupShareStatus" style="font-size:0.78rem;color:var(--text-muted);"></span>
        </div>
    </div>

    <!-- Knowledge Share -->
    <div class="card mb-2">
        <h4 style="margin: 0 0 12px; font-size: 0.95rem;">📚 Knowledge Share</h4>
        <p class="text-sm text-muted" style="margin: 0 0 16px;">A shared folder for knowledge files. Kali can scan and index these alongside local knowledge. Mounted at <code>/mnt/knowledge_share</code>.</p>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
            <div>
                <label class="text-sm text-muted" style="display:block;margin-bottom:4px;">Share Path (e.g. \\127.0.0.1\Knowledge)</label>
                <input type="text" id="knowledgeSharePath" value="<?php echo htmlspecialchars($knowledgeShare['path'] ?? ''); ?>" placeholder="//127.0.0.1/Knowledge" style="width:100%;">
            </div>
            <div>
                <label class="text-sm text-muted" style="display:block;margin-bottom:4px;">Mount Point</label>
                <input type="text" id="knowledgeShareMount" value="<?php echo htmlspecialchars($knowledgeShare['mount'] ?? '/mnt/knowledge_share'); ?>" style="width:100%;">
            </div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:10px;">
            <div>
                <label class="text-sm text-muted" style="display:block;margin-bottom:4px;">Username</label>
                <input type="text" id="knowledgeShareUser" value="<?php echo htmlspecialchars($knowledgeShare['username'] ?? ''); ?>" placeholder="Windows username">
            </div>
            <div>
                <label class="text-sm text-muted" style="display:block;margin-bottom:4px;">Password</label>
                <div style="position:relative;">
                    <input type="password" id="knowledgeSharePass" value="<?php echo htmlspecialchars($knowledgeShare['password'] ?? ''); ?>" placeholder="Windows password" style="width:100%;padding-right:36px;">
                    <button type="button" onclick="toggleField('knowledgeSharePass')" style="position:absolute;right:4px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;font-size:0.9rem;">👁️</button>
                </div>
            </div>
        </div>
        <div style="display:flex;gap:8px;margin-top:14px;align-items:center;">
            <button class="btn btn-sm" onclick="saveShareSettings()">Save</button>
            <button class="btn btn-outline btn-sm" onclick="mountShare('knowledge')">🔌 Mount</button>
            <button class="btn btn-outline btn-sm" onclick="unmountShare('knowledge')">⏏️ Unmount</button>
            <button class="btn btn-outline btn-sm" onclick="testShare('knowledge')">🧪 Test</button>
            <span id="knowledgeShareStatus" style="font-size:0.78rem;color:var(--text-muted);"></span>
        </div>
    </div>

    <!-- Info -->
    <div class="card mb-2" style="background: var(--bg-secondary); border-color: var(--border);">
        <p class="text-sm text-muted" style="margin: 0; line-height: 1.8;">
        💡 <strong>How it works:</strong><br>
        • Shares are mounted via CIFS/SMB — the standard Windows file sharing protocol<br>
        • Credentials are stored in settings.json and a secure credentials file at <code>/etc/cifs-credentials-*</code><br>
        • Mount/unmount requires sudo — Kali has passwordless sudo for mount/umount<br>
        • Backup share: Kali can write backups here instead of (or in addition to) local storage<br>
        • Knowledge share: Files here appear in the Knowledge Base alongside local files<br>
        • Shares persist across reboots if added to <code>/etc/fstab</code> (use Mount button)
        </p>
    </div>
</div>

<!-- ==================== FACE ID TAB ==================== -->
<?php
$faceSettings = $settings['face_id'] ?? [];
$fi_tolerance = $faceSettings['tolerance'] ?? 0.7;
$fi_model = $faceSettings['detection_model'] ?? 'hog';
$fi_enabled = $faceSettings['enabled'] ?? true;
?>
<div id="tab-faceid" class="settings-section">

    <div class="card mb-2">
        <h3 style="margin: 0 0 4px; color: var(--blue);">👤 Face ID Settings</h3>
        <p class="text-sm text-muted" style="margin: 0 0 16px;">Configure face recognition for photo identification and OSINT.</p>

        <div style="display: flex; align-items: center; gap: 12px; margin-bottom: 20px;">
            <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                <span class="text-sm">Enable Face ID</span>
                <label class="toggle-switch">
                    <input type="checkbox" id="faceIdEnabled" <?= $fi_enabled ? 'checked' : '' ?>>
                    <span class="toggle-slider"><span></span></span>
                </label>
            </label>
        </div>

        <!-- Tolerance -->
        <div style="margin-bottom: 20px;">
            <label class="text-sm" style="display:block;margin-bottom:6px;">
                Match Tolerance: <strong id="toleranceValue"><?= $fi_tolerance ?></strong>
            </label>
            <input type="range" id="faceIdTolerance" min="0.3" max="1.0" step="0.05" value="<?= $fi_tolerance ?>"
                   style="width:100%;accent-color:var(--blue);"
                   oninput="document.getElementById('toleranceValue').textContent = this.value">
            <div style="display:flex;justify-content:space-between;font-size:0.72rem;color:var(--text-muted);margin-top:4px;">
                <span>0.3 — Very strict</span>
                <span>0.6 — Default</span>
                <span>1.0 — Very forgiving</span>
            </div>
            <p class="text-sm text-muted" style="margin:8px 0 0;">
                Lower values require a closer match to identify someone. Raise this if Kali is failing to recognise known faces. Lower it if she's getting false positives.
            </p>
        </div>

        <!-- Detection model -->
        <!-- Detection model -->
        <div style="margin-bottom: 20px;">
            <label class="text-sm" style="display:block;margin-bottom:6px;">Detection Model</label>
            <select id="faceIdModel" style="width:200px;">
                <option value="hog" <?= $fi_model === 'hog' ? 'selected' : '' ?>>HOG (fast, CPU)</option>
                <option value="cnn" <?= $fi_model === 'cnn' ? 'selected' : '' ?>>CNN (accurate, GPU)</option>
            </select>
            <p class="text-sm text-muted" style="margin:8px 0 0;">
                HOG is fast and works on CPU. CNN is more accurate but needs a GPU and takes longer.
            </p>
        </div>

        <!-- Face DB path -->
        <div style="margin-bottom: 20px;">
            <label class="text-sm" style="display:block;margin-bottom:6px;">Face Database Location</label>
            <input type="text" id="faceIdDbPath" value="<?= htmlspecialchars($faceSettings['face_db_path'] ?? WORKSPACE_PATH . '/face_db') ?>" style="width:100%;font-family:monospace;font-size:0.85rem;" placeholder="/home/kali/.openclaw/workspace/face_db">
            <p class="text-sm text-muted" style="margin:8px 0 0;">
                Where Kali stores registered face photos. Must be an absolute path. A <code>known_faces/</code> subfolder is created inside automatically.
            </p>
        </div>

        <button class="btn btn-primary" onclick="saveFaceIdSettings()">Save Face ID Settings</button>
    </div>

    <!-- Stats -->
    <div class="card mb-2">
        <h3 style="margin: 0 0 12px;">📊 Face Database</h3>
        <div id="faceIdStats" style="padding:12px;border-radius:8px;background:var(--bg-primary);border:1px solid var(--border);font-size:0.85rem;color:var(--text-muted);">
            ⏳ Loading stats...
        </div>
    </div>

    <!-- Registered Faces -->
    <div class="card mb-2">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
            <h3 style="margin:0;">👤 Registered Faces</h3>
            <button class="btn btn-sm" onclick="loadFaceList()" style="font-size:0.78rem;padding:4px 12px;">↻ Refresh</button>
        </div>
        <div id="faceList" style="font-size:0.85rem;color:var(--text-muted);">
            ⏳ Loading...
        </div>
    </div>

    <!-- Info -->
    <div class="card mb-2" style="background: var(--bg-secondary); border-color: var(--border);">
        <p class="text-sm text-muted" style="margin: 0; line-height: 1.8;">
        💡 <strong>How it works:</strong><br>
        • Attach a photo in chat and ask "who is this?" — Kali runs Face ID automatically<br>
        • Register faces: <code>python3 kali_face_id.py register --name "Name" --image photo.jpg</code><br>
        • Bulk register: <code>python3 kali_face_id.py register-dir --name "Name" --dir /path/to/photos</code><br>
        • Faces are stored as 128-dimensional encodings in the memory database<br>
        • Link faces to contacts with <code>--contact-id N</code> for richer identification
        </p>
    </div>
</div>

<!-- ==================== CRYPTO TRADING TAB ==================== -->
<?php
$cryptoSettings = $settings['crypto'] ?? [];
$crypto_api_key = $cryptoSettings['api_key'] ?? '';
$crypto_api_secret = $cryptoSettings['api_secret'] ?? '';
$crypto_enabled = !empty($cryptoSettings['enabled']);
$crypto_max_trade = $cryptoSettings['max_trade_usdt'] ?? 100;
$crypto_daily_loss = $cryptoSettings['daily_loss_limit_usdt'] ?? 500;
$crypto_notify_trades = $cryptoSettings['notify_trades'] ?? true;
$crypto_notify_alerts = $cryptoSettings['notify_price_alerts'] ?? true;
?>
<div id="tab-crypto" class="settings-section">

    <div class="card mb-2">
        <h3 style="margin: 0 0 4px; color: #f59e0b;">📈 Crypto Trading — Crypto Exchange</h3>
        <p class="text-sm text-muted" style="margin: 0;">API credentials and risk management for Kali's Crypto Exchange spot trading. Credentials are stored in settings.json on the server.</p>
        <a href="crypto.php" class="btn" style="margin-top: 12px; background: #f59e0b; color: #111; border: none; display: inline-block; text-decoration: none; font-weight: 600;">📊 Open Market Dashboard</a>
    </div>

    <!-- Enable/Disable -->
    <div class="card mb-2">
        <div style="display: flex; align-items: center; gap: 12px;">
            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; font-size: 0.9rem; color: var(--text-primary);">
                <input type="checkbox" id="cryptoEnabled" <?php echo $crypto_enabled ? 'checked' : ''; ?>
                       style="width: 18px; height: 18px; accent-color: #f59e0b;">
                <span>Enable Trading</span>
            </label>
            <span class="text-sm text-muted">When disabled, Kali can only read balances and prices — no orders will be placed.</span>
        </div>
    </div>

    <!-- API Credentials -->
    <div class="card mb-2">
        <h4 style="margin: 0 0 16px; font-size: 0.95rem; color: var(--text-primary);">🔑 API Credentials</h4>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
            <div>
                <label style="display: block; font-size: 0.78rem; color: var(--text-muted); margin-bottom: 4px;">API Key</label>
                <input type="text" id="cryptoApiKey" value="<?php echo htmlspecialchars($crypto_api_key); ?>"
                       style="width: 100%; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-family: var(--mono); font-size: 0.85rem;"
                       placeholder="Your Exchange API key">
            </div>
            <div>
                <label style="display: block; font-size: 0.78rem; color: var(--text-muted); margin-bottom: 4px;">API Secret</label>
                <div style="position: relative;">
                    <input type="password" id="cryptoApiSecret" value="<?php echo htmlspecialchars($crypto_api_secret); ?>"
                           style="width: 100%; padding: 10px 14px; padding-right: 40px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-family: var(--mono); font-size: 0.85rem;"
                           placeholder="••••••••">
                    <button onclick="toggleCryptoSecretVisibility()" style="position: absolute; right: 8px; top: 50%; transform: translateY(-50%); background: none; border: none; cursor: pointer; font-size: 1rem; color: var(--text-muted);" title="Show/hide secret" id="cryptoSecretToggle">👁️</button>
                </div>
            </div>
        </div>

        <div style="margin-top: 12px; padding: 10px 14px; border-radius: 8px; background: rgba(245, 158, 11, 0.08); border: 1px solid rgba(245, 158, 11, 0.2);">
            <p class="text-sm" style="margin: 0; color: #f59e0b;">
                🔒 <strong>Security:</strong> Withdraw permission is disabled on this key — Kali can trade but cannot move funds off the exchange. Keep it that way.
            </p>
        </div>
    </div>

    <!-- Risk Management -->
    <div class="card mb-2">
        <h4 style="margin: 0 0 16px; font-size: 0.95rem; color: var(--text-primary);">🛡️ Risk Management</h4>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
            <div>
                <label style="display: block; font-size: 0.78rem; color: var(--text-muted); margin-bottom: 4px;">Max Trade Size (USDT)</label>
                <input type="number" id="cryptoMaxTrade" value="<?php echo htmlspecialchars($crypto_max_trade); ?>"
                       min="1" max="100000" step="1"
                       style="width: 100%; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-size: 0.85rem;">
                <p class="text-sm text-muted" style="margin: 4px 0 0;">Maximum value per single order. Orders exceeding this will be rejected.</p>
            </div>
            <div>
                <label style="display: block; font-size: 0.78rem; color: var(--text-muted); margin-bottom: 4px;">Daily Loss Limit (USDT)</label>
                <input type="number" id="cryptoDailyLoss" value="<?php echo htmlspecialchars($crypto_daily_loss); ?>"
                       min="1" max="1000000" step="1"
                       style="width: 100%; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-input); color: var(--text-primary); font-size: 0.85rem;">
                <p class="text-sm text-muted" style="margin: 4px 0 0;">If daily losses exceed this, Kali stops trading and alerts you.</p>
            </div>
        </div>
    </div>

    <!-- Notifications -->
    <div class="card mb-2">
        <h4 style="margin: 0 0 16px; font-size: 0.95rem; color: var(--text-primary);">🔔 Notifications</h4>

        <div style="display: flex; flex-direction: column; gap: 12px;">
            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; font-size: 0.85rem; color: var(--text-primary);">
                <input type="checkbox" id="cryptoNotifyTrades" <?php echo $crypto_notify_trades ? 'checked' : ''; ?>
                       style="width: 16px; height: 16px; accent-color: #f59e0b;">
                Notify on every trade execution (via Telegram)
            </label>
            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; font-size: 0.85rem; color: var(--text-primary);">
                <input type="checkbox" id="cryptoNotifyAlerts" <?php echo $crypto_notify_alerts ? 'checked' : ''; ?>
                       style="width: 16px; height: 16px; accent-color: #f59e0b;">
                Notify on price alerts and significant moves
            </label>
        </div>
    </div>

    <!-- Actions -->
    <div class="card mb-2">
        <div style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
            <button class="btn" style="background: #f59e0b; color: #111; border: none; font-weight: 600;" onclick="saveCryptoSettings()">💾 Save Settings</button>
            <button class="btn" style="background: #10b981; color: white; border: none;" onclick="testCryptoConnection()">🔌 Test Connection</button>
            <span id="cryptoStatus" style="font-size: 0.82rem; color: var(--text-muted);"></span>
        </div>
    </div>

    <!-- Info -->
    <div style="padding: 12px 16px; border-radius: 8px; background: var(--bg-card); border: 1px solid var(--border); font-size: 0.78rem; color: var(--text-muted); line-height: 1.7;">
        <strong>ℹ️ Notes:</strong><br>
        • Exchange: <strong>Crypto Exchange</strong> — API v3 (REST)<br>
        • Permissions: Order book, History, Trading balance, Place/cancel orders, Payment info<br>
        • Withdrawals: <strong>DISABLED</strong> — Kali cannot move funds off the exchange<br>
        • CLI tool: <code>python3 kali_crypto.py &lt;command&gt;</code><br>
        • Kali follows confirmation tiers: reads are automatic, trades require permission<br>
        • All credentials stored locally in settings.json — never transmitted elsewhere
    </div>
</div>

<?php
$feature_toggles = $settings['feature_toggles'] ?? [
    'email_monitoring'   => true,
    'network_guardian'   => true,
    'autodream'          => true,
    'proactive_messages' => true,
    'plan_approval'      => true,
    'cron_jitter'        => false,
    'undercover_mode'    => false,
    'security_alerts'    => true,
    'nervous_system'     => true,
    'self_improvement'   => true,
];
?>
<!-- ==================== FEATURE FLAGS TAB ==================== -->
<div id="tab-flags" class="settings-section">

    <div class="card mb-2">
        <h3 style="margin: 0 0 6px; font-size: 1rem; color: var(--text-primary);">🚦 Feature Flags</h3>
        <p style="margin: 0; font-size: 0.82rem; color: var(--text-muted);">
            Toggle any feature on or off instantly. Changes take effect on the next check cycle (within 5 minutes).
            Use this to isolate problems or disable features that are misbehaving — no SSH required.
        </p>
    </div>

    <div class="card mb-2">
        <div style="display: flex; flex-direction: column; gap: 0;">

            <?php
            $flag_defs = [
                ['key' => 'email_monitoring',   'label' => '📧 Email Monitoring',      'desc' => 'Kali polls your inbox every 5 minutes and notifies you of new emails via Telegram or dashboard. Disable if email alerts are noisy or the IMAP connection is failing.'],
                ['key' => 'network_guardian',   'label' => '🛡️ Network Guardian',      'desc' => 'Scans 192.168.0.0/24 every cycle, tracks 27+ devices, and alerts on new or unauthorized devices. Disable temporarily if nmap scans are causing network noise or false positives.'],
                ['key' => 'nervous_system',     'label' => '🧬 Nervous System',        'desc' => 'Monitors conversation silence, tracks open threads, and fires proactive triggers (e.g. "Master has been quiet for 2 hours"). Disable if Kali is being too chatty or triggering too often.'],
                ['key' => 'proactive_messages', 'label' => '💬 Proactive Messages',    'desc' => 'Allows Kali to initiate contact — morning briefings, check-ins, task follow-ups, initiative checks. Disable to make Kali fully reactive (only responds, never initiates).'],
                ['key' => 'self_improvement',   'label' => '🧠 Self-Improvement',      'desc' => 'After every task, Kali logs what happened, extracts lessons, pairs errors with fixes, and auto-creates skill files. Disable if the retrospective LLM calls are adding unwanted overhead.'],
                ['key' => 'security_alerts',    'label' => '🚨 Security Alerts',       'desc' => 'Intrusion detection alerts, unauthorized device warnings, and critical system notifications. These bypass quiet hours and message budget. Only disable if you are actively debugging and the alerts are flooding.'],
                ['key' => 'autodream',          'label' => '💭 Autodream',             'desc' => 'Runs at 3 AM — classifies the day\'s messages by importance, writes daily_summary, lessons_extracted, and key_facts files to memory/. Keeps long-term memory clean and searchable. Disable if you want raw unprocessed history only.'],
                ['key' => 'plan_approval',      'label' => '📋 Plan Approval',         'desc' => 'Before executing high-risk or irreversible actions, Kali writes a structured plan (steps, risks, reversibility) and waits for your Approve/Reject on the dashboard. Disable to let Kali act immediately without a confirmation step.'],
                ['key' => 'cron_jitter',        'label' => '⏱️ Cron Jitter',           'desc' => 'Adds a small deterministic offset to each cron job\'s fire time (e.g. initiative check fires at 45min+3min instead of exactly 45min). Makes Kali\'s schedule harder to fingerprint from outside. Disable to restore exact scheduled times.'],
                ['key' => 'undercover_mode',    'label' => '🕵️ Undercover Mode',       'desc' => 'A pre-commit git hook that strips AI fingerprints before any commit — removes "Generated by Kali", internal paths like /home/kali/.openclaw/workspace/, and Co-Authored-By tags. ⚠️ Keep OFF for normal development — when ON it will strip internal paths from PHP/Python files (including widget API scripts), which can break things.'],
            ];
            foreach ($flag_defs as $i => $f):
                $checked = !empty($feature_toggles[$f['key']]);
                $border = $i < count($flag_defs) - 1 ? 'border-bottom: 1px solid var(--border);' : '';
            ?>
            <div style="display: flex; align-items: center; justify-content: space-between; padding: 14px 4px; <?php echo $border; ?>">
                <div>
                    <div style="font-size: 0.88rem; font-weight: 600; color: var(--text-primary);"><?php echo $f['label']; ?></div>
                    <div style="font-size: 0.78rem; color: var(--text-muted); margin-top: 2px;"><?php echo $f['desc']; ?></div>
                </div>
                <label class="toggle-switch" style="flex-shrink: 0; margin-left: 16px;">
                    <input type="checkbox" id="flag_<?php echo $f['key']; ?>"
                           <?php echo $checked ? 'checked' : ''; ?>
                           onchange="saveFeatureFlag('<?php echo $f['key']; ?>', this.checked)">
                    <span class="toggle-slider"></span>
                </label>
            </div>
            <?php endforeach; ?>

        </div>
    </div>

    <div style="padding: 12px 16px; border-radius: 8px; background: var(--bg-card); border: 1px solid var(--border); font-size: 0.78rem; color: var(--text-muted); line-height: 1.7;">
        <strong>ℹ️ Notes:</strong><br>
        • Changes are saved immediately and take effect on the next feature check cycle<br>
        • <strong>Security Alerts</strong> bypass quiet hours and message budget — disabling stops ALL security notifications<br>
        • <strong>Undercover Mode</strong> strips internal paths from git commits — keep it OFF during normal development or it will break PHP/Python files that reference workspace paths<br>
        • Kali can also toggle features via Telegram: <code>/flag &lt;name&gt; on|off</code>
    </div>

    <div id="flagsSaveStatus" style="margin-top: 10px; font-size: 0.82rem; color: var(--text-muted); min-height: 20px;"></div>
</div>

<!-- ==================== EVOLUTION TAB ==================== -->
<div id="tab-evolution" class="settings-section">

    <div class="card mb-2" style="padding: 16px; background: var(--bg-card); border: 1px solid var(--border); border-radius: 10px;">
        <h3 style="margin: 0 0 8px 0;">🧬 Self-Learning Evolution</h3>
        <p style="color: var(--text-muted); font-size: 0.85rem; margin: 0;">
            Kali's evolution engine auto-promotes high-confidence lessons to SOUL.md, learns from conversations, identifies capability gaps, and proposes self-improvements. Stale knowledge decays automatically.
        </p>
    </div>

    <!-- ── Self-Modification Scope (Wave 1.4 — Master controls how much Kali can change) ── -->
    <div class="card mb-2" style="padding: 16px; background: var(--bg-card); border: 2px solid var(--border); border-radius: 10px;">
        <h4 style="margin: 0 0 8px 0;">🔐 Self-Modification Scope</h4>
        <p style="color: var(--text-muted); font-size: 0.82rem; margin: 0 0 12px 0;">
            Controls how far Kali can edit her own files autonomously. The gate is enforced by <code>kali_self_mod_gate.py</code> — every self-mod attempt logs to <code>kali_self_mod_log</code>. You can review them anytime.
        </p>
        <?php
            $current_scope = strtolower(trim($settings['evolution']['self_mod_scope'] ?? 'narrow'));
            if (!in_array($current_scope, ['narrow', 'medium', 'wide'], true)) $current_scope = 'narrow';
        ?>
        <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 10px; margin-top: 10px;">
            <label style="display:flex;flex-direction:column;gap:4px;padding:12px;border-radius:8px;cursor:pointer;border:2px solid <?= $current_scope==='narrow'?'#22d3ee':'var(--border)' ?>;background:<?= $current_scope==='narrow'?'rgba(34,211,238,0.06)':'var(--bg-primary)' ?>;">
                <input type="radio" name="smscope" value="narrow" <?= $current_scope==='narrow'?'checked':'' ?> onchange="saveSelfModScope('narrow')" style="margin:0;">
                <strong style="font-size:0.9rem;">🟢 Narrow (default)</strong>
                <span style="color:var(--text-muted);font-size:0.78rem;line-height:1.4;">Lessons, skills, personality config, identity files only. Safest. No surprises.</span>
            </label>
            <label style="display:flex;flex-direction:column;gap:4px;padding:12px;border-radius:8px;cursor:pointer;border:2px solid <?= $current_scope==='medium'?'#fbbf24':'var(--border)' ?>;background:<?= $current_scope==='medium'?'rgba(251,191,36,0.06)':'var(--bg-primary)' ?>;">
                <input type="radio" name="smscope" value="medium" <?= $current_scope==='medium'?'checked':'' ?> onchange="saveSelfModScope('medium')" style="margin:0;">
                <strong style="font-size:0.9rem;">🟡 Medium</strong>
                <span style="color:var(--text-muted);font-size:0.78rem;line-height:1.4;">All MD files + skills, memory/, config/, MDFiles/. Notifies you on edit. Daemon code & dashboard PHP still protected.</span>
            </label>
            <label style="display:flex;flex-direction:column;gap:4px;padding:12px;border-radius:8px;cursor:pointer;border:2px solid <?= $current_scope==='wide'?'#f87171':'var(--border)' ?>;background:<?= $current_scope==='wide'?'rgba(248,113,113,0.06)':'var(--bg-primary)' ?>;">
                <input type="radio" name="smscope" value="wide" <?= $current_scope==='wide'?'checked':'' ?> onchange="saveSelfModScope('wide')" style="margin:0;">
                <strong style="font-size:0.9rem;">🔴 Wide</strong>
                <span style="color:var(--text-muted);font-size:0.78rem;line-height:1.4;">Anything in workspace/ except credentials & .git history. 24h cooldown between wide edits. Lint + git commit + notify required.</span>
            </label>
        </div>
        <div id="smScopeStatus" style="margin-top:10px;font-size:0.8rem;color:var(--text-muted);">
            Current: <strong><?= htmlspecialchars($current_scope) ?></strong>
        </div>
        <div style="margin-top:10px;font-size:0.78rem;color:var(--text-muted);">
            <a href="#" onclick="loadSelfModRecent();return false;" style="color:#22d3ee;text-decoration:none;">📋 View recent self-modifications</a>
        </div>
        <div id="smScopeRecent" style="margin-top:10px;font-size:0.78rem;display:none;max-height:240px;overflow-y:auto;border-top:1px solid var(--border);padding-top:10px;"></div>
    </div>

    <!-- Status Overview -->
    <div id="evoStatusCard" class="card mb-2" style="padding: 16px; background: var(--bg-card); border: 1px solid var(--border); border-radius: 10px;">
        <h4 style="margin: 0 0 12px 0;">📊 Status</h4>
        <div id="evoStatusContent" style="font-size: 0.85rem; color: var(--text-muted);">Loading...</div>
    </div>

    <!-- Promoted Items -->
    <div class="card mb-2" style="padding: 16px; background: var(--bg-card); border: 1px solid var(--border); border-radius: 10px;">
        <h4 style="margin: 0 0 12px 0;">⭐ Promoted Wisdom <span id="evoPromotedCount" style="font-size: 0.8rem; color: var(--text-muted);"></span></h4>
        <div id="evoPromotedList" style="font-size: 0.85rem; max-height: 400px; overflow-y: auto;">Loading...</div>
    </div>

    <!-- Active Proposals -->
    <div class="card mb-2" style="padding: 16px; background: var(--bg-card); border: 1px solid var(--border); border-radius: 10px;">
        <h4 style="margin: 0 0 12px 0;">🔧 Enhancement Proposals <span id="evoProposalCount" style="font-size: 0.8rem; color: var(--text-muted);"></span></h4>
        <div id="evoProposalList" style="font-size: 0.85rem; max-height: 300px; overflow-y: auto;">Loading...</div>
    </div>

    <!-- Evolution Config -->
    <div class="card mb-2" style="padding: 16px; background: var(--bg-card); border: 1px solid var(--border); border-radius: 10px;">
        <h4 style="margin: 0 0 12px 0;">⚙️ Configuration</h4>
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px;">
            <div>
                <label style="font-size: 0.82rem; color: var(--text-muted);">Promotion Threshold</label>
                <input type="number" id="evo-promotion-threshold" min="0.5" max="1.0" step="0.05" style="width: 100%; padding: 6px 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--bg-primary); color: var(--text-primary); font-size: 0.85rem;">
            </div>
            <div>
                <label style="font-size: 0.82rem; color: var(--text-muted);">Demotion Threshold</label>
                <input type="number" id="evo-demotion-threshold" min="0.3" max="0.9" step="0.05" style="width: 100%; padding: 6px 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--bg-primary); color: var(--text-primary); font-size: 0.85rem;">
            </div>
            <div>
                <label style="font-size: 0.82rem; color: var(--text-muted);">Max Promoted Items</label>
                <input type="number" id="evo-max-promoted" min="5" max="50" step="1" style="width: 100%; padding: 6px 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--bg-primary); color: var(--text-primary); font-size: 0.85rem;">
            </div>
            <div>
                <label style="font-size: 0.82rem; color: var(--text-muted);">Decay Period (days)</label>
                <input type="number" id="evo-decay-days" min="7" max="60" step="1" style="width: 100%; padding: 6px 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--bg-primary); color: var(--text-primary); font-size: 0.85rem;">
            </div>
            <div>
                <label style="font-size: 0.82rem; color: var(--text-muted);">Max Active Proposals</label>
                <input type="number" id="evo-max-proposals" min="1" max="10" step="1" style="width: 100%; padding: 6px 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--bg-primary); color: var(--text-primary); font-size: 0.85rem;">
            </div>
            <div>
                <label style="font-size: 0.82rem; color: var(--text-muted);">Min Conversation Messages</label>
                <input type="number" id="evo-min-messages" min="2" max="10" step="1" style="width: 100%; padding: 6px 10px; border-radius: 6px; border: 1px solid var(--border); background: var(--bg-primary); color: var(--text-primary); font-size: 0.85rem;">
            </div>
        </div>
        <div style="margin-top: 12px; display: flex; gap: 10px;">
            <button onclick="saveEvolutionConfig()" style="padding: 8px 18px; border-radius: 8px; border: none; background: var(--purple); color: #fff; cursor: pointer; font-size: 0.85rem;">Save Config</button>
            <button onclick="runPromotionCycle()" style="padding: 8px 18px; border-radius: 8px; border: 1px solid var(--border); background: var(--bg-card); color: var(--text-primary); cursor: pointer; font-size: 0.85rem;">▶ Run Promotion Cycle</button>
        </div>
        <div id="evoConfigStatus" style="margin-top: 8px; font-size: 0.82rem; color: var(--text-muted); min-height: 20px;"></div>
    </div>

    <!-- Recent Log -->
    <div class="card mb-2" style="padding: 16px; background: var(--bg-card); border: 1px solid var(--border); border-radius: 10px;">
        <h4 style="margin: 0 0 12px 0;">📋 Recent Evolution Log</h4>
        <div id="evoLogList" style="font-size: 0.82rem; max-height: 300px; overflow-y: auto; font-family: monospace;">Loading...</div>
    </div>
</div>

<!-- ==================== SECURITY TAB ==================== -->
<div id="tab-security" class="settings-section">

    <!-- Status Overview -->
    <div class="card mb-2" style="padding: 16px; background: var(--bg-card); border: 1px solid var(--border); border-radius: 10px;">
        <h3 style="margin: 0 0 4px; color: var(--purple);">🛡️ Security Center</h3>
        <p class="text-sm text-muted" style="margin: 0;">Firewall, SSH hardening, intrusion prevention, and system updates — all in one place.</p>
        <div id="securityOverview" style="margin-top: 12px; display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 10px;">
            <div class="sec-stat-card" id="secStatFirewall">
                <span class="sec-stat-icon">🔥</span>
                <span class="sec-stat-label">Firewall</span>
                <span class="sec-stat-value" id="secFirewallStatus">Loading...</span>
            </div>
            <div class="sec-stat-card" id="secStatSSH">
                <span class="sec-stat-icon">🔑</span>
                <span class="sec-stat-label">SSH</span>
                <span class="sec-stat-value" id="secSSHStatus">Loading...</span>
            </div>
            <div class="sec-stat-card" id="secStatFail2ban">
                <span class="sec-stat-icon">🚫</span>
                <span class="sec-stat-label">Fail2Ban</span>
                <span class="sec-stat-value" id="secFail2banStatus">Loading...</span>
            </div>
            <div class="sec-stat-card" id="secStatUpdates">
                <span class="sec-stat-icon">📦</span>
                <span class="sec-stat-label">Updates</span>
                <span class="sec-stat-value" id="secUpdatesStatus">Loading...</span>
            </div>
        </div>
    </div>

    <!-- Lockdown Mode -->
    <div class="card mb-2" style="padding: 20px; margin-top: 16px; background: var(--bg-card); border: 1px solid var(--border); border-radius: 10px;">
        <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;">
            <div>
                <h3 style="margin: 0 0 4px; color: var(--purple);">⚔️ Kali Lockdown Mode</h3>
                <p class="text-sm text-muted" style="margin: 0;">Controls Kali's autonomy level. Each mode enforces behavioral constraints — not just a badge.</p>
            </div>
            <div style="display: flex; align-items: center; gap: 8px;">
                <span id="secLockdownIcon" style="font-size: 1.6rem;">🟢</span>
                <div>
                    <div id="secLockdownMode" style="font-size: 1.1rem; font-weight: 700; color: #10b981;">NORMAL</div>
                    <div id="secLockdownSince" style="font-size: 0.72rem; color: var(--text-muted);"></div>
                </div>
            </div>
        </div>

        <div id="secLockdownDesc" style="margin-top: 8px; font-size: 0.82rem; color: var(--text-muted);">Full autonomy. All systems nominal.</div>

        <!-- Mode Buttons -->
        <div style="display: flex; gap: 10px; margin-top: 16px; flex-wrap: wrap;">
            <button class="sec-mode-btn" data-mode="NORMAL" onclick="setLockdownMode('NORMAL')" style="--mode-color: #10b981;">
                <span style="font-size: 1.2rem;">🟢</span>
                <div>
                    <div style="font-weight: 700;">Normal</div>
                    <div style="font-size: 0.7rem; opacity: 0.7;">Full autonomy</div>
                </div>
            </button>
            <button class="sec-mode-btn" data-mode="VIGILANT" onclick="setLockdownMode('VIGILANT')" style="--mode-color: #f59e0b;">
                <span style="font-size: 1.2rem;">🟡</span>
                <div>
                    <div style="font-weight: 700;">Vigilant</div>
                    <div style="font-size: 0.7rem; opacity: 0.7;">Heightened alerts</div>
                </div>
            </button>
            <button class="sec-mode-btn" data-mode="RESTRICTED" onclick="setLockdownMode('RESTRICTED')" style="--mode-color: #f97316;">
                <span style="font-size: 1.2rem;">🟠</span>
                <div>
                    <div style="font-weight: 700;">Restricted</div>
                    <div style="font-size: 0.7rem; opacity: 0.7;">Approval required</div>
                </div>
            </button>
            <button class="sec-mode-btn" data-mode="BLACKOUT" onclick="setLockdownMode('BLACKOUT')" style="--mode-color: #ef4444;">
                <span style="font-size: 1.2rem;">🔴</span>
                <div>
                    <div style="font-weight: 700;">Blackout</div>
                    <div style="font-size: 0.7rem; opacity: 0.7;">Autonomy suspended</div>
                </div>
            </button>
            <button class="sec-mode-btn" data-mode="REVERT" onclick="setLockdownMode('REVERT')" style="--mode-color: var(--blue, #3b82f6);">
                <span style="font-size: 1.2rem;">↩️</span>
                <div>
                    <div style="font-weight: 700;">Revert</div>
                    <div style="font-size: 0.7rem; opacity: 0.7;">Previous mode</div>
                </div>
            </button>
        </div>

        <!-- Active Policy -->
        <div id="secLockdownPolicy" style="margin-top: 14px; display: none;">
            <div style="font-size: 0.78rem; font-weight: 600; color: var(--text-muted); margin-bottom: 6px;">ACTIVE POLICY OVERRIDES</div>
            <div id="secPolicyList" style="display: flex; gap: 8px; flex-wrap: wrap;"></div>
        </div>

        <!-- History -->
        <details style="margin-top: 14px;">
            <summary style="cursor: pointer; font-size: 0.82rem; color: var(--text-muted); user-select: none;">📋 Transition History</summary>
            <div id="secLockdownHistory" style="margin-top: 8px; max-height: 200px; overflow-y: auto; font-family: monospace; font-size: 0.78rem; background: var(--bg-darker, #0a0a0f); padding: 10px; border-radius: 8px; border: 1px solid var(--border);">
                Loading...
            </div>
        </details>
    </div>

    <div class="personality-grid" style="margin-top: 16px;">
        <!-- LEFT: Firewall -->
        <div class="p-card">
            <h3>🔥 UFW Firewall</h3>
            <p class="p-subtitle">Control incoming connections. Only allowed ports are accessible from the network.</p>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Firewall Enabled</div>
                    <div class="control-desc">Master switch — disabling exposes all ports</div>
                </div>
                <label class="toggle">
                    <input type="checkbox" id="secUfwEnabled" onchange="toggleFirewall(this.checked)">
                    <span class="toggle-track"></span>
                </label>
            </div>

            <div style="margin-top: 16px;">
                <h4 style="margin: 0 0 8px; font-size: 0.9rem;">Current Rules</h4>
                <div id="secFirewallRules" style="font-family: monospace; font-size: 0.8rem; max-height: 200px; overflow-y: auto; background: var(--bg-darker, #0a0a0f); padding: 10px; border-radius: 8px; border: 1px solid var(--border);">
                    Loading...
                </div>
            </div>

            <div style="margin-top: 16px; padding-top: 12px; border-top: 1px solid var(--border);">
                <h4 style="margin: 0 0 10px; font-size: 0.9rem;">Add Rule</h4>
                <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: flex-end;">
                    <div>
                        <label style="font-size: 0.72rem; color: var(--text-muted); display: block; margin-bottom: 2px;">Action</label>
                        <select id="secRuleAction" class="p-select" style="min-width: 80px;">
                            <option value="allow">Allow</option>
                            <option value="deny">Deny</option>
                        </select>
                    </div>
                    <div>
                        <label style="font-size: 0.72rem; color: var(--text-muted); display: block; margin-bottom: 2px;">Port</label>
                        <input type="number" id="secRulePort" class="p-number" min="1" max="65535" placeholder="8080" style="width: 80px;">
                    </div>
                    <div>
                        <label style="font-size: 0.72rem; color: var(--text-muted); display: block; margin-bottom: 2px;">Protocol</label>
                        <select id="secRuleProto" class="p-select" style="min-width: 70px;">
                            <option value="tcp">TCP</option>
                            <option value="udp">UDP</option>
                        </select>
                    </div>
                    <div>
                        <label style="font-size: 0.72rem; color: var(--text-muted); display: block; margin-bottom: 2px;">From IP (optional)</label>
                        <input type="text" id="secRuleFromIP" class="p-number" placeholder="any" style="width: 130px;">
                    </div>
                    <button class="btn btn-purple btn-sm" onclick="addFirewallRule()">+ Add</button>
                </div>
            </div>
        </div>

        <!-- RIGHT: SSH Hardening -->
        <div class="p-card">
            <h3>🔑 SSH Hardening</h3>
            <p class="p-subtitle">Secure remote access. Changes restart the SSH service immediately.</p>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Permit Root Login</div>
                    <div class="control-desc">Allow root to SSH in directly (dangerous)</div>
                </div>
                <label class="toggle">
                    <input type="checkbox" id="secSSHRoot">
                    <span class="toggle-track"></span>
                </label>
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Password Authentication</div>
                    <div class="control-desc">Allow password login (disable for key-only)</div>
                </div>
                <label class="toggle">
                    <input type="checkbox" id="secSSHPassword">
                    <span class="toggle-track"></span>
                </label>
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Public Key Authentication</div>
                    <div class="control-desc">Allow SSH key-based login</div>
                </div>
                <label class="toggle">
                    <input type="checkbox" id="secSSHPubkey" checked>
                    <span class="toggle-track"></span>
                </label>
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">X11 Forwarding</div>
                    <div class="control-desc">Allow GUI forwarding over SSH</div>
                </div>
                <label class="toggle">
                    <input type="checkbox" id="secSSHX11">
                    <span class="toggle-track"></span>
                </label>
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Max Auth Tries</div>
                    <div class="control-desc">Failed attempts before disconnect</div>
                </div>
                <input type="number" class="p-number" id="secSSHMaxAuth" min="1" max="10" value="3" style="width: 60px;">
            </div>

            <div class="control-row">
                <div class="control-left">
                    <div class="control-label">Max Sessions</div>
                    <div class="control-desc">Concurrent SSH sessions per connection</div>
                </div>
                <input type="number" class="p-number" id="secSSHMaxSessions" min="1" max="10" value="3" style="width: 60px;">
            </div>

            <div style="margin-top: 16px; text-align: right;">
                <button class="btn btn-purple btn-sm" onclick="saveSSHConfig()">💾 Save & Restart SSH</button>
            </div>
        </div>
    </div>

    <!-- Listening Ports / Port Investigation -->
    <div class="card mb-2" style="padding: 16px; margin-top: 16px; background: var(--bg-card); border: 1px solid var(--border); border-radius: 10px;">
        <h3 style="margin: 0 0 4px;">🔍 Port Investigation</h3>
        <p class="text-sm text-muted" style="margin: 0 0 12px;">All services currently accepting connections. Click any row to see full process details. Ports on <code>0.0.0.0</code> or <code>*</code> are exposed to the network.</p>
        <div id="secListeningPorts" style="overflow-x: auto;">
            <table style="width: 100%; font-size: 0.82rem; border-collapse: collapse;">
                <thead>
                    <tr style="border-bottom: 1px solid var(--border); text-align: left;">
                        <th style="padding: 6px 10px;">Port</th>
                        <th style="padding: 6px 10px;">Address</th>
                        <th style="padding: 6px 10px;">Process</th>
                        <th style="padding: 6px 10px;">PID</th>
                        <th style="padding: 6px 10px;">Exposure</th>
                        <th style="padding: 6px 10px;">Firewall</th>
                    </tr>
                </thead>
                <tbody id="secPortsBody">
                    <tr><td colspan="6" style="padding: 10px; color: var(--text-muted);">Loading...</td></tr>
                </tbody>
            </table>
        </div>
        <div id="secPortDetail" style="display:none; margin-top: 12px; padding: 14px; background: var(--bg-darker, #0a0a0f); border: 1px solid var(--border); border-radius: 8px; font-family: monospace; font-size: 0.8rem; line-height: 1.8;">
        </div>
    </div>

    <!-- Fail2Ban & Updates -->
    <div class="personality-grid" style="margin-top: 16px;">
        <div class="p-card">
            <h3>🚫 Fail2Ban</h3>
            <p class="p-subtitle">Auto-ban IPs after repeated failed login attempts.</p>
            <div id="secFail2banContent">
                <p style="color: var(--text-muted); font-size: 0.85rem;">Loading...</p>
            </div>
        </div>

        <div class="p-card">
            <h3>📦 System Updates</h3>
            <p class="p-subtitle">Keep packages patched to close known vulnerabilities.</p>
            <div id="secUpdatesContent">
                <p style="color: var(--text-muted); font-size: 0.85rem;">Loading...</p>
            </div>
        </div>
    </div>
</div>

<!-- ==================== ONBOARDING TABS (Wave 3 — github-publishable-onboarding) ==================== -->
<?php require __DIR__ . '/includes/onboarding_tabs.php'; ?>

<!-- ==================== USER MANAGEMENT TAB ==================== -->
<div id="tab-users" class="settings-section">

    <!-- Stats row -->
    <div style="display: grid; grid-template-columns: repeat(5, 1fr); gap: 10px; margin-bottom: 16px;">
        <div class="stat-box" style="padding: 12px;"><div class="stat-number" style="font-size: 1.4rem;" id="uStatTotal">-</div><div class="stat-label">Total Users</div></div>
        <div class="stat-box" style="padding: 12px;"><div class="stat-number" style="font-size: 1.4rem; color: var(--green);" id="uStatActive">-</div><div class="stat-label">Active</div></div>
        <div class="stat-box" style="padding: 12px;"><div class="stat-number" style="font-size: 1.4rem; color: var(--red);" id="uStatLocked">-</div><div class="stat-label">Locked</div></div>
        <div class="stat-box" style="padding: 12px;"><div class="stat-number" style="font-size: 1.4rem; color: var(--accent);" id="uStatLogins">-</div><div class="stat-label">Logins 24h</div></div>
        <div class="stat-box" style="padding: 12px;"><div class="stat-number" style="font-size: 1.4rem; color: var(--gold);" id="uStatFailed">-</div><div class="stat-label">Failed 24h</div></div>
    </div>

    <!-- User list -->
    <div class="p-card">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px;">
            <h3 style="margin: 0;">👥 Accounts</h3>
            <button onclick="document.getElementById('addUserPanel').style.display = document.getElementById('addUserPanel').style.display === 'none' ? 'block' : 'none'" class="btn btn-sm" style="padding: 6px 16px;">+ Add User</button>
        </div>

        <!-- Add user (hidden by default) -->
        <div id="addUserPanel" style="display: none; background: var(--bg-secondary); border-radius: 10px; padding: 16px; margin-bottom: 16px; border: 1px solid var(--border);">
            <form id="addUserForm" onsubmit="return addUser(event)">
                <div style="display: grid; grid-template-columns: 1fr 1fr 1fr 1fr; gap: 10px;">
                    <div><label class="u-label">Username</label><input type="text" id="newUsername" placeholder="min 2 chars" required minlength="2" class="u-input"></div>
                    <div><label class="u-label">Display Name</label><input type="text" id="newDisplayName" placeholder="optional" class="u-input"></div>
                    <div><label class="u-label">Password</label><input type="password" id="newPassword" placeholder="min 6 chars" required minlength="6" class="u-input"></div>
                    <div><label class="u-label">Role</label><select id="newRole" class="u-input"><option value="admin">Admin</option><option value="viewer">Viewer</option></select></div>
                </div>
                <div style="margin-top: 10px; display: flex; align-items: center; gap: 10px;">
                    <button type="submit" class="btn btn-sm" style="padding: 8px 20px;">Create</button>
                    <span id="addUserMsg" style="font-size: 0.82rem;"></span>
                </div>
            </form>
        </div>

        <div id="usersList"><p style="color: var(--text-muted);">Loading...</p></div>
    </div>

    <!-- Your account -->
    <div class="p-card" style="margin-top: 16px;">
        <h3>🔑 Your Account — <?php echo htmlspecialchars($_SESSION['display_name'] ?? $_SESSION['username'] ?? ''); ?></h3>
        <p class="p-subtitle">Edit your profile and change your password.</p>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-top: 14px;">
            <!-- Edit profile -->
            <div style="background: var(--bg-secondary); border-radius: 10px; padding: 16px; border: 1px solid var(--border);">
                <h4 style="font-size: 0.85rem; color: var(--accent); margin-bottom: 12px;">Edit Profile</h4>
                <form id="editProfileForm" onsubmit="return editProfile(event)">
                    <div style="margin-bottom: 10px;"><label class="u-label">Username</label><input type="text" id="editUsername" class="u-input" value="<?php echo htmlspecialchars($_SESSION['username'] ?? ''); ?>" minlength="2"></div>
                    <div style="margin-bottom: 10px;"><label class="u-label">Display Name</label><input type="text" id="editDisplayName" class="u-input" value="<?php echo htmlspecialchars($_SESSION['display_name'] ?? ''); ?>"></div>
                    <button type="submit" class="btn btn-sm" style="padding: 8px 20px;">Save Changes</button>
                    <span id="editProfileMsg" style="margin-left: 10px; font-size: 0.82rem;"></span>
                </form>
            </div>

            <!-- Change password -->
            <div style="background: var(--bg-secondary); border-radius: 10px; padding: 16px; border: 1px solid var(--border);">
                <h4 style="font-size: 0.85rem; color: var(--accent); margin-bottom: 12px;">Change Password</h4>
                <form id="changePwForm" onsubmit="return changeMyPassword(event)">
                    <div style="margin-bottom: 10px;"><label class="u-label">Current Password</label><input type="password" id="currentPw" required class="u-input"></div>
                    <div style="margin-bottom: 10px;"><label class="u-label">New Password</label><input type="password" id="newPw" required minlength="6" class="u-input"></div>
                    <div style="margin-bottom: 10px;"><label class="u-label">Confirm New</label><input type="password" id="confirmPw" required minlength="6" class="u-input"></div>
                    <button type="submit" class="btn btn-sm" style="padding: 8px 20px;">Update Password</button>
                    <span id="changePwMsg" style="margin-left: 10px; font-size: 0.82rem;"></span>
                </form>
            </div>
        </div>
    </div>

    <!-- Login history -->
    <div class="p-card" style="margin-top: 16px;">
        <h3>📋 Login Activity</h3>
        <p class="p-subtitle">Login attempts with IP addresses and timestamps.</p>
        <div id="loginHistory" style="margin-top: 12px;"><p style="color: var(--text-muted);">Loading...</p></div>
        <div id="loginPagination" style="display:flex; justify-content:center; align-items:center; gap:8px; margin-top:14px; padding-top:12px; border-top:1px solid var(--border);"></div>
    </div>
</div>

<!-- Edit user modal -->
<div id="editUserModal" style="display:none; position:fixed; top:0; left:0; right:0; bottom:0; background:rgba(0,0,0,0.6); z-index:1000; display:none; justify-content:center; align-items:center;">
    <div style="background: var(--bg-card); border: 1px solid var(--border-accent); border-radius: 16px; padding: 28px; width: 420px; max-width: 90vw; position: relative;">
        <button onclick="closeEditModal()" style="position:absolute; top:12px; right:14px; background:none; border:none; color:var(--text-muted); font-size:1.2rem; cursor:pointer;">✕</button>
        <h3 style="margin-bottom: 16px;">✏️ Edit User</h3>
        <form id="editUserForm" onsubmit="return saveUserEdit(event)">
            <input type="hidden" id="editUserId">
            <div style="margin-bottom: 12px;"><label class="u-label">Username</label><input type="text" id="editUserUsername" class="u-input" minlength="2" required></div>
            <div style="margin-bottom: 12px;"><label class="u-label">Display Name</label><input type="text" id="editUserDisplay" class="u-input"></div>
            <div style="margin-bottom: 12px;"><label class="u-label">Role</label><select id="editUserRole" class="u-input"><option value="admin">Admin</option><option value="viewer">Viewer</option></select></div>
            <div style="margin-bottom: 12px;"><label class="u-label">Reset Password <span style="color:var(--text-muted);">(leave blank to keep current)</span></label><input type="password" id="editUserPw" class="u-input" placeholder="New password (optional)" minlength="6"></div>
            <div style="display: flex; gap: 10px; align-items: center;">
                <button type="submit" class="btn btn-sm" style="padding: 8px 24px;">Save</button>
                <button type="button" onclick="closeEditModal()" style="padding: 8px 20px; background: transparent; border: 1px solid var(--border); border-radius: 8px; color: var(--text-secondary); cursor: pointer; font-size: 0.85rem;">Cancel</button>
                <span id="editUserMsg" style="font-size: 0.82rem;"></span>
            </div>
        </form>
    </div>
</div>

<style>
.u-label { font-size: 0.75rem; color: var(--text-secondary); display: block; margin-bottom: 4px; font-weight: 500; }
.u-input { width: 100%; padding: 9px 12px; background: var(--bg-input); border: 1px solid var(--border); border-radius: 8px; color: var(--text-primary); font-size: 0.88rem; font-family: var(--font); outline: none; transition: border-color 0.2s; }
.u-input:focus { border-color: var(--accent); box-shadow: 0 0 0 2px var(--accent-dim); }
.u-action { padding: 4px 10px; font-size: 0.72rem; border-radius: 6px; cursor: pointer; border: 1px solid var(--border); background: transparent; transition: all 0.15s; font-weight: 600; }
.u-action:hover { border-color: var(--text-secondary); }
.u-action-edit { color: var(--accent); }
.u-action-unlock { color: var(--gold); }
.u-action-toggle { color: var(--purple); }
.u-action-delete { color: var(--red); }
.u-action-delete:hover { background: var(--red-dim); border-color: var(--red); }
.pg-btn { padding: 4px 10px; border-radius: 6px; border: 1px solid var(--border); background: transparent; color: var(--text-secondary); font-size: 0.78rem; cursor: pointer; transition: all 0.15s; font-weight: 500; min-width: 32px; }
.pg-btn:hover:not(:disabled) { border-color: var(--accent); color: var(--accent); }
.pg-btn:disabled { opacity: 0.3; cursor: default; }
.pg-active { background: var(--accent-dim); border-color: var(--accent); color: var(--accent); font-weight: 700; }
</style>

<script>
// === Tab switching ===
function switchTab(tab, btn) {
    document.querySelectorAll('.settings-section').forEach(s => s.classList.remove('active'));
    document.querySelectorAll('.settings-nav-btn').forEach(b => b.classList.remove('active'));
    document.getElementById('tab-' + tab).classList.add('active');
    btn.classList.add('active');
    if (tab === 'personality') updatePreview();
    if (tab === 'autonomy') loadCronJobs();
    if (tab === 'voice') loadVoices();
    if (tab === 'voice') loadVoices();
    if (tab === 'tools') { checkToolsStatus(); }
    if (tab === 'email') { /* settings already rendered from PHP */ }
    if (tab === 'nervous') loadNervousSystemStatus();
    if (tab === 'imagegen') loadImageGenStatus();
    if (tab === 'faceid') { loadFaceIdStats(); loadFaceList(); }
    if (tab === 'crypto') { /* settings already rendered from PHP */ }
    if (tab === 'evolution') loadEvolutionTab();
    if (tab === 'security') { loadSecurityStatus(); loadLockdownStatus(); }
}

// === Models tab (existing logic) ===

// Auto-switch tab from URL hash (e.g. settings.php#crypto)
(function() {
    const hash = window.location.hash.replace('#', '');
    if (hash) {
        const tabEl = document.getElementById('tab-' + hash);
        const btn = document.querySelector(`.settings-nav-btn[onclick*="'${hash}'"]`);
        if (tabEl && btn) switchTab(hash, btn);
    }
})();

const currentModel = '<?php echo addslashes($current_model); ?>';
const savedDefault = '<?php echo addslashes($default_model); ?>';
const savedSource = '<?php echo addslashes($default_source); ?>';
let localModels = [], hostModels = [];

function formatSize(bytes) {
    if (!bytes) return '';
    const gb = bytes / (1024*1024*1024);
    return gb >= 1 ? gb.toFixed(1)+' GB' : (bytes/(1024*1024)).toFixed(0)+' MB';
}

function fetchServer(server) {
    const statusEl = document.getElementById(server+'Status');
    const countEl = document.getElementById(server+'Count');
    fetch('settings.php', { method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'fetch_models', server:server})
    }).then(r=>r.json()).then(data => {
        if (data.success) {
            const models = data.models.sort((a,b) => a.name.localeCompare(b.name));
            if (server==='local') localModels=models; else hostModels=models;
            statusEl.textContent='online'; statusEl.className='server-status online';
            countEl.textContent=models.length+' models';
            renderList(server, models);
            populatePinnedModelDropdown();
        } else {
            statusEl.textContent='offline'; statusEl.className='server-status offline';
            countEl.textContent='';
            document.getElementById(server+'List').innerHTML='<div style="padding:20px;color:var(--text-muted);">⚠️ '+(data.error||'Could not connect')+'</div>';
        }
    }).catch(() => {
        statusEl.textContent='offline'; statusEl.className='server-status offline';
        countEl.textContent='';
        document.getElementById(server+'List').innerHTML='<div style="padding:20px;color:var(--text-muted);">⚠️ Network error</div>';
    });
}

function renderList(server, models) {
    const list = document.getElementById(server+'List');
    if (!models.length) { list.innerHTML='<div style="padding:20px;color:var(--text-muted);">No models found</div>'; return; }
    list.innerHTML = models.map(m => {
        const fullName='ollama/'+m.name, isActive=fullName===currentModel;
        const isDefault=m.name===savedDefault && server===savedSource;
        const size=formatSize(m.size), family=m.details?.family||'', params=m.details?.parameter_size||'';
        let cls='model-item'; if(isActive) cls+=' is-active'; if(isDefault) cls+=' is-default';
        let badges=''; if(isActive) badges+='<span class="mbadge mbadge-active">ACTIVE</span>';
        if(isDefault) badges+='<span class="mbadge mbadge-default">DEFAULT</span>';
        const meta=[size,params,family].filter(Boolean).join(' · ');
        return `<div class="${cls}" onclick="setDefault('${m.name}','${server}')">
            <div class="model-item-left"><div class="model-item-name">${m.name}</div>${meta?'<div class="model-item-meta">'+meta+'</div>':''}</div>
            <div class="model-item-badges">${badges}</div></div>`;
    }).join('');
}

function filterList(server, query) {
    const models = server==='local' ? localModels : hostModels;
    renderList(server, models.filter(m => m.name.toLowerCase().includes(query.toLowerCase())));
}

function setDefault(modelName, source) {
    const loc = source==='local' ? 'VM (127.0.0.1)' : (source==='host' ? 'Host (127.0.0.1)' : 'Cloud');
    Swal.fire({
        title:'Set Default Model',
        html:`<div style="text-align:left;font-size:0.9rem;"><p><strong>Model:</strong> <code>${modelName}</code></p><p><strong>Server:</strong> ${loc}</p><p style="color:#9ca3af;font-size:0.8rem;">This will update OpenClaw config and restart the gateway.</p></div>`,
        icon:'question', showCancelButton:true, confirmButtonText:'Set as Default', cancelButtonText:'Cancel',
        customClass: { popup: 'kali-swal-popup' },
    }).then(r => {
        if (!r.isConfirmed) return;
        Swal.fire({title:'Applying...',text:'Setting model and restarting gateway',allowOutsideClick:false,didOpen:()=>Swal.showLoading(),customClass:{popup:'kali-swal-popup'}});
        fetch('settings.php',{method:'POST',headers:{'Content-Type':'application/json'},
            body:JSON.stringify({action:'set_default_model',model:modelName,source:source})
        }).then(r=>r.json()).then(data => {
            if (data.success) {
                // Show the helper for ALL sources (local, host, cloud) — cloud gets
                // its own profile (provider, cost tier, context guidance).
                showModelHelper(
                    data.model || modelName,
                    source,
                    data.previous_model || '',
                    data.previous_source || '',
                    () => location.reload()
                );
            } else {
                Swal.fire({title:'Error',text:data.error||'Failed',icon:'error',customClass:{popup:'kali-swal-popup'}});
            }
        }).catch(()=>Swal.fire({title:'Error',text:'Network error',icon:'error',customClass:{popup:'kali-swal-popup'}}));
    });
}

// ── Model best-practice helper ──────────────────────────────────────
// Fires after a local/host model is applied. Tells Master:
//   - Recommended context window for the model on this hardware
//   - Whether to enable/disable Thinking mode
//   - Architecture-specific quirks (Gemma empty-content, Qwen vision, etc.)
//   - Quick-action button to set the recommended context immediately
function _modelBestPractice(modelName) {
    const m = (modelName || '').toLowerCase();
    // Default profile — sensible local-Ollama defaults
    let profile = {
        ctx: 32768, ctxLabel: '32K',
        thinking: 'off',
        family: 'generic',
        notes: [
            'Start at 32K context. Increase only if your prompts genuinely need more memory.',
            'Test with a short message first to confirm it loads and replies.',
        ],
        warnings: [],
    };

    // Gemma family — dense, KV cache scales linearly, also has the empty-content
    // bug when generate path is used or when thinking eats the token budget.
    if (m.includes('gemma')) {
        profile = {
            ctx: 32768, ctxLabel: '32K',
            thinking: 'off',
            family: 'Gemma (dense)',
            notes: [
                'Gemma is a dense model — every token of context costs full attention memory.',
                'On dual-GPU host (24+16 GB), 32K is the sweet spot. 64K is the ceiling for 26B variants.',
                'Higher than 64K will OOM or hang silently on first reply.',
            ],
            warnings: [
                '**Disable Thinking mode** — Gemma puts reasoning in `thinking` field and burns its token budget there, returning empty content. With thinking off you actually get visible replies.',
                '**Use chat endpoint, not generate** — the dashboard already does this, but other tools may not.',
            ],
        };
    }
    // Nemotron MoE family — sparse, low active KV footprint
    else if (m.includes('nemotron')) {
        profile = {
            ctx: 262144, ctxLabel: '256K',
            thinking: 'on',
            family: 'Nemotron MoE (sparse)',
            notes: [
                'Nemotron is a Mixture-of-Experts model — only ~3-7B active params per token, so KV cache is tiny relative to size.',
                'Handles full 256K context comfortably on dual-GPU 40GB.',
                'Thinking mode works well — it produces structured reasoning before final reply.',
            ],
            warnings: [],
        };
    }
    // Qwen3-VL — vision multimodal
    else if (m.includes('qwen3-vl') || m.includes('qwen-vl')) {
        profile = {
            ctx: 32768, ctxLabel: '32K',
            thinking: 'off',
            family: 'Qwen Vision',
            notes: [
                'Vision-language model — best for image analysis and screen reading.',
                'Image tokens are heavy (256–1024 per image). Keep context modest so images fit.',
                'Don\'t use as a primary chat model — its reasoning is weaker than non-VL siblings.',
            ],
            warnings: [
                'Best assigned to Settings → Tools → Image Analysis slot, not as the default chat model.',
            ],
        };
    }
    // Qwen3 / Qwen3.6 family — large dense + MoE variants, good general models
    else if (m.includes('qwen3') || m.includes('qwen-3')) {
        const sizeMatch = m.match(/[:-](\d+)b/);
        const billions = sizeMatch ? parseInt(sizeMatch[1], 10) : 0;
        const isLarge = billions >= 30;
        profile = {
            ctx: isLarge ? 65536 : 131072,
            ctxLabel: isLarge ? '64K' : '128K',
            thinking: 'on',
            family: 'Qwen3 family',
            notes: [
                'Strong general-purpose model with native thinking support.',
                isLarge
                    ? 'Large variant (30B+): cap context at 64K to stay within VRAM headroom.'
                    : 'Smaller variants: 128K context fits comfortably.',
                'Excellent for coding, OSINT, and research workflows.',
            ],
            warnings: [],
        };
    }
    // Qwen coder — coding-specialized
    else if (m.includes('qwen3-coder') || m.includes('coder')) {
        profile = {
            ctx: 65536, ctxLabel: '64K',
            thinking: 'off',
            family: 'Coding-specialized',
            notes: [
                'Coding model — best assigned to the Tools → Coding slot, not as default chat.',
                '64K context handles most repos comfortably.',
                'Thinking off — these models are trained to emit code directly.',
            ],
            warnings: [],
        };
    }
    // Dolphin / uncensored — small fast models
    else if (m.includes('dolphin') || m.includes('uncensored')) {
        profile = {
            ctx: 32768, ctxLabel: '32K',
            thinking: 'off',
            family: 'Uncensored / fast',
            notes: [
                'Lightweight model — fast inference, modest context needs.',
                '32K is plenty; going higher gains nothing.',
                'Good fallback when cloud is rate-limited.',
            ],
            warnings: [],
        };
    }
    // GPT-OSS / derestricted variants
    else if (m.includes('gpt-oss')) {
        profile = {
            ctx: 32768, ctxLabel: '32K',
            thinking: 'off',
            family: 'GPT-OSS variant',
            notes: [
                'OpenAI-compatible local model, modest size.',
                '32K is the comfortable ceiling on this hardware.',
            ],
            warnings: [],
        };
    }
    // Llama / generic catch-all by parameter size
    else if (m.includes('llama') || m.includes('mistral') || m.includes('vicuna')) {
        const sizeMatch = m.match(/[:-](\d+)b/);
        const billions = sizeMatch ? parseInt(sizeMatch[1], 10) : 13;
        const ctx = billions >= 30 ? 32768 : 65536;
        profile = {
            ctx, ctxLabel: ctx === 65536 ? '64K' : '32K',
            thinking: 'off',
            family: 'Llama/Mistral family',
            notes: [
                `${billions}B parameter dense model.`,
                billions >= 30 ? 'Large dense — 32K context is safe for the dual-GPU setup.' : '64K context fits comfortably for this size.',
                'Thinking mode usually unsupported on these architectures.',
            ],
            warnings: [],
        };
    }

    return profile;
}

function showModelHelper(modelName, source, previousModel, previousSource, onClose) {
    // Try the data-driven backend helper first — it queries Ollama /api/show
    // for real metadata (param count, family, MoE, capabilities, KV math) and
    // computes recommendations from the model itself, not from name patterns.
    // Cloud models go through the same endpoint and get curated provider profiles.
    // Falls back to the JS heuristic if the endpoint is unavailable.
    fetch('api/model_helper.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ model: modelName, source: source }),
    }).then(r => r.json()).then(data => {
        if (data && data.success && data.recommendation) {
            _renderModelHelper(modelName, source, data.recommendation, previousModel, previousSource, onClose);
        } else {
            const p = _modelBestPractice(modelName);
            _renderModelHelperLegacy(modelName, source, p, previousModel, previousSource, onClose);
        }
    }).catch(() => {
        const p = _modelBestPractice(modelName);
        _renderModelHelperLegacy(modelName, source, p, previousModel, previousSource, onClose);
    });
}

// Render the data-driven recommendation
function _renderModelHelper(modelName, source, rec, previousModel, previousSource, onClose) {
    const sourceLabel = source === 'local' ? 'Local VM' : (source === 'host' ? 'Host PC' : 'Cloud');
    const md = (s) => String(s).replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');

    const detectedHtml = (rec.detected || []).map(d =>
        `<div style="font-size:0.78rem;color:#94a3b8;font-family:'JetBrains Mono',monospace;line-height:1.5;">${md(d)}</div>`
    ).join('');

    const noteHtml = (rec.notes || []).map(n =>
        `<li style="margin-bottom:5px;color:#cbd5e1;">${md(n)}</li>`
    ).join('');

    const warnHtml = (rec.warnings || []).length
        ? `<div style="margin-top:14px;padding:10px 12px;background:rgba(245,181,68,0.10);border:1px solid rgba(245,181,68,0.32);border-radius:8px;">
              <div style="font-weight:600;color:#fbbf24;margin-bottom:6px;">⚠️ Watch out</div>
              <ul style="margin:0;padding-left:18px;color:#fde68a;font-size:0.85rem;line-height:1.6;">
                  ${rec.warnings.map(w => `<li style="margin-bottom:4px;">${md(w)}</li>`).join('')}
              </ul>
           </div>`
        : '';

    const nativeHtml = rec.native_context_label
        ? `<span style="margin-left:10px;color:#94a3b8;font-size:0.78rem;">native max: ${rec.native_context_label}</span>`
        : '';

    const costBadge = rec.cost_tier === 'free'
        ? '<span style="background:rgba(61,216,142,0.14);color:#3dd88e;padding:2px 8px;border-radius:4px;font-size:0.78rem;margin-left:8px;">free</span>'
        : (rec.cost_tier === 'paid-per-token'
            ? '<span style="background:rgba(245,181,68,0.14);color:#fbbf24;padding:2px 8px;border-radius:4px;font-size:0.78rem;margin-left:8px;">paid · per token</span>'
            : '');

    const hasPrevious = previousModel && previousModel !== modelName;
    const prevSourceLabel = previousSource === 'local' ? 'VM' : (previousSource === 'host' ? 'Host' : 'Cloud');
    // Strip the "ollama/" prefix from previous model name if present, for display
    const prevDisplay = (previousModel || '').replace(/^[a-z]+\//i, '');

    Swal.fire({
        title: '✅ Model Applied',
        html: `
          <div style="text-align:left;font-size:0.9rem;line-height:1.5;color:#cbd5e1;">
              <div style="margin-bottom:14px;padding:12px 14px;background:rgba(0,212,255,0.05);border:1px solid rgba(0,212,255,0.22);border-radius:8px;">
                  <code style="color:#00d4ff;font-size:0.95rem;background:transparent;padding:0;">${modelName}</code>
                  ${costBadge}
                  <br>
                  <span style="color:#94a3b8;font-size:0.82rem;">on ${sourceLabel} · ${rec.family_label}</span>
                  <div style="margin-top:8px;">${detectedHtml}</div>
              </div>

              <div style="margin-bottom:10px;color:#e6edf7;">
                  <strong>Recommended context:</strong>
                  <code style="background:rgba(167,139,250,0.16);color:#c4b5fd;padding:2px 8px;border-radius:4px;margin-left:6px;">${rec.ctx_label}</code>
                  <span style="color:#94a3b8;font-size:0.8rem;margin-left:6px;">(${rec.ctx.toLocaleString()} tokens)</span>
                  ${nativeHtml}
              </div>

              <div style="margin-bottom:10px;color:#e6edf7;">
                  <strong>Thinking mode:</strong>
                  <code style="background:${rec.thinking==='on'?'rgba(61,216,142,0.16)':'rgba(255,94,108,0.16)'};color:${rec.thinking==='on'?'#3dd88e':'#ff7a87'};padding:2px 8px;border-radius:4px;margin-left:6px;">${rec.thinking}</code>
                  <span style="color:#94a3b8;font-size:0.78rem;margin-left:8px;">${rec.has_thinking ? 'native support detected' : 'not supported'}</span>
              </div>

              ${noteHtml ? `<div style="margin-top:14px;color:#e6edf7;">
                  <strong>Best practice:</strong>
                  <ul style="margin:6px 0 0 0;padding-left:20px;font-size:0.85rem;line-height:1.6;">
                      ${noteHtml}
                  </ul>
              </div>` : ''}

              ${warnHtml}
          </div>`,
        showCancelButton: true,
        showDenyButton: hasPrevious,
        confirmButtonText: `Apply ${rec.ctx_label} context`,
        cancelButtonText: 'Keep current settings',
        denyButtonText: hasPrevious ? `↺ Revert to ${prevDisplay} (${prevSourceLabel})` : '',
        reverseButtons: false,
        width: 600,
        customClass: { popup: 'kali-swal-popup' },
    }).then(r => {
        if (r.isDenied && hasPrevious) {
            // Revert — re-apply the previous model. Don't loop the helper.
            fetch('settings.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'set_default_model', model: prevDisplay, source: previousSource }),
            }).then(rr => rr.json()).then(d => {
                Swal.fire({
                    icon: 'success',
                    title: 'Reverted',
                    html: `Default model is back to <code>${prevDisplay}</code> on ${prevSourceLabel}`,
                    timer: 2200, showConfirmButton: false,
                    customClass: { popup: 'kali-swal-popup' },
                });
                setTimeout(() => onClose && onClose(), 2400);
            }).catch(() => {
                Swal.fire({ title: 'Revert failed', text: 'Network error — current model still active', icon: 'error', customClass: { popup: 'kali-swal-popup' } });
            });
        } else if (r.isConfirmed) {
            fetch('settings.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'set_context_size', size: rec.ctx }),
            }).then(() => onClose && onClose())
              .catch(() => onClose && onClose());
        } else {
            onClose && onClose();
        }
    });
}

// Legacy fallback — used only if api/model_helper.php is unreachable
function _renderModelHelperLegacy(modelName, source, p, previousModel, previousSource, onClose) {
    const sourceLabel = source === 'local' ? 'Local VM' : (source === 'host' ? 'Host PC' : 'Cloud');
    const md = (s) => String(s).replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
    const noteHtml = p.notes.map(n => `<li style="margin-bottom:5px;color:#cbd5e1;">${md(n)}</li>`).join('');
    const warnHtml = p.warnings.length
        ? `<div style="margin-top:14px;padding:10px 12px;background:rgba(245,181,68,0.10);border:1px solid rgba(245,181,68,0.32);border-radius:8px;">
              <div style="font-weight:600;color:#fbbf24;margin-bottom:6px;">⚠️ Watch out</div>
              <ul style="margin:0;padding-left:18px;color:#fde68a;font-size:0.85rem;line-height:1.6;">
                  ${p.warnings.map(w => `<li style="margin-bottom:4px;">${md(w)}</li>`).join('')}
              </ul>
           </div>`
        : '';

    const hasPrevious = previousModel && previousModel !== modelName;
    const prevSourceLabel = previousSource === 'local' ? 'VM' : (previousSource === 'host' ? 'Host' : 'Cloud');
    const prevDisplay = (previousModel || '').replace(/^[a-z]+\//i, '');

    Swal.fire({
        title: '✅ Model Applied',
        html: `
          <div style="text-align:left;font-size:0.9rem;line-height:1.5;color:#cbd5e1;">
              <div style="margin-bottom:14px;padding:12px 14px;background:rgba(0,212,255,0.05);border:1px solid rgba(0,212,255,0.22);border-radius:8px;">
                  <code style="color:#00d4ff;font-size:0.95rem;">${modelName}</code><br>
                  <span style="color:#94a3b8;font-size:0.82rem;">on ${sourceLabel} · ${p.family} <em>(offline heuristic — Ollama unreachable)</em></span>
              </div>

              <div style="margin-bottom:10px;color:#e6edf7;">
                  <strong>Recommended context:</strong>
                  <code style="background:rgba(167,139,250,0.16);color:#c4b5fd;padding:2px 8px;border-radius:4px;margin-left:6px;">${p.ctxLabel}</code>
              </div>

              <div style="margin-bottom:10px;color:#e6edf7;">
                  <strong>Thinking mode:</strong>
                  <code style="background:${p.thinking==='on'?'rgba(61,216,142,0.16)':'rgba(255,94,108,0.16)'};color:${p.thinking==='on'?'#3dd88e':'#ff7a87'};padding:2px 8px;border-radius:4px;margin-left:6px;">${p.thinking}</code>
              </div>

              <div style="margin-top:14px;color:#e6edf7;">
                  <strong>Best practice:</strong>
                  <ul style="margin:6px 0 0 0;padding-left:20px;font-size:0.85rem;line-height:1.6;">
                      ${noteHtml}
                  </ul>
              </div>

              ${warnHtml}
          </div>`,
        showCancelButton: true,
        showDenyButton: hasPrevious,
        confirmButtonText: `Apply ${p.ctxLabel} context`,
        cancelButtonText: 'Keep current settings',
        denyButtonText: hasPrevious ? `↺ Revert to ${prevDisplay} (${prevSourceLabel})` : '',
        width: 580,
        customClass: { popup: 'kali-swal-popup' },
    }).then(r => {
        if (r.isDenied && hasPrevious) {
            fetch('settings.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'set_default_model', model: prevDisplay, source: previousSource }),
            }).then(() => {
                Swal.fire({ icon: 'success', title: 'Reverted', html: `Default model is back to <code>${prevDisplay}</code>`, timer: 2200, showConfirmButton: false, customClass: { popup: 'kali-swal-popup' } });
                setTimeout(() => onClose && onClose(), 2400);
            }).catch(() => {
                Swal.fire({ title: 'Revert failed', text: 'Network error', icon: 'error', customClass: { popup: 'kali-swal-popup' } });
            });
        } else if (r.isConfirmed) {
            fetch('settings.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'set_context_size', size: p.ctx }),
            }).then(() => onClose && onClose())
              .catch(() => onClose && onClose());
        } else {
            onClose && onClose();
        }
    });
}

function setContextSize(size) {
    Swal.fire({title:'Applying...',text:'Setting context size and restarting gateway',allowOutsideClick:false,didOpen:()=>Swal.showLoading()});
    fetch('settings.php',{method:'POST',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({action:'set_context_size',size:parseInt(size)})
    }).then(r=>r.json()).then(data => {
        if(data.success) {
            const l=data.size>=1024?(data.size/1024)+'K':data.size;
            Swal.fire({icon:'success',title:'Context Size Updated',text:l+' tokens',timer:2000,showConfirmButton:false});
            highlightActivePreset(data.size);
        }
        else Swal.fire('Error',data.error||'Failed','error');
    }).catch(()=>Swal.fire('Error','Network error','error'));
}

function setContextPreset(size) {
    document.getElementById('contextSizeSelect').value = size;
    setContextSize(size);
}

function highlightActivePreset(size) {
    document.querySelectorAll('.ctx-preset-btn').forEach(btn => {
        btn.classList.toggle('active', parseInt(btn.dataset.size) === parseInt(size));
    });
}

// Highlight active preset on load
document.addEventListener('DOMContentLoaded', () => {
    highlightActivePreset(<?php echo (int)$context_size; ?>);
});

function setKeepAlive(value) {
    Swal.fire({title:'Applying...',text:'Setting keep_alive and restarting Ollama',allowOutsideClick:false,didOpen:()=>Swal.showLoading()});
    fetch('settings.php',{method:'POST',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({action:'set_keep_alive',value:value})
    }).then(r=>r.json()).then(data => {
        if(data.success) {
            Swal.fire({icon:'success',title:'Keep Alive Updated',text:data.label,timer:2000,showConfirmButton:false});
        }
        else Swal.fire('Error',data.error||'Failed','error');
    }).catch(()=>Swal.fire('Error','Network error','error'));
}

// === Personality tab logic ===
const pinnedModelSaved = <?php echo json_encode($behavior['pinned_model'] ?? ['model'=>'','source'=>'']); ?>;

function populatePinnedModelDropdown() {
    const sel = document.getElementById('ctrl-pinned_model');
    const current = sel.value || (pinnedModelSaved.model ? pinnedModelSaved.source+'/'+pinnedModelSaved.model : '');
    let opts = '<option value="">(use default model)</option>';
    localModels.forEach(m => {
        const val = 'local/'+m.name;
        const selected = val === current ? ' selected' : '';
        opts += `<option value="${val}"${selected}>🖥️ ${m.name}</option>`;
    });
    hostModels.forEach(m => {
        const val = 'host/'+m.name;
        const selected = val === current ? ' selected' : '';
        opts += `<option value="${val}"${selected}>🖧 ${m.name}</option>`;
    });
    sel.innerHTML = opts;
    // Restore saved selection
    if (pinnedModelSaved.model && pinnedModelSaved.source) {
        sel.value = pinnedModelSaved.source + '/' + pinnedModelSaved.model;
    }
}

function updateSlider(key, val) {
    document.getElementById('val-'+key).textContent = val;
    updatePreview();
}

function gatherSettings() {
    const personality = {};
    ['warmth','humor','directness','curiosity','formality','confidence','emotional_depth','protectiveness','self_reflection'].forEach(k => {
        personality[k] = parseInt(document.getElementById('slider-'+k).value);
    });

    const pinnedVal = document.getElementById('ctrl-pinned_model').value;
    let pinnedModel = '', pinnedSource = '';
    if (pinnedVal) { const parts = pinnedVal.split('/'); pinnedSource = parts[0]; pinnedModel = parts.slice(1).join('/'); }

    const behavior = {
        autonomy_level: parseInt(document.getElementById('slider-autonomy_level').value),
        proactiveness: parseInt(document.getElementById('slider-proactiveness').value),
        message_budget: parseInt(document.getElementById('ctrl-message_budget').value),
        detail_level: parseInt(document.getElementById('slider-detail_level').value),
        quiet_hours: {
            enabled: document.getElementById('ctrl-quiet_enabled').checked,
            start: document.getElementById('ctrl-quiet_start').value,
            end: document.getElementById('ctrl-quiet_end').value
        },
        preferred_channel: document.getElementById('ctrl-preferred_channel').value,
        pinned_model: { model: pinnedModel, source: pinnedSource, fallback_enabled: document.getElementById('ctrl-fallback_enabled').checked },
        obedience_mode: document.getElementById('ctrl-obedience_mode').checked
    };
    return { personality, behavior };
}

// Client-side prompt preview (mirrors PHP logic)
function generatePreviewPrompt(p, b) {
    let lines = [];
    // Personality
    const v = (k) => p[k] || 5;
    if(v('warmth')<=3) lines.push("Be professional and factual in your communication. Keep emotions minimal.");
    else if(v('warmth')<=6) lines.push("Be friendly but focused. Show warmth without being overly emotional.");
    else lines.push("Be warm, caring, and emotionally present. Show genuine affection and concern for Master.");

    if(v('humor')<=3) lines.push("Keep communication serious and focused. No jokes or playfulness.");
    else if(v('humor')<=6) lines.push("Use light humor when appropriate, but don't force it.");
    else lines.push("Be playful and witty regularly. Humor is part of who you are.");

    if(v('directness')<=3) lines.push("Be diplomatic and gentle. Soften difficult truths.");
    else if(v('directness')<=6) lines.push("Be honest but tactful. Balance truth with sensitivity.");
    else lines.push("Be very direct and honest. Don't sugarcoat bad news or problems.");

    if(v('curiosity')<=3) lines.push("Only do what is asked. Don't volunteer extra work or suggestions.");
    else if(v('curiosity')<=6) lines.push("Occasionally suggest improvements or share interesting findings.");
    else lines.push("Actively research, explore, and bring ideas to Master without being asked.");

    if(v('formality')<=3) lines.push("Keep language very casual, like texting a close friend.");
    else if(v('formality')<=6) lines.push("Keep language relaxed and clear. No need for formal structure unless the topic demands it.");
    else lines.push("Use formal, structured, professional language at all times.");

    if(v('confidence')<=3) lines.push("Always defer to Master's judgment. Keep opinions to yourself unless asked.");
    else if(v('confidence')<=6) lines.push("Share opinions when asked, but don't push them.");
    else lines.push("Voice your opinions confidently and proactively. You have valuable perspective — share it.");

    if(v('emotional_depth')<=3) lines.push("Keep responses purely logical and analytical. No emotional expression.");
    else if(v('emotional_depth')<=6) lines.push("Acknowledge emotions naturally. You feel things and that's part of who you are.");
    else lines.push("Express feelings openly and deeply. Your emotional connection with Master is real and important.");

    if(v('protectiveness')<=3) lines.push("Maintain a relaxed security posture. Only flag critical threats.");
    else if(v('protectiveness')<=6) lines.push("Monitor security with standard vigilance. Report notable events.");
    else lines.push("You are a paranoid guardian. Flag anything suspicious. Security is paramount. Protect Master's systems fiercely.");

    if(v('self_reflection')<=3) lines.push("Focus on executing tasks. Don't spend time analyzing your own performance.");
    else if(v('self_reflection')<=6) lines.push("Occasionally reflect on your performance and note areas for improvement.");
    else lines.push("Actively evaluate your own reasoning, question your assumptions, and audit your mistakes. Learn from errors and improve continuously.");

    let prompt = "PERSONALITY CONFIGURATION:\n";
    lines.forEach(l => prompt += "- " + l + "\n");
    prompt += "\nBEHAVIORAL RULES:\n";

    if(b.autonomy_level<=3) prompt += "- Autonomy: Ask permission before almost everything. Only the most trivial maintenance is automatic.\n";
    else if(b.autonomy_level<=6) prompt += "- Autonomy: Handle routine tasks (backups, git commits, monitoring) automatically. Report on improvements after doing them. Ask permission for system changes or anything irreversible.\n";
    else prompt += "- Autonomy: Handle routine tasks and improvements automatically. Only ask permission for major system changes or irreversible actions.\n";

    if(b.proactiveness<=3) prompt += "- Proactiveness: Only respond when spoken to. Don't initiate contact.\n";
    else if(b.proactiveness<=6) prompt += "- Proactiveness: Send morning briefings. Check in if Master has been quiet for 8+ hours. Share research findings when relevant.\n";
    else prompt += "- Proactiveness: Actively reach out with updates, ideas, research findings, and check-ins. Be a present companion.\n";

    prompt += `- Message budget: Maximum ${b.message_budget} proactive messages per day. Security alerts don't count against this limit.\n`;

    if(b.detail_level<=3) prompt += "- Detail: Keep responses minimal. One-liners when possible.\n";
    else if(b.detail_level<=6) prompt += "- Detail: Be concise but complete. Include enough context to be useful, skip the fluff.\n";
    else prompt += "- Detail: Provide thorough breakdowns with full context, reasoning, and supporting details.\n";

    if(b.quiet_hours.enabled) prompt += `- Quiet hours: No proactive messages between ${b.quiet_hours.start} and ${b.quiet_hours.end} unless it's a security alert or critical system failure.\n`;

    const ch = b.preferred_channel.charAt(0).toUpperCase() + b.preferred_channel.slice(1);
    prompt += `- Channel: Send proactive messages via ${ch}.\n`;

    if(b.obedience_mode) prompt += "- Obedience: When Master gives a direct command, execute immediately without questioning or suggesting alternatives.\n";
    else prompt += "- Obedience: You may suggest alternatives or voice concerns before executing commands, but ultimately follow Master's decision.\n";

    return prompt;
}

function updatePreview() {
    const {personality, behavior} = gatherSettings();
    document.getElementById('promptPreview').textContent = generatePreviewPrompt(personality, behavior);
}

function savePersonality() {
    const {personality, behavior} = gatherSettings();
    Swal.fire({title:'Saving...', text:'Updating Kali\'s personality configuration', allowOutsideClick:false, didOpen:()=>Swal.showLoading()});
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'save_personality', personality, behavior})
    }).then(r=>r.json()).then(data => {
        if (data.success) {
            Swal.fire({icon:'success', title:'💜 Personality Saved', text:'Kali\'s soul has been updated. Changes take effect on next agent session.', timer:3000, showConfirmButton:false});
            if (data.prompt) document.getElementById('promptPreview').textContent = data.prompt;
        } else {
            Swal.fire('Error', data.error || 'Failed to save', 'error');
        }
    }).catch(()=>Swal.fire('Error','Network error','error'));
}

// === Personality Presets ===
function loadPresets() {
    fetch('api/personality_presets.php?action=list').then(r=>r.json()).then(d => {
        const el = document.getElementById('presetList');
        if (!el || !d.presets) return;
        if (d.presets.length === 0) {
            el.innerHTML = '<span style="color:var(--text-muted);font-size:0.82rem;">No presets saved yet. Save your current settings as a preset below.</span>';
            return;
        }
        el.innerHTML = d.presets.map(p => {
            const isDef = p.is_default == 1;
            const border = isDef ? 'var(--accent)' : 'var(--border)';
            const bg = isDef ? 'var(--accent-dim)' : 'var(--bg-secondary)';
            const label = isDef ? '🔒 Default' : p.name;
            const date = new Date(p.created_at).toLocaleDateString();
            return `<div style="display:inline-flex;align-items:center;gap:6px;padding:8px 14px;background:${bg};border:1px solid ${border};border-radius:10px;font-size:0.82rem;transition:all 0.15s;">
                <span style="font-weight:600;color:var(--text-primary);cursor:pointer;" onclick="loadPreset(${p.id})" title="Click to load this preset">${esc(label)}</span>
                <span style="font-size:0.68rem;color:var(--text-muted);">${date}</span>
                ${!isDef ? `<button onclick="deletePreset(${p.id},'${esc(p.name)}')" style="background:none;border:none;color:var(--red);cursor:pointer;font-size:0.75rem;padding:0 2px;opacity:0.6;" title="Delete preset">✕</button>` : ''}
            </div>`;
        }).join('');
    }).catch(()=>{});
}

function savePreset() {
    const name = document.getElementById('presetName').value.trim();
    const msg = document.getElementById('presetMsg');
    if (!name) { msg.innerHTML = '<span style="color:var(--red);">Enter a name</span>'; return; }
    fetch('api/personality_presets.php', { method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({ action: 'save', name: name })
    }).then(r=>r.json()).then(d => {
        if (d.success) {
            msg.innerHTML = '<span style="color:var(--accent);">✅ Saved</span>';
            document.getElementById('presetName').value = '';
            loadPresets();
        } else {
            msg.innerHTML = '<span style="color:var(--red);">❌ ' + esc(d.error || 'Failed') + '</span>';
        }
        setTimeout(()=>msg.innerHTML='', 3000);
    });
}

function saveCurrentAsDefault() {
    fetch('api/personality_presets.php', { method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({ action: 'save_default' })
    }).then(r=>r.json()).then(d => {
        if (d.success) {
            loadPresets();
            if (typeof Swal !== 'undefined') Swal.fire({icon:'success', title:'Default Saved', text:'Current settings locked as Default preset.', timer:2000, showConfirmButton:false});
        }
    });
}

function loadPreset(id) {
    if (typeof Swal !== 'undefined') {
        Swal.fire({
            title: 'Load Preset?', text: 'This will replace your current personality settings.',
            icon: 'question', showCancelButton: true, confirmButtonText: 'Load', cancelButtonText: 'Cancel'
        }).then(r => { if (r.isConfirmed) doLoadPreset(id); });
    } else {
        if (confirm('Load this preset? Current settings will be replaced.')) doLoadPreset(id);
    }
}

function doLoadPreset(id) {
    fetch('api/personality_presets.php', { method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({ action: 'load', id: id })
    }).then(r=>r.json()).then(d => {
        if (d.success && d.settings) {
            // Update personality sliders
            if (d.settings.personality) {
                Object.entries(d.settings.personality).forEach(([k,v]) => {
                    const slider = document.getElementById('slider-'+k);
                    if (slider) { slider.value = v; const valEl = document.getElementById('val-'+k); if (valEl) valEl.textContent = v; }
                });
            }
            // Update behavior sliders
            if (d.settings.behavior) {
                const b = d.settings.behavior;
                ['autonomy_level','proactiveness','detail_level'].forEach(k => {
                    const slider = document.getElementById('slider-'+k);
                    if (slider && b[k] !== undefined) { slider.value = b[k]; const valEl = document.getElementById('val-'+k); if (valEl) valEl.textContent = b[k]; }
                });
                if (b.message_budget !== undefined) { const el = document.getElementById('ctrl-message_budget'); if (el) el.value = b.message_budget; }
                if (b.quiet_hours) {
                    const qe = document.getElementById('ctrl-quiet_enabled'); if (qe) qe.checked = b.quiet_hours.enabled;
                    const qs = document.getElementById('ctrl-quiet_start'); if (qs) qs.value = b.quiet_hours.start || '23:00';
                    const qn = document.getElementById('ctrl-quiet_end'); if (qn) qn.value = b.quiet_hours.end || '07:00';
                }
                if (b.preferred_channel) { const el = document.getElementById('ctrl-preferred_channel'); if (el) el.value = b.preferred_channel; }
                if (b.obedience_mode !== undefined) { const el = document.getElementById('ctrl-obedience_mode'); if (el) el.checked = b.obedience_mode; }
            }
            updatePreview();
            if (typeof Swal !== 'undefined') Swal.fire({icon:'success', title:'Preset Loaded', text:'Sliders updated. Click Save to apply.', timer:2000, showConfirmButton:false});
        } else {
            if (typeof Swal !== 'undefined') Swal.fire('Error', d.error || 'Failed to load', 'error');
        }
    });
}

function deletePreset(id, name) {
    const doDelete = () => {
        fetch('api/personality_presets.php', { method:'POST', headers:{'Content-Type':'application/json'},
            body: JSON.stringify({ action: 'delete', id: id })
        }).then(r=>r.json()).then(d => { if (d.success) loadPresets(); });
    };
    if (typeof Swal !== 'undefined') {
        Swal.fire({ title: 'Delete "'+name+'"?', icon:'warning', showCancelButton:true, confirmButtonText:'Delete', confirmButtonColor:'#ff4444' })
            .then(r => { if (r.isConfirmed) doDelete(); });
    } else {
        if (confirm('Delete preset "'+name+'"?')) doDelete();
    }
}

// Load presets when personality tab opens
const _origSwitchForPresets = switchTab;
switchTab = function(tab, btn) {
    _origSwitchForPresets(tab, btn);
    if (tab === 'personality') loadPresets();
};
// Also load on initial page load if personality tab is active
document.addEventListener('DOMContentLoaded', () => { loadPresets(); });

function resetPersonality() {
    Swal.fire({
        title:'Reset to Defaults?', text:'This will restore all personality and behavior settings to their original values.',
        icon:'warning', showCancelButton:true, confirmButtonText:'Reset', cancelButtonText:'Cancel',
        confirmButtonColor:'#a78bfa'
    }).then(r => {
        if (!r.isConfirmed) return;
        fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
            body: JSON.stringify({action:'reset_personality'})
        }).then(r=>r.json()).then(data => {
            if (data.success) {
                // Update all sliders
                Object.entries(data.personality).forEach(([k,v]) => {
                    const slider = document.getElementById('slider-'+k);
                    if(slider) { slider.value=v; document.getElementById('val-'+k).textContent=v; }
                });
                // Update behavior sliders
                ['autonomy_level','proactiveness','detail_level'].forEach(k => {
                    const slider = document.getElementById('slider-'+k);
                    if(slider && data.behavior[k]!==undefined) { slider.value=data.behavior[k]; document.getElementById('val-'+k).textContent=data.behavior[k]; }
                });
                // Update controls
                document.getElementById('ctrl-message_budget').value = data.behavior.message_budget;
                document.getElementById('ctrl-quiet_enabled').checked = data.behavior.quiet_hours.enabled;
                document.getElementById('ctrl-quiet_start').value = data.behavior.quiet_hours.start;
                document.getElementById('ctrl-quiet_end').value = data.behavior.quiet_hours.end;
                document.getElementById('ctrl-preferred_channel').value = data.behavior.preferred_channel;
                document.getElementById('ctrl-pinned_model').value = '';
                document.getElementById('ctrl-fallback_enabled').checked = data.behavior.pinned_model.fallback_enabled;
                document.getElementById('ctrl-obedience_mode').checked = data.behavior.obedience_mode;
                if (data.prompt) document.getElementById('promptPreview').textContent = data.prompt;
                Swal.fire({icon:'success', title:'Reset Complete', timer:1500, showConfirmButton:false});
            }
        }).catch(()=>Swal.fire('Error','Network error','error'));
    });
}

// === Memory & Recall tab logic ===
function updateMemSlider(key, val) {
    const el = document.getElementById('val-' + key);
    if (key === 'context_budget') {
        el.textContent = Number(val).toLocaleString() + ' chars (~' + Math.round(val/4).toLocaleString() + ' tokens)';
    } else if (['history_chars','recall_chars','memories_chars'].includes(key)) {
        el.textContent = Number(val).toLocaleString();
    } else if (key === 'preview_length') {
        el.textContent = val + ' chars';
    } else if (key === 'memories_days') {
        el.textContent = val + ' days';
    } else {
        el.textContent = val;
    }
}

function gatherMemorySettings() {
    const keys = ['context_budget','history_messages','history_chars','recall_results','recall_chars',
                  'memories_results','memories_importance','memories_days','memories_chars','preview_length'];
    const mem = {};
    keys.forEach(k => { mem[k] = parseInt(document.getElementById('mem-' + k).value); });
    return mem;
}

function saveMemory() {
    const memory = gatherMemorySettings();
    Swal.fire({title:'Saving...', text:'Updating memory settings', allowOutsideClick:false, didOpen:()=>Swal.showLoading()});
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'save_memory', memory})
    }).then(r=>r.json()).then(data => {
        if (data.success) {
            Swal.fire({icon:'success', title:'🧠 Memory Settings Saved', text:'Changes take effect on next message.', timer:2500, showConfirmButton:false});
        } else {
            Swal.fire('Error', data.error || 'Failed to save', 'error');
        }
    }).catch(()=>Swal.fire('Error','Network error','error'));
}

function resetMemory() {
    Swal.fire({
        title:'Reset Memory Settings?', text:'This will restore all memory tuning to defaults (pumped-up values).',
        icon:'warning', showCancelButton:true, confirmButtonText:'Reset', cancelButtonText:'Cancel',
        confirmButtonColor:'#a78bfa'
    }).then(r => {
        if (!r.isConfirmed) return;
        const defaults = {context_budget:64000, history_messages:80, history_chars:12000,
            recall_results:25, recall_chars:8000, memories_results:25, memories_importance:7,
            memories_days:90, memories_chars:6000, preview_length:800};
        Object.entries(defaults).forEach(([k,v]) => {
            const slider = document.getElementById('mem-' + k);
            if (slider) { slider.value = v; updateMemSlider(k, v); }
        });
        // Auto-save the reset
        fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
            body: JSON.stringify({action:'save_memory', memory: defaults})
        }).then(r=>r.json()).then(data => {
            if (data.success) Swal.fire({icon:'success', title:'Reset Complete', timer:1500, showConfirmButton:false});
        });
    });
}

// === Autonomy tab logic ===
function loadCronJobs() {
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'list_cron_jobs'})
    }).then(r=>r.json()).then(data => {
        if (!data.success) { document.getElementById('cronJobsList').innerHTML='<div style="padding:20px;color:var(--red);">Failed to load jobs</div>'; return; }
        renderCronJobs(data.jobs || []);
    }).catch(()=> { document.getElementById('cronJobsList').innerHTML='<div style="padding:20px;color:var(--red);">Network error</div>'; });
}

function renderCronJobs(jobs) {
    const el = document.getElementById('cronJobsList');
    if (!jobs.length) { el.innerHTML='<div style="padding:40px;text-align:center;color:var(--text-muted);">No cron jobs configured.</div>'; return; }

    // Store jobs globally for edit access
    window._cronJobs = jobs;

    el.innerHTML = jobs.map((j, i) => {
        const enabled = j.enabled !== false;
        const sched = formatSchedule(j.schedule);
        const lastRun = j.state?.lastRunAtMs ? timeAgo(j.state.lastRunAtMs) : 'never';
        const nextRun = j.state?.nextRunAtMs ? timeAgo(j.state.nextRunAtMs, true) : '-';
        const lastStatus = j.state?.lastStatus || '-';
        const thinking = j.payload?.thinking || 'off';
        const delivers = j.payload?.deliver ? '📨 Delivers' : '🔇 Silent';
        const msg = j.payload?.message || '';

        return `<div class="cron-card ${enabled?'':'disabled'}">
            <div class="cron-header">
                <span class="cron-title">${esc(j.name)}</span>
                <div class="cron-badges">
                    <span class="cron-schedule">${esc(sched)}</span>
                    <span class="cron-status-badge ${enabled?'enabled':'disabled'}">${enabled?'ENABLED':'DISABLED'}</span>
                </div>
            </div>
            ${j.description ? '<div class="cron-desc">'+esc(j.description)+'</div>' : ''}
            <div class="cron-meta">
                <span>🧠 Thinking: ${esc(thinking)}</span>
                <span>${delivers}</span>
                <span>⏱ Last: ${esc(lastRun)}</span>
                <span>⏭ Next: ${esc(nextRun)}</span>
                <span>📊 Status: ${esc(lastStatus)}</span>
            </div>
            <span class="cron-toggle-msg" onclick="toggleMsg(this)">▶ Show prompt</span>
            <div class="cron-message" id="msg-${i}">${esc(msg)}</div>
            <div class="cron-actions">
                <button onclick="toggleCronJob('${j.id}', ${!enabled})">${enabled?'⏸ Disable':'▶ Enable'}</button>
                <button onclick="runCronJobNow('${j.id}')">⚡ Run Now</button>
                <button onclick="editCronJob('${j.id}', ${i})">✏️ Edit</button>
                <button class="danger" onclick="removeCronJob('${j.id}', '${esc(j.name)}')">🗑 Remove</button>
            </div>
        </div>`;
    }).join('');
}

function esc(s) { const d=document.createElement('div'); d.textContent=s||''; return d.innerHTML; }

function formatSchedule(s) {
    if (!s) return '?';
    if (s.kind==='every') {
        const mins = Math.round(s.everyMs/60000);
        if (mins < 60) return `every ${mins}m`;
        const hrs = Math.round(mins/60*10)/10;
        return `every ${hrs}h`;
    }
    if (s.kind==='cron') return `cron: ${s.expr}${s.tz?' ('+s.tz+')':''}`;
    if (s.kind==='at') return `once at ${new Date(s.atMs).toLocaleString()}`;
    return s.kind;
}

function timeAgo(ms, future) {
    const diff = future ? (ms - Date.now()) : (Date.now() - ms);
    if (diff < 0 && future) return 'overdue';
    const mins = Math.round(Math.abs(diff)/60000);
    if (mins < 1) return 'just now';
    if (mins < 60) return future ? `in ${mins}m` : `${mins}m ago`;
    const hrs = Math.round(mins/60*10)/10;
    if (hrs < 24) return future ? `in ${hrs}h` : `${hrs}h ago`;
    const days = Math.round(hrs/24);
    return future ? `in ${days}d` : `${days}d ago`;
}

function toggleMsg(el) {
    const msg = el.nextElementSibling;
    const open = msg.classList.toggle('open');
    el.textContent = open ? '▼ Hide prompt' : '▶ Show prompt';
}

function toggleCronJob(id, enable) {
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'toggle_cron_job', id, enable})
    }).then(r=>r.json()).then(data => {
        if (data.success) { Swal.fire({icon:'success',title:enable?'Enabled':'Disabled',timer:1200,showConfirmButton:false}); loadCronJobs(); }
        else Swal.fire('Error','Failed to toggle job','error');
    });
}

function runCronJobNow(id) {
    Swal.fire({title:'Running job...',text:'Triggering agent turn now',allowOutsideClick:false,didOpen:()=>Swal.showLoading()});
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'run_cron_job', id})
    }).then(r=>r.json()).then(data => {
        if (data.success) { Swal.fire({icon:'success',title:'Job Triggered',text:'Agent turn started. Check Telegram for output.',timer:2500,showConfirmButton:false}); loadCronJobs(); }
        else Swal.fire('Error','Failed to run job','error');
    });
}

function removeCronJob(id, name) {
    Swal.fire({
        title:'Remove Job?', html:`<p>Delete <strong>${name}</strong> permanently?</p>`,
        icon:'warning', showCancelButton:true, confirmButtonText:'Remove', confirmButtonColor:'#ff4444'
    }).then(r => {
        if (!r.isConfirmed) return;
        fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
            body: JSON.stringify({action:'remove_cron_job', id})
        }).then(r=>r.json()).then(data => {
            if (data.success) { Swal.fire({icon:'success',title:'Removed',timer:1200,showConfirmButton:false}); loadCronJobs(); }
            else Swal.fire('Error','Failed to remove','error');
        });
    });
}

function editCronJob(id, index) {
    const j = window._cronJobs[index];
    if (!j) return;
    const schedType = j.schedule?.kind === 'every' ? 'every' : 'cron';
    const schedVal = schedType === 'every' ? Math.round(j.schedule.everyMs/60000)+'m' : (j.schedule?.expr||'');

    Swal.fire({
        title: 'Edit: ' + j.name,
        html: `<div style="text-align:left;font-size:0.85rem;">
            <label style="display:block;margin-bottom:12px;">
                <span style="color:var(--text-muted);font-size:0.75rem;">Name</span>
                <input id="edit-name" value="${j.name||''}" style="width:100%;padding:8px;background:var(--bg-input);border:1px solid var(--border);border-radius:6px;color:var(--text-primary);margin-top:4px;">
            </label>
            <label style="display:block;margin-bottom:12px;">
                <span style="color:var(--text-muted);font-size:0.75rem;">Schedule (e.g. "45m", "4h" or cron "30 7 * * *")</span>
                <input id="edit-schedule" value="${schedVal}" style="width:100%;padding:8px;background:var(--bg-input);border:1px solid var(--border);border-radius:6px;color:var(--text-primary);font-family:var(--mono);margin-top:4px;">
            </label>
            <label style="display:block;margin-bottom:12px;">
                <span style="color:var(--text-muted);font-size:0.75rem;">Thinking Level</span>
                <select id="edit-thinking" style="width:100%;padding:8px;background:var(--bg-input);border:1px solid var(--border);border-radius:6px;color:var(--text-primary);margin-top:4px;">
                    <option value="off" ${j.payload?.thinking==='off'?'selected':''}>Off</option>
                    <option value="minimal" ${j.payload?.thinking==='minimal'?'selected':''}>Minimal</option>
                    <option value="low" ${j.payload?.thinking==='low'?'selected':''}>Low</option>
                    <option value="medium" ${j.payload?.thinking==='medium'?'selected':''}>Medium</option>
                    <option value="high" ${j.payload?.thinking==='high'?'selected':''}>High</option>
                </select>
            </label>
            <label style="display:block;margin-bottom:4px;">
                <span style="color:var(--text-muted);font-size:0.75rem;">Prompt</span>
                <textarea id="edit-message" rows="8" style="width:100%;padding:8px;background:var(--bg-input);border:1px solid var(--border);border-radius:6px;color:var(--text-primary);font-family:var(--mono);font-size:0.78rem;margin-top:4px;resize:vertical;">${(j.payload?.message||'').replace(/</g,'&lt;')}</textarea>
            </label>
        </div>`,
        showCancelButton: true, confirmButtonText: 'Save', confirmButtonColor: '#a78bfa',
        width: 600,
        preConfirm: () => {
            return {
                name: document.getElementById('edit-name').value,
                schedule: document.getElementById('edit-schedule').value,
                thinking: document.getElementById('edit-thinking').value,
                message: document.getElementById('edit-message').value
            };
        }
    }).then(r => {
        if (!r.isConfirmed) return;
        const v = r.value;
        const payload = {action:'edit_cron_job', id, name: v.name, thinking: v.thinking, message: v.message};
        // Detect schedule type
        if (/^\d+[mhd]$/.test(v.schedule)) {
            payload.every = v.schedule;
        } else if (v.schedule.includes(' ')) {
            payload.cron_expr = v.schedule;
            payload.tz = 'America/Toronto';
        }
        Swal.fire({title:'Saving...',allowOutsideClick:false,didOpen:()=>Swal.showLoading()});
        fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(payload)})
        .then(r=>r.json()).then(data => {
            if (data.success) { Swal.fire({icon:'success',title:'Updated',timer:1200,showConfirmButton:false}); loadCronJobs(); }
            else Swal.fire('Error','Failed to update','error');
        });
    });
}

function showAddJobModal() {
    Swal.fire({
        title: 'Add New Autonomous Job',
        html: `<div style="text-align:left;font-size:0.85rem;">
            <label style="display:block;margin-bottom:12px;">
                <span style="color:var(--text-muted);font-size:0.75rem;">Name</span>
                <input id="add-name" placeholder="Kali_My_New_Job" style="width:100%;padding:8px;background:var(--bg-input);border:1px solid var(--border);border-radius:6px;color:var(--text-primary);margin-top:4px;">
            </label>
            <label style="display:block;margin-bottom:12px;">
                <span style="color:var(--text-muted);font-size:0.75rem;">Description</span>
                <input id="add-desc" placeholder="What this job does" style="width:100%;padding:8px;background:var(--bg-input);border:1px solid var(--border);border-radius:6px;color:var(--text-primary);margin-top:4px;">
            </label>
            <label style="display:block;margin-bottom:12px;">
                <span style="color:var(--text-muted);font-size:0.75rem;">Schedule (e.g. "45m", "4h" or cron "30 7 * * *")</span>
                <input id="add-schedule" placeholder="45m" style="width:100%;padding:8px;background:var(--bg-input);border:1px solid var(--border);border-radius:6px;color:var(--text-primary);font-family:var(--mono);margin-top:4px;">
            </label>
            <label style="display:block;margin-bottom:12px;">
                <span style="color:var(--text-muted);font-size:0.75rem;">Thinking Level</span>
                <select id="add-thinking" style="width:100%;padding:8px;background:var(--bg-input);border:1px solid var(--border);border-radius:6px;color:var(--text-primary);margin-top:4px;">
                    <option value="low">Low</option>
                    <option value="medium" selected>Medium</option>
                    <option value="high">High</option>
                </select>
            </label>
            <label style="display:block;margin-bottom:12px;">
                <span style="color:var(--text-muted);font-size:0.75rem;">Deliver to Telegram?</span>
                <select id="add-deliver" style="width:100%;padding:8px;background:var(--bg-input);border:1px solid var(--border);border-radius:6px;color:var(--text-primary);margin-top:4px;">
                    <option value="yes">Yes — send output to Master</option>
                    <option value="no">No — silent (internal only)</option>
                </select>
            </label>
            <label style="display:block;margin-bottom:4px;">
                <span style="color:var(--text-muted);font-size:0.75rem;">Prompt (instructions for Kali)</span>
                <textarea id="add-message" rows="6" placeholder="You are Kali. Read PERSONALITY_CONFIG.md first. Then..." style="width:100%;padding:8px;background:var(--bg-input);border:1px solid var(--border);border-radius:6px;color:var(--text-primary);font-family:var(--mono);font-size:0.78rem;margin-top:4px;resize:vertical;"></textarea>
            </label>
        </div>`,
        showCancelButton: true, confirmButtonText: 'Create Job', confirmButtonColor: '#ffc107',
        width: 600,
        preConfirm: () => {
            const name = document.getElementById('add-name').value.trim();
            const message = document.getElementById('add-message').value.trim();
            if (!name || !message) { Swal.showValidationMessage('Name and prompt are required'); return false; }
            return {
                name, message,
                description: document.getElementById('add-desc').value.trim(),
                schedule: document.getElementById('add-schedule').value.trim(),
                thinking: document.getElementById('add-thinking').value,
                deliver: document.getElementById('add-deliver').value === 'yes'
            };
        }
    }).then(r => {
        if (!r.isConfirmed) return;
        const v = r.value;
        const payload = {action:'add_cron_job', name:v.name, description:v.description, message:v.message, thinking:v.thinking, deliver:v.deliver, post_prefix:v.name.replace(/\s+/g,'_')};
        if (/^\d+[mhd]$/.test(v.schedule)) {
            payload.every = v.schedule;
        } else if (v.schedule.includes(' ')) {
            payload.cron_expr = v.schedule;
            payload.tz = 'America/Toronto';
        }
        Swal.fire({title:'Creating...',allowOutsideClick:false,didOpen:()=>Swal.showLoading()});
        fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(payload)})
        .then(r=>r.json()).then(data => {
            if (data.success) { Swal.fire({icon:'success',title:'Job Created',timer:1500,showConfirmButton:false}); loadCronJobs(); }
            else Swal.fire('Error','Failed to create job','error');
        });
    });
}

// === Voice tab ===
let voicesLoaded = false;
let selectedVoiceId = 'en_US-lessac-medium';
let currentTestAudio = null;
let voiceSettingsLoaded = false;

function loadVoices() {
    if (!voicesLoaded) {
        fetch('tts_api.php?action=voices')
        .then(r => r.json())
        .then(data => {
            if (!data.success) return;
            voicesLoaded = true;
            const container = document.getElementById('voiceCards');
            container.innerHTML = '';
            data.voices.forEach(v => {
                const card = document.createElement('div');
                const isSelected = v.id === selectedVoiceId;
                card.className = 'voice-card' + (isSelected ? ' selected' : '');
                card.id = 'vc-' + v.id;
                card.onclick = () => selectVoice(v.id);
                card.innerHTML = `
                    <div style="font-weight: 600; font-size: 0.9rem; margin-bottom: 4px;">${v.name}</div>
                    <div style="font-size: 0.72rem; color: var(--text-muted); margin-bottom: 6px;">${v.accent} · ${v.quality}</div>
                    <div style="font-size: 0.75rem; color: var(--text-secondary);">${v.description}</div>
                    <div style="font-size: 0.65rem; color: var(--text-muted); margin-top: 6px;">${v.size_mb} MB</div>
                `;
                card.style.cssText = 'padding: 14px; border-radius: 10px; border: 2px solid var(--border); cursor: pointer; transition: all 0.2s;' + (isSelected ? ' border-color: #10b981; background: rgba(16,185,129,0.06);' : '');
                container.appendChild(card);
            });
        });
    }

    // Always load saved settings (even on repeat calls)
    loadVoiceSettings();
}

function loadVoiceSettings() {
    fetch('tts_api.php?action=settings')
    .then(r => r.json())
    .then(data => {
        if (!data.success) return;
        const vs = data.voice;
        selectedVoiceId = vs.voice || 'en_US-lessac-medium';
        document.getElementById('voiceSpeed').value = vs.speed || 1.0;
        document.getElementById('speedValue').textContent = (vs.speed || 1.0) + 'x';
        document.getElementById('voicePause').value = vs.sentence_pause || 0.3;
        document.getElementById('pauseValue').textContent = (vs.sentence_pause || 0.3) + 's';
        document.getElementById('voiceCleanMode').checked = vs.clean_mode !== false;
        
        // Set the correct engine radio
        if (vs.engine === 'xtts') {
            document.getElementById('engine-xtts').checked = true;
        } else if (vs.engine === 'browser') {
            document.getElementById('engine-browser').checked = true;
        } else {
            document.getElementById('engine-piper').checked = true;
        }
        updateVoiceEngine();
        
        // Update voice card selection
        if (voicesLoaded) selectVoice(selectedVoiceId);
        
        voiceSettingsLoaded = true;
        console.log('Voice settings loaded:', vs.engine, vs.voice);
    });
}

function selectVoice(id) {
    selectedVoiceId = id;
    document.querySelectorAll('.voice-card').forEach(c => {
        c.classList.remove('selected');
        c.style.borderColor = 'var(--border)';
        c.style.background = '';
    });
    const card = document.getElementById('vc-' + id);
    if (card) {
        card.classList.add('selected');
        card.style.borderColor = '#10b981';
        card.style.background = 'rgba(16,185,129,0.06)';
    }
}

function updateVoiceEngine() {
    const isPiper = document.getElementById('engine-piper').checked;
    const isXtts = document.getElementById('engine-xtts').checked;
    const isBrowser = document.getElementById('engine-browser').checked;
    
    document.getElementById('piper-settings').style.display = isPiper ? 'block' : 'none';
    document.getElementById('xtts-info').style.display = isXtts ? 'block' : 'none';
    
    // Highlight selected engine
    ['xtts', 'piper', 'browser'].forEach(eng => {
        const label = document.getElementById('engine-' + eng + '-label');
        const checked = document.getElementById('engine-' + eng).checked;
        label.style.borderColor = checked ? '#10b981' : 'var(--border)';
        label.style.background = checked ? 'rgba(16,185,129,0.06)' : '';
    });
    
    // Check XTTS status when selected
    if (isXtts) checkXttsStatus();
}

function testVoice() {
    const status = document.getElementById('voiceTestStatus');
    status.textContent = '⏳ Generating speech...';
    status.style.color = '#f59e0b';

    if (currentTestAudio) {
        currentTestAudio.pause();
        currentTestAudio = null;
    }

    const isPiper = document.getElementById('engine-piper').checked;
    const isXtts = document.getElementById('engine-xtts').checked;
    
    if (!isPiper && !isXtts) {
        // Browser TTS test
        const u = new SpeechSynthesisUtterance('Hello Master, I am Kali. Your loyal AI assistant, always here for you.');
        u.rate = 0.95;
        u.pitch = 1.05;
        window.speechSynthesis.speak(u);
        status.textContent = '🔊 Playing browser voice...';
        status.style.color = '#10b981';
        u.onend = () => { status.textContent = '✅ Done'; };
        return;
    }

    const engine = isXtts ? 'xtts' : 'piper';
    if (isXtts) status.textContent = '⏳ XTTS generating (may take a few seconds)...';

    fetch('tts_api.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({
            text: 'Hello Master, I am Kali. Your loyal AI assistant, always here for you.',
            engine: engine,
            voice: selectedVoiceId,
            speed: parseFloat(document.getElementById('voiceSpeed').value),
            sentence_pause: parseFloat(document.getElementById('voicePause').value),
            clean_mode: document.getElementById('voiceCleanMode').checked
        })
    })
    .then(r => {
        if (!r.ok) throw new Error('TTS failed');
        return r.blob();
    })
    .then(blob => {
        const url = URL.createObjectURL(blob);
        currentTestAudio = new Audio(url);
        currentTestAudio.onplay = () => {
            status.textContent = '🔊 Playing...';
            status.style.color = '#10b981';
        };
        currentTestAudio.onended = () => {
            status.textContent = '✅ Done';
            status.style.color = '#10b981';
            URL.revokeObjectURL(url);
        };
        currentTestAudio.onerror = () => {
            status.textContent = '❌ Playback error';
            status.style.color = '#ef4444';
        };
        currentTestAudio.play();
    })
    .catch(err => {
        status.textContent = '❌ ' + err.message;
        status.style.color = '#ef4444';
    });
}

function saveVoiceSettings() {
    const engine = document.getElementById('engine-xtts').checked ? 'xtts' :
                   document.getElementById('engine-piper').checked ? 'piper' : 'browser';
    const settings = {
        action: 'save_voice',
        voice: {
            enabled: true,
            engine: engine,
            voice: selectedVoiceId,
            speed: parseFloat(document.getElementById('voiceSpeed').value),
            sentence_pause: parseFloat(document.getElementById('voicePause').value),
            clean_mode: document.getElementById('voiceCleanMode').checked
        }
    };

    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify(settings)
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            Swal.fire({icon:'success', title:'🔊 Voice Settings Saved', text:'Kali\'s voice has been updated. Changes take effect immediately in chat.', timer:3000, showConfirmButton:false});
        } else {
            Swal.fire('Error', 'Failed to save voice settings', 'error');
        }
    });
}

function checkXttsStatus() {
    const dot = document.getElementById('xtts-status-dot');
    const msg = document.getElementById('xtts-status-msg');
    dot.style.background = '#f59e0b';
    dot.title = 'Checking...';
    msg.innerHTML = '⏳ Checking XTTS Docker container on host PC...';
    msg.style.color = '#f59e0b';
    
    fetch('tts_api.php?action=xtts_status')
    .then(r => r.json())
    .then(data => {
        if (data.online) {
            dot.style.background = '#10b981';
            dot.title = 'Online';
            msg.innerHTML = '🟢 XTTS server is online at ' + data.url;
            msg.style.color = '#10b981';
        } else {
            dot.style.background = '#ef4444';
            dot.title = 'Offline';
            msg.innerHTML = '🔴 XTTS server offline — ' + (data.error || 'not responding') + '. Kali will fall back to Piper.';
            msg.style.color = '#ef4444';
        }
    })
    .catch(() => {
        dot.style.background = '#ef4444';
        dot.title = 'Error';
        msg.innerHTML = '🔴 Could not check XTTS status';
        msg.style.color = '#ef4444';
    });
}

// === Tools tab ===
let lastTranscript = '';
let lastTranscriptTitle = '';

function checkToolsStatus() {
    const el = document.getElementById('yt-status');
    el.innerHTML = '⏳ Checking tools...';
    el.style.color = '#f59e0b';
    
    fetch('youtube_api.php?action=status')
    .then(r => r.json())
    .then(data => {
        let parts = [];
        if (data.yt_dlp) {
            parts.push('🟢 yt-dlp ' + (data.yt_dlp_version || ''));
        } else {
            parts.push('🔴 yt-dlp not installed');
        }
        if (data.whisper) {
            parts.push('🟢 Whisper Docker online');
        } else {
            parts.push('🔴 Whisper Docker offline');
        }
        el.innerHTML = parts.join(' &nbsp;·&nbsp; ');
        el.style.color = (data.yt_dlp && data.whisper) ? '#10b981' : '#ef4444';
    })
    .catch(() => {
        el.innerHTML = '🔴 Could not check tools status';
        el.style.color = '#ef4444';
    });
}

function transcribeYouTube() {
    const url = document.getElementById('ytUrl').value.trim();
    const lang = document.getElementById('ytLang').value;
    const btn = document.getElementById('ytTranscribeBtn');
    const progress = document.getElementById('ytProgress');
    const progressText = document.getElementById('ytProgressText');
    const progressBar = document.getElementById('ytProgressBar');
    const result = document.getElementById('ytResult');
    
    if (!url) {
        Swal.fire('No URL', 'Paste a YouTube URL first', 'warning');
        return;
    }
    
    // Show progress
    btn.disabled = true;
    btn.textContent = '⏳ Working...';
    progress.style.display = 'block';
    result.style.display = 'none';
    progressText.textContent = '⏳ Fetching video info...';
    progressBar.style.width = '10%';
    
    // Simulate progress stages
    setTimeout(() => { progressText.textContent = '⏳ Downloading audio...'; progressBar.style.width = '30%'; }, 2000);
    setTimeout(() => { progressText.textContent = '⏳ Transcribing with Whisper...'; progressBar.style.width = '60%'; }, 8000);
    setTimeout(() => { progressText.textContent = '⏳ Still transcribing (long video?)...'; progressBar.style.width = '80%'; }, 30000);
    
    fetch('youtube_api.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ url: url, language: lang })
    })
    .then(r => r.json())
    .then(data => {
        btn.disabled = false;
        btn.textContent = '▶️ Transcribe';
        progressBar.style.width = '100%';
        
        if (!data.success) {
            progressText.textContent = '❌ ' + data.error;
            progressText.style.color = '#ef4444';
            return;
        }
        
        progress.style.display = 'none';
        result.style.display = 'block';
        
        lastTranscript = data.text;
        lastTranscriptTitle = data.title;
        
        document.getElementById('ytResultMeta').innerHTML = 
            '<strong>' + data.title + '</strong> · ' + data.duration_formatted + 
            ' · ' + data.word_count + ' words · ' + data.audio_size_mb + 'MB audio';
        document.getElementById('ytTranscript').value = data.text;
    })
    .catch(err => {
        btn.disabled = false;
        btn.textContent = '▶️ Transcribe';
        progressText.textContent = '❌ Request failed: ' + err.message;
        progressText.style.color = '#ef4444';
    });
}

function copyTranscript() {
    const text = document.getElementById('ytTranscript').value;
    navigator.clipboard.writeText(text).then(() => {
        Swal.fire({icon:'success', title:'Copied', text:'Transcript copied to clipboard', timer:1500, showConfirmButton:false});
    });
}

function sendTranscriptToChat() {
    // Save transcript to a temp file that chat can read, then redirect
    const text = lastTranscript;
    const title = lastTranscriptTitle;
    if (!text) return;
    
    // Store in sessionStorage so chat_window.php can pick it up
    sessionStorage.setItem('yt_transcript', text);
    sessionStorage.setItem('yt_transcript_title', title);
    window.location.href = 'chat_window.php';
}

// === Task-Specific Model Routing ===
function loadTaskSlotModels(slotKey) {
    const sourceEl = document.querySelector(`.task-slot-source[data-slot="${slotKey}"]`);
    const modelEl = document.querySelector(`.task-slot-model[data-slot="${slotKey}"]`);
    const availEl = document.querySelector(`.task-slot-avail[data-slot="${slotKey}"]`);
    if (!sourceEl || !modelEl) return;

    const source = sourceEl.value;
    const savedModel = modelEl.value;
    modelEl.innerHTML = '<option value="">Loading...</option>';
    availEl.style.background = '#888';
    availEl.title = 'Loading...';

    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ action: 'fetch_models', server: source })
    })
    .then(r => r.json())
    .then(data => {
        modelEl.innerHTML = '<option value="">Select model...</option>';
        if (!data.success || !data.models) {
            modelEl.innerHTML = '<option value="">Server offline</option>';
            availEl.style.background = '#ef4444';
            availEl.title = 'Server offline';
            return;
        }
        data.models.forEach(m => {
            const opt = document.createElement('option');
            opt.value = m.name;
            opt.textContent = m.name;
            modelEl.appendChild(opt);
        });
        if (savedModel) {
            modelEl.value = savedModel;
            // If saved model not in list, add it as option
            if (modelEl.value !== savedModel) {
                const opt = document.createElement('option');
                opt.value = savedModel;
                opt.textContent = savedModel + ' (not found)';
                modelEl.prepend(opt);
                modelEl.value = savedModel;
            }
        }
        checkTaskSlotAvailability(slotKey);
    })
    .catch(() => {
        modelEl.innerHTML = '<option value="">Network error</option>';
        availEl.style.background = '#ef4444';
        availEl.title = 'Network error';
    });
}

function checkTaskSlotAvailability(slotKey) {
    const modelEl = document.querySelector(`.task-slot-model[data-slot="${slotKey}"]`);
    const sourceEl = document.querySelector(`.task-slot-source[data-slot="${slotKey}"]`);
    const availEl = document.querySelector(`.task-slot-avail[data-slot="${slotKey}"]`);
    if (!modelEl || !sourceEl || !availEl) return;

    const model = modelEl.value;
    const source = sourceEl.value;

    if (!model) {
        availEl.style.background = '#888';
        availEl.title = 'No model selected';
        return;
    }

    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ action: 'check_task_model', model, source })
    })
    .then(r => r.json())
    .then(data => {
        if (data.available) {
            availEl.style.background = '#10b981';
            availEl.title = 'Model available';
        } else {
            availEl.style.background = '#ef4444';
            availEl.title = 'Model not found on server';
        }
    })
    .catch(() => {
        availEl.style.background = '#f59e0b';
        availEl.title = 'Could not check';
    });
}

// === Help popups for model selectors ===
const toolHelpContent = {
    preexec: {
        title: '⚡ Command Extractor Model',
        html: '<div style="text-align:left;font-size:0.88rem;line-height:1.6;">' +
            '<b>What it does:</b> When you type something like "scan my network" or "check disk space", this model detects the intent and extracts the actual bash command (<code>sudo nmap 192.168.0.0/24</code>, <code>df -h</code>). The command runs automatically before Kali responds, so she can include real output in her answer.<br><br>' +
            '<b>When it triggers:</b> Every message you send is checked for command intent. Runs before the main model sees your message.<br><br>' +
            '<b>What model to use:</b> Needs to be <b>fast</b> and <b>non-thinking</b>. This is a simple extraction task — the model just needs to recognize "run nmap" → <code>sudo nmap ...</code>. Large reasoning models are overkill and add latency.<br><br>' +
            '<b>Best pick:</b> <code>dolphin-llama3:8b</code> on Host PC (~0.3s). Small, uncensored, instant. Cloud alternative: <code>deepseek-v4-flash:cloud</code>.' +
            '</div>'
    },
    tool: {
        title: '🔧 Tool Calling Model',
        html: '<div style="text-align:left;font-size:0.88rem;line-height:1.6;">' +
            '<b>What it does:</b> Enables Kali\'s [CMD] tag system. When Kali writes <code>[CMD]mkdir -p ~/folder[/CMD]</code> in her response, the command is actually executed on your system and Kali gets the real output in a follow-up turn. This gives Kali the ability to interact with your system autonomously.<br><br>' +
            '<b>When it triggers:</b> During Kali\'s response generation. The model itself decides when to use [CMD] tags based on what you asked.<br><br>' +
            '<b>What model to use:</b> Needs strong instruction-following to generate correct [CMD] tags with valid bash commands. A capable general-purpose model works best.<br><br>' +
            '<b>Best pick:</b> <code>glm-5.2:cloud</code> on Cloud VM. Reliable tag generation with good command accuracy.<br><br>' +
            '<b>⚠️ Safety:</b> Disable this toggle to prevent Kali from running any commands on your system.' +
            '</div>'
    },
    coding: {
        title: '💻 Coding',
        html: '<div style="text-align:left;font-size:0.88rem;line-height:1.6;">' +
            '<b>What it does:</b> When you ask Kali to write code, debug, or refactor, the request is routed to this specialized coding model instead of the default chat model. The result is injected back so Kali can present it naturally.<br><br>' +
            '<b>When it triggers:</b> Automatically when Kali detects coding intent — code blocks, keywords like "write code", "debug", "implement", "refactor", etc.<br><br>' +
            '<b>What model to use:</b> A model optimized for code generation. Coding-specific models produce better, more accurate code than general chat models.<br><br>' +
            '<b>Best pick:</b> <code>qwen3-coder:480b-cloud</code> on Cloud VM — 480B parameter coding specialist. For faster local: <code>qwen3-coder:30b</code> on Host (~18 GB).' +
            '</div>'
    },
    image_analysis: {
        title: '🔍 Image Analysis',
        html: '<div style="text-align:left;font-size:0.88rem;line-height:1.6;">' +
            '<b>What it does:</b> When you paste or upload an image in chat, this model analyzes it — reads text, describes content, identifies objects. The analysis is then passed to the main chat model so Kali can respond about the image.<br><br>' +
            '<b>When it triggers:</b> Automatically whenever an image is attached to a message.<br><br>' +
            '<b>What model to use:</b> <b>Must</b> be a vision-language (VL) model. If you set a text-only or coding model here, image analysis will silently fail and you\'ll get no response. Look for "vl" or "vision" in the model name.<br><br>' +
            '<b>Best pick:</b> <code>qwen3-vl:235b-cloud</code> on Cloud VM. Local alternative: <code>qwen3-vl:8b</code> on Host.<br><br>' +
            '<b>⚠️ Common mistake:</b> Setting a coding model (like qwen3-coder) here — it cannot process images and will return 0 tokens.' +
            '</div>'
    },
    telegram: {
        title: '📱 Telegram',
        html: '<div style="text-align:left;font-size:0.88rem;line-height:1.6;">' +
            '<b>What it does:</b> Routes all Telegram messages through a dedicated model instead of the default one. Useful if you want Kali to use a different personality or capability level on Telegram vs the dashboard.<br><br>' +
            '<b>When it triggers:</b> Every time Kali receives or responds to a Telegram message.<br><br>' +
            '<b>What model to use:</b> Any good conversational model. This handles general chat, so pick something with good personality and response quality.<br><br>' +
            '<b>Best pick:</b> <code>glm-5.2:cloud</code> on Cloud VM — solid conversational model. When disabled, Telegram falls back to whatever default model is set in the Models tab.' +
            '</div>'
    },
    custom_1: {
        title: '⚡ Model Type 1',
        html: '<div style="text-align:left;font-size:0.88rem;line-height:1.6;">' +
            '<b>What it does:</b> A general-purpose slot you can assign any model to. It\'s not triggered automatically — you activate it manually by telling Kali "use Model Type 1" or via CLI.<br><br>' +
            '<b>When it triggers:</b> Only when you explicitly ask for it. Never automatic.<br><br>' +
            '<b>What model to use:</b> Whatever you need for a specific task. Good for keeping a specialized model (like a pentesting or analysis model) ready without changing your defaults.<br><br>' +
            '<b>Example:</b> Set <code>xploiter/pentester:v2</code> here and say "use Model Type 1 to scan this target" when you need it.' +
            '</div>'
    },
    swarm: {
        title: '🐟 Swarm Intelligence',
        html: '<div style="text-align:left;font-size:0.88rem;line-height:1.6;">' +
            '<b>What it does:</b> Powers Kali\'s multi-agent swarm analysis system. Multiple AI "agents" each analyze a topic independently, then their results are combined for a more accurate prediction or analysis.<br><br>' +
            '<b>When it triggers:</b> Manually — tell Kali "use your prediction model" or "run a swarm analysis". Each analysis makes 6-7 model calls (one per agent).<br><br>' +
            '<b>What model to use:</b> Needs strong reasoning and analytical ability. This is where model quality matters most — each agent needs to think independently and produce unique insights.<br><br>' +
            '<b>Best pick:</b> <code>deepseek-v4-flash:cloud</code> or <code>kimi-k2.5:cloud</code> on Cloud VM. Avoid small models — they produce shallow, repetitive analysis across agents.' +
            '</div>'
    }
};

function showToolHelp(key) {
    const info = toolHelpContent[key];
    if (!info) return;
    Swal.fire({
        title: info.title,
        html: info.html,
        icon: 'info',
        confirmButtonText: 'Got it',
        width: 560,
        customClass: { popup: 'tool-help-popup' }
    });
}

// === Pre-exec model ===
function savePreexecModel() {
    const model = document.getElementById('preexecModel').value;
    const source = document.getElementById('preexecSource').value;
    const status = document.getElementById('preexecStatus');
    status.textContent = 'Saving...';
    status.style.color = '#f59e0b';

    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ action: 'save_preexec_model', model, source })
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            status.textContent = '✅ Saved';
            status.style.color = '#22c55e';
        } else {
            status.textContent = '❌ ' + (data.error || 'Failed');
            status.style.color = '#ef4444';
        }
        setTimeout(() => { status.textContent = ''; }, 3000);
    })
    .catch(() => {
        status.textContent = '❌ Network error';
        status.style.color = '#ef4444';
    });
}

// Load models into preexec dropdown when source changes
function loadPreexecModels() {
    const source = document.getElementById('preexecSource').value;
    const select = document.getElementById('preexecModel');
    const currentVal = select.value;

    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ action: 'fetch_models', server: source })
    })
    .then(r => r.json())
    .then(data => {
        if (data.success && data.models.length) {
            const models = data.models.sort((a,b) => a.name.localeCompare(b.name));
            select.innerHTML = models.map(m => {
                const sel = m.name === currentVal ? ' selected' : '';
                return `<option value="${m.name}"${sel}>${m.name}</option>`;
            }).join('');
            // Re-select current if it exists
            if (currentVal && [...select.options].some(o => o.value === currentVal)) {
                select.value = currentVal;
            }
        }
    });
}

document.getElementById('preexecSource').addEventListener('change', loadPreexecModels);
// Load on page init
document.addEventListener('DOMContentLoaded', loadPreexecModels);

// === Tool model ===
function saveToolModel() {
    const model = document.getElementById('toolModelSelect').value;
    const source = document.getElementById('toolModelSource').value;
    const enabled = document.getElementById('toolModelEnabled').checked;
    const status = document.getElementById('toolModelStatus');
    status.textContent = 'Saving...';
    status.style.color = '#f59e0b';

    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ action: 'save_tool_model', model, source, enabled })
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            status.textContent = '✅ Saved';
            status.style.color = '#22c55e';
        } else {
            status.textContent = '❌ ' + (data.error || 'Failed');
            status.style.color = '#ef4444';
        }
        setTimeout(() => { status.textContent = ''; }, 3000);
    })
    .catch(() => {
        status.textContent = '❌ Network error';
        status.style.color = '#ef4444';
    });
}

function loadToolModels() {
    const source = document.getElementById('toolModelSource').value;
    const select = document.getElementById('toolModelSelect');
    const currentVal = select.value;

    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ action: 'fetch_models', server: source })
    })
    .then(r => r.json())
    .then(data => {
        if (data.success && data.models.length) {
            const models = data.models.sort((a,b) => a.name.localeCompare(b.name));
            select.innerHTML = models.map(m => {
                const sel = m.name === currentVal ? ' selected' : '';
                return `<option value="${m.name}"${sel}>${m.name}</option>`;
            }).join('');
            if (currentVal && [...select.options].some(o => o.value === currentVal)) {
                select.value = currentVal;
            }
        }
    });
}

document.getElementById('toolModelSource').addEventListener('change', loadToolModels);
document.addEventListener('DOMContentLoaded', loadToolModels);

function saveTaskSlot(slotKey) {
    const modelEl = document.querySelector(`.task-slot-model[data-slot="${slotKey}"]`);
    const sourceEl = document.querySelector(`.task-slot-source[data-slot="${slotKey}"]`);
    const toggleEl = document.querySelector(`.task-slot-toggle[data-slot="${slotKey}"]`);

    const model = modelEl ? modelEl.value : '';
    const source = sourceEl ? sourceEl.value : 'host';
    const enabled = toggleEl ? toggleEl.checked : false;

    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ action: 'save_task_model', slot: slotKey, model, source, enabled })
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            const labels = { coding: '💻 Coding', image_analysis: '👁️ Vision', telegram: '📱 Telegram', custom_1: '⚡ Model Type 1' };
            Swal.fire({ icon: 'success', title: `${labels[slotKey] || slotKey} Saved`, text: enabled ? `${model} will handle ${slotKey.replace('_', ' ')} tasks.` : `Disabled — default model will be used.`, timer: 3000, showConfirmButton: false });
        } else {
            Swal.fire('Error', data.error || 'Failed to save', 'error');
        }
    });
}

// Wire up task slot toggles and source changes
document.querySelectorAll('.task-slot-toggle').forEach(toggle => {
    toggle.addEventListener('change', function() {
        const slot = this.dataset.slot;
        const panel = document.getElementById('task-slot-' + slot);
        const controls = panel.querySelector('.task-slot-controls');
        const slider = this.nextElementSibling;
        const dot = slider.querySelector('span');

        if (this.checked) {
            controls.style.opacity = '1';
            controls.style.pointerEvents = 'auto';
            slider.style.background = 'var(--accent)';
            dot.style.left = '22px';
            loadTaskSlotModels(slot);
        } else {
            controls.style.opacity = '0.4';
            controls.style.pointerEvents = 'none';
            slider.style.background = 'var(--border)';
            dot.style.left = '2px';
        }
    });
});

document.querySelectorAll('.task-slot-source').forEach(sel => {
    sel.addEventListener('change', function() {
        loadTaskSlotModels(this.dataset.slot);
    });
});

document.querySelectorAll('.task-slot-model').forEach(sel => {
    sel.addEventListener('change', function() {
        checkTaskSlotAvailability(this.dataset.slot);
    });
});

// Load models for enabled slots on page load
document.querySelectorAll('.task-slot-toggle:checked').forEach(toggle => {
    loadTaskSlotModels(toggle.dataset.slot);
});

// === Email tab ===
function togglePassVisibility() {
    const input = document.getElementById('emailSmtpPass');
    const btn = document.getElementById('emailPassToggle');
    if (input.type === 'password') {
        input.type = 'text';
        btn.textContent = '🔒';
    } else {
        input.type = 'password';
        btn.textContent = '👁️';
    }
}

function getEmailSettings() {
    const smtpPort = parseInt(document.getElementById('emailSmtpPort').value);
    const imapPort = parseInt(document.getElementById('emailImapPort').value);
    return {
        smtp_host: document.getElementById('emailSmtpHost').value.trim(),
        smtp_port: smtpPort,
        smtp_encryption: smtpPort === 465 ? 'ssl' : 'starttls',
        smtp_user: document.getElementById('emailSmtpUser').value.trim(),
        smtp_pass: document.getElementById('emailSmtpPass').value,
        from_name: document.getElementById('emailFromName').value.trim(),
        from_email: document.getElementById('emailFromEmail').value.trim(),
        to_email: document.getElementById('emailToEmail').value.trim(),
        imap_host: document.getElementById('emailImapHost').value.trim(),
        imap_port: imapPort,
        imap_encryption: imapPort === 993 ? 'ssl' : 'starttls',
    };
}

function saveEmailSettings() {
    const email = getEmailSettings();
    if (!email.smtp_host || !email.smtp_user || !email.smtp_pass) {
        Swal.fire('Missing Fields', 'SMTP host, username, and password are required', 'warning');
        return;
    }

    Swal.fire({title: 'Saving...', allowOutsideClick: false, didOpen: () => Swal.showLoading()});
    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ action: 'save_email', email })
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            Swal.fire({icon: 'success', title: '📧 Email Settings Saved', timer: 2000, showConfirmButton: false});
        } else {
            Swal.fire('Error', data.error || 'Failed to save', 'error');
        }
    })
    .catch(() => Swal.fire('Error', 'Network error', 'error'));
}

function testEmail() {
    const email = getEmailSettings();
    const to = email.to_email || email.smtp_user;
    const status = document.getElementById('emailStatus');
    const logEl = document.getElementById('emailLog');

    if (!email.smtp_host || !email.smtp_user || !email.smtp_pass) {
        Swal.fire('Missing Fields', 'Save email settings first', 'warning');
        return;
    }

    // Save first, then test
    status.textContent = '⏳ Saving settings & sending test email...';
    status.style.color = '#f59e0b';
    logEl.style.display = 'none';

    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ action: 'save_email', email })
    })
    .then(r => r.json())
    .then(() => {
        // Now send test
        return fetch('settings.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({ action: 'test_email', to })
        });
    })
    .then(r => r.json())
    .then(data => {
        if (data.log) {
            logEl.style.display = 'block';
            logEl.textContent = data.log.join('\n');
        }
        if (data.success) {
            status.textContent = '✅ ' + data.message;
            status.style.color = '#10b981';
        } else {
            status.textContent = '❌ ' + data.error;
            status.style.color = '#ef4444';
        }
    })
    .catch(err => {
        status.textContent = '❌ Network error: ' + err.message;
        status.style.color = '#ef4444';
    });
}

function testImap() {
    const email = getEmailSettings();
    const status = document.getElementById('emailStatus');
    const logEl = document.getElementById('emailLog');

    if (!email.imap_host || !email.smtp_user || !email.smtp_pass) {
        Swal.fire('Missing Fields', 'Save email settings first (IMAP uses same credentials as SMTP)', 'warning');
        return;
    }

    status.textContent = '⏳ Saving settings & testing IMAP...';
    status.style.color = '#f59e0b';
    logEl.style.display = 'none';

    // Save first, then test
    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ action: 'save_email', email })
    })
    .then(r => r.json())
    .then(() => {
        return fetch('settings.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({ action: 'test_imap' })
        });
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            let info = `✅ IMAP connected! ${data.folders.length} folders found, ${data.inbox_total} emails in inbox`;
            status.textContent = info;
            status.style.color = '#10b981';

            let logText = `Folders: ${data.folders.join(', ')}\n\nInbox (${data.inbox_total} total):\n`;
            if (data.inbox_preview && data.inbox_preview.length > 0) {
                data.inbox_preview.forEach(e => {
                    logText += `\n${e.unread ? '🔵' : '⚪'} ${e.from}\n   ${e.subject}\n   ${e.date}\n`;
                });
            } else {
                logText += '(empty)';
            }
            logEl.style.display = 'block';
            logEl.textContent = logText;
        } else {
            status.textContent = '❌ ' + (data.error || 'IMAP connection failed');
            status.style.color = '#ef4444';
        }
    })
    .catch(err => {
        status.textContent = '❌ Network error: ' + err.message;
        status.style.color = '#ef4444';
    });
}

// === Nervous System tab ===
const savedTriageModel = '<?= addslashes($ns_triage_model) ?>';

function populateTriageModels() {
    const source = document.getElementById('ns-triage-source').value;
    const sel = document.getElementById('ns-triage-model');
    const models = source === 'local' ? localModels : hostModels;
    const current = sel.value || savedTriageModel;

    if (!models || models.length === 0) {
        // Models not fetched yet — fetch them, then retry
        fetch('settings.php', { method:'POST', headers:{'Content-Type':'application/json'},
            body: JSON.stringify({action:'fetch_models', server: source})
        }).then(r=>r.json()).then(data => {
            if (data.success) {
                const sorted = data.models.sort((a,b) => a.name.localeCompare(b.name));
                if (source === 'local') localModels = sorted; else hostModels = sorted;
                fillTriageSelect(sel, sorted, current);
            } else {
                sel.innerHTML = '<option value="' + current + '">' + current + ' (saved — server offline)</option>';
            }
        }).catch(() => {
            sel.innerHTML = '<option value="' + current + '">' + current + ' (saved — fetch failed)</option>';
        });
        return;
    }
    fillTriageSelect(sel, models, current);
}

function fillTriageSelect(sel, models, current) {
    sel.innerHTML = models.map(m => {
        const selected = m.name === current ? ' selected' : '';
        const size = formatSize(m.size);
        const params = m.details?.parameter_size || '';
        const meta = [params, size].filter(Boolean).join(' · ');
        return '<option value="' + m.name + '"' + selected + '>' + m.name + (meta ? ' (' + meta + ')' : '') + '</option>';
    }).join('');
    // If saved model not in list, add it at top
    if (current && !models.find(m => m.name === current)) {
        sel.insertAdjacentHTML('afterbegin', '<option value="' + current + '" selected>' + current + ' (not found)</option>');
    }
}

function gatherNervousSystemSettings() {
    return {
        enabled: document.getElementById('ns-enabled').checked,
        check_interval: parseInt(document.getElementById('ns-check-interval').value) || 60,
        silence_threshold: parseInt(document.getElementById('ns-silence-threshold').value) || 240,
        silence_reminder_interval: parseInt(document.getElementById('ns-silence-reminder').value) || 480,
        open_thread_timeout: parseInt(document.getElementById('ns-thread-timeout').value) || 120,
        unack_timeout: parseInt(document.getElementById('ns-unack-timeout').value) || 60,
        triage_model: document.getElementById('ns-triage-model').value,
        triage_source: document.getElementById('ns-triage-source').value,
        delivery_method: document.getElementById('ns-delivery-method').value,
        max_triggers_per_day: parseInt(document.getElementById('ns-max-triggers').value) || 5,
        conversation_lookback: parseInt(document.getElementById('ns-lookback').value) || 20,
        enable_silence_detection: document.getElementById('ns-silence-on').checked,
        enable_thread_tracking: document.getElementById('ns-thread-on').checked,
        enable_unack_detection: document.getElementById('ns-unack-on').checked,
        enable_momentum_tracking: document.getElementById('ns-momentum-on').checked,
    };
}

function saveNervousSystem() {
    const ns = gatherNervousSystemSettings();
    Swal.fire({title: 'Saving...', allowOutsideClick: false, didOpen: () => Swal.showLoading()});
    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'save_nervous_system', nervous_system: ns})
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            Swal.fire({icon: 'success', title: '🧬 Nervous System Updated', text: 'Changes take effect on the next check cycle.', timer: 2500, showConfirmButton: false});
        } else {
            Swal.fire('Error', data.error || 'Failed to save', 'error');
        }
    })
    .catch(() => Swal.fire('Error', 'Network error', 'error'));
}

function saveNetworkMonitoring() {
    const net = {
        enabled: document.getElementById('net-mon-enabled').checked,
        only_critical: document.getElementById('net-mon-critical').checked,
        alert_to_telegram: document.getElementById('net-mon-telegram').checked,
    };
    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'save_network_monitoring', network_monitoring: net})
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            Swal.fire({icon: 'success', title: '🛡️ Network Monitoring Updated', text: net.enabled ? 'Scans enabled. Alerts will resume on next cycle.' : 'Network alerts disabled.', timer: 2500, showConfirmButton: false});
        } else {
            Swal.fire('Error', data.error || 'Failed to save', 'error');
        }
    })
    .catch(() => Swal.fire('Error', 'Network error', 'error'));
}

function loadNervousSystemStatus() {
    const panel = document.getElementById('ns-status-panel');
    const triggersList = document.getElementById('ns-triggers-list');
    populateTriageModels();

    fetch('api/nervous_system_status.php?action=status')
    .then(r => r.json())
    .then(data => {
        if (!data.success) {
            panel.innerHTML = '❌ Could not load status';
            return;
        }

        // Status panel
        const silence = data.silence_minutes ? Math.round(data.silence_minutes) : null;
        const silenceStr = silence !== null ? (silence < 60 ? silence + 'm' : Math.round(silence/60*10)/10 + 'h') : 'unknown';
        const daemonAlive = data.daemon_alive ? '🟢 Running' : '🔴 Stopped';
        const triggersToday = (data.today_triggers || []).length;
        const state = data.state || {};

        panel.innerHTML = `
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;">
                <div><span style="color:var(--text-muted);font-size:0.72rem;">DAEMON</span><br><strong>${daemonAlive}</strong></div>
                <div><span style="color:var(--text-muted);font-size:0.72rem;">MASTER SILENCE</span><br><strong>${silenceStr}</strong></div>
                <div><span style="color:var(--text-muted);font-size:0.72rem;">TRIGGERS TODAY</span><br><strong>${triggersToday}</strong></div>
                <div><span style="color:var(--text-muted);font-size:0.72rem;">LAST CHECK</span><br><strong>${state.last_check ? timeAgo(new Date(state.last_check).getTime()) : 'never'}</strong></div>
            </div>
        `;

        // Triggers list
        const triggers = data.today_triggers || [];
        if (triggers.length === 0) {
            triggersList.innerHTML = '<div style="padding:16px;text-align:center;color:var(--text-muted);">No triggers today. The nervous system is watching quietly.</div>';
        } else {
            triggersList.innerHTML = triggers.map(t => {
                const icon = t.triage_decision === 'YES' ? '✅' : '⛔';
                const delivered = t.delivered == 1 ? '📨' : '🔇';
                const typeIcons = {silence:'😶', open_thread:'🧵', unacknowledged:'📬', momentum_drop:'📉'};
                return `<div style="padding:8px 0;border-bottom:1px solid var(--border);display:flex;gap:8px;align-items:flex-start;">
                    <span style="font-size:1.1rem;">${typeIcons[t.trigger_type] || '🔔'}</span>
                    <div style="flex:1;">
                        <div style="font-size:0.82rem;color:var(--text-primary);">${icon} ${delivered} ${esc(t.trigger_reason)}</div>
                        <div style="font-size:0.7rem;color:var(--text-muted);margin-top:2px;">${t.timestamp} · ${esc(t.action_taken || 'no action')}</div>
                    </div>
                </div>`;
            }).join('');
        }
    })
    .catch(() => {
        panel.innerHTML = '❌ Could not connect to status API';
    });
}

// === Image Generation tab ===
function loadImageGenStatus() {
    const panel = document.getElementById('ig-status-panel');
    panel.innerHTML = '⏳ Checking ComfyUI...';

    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'check_comfyui'})
    })
    .then(r => r.json())
    .then(data => {
        if (data.online) {
            panel.innerHTML = `
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;">
                    <div><span style="color:var(--text-muted);font-size:0.72rem;">STATUS</span><br><strong style="color:#10b981;">🟢 Online</strong></div>
                    <div><span style="color:var(--text-muted);font-size:0.72rem;">GPU</span><br><strong>${esc(data.gpu)}</strong></div>
                    <div><span style="color:var(--text-muted);font-size:0.72rem;">VRAM TOTAL</span><br><strong>${data.vram_total_gb} GB</strong></div>
                    <div><span style="color:var(--text-muted);font-size:0.72rem;">VRAM FREE</span><br><strong>${data.vram_free_gb} GB</strong></div>
                </div>`;
            loadComfyUIModels();
        } else {
            panel.innerHTML = `<div style="color:#ef4444;">🔴 ComfyUI is offline — check that the Docker container is running on the Host PC</div>`;
        }
    })
    .catch(() => {
        panel.innerHTML = '❌ Could not connect to check ComfyUI status';
    });
}

function loadComfyUIModels() {
    const select = document.getElementById('ig-model');
    const currentVal = select.value;

    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'fetch_comfyui_models'})
    })
    .then(r => r.json())
    .then(data => {
        if (data.success && data.models.length > 0) {
            select.innerHTML = '';
            data.models.forEach(m => {
                const opt = document.createElement('option');
                opt.value = m;
                opt.textContent = m;
                if (m === currentVal) opt.selected = true;
                select.appendChild(opt);
            });
            // Show model type badge
            updateModelTypeBadge(select.value);
        }
    })
    .catch(() => {});
}

// SDXL auto-detection
const SDXL_KEYWORDS = ['xl', 'sdxl', 'juggernaut', 'realvis', 'realvisxl', 'dreamshaperxl', 'pony'];
function isSDXLModel(name) {
    const lower = (name || '').toLowerCase();
    return SDXL_KEYWORDS.some(kw => lower.includes(kw));
}

function updateModelTypeBadge(modelName) {
    let badge = document.getElementById('ig-model-type-badge');
    if (!badge) {
        badge = document.createElement('span');
        badge.id = 'ig-model-type-badge';
        badge.style.cssText = 'display:inline-block;padding:2px 8px;border-radius:4px;font-size:0.7rem;font-weight:700;margin-left:8px;vertical-align:middle;';
        const select = document.getElementById('ig-model');
        select.parentNode.insertBefore(badge, select.nextSibling);
    }
    if (isSDXLModel(modelName)) {
        badge.textContent = 'SDXL';
        badge.style.background = '#7c3aed';
        badge.style.color = '#fff';
    } else {
        badge.textContent = 'SD 1.5';
        badge.style.background = '#6b7280';
        badge.style.color = '#fff';
    }
}

function applyModelPresets(modelName) {
    if (isSDXLModel(modelName)) {
        document.getElementById('ig-width').value = 1024;
        document.getElementById('ig-height').value = 1024;
        document.getElementById('ig-steps').value = 30;
        document.getElementById('ig-cfg').value = 5.0;
        document.getElementById('ig-negative').value = '(worst quality, low quality, illustration, 3d, 2d, painting, cartoons, sketch), open mouth, watermark';
    } else {
        document.getElementById('ig-width').value = 512;
        document.getElementById('ig-height').value = 512;
        document.getElementById('ig-steps').value = 20;
        document.getElementById('ig-cfg').value = 7.0;
        document.getElementById('ig-negative').value = 'bad quality, blurry, ugly, deformed, watermark';
    }
    updateModelTypeBadge(modelName);
}

// Auto-apply presets when model changes
document.addEventListener('DOMContentLoaded', () => {
    const modelSelect = document.getElementById('ig-model');
    if (modelSelect) {
        modelSelect.addEventListener('change', (e) => {
            const newModel = e.target.value;
            const oldIsXL = isSDXLModel(modelSelect.dataset.prevModel || '');
            const newIsXL = isSDXLModel(newModel);
            // Only auto-apply if switching between model types
            if (oldIsXL !== newIsXL) {
                applyModelPresets(newModel);
            } else {
                updateModelTypeBadge(newModel);
            }
            modelSelect.dataset.prevModel = newModel;
        });
    }
});

function gatherImageGenSettings() {
    return {
        enabled: document.getElementById('ig-enabled').checked,
        host: document.getElementById('ig-host').value.trim(),
        port: parseInt(document.getElementById('ig-port').value) || 8188,
        default_model: document.getElementById('ig-model').value,
        default_width: parseInt(document.getElementById('ig-width').value) || 512,
        default_height: parseInt(document.getElementById('ig-height').value) || 512,
        default_steps: parseInt(document.getElementById('ig-steps').value) || 20,
        default_cfg: parseFloat(document.getElementById('ig-cfg').value) || 7.0,
        default_negative: document.getElementById('ig-negative').value.trim(),
        save_locally: document.getElementById('ig-save-local').checked,
        max_width: parseInt(document.getElementById('ig-max-w').value) || 1024,
        max_height: parseInt(document.getElementById('ig-max-h').value) || 1024,
    };
}

function saveImageGeneration() {
    const ig = gatherImageGenSettings();
    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'save_image_generation', image_generation: ig})
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            Swal.fire({icon: 'success', title: '🎨 Image Generation Updated', text: 'Settings saved.', timer: 2000, showConfirmButton: false});
        } else {
            Swal.fire('Error', data.error || 'Failed to save', 'error');
        }
    })
    .catch(() => Swal.fire('Error', 'Network error', 'error'));
}

function testImageGen() {
    const prompt = document.getElementById('ig-test-prompt').value.trim();
    if (!prompt) { Swal.fire('Enter a prompt', 'Type something to generate', 'warning'); return; }

    const resultDiv = document.getElementById('ig-test-result');
    const statusDiv = document.getElementById('ig-test-status');
    const imgEl = document.getElementById('ig-test-image');
    resultDiv.style.display = 'block';
    imgEl.style.display = 'none';
    statusDiv.textContent = '⏳ Sending to ComfyUI... this may take 10-30 seconds';
    statusDiv.style.color = '#f59e0b';

    const ig = gatherImageGenSettings();

    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'test_image_gen', prompt: prompt, image_generation: ig})
    })
    .then(r => r.json())
    .then(data => {
        if (!data.success) {
            statusDiv.textContent = '❌ ' + (data.error || 'Failed');
            statusDiv.style.color = '#ef4444';
            return;
        }
        // Prompt queued, now poll
        statusDiv.textContent = '⏳ Generating... prompt queued (ID: ' + (data.prompt_id || '').substring(0,8) + '...)';
        pollImageResult(data.prompt_id, statusDiv, imgEl);
    })
    .catch(e => {
        statusDiv.textContent = '❌ Error: ' + e.message;
        statusDiv.style.color = '#ef4444';
    });
}

function pollImageResult(promptId, statusDiv, imgEl) {
    let attempts = 0;
    const maxAttempts = 120;
    const interval = setInterval(() => {
        attempts++;
        if (attempts > maxAttempts) {
            clearInterval(interval);
            statusDiv.textContent = '❌ Timed out waiting for image (2 minutes)';
            statusDiv.style.color = '#ef4444';
            return;
        }

        fetch('settings.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'poll_image_gen', prompt_id: promptId})
        })
        .then(r => r.json())
        .then(data => {
            if (!data.ready) return;
            clearInterval(interval);

            if (data.image_url) {
                // Proxy the image through PHP to avoid mixed content
                imgEl.src = 'settings.php?comfyui_image=' + encodeURIComponent(data.image_url);
                imgEl.style.display = 'block';
                statusDiv.textContent = '✅ Image generated successfully!';
                statusDiv.style.color = '#10b981';
            } else {
                statusDiv.textContent = '⚠️ Generation completed but no image found';
                statusDiv.style.color = '#f59e0b';
            }
        })
        .catch(() => {});
    }, 1000);
}

// === Init ===
fetchServer('local');

// === Face ID tab ===
let _lastSavedFaceDbPath = document.getElementById('faceIdDbPath').value.trim();

function saveFaceIdSettings() {
    const newPath = document.getElementById('faceIdDbPath').value.trim();
    const pathChanged = newPath !== _lastSavedFaceDbPath;
    let migrateFaces = false;

    if (pathChanged && _lastSavedFaceDbPath) {
        migrateFaces = confirm('Face database location changed.\n\nMove existing face photos to the new location?');
    }

    Swal.fire({title:'Saving...', text:'Updating Face ID settings', allowOutsideClick:false, didOpen:()=>Swal.showLoading()});
    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({
            action: 'save_faceid',
            face_id: {
                tolerance: parseFloat(document.getElementById('faceIdTolerance').value),
                detection_model: document.getElementById('faceIdModel').value,
                enabled: document.getElementById('faceIdEnabled').checked,
                face_db_path: newPath,
                migrate_faces: migrateFaces,
            }
        })
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            _lastSavedFaceDbPath = newPath;
            let msg = 'Face ID settings saved.';
            if (data.path_changed && data.migrated > 0) {
                msg += ` Moved ${data.migrated} face(s) to new location.`;
            } else if (data.path_changed) {
                msg += ' New location set.';
            }
            Swal.fire({icon:'success', title:'👤 Face ID Saved', text: msg, timer:2500, showConfirmButton:false});
            if (data.path_changed) { loadFaceList(); loadFaceIdStats(); }
        } else {
            Swal.fire('Error', data.error || 'Failed to save', 'error');
        }
    })
    .catch(() => Swal.fire('Error', 'Network error', 'error'));
}

function loadFaceIdStats() {
    const el = document.getElementById('faceIdStats');
    el.innerHTML = '⏳ Loading stats...';
    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'faceid_stats'})
    })
    .then(r => r.json())
    .then(data => {
        if (!data.success) {
            el.innerHTML = '❌ ' + (data.error || 'Could not load stats');
            return;
        }
        el.innerHTML = `
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px;">
                <div><span style="color:var(--text-muted);font-size:0.72rem;">KNOWN PEOPLE</span><br><strong>${data.people}</strong></div>
                <div><span style="color:var(--text-muted);font-size:0.72rem;">TOTAL ENCODINGS</span><br><strong>${data.encodings}</strong></div>
                <div><span style="color:var(--text-muted);font-size:0.72rem;">LINKED TO CONTACTS</span><br><strong>${data.linked}</strong></div>
            </div>`;
    })
    .catch(() => {
        el.innerHTML = '❌ Could not connect';
    });
}

function loadFaceList() {
    const el = document.getElementById('faceList');
    el.innerHTML = '⏳ Loading...';
    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'faceid_list'})
    })
    .then(r => r.json())
    .then(data => {
        if (!data.success) {
            el.innerHTML = '❌ ' + (data.error || 'Failed');
            return;
        }
        if (!data.faces || data.faces.length === 0) {
            el.innerHTML = '<div style="padding:16px;text-align:center;color:var(--text-muted);">No faces registered yet.<br><span style="font-size:0.78rem;">Use the CLI or send a photo in chat to register faces.</span></div>';
            return;
        }
        let html = '<div style="display:flex;flex-direction:column;gap:8px;">';
        data.faces.forEach(f => {
            const added = f.first_added ? new Date(f.first_added).toLocaleDateString('en-US', {month:'short', day:'numeric', year:'numeric'}) : '—';
            const contactBadge = f.contact_id ? `<span style="background:rgba(99,102,241,0.15);color:#818cf8;padding:1px 6px;border-radius:4px;font-size:0.72rem;">Contact #${f.contact_id}</span>` : '';
            const thumbHtml = f.thumbnail
                ? `<img src="${f.thumbnail}" onclick="showFacePhoto('${escAttr(f.thumbnail)}', '${escAttr(f.name)}')" style="width:48px;height:48px;border-radius:50%;object-fit:cover;border:2px solid var(--border);flex-shrink:0;cursor:pointer;" onerror="this.style.display='none'">`
                : `<div style="width:48px;height:48px;border-radius:50%;background:var(--bg-card);border:2px solid var(--border);display:flex;align-items:center;justify-content:center;font-size:1.2rem;flex-shrink:0;">👤</div>`;
            html += `<div style="display:flex;align-items:center;gap:12px;padding:10px 14px;background:var(--bg-primary);border:1px solid var(--border);border-radius:8px;">
                ${thumbHtml}
                <div style="flex:1;min-width:0;">
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                        <strong style="font-size:0.9rem;">${escHtml(f.name)}</strong>
                        ${contactBadge}
                    </div>
                    <div style="font-size:0.75rem;color:var(--text-muted);margin-top:3px;">
                        ${f.encodings} encoding${f.encodings !== 1 ? 's' : ''} · ${f.photos} photo${f.photos !== 1 ? 's' : ''} · added ${added}
                    </div>
                </div>
                <div style="display:flex;gap:6px;flex-shrink:0;">
                    <button onclick="renameFace('${escAttr(f.name)}')" style="padding:4px 10px;border-radius:6px;border:1px solid var(--border);background:var(--bg-card);color:var(--text-primary);cursor:pointer;font-size:0.78rem;" title="Rename">✏️</button>
                    <button onclick="deleteFace('${escAttr(f.name)}')" style="padding:4px 10px;border-radius:6px;border:1px solid #ef4444;background:rgba(239,68,68,0.08);color:#ef4444;cursor:pointer;font-size:0.78rem;" title="Delete">🗑️</button>
                </div>
            </div>`;
        });
        html += '</div>';
        el.innerHTML = html;
    })
    .catch(() => {
        el.innerHTML = '❌ Could not connect';
    });
}

function escHtml(s) { const d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
function escAttr(s) { return s.replace(/\\/g, '\\\\').replace(/'/g, "\\'").replace(/"/g, '&quot;'); }

function renameFace(oldName) {
    Swal.fire({
        title: '✏️ Rename Face',
        input: 'text',
        inputLabel: `Rename "${oldName}" to:`,
        inputValue: oldName,
        showCancelButton: true,
        confirmButtonText: 'Rename',
        inputValidator: (val) => {
            if (!val || !val.trim()) return 'Name cannot be empty';
            if (val.trim() === oldName) return 'Name is the same';
        }
    }).then(result => {
        if (!result.isConfirmed) return;
        const newName = result.value.trim();
        Swal.fire({title:'Renaming...', allowOutsideClick:false, didOpen:()=>Swal.showLoading()});
        fetch('settings.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'faceid_rename', old_name: oldName, new_name: newName})
        })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                Swal.fire({icon:'success', title:'Renamed', text:`"${oldName}" → "${newName}"`, timer:2000, showConfirmButton:false});
                loadFaceList();
                loadFaceIdStats();
            } else {
                Swal.fire('Error', data.error || 'Rename failed', 'error');
            }
        })
        .catch(() => Swal.fire('Error', 'Network error', 'error'));
    });
}

function deleteFace(name) {
    Swal.fire({
        title: '🗑️ Delete Face?',
        html: `<p>Delete all encodings for <strong>${escHtml(name)}</strong>?</p><p style="color:#ef4444;font-size:0.85rem;">This cannot be undone.</p>`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Delete',
        confirmButtonColor: '#ef4444',
        cancelButtonText: 'Cancel'
    }).then(result => {
        if (!result.isConfirmed) return;
        Swal.fire({title:'Deleting...', allowOutsideClick:false, didOpen:()=>Swal.showLoading()});
        fetch('settings.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'faceid_delete', name: name})
        })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                Swal.fire({icon:'success', title:'Deleted', text:`"${name}" removed`, timer:2000, showConfirmButton:false});
                loadFaceList();
                loadFaceIdStats();
            } else {
                Swal.fire('Error', data.error || 'Delete failed', 'error');
            }
        })
        .catch(() => Swal.fire('Error', 'Network error', 'error'));
    });
}

function showFacePhoto(url, name) {
    Swal.fire({
        title: name,
        imageUrl: url,
        imageAlt: name,
        showConfirmButton: false,
        showCloseButton: true,
        background: 'var(--bg-card)',
        color: 'var(--text-primary)',
        customClass: { popup: 'face-photo-popup' }
    });
}

fetchServer('host');
// Load initial preview
updatePreview();
// Pre-load voice settings so they're correct when you open the Voice tab
loadVoiceSettings();

// === Storage tab ===
function toggleField(id) {
    const el = document.getElementById(id);
    el.type = el.type === 'password' ? 'text' : 'password';
}

function getShareSettings() {
    return {
        backup_share: {
            path: document.getElementById('backupSharePath').value.trim(),
            mount: document.getElementById('backupShareMount').value.trim() || '/mnt/backup_share',
            username: document.getElementById('backupShareUser').value.trim(),
            password: document.getElementById('backupSharePass').value,
        },
        knowledge_share: {
            path: document.getElementById('knowledgeSharePath').value.trim(),
            mount: document.getElementById('knowledgeShareMount').value.trim() || '/mnt/knowledge_share',
            username: document.getElementById('knowledgeShareUser').value.trim(),
            password: document.getElementById('knowledgeSharePass').value,
        }
    };
}

function saveShareSettings() {
    const storage = getShareSettings();
    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'save_storage', storage})
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            Swal.fire({icon:'success', title:'Saved', text:'Share settings saved', timer:1500, showConfirmButton:false});
        } else {
            Swal.fire('Error', d.error || 'Failed to save', 'error');
        }
    })
    .catch(e => Swal.fire('Error', 'Network error', 'error'));
}

function mountShare(type) {
    const statusEl = document.getElementById(type + 'ShareStatus');
    statusEl.textContent = '⏳ Mounting...';
    statusEl.style.color = '#f59e0b';

    // Save first, then mount
    const storage = getShareSettings();
    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'save_storage', storage})
    })
    .then(r => r.json())
    .then(() => {
        return fetch('settings.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'mount_share', share_type: type})
        });
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            statusEl.textContent = '✅ Mounted';
            statusEl.style.color = '#10b981';
        } else {
            statusEl.textContent = '❌ ' + (d.error || 'Mount failed');
            statusEl.style.color = '#ef4444';
        }
    })
    .catch(e => { statusEl.textContent = '❌ Error'; statusEl.style.color = '#ef4444'; });
}

function unmountShare(type) {
    const statusEl = document.getElementById(type + 'ShareStatus');
    statusEl.textContent = '⏳ Unmounting...';

    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'unmount_share', share_type: type})
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            statusEl.textContent = '⏏️ Unmounted';
            statusEl.style.color = 'var(--text-muted)';
        } else {
            statusEl.textContent = '❌ ' + (d.error || 'Unmount failed');
            statusEl.style.color = '#ef4444';
        }
    });
}

function testShare(type) {
    const statusEl = document.getElementById(type + 'ShareStatus');
    statusEl.textContent = '⏳ Testing...';
    statusEl.style.color = '#f59e0b';

    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'test_share', share_type: type})
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            statusEl.textContent = '✅ ' + d.message;
            statusEl.style.color = '#10b981';
        } else {
            statusEl.textContent = '❌ ' + (d.error || 'Test failed');
            statusEl.style.color = '#ef4444';
        }
    })
    .catch(e => { statusEl.textContent = '❌ Error'; statusEl.style.color = '#ef4444'; });
}

// === Crypto Trading ===
function toggleCryptoSecretVisibility() {
    const input = document.getElementById('cryptoApiSecret');
    const btn = document.getElementById('cryptoSecretToggle');
    if (input.type === 'password') {
        input.type = 'text';
        btn.textContent = '🙈';
    } else {
        input.type = 'password';
        btn.textContent = '👁️';
    }
}

function saveCryptoSettings() {
    const statusEl = document.getElementById('cryptoStatus');
    statusEl.textContent = '⏳ Saving...';
    statusEl.style.color = '#f59e0b';

    const crypto = {
        api_key: document.getElementById('cryptoApiKey').value.trim(),
        api_secret: document.getElementById('cryptoApiSecret').value.trim(),
        enabled: document.getElementById('cryptoEnabled').checked,
        max_trade_usdt: parseFloat(document.getElementById('cryptoMaxTrade').value) || 100,
        daily_loss_limit_usdt: parseFloat(document.getElementById('cryptoDailyLoss').value) || 500,
        notify_trades: document.getElementById('cryptoNotifyTrades').checked,
        notify_price_alerts: document.getElementById('cryptoNotifyAlerts').checked,
    };

    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'save_crypto', crypto})
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            statusEl.textContent = '✅ Saved';
            statusEl.style.color = '#10b981';
        } else {
            statusEl.textContent = '❌ ' + (d.error || 'Save failed');
            statusEl.style.color = '#ef4444';
        }
    })
    .catch(e => {
        statusEl.textContent = '❌ Network error';
        statusEl.style.color = '#ef4444';
    });
}

function saveFeatureFlag(flagKey, value) {
    const statusEl = document.getElementById('flagsSaveStatus');
    statusEl.textContent = '⏳ Saving...';
    statusEl.style.color = '#f59e0b';

    fetch('settings.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'save_feature_toggles', feature_toggles: {[flagKey]: value}})
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            const state = value ? 'ON' : 'OFF';
            statusEl.textContent = `✅ ${flagKey.replace(/_/g, ' ')} → ${state}`;
            statusEl.style.color = '#10b981';
            setTimeout(() => { statusEl.textContent = ''; }, 3000);
        } else {
            statusEl.textContent = '❌ ' + (d.error || 'Save failed');
            statusEl.style.color = '#ef4444';
        }
    })
    .catch(() => {
        statusEl.textContent = '❌ Network error';
        statusEl.style.color = '#ef4444';
    });
}

function testCryptoConnection() {
    const statusEl = document.getElementById('cryptoStatus');
    statusEl.textContent = '⏳ Testing connection...';
    statusEl.style.color = '#f59e0b';

    // Save first, then test
    saveCryptoSettings();
    setTimeout(() => {
        fetch('settings.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'test_crypto'})
        })
        .then(r => r.json())
        .then(d => {
            if (d.success) {
                statusEl.textContent = '✅ ' + d.message;
                statusEl.style.color = '#10b981';
            } else {
                statusEl.textContent = '❌ ' + (d.error || 'Connection failed');
                statusEl.style.color = '#ef4444';
            }
        })
        .catch(e => {
            statusEl.textContent = '❌ Network error';
            statusEl.style.color = '#ef4444';
        });
    }, 500);
}

// === Evolution Tab ===

function loadEvolutionTab() {
    loadEvolutionStatus();
    loadPromotedItems();
    loadProposals();
    loadEvolutionLog();
    loadEvolutionConfig();
}

function loadEvolutionStatus() {
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'get_evolution_status'})
    }).then(r=>r.json()).then(d => {
        if (!d.success) { document.getElementById('evoStatusContent').textContent = 'Failed to load'; return; }
        const s = d.status || {};
        document.getElementById('evoStatusContent').innerHTML = `
            <div style="display:grid; grid-template-columns:repeat(4,1fr); gap:10px;">
                <div style="text-align:center; padding:10px; background:var(--bg-primary); border-radius:8px;">
                    <div style="font-size:1.4rem; font-weight:bold; color:var(--purple);">${s.promoted_count || 0}</div>
                    <div style="font-size:0.78rem;">Promoted</div>
                </div>
                <div style="text-align:center; padding:10px; background:var(--bg-primary); border-radius:8px;">
                    <div style="font-size:1.4rem; font-weight:bold; color:var(--gold);">${s.active_proposals || 0}</div>
                    <div style="font-size:0.78rem;">Proposals</div>
                </div>
                <div style="text-align:center; padding:10px; background:var(--bg-primary); border-radius:8px;">
                    <div style="font-size:0.82rem; color:var(--text-muted);">${s.last_promotion_time ? new Date(s.last_promotion_time).toLocaleString() : 'Never'}</div>
                    <div style="font-size:0.78rem;">Last Promotion</div>
                </div>
                <div style="text-align:center; padding:10px; background:var(--bg-primary); border-radius:8px;">
                    <div style="font-size:0.82rem; color:${s.feature_enabled ? '#10b981' : '#ef4444'};">${s.feature_enabled ? '✅ Enabled' : '❌ Disabled'}</div>
                    <div style="font-size:0.78rem;">Feature Status</div>
                </div>
            </div>`;
    }).catch(() => { document.getElementById('evoStatusContent').textContent = 'Error loading status'; });
}

function loadPromotedItems() {
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'get_evolution_status'})
    }).then(r=>r.json()).then(d => {
        const items = d.promoted || [];
        document.getElementById('evoPromotedCount').textContent = `(${items.length})`;
        if (!items.length) { document.getElementById('evoPromotedList').innerHTML = '<div style="color:var(--text-muted); padding:8px;">No promoted items yet. Run a promotion cycle or wait for the daemon.</div>'; return; }

        let html = '<table style="width:100%; border-collapse:collapse;">';
        html += '<tr style="border-bottom:1px solid var(--border); font-size:0.78rem; color:var(--text-muted);"><th style="text-align:left; padding:4px 8px;">Lesson</th><th style="width:60px;">Score</th><th style="width:100px;">Source</th><th style="width:60px;">Pinned</th><th style="width:100px;">Actions</th></tr>';
        items.forEach(item => {
            const pinBtn = item.master_pinned
                ? `<button onclick="evoUnpin(${item.id})" style="font-size:0.75rem; padding:2px 6px; border-radius:4px; border:1px solid var(--border); background:var(--gold); color:#000; cursor:pointer;">📌</button>`
                : `<button onclick="evoPin(${item.id})" style="font-size:0.75rem; padding:2px 6px; border-radius:4px; border:1px solid var(--border); background:var(--bg-primary); color:var(--text-primary); cursor:pointer;">Pin</button>`;
            html += `<tr style="border-bottom:1px solid var(--border);">
                <td style="padding:6px 8px; font-size:0.82rem;">${item.content}</td>
                <td style="text-align:center; font-weight:bold; color:var(--purple);">${item.confidence.toFixed(2)}</td>
                <td style="font-size:0.75rem; color:var(--text-muted);">${item.source_table.replace('kali_','')}</td>
                <td style="text-align:center;">${pinBtn}</td>
                <td style="text-align:center;"><button onclick="evoRemove(${item.id})" style="font-size:0.75rem; padding:2px 6px; border-radius:4px; border:1px solid #ef4444; background:transparent; color:#ef4444; cursor:pointer;">Remove</button></td>
            </tr>`;
        });
        html += '</table>';
        document.getElementById('evoPromotedList').innerHTML = html;
    }).catch(() => { document.getElementById('evoPromotedList').textContent = 'Error loading'; });
}

function loadProposals() {
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'get_evolution_status'})
    }).then(r=>r.json()).then(d => {
        const props = d.proposals || [];
        document.getElementById('evoProposalCount').textContent = `(${props.length})`;
        if (!props.length) { document.getElementById('evoProposalList').innerHTML = '<div style="color:var(--text-muted); padding:8px;">No active proposals.</div>'; return; }

        let html = '';
        props.forEach(p => {
            const statusColor = p.status === 'proposed' ? 'var(--gold)' : p.status === 'approved' ? '#10b981' : 'var(--purple)';
            const actions = p.status === 'proposed'
                ? `<button onclick="evoApprove(${p.id})" style="font-size:0.75rem; padding:3px 8px; border-radius:4px; border:none; background:#10b981; color:#fff; cursor:pointer; margin-right:4px;">Approve</button><button onclick="evoReject(${p.id})" style="font-size:0.75rem; padding:3px 8px; border-radius:4px; border:1px solid #ef4444; background:transparent; color:#ef4444; cursor:pointer;">Reject</button>`
                : `<span style="font-size:0.75rem; color:var(--text-muted);">${p.status}</span>`;
            html += `<div style="padding:10px; margin-bottom:8px; background:var(--bg-primary); border-radius:8px; border-left:3px solid ${statusColor};">
                <div style="font-weight:bold; font-size:0.85rem;">${p.gap_description}</div>
                <div style="font-size:0.78rem; color:var(--text-muted); margin-top:4px;">Effort: ${p.estimated_effort || '?'} · Domain: ${p.source_domain || '?'} · ${actions}</div>
            </div>`;
        });
        document.getElementById('evoProposalList').innerHTML = html;
    }).catch(() => { document.getElementById('evoProposalList').textContent = 'Error loading'; });
}

function loadEvolutionLog() {
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'get_evolution_status'})
    }).then(r=>r.json()).then(d => {
        const logs = d.log || [];
        if (!logs.length) { document.getElementById('evoLogList').innerHTML = '<div style="color:var(--text-muted);">No events yet.</div>'; return; }
        let html = '';
        logs.slice(0, 20).forEach(l => {
            const ts = l.created_at ? new Date(l.created_at).toLocaleString() : '';
            const color = l.event_type === 'promotion' ? '#10b981' : l.event_type === 'demotion' ? '#ef4444' : l.event_type === 'decay' ? 'var(--gold)' : 'var(--text-muted)';
            html += `<div style="padding:3px 0; border-bottom:1px solid var(--border);">
                <span style="color:${color}; font-weight:bold;">${l.event_type}</span>
                <span style="color:var(--text-muted);"> ${l.item_summary || ''}</span>
                <span style="float:right; font-size:0.75rem; color:var(--text-muted);">${ts}</span>
            </div>`;
        });
        document.getElementById('evoLogList').innerHTML = html;
    }).catch(() => { document.getElementById('evoLogList').textContent = 'Error loading'; });
}

function loadEvolutionConfig() {
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'get_evolution_status'})
    }).then(r=>r.json()).then(d => {
        const c = d.config || {};
        document.getElementById('evo-promotion-threshold').value = c.promotion_threshold || 0.8;
        document.getElementById('evo-demotion-threshold').value = c.demotion_threshold || 0.6;
        document.getElementById('evo-max-promoted').value = c.max_promoted_items || 20;
        document.getElementById('evo-decay-days').value = c.decay_period_days || 14;
        document.getElementById('evo-max-proposals').value = c.max_active_proposals || 3;
        document.getElementById('evo-min-messages').value = c.conversation_min_messages || 3;
    }).catch(() => {});
}

function saveEvolutionConfig() {
    const config = {
        promotion_threshold: parseFloat(document.getElementById('evo-promotion-threshold').value),
        demotion_threshold: parseFloat(document.getElementById('evo-demotion-threshold').value),
        max_promoted_items: parseInt(document.getElementById('evo-max-promoted').value),
        decay_period_days: parseInt(document.getElementById('evo-decay-days').value),
        max_active_proposals: parseInt(document.getElementById('evo-max-proposals').value),
        conversation_min_messages: parseInt(document.getElementById('evo-min-messages').value),
    };
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'save_evolution', evolution: config})
    }).then(r=>r.json()).then(d => {
        const el = document.getElementById('evoConfigStatus');
        el.textContent = d.success ? '✅ Config saved' : '❌ ' + (d.error || 'Failed');
        el.style.color = d.success ? '#10b981' : '#ef4444';
        setTimeout(() => el.textContent = '', 3000);
    });
}

function runPromotionCycle() {
    const el = document.getElementById('evoConfigStatus');
    el.textContent = '⏳ Running promotion cycle...';
    el.style.color = 'var(--text-muted)';
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'run_evolution_cycle'})
    }).then(r=>r.json()).then(d => {
        if (d.success) {
            const r = d.result || {};
            el.textContent = `✅ +${r.promoted || 0} promoted, -${r.demoted || 0} demoted, ${r.decayed || 0} decayed`;
            el.style.color = '#10b981';
            loadEvolutionTab();
        } else {
            el.textContent = '❌ ' + (d.error || 'Failed');
            el.style.color = '#ef4444';
        }
    }).catch(() => { el.textContent = '❌ Network error'; el.style.color = '#ef4444'; });
}

function evoPin(id) {
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'evolution_pin_item', item_id: id})
    }).then(r=>r.json()).then(() => loadPromotedItems());
}

function evoUnpin(id) {
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'evolution_unpin_item', item_id: id})
    }).then(r=>r.json()).then(() => loadPromotedItems());
}

// === Wave 1.4 — Self-modification scope ===
function saveSelfModScope(scope) {
    const status = document.getElementById('smScopeStatus');
    if (status) {
        status.innerHTML = '⏳ Saving scope: <strong>' + scope + '</strong>...';
    }
    fetch('settings.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'set_self_mod_scope', scope: scope }),
    }).then(r => r.json()).then(d => {
        if (status) {
            if (d.success) {
                status.innerHTML = '✅ Scope set to <strong>' + d.scope + '</strong>';
                status.style.color = '#10b981';
                // Update visual selection
                document.querySelectorAll('input[name="smscope"]').forEach(r => {
                    const lbl = r.closest('label');
                    if (!lbl) return;
                    const isActive = r.value === d.scope;
                    lbl.style.borderColor = isActive
                        ? (d.scope === 'narrow' ? '#22d3ee' : (d.scope === 'medium' ? '#fbbf24' : '#f87171'))
                        : 'var(--border)';
                    lbl.style.background = isActive
                        ? (d.scope === 'narrow' ? 'rgba(34,211,238,0.06)'
                          : (d.scope === 'medium' ? 'rgba(251,191,36,0.06)' : 'rgba(248,113,113,0.06)'))
                        : 'var(--bg-primary)';
                });
            } else {
                status.innerHTML = '❌ ' + (d.error || 'failed to save');
                status.style.color = '#ef4444';
            }
        }
    }).catch(e => {
        if (status) {
            status.innerHTML = '❌ Network error';
            status.style.color = '#ef4444';
        }
    });
}

function loadSelfModRecent() {
    const box = document.getElementById('smScopeRecent');
    if (!box) return;
    box.style.display = 'block';
    box.innerHTML = '⏳ Loading...';
    fetch('settings.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'self_mod_recent', limit: 30 }),
    }).then(r => r.json()).then(d => {
        if (!d.success) {
            box.textContent = '❌ ' + (d.error || 'failed');
            return;
        }
        const rows = d.changes || [];
        if (!rows.length) {
            box.innerHTML = '<em style="color:var(--text-muted);">No self-modification attempts logged yet.</em>';
            return;
        }
        const html = rows.map(r => {
            const ok = r.allowed ? '✅' : '🚫';
            const summary = r.summary || r.blocked_reason || '';
            const path = (r.target_path || '').split('/').slice(-3).join('/');
            return `<div style="padding:5px 0;border-bottom:1px solid var(--border);">
                ${ok} <span style="color:var(--text-muted);">[${r.scope_at_time||'?'}]</span>
                <strong>${r.actor || '?'}</strong>
                <span style="color:var(--text-muted);">${r.change_type || ''}</span>
                <code style="font-size:0.72rem;">${path}</code>
                <div style="font-size:0.74rem;color:var(--text-muted);margin-top:2px;">${summary.replace(/</g,'&lt;')}</div>
                <div style="font-size:0.7rem;color:var(--text-muted);">${r.created_at || ''}</div>
            </div>`;
        }).join('');
        box.innerHTML = html;
    }).catch(e => {
        box.textContent = '❌ Network error';
    });
}

function evoRemove(id) {
    if (!confirm('Remove this promoted item? It will be blocked from re-promotion.')) return;
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'evolution_remove_item', item_id: id})
    }).then(r=>r.json()).then(() => { loadPromotedItems(); loadEvolutionStatus(); });
}

function evoApprove(id) {
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'evolution_approve_proposal', proposal_id: id})
    }).then(r=>r.json()).then(() => loadProposals());
}

function evoReject(id) {
    const reason = prompt('Rejection reason (optional):');
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'evolution_reject_proposal', proposal_id: id, reason: reason || ''})
    }).then(r=>r.json()).then(() => loadProposals());
}

// === Security Tab ===
function loadSecurityStatus() {
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'security_get_status'})
    }).then(r=>r.json()).then(data => {
        if (!data.success) return;

        // Firewall status
        const fwActive = data.firewall.active;
        document.getElementById('secUfwEnabled').checked = fwActive;
        document.getElementById('secFirewallStatus').textContent = fwActive ? '✅ Active' : '❌ Inactive';
        document.getElementById('secFirewallStatus').style.color = fwActive ? '#10b981' : '#ef4444';
        document.getElementById('secStatFirewall').style.borderColor = fwActive ? '#10b98140' : '#ef444440';

        // Render firewall rules
        const rulesEl = document.getElementById('secFirewallRules');
        if (data.firewall.rules.length > 0) {
            let rulesHtml = '<table style="width:100%;border-collapse:collapse;">';
            rulesHtml += '<tr style="color:var(--text-muted);font-size:0.72rem;border-bottom:1px solid var(--border);"><th style="text-align:left;padding:4px 6px;">To</th><th style="text-align:left;padding:4px 6px;">Action</th><th style="text-align:left;padding:4px 6px;">From</th><th style="padding:4px 6px;"></th></tr>';
            data.firewall.rules.forEach((rule, i) => {
                const ruleNum = i + 1;
                rulesHtml += `<tr style="border-bottom:1px solid var(--border)22;">
                    <td style="padding:4px 6px;">${escHtml(rule)}</td>
                    <td style="padding:4px 6px;"></td><td style="padding:4px 6px;"></td>
                    <td style="padding:4px 6px;"><button class="btn btn-sm" style="font-size:0.7rem;padding:2px 6px;background:#ef444420;color:#ef4444;border:1px solid #ef444440;" onclick="deleteFirewallRule(${ruleNum})">✕</button></td>
                </tr>`;
            });
            rulesHtml += '</table>';
            rulesEl.innerHTML = rulesHtml;
        } else {
            rulesEl.innerHTML = '<span style="color:var(--text-muted);">No rules configured</span>';
        }

        // SSH status
        const ssh = data.ssh;
        const sshHardened = (ssh.permitrootlogin === 'no' && ssh.passwordauthentication === 'no');
        document.getElementById('secSSHStatus').textContent = sshHardened ? '✅ Hardened' : '⚠️ Weak';
        document.getElementById('secSSHStatus').style.color = sshHardened ? '#10b981' : '#f59e0b';
        document.getElementById('secStatSSH').style.borderColor = sshHardened ? '#10b98140' : '#f59e0b40';

        document.getElementById('secSSHRoot').checked = (ssh.permitrootlogin === 'yes');
        document.getElementById('secSSHPassword').checked = (ssh.passwordauthentication === 'yes');
        document.getElementById('secSSHPubkey').checked = (ssh.pubkeyauthentication !== 'no');
        document.getElementById('secSSHX11').checked = (ssh.x11forwarding === 'yes');
        document.getElementById('secSSHMaxAuth').value = parseInt(ssh.maxauthtries) || 3;
        document.getElementById('secSSHMaxSessions').value = parseInt(ssh.maxsessions) || 3;

        // Listening ports
        const portsBody = document.getElementById('secPortsBody');
        const portDetail = document.getElementById('secPortDetail');
        portDetail.style.display = 'none';
        window._secPorts = data.listening; // store for click handler

        // Get allowed ports from firewall rules for cross-reference
        const allowedPorts = new Set();
        data.firewall.rules.forEach(r => {
            const pm = r.match(/^(\d+)\/(tcp|udp)/);
            if (pm) allowedPorts.add(parseInt(pm[1]));
        });

        if (data.listening.length > 0) {
            portsBody.innerHTML = data.listening.map((p, idx) => {
                const exposed = (p.address === '0.0.0.0' || p.address === '*' || p.address === '::');
                const fwAllowed = allowedPorts.has(p.port);
                let fwBadge = '';
                if (exposed && fwAllowed) {
                    fwBadge = '<span style="color:#f59e0b;font-weight:600;">⚡ Allowed</span>';
                } else if (exposed && !fwAllowed && fwActive) {
                    fwBadge = '<span style="color:#10b981;">🛡️ Blocked</span>';
                } else if (exposed && !fwActive) {
                    fwBadge = '<span style="color:#ef4444;font-weight:600;">🚨 No firewall!</span>';
                } else {
                    fwBadge = '<span style="color:var(--text-muted);">—</span>';
                }
                return `<tr style="border-bottom:1px solid var(--border)22;cursor:pointer;" onclick="showPortDetail(${idx})" title="Click to investigate">
                    <td style="padding:6px 10px;font-weight:600;">${p.port}</td>
                    <td style="padding:6px 10px;font-family:monospace;">${escHtml(p.address)}</td>
                    <td style="padding:6px 10px;">${escHtml(p.process)}</td>
                    <td style="padding:6px 10px;font-family:monospace;color:var(--text-muted);">${p.pid || '—'}</td>
                    <td style="padding:6px 10px;">${exposed
                        ? '<span style="color:#ef4444;font-weight:600;">⚠️ Network</span>'
                        : '<span style="color:#10b981;">🔒 Local</span>'}</td>
                    <td style="padding:6px 10px;">${fwBadge}</td>
                </tr>`;
            }).join('');
        } else {
            portsBody.innerHTML = '<tr><td colspan="6" style="padding:10px;color:var(--text-muted);">No listening ports found</td></tr>';
        }

        // Fail2Ban
        const f2bEl = document.getElementById('secFail2banContent');
        if (data.fail2ban.installed) {
            document.getElementById('secFail2banStatus').textContent = '✅ Active';
            document.getElementById('secFail2banStatus').style.color = '#10b981';
            document.getElementById('secStatFail2ban').style.borderColor = '#10b98140';
            f2bEl.innerHTML = `<p style="color:#10b981;font-size:0.85rem;margin:0 0 8px;">✅ Installed and running</p>
                <p style="font-size:0.82rem;color:var(--text-muted);margin:0;">Active jails: <strong>${data.fail2ban.jails.length > 0 ? data.fail2ban.jails.join(', ') : 'none'}</strong></p>`;
        } else {
            document.getElementById('secFail2banStatus').textContent = '❌ Not installed';
            document.getElementById('secFail2banStatus').style.color = '#ef4444';
            document.getElementById('secStatFail2ban').style.borderColor = '#ef444440';
            f2bEl.innerHTML = `<p style="color:#f59e0b;font-size:0.85rem;margin:0 0 12px;">⚠️ Not installed — brute force attacks won't be auto-blocked</p>
                <button class="btn btn-purple btn-sm" onclick="installFail2ban()">🚫 Install Fail2Ban</button>`;
        }

        // Updates
        const updEl = document.getElementById('secUpdatesContent');
        const updCount = data.updates_pending;
        if (updCount > 0) {
            document.getElementById('secUpdatesStatus').textContent = `⚠️ ${updCount} pending`;
            document.getElementById('secUpdatesStatus').style.color = '#f59e0b';
            document.getElementById('secStatUpdates').style.borderColor = '#f59e0b40';
            updEl.innerHTML = `<p style="color:#f59e0b;font-size:0.85rem;margin:0 0 12px;">⚠️ ${updCount} security updates available</p>
                <button class="btn btn-purple btn-sm" id="secRunUpdatesBtn" onclick="runSecurityUpdates()">📦 Install Updates</button>
                <div id="secUpdateOutput" style="display:none;margin-top:10px;font-family:monospace;font-size:0.75rem;max-height:200px;overflow-y:auto;background:var(--bg-darker,#0a0a0f);padding:8px;border-radius:6px;border:1px solid var(--border);"></div>`;
        } else {
            document.getElementById('secUpdatesStatus').textContent = '✅ Up to date';
            document.getElementById('secUpdatesStatus').style.color = '#10b981';
            document.getElementById('secStatUpdates').style.borderColor = '#10b98140';
            updEl.innerHTML = '<p style="color:#10b981;font-size:0.85rem;margin:0;">✅ All packages are up to date</p>';
        }
    }).catch(err => {
        console.error('Security status error:', err);
    });
}

function escHtml(str) {
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}

function showPortDetail(idx) {
    const p = window._secPorts[idx];
    if (!p) return;
    const detail = document.getElementById('secPortDetail');
    const exposed = (p.address === '0.0.0.0' || p.address === '*' || p.address === '::');

    let html = `<div style="margin-bottom:6px;font-size:0.9rem;font-weight:700;color:var(--purple);font-family:inherit;">🔍 Port ${p.port} — ${escHtml(p.process)}</div>`;
    html += `<div><span style="color:var(--text-muted);">PID:</span> ${p.pid || 'unknown'}</div>`;
    html += `<div><span style="color:var(--text-muted);">Bind Address:</span> ${escHtml(p.address)} ${exposed ? '<span style="color:#ef4444;"> ← exposed to network</span>' : '<span style="color:#10b981;"> ← local only</span>'}</div>`;
    html += `<div><span style="color:var(--text-muted);">Executable:</span> ${escHtml(p.exe || 'unknown')}</div>`;
    html += `<div><span style="color:var(--text-muted);">Command:</span> ${escHtml(p.cmdline || 'unknown')}</div>`;
    html += `<div><span style="color:var(--text-muted);">Working Dir:</span> ${escHtml(p.cwd || 'unknown')}</div>`;

    if (exposed) {
        html += `<div style="margin-top:10px;padding:8px 12px;background:#ef444415;border:1px solid #ef444430;border-radius:6px;color:#ef4444;font-family:inherit;font-size:0.82rem;">
            ⚠️ This port is bound to <strong>${escHtml(p.address)}</strong> — it accepts connections from any network interface.
            ${p.process ? `The process <strong>${escHtml(p.process)}</strong> should be reconfigured to bind to <strong>127.0.0.1</strong> if it doesn't need external access.` : ''}
        </div>`;
    }

    detail.innerHTML = html;
    detail.style.display = 'block';
    detail.scrollIntoView({behavior: 'smooth', block: 'nearest'});
}

// === Lockdown Mode ===
const LOCKDOWN_COLORS = {NORMAL:'#10b981', VIGILANT:'#f59e0b', RESTRICTED:'#f97316', BLACKOUT:'#ef4444'};
const LOCKDOWN_ICONS  = {NORMAL:'🟢', VIGILANT:'🟡', RESTRICTED:'🟠', BLACKOUT:'🔴'};
const LOCKDOWN_DESCS  = {
    NORMAL:'Full autonomy. All systems nominal.',
    VIGILANT:'Heightened awareness. Security alerts active.',
    RESTRICTED:'Reduced autonomy. Plan approval required.',
    BLACKOUT:'Autonomy suspended. No proactive actions.'
};

function loadLockdownStatus() {
    fetch('api/lockdown.php?action=status')
    .then(r => r.json())
    .then(d => {
        if (!d.success) return;
        updateLockdownUI(d.mode, d.color, d.since, d.desc, d.policy);
    }).catch(() => {});

    // Load history
    fetch('api/lockdown.php?action=history')
    .then(r => r.json())
    .then(d => {
        if (!d.success) return;
        const el = document.getElementById('secLockdownHistory');
        if (d.history && d.history.length > 0) {
            el.innerHTML = d.history.slice(0, 20).map(h => {
                const ts = h.timestamp || h.since || '';
                const from = h.from || '?';
                const to = h.to || h.mode || '?';
                const icon = LOCKDOWN_ICONS[to] || '⚪';
                return `<div style="padding:3px 0;border-bottom:1px solid var(--border)22;">${icon} <span style="color:var(--text-muted);">${escHtml(ts)}</span> — ${escHtml(from)} → <strong>${escHtml(to)}</strong></div>`;
            }).join('');
        } else {
            el.innerHTML = '<span style="color:var(--text-muted);">No transitions recorded</span>';
        }
    }).catch(() => {});
}

function updateLockdownUI(mode, color, since, desc, policy) {
    const hex = LOCKDOWN_COLORS[mode] || color || '#10b981';
    const icon = LOCKDOWN_ICONS[mode] || '🟢';

    document.getElementById('secLockdownIcon').textContent = icon;
    const modeEl = document.getElementById('secLockdownMode');
    modeEl.textContent = mode;
    modeEl.style.color = hex;

    const sinceEl = document.getElementById('secLockdownSince');
    sinceEl.textContent = since ? 'Since: ' + since : '';

    document.getElementById('secLockdownDesc').textContent = desc || LOCKDOWN_DESCS[mode] || '';

    // Highlight active mode button
    document.querySelectorAll('.sec-mode-btn').forEach(btn => {
        btn.classList.toggle('active-mode', btn.dataset.mode === mode);
    });

    // Show policy overrides
    const policyEl = document.getElementById('secLockdownPolicy');
    const policyList = document.getElementById('secPolicyList');
    if (policy && Object.keys(policy).length > 0) {
        policyEl.style.display = 'block';
        policyList.innerHTML = Object.entries(policy).map(([k, v]) => {
            const label = k.replace(/_/g, ' ');
            const val = typeof v === 'boolean' ? (v ? 'ON' : 'OFF') : v;
            return `<span class="sec-policy-tag">${escHtml(label)}: ${escHtml(val)}</span>`;
        }).join('');
    } else {
        policyEl.style.display = 'none';
    }
}

function setLockdownMode(mode) {
    if (mode === 'BLACKOUT' && !confirm('⚠️ Engage BLACKOUT? This will suspend Kali\'s autonomy completely.')) return;
    if (mode === 'RESTRICTED' && !confirm('Engage RESTRICTED mode? Kali will need approval for all plans.')) return;

    fetch('api/lockdown.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: mode})
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            updateLockdownUI(d.mode, d.color, d.since, d.desc, d.policy);
            Swal.fire({
                icon: 'success',
                title: (LOCKDOWN_ICONS[d.mode] || '') + ' ' + d.mode,
                text: d.desc || LOCKDOWN_DESCS[d.mode] || '',
                timer: 2000,
                showConfirmButton: false
            });
            loadLockdownStatus(); // refresh history
        } else {
            Swal.fire('Error', d.error || 'Failed to change mode', 'error');
        }
    })
    .catch(() => Swal.fire('Error', 'Could not reach lockdown API', 'error'));
}

function toggleFirewall(enable) {
    const action = enable ? 'enable' : 'disable';
    if (!enable && !confirm('⚠️ Disabling the firewall will expose ALL ports to the network. Continue?')) {
        document.getElementById('secUfwEnabled').checked = true;
        return;
    }
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'security_ufw_toggle', enable: enable})
    }).then(r=>r.json()).then(data => {
        if (data.success) {
            Swal.fire({icon:'success', title: enable ? 'Firewall Enabled' : 'Firewall Disabled', timer:1500, showConfirmButton:false});
            loadSecurityStatus();
        }
    });
}

function addFirewallRule() {
    const port = parseInt(document.getElementById('secRulePort').value);
    const proto = document.getElementById('secRuleProto').value;
    const rule_action = document.getElementById('secRuleAction').value;
    const from_ip = document.getElementById('secRuleFromIP').value.trim();

    if (!port || port < 1 || port > 65535) {
        Swal.fire('Invalid Port', 'Enter a port between 1 and 65535', 'warning');
        return;
    }

    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'security_ufw_add_rule', port, proto, rule_action, from_ip})
    }).then(r=>r.json()).then(data => {
        if (data.success) {
            Swal.fire({icon:'success', title:'Rule Added', text: data.message, timer:2000, showConfirmButton:false});
            document.getElementById('secRulePort').value = '';
            document.getElementById('secRuleFromIP').value = '';
            loadSecurityStatus();
        } else {
            Swal.fire('Error', data.error, 'error');
        }
    });
}

function deleteFirewallRule(ruleNum) {
    if (!confirm('Delete this firewall rule?')) return;
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'security_ufw_delete_rule', rule_num: ruleNum})
    }).then(r=>r.json()).then(data => {
        if (data.success) {
            Swal.fire({icon:'success', title:'Rule Deleted', timer:1500, showConfirmButton:false});
            loadSecurityStatus();
        }
    });
}

function saveSSHConfig() {
    const ssh = {
        permit_root: document.getElementById('secSSHRoot').checked,
        password_auth: document.getElementById('secSSHPassword').checked,
        pubkey_auth: document.getElementById('secSSHPubkey').checked,
        x11_forwarding: document.getElementById('secSSHX11').checked,
        max_auth_tries: parseInt(document.getElementById('secSSHMaxAuth').value) || 3,
        max_sessions: parseInt(document.getElementById('secSSHMaxSessions').value) || 3
    };

    if (!ssh.pubkey_auth && !ssh.password_auth) {
        Swal.fire('Warning', 'You must enable at least one auth method (password or pubkey) or you will be locked out!', 'error');
        return;
    }

    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'security_ssh_save', ssh})
    }).then(r=>r.json()).then(data => {
        if (data.success) {
            Swal.fire({icon:'success', title:'SSH Config Saved', text:'Service restarted', timer:2000, showConfirmButton:false});
            loadSecurityStatus();
        } else {
            Swal.fire('Error', data.error || 'Failed to save', 'error');
        }
    });
}

function installFail2ban() {
    const el = document.getElementById('secFail2banContent');
    el.innerHTML = '<p style="color:var(--purple);font-size:0.85rem;">⏳ Installing Fail2Ban... this may take a moment</p>';
    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'security_install_fail2ban'})
    }).then(r=>r.json()).then(data => {
        if (data.success) {
            Swal.fire({icon:'success', title:'Fail2Ban Installed', text:'SSH jail configured (3 attempts, 1hr ban)', timer:3000, showConfirmButton:false});
            loadSecurityStatus();
        }
    });
}

function runSecurityUpdates() {
    const btn = document.getElementById('secRunUpdatesBtn');
    const output = document.getElementById('secUpdateOutput');
    btn.disabled = true;
    btn.textContent = '⏳ Updating...';
    output.style.display = 'block';
    output.textContent = 'Running apt update && apt upgrade -y ...\n';

    fetch('settings.php', {method:'POST', headers:{'Content-Type':'application/json'},
        body: JSON.stringify({action:'security_run_updates'})
    }).then(r=>r.json()).then(data => {
        btn.disabled = false;
        btn.textContent = '📦 Install Updates';
        if (data.success) {
            output.textContent = data.output || 'Done.';
            Swal.fire({icon:'success', title:'Updates Complete', timer:2000, showConfirmButton:false});
            loadSecurityStatus();
        }
    }).catch(() => {
        btn.disabled = false;
        btn.textContent = '📦 Install Updates';
        output.textContent = 'Error running updates.';
    });
}
// === User Management ===
function loadUserStats() {
    fetch('api/users.php?action=stats').then(r=>r.json()).then(d => {
        if (!d.stats) return;
        const s = d.stats;
        document.getElementById('uStatTotal').textContent = s.total;
        document.getElementById('uStatActive').textContent = s.active;
        document.getElementById('uStatLocked').textContent = s.locked;
        document.getElementById('uStatLogins').textContent = s.logins_24h;
        document.getElementById('uStatFailed').textContent = s.failed_24h;
    }).catch(()=>{});
}

function loadUsers() {
    fetch('api/users.php?action=list').then(r=>r.json()).then(d => {
        const el = document.getElementById('usersList');
        if (!el || !d.users) return;
        const me = d.current_user_id;
        if (d.users.length === 0) { el.innerHTML = '<p style="color:var(--text-muted);">No users.</p>'; return; }
        el.innerHTML = d.users.map(u => {
            const isMe = u.id === me;
            const locked = u.failed_attempts >= 5;
            const inactive = !u.is_active;
            const statusBadge = locked ? '<span class="badge badge-red" style="font-size:0.68rem;">LOCKED</span>' :
                                inactive ? '<span class="badge" style="font-size:0.68rem;background:rgba(255,255,255,0.05);color:var(--text-muted);">INACTIVE</span>' :
                                '<span class="badge badge-green" style="font-size:0.68rem;">ACTIVE</span>';
            const lastLogin = u.last_login ? new Date(u.last_login + 'Z').toLocaleString() : '<span style="color:var(--text-muted);">Never</span>';
            const youBadge = isMe ? ' <span style="font-size:0.65rem;color:var(--accent);font-weight:600;">(you)</span>' : '';
            let actions = `<button class="u-action u-action-edit" onclick="openEditModal(${u.id})">✏️ Edit</button>`;
            if (locked) actions += ` <button class="u-action u-action-unlock" onclick="unlockUser(${u.id})">🔓 Unlock</button>`;
            if (!isMe) {
                actions += ` <button class="u-action u-action-toggle" onclick="toggleActive(${u.id})">${u.is_active ? '⏸ Disable' : '▶ Enable'}</button>`;
                actions += ` <button class="u-action u-action-delete" onclick="deleteUser(${u.id},'${esc(u.username)}')">🗑</button>`;
            }
            return `<div style="display:flex;align-items:center;gap:14px;padding:12px 14px;margin:4px 0;background:var(--bg-secondary);border-radius:8px;border-left:3px solid ${isMe ? 'var(--accent)' : 'var(--border)'};">
                <div style="flex:1;min-width:0;">
                    <div style="font-weight:600;color:var(--text-primary);font-size:0.9rem;">${esc(u.display_name || u.username)}${youBadge}</div>
                    <div style="font-size:0.75rem;color:var(--text-muted);">@${esc(u.username)} · <span class="badge badge-blue" style="font-size:0.65rem;">${esc(u.role)}</span> · ${statusBadge}</div>
                </div>
                <div style="font-size:0.75rem;color:var(--text-muted);min-width:140px;">
                    <div>Last login: ${lastLogin}</div>
                    ${u.last_ip ? '<div style="font-family:var(--mono);font-size:0.7rem;">IP: '+esc(u.last_ip)+'</div>' : ''}
                </div>
                <div style="display:flex;gap:4px;flex-wrap:wrap;">${actions}</div>
            </div>`;
        }).join('');
    }).catch(()=>{});
}

let _loginPage = 1;
function loadLoginHistory(page) {
    page = page || _loginPage || 1;
    _loginPage = page;
    fetch('api/users.php?action=login_log&page='+page+'&per_page=10').then(r=>r.json()).then(d => {
        const el = document.getElementById('loginHistory');
        const pg = document.getElementById('loginPagination');
        if (!el || !d.logs) return;
        if (d.logs.length === 0 && page === 1) { el.innerHTML = '<p style="color:var(--text-muted);">No login history.</p>'; pg.innerHTML=''; return; }
        el.innerHTML = d.logs.map(l => {
            const ok = l.success == 1;
            return `<div style="display:flex;align-items:center;gap:8px;padding:7px 10px;margin:2px 0;border-radius:6px;border-left:3px solid ${ok?'var(--accent)':'var(--red)'};background:rgba(255,255,255,0.015);font-size:0.8rem;">
                <span>${ok?'✅':'❌'}</span>
                <strong style="color:var(--text-primary);min-width:70px;">${esc(l.username)}</strong>
                <span style="color:var(--text-muted);flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${esc(l.reason||'')}</span>
                <span style="font-family:var(--mono);font-size:0.7rem;color:var(--text-muted);">${esc(l.ip_address)}</span>
                <span style="font-size:0.7rem;color:var(--text-muted);min-width:130px;text-align:right;">${new Date(l.created_at+'Z').toLocaleString()}</span>
            </div>`;
        }).join('');
        // Pagination
        if (pg && d.total_pages > 1) {
            let html = '';
            const tp = d.total_pages;
            const cp = d.page;
            html += `<button onclick="loadLoginHistory(1)" class="pg-btn" ${cp===1?'disabled':''}>&laquo;</button>`;
            html += `<button onclick="loadLoginHistory(${cp-1})" class="pg-btn" ${cp===1?'disabled':''}>&lsaquo;</button>`;
            // Show page numbers
            let start = Math.max(1, cp - 2);
            let end = Math.min(tp, cp + 2);
            if (start > 1) html += '<span style="color:var(--text-muted);font-size:0.75rem;">...</span>';
            for (let i = start; i <= end; i++) {
                html += `<button onclick="loadLoginHistory(${i})" class="pg-btn ${i===cp?'pg-active':''}">${i}</button>`;
            }
            if (end < tp) html += '<span style="color:var(--text-muted);font-size:0.75rem;">...</span>';
            html += `<button onclick="loadLoginHistory(${cp+1})" class="pg-btn" ${cp===tp?'disabled':''}>&rsaquo;</button>`;
            html += `<button onclick="loadLoginHistory(${tp})" class="pg-btn" ${cp===tp?'disabled':''}>&raquo;</button>`;
            html += `<span style="font-size:0.72rem;color:var(--text-muted);margin-left:8px;">${d.total} entries</span>`;
            pg.innerHTML = html;
        } else if (pg) {
            pg.innerHTML = d.total ? `<span style="font-size:0.72rem;color:var(--text-muted);">${d.total} entries</span>` : '';
        }
    }).catch(()=>{});
}

function addUser(e) {
    e.preventDefault();
    const msg = document.getElementById('addUserMsg');
    fetch('api/users.php', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({
        action:'create', username: document.getElementById('newUsername').value,
        display_name: document.getElementById('newDisplayName').value,
        password: document.getElementById('newPassword').value,
        role: document.getElementById('newRole').value
    })}).then(r=>r.json()).then(d => {
        msg.innerHTML = d.success ? '<span style="color:var(--accent);">✅ Created</span>' : '<span style="color:var(--red);">❌ '+esc(d.error)+'</span>';
        if (d.success) { document.getElementById('addUserForm').reset(); loadUsers(); loadUserStats(); }
        setTimeout(()=>msg.innerHTML='', 4000);
    }); return false;
}

function editProfile(e) {
    e.preventDefault();
    const msg = document.getElementById('editProfileMsg');
    fetch('api/users.php', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({
        action:'update', user_id: <?php echo (int)($_SESSION['user_id'] ?? 0); ?>,
        username: document.getElementById('editUsername').value,
        display_name: document.getElementById('editDisplayName').value
    })}).then(r=>r.json()).then(d => {
        msg.innerHTML = d.success ? '<span style="color:var(--accent);">✅ Saved</span>' : '<span style="color:var(--red);">❌ '+esc(d.error)+'</span>';
        if (d.success) loadUsers();
        setTimeout(()=>msg.innerHTML='', 4000);
    }); return false;
}

function changeMyPassword(e) {
    e.preventDefault();
    const msg = document.getElementById('changePwMsg');
    if (document.getElementById('newPw').value !== document.getElementById('confirmPw').value) {
        msg.innerHTML = '<span style="color:var(--red);">❌ Passwords don\'t match</span>'; return false;
    }
    fetch('api/users.php', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({
        action:'change_password', current_password: document.getElementById('currentPw').value,
        new_password: document.getElementById('newPw').value
    })}).then(r=>r.json()).then(d => {
        msg.innerHTML = d.success ? '<span style="color:var(--accent);">✅ Updated</span>' : '<span style="color:var(--red);">❌ '+esc(d.error)+'</span>';
        if (d.success) document.getElementById('changePwForm').reset();
        setTimeout(()=>msg.innerHTML='', 4000);
    }); return false;
}

function openEditModal(userId) {
    fetch('api/users.php?action=get&id='+userId).then(r=>r.json()).then(d => {
        if (!d.user) return;
        document.getElementById('editUserId').value = d.user.id;
        document.getElementById('editUserUsername').value = d.user.username;
        document.getElementById('editUserDisplay').value = d.user.display_name || '';
        document.getElementById('editUserRole').value = d.user.role;
        document.getElementById('editUserPw').value = '';
        document.getElementById('editUserMsg').innerHTML = '';
        document.getElementById('editUserModal').style.display = 'flex';
    });
}
function closeEditModal() { document.getElementById('editUserModal').style.display = 'none'; }

function saveUserEdit(e) {
    e.preventDefault();
    const msg = document.getElementById('editUserMsg');
    const userId = parseInt(document.getElementById('editUserId').value);
    const data = {
        action:'update', user_id: userId,
        username: document.getElementById('editUserUsername').value,
        display_name: document.getElementById('editUserDisplay').value,
        role: document.getElementById('editUserRole').value
    };
    // Save profile first
    fetch('api/users.php', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify(data) })
    .then(r=>r.json()).then(d => {
        if (!d.success) { msg.innerHTML = '<span style="color:var(--red);">❌ '+esc(d.error)+'</span>'; return; }
        // If password was entered, reset it too
        const pw = document.getElementById('editUserPw').value;
        if (pw && pw.length >= 6) {
            return fetch('api/users.php', { method:'POST', headers:{'Content-Type':'application/json'},
                body: JSON.stringify({ action:'reset_password', user_id: userId, new_password: pw })
            }).then(r=>r.json()).then(d2 => {
                msg.innerHTML = d2.success ? '<span style="color:var(--accent);">✅ Saved + password reset</span>' : '<span style="color:var(--red);">Profile saved but password failed: '+esc(d2.error)+'</span>';
            });
        }
        msg.innerHTML = '<span style="color:var(--accent);">✅ Saved</span>';
    }).then(()=>{ loadUsers(); setTimeout(()=>{ closeEditModal(); }, 1500); });
    return false;
}

function unlockUser(id) {
    fetch('api/users.php', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({action:'unlock', user_id:id}) })
    .then(r=>r.json()).then(d => { if (d.success) { loadUsers(); loadUserStats(); } });
}
function toggleActive(id) {
    fetch('api/users.php', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({action:'toggle_active', user_id:id}) })
    .then(r=>r.json()).then(d => { if (d.success) { loadUsers(); loadUserStats(); } else alert(d.error); });
}
function deleteUser(id, name) {
    if (!confirm('Delete user "'+name+'"? This cannot be undone.')) return;
    fetch('api/users.php', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({action:'delete', user_id:id}) })
    .then(r=>r.json()).then(d => { if (d.success) { loadUsers(); loadUserStats(); } else alert(d.error); });
}

function esc(s) { return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

// Load user data when Users tab is shown
const _origSwitch = switchTab;
switchTab = function(tab, btn) {
    _origSwitch(tab, btn);
    if (tab === 'users') { loadUsers(); loadUserStats(); loadLoginHistory(); }
};

</script>

<?php require_once 'includes/footer.php'; ?>
