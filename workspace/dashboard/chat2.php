<?php
/**
 * chat2.php — LEGACY ADVANCED CHAT BACKEND
 *
 * ⚠️  Do NOT visit this page directly. The canonical chat surface is
 * chat_window.php, which uses chat2.php's API endpoints under the hood
 * via fetch().
 *
 * This file is the legacy "advanced mode" UI from before chat_window.php
 * existed. It still ships because chat_window.php depends on its action
 * handlers (`new_session`, `load_session`, `save_message`, `send`, `at_tool_run`,
 * `swarm_launch`, `task_list`, etc.). Future work will extract those endpoints
 * into `includes/chat_backend.php` so this file can be deleted entirely.
 *
 * For now: chat2.php is hidden from the navigation, removed from buttons in
 * chat_window.php / widgets.php, but the file itself must remain reachable
 * at /chat2.php for chat_window's POSTs to work.
 *
 * — Kiro / github-publishable-onboarding feature, May 17, 2026
 */

// Prevent browser caching of this page (always load fresh JS)
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

// Wave 7: read sudo password from secrets.json (no hardcoded literals)
require_once __DIR__ . '/includes/settings_manager.php';
$_chat2_sudo_pw = (string)(sm_dotted_get(sm_load_secrets(), 'system.sudo_password') ?? '');


require_once 'config.php';
require_once 'includes/db.php';
require_once 'ChatSessionManager.php';
require_once 'includes/task_router.php';
require_once 'kali_context_retriever.php';
requireLogin();

$page_title = '💬 Chat';
$settings_file = __DIR__ . '/settings.json';

// Ensure shell_exec can find openclaw CLI and other user-installed binaries.
// Path-relative so this works on any install: the native `kali` binary lives
// at workspace/_kali_independence/bin/kali; we add that dir to PATH so Kali's
// CMD blocks can run `kali message send --channel telegram` directly.
$_kali_bin = realpath(__DIR__ . '/../_kali_independence/bin');
$_path_prefix = ($_kali_bin ? $_kali_bin . ':' : '')
    . '/home/kali/.npm-global/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:';
putenv('PATH=' . $_path_prefix . getenv('PATH'));

// Make sure the `kali` wrapper is executable. tar usually preserves the bit
// but some unpackers strip it; re-applying every chat is cheap and idempotent.
$_kali_cli = $_kali_bin ? $_kali_bin . '/kali' : null;
if ($_kali_cli && is_file($_kali_cli) && !is_executable($_kali_cli)) {
    @chmod($_kali_cli, 0755);
}

// Export workspace paths so [CMD] blocks can reference them via $VAR instead
// of hardcoding absolute paths (which break on any install ≠ Master's dev box).
$_kali_workspace = realpath(__DIR__ . '/..');
if ($_kali_workspace) {
    putenv('KALI_WORKSPACE=' . $_kali_workspace);
    putenv('KALI_HOME=' . dirname($_kali_workspace));  // repo root
}
$_kali_memory_db = realpath(__DIR__ . '/../memory_system/kali_memory.db');
if ($_kali_memory_db) {
    putenv('KALI_MEMORY_DB=' . $_kali_memory_db);
} elseif ($_kali_workspace) {
    // DB doesn't exist yet (fresh install). Set the expected path so
    // ensureMemoryDb() in db.php can create it at the right location.
    putenv('KALI_MEMORY_DB=' . $_kali_workspace . '/memory_system/kali_memory.db');
}

$settings = file_exists($settings_file) ? (json_decode(file_get_contents($settings_file), true) ?: []) : [];
$sessionManager = new ChatSessionManager();

// === Export/Import settings helpers ===
function _getExportSettings() {
    $file = __DIR__ . '/chat_sessions/export_settings.json';
    if (file_exists($file)) return json_decode(file_get_contents($file), true) ?: [];
    return ['last_export_path' => '/home/kali/Desktop', 'last_import_path' => '/home/kali/Desktop'];
}
function _saveExportSetting($key, $value) {
    $file = __DIR__ . '/chat_sessions/export_settings.json';
    $settings = file_exists($file) ? (json_decode(file_get_contents($file), true) ?: []) : [];
    $settings[$key] = $value;
    file_put_contents($file, json_encode($settings, JSON_PRETTY_PRINT));
}

// === Load all settings ===
$default_model = $settings['default_model'] ?? 'gemma3:27b';
$default_source = $settings['default_source'] ?? 'host';
$context_size = (int)($settings['context_size'] ?? 8192);
$performance = $settings['performance_preset'] ?? ['trim_kb' => 80, 'max_tokens' => 2000, 'thinking' => 'off', 'label' => 'Quick'];
$task_models = $settings['task_models'] ?? [];
$tool_model = $settings['tool_model'] ?? ['model' => '', 'source' => 'host', 'enabled' => false];
$preexec = $settings['preexec_model'] ?? ['model' => 'dolphin-mistral:7b', 'source' => 'host'];
$personality = $settings['personality'] ?? [];
$behavior = $settings['behavior'] ?? [];

// === Load Kali identity for system prompt ===
// Path-relative: workspace/dashboard/chat2.php → workspace/IDENTITY_CORE.md
// Works on any install location (Master's dev box, fresh-install VMs, GitHub clones).
$identityCore = '';
$identityFile = realpath(__DIR__ . '/../IDENTITY_CORE.md');
if ($identityFile && file_exists($identityFile)) {
    $identityCore = file_get_contents($identityFile);
}
$personalityPrompt = '';
$personalityFile = realpath(__DIR__ . '/../PERSONALITY_CONFIG.md');
if ($personalityFile && file_exists($personalityFile)) {
    $personalityPrompt = file_get_contents($personalityFile);
}
$systemPrompt = trim($identityCore . "\n\n" . $personalityPrompt);

// Append the configured user's display name so Kali addresses them correctly.
// Falls back to "Master" only on the project owner's setup — fresh-install
// users get whatever they entered in the setup wizard's display name field.
$_user_display = trim((string)($settings['user']['display_name'] ?? ''));
if ($_user_display === '') {
    // Fallback chain: ai_name's owner from auth.db (rare) → "Master" (legacy)
    $_user_display = 'Master';
}
$systemPrompt .= "\n\n## How to address the user\nThe user's preferred name is: **{$_user_display}**. Use this name when addressing them directly. Don't default to 'Master' unless they explicitly told you that's their name.";

// === AJAX: Send message directly to Ollama (no OpenClaw) ===
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = json_decode(file_get_contents('php://input'), true);
    $action = $input['action'] ?? '';

    if ($action === 'send') {
        $message = trim($input['message'] ?? '');
        $model = $input['model'] ?? $default_model;
        $source = $input['source'] ?? $default_source;
        $history = $input['history'] ?? [];
        $thinkingEnabled = !empty($input['thinking']);
        $contextExtra = trim($input['context'] ?? '');

        if (empty($message)) {
            echo json_encode(['success' => false, 'error' => 'Empty message']);
            exit;
        }

        // Build system prompt with context
        $sysContent = $systemPrompt;
        if (!empty($contextExtra)) {
            $sysContent .= "\n\n" . $contextExtra;
        }
        // Thinking mode is handled natively via Ollama API 'think' parameter
        // Fallback <think> tag parsing kept in JS for non-native models

        // Return the prepared payload for client-side streaming
        // The browser will call Ollama directly to avoid blocking PHP's single-threaded server
        $messages = [];
        if (!empty($sysContent)) {
            $messages[] = ['role' => 'system', 'content' => $sysContent];
        }
        foreach ($history as $h) {
            $messages[] = ['role' => $h['role'], 'content' => $h['content']];
        }
        $messages[] = ['role' => 'user', 'content' => $message];

        // Include image in the user message if provided (Ollama multimodal format)
        $imageBase64 = $input['image_base64'] ?? null;
        if (!empty($imageBase64)) {
            $messages[count($messages) - 1]['images'] = [$imageBase64];
        }

        $ollamaOptions = ['num_ctx' => $context_size];
        $presetMaxTokens = (int)($performance['max_tokens'] ?? 0);
        if ($presetMaxTokens > 0) {
            $ollamaOptions['num_predict'] = $presetMaxTokens;
        }

        // Resolve the Ollama base URL from settings.json (set by setup wizard
        // or Settings → AI Providers). This is what the browser will hit.
        $aip = $settings['ai_providers'] ?? [];
        $localUrl = $aip['ollama_local']['base_url'] ?? 'http://127.0.0.1:11434';
        $hostUrl  = $aip['ollama_host']['base_url']  ?? 'http://127.0.0.1:11434';
        $host = ($source === 'local') ? $localUrl : $hostUrl;
        $host = rtrim(preg_replace('#/v1/?$#', '', $host), '/');

        // ── Cloud-routing ─────────────────────────────────────────────────
        // Models tagged ":cloud" are hosted by Ollama Cloud. Browsers can't
        // POST to ollama.com directly because of CORS, so we route through
        // /cloud_proxy.php which makes the call server-side with the Bearer
        // token from secrets.json and streams the response back.
        $isCloudModel = strpos($model, ':cloud') !== false;
        $hasCloudKey = false;
        if ($isCloudModel) {
            $secrets = sm_load_secrets();
            $localKey = trim((string)(sm_dotted_get($secrets, 'ai_providers.ollama_local.cloud_key') ?? ''));
            $hostKey  = trim((string)(sm_dotted_get($secrets, 'ai_providers.ollama_host.cloud_key') ?? ''));
            $hasCloudKey = ($localKey !== '' || $hostKey !== '');
        }

        // Browser-side streaming target.
        if ($isCloudModel && $hasCloudKey) {
            // PHP proxy — the browser will POST here, PHP forwards to ollama.com.
            // host = '' tells the JS to use a relative path; cloud_proxy_path is
            // the actual path it'll POST to. (See chat_window.php: prep.host + '/api/chat'
            // — for cloud we override the full URL via cloud_proxy_path.)
            $streamHost = '';
            $cloudProxyPath = 'cloud_proxy.php';
        } else {
            $cloudProxyPath = '';
            $proxyConfigured = !empty($settings['ollama_proxy']['enabled']);
            if ($proxyConfigured) {
                $streamHost = ($source === 'local') ? '/ollama-local' : '/ollama-host';
            } else {
                $streamHost = $host;
            }
        }

        echo json_encode([
            'success' => true,
            'host' => $streamHost,
            'cloud_proxy_path' => $cloudProxyPath,  // non-empty → browser POSTs here for :cloud
            'payload' => array_merge([
                'model' => $model,
                'messages' => $messages,
                'stream' => true,
                'options' => $ollamaOptions,
            ], $thinkingEnabled ? ['think' => true] : []),
        ]);
        exit;
    }

    if ($action === 'fetch_models') {
        $server = $input['server'] ?? 'host';
        $aip = $settings['ai_providers'] ?? [];
        $base = $server === 'local'
              ? ($aip['ollama_local']['base_url'] ?? 'http://127.0.0.1:11434')
              : ($aip['ollama_host']['base_url']  ?? 'http://127.0.0.1:11434');
        $url = rtrim(preg_replace('#/v1/?$#', '', $base), '/') . '/api/tags';
        $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) { echo json_encode(['success' => false, 'error' => 'Server offline']); exit; }
        $data = json_decode($resp, true);
        $models = array_map(fn($m) => $m['name'], $data['models'] ?? []);
        sort($models);
        echo json_encode(['success' => true, 'models' => $models]);
        exit;
    }

    if ($action === 'get_settings') {
        echo json_encode([
            'success' => true,
            'default_model' => $default_model,
            'default_source' => $default_source,
            'context_size' => $context_size,
            'performance' => $performance,
            'task_models' => $task_models,
            'tool_model' => $tool_model,
            'preexec' => $preexec,
        ]);
        exit;
    }

    // === Phase 10: Context retrieval ===
    if ($action === 'context_retrieve') {
        $message = trim($input['message'] ?? '');
        if (empty($message)) {
            echo json_encode(['success' => true, 'context' => '', 'chars' => 0]);
            exit;
        }
        $ctx = buildContext($message);
        // Strip the identity core from context (already in system prompt)
        $identityLen = strlen($identityCore);
        if ($identityLen > 0 && strpos($ctx, $identityCore) === 0) {
            $ctx = trim(substr($ctx, $identityLen));
        }
        echo json_encode([
            'success' => true,
            'context' => $ctx,
            'chars' => strlen($ctx),
            'tokens_est' => round(strlen($ctx) / 4),
        ]);
        exit;
    }

    // === Session management ===
    if ($action === 'preexec_detect') {
        $message = trim($input['message'] ?? '');
        if (empty($message)) {
            echo json_encode(['success' => true, 'has_command' => false]);
            exit;
        }

        $lower = strtolower($message);

        // Quick check: does this look like a command request?
        $mightBeCommand = preg_match('/\b(run|execute|scan|check|show|list|install|remove|update|ping|find|search|get|do|test|start|stop|restart|kill|monitor|watch|download|upload|connect|disconnect|mount|unmount|hack|crack|sniff|capture|dump|analyze|audit|enumerate|exploit|brute|fuzz|make|create|delete|open|build|move|copy|rename|change|set|enable|disable|configure|setup|deploy|clean|clear|flush|reset|reboot|shutdown|backup|restore|verify|validate)\b/i', $message);
        if (!$mightBeCommand && preg_match('/`[^`]+`/', $message)) {
            $mightBeCommand = true;
        }

        if (!$mightBeCommand) {
            echo json_encode(['success' => true, 'has_command' => false]);
            exit;
        }

        // Ask preexec model to extract the command
        $extractPrompt = "You extract bash commands from user requests on Kali Linux.\nIf the user wants a command run, output ONLY the command. If not, say NONE.\nExamples:\n- show wifi networks → sudo iwlist wlan0 scan 2>&1\n- check disk space → df -h\n- install nmap → sudo apt install -y nmap\n- check memory → free -h\n- check uptime → uptime\n- run nmap 192.168.0.1 → sudo nmap 192.168.0.1\n- make a folder called Dreams → mkdir -p ~/Desktop/KNOWLEDGE/Dreams\n- create a file called test.txt → touch test.txt\n- delete the temp folder → rm -rf /tmp/temp\n- open terminal on desktop → DISPLAY=:0 gnome-terminal &\n- hello how are you → NONE\n- what is linux → NONE\n- help me with something → NONE\n- explain how wifi works → NONE\n\nUser: {$message}\nCommand:";

        $preexecModel = $preexec['model'] ?? 'dolphin-mistral:7b';
        $preexecSource = $preexec['source'] ?? 'host';
        $aip_pe = $settings['ai_providers'] ?? [];
        $preexecHost = $preexecSource === 'local'
              ? ($aip_pe['ollama_local']['base_url'] ?? 'http://127.0.0.1:11434')
              : ($aip_pe['ollama_host']['base_url']  ?? 'http://127.0.0.1:11434');
        $preexecHost = rtrim(preg_replace('#/v1/?$#', '', $preexecHost), '/');

        $extractPayload = json_encode([
            'model' => $preexecModel,
            'prompt' => $extractPrompt,
            'stream' => false,
            'options' => ['temperature' => 0, 'num_predict' => 80],
        ]);

        $extracted = '';
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $ch = curl_init("{$preexecHost}/api/generate");
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $extractPayload,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_TIMEOUT => $attempt === 1 ? 10 : 20,
            ]);
            $extractResponse = curl_exec($ch);
            $extractErr = curl_error($ch);
            curl_close($ch);

            if ($extractResponse && !$extractErr) {
                $extractData = json_decode($extractResponse, true);
                $extracted = trim($extractData['response'] ?? '');
                $extracted = preg_replace('/^```(?:bash)?\s*/m', '', $extracted);
                $extracted = preg_replace('/\s*```\s*$/m', '', $extracted);
                $extracted = trim($extracted, " \t\n\r\"'");
                $extracted = explode("\n", $extracted)[0];
                break;
            }
            if ($attempt === 1) usleep(500000);
        }

        // Validate extraction
        $command = '';
        if (!empty($extracted) && strtoupper($extracted) !== 'NONE' && strlen($extracted) > 2 && strlen($extracted) < 5000) {
            $command = $extracted;
        } else {
            // Keyword fallback
            if (preg_match('/`([^`]+)`/', $message, $cmdMatch)) {
                $command = trim($cmdMatch[1]);
            } elseif (preg_match('/\b(wifi|wireless|wlan|network.+(?:scan|range|available|nearby))\b/i', $lower)) {
                $command = 'sudo iwlist wlan0 scan 2>&1';
            } elseif (preg_match('/\b(disk\s*(?:space|usage|size)|storage)\b/i', $lower)) {
                $command = 'df -h';
            } elseif (preg_match('/\b(memory|ram)\b/i', $lower)) {
                $command = 'free -h';
            } elseif (preg_match('/\buptime\b/i', $lower)) {
                $command = 'uptime';
            } elseif (preg_match('/\b(?:ip\s*addr|my\s*ip|ip\s*address)\b/i', $lower)) {
                $command = 'ip addr show';
            } elseif (preg_match('/\b(?:running\s*process|top|htop)\b/i', $lower)) {
                $command = 'ps aux --sort=-%mem | head -20';
            } elseif (preg_match('/\binstall\s+(\S+)/i', $message, $m)) {
                $command = 'sudo apt install -y ' . escapeshellarg($m[1]);
            }
        }

        if (empty($command)) {
            echo json_encode(['success' => true, 'has_command' => false]);
            exit;
        }

        echo json_encode([
            'success' => true,
            'has_command' => true,
            'command' => $command,
            'preexec_model' => $preexecModel,
        ]);
        exit;
    }

    if ($action === 'preexec_run') {
        $command = trim($input['command'] ?? '');
        if (empty($command)) {
            echo json_encode(['success' => false, 'error' => 'No command']);
            exit;
        }

        $cmdToRun = $command;
        if (preg_match('/^sudo\s/', $cmdToRun)) {
            $cmdToRun = ($_chat2_sudo_pw === '' ? $cmdToRun : 'echo ' . escapeshellarg($_chat2_sudo_pw) . ' | sudo -S ' . substr($cmdToRun, 5));
        }

        // Auto-create parent directories for write targets
        if (preg_match('/>\s*([^\s;|&]+\.\w+)\s*$/', $cmdToRun, $wm)) {
            $parentDir = dirname(trim($wm[1]));
            if ($parentDir && $parentDir !== '.' && !is_dir($parentDir)) {
                @mkdir($parentDir, 0755, true);
            }
        }

        $execStart = microtime(true);
        // Write command to temp script to preserve special chars, heredocs, multi-line content
        $tmpScript = tempnam('/tmp', 'kali_cmd_');
        $scriptContent = "#!/bin/bash\nset -o pipefail\n" . $cmdToRun . "\n";
        file_put_contents($tmpScript, $scriptContent);
        chmod($tmpScript, 0700);
        $output = shell_exec("timeout 90 bash " . escapeshellarg($tmpScript) . " </dev/null 2>&1") ?? '';
        @unlink($tmpScript);
        $output = preg_replace('/\[sudo\] password for \w+:\s*/', '', $output);
        $execTime = round(microtime(true) - $execStart, 1);

        if (strlen($output) > 20000) {
            $output = substr($output, 0, 20000) . "\n\n[...output truncated at 20KB...]";
        }

        echo json_encode([
            'success' => true,
            'output' => $output,
            'exec_time' => $execTime,
        ]);
        exit;
    }

    // === TOOL CALL: Extract commands from Kali's response and execute them ===
    if ($action === 'toolcall_extract') {
        $response = trim($input['response'] ?? '');
        $toolEnabled = $tool_model['enabled'] ?? false;

        if (!$toolEnabled || empty($response)) {
            echo json_encode(['success' => true, 'has_commands' => false, 'reason' => 'disabled']);
            exit;
        }

        // Pure regex extraction — no model needed
        // Match [CMD]...[/CMD] tags
        preg_match_all('/\[CMD\](.*?)\[\/CMD\]/s', $response, $matches);
        $commands = array_filter(array_map('trim', $matches[1] ?? []), function($c) {
            return strlen($c) > 1 && strlen($c) < 50000;
        });

        if (empty($commands)) {
            echo json_encode(['success' => true, 'has_commands' => false, 'reason' => 'no_cmd_tags']);
            exit;
        }

        // Execute each command and collect results
        $results = [];
        foreach ($commands as $cmd) {
            $cmdToRun = $cmd;
            if (preg_match('/^sudo\s/', $cmdToRun)) {
                $cmdToRun = ($_chat2_sudo_pw === '' ? $cmdToRun : 'echo ' . escapeshellarg($_chat2_sudo_pw) . ' | sudo -S ' . substr($cmdToRun, 5));
            }

            // Detect file-write commands so we can verify after execution
            $writeTarget = null;
            if (preg_match('/>\s*([^\s;|&]+\.\w+)\s*$/', $cmdToRun, $wm)) {
                $writeTarget = trim($wm[1]);
            } elseif (preg_match('/tee\s+([^\s;|&]+\.\w+)/', $cmdToRun, $wm)) {
                $writeTarget = trim($wm[1]);
            }

            // Auto-create parent directories for write targets
            if ($writeTarget) {
                $parentDir = dirname($writeTarget);
                if ($parentDir && $parentDir !== '.' && !is_dir($parentDir)) {
                    @mkdir($parentDir, 0755, true);
                }
            }

            $execStart = microtime(true);

            // Write command to temp script to preserve special chars, heredocs, multi-line content
            $tmpScript = tempnam('/tmp', 'kali_cmd_');
            if ($tmpScript === false) {
                $results[] = [
                    'command' => $cmd,
                    'output' => 'ERROR: Failed to create temp script file',
                    'exec_time' => 0,
                    'exit_code' => 1,
                    'status' => 'error',
                ];
                continue;
            }

            // Build script with error trapping
            $scriptContent = "#!/bin/bash\nset -o pipefail\n" . $cmdToRun . "\necho \"__EXIT_CODE__=\$?\"";
            file_put_contents($tmpScript, $scriptContent);
            chmod($tmpScript, 0700);

            $rawOutput = shell_exec("timeout 90 bash " . escapeshellarg($tmpScript) . " </dev/null 2>&1") ?? '';
            @unlink($tmpScript);

            // Extract exit code from output
            $exitCode = -1;
            if (preg_match('/__EXIT_CODE__=(\d+)/', $rawOutput, $ecm)) {
                $exitCode = (int)$ecm[1];
                $rawOutput = preg_replace('/\n?__EXIT_CODE__=\d+\s*$/', '', $rawOutput);
            }

            $output = preg_replace('/\[sudo\] password for \w+:\s*/', '', $rawOutput);
            $execTime = round(microtime(true) - $execStart, 1);

            // Verify file writes
            $writeVerified = null;
            if ($writeTarget) {
                if (file_exists($writeTarget)) {
                    $size = filesize($writeTarget);
                    $writeVerified = "✅ File created: {$writeTarget} ({$size} bytes)";
                } else {
                    $writeVerified = "❌ WRITE FAILED: {$writeTarget} was NOT created";
                    $exitCode = 1; // Force error status
                }
            }

            // Determine status
            $status = 'success';
            if ($exitCode > 0) {
                $status = 'error';
            } elseif ($exitCode === -1 && (
                stripos($output, 'No such file or directory') !== false ||
                stripos($output, 'Permission denied') !== false ||
                stripos($output, 'command not found') !== false ||
                stripos($output, 'Error') !== false ||
                stripos($output, 'FAILED') !== false ||
                stripos($output, 'fatal:') !== false
            )) {
                $status = 'error';
                $exitCode = 1;
            }

            if (strlen($output) > 15000) {
                $output = substr($output, 0, 15000) . "\n[...truncated at 15KB...]";
            }

            $results[] = [
                'command' => $cmd,
                'output' => $output,
                'exec_time' => $execTime,
                'exit_code' => $exitCode,
                'status' => $status,
                'write_verified' => $writeVerified,
            ];
        }

        echo json_encode([
            'success' => true,
            'has_commands' => true,
            'commands' => array_values($commands),
            'results' => $results,
        ]);
        exit;
    }

    // === STOP: Kill any running commands spawned by toolcall_run_one ===
    if ($action === 'stop_running_commands') {
        // Kill any timeout+bash processes spawned by this dashboard
        $killed = 0;
        $pids = trim(shell_exec("pgrep -f 'timeout.*bash.*/tmp/kali_cmd' 2>/dev/null") ?? '');
        if (!empty($pids)) {
            foreach (explode("\n", $pids) as $pid) {
                $pid = (int)trim($pid);
                if ($pid > 0) {
                    posix_kill($pid, 9);
                    $killed++;
                }
            }
        }
        // Also kill any child processes of those (the actual commands)
        $childPids = trim(shell_exec("pgrep -f '/tmp/kali_cmd' 2>/dev/null") ?? '');
        if (!empty($childPids)) {
            foreach (explode("\n", $childPids) as $pid) {
                $pid = (int)trim($pid);
                if ($pid > 0) {
                    posix_kill($pid, 9);
                    $killed++;
                }
            }
        }
        echo json_encode(['success' => true, 'killed' => $killed]);
        exit;
    }

    // === TOOL CALL: Run a single command (called per-command from JS for live progress) ===
    if ($action === 'toolcall_run_one') {
        $cmd = trim($input['command'] ?? '');
        if (empty($cmd) || strlen($cmd) > 50000) {
            echo json_encode(['success' => false, 'error' => 'invalid command']);
            exit;
        }

        // ── Long-running commands: route to bg_task so PHP doesn't block ──
        // These tools can take minutes — running them synchronously freezes the dashboard.
        $isLongRunning = (bool)preg_match(
            '/\b(nmap|nikto|gobuster|ffuf|wpscan|sqlmap|hydra|enum4linux|subfinder|nuclei|amass|' .
            'recon-ng|dmitry|fierce|dnsrecon|wafw00f|whatweb|maigret|sherlock|spiderfoot|' .
            'theHarvester|holehe|ghunt|phoneinfoga|masscan|dirb|dirbuster|wfuzz|' .
            'apt(?:\s+install|\s+upgrade|\s+dist-upgrade))\b/i',
            $cmd
        );

        if ($isLongRunning) {
            // Write a bg_task request file — bg_task_watcher.sh picks it up within 2s
            $taskId = 'cmd_' . substr(md5($cmd . microtime()), 0, 12);
            $bgDir  = __DIR__ . '/bg_tasks';
            @mkdir($bgDir, 0755, true);

            $cmdToRun = $cmd;
            if (preg_match('/^sudo\s/', $cmdToRun)) {
                $cmdToRun = ($_chat2_sudo_pw === '' ? $cmdToRun : 'echo ' . escapeshellarg($_chat2_sudo_pw) . ' | sudo -S ' . substr($cmdToRun, 5));
            }

            $reqFile = $bgDir . '/' . $taskId . '.request';
            file_put_contents($reqFile, json_encode([
                'task_id' => $taskId,
                'command' => $cmdToRun,
                'description' => substr($cmd, 0, 80),
            ]));

            // Return immediately — Chat2's bg_task poller will pick up the result
            echo json_encode(['success' => true, 'result' => [
                'command'   => $cmd,
                'output'    => "⏳ Running in background (task: {$taskId})\nThis command runs asynchronously — results will appear when complete.",
                'exec_time' => 0,
                'exit_code' => 0,
                'status'    => 'background',
                'task_id'   => $taskId,
            ]]);
            exit;
        }

        $cmdToRun = $cmd;
        if (preg_match('/^sudo\s/', $cmdToRun)) {
            $cmdToRun = ($_chat2_sudo_pw === '' ? $cmdToRun : 'echo ' . escapeshellarg($_chat2_sudo_pw) . ' | sudo -S ' . substr($cmdToRun, 5));
        }

        // agent-browser needs XDG_RUNTIME_DIR to connect to its daemon session.
        // PHP shell_exec strips the user environment, so inject it if not already present.
        // Use export so it applies to ALL commands in a chain (cmd1 && cmd2 && cmd3)
        if (stripos($cmdToRun, 'agent-browser') !== false && strpos($cmdToRun, 'XDG_RUNTIME_DIR') === false) {
            $cmdToRun = 'export XDG_RUNTIME_DIR=/run/user/1000; ' . $cmdToRun;
        }

        $writeTarget = null;
        if (preg_match('/>\s*([^\s;|&]+\.\w+)\s*$/', $cmdToRun, $wm)) {
            $writeTarget = trim($wm[1]);
        } elseif (preg_match('/tee\s+([^\s;|&]+\.\w+)/', $cmdToRun, $wm)) {
            $writeTarget = trim($wm[1]);
        }

        if ($writeTarget) {
            $parentDir = dirname($writeTarget);
            if ($parentDir && $parentDir !== '.' && !is_dir($parentDir)) {
                @mkdir($parentDir, 0755, true);
            }
        }

        $execStart = microtime(true);
        $tmpScript = tempnam('/tmp', 'kali_cmd_');
        if ($tmpScript === false) {
            echo json_encode(['success' => true, 'result' => [
                'command' => $cmd, 'output' => 'ERROR: Failed to create temp script',
                'exec_time' => 0, 'exit_code' => 1, 'status' => 'error', 'write_verified' => null,
            ]]);
            exit;
        }

        $scriptContent = "#!/bin/bash\nset -o pipefail\n" . $cmdToRun . "\necho \"__EXIT_CODE__=\$?\"";
        file_put_contents($tmpScript, $scriptContent);
        chmod($tmpScript, 0700);

        // Longer timeout for agent-browser and OSINT tools (they load pages, crawl sites)
        $timeout = 90;
        if (preg_match('/agent-browser|maigret|sherlock|spiderfoot|theHarvester|holehe|ghunt|phoneinfoga|nmap|nikto|gobuster|ffuf|wpscan|sqlmap|hydra|enum4linux|subfinder|nuclei|amass|recon-ng|maltego|dmitry|fierce|dnsrecon|wafw00f|whatweb/i', $cmd)) {
            $timeout = 300;
        }

        // Redirect stdin from /dev/null so commands like `cat > file` (no input source)
        // don't block forever waiting for terminal input, which freezes the dashboard.
        $rawOutput = shell_exec("timeout {$timeout} bash " . escapeshellarg($tmpScript) . " </dev/null 2>&1") ?? '';
        @unlink($tmpScript);

        $exitCode = -1;
        if (preg_match('/__EXIT_CODE__=(\d+)/', $rawOutput, $ecm)) {
            $exitCode = (int)$ecm[1];
            $rawOutput = preg_replace('/\n?__EXIT_CODE__=\d+\s*$/', '', $rawOutput);
        }

        $output = preg_replace('/\[sudo\] password for \w+:\s*/', '', $rawOutput);
        $execTime = round(microtime(true) - $execStart, 1);

        $writeVerified = null;
        if ($writeTarget) {
            if (file_exists($writeTarget)) {
                $size = filesize($writeTarget);
                $writeVerified = "✅ File created: {$writeTarget} ({$size} bytes)";
            } else {
                $writeVerified = "❌ WRITE FAILED: {$writeTarget} was NOT created";
                $exitCode = 1;
            }
        }

        $status = 'success';
        if ($exitCode > 0) {
            $status = 'error';
        } elseif ($exitCode === -1 && (
            stripos($output, 'No such file or directory') !== false ||
            stripos($output, 'Permission denied') !== false ||
            stripos($output, 'command not found') !== false ||
            stripos($output, 'Error') !== false ||
            stripos($output, 'FAILED') !== false ||
            stripos($output, 'fatal:') !== false
        )) {
            $status = 'error';
            $exitCode = 1;
        }

        if (strlen($output) > 15000) {
            $output = substr($output, 0, 15000) . "\n[...truncated at 15KB...]";
        }

        // ── Vision enrichment: if command produced a browser screenshot, analyze it ──
        // Uses the Image Analysis task model (Settings → Tools) to describe visual content.
        // The text snapshot (accessibility tree) remains the PRIMARY source for page content.
        // Vision analysis is SUPPLEMENTARY — adds visual context (images, layout, people, etc.)
        $visionAnalysis = null;
        if ($exitCode === 0 && preg_match('/agent-browser\s+(screenshot|open|goto|navigate)/i', $cmd)) {
            $shotFile = '/tmp/kali_browser/latest.png';
            // Check if screenshot exists and was recently created/updated (within last 30s)
            if (file_exists($shotFile) && (time() - filemtime($shotFile)) < 30 && filesize($shotFile) > 1000) {
                require_once __DIR__ . '/includes/task_router.php';
                $resolved = getModelForTask('image_analysis');
                if ($resolved['isTaskModel'] && !empty($resolved['model'])) {
                    $imgBase64 = base64_encode(file_get_contents($shotFile));
                    $visionResult = callTaskModel('image_analysis',
                        'Describe what you see in this browser screenshot. Focus on: visual elements (images, photos of people/objects/products), page layout, colors, branding, and anything that cannot be captured by reading the page text alone. Be concise and factual. Do NOT read or repeat the text content — that is already captured separately.',
                        ['images' => [$imgBase64]]
                    );
                    if ($visionResult['success'] && !empty($visionResult['response'])) {
                        $visionAnalysis = "\n\n[VISUAL CONTEXT — analyzed by {$visionResult['model']}]\n" .
                            "(This describes visual elements only. For exact text/links/data, use the text output above.)\n" .
                            $visionResult['response'] .
                            "\n[End Visual Context]";
                        $output .= $visionAnalysis;
                    }
                }
            }
        }

        if (strlen($output) > 20000) {
            $output = substr($output, 0, 20000) . "\n[...truncated at 20KB...]";
        }

        echo json_encode(['success' => true, 'result' => [
            'command' => $cmd, 'output' => $output, 'exec_time' => $execTime,
            'exit_code' => $exitCode, 'status' => $status, 'write_verified' => $writeVerified,
        ]]);

        // ── Self-improvement: log task + errors to retrospective (async, non-blocking) ──
        // All loggers write args to temp files and call kali_log_helper.py to avoid
        // shell interpretation of heredocs/special chars in command strings.
        $workspace = '/home/kali/.openclaw/workspace';
        $retroScript = $workspace . '/kali_task_retrospective.py';
        $errorScript = $workspace . '/kali_error_memory.py';
        $logHelper = __DIR__ . '/kali_log_helper.py';
        if (file_exists($retroScript) && file_exists($logHelper)) {
            // Retrospective logging
            $tmpRetro = tempnam('/tmp', 'kali_retro_');
            if ($tmpRetro) {
                file_put_contents($tmpRetro, json_encode([
                    'cmd' => $cmd, 'exit_code' => $exitCode,
                    'duration' => number_format($execTime, 1, '.', ''),
                    'output' => substr($output, 0, 2000),
                    'error' => $exitCode !== 0 ? substr($output, 0, 1000) : null
                ]));
                @shell_exec(sprintf('python3 %s --mode retro --file %s </dev/null >/dev/null 2>&1 &',
                    escapeshellarg($logHelper), escapeshellarg($tmpRetro)));
            }

            // Log errors for error-fix pairing
            if ($exitCode !== 0 && file_exists($errorScript)) {
                $tmpErr = tempnam('/tmp', 'kali_errlog_');
                if ($tmpErr) {
                    file_put_contents($tmpErr, json_encode([
                        'output' => substr($output, 0, 1000), 'command' => $cmd
                    ]));
                    @shell_exec(sprintf('python3 %s --mode error --file %s </dev/null >/dev/null 2>&1 &',
                        escapeshellarg($logHelper), escapeshellarg($tmpErr)));
                }
            }

            // Auto-pair fix: if previous command failed and this one succeeded
            if ($exitCode === 0 && file_exists($errorScript)) {
                $tmpFix = tempnam('/tmp', 'kali_fix_');
                if ($tmpFix) {
                    file_put_contents($tmpFix, $cmd);
                    @shell_exec(sprintf('python3 %s --mode fixpair --file %s </dev/null >/dev/null 2>&1 &',
                        escapeshellarg($logHelper), escapeshellarg($tmpFix)));
                }
            }
        }

        exit;
    }

    if ($action === 'task_route') {
        $message = trim($input['message'] ?? '');
        $hasImage = !empty($input['has_image']);
        $imageBase64 = $input['image_base64'] ?? null;

        if (empty($message) && !$hasImage) {
            echo json_encode(['success' => true, 'routed' => false]);
            exit;
        }

        // Detect task type
        $taskType = null;
        if ($hasImage && $imageBase64) {
            $taskType = 'image_analysis';
        } elseif (hasCodingIntent($message)) {
            $taskType = 'coding';
        }

        if (!$taskType) {
            echo json_encode(['success' => true, 'routed' => false]);
            exit;
        }

        // Check if task model is configured and available
        $resolved = getModelForTask($taskType);
        if (!$resolved['isTaskModel']) {
            echo json_encode(['success' => true, 'routed' => false, 'reason' => 'task slot disabled or unavailable']);
            exit;
        }

        // Call the task model
        $options = [];
        if ($hasImage && $imageBase64) {
            $options['images'] = [$imageBase64];
        }

        $result = callTaskModel($taskType, $message ?: 'Describe this image in detail. If there is text, read it exactly.', $options);

        if ($result['success'] && !empty($result['response'])) {
            $label = TASK_LABELS[$taskType] ?? ucfirst($taskType);
            echo json_encode([
                'success' => true,
                'routed' => true,
                'task_type' => $taskType,
                'task_label' => $label,
                'task_model' => $result['model'],
                'task_response' => $result['response'],
                'task_tokens' => $result['tokens'],
                'task_duration' => $result['duration'],
            ]);
        } else {
            echo json_encode(['success' => true, 'routed' => false, 'reason' => 'task model call failed: ' . ($result['response'] ?? 'unknown')]);
        }
        exit;
    }

    if ($action === 'image_upload') {
        // Save uploaded image and return path
        $imageData = $input['image_base64'] ?? '';
        $filename = $input['filename'] ?? 'image.png';
        if (empty($imageData)) {
            echo json_encode(['success' => false, 'error' => 'No image data']);
            exit;
        }
        $uploadDir = __DIR__ . '/uploads/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION)) ?: 'png';
        $saveName = 'c2_' . uniqid() . '.' . $ext;
        file_put_contents($uploadDir . $saveName, base64_decode($imageData));
        echo json_encode(['success' => true, 'path' => 'uploads/' . $saveName, 'filename' => $saveName]);
        exit;
    }

    if ($action === 'image_generate') {
        $message = trim($input['message'] ?? '');
        $debugLog = __DIR__ . '/uploads/image_gen_debug.log';
        file_put_contents($debugLog, date('Y-m-d H:i:s') . " image_generate called with: " . substr($message, 0, 100) . "\n", FILE_APPEND);

        if (empty($message)) {
            file_put_contents($debugLog, "  → empty message\n", FILE_APPEND);
            echo json_encode(['success' => true, 'has_gen' => false]);
            exit;
        }

        // Check if image generation is enabled
        $igSettings = $settings['image_generation'] ?? [];
        $igEnabled = !empty($igSettings['enabled']);
        if (!$igEnabled) {
            file_put_contents($debugLog, "  → image generation disabled in settings\n", FILE_APPEND);
            echo json_encode(['success' => true, 'has_gen' => false, 'reason' => 'image generation disabled']);
            exit;
        }

        // Detect image generation intent — STRICT patterns only
        // Must explicitly mention an image-type word AND a generation verb together
        // Casual conversation like "show me what you can do" should NOT trigger this
        $imageWords = '(image|picture|photo|illustration|artwork|portrait|wallpaper|img|pic)';
        $genVerbs = '(generate|create|draw|paint|render)';
        $patterns = [
            // "generate/create/draw/paint an image of..."
            "/\\b{$genVerbs}\\s+(?:me\\s+)?(?:a|an|the)?\\s*{$imageWords}\\b/i",
            // "make me an image/picture" (requires image word right after)
            "/\\bmake\\s+(?:me\\s+)?(?:a|an)?\\s*{$imageWords}\\b/i",
            // "draw me a cat" — only if "draw" is clearly art-related (not "draw conclusions")
            '/\b(draw|paint)\s+me\s+(?:a|an)\s+\w/i',
            // "new image/picture of..."
            "/\\b(new|another)\\s+{$imageWords}\\s+(of|with|showing)\\b/i",
            // "image of a cat" at start of message (user typing a prompt directly)
            "/^\\s*{$imageWords}\\s+(of|with|showing|depicting)\\b/i",
        ];
        $isGenIntent = false;
        foreach ($patterns as $p) {
            if (preg_match($p, $message)) { $isGenIntent = true; break; }
        }
        // Extra guard: message must be short-ish (real prompts are usually < 200 chars)
        // Long conversational messages that accidentally match are likely false positives
        if ($isGenIntent && strlen($message) > 300) {
            $isGenIntent = false;
            file_put_contents($debugLog, "  → gen intent matched but message too long (likely false positive), skipping\n", FILE_APPEND);
        }
        if (!$isGenIntent) {
            file_put_contents($debugLog, "  → no gen intent detected\n", FILE_APPEND);
            echo json_encode(['success' => true, 'has_gen' => false]);
            exit;
        }
        file_put_contents($debugLog, "  → gen intent DETECTED, extracting prompt...\n", FILE_APPEND);

        // Extract prompt — strip command-like prefixes to get the actual subject
        $prefixes = [
            '/^(?:hey\s+)?(?:kali\s*,?\s*)?(?:can you|could you|please|pls)?\s*(?:generate|create|make|draw|paint|render|produce)\s+(?:me\s+)?(?:an?\s+)?(?:new\s+)?(?:image|picture|photo|art|illustration|artwork|portrait|landscape)\s*(?:of|for|with|showing|depicting|about)?\s*/i',
            '/^(?:hey\s+)?(?:kali\s*,?\s*)?(?:generate|create|make|draw|paint|render|produce)\s+(?:me\s+)?(?:an?\s+)?(?:new\s+)?/i',
            '/^(?:hey\s+)?(?:kali\s*,?\s*)?(?:can you|could you|please|pls)?\s*(?:draw|paint|generate|create|make)\s+(?:me\s+)?(?:an?\s+)?(?:new\s+)?(?:image|picture|photo)?\s*(?:of|for|with|showing|depicting|about)?\s*/i',
            '/^(?:hey\s+)?(?:kali\s*,?\s*)/i',
        ];
        $igPrompt = $message;
        foreach ($prefixes as $p) {
            $cleaned = preg_replace($p, '', $igPrompt, 1);
            if ($cleaned !== $igPrompt && strlen(trim($cleaned)) > 2) {
                $igPrompt = trim($cleaned);
                break;
            }
        }
        // Remove trailing filler like "and show it to me", "here", "please"
        $igPrompt = preg_replace('/\s*(?:and\s+)?(?:show|display|render|put)\s+(?:it\s+)?(?:to\s+)?(?:me\s+)?(?:here|now|please|pls)?\s*$/i', '', $igPrompt);
        $igPrompt = trim($igPrompt, " \t\n\r.,;");
        // If prompt is too short or empty after cleanup, use original message
        if (strlen($igPrompt) < 3) {
            $igPrompt = $message;
        }
        file_put_contents($debugLog, "  → extracted prompt: \"$igPrompt\"\n", FILE_APPEND);

        // Call ComfyUI via kali_image_generator.py
        $igScript = WORKSPACE_PATH . '/kali_image_generator.py';
        if (!file_exists($igScript)) {
            echo json_encode(['success' => true, 'has_gen' => true, 'gen_success' => false, 'error' => 'Image generator script not found']);
            exit;
        }

        $igCmd = 'python3 ' . escapeshellarg($igScript) . ' --prompt ' . escapeshellarg($igPrompt) . ' --json 2>&1';
        file_put_contents($debugLog, "  → running: $igCmd\n", FILE_APPEND);
        $igOutput = shell_exec($igCmd);
        file_put_contents($debugLog, "  → raw output: " . substr($igOutput ?? 'NULL', 0, 500) . "\n", FILE_APPEND);
        // Extract JSON from output (script prints status lines before JSON)
        $jsonStart = strpos($igOutput ?? '', '{');
        $igJson = $jsonStart !== false ? substr($igOutput, $jsonStart) : $igOutput;
        $igResult = json_decode($igJson, true);
        file_put_contents($debugLog, "  → parsed: " . ($igResult ? 'OK success=' . ($igResult['success'] ?? 'null') : 'FAILED') . "\n", FILE_APPEND);

        if ($igResult && !empty($igResult['success']) && !empty($igResult['filepath'])) {
            // Convert absolute path to serve_image.php URL
            $absPath = $igResult['filepath'];
            // Try to make it workspace-relative for serve_image.php
            $wsRoot = dirname(__DIR__) . '/';
            if (strpos($absPath, $wsRoot) === 0) {
                $relPath = substr($absPath, strlen($wsRoot));
            } else {
                $relPath = $absPath; // fallback to absolute
            }
            $serveUrl = 'serve_image.php?path=' . urlencode($relPath);
            file_put_contents($debugLog, "  → SUCCESS! absPath=$absPath relPath=$relPath serveUrl=$serveUrl\n", FILE_APPEND);

            echo json_encode([
                'success' => true,
                'has_gen' => true,
                'gen_success' => true,
                'prompt' => $igPrompt,
                'filepath' => $serveUrl,
                'width' => $igResult['width'] ?? 1024,
                'height' => $igResult['height'] ?? 1024,
                'seed' => $igResult['seed'] ?? 0,
                'gen_time' => $igResult['generation_time'] ?? 0,
            ]);
        } else {
            echo json_encode([
                'success' => true,
                'has_gen' => true,
                'gen_success' => false,
                'error' => $igResult['error'] ?? ($igOutput ?: 'unknown error'),
            ]);
        }
        exit;
    }

    // === File generation (PDF/DOCX/XLSX) — direct, no curl to avoid single-thread blocking ===
    if ($action === 'file_generate') {
        $fileType = $input['type'] ?? 'pdf';
        $title = trim($input['title'] ?? 'Report');
        $content = trim($input['content'] ?? '');
        $data = $input['data'] ?? [];

        if (empty($content) && empty($data)) {
            echo json_encode(['success' => false, 'error' => 'No content to generate']);
            exit;
        }

        $reportsDir = __DIR__ . '/reports/';
        if (!is_dir($reportsDir)) mkdir($reportsDir, 0755, true);
        $inboxDir = '/home/kali/Desktop/inbox/Chat/';
        if (!is_dir($inboxDir)) mkdir($inboxDir, 0755, true);

        $filename = 'report_' . uniqid() . '_' . date('Ymd_His');

        try {
            switch ($fileType) {
                case 'pdf':
                    $filename .= '.pdf';
                    $pdfText = "BT\n/F1 18 Tf\n50 750 Td\n(" . addslashes($title) . ") Tj\nET\n";
                    // Split content into lines that fit on page
                    $lines = explode("\n", wordwrap(strip_tags($content), 90, "\n", true));
                    $y = 720;
                    foreach (array_slice($lines, 0, 50) as $line) {
                        $clean = addslashes(preg_replace('/[^\x20-\x7E]/', '', $line));
                        $pdfText .= "BT\n/F1 10 Tf\n50 {$y} Td\n({$clean}) Tj\nET\n";
                        $y -= 14;
                        if ($y < 50) break;
                    }
                    $pdfContent = "%PDF-1.4\n";
                    $pdfContent .= "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
                    $pdfContent .= "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
                    $pdfContent .= "3 0 obj\n<< /Type /Page /Parent 2 0 R /Resources 4 0 R /MediaBox [0 0 612 792] /Contents 5 0 R >>\nendobj\n";
                    $pdfContent .= "4 0 obj\n<< /Font << /F1 << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> >> >>\nendobj\n";
                    $pdfContent .= "5 0 obj\n<< /Length " . strlen($pdfText) . " >>\nstream\n" . $pdfText . "\nendstream\nendobj\n";
                    $pdfContent .= "xref\n0 6\n";
                    $pdfContent .= "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n0\n%%EOF";
                    file_put_contents($reportsDir . $filename, $pdfContent);
                    file_put_contents($inboxDir . $filename, $pdfContent);
                    break;

                case 'docx':
                    $filename .= '.docx';
                    $zip = new ZipArchive();
                    $zipPath = $reportsDir . $filename;
                    if ($zip->open($zipPath, ZipArchive::CREATE) !== TRUE) throw new Exception('Cannot create DOCX');
                    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
                    $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
                    $doc = '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>';
                    // Title paragraph (bold, larger)
                    $doc .= '<w:p><w:pPr><w:rPr><w:b/><w:sz w:val="32"/></w:rPr></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="32"/></w:rPr><w:t>' . htmlspecialchars($title) . '</w:t></w:r></w:p>';
                    // Content paragraphs
                    foreach (explode("\n", $content) as $para) {
                        $para = trim($para);
                        if ($para === '') { $doc .= '<w:p/>'; continue; }
                        // Strip markdown formatting
                        $para = preg_replace('/\*\*(.+?)\*\*/', '$1', $para);
                        $para = preg_replace('/\*(.+?)\*/', '$1', $para);
                        $para = preg_replace('/^#+\s*/', '', $para);
                        $para = preg_replace('/^\|.*\|$/', '', $para); // skip table rows
                        if (trim($para) === '' || preg_match('/^[-|:\s]+$/', $para)) continue;
                        $doc .= '<w:p><w:r><w:t>' . htmlspecialchars($para) . '</w:t></w:r></w:p>';
                    }
                    $doc .= '</w:body></w:document>';
                    $zip->addFromString('word/document.xml', $doc);
                    $zip->close();
                    copy($zipPath, $inboxDir . $filename);
                    break;

                case 'xlsx':
                    $filename .= '.csv'; // CSV that Excel opens
                    $fp = fopen($reportsDir . $filename, 'w');
                    fputcsv($fp, [$title]);
                    fputcsv($fp, []);
                    if (!empty($data) && is_array($data)) {
                        foreach ($data as $row) {
                            fputcsv($fp, is_array($row) ? $row : [$row]);
                        }
                    } else {
                        // Parse content lines as CSV rows
                        foreach (explode("\n", $content) as $line) {
                            $line = trim($line);
                            if (empty($line) || preg_match('/^[-|:\s]+$/', $line)) continue;
                            if (preg_match('/^\|(.+)\|$/', $line, $m)) {
                                fputcsv($fp, array_map('trim', explode('|', $m[1])));
                            } else {
                                fputcsv($fp, [$line]);
                            }
                        }
                    }
                    fclose($fp);
                    copy($reportsDir . $filename, $inboxDir . $filename);
                    break;

                default:
                    throw new Exception('Invalid file type: ' . $fileType);
            }

            echo json_encode([
                'success' => true,
                'filename' => $filename,
                'download_url' => 'download_file.php?file=' . urlencode($filename),
            ]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    // === @ Tool Runner — OSINT, Trading, Shopping, News, Pentest ===
    if ($action === 'at_tool_run') {
        $tool  = trim($input['tool']  ?? '');
        $query = trim($input['query'] ?? '');
        if (!$tool || !$query) {
            echo json_encode(['success' => false, 'error' => 'Missing tool or query']);
            exit;
        }
        $scripts = [
            'osint'    => '/home/kali/.openclaw/workspace/kali_osint.py',
            'trading'  => '/home/kali/.openclaw/workspace/kali_trading.py',
            'shopping' => '/home/kali/.openclaw/workspace/kali_shopping.py',
            'news'     => '/home/kali/.openclaw/workspace/kali_news.py',
            'pentest'  => '/home/kali/.openclaw/workspace/kali_pentest.py',
            'social'   => '/home/kali/.openclaw/workspace/kali_social.py',
        ];
        if (!isset($scripts[$tool])) {
            echo json_encode(['success' => false, 'error' => "Unknown tool: $tool"]);
            exit;
        }
        $script = $scripts[$tool];
        $cmd = sprintf('python3 %s %s 2>&1', escapeshellarg($script), escapeshellarg($query));
        // Pentest and OSINT can take longer
        $timeout = in_array($tool, ['pentest', 'osint', 'social']) ? 300 : 120;
        $output = shell_exec("timeout {$timeout} " . $cmd);

        // Clean up status file if script was killed by timeout or finished
        $statusFiles = [
            'osint' => '/tmp/kali_osint_status.json',
            'trading' => '/tmp/kali_trading_status.json',
            'shopping' => '/tmp/kali_shopping_status.json',
            'news' => '/tmp/kali_news_status.json',
            'pentest' => '/tmp/kali_pentest_status.json',
            'social' => '/tmp/kali_social_status.json',
        ];
        if (isset($statusFiles[$tool]) && file_exists($statusFiles[$tool])) {
            $status = json_decode(file_get_contents($statusFiles[$tool]), true);
            if ($status && !empty($status['running'])) {
                // Script was killed mid-run — mark as completed with partial results
                $status['running'] = false;
                $status['completed'] = true;
                $status['killed'] = true;
                $status['timestamp'] = date('c');
                file_put_contents($statusFiles[$tool], json_encode($status));
            }
        }

        if (!$output) {
            echo json_encode(['success' => false, 'error' => 'Script returned no output']);
            exit;
        }
        echo json_encode(['success' => true, 'output' => trim($output)]);
        exit;
    }

    // === Swarm Intelligence — launch background prediction ===
    if ($action === 'swarm_launch') {
        $question = trim($input['question'] ?? '');
        if (!$question) {
            echo json_encode(['success' => false, 'error' => 'No question provided']);
            exit;
        }
        // Check if swarm is enabled
        $swarmConfig = $settings['task_models']['swarm'] ?? [];
        if (empty($swarmConfig['enabled']) || empty($swarmConfig['model'])) {
            echo json_encode(['success' => false, 'error' => 'Swarm not configured. Go to Settings → Tools → Swarm Intelligence.']);
            exit;
        }

        // Read widget prefs as baseline
        $prefsFile = '/tmp/kali_swarm_prefs.json';
        $prefs = file_exists($prefsFile) ? json_decode(file_get_contents($prefsFile), true) : [];
        $agents = intval($prefs['agents'] ?? 6);
        $domain = (string)($prefs['domain'] ?? 'auto');
        $deliberate = !empty($prefs['deliberate']) ? '--deliberate' : '';
        $search = ($prefs['search'] ?? true) ? '--search' : '';

        // === Parse inline directives from the question itself ===
        // This lets Master override widget prefs on the fly by saying things
        // like "use only 6 agents" or "domain: politics" inside the prompt.
        // If the user explicitly says "N agents", we trust it over widget prefs.
        if (preg_match('/\b(?:use\s+(?:only\s+|just\s+)?|with\s+|only\s+)?(\d{1,2})\s+agents?\b/i', $question, $m)) {
            $requested = intval($m[1]);
            if ($requested >= 2 && $requested <= 24) {
                $agents = $requested;
            }
        }

        // Widget "general" ≈ user didn't really pick anything — treat as auto-detect.
        // Auto-detect is strictly better than fixed "general" because the Python
        // side runs classify_question() only when domain == 'auto'.
        if ($domain === 'general' || $domain === '' || $domain === null) {
            $domain = 'auto';
        }

        // Full allowlist of valid domain names (matches kali_swarm.py --domain choices)
        $validDomains = [
            'auto', 'general',
            'crypto', 'financial',
            'geopolitics', 'geopolitical',
            'tech', 'technology',
            'health', 'energy',
            'osint', 'political', 'politics',
            'sports', 'sport',
            'entertainment', 'movie', 'film', 'music',
            'weather', 'climate',
            'business', 'corporate',
            'science', 'space', 'research',
        ];
        if (!in_array($domain, $validDomains, true)) {
            $domain = 'auto';
        }

        $script = '/home/kali/.openclaw/workspace/kali_swarm.py';
        $cmd = sprintf(
            'python3 %s --question %s --agents %d --domain %s %s %s --bg 2>&1',
            escapeshellarg($script),
            escapeshellarg($question),
            $agents,
            escapeshellarg($domain),
            $search,
            $deliberate
        );
        $output = shell_exec($cmd);
        // Extract PID from output
        $pid = null;
        if (preg_match('/PID:\s*(\d+)/', $output, $m)) {
            $pid = intval($m[1]);
        }
        echo json_encode([
            'success'          => true,
            'output'           => trim($output),
            'pid'              => $pid,
            'resolved_agents'  => $agents,
            'resolved_domain'  => $domain,
        ]);
        exit;
    }

    // === Face ID — identify faces in an image ===
    if ($action === 'face_id') {
        // Check if Face ID is enabled
        $faceSettings = $settings['face_id'] ?? [];
        if (isset($faceSettings['enabled']) && !$faceSettings['enabled']) {
            echo json_encode(['success' => true, 'output' => '', 'command' => 'disabled']);
            exit;
        }

        $imagePath = $input['image_path'] ?? '';
        $command = $input['command'] ?? 'identify'; // identify, detect, or compare
        $fullPath = __DIR__ . '/' . $imagePath;

        if (!file_exists($fullPath)) {
            echo json_encode(['success' => false, 'error' => 'Image not found']);
            exit;
        }

        $faceScript = WORKSPACE_PATH . '/kali_face_id.py';
        if (!file_exists($faceScript)) {
            echo json_encode(['success' => false, 'error' => 'kali_face_id.py not found']);
            exit;
        }

        $cmd = 'python3 ' . escapeshellarg($faceScript) . ' ' . escapeshellarg($command) . ' --image ' . escapeshellarg($fullPath);
        // Pass tolerance from settings if identify command
        if ($command === 'identify') {
            $tolerance = floatval($faceSettings['tolerance'] ?? 0.7);
            $cmd .= ' --tolerance ' . escapeshellarg($tolerance);
        }
        $cmd .= ' 2>&1';
        $output = shell_exec($cmd) ?? '';

        echo json_encode([
            'success' => true,
            'output' => trim($output),
            'command' => $command,
        ]);
        exit;
    }

    // === Document text extraction (PDF/DOCX/XLSX/TXT) ===
    if ($action === 'doc_extract') {
        $filePath = $input['filepath'] ?? '';
        $fullPath = __DIR__ . '/' . $filePath;

        if (!file_exists($fullPath)) {
            echo json_encode(['success' => false, 'error' => 'File not found']);
            exit;
        }

        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
        $text = '';
        $method = '';

        try {
            switch ($ext) {
                case 'pdf':
                    $text = shell_exec('pdftotext ' . escapeshellarg($fullPath) . ' - 2>/dev/null') ?? '';
                    $method = 'pdftotext';
                    break;

                case 'doc':
                case 'docx':
                    $pyScript = 'import docx; d=docx.Document("' . addslashes($fullPath) . '"); print("\\n".join(p.text for p in d.paragraphs))';
                    $text = shell_exec('python3 -c ' . escapeshellarg($pyScript) . ' 2>/dev/null') ?? '';
                    $method = 'python-docx';
                    break;

                case 'xls':
                case 'xlsx':
                    $pyScript = <<<PY
import openpyxl
wb = openpyxl.load_workbook("{$fullPath}", read_only=True, data_only=True)
for ws in wb.worksheets:
    print(f"## Sheet: {ws.title}")
    for row in ws.iter_rows(values_only=True):
        print(" | ".join(str(c) if c is not None else "" for c in row))
PY;
                    $text = shell_exec('python3 -c ' . escapeshellarg($pyScript) . ' 2>/dev/null') ?? '';
                    $method = 'openpyxl';
                    break;

                case 'csv':
                    $text = file_get_contents($fullPath);
                    $method = 'raw';
                    break;

                case 'txt':
                case 'md':
                case 'json':
                case 'xml':
                case 'html':
                    $text = file_get_contents($fullPath);
                    $method = 'raw';
                    break;

                default:
                    echo json_encode(['success' => false, 'error' => 'Unsupported file type: ' . $ext]);
                    exit;
            }

            // Truncate if too large
            if (strlen($text) > 30000) {
                $text = substr($text, 0, 30000) . "\n\n[...truncated at 30KB...]";
            }

            echo json_encode([
                'success' => true,
                'text' => trim($text),
                'chars' => strlen(trim($text)),
                'tokens_est' => round(strlen(trim($text)) / 4),
                'method' => $method,
                'ext' => $ext,
            ]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    // === Document upload (save to uploads/) ===
    if ($action === 'doc_upload') {
        $fileData = $input['file_base64'] ?? '';
        $filename = $input['filename'] ?? 'document.pdf';
        if (empty($fileData)) {
            echo json_encode(['success' => false, 'error' => 'No file data']);
            exit;
        }
        $uploadDir = __DIR__ . '/uploads/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION)) ?: 'pdf';
        $saveName = 'c2_doc_' . uniqid() . '.' . $ext;
        file_put_contents($uploadDir . $saveName, base64_decode($fileData));
        echo json_encode(['success' => true, 'path' => 'uploads/' . $saveName, 'filename' => $saveName, 'original' => $filename]);
        exit;
    }

    // === Session search ===
    if ($action === 'search_sessions') {
        $query = trim($input['query'] ?? '');
        if (empty($query) || strlen($query) < 2) {
            echo json_encode(['success' => true, 'results' => []]);
            exit;
        }
        $allSessions = $sessionManager->getAllSessions();
        $results = [];
        $lowerQuery = strtolower($query);
        foreach ($allSessions as $s) {
            if (strpos($s['id'], 'c2_') !== 0) continue;
            $session = $sessionManager->getSession($s['id']);
            if (!$session) continue;
            $msgs = $session['messages'] ?? [];
            foreach ($msgs as $m) {
                $text = $m['text'] ?? $m['content'] ?? '';
                if (stripos($text, $query) !== false) {
                    // Find the matching snippet
                    $pos = stripos(strtolower($text), $lowerQuery);
                    $start = max(0, $pos - 40);
                    $snippet = ($start > 0 ? '...' : '') . substr($text, $start, 100) . (strlen($text) > $start + 100 ? '...' : '');
                    $results[] = [
                        'session_id' => $s['id'],
                        'session_title' => $s['title'],
                        'message_type' => $m['type'] ?? ($m['sender'] === 'Master' ? 'user' : 'response'),
                        'snippet' => $snippet,
                        'timestamp' => $m['timestamp'] ?? '',
                    ];
                    if (count($results) >= 20) break 2;
                }
            }
        }
        echo json_encode(['success' => true, 'results' => $results, 'count' => count($results)]);
        exit;
    }

    // === File generation intent detection (returns whether to inject instructions) ===
    if ($action === 'file_detect') {
        $message = trim($input['message'] ?? '');
        $lower = strtolower($message);

        $fileType = null;
        if (preg_match('/\b(pdf)\b/i', $message)) $fileType = 'pdf';
        elseif (preg_match('/\b(docx?|word)\b/i', $message)) $fileType = 'docx';
        elseif (preg_match('/\b(xlsx?|excel|spreadsheet)\b/i', $message)) $fileType = 'xlsx';

        if (!$fileType) {
            echo json_encode(['success' => true, 'detected' => false]);
            exit;
        }

        // Check if it's actually a generation request
        $genPatterns = [
            '/\b(generate|create|make|write|build|produce|prepare|draft)\b.{0,40}\b(report|document|file|doc|pdf|spreadsheet|excel|word)\b/i',
            '/\b(report|document|file|doc|pdf|spreadsheet|excel|word)\b.{0,20}\b(for|about|on|of|with)\b/i',
            '/\b(save|export|download)\b.{0,20}\b(as|to|in)\b.{0,10}\b(pdf|doc|word|excel|xlsx|spreadsheet)\b/i',
            '/\b(put|write)\b.{0,20}\b(in|into|to)\b.{0,10}\b(pdf|doc|word|excel|xlsx)\b/i',
        ];
        $isGenIntent = false;
        foreach ($genPatterns as $p) {
            if (preg_match($p, $message)) { $isGenIntent = true; break; }
        }

        echo json_encode([
            'success' => true,
            'detected' => $isGenIntent,
            'file_type' => $fileType,
        ]);
        exit;
    }

    if ($action === 'list_sessions') {
        echo json_encode(['success' => true, 'sessions' => $sessionManager->getAllSessions()]);
        exit;
    }

    if ($action === 'new_session') {
        $title = $input['title'] ?? null;
        $id = $sessionManager->createSession($title);
        echo json_encode(['success' => true, 'id' => $id]);
        exit;
    }

    if ($action === 'load_session') {
        $id = $input['id'] ?? '';
        $session = $sessionManager->getSession($id);
        if ($session) {
            echo json_encode(['success' => true, 'session' => $session]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Session not found']);
        }
        exit;
    }

    if ($action === 'save_message') {
        $id = $input['session_id'] ?? '';
        $msg = $input['message'] ?? null;
        if ($id && $msg) {
            $sessionManager->addMessage($id, $msg);

            // === Write to kali_memory.db for long-term memory + FTS search ===
            // Auto-create the DB on first use (fresh installs / new clones).
            ensureMemoryDb();
            $memDb = DB_MEMORY;
            if (file_exists($memDb)) {
                try {
                    $mdb = new PDO('sqlite:' . $memDb);
                    $mdb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

                    $role = ($msg['type'] ?? '') === 'user' ? 'user' : 'assistant';
                    $content = $msg['text'] ?? '';
                    $model = $msg['tokens']['model'] ?? ($role === 'assistant' ? ($default_model ?? '') : '');
                    $tokens = (int)($msg['tokens']['total'] ?? 0);
                    $sessionLabel = 'chat2:' . $id;

                    if (!empty($content)) {
                        // Ensure session exists
                        $stmt = $mdb->prepare("SELECT id FROM sessions WHERE session_key = ?");
                        $stmt->execute([$sessionLabel]);
                        $sessRow = $stmt->fetch(PDO::FETCH_ASSOC);

                        if (!$sessRow) {
                            $mdb->prepare("INSERT INTO sessions (session_key, label, channel, message_count) VALUES (?, ?, 'chat2', 0)")
                                ->execute([$sessionLabel, $sessionLabel]);
                            $sessId = (int)$mdb->lastInsertId();
                        } else {
                            $sessId = (int)$sessRow['id'];
                        }

                        // Insert message
                        $stmt = $mdb->prepare("INSERT INTO messages (session_id, role, content, model, tokens_used, metadata) VALUES (?, ?, ?, ?, ?, ?)");
                        $stmt->execute([$sessId, $role, $content, $model, $tokens ?: null, json_encode(['source' => 'chat2', 'session' => $id])]);
                        $msgId = (int)$mdb->lastInsertId();

                        // Insert into FTS index
                        $stmt = $mdb->prepare("INSERT INTO messages_fts (rowid, content, role, session_id) VALUES (?, ?, ?, ?)");
                        $stmt->execute([$msgId, $content, $role, $sessId]);

                        // Insert into unified_conversations for cross-channel history
                        $hash = md5($sessionLabel . $role . $content . date('Y-m-d H:i:s'));
                        $stmt = $mdb->prepare("INSERT OR IGNORE INTO unified_conversations (session_key, channel, role, content, timestamp, message_hash, model, tokens_used) VALUES (?, 'chat2', ?, ?, datetime('now', 'localtime'), ?, ?, ?)");
                        $stmt->execute([$sessionLabel, $role, $content, $hash, $model, $tokens ?: null]);

                        // Update session message count
                        $mdb->prepare("UPDATE sessions SET message_count = message_count + 1, updated_at = datetime('now', 'localtime') WHERE id = ?")
                            ->execute([$sessId]);
                    }
                } catch (Exception $e) {
                    // Non-fatal — don't break chat if memory write fails
                }
            }

            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Missing session_id or message']);
        }
        exit;
    }

    if ($action === 'delete_session') {
        $id = $input['id'] ?? '';
        $sessionManager->deleteSession($id);
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'rename_session') {
        $id = $input['id'] ?? '';
        $title = $input['title'] ?? '';
        $sessionManager->renameSession($id, $title);
        echo json_encode(['success' => true]);
        exit;
    }

    // === Export / Import Sessions ===

    if ($action === 'export_session') {
        $id = $input['id'] ?? '';
        $exportDir = $input['path'] ?? '';
        if (!$id || !$exportDir) {
            echo json_encode(['success' => false, 'error' => 'Missing session ID or export path']);
            exit;
        }
        $session = $sessionManager->getSession($id);
        if (!$session) {
            echo json_encode(['success' => false, 'error' => 'Session not found']);
            exit;
        }
        // Ensure directory exists
        if (!is_dir($exportDir)) @mkdir($exportDir, 0755, true);
        if (!is_dir($exportDir)) {
            echo json_encode(['success' => false, 'error' => 'Cannot create directory: ' . $exportDir]);
            exit;
        }
        $safeName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $session['title'] ?? $id);
        $filename = $safeName . '_' . date('Ymd_His') . '.json';
        $filepath = rtrim($exportDir, '/') . '/' . $filename;
        $written = file_put_contents($filepath, json_encode($session, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        if ($written === false) {
            echo json_encode(['success' => false, 'error' => 'Failed to write file']);
            exit;
        }
        // Save last export path
        _saveExportSetting('last_export_path', $exportDir);
        echo json_encode(['success' => true, 'file' => $filepath, 'size' => $written]);
        exit;
    }

    if ($action === 'export_all_sessions') {
        $exportDir = $input['path'] ?? '';
        if (!$exportDir) {
            echo json_encode(['success' => false, 'error' => 'Missing export path']);
            exit;
        }
        if (!is_dir($exportDir)) @mkdir($exportDir, 0755, true);
        if (!is_dir($exportDir)) {
            echo json_encode(['success' => false, 'error' => 'Cannot create directory: ' . $exportDir]);
            exit;
        }
        $allSessions = $sessionManager->getAllSessions();
        $exported = 0;
        $errors = [];
        foreach ($allSessions as $meta) {
            $session = $sessionManager->getSession($meta['id']);
            if (!$session) continue;
            $safeName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $session['title'] ?? $meta['id']);
            $filename = $safeName . '_' . $meta['id'] . '.json';
            $filepath = rtrim($exportDir, '/') . '/' . $filename;
            $written = file_put_contents($filepath, json_encode($session, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            if ($written !== false) $exported++;
            else $errors[] = $meta['id'];
        }
        _saveExportSetting('last_export_path', $exportDir);
        echo json_encode(['success' => true, 'exported' => $exported, 'total' => count($allSessions), 'errors' => $errors]);
        exit;
    }

    if ($action === 'import_session') {
        $filepath = $input['file'] ?? '';
        if (!$filepath || !file_exists($filepath)) {
            echo json_encode(['success' => false, 'error' => 'File not found: ' . $filepath]);
            exit;
        }
        $raw = file_get_contents($filepath);
        $data = json_decode($raw, true);
        if (!$data || !isset($data['messages']) || !is_array($data['messages'])) {
            echo json_encode(['success' => false, 'error' => 'Invalid session file — missing messages array']);
            exit;
        }
        // Create new session with imported data
        $newId = 'c2_' . uniqid();
        $title = ($data['title'] ?? basename($filepath, '.json')) . ' (imported)';
        $importData = [
            'id' => $newId,
            'title' => $title,
            'created_at' => $data['created_at'] ?? date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
            'message_count' => count($data['messages']),
            'messages' => $data['messages'],
            'project_id' => $data['project_id'] ?? null,
            'imported_from' => basename($filepath),
            'imported_at' => date('Y-m-d H:i:s'),
        ];
        $sessionManager->saveSession($newId, $importData);
        _saveExportSetting('last_import_path', dirname($filepath));
        echo json_encode(['success' => true, 'id' => $newId, 'title' => $title, 'messages' => count($data['messages'])]);
        exit;
    }

    if ($action === 'browse_folders') {
        $path = $input['path'] ?? '/home/kali';
        if (!is_dir($path)) $path = '/home/kali';
        $items = [];
        // Add parent directory
        $parent = dirname($path);
        if ($parent !== $path) {
            $items[] = ['name' => '..', 'path' => $parent, 'type' => 'parent'];
        }
        // List directories and JSON files
        $entries = @scandir($path) ?: [];
        sort($entries, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $full = $path . '/' . $entry;
            if (is_dir($full)) {
                $items[] = ['name' => $entry, 'path' => $full, 'type' => 'dir'];
            } elseif (preg_match('/\.json$/i', $entry) && is_file($full)) {
                $size = filesize($full);
                $items[] = ['name' => $entry, 'path' => $full, 'type' => 'file', 'size' => $size];
            }
        }
        echo json_encode(['success' => true, 'path' => $path, 'items' => $items]);
        exit;
    }

    if ($action === 'get_export_settings') {
        $settings = _getExportSettings();
        echo json_encode(['success' => true, 'settings' => $settings]);
        exit;
    }

    // === Projects ===
    $projectsFile = __DIR__ . '/chat_sessions/projects.json';

    if ($action === 'list_projects') {
        $projects = file_exists($projectsFile) ? json_decode(file_get_contents($projectsFile), true) : [];
        echo json_encode(['success' => true, 'projects' => $projects ?: []]);
        exit;
    }

    if ($action === 'create_project') {
        $name  = trim($input['name'] ?? '');
        $emoji = trim($input['emoji'] ?? '📁');
        $color = trim($input['color'] ?? '#4a9eff');
        if (!$name) { echo json_encode(['success' => false, 'error' => 'Name required']); exit; }
        $projects = file_exists($projectsFile) ? json_decode(file_get_contents($projectsFile), true) : [];
        $id = 'proj_' . uniqid();
        $projects[] = ['id' => $id, 'name' => $name, 'emoji' => $emoji, 'color' => $color, 'created_at' => date('Y-m-d H:i:s')];
        file_put_contents($projectsFile, json_encode($projects, JSON_PRETTY_PRINT));
        echo json_encode(['success' => true, 'id' => $id]);
        exit;
    }

    if ($action === 'rename_project') {
        $id   = $input['id'] ?? '';
        $name = trim($input['name'] ?? '');
        if (!$id || !$name) { echo json_encode(['success' => false]); exit; }
        $projects = file_exists($projectsFile) ? json_decode(file_get_contents($projectsFile), true) : [];
        foreach ($projects as &$p) { if ($p['id'] === $id) { $p['name'] = $name; break; } }
        file_put_contents($projectsFile, json_encode($projects, JSON_PRETTY_PRINT));
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'delete_project') {
        $id = $input['id'] ?? '';
        $projects = file_exists($projectsFile) ? json_decode(file_get_contents($projectsFile), true) : [];
        $projects = array_values(array_filter($projects, fn($p) => $p['id'] !== $id));
        file_put_contents($projectsFile, json_encode($projects, JSON_PRETTY_PRINT));
        // Unassign sessions from this project
        $files = glob(__DIR__ . '/chat_sessions/c2_*.json');
        foreach ($files as $f) {
            $s = json_decode(file_get_contents($f), true);
            if (($s['project_id'] ?? '') === $id) {
                $s['project_id'] = null;
                file_put_contents($f, json_encode($s, JSON_PRETTY_PRINT));
            }
        }
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'assign_project') {
        $sessionId = $input['session_id'] ?? '';
        $projectId = $input['project_id'] ?? null; // null = unassign
        $session = $sessionManager->getSession($sessionId);
        if ($session) {
            $session['project_id'] = $projectId ?: null;
            $sessionManager->saveSession($sessionId, $session);
        }
        echo json_encode(['success' => true]);
        exit;
    }

    // === Proactive message polling — checks for new push messages in current session ===
    if ($action === 'check_proactive') {
        $session_id = $input['session_id'] ?? '';
        $last_count = (int)($input['last_count'] ?? 0);
        $result = ['success' => true, 'new_messages' => [], 'inbox' => []];

        // Check if session has new messages since last_count
        if ($session_id) {
            $session = $sessionManager->getSession($session_id);
            if ($session) {
                $msgs = $session['messages'] ?? [];
                $current_count = count($msgs);
                if ($current_count > $last_count) {
                    // Return only new messages (push messages from Kali)
                    $new = array_slice($msgs, $last_count);
                    foreach ($new as $m) {
                        // Only return Kali's push messages (not user messages we already know about)
                        if (isset($m['id']) && strpos($m['id'], 'kali-push-') === 0) {
                            $result['new_messages'][] = $m;
                        }
                    }
                }
                $result['message_count'] = $current_count;
            }
        }

        // Check proactive inbox (cross-session notifications)
        $memDb = DB_MEMORY;
        if (file_exists($memDb)) {
            try {
                $db = new PDO('sqlite:' . $memDb);
                $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

                // Check if table exists
                $check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='kali_proactive_inbox'");
                if ($check->fetch()) {
                    $stmt = $db->prepare(
                        "SELECT id, message, source, source_id, target_session, created_at
                         FROM kali_proactive_inbox
                         WHERE read = 0 AND dismissed = 0
                         ORDER BY created_at DESC LIMIT 10"
                    );
                    $stmt->execute();
                    $result['inbox'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
                }

                // Also get task queue status
                $check2 = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='kali_task_queue'");
                if ($check2->fetch()) {
                    $active = $db->query(
                        "SELECT COUNT(*) as c FROM kali_task_queue WHERE status IN ('pending', 'in_progress')"
                    )->fetch(PDO::FETCH_ASSOC);
                    $result['active_tasks'] = (int)($active['c'] ?? 0);
                }
            } catch (Exception $e) {
                // Non-fatal
            }
        }

        echo json_encode($result);
        exit;
    }

    // === Mark inbox message as read ===
    if ($action === 'inbox_read') {
        $msg_id = (int)($input['id'] ?? 0);
        $memDb = DB_MEMORY;
        if ($msg_id && file_exists($memDb)) {
            try {
                $db = new PDO('sqlite:' . $memDb);
                $db->exec("UPDATE kali_proactive_inbox SET read = 1, read_at = datetime('now', 'localtime') WHERE id = $msg_id");
            } catch (Exception $e) {}
        }
        echo json_encode(['success' => true]);
        exit;
    }

    // === Dismiss inbox notification ===
    if ($action === 'inbox_dismiss') {
        $msg_id = (int)($input['id'] ?? 0);
        $memDb = DB_MEMORY;
        if ($msg_id && file_exists($memDb)) {
            try {
                $db = new PDO('sqlite:' . $memDb);
                $db->exec("UPDATE kali_proactive_inbox SET dismissed = 1 WHERE id = $msg_id");
            } catch (Exception $e) {}
        }
        echo json_encode(['success' => true]);
        exit;
    }

    // === Dismiss proactive message (from chat bubble dismiss button) ===
    if ($action === 'dismiss_proactive') {
        $msg_id = (int)($input['msg_id'] ?? 0);
        $memDb = DB_MEMORY;
        if ($msg_id && file_exists($memDb)) {
            try {
                $db = new PDO('sqlite:' . $memDb);
                $db->exec("UPDATE kali_proactive_inbox SET dismissed = 1, read = 1 WHERE id = $msg_id");
            } catch (Exception $e) {}
        }
        echo json_encode(['success' => true]);
        exit;
    }

    // === Delete a single message from session file ===
    if ($action === 'delete_message') {
        $session_id = trim($input['session_id'] ?? '');
        $snippet    = trim($input['text_snippet'] ?? '');
        if (empty($session_id) || empty($snippet)) {
            echo json_encode(['success' => false, 'error' => 'missing params']); exit;
        }
        $session = $sessionManager->getSession($session_id);
        if (!$session) { echo json_encode(['success' => false, 'error' => 'session not found']); exit; }

        // 1. Remove from session JSON file
        $messages = $session['messages'] ?? [];
        $filtered = array_values(array_filter($messages, function($m) use ($snippet) {
            $text = strip_tags($m['text'] ?? $m['content'] ?? '');
            $needle = substr($snippet, 0, 120);
            return strpos(substr($text, 0, 400), $needle) === false;
        }));

        $session['messages'] = $filtered;
        $sessionManager->saveSession($session_id, $session);
        $removedFromJson = count($messages) - count($filtered);

        // 2. Remove from SQL databases (messages, messages_fts, unified_conversations, conversation_memories)
        $removedFromSql = 0;
        $memDb = DB_MEMORY;
        if (file_exists($memDb)) {
            try {
                $mdb = new PDO('sqlite:' . $memDb);
                $mdb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $sessionLabel = 'chat2:' . $session_id;
                $searchSnippet = substr($snippet, 0, 120);

                // Find matching message IDs in messages table
                $stmt = $mdb->prepare("SELECT id FROM messages WHERE session_id IN (SELECT id FROM sessions WHERE session_key = ?) AND content LIKE ?");
                $stmt->execute([$sessionLabel, '%' . $searchSnippet . '%']);
                $msgIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

                if ($msgIds) {
                    $placeholders = implode(',', array_fill(0, count($msgIds), '?'));

                    // Delete from messages_fts
                    $mdb->prepare("DELETE FROM messages_fts WHERE rowid IN ($placeholders)")->execute($msgIds);

                    // Delete from messages
                    $mdb->prepare("DELETE FROM messages WHERE id IN ($placeholders)")->execute($msgIds);

                    $removedFromSql += count($msgIds);
                }

                // Delete from unified_conversations
                $stmt = $mdb->prepare("DELETE FROM unified_conversations WHERE session_key = ? AND content LIKE ?");
                $stmt->execute([$sessionLabel, '%' . $searchSnippet . '%']);
                $removedFromSql += $stmt->rowCount();

                // Delete from conversation_memories where the source matches
                $stmt = $mdb->prepare("DELETE FROM conversation_memories WHERE session_id = ? AND source_user LIKE ?");
                $stmt->execute([$sessionLabel, '%' . $searchSnippet . '%']);

            } catch (Exception $e) {
                // Non-fatal — session file deletion already succeeded
            }
        }

        echo json_encode(['success' => true, 'removed_json' => $removedFromJson, 'removed_sql' => $removedFromSql]);
        exit;
    }

    // === Task list — running + history ===
    if ($action === 'task_list') {
        $memDb = DB_MEMORY;
        $result = ['success' => true, 'running' => [], 'history' => []];
        if (file_exists($memDb)) {
            try {
                $db = new PDO('sqlite:' . $memDb);
                $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='kali_task_queue'");
                if ($check->fetch()) {
                    // Running tasks
                    $stmt = $db->query("SELECT task_id, description, status, progress, created_at, note FROM kali_task_queue WHERE status IN ('pending','in_progress') ORDER BY created_at DESC LIMIT 20");
                    $result['running'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    // History (last 30 completed/failed)
                    $stmt = $db->query("SELECT task_id, description, status, result, created_at, completed_at FROM kali_task_queue WHERE status IN ('done','failed') ORDER BY completed_at DESC LIMIT 30");
                    $result['history'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
                }
            } catch (Exception $e) {}
        }
        echo json_encode($result);
        exit;
    }

    // === Extract and save memories from conversation ===
    if ($action === 'extract_memories') {
        $userMsg = trim($input['user_message'] ?? '');
        $kaliMsg = trim($input['kali_message'] ?? '');
        $sessionId = $input['session_id'] ?? '';
        $memDb = DB_MEMORY;
        $saved = 0;

        if (!empty($userMsg) && file_exists($memDb)) {
            try {
                $mdb = new PDO('sqlite:' . $memDb);
                $mdb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

                $facts = [];

                // Pattern 1: "remember that X", "memorize X", "save that X", "don't forget X"
                if (preg_match('/(?:remember|memorize|save|store|note|don\'?t forget)\s+(?:that\s+)?(.{10,200})/i', $userMsg, $m)) {
                    $facts[] = ['content' => trim($m[1], ' .!'), 'category' => 'preference', 'importance' => 9];
                }

                // Pattern 2: "my X is Y" / "I am X" / "I have X" / "I live X" / "I work X"
                if (preg_match('/\b(?:my|i\'?m|i am|i have|i live|i work|i like|i prefer|i want|i need|i use)\b.{5,200}/i', $userMsg, $m)) {
                    $fact = trim($m[0], ' .!');
                    if (!preg_match('/\?$/', $fact)) {
                        $facts[] = ['content' => $fact, 'category' => 'personal_fact', 'importance' => 7];
                    }
                }

                // Pattern 3: Direct instructions — "always X", "never X", "from now on X"
                if (preg_match('/(?:always|never|from now on|going forward|make sure you|whenever)\s+(.{10,200})/i', $userMsg, $m)) {
                    $facts[] = ['content' => trim($m[0], ' .!'), 'category' => 'preference', 'importance' => 8];
                }

                // Pattern 4: "X is at Y" / "X is located at Y" / "X folder is Y" / "the password is X"
                if (preg_match('/(?:is (?:at|located|in|on)|folder is|path is|password is|address is|ip is|port is)\s+(.{3,200})/i', $userMsg, $m)) {
                    $facts[] = ['content' => trim(preg_replace('/^.*?\b(is\s+)/i', '', $userMsg), ' .!'), 'category' => 'personal_fact', 'importance' => 7];
                }

                // Pattern 5: Kali confirms storing something — extract from her response
                // e.g. "Stored. Master's Vehicle: Honda Civic 2020"
                if (!empty($kaliMsg) && preg_match('/(?:stored|saved|memorized|noted|recorded|committed to memory)/i', $kaliMsg)) {
                    // Extract key-value pairs from Kali's confirmation
                    if (preg_match_all('/\*\*([^*]+?):\*\*\s*(.{2,100})/i', $kaliMsg, $kvMatches, PREG_SET_ORDER)) {
                        foreach ($kvMatches as $kv) {
                            $key = trim($kv[1]);
                            $val = trim($kv[2]);
                            // Skip generic labels
                            if (preg_match('/^(status|result|action|note)$/i', $key)) continue;
                            $facts[] = ['content' => "{$key}: {$val}", 'category' => 'personal_fact', 'importance' => 8];
                        }
                    }
                }

                // Pattern 6: Explicit paths/locations — "/home/...", "~/Desktop/..."
                if (preg_match('/((?:\/home\/|~\/|\/mnt\/|\/var\/|\/etc\/)\S{5,150})/i', $userMsg, $m)) {
                    $facts[] = ['content' => trim($userMsg), 'category' => 'personal_fact', 'importance' => 7];
                }

                // Deduplicate and save
                $inserted = [];
                foreach ($facts as $fact) {
                    $content = $fact['content'];
                    // Skip very short or duplicate
                    if (strlen($content) < 10 || isset($inserted[$content])) continue;
                    // Skip if already exists (exact match)
                    $check = $mdb->prepare("SELECT id FROM conversation_memories WHERE content = ? LIMIT 1");
                    $check->execute([$content]);
                    if ($check->fetch()) continue;

                    $stmt = $mdb->prepare("INSERT INTO conversation_memories (session_id, category, content, source_user, importance) VALUES (?, ?, ?, ?, ?)");
                    $stmt->execute([$sessionId, $fact['category'], $content, $userMsg, $fact['importance']]);
                    $memId = (int)$mdb->lastInsertId();

                    // Also insert into FTS
                    $checkFts = $mdb->query("SELECT name FROM sqlite_master WHERE type='table' AND name='conversation_memories_fts'");
                    if ($checkFts->fetch()) {
                        $mdb->prepare("INSERT INTO conversation_memories_fts (rowid, content, category) VALUES (?, ?, ?)")
                            ->execute([$memId, $content, $fact['category']]);
                    }

                    $inserted[$content] = true;
                    $saved++;
                }
            } catch (Exception $e) {
                // Non-fatal
            }
        }

        echo json_encode(['success' => true, 'saved' => $saved]);
        exit;
    }

    echo json_encode(['success' => false, 'error' => 'Unknown action']);
    exit;
}

require_once 'includes/header.php';
?>

<style>
/* === Chat2 Layout === */
.chat2-wrap {
    display: flex;
    height: calc(100vh - 100px);
    gap: 0;
    background: var(--bg-primary);
    border-radius: var(--radius);
    overflow: hidden;
    border: 1px solid var(--border);
}

/* ── Full-width override for chat2 — break out of .container max-width ── */
.container:has(.chat2-wrap) {
    max-width: 100% !important;
    padding: 0 8px !important;
}
.page-content:has(.chat2-wrap) {
    padding: 0 !important;
}

/* ==================== WIDGET CANVAS ==================== */
#widgetCanvasLayer {
    position: fixed;
    inset: 0;
    pointer-events: none;
    z-index: 900;
}
.kali-widget {
    position: fixed;
    pointer-events: all;
    background: #12151f;
    border: 1px solid rgba(167,139,250,0.35);
    border-radius: 10px;
    box-shadow: 0 8px 40px rgba(0,0,0,0.6), 0 0 0 1px rgba(167,139,250,0.1);
    display: flex;
    flex-direction: column;
    min-width: 320px;
    max-width: 90vw;
    max-height: 85vh;
    overflow: hidden;
    animation: widgetIn 0.2s ease;
    resize: both;
}
@keyframes widgetIn {
    from { opacity: 0; transform: scale(0.94) translateY(8px); }
    to   { opacity: 1; transform: scale(1) translateY(0); }
}
.kali-widget-header {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 12px;
    background: rgba(167,139,250,0.08);
    border-bottom: 1px solid rgba(167,139,250,0.2);
    cursor: grab;
    user-select: none;
    flex-shrink: 0;
}
.kali-widget-header:active { cursor: grabbing; }
.kali-widget-icon { font-size: 0.9rem; }
.kali-widget-title {
    flex: 1;
    font-size: 0.8rem;
    font-weight: 600;
    color: #a78bfa;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.kali-widget-close {
    background: none;
    border: none;
    color: var(--text-muted);
    cursor: pointer;
    font-size: 1rem;
    padding: 2px 6px;
    border-radius: 4px;
    line-height: 1;
}
.kali-widget-close:hover { background: rgba(239,68,68,0.15); color: #ef4444; }
.kali-widget-body {
    flex: 1;
    overflow: auto;
    min-height: 0;
}

/* Timer widget */
.widget-timer {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 28px 24px;
    gap: 16px;
}
.widget-timer-display {
    font-size: 3rem;
    font-weight: 700;
    font-family: var(--mono);
    color: #a78bfa;
    letter-spacing: 2px;
    text-shadow: 0 0 20px rgba(167,139,250,0.4);
}
.widget-timer-display.done { color: var(--accent); text-shadow: 0 0 20px var(--accent-glow); }
.widget-timer-label { font-size: 0.8rem; color: var(--text-muted); }
.widget-timer-controls { display: flex; gap: 8px; }
.widget-timer-btn {
    padding: 6px 16px;
    border-radius: 6px;
    border: 1px solid rgba(167,139,250,0.3);
    background: rgba(167,139,250,0.1);
    color: #a78bfa;
    cursor: pointer;
    font-size: 0.8rem;
}
.widget-timer-btn:hover { background: rgba(167,139,250,0.2); }

/* HTML widget */
.widget-html-frame {
    width: 100%;
    height: 100%;
    min-height: 300px;
    border: none;
    background: #fff;
}

/* Code widget */
.widget-code-body { padding: 0; position: relative; }
.widget-code-body pre {
    margin: 0;
    padding: 16px;
    font-size: 0.78rem;
    overflow: auto;
    max-height: 400px;
    background: #0d1117;
}
.widget-code-run {
    position: absolute;
    top: 8px;
    right: 8px;
    padding: 4px 12px;
    border-radius: 5px;
    border: 1px solid var(--accent-glow);
    background: var(--green-dim);
    color: var(--accent);
    cursor: pointer;
    font-size: 0.75rem;
}
.widget-code-run:hover { background: var(--accent-glow); }
.widget-code-output {
    padding: 10px 16px;
    font-family: var(--mono);
    font-size: 0.75rem;
    color: #e5e7eb;
    background: #080b10;
    border-top: 1px solid var(--border);
    max-height: 200px;
    overflow: auto;
    white-space: pre-wrap;
}

/* Live output widget */
.widget-live-output {
    padding: 10px 14px;
    font-family: var(--mono);
    font-size: 0.73rem;
    color: #e5e7eb;
    white-space: pre-wrap;
    word-break: break-all;
    min-height: 200px;
    max-height: 400px;
    overflow-y: auto;
    background: #080b10;
}
.widget-live-cursor {
    display: inline-block;
    width: 7px;
    height: 13px;
    background: var(--accent);
    animation: blink 1s step-end infinite;
    vertical-align: text-bottom;
    margin-left: 2px;
}
@keyframes blink { 50% { opacity: 0; } }

/* ==================== END WIDGET CANVAS ==================== */

/* --- Left Panel: Terminal --- */
.chat2-terminal {
    width: 320px;
    min-width: 0;
    background: #0a0d12;
    border-right: 1px solid var(--border);
    display: flex;
    flex-direction: column;
    transition: width 0.25s ease;
    overflow: hidden;
}
.chat2-terminal.collapsed {
    width: 0;
    border-right: none;
}

.chat2-terminal-header {
    padding: 10px 14px;
    font-size: 0.78rem;
    font-weight: 600;
    color: var(--accent);
    background: var(--accent-dim);
    border-bottom: 1px solid var(--border);
    font-family: var(--mono);
    display: flex;
    align-items: center;
    gap: 6px;
    white-space: nowrap;
}

.panel-pin {
    margin-left: auto;
    width: 24px;
    height: 24px;
    border: none;
    background: none;
    color: var(--text-muted);
    font-size: 0.85rem;
    cursor: pointer;
    border-radius: 4px;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: background 0.15s, color 0.15s;
    flex-shrink: 0;
}
.panel-pin:hover { background: rgba(255,255,255,0.08); color: var(--text-primary); }
.panel-pin.pinned { color: var(--accent); }

.panel-toggle {
    width: 28px;
    height: 28px;
    border: 1px solid var(--border);
    background: var(--bg-card);
    color: var(--text-muted);
    font-size: 0.75rem;
    cursor: pointer;
    border-radius: 6px;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: background 0.15s, color 0.15s;
    flex-shrink: 0;
}
.panel-toggle:hover { background: var(--bg-card-hover); color: var(--text-primary); }

.chat2-terminal-body {
    flex: 1;
    overflow-y: auto;
    padding: 10px;
    font-family: var(--mono);
    font-size: 0.75rem;
    line-height: 1.6;
    color: #ffffff;
}

.term-line {
    padding: 2px 0;
    word-break: break-all;
}
.term-line.cmd { color: var(--accent); }
.term-line.info { color: var(--blue); }
.term-line.warn { color: var(--gold); }
.term-line.err { color: var(--red); }
.term-line.dim { color: #e5e7eb; }

/* --- Right Area: Messages + Thinking + Input --- */
.chat2-right {
    flex: 1;
    display: flex;
    flex-direction: column;
    min-width: 0;
}

/* --- Top bar with model selector --- */
.chat2-topbar {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 14px;
    background: var(--bg-secondary);
    border-bottom: 1px solid var(--border);
    flex-wrap: wrap;
}

.chat2-topbar select, .chat2-topbar button {
    padding: 5px 10px;
    border-radius: var(--radius-sm);
    border: 1px solid var(--border);
    background: var(--bg-input);
    color: var(--text-primary);
    font-size: 0.78rem;
    font-family: var(--mono);
    text-overflow: ellipsis;
    overflow: hidden;
}
}

.chat2-topbar button {
    background: var(--accent);
    color: var(--bg-primary);
    font-weight: 600;
    cursor: pointer;
    font-family: var(--font);
}
.chat2-topbar button:hover { opacity: 0.85; }

.chat2-topbar .model-info {
    margin-left: auto;
    font-size: 0.72rem;
    color: var(--text-muted);
    font-family: var(--mono);
}

/* --- Middle: Messages + Thinking split --- */
.chat2-middle {
    flex: 1;
    display: flex;
    overflow: hidden;
}

/* --- Messages panel --- */
.chat2-messages {
    flex: 1;
    overflow-y: auto;
    padding: 16px;
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.msg {
    max-width: 85%;
    padding: 10px 14px;
    border-radius: 12px;
    font-size: 1.05rem;
    line-height: 1.65;
    word-wrap: break-word;
    position: relative;
}

.msg.user {
    align-self: flex-end;
    background: linear-gradient(135deg, #1a3a5c, #1a2d4a);
    border: 1px solid rgba(0,212,255,0.2);
    color: var(--text-primary);
    border-bottom-right-radius: 4px;
}

.msg.assistant {
    align-self: flex-start;
    background: var(--bg-card);
    border: 1px solid var(--border);
    color: var(--text-primary);
    border-bottom-left-radius: 4px;
}

.msg .msg-meta {
    font-size: 0.68rem;
    color: var(--text-muted);
    margin-top: 6px;
    font-family: var(--mono);
}

.task-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 2px 10px;
    border-radius: 12px;
    font-size: 0.68rem;
    font-family: var(--mono);
    font-weight: 600;
    margin-left: 8px;
    vertical-align: middle;
}
.task-badge.vision { background: rgba(167,139,250,0.15); color: #a78bfa; border: 1px solid rgba(167,139,250,0.3); }
.task-badge.coding { background: rgba(16,185,129,0.15); color: #10b981; border: 1px solid rgba(16,185,129,0.3); }
.task-badge.tool   { background: rgba(249,115,22,0.15); color: #f97316; border: 1px solid rgba(249,115,22,0.3); }
.task-badge.custom { background: rgba(59,130,246,0.15); color: #3b82f6; border: 1px solid rgba(59,130,246,0.3); }
.task-badge.imagegen { background: rgba(236,72,153,0.15); color: #ec4899; border: 1px solid rgba(236,72,153,0.3); }
.task-badge.whisper  { background: rgba(251,191,36,0.15); color: #fbbf24; border: 1px solid rgba(251,191,36,0.3); }
.task-badge.voice    { background: rgba(56,189,248,0.15); color: #38bdf8; border: 1px solid rgba(56,189,248,0.3); }

.msg .msg-time {
    font-size: 0.67rem;
    color: var(--text-muted);
    margin-bottom: 4px;
    font-family: var(--mono);
    opacity: 0.7;
}

.msg pre {
    background: #0a0d12;
    padding: 8px 10px;
    border-radius: 6px;
    overflow-x: auto;
    font-size: 0.8rem;
    margin: 6px 0;
    border: 1px solid var(--border);
}

.msg code {
    font-family: var(--mono);
    font-size: 0.82rem;
}

/* Typing indicator */
.typing-dots {
    display: inline-flex;
    gap: 4px;
    padding: 10px 14px;
    align-self: flex-start;
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: 12px;
    border-bottom-left-radius: 4px;
}
.typing-dots span {
    width: 7px; height: 7px;
    background: var(--text-muted);
    border-radius: 50%;
    animation: dotBounce 1.4s infinite ease-in-out both;
}
.typing-dots span:nth-child(1) { animation-delay: 0s; }
.typing-dots span:nth-child(2) { animation-delay: 0.2s; }
.typing-dots span:nth-child(3) { animation-delay: 0.4s; }
@keyframes dotBounce {
    0%, 80%, 100% { transform: scale(0.6); opacity: 0.4; }
    40% { transform: scale(1); opacity: 1; }
}
.typing-timer {
    width: auto !important;
    height: auto !important;
    background: none !important;
    border-radius: 0 !important;
    animation: none !important;
    font-family: var(--mono);
    font-size: 0.75rem;
    color: var(--text-muted);
    margin-left: 6px;
    opacity: 1 !important;
}

/* Execution progress banner */
.exec-banner {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 12px 18px;
    margin: 6px 0;
    background: var(--accent-dim);
    border: 1px solid var(--green-dim);
    border-radius: 10px;
    font-size: 0.82rem;
    color: var(--text-muted);
    font-family: var(--mono);
    transition: all 0.3s ease;
}
.exec-banner.long-running {
    background: var(--accent-dim);
    border-color: var(--accent-glow);
    animation: execPulse 2s ease-in-out infinite;
}
.exec-banner .exec-spinner {
    width: 16px; height: 16px;
    border: 2px solid var(--accent-glow);
    border-top-color: var(--accent);
    border-radius: 50%;
    animation: execSpin 0.8s linear infinite;
    flex-shrink: 0;
}
.exec-banner .exec-label { color: var(--accent); font-weight: 600; }
.exec-banner .exec-cmd { color: var(--text-secondary); max-width: 400px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.exec-banner .exec-timer {
    color: var(--accent);
    margin-left: auto;
    font-weight: 600;
    font-size: 0.85rem;
    min-width: 60px;
    text-align: right;
}
.exec-banner .exec-eta {
    color: var(--text-muted);
    font-size: 0.75rem;
    margin-left: 6px;
}
@keyframes execSpin { to { transform: rotate(360deg); } }
@keyframes execPulse {
    0%, 100% { box-shadow: 0 0 0 0 rgba(0,212,255,0); }
    50% { box-shadow: 0 0 12px 2px var(--green-dim); }
}

/* --- Thinking panel --- */
.chat2-thinking {
    width: 480px;
    min-width: 0;
    background: rgba(167,139,250,0.03);
    border-left: 1px solid var(--border);
    display: flex;
    flex-direction: column;
    transition: width 0.25s ease;
    overflow: hidden;
}
.chat2-thinking.collapsed {
    width: 0;
    border-left: none;
}

.chat2-thinking-header {
    padding: 10px 14px;
    font-size: 0.78rem;
    font-weight: 600;
    color: var(--purple);
    background: rgba(167,139,250,0.06);
    border-bottom: 1px solid var(--border);
    display: flex;
    align-items: center;
    gap: 6px;
}

.chat2-thinking-body {
    flex: 1;
    overflow-y: auto;
    padding: 10px;
    font-size: 0.78rem;
    line-height: 1.7;
    color: var(--text-secondary);
}

.thinking-entry {
    padding: 10px 12px;
    margin-bottom: 10px;
    background: rgba(167,139,250,0.05);
    border-radius: 8px;
    border-left: 3px solid var(--purple);
}
.thinking-entry .think-time {
    font-size: 0.65rem;
    color: var(--purple);
    margin-bottom: 8px;
    font-family: var(--mono);
    opacity: 0.85;
    display: flex;
    align-items: center;
    gap: 4px;
    border-bottom: 1px solid rgba(167,139,250,0.15);
    padding-bottom: 6px;
}
.thinking-entry .think-body {
    font-family: var(--sans, sans-serif);
    white-space: normal;
}
.thinking-entry .think-body p {
    margin: 0 0 6px 0;
}
.thinking-entry .think-body ul, .thinking-entry .think-body ol {
    margin: 4px 0 6px 0;
    padding-left: 18px;
}
.thinking-entry .think-body li {
    margin-bottom: 3px;
}
.thinking-entry .think-body strong {
    color: var(--purple);
    font-weight: 600;
}
.thinking-entry .think-body em {
    color: var(--text-secondary);
    font-style: italic;
}
.thinking-entry .think-body code {
    background: rgba(167,139,250,0.12);
    border-radius: 3px;
    padding: 1px 5px;
    font-family: var(--mono);
    font-size: 0.75rem;
    color: #c4b5fd;
}
.thinking-entry .think-body .think-section {
    font-weight: 600;
    color: var(--purple);
    margin: 8px 0 3px 0;
    font-size: 0.75rem;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    opacity: 0.8;
}

/* --- Bottom: Input bar --- */
.chat2-yt-banner {
    display: none; align-items: center; gap: 10px;
    padding: 8px 16px; background: rgba(239,68,68,0.08);
    border: 1px solid rgba(239,68,68,0.25); border-radius: 8px;
    margin: 0 0 6px 0; font-size: 0.82rem; color: #fca5a5;
}
.chat2-yt-banner.active { display: flex; }
.chat2-yt-banner .yt-text { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 500; }
.chat2-yt-banner .yt-btn {
    padding: 5px 14px; border-radius: 6px; border: none;
    font-size: 0.78rem; font-weight: 600; cursor: pointer; white-space: nowrap;
}
.chat2-yt-banner .yt-btn-go { background: #ef4444; color: white; }
.chat2-yt-banner .yt-btn-go:hover { background: #dc2626; }
.chat2-yt-banner .yt-btn-go:disabled { opacity: 0.6; cursor: not-allowed; }
.chat2-yt-banner .yt-btn-x { background: transparent; color: #f87171; font-size: 1rem; padding: 2px 8px; }
.chat2-input-bar {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 10px 14px;
    background: var(--bg-secondary);
    border-top: 1px solid var(--border);
}

.chat2-input-bar textarea {
    flex: 1;
    padding: 10px 14px;
    border-radius: 10px;
    border: 1px solid var(--border);
    background: var(--bg-input);
    color: var(--text-primary);
    font-size: 0.88rem;
    font-family: var(--font);
    resize: none;
    min-height: 42px;
    max-height: 120px;
    line-height: 1.4;
    outline: none;
    transition: border-color 0.2s;
}
.chat2-input-bar textarea:focus {
    border-color: var(--accent);
}
.chat2-input-bar textarea::placeholder {
    color: var(--text-muted);
}

.chat2-send-btn {
    width: 42px;
    height: 42px;
    border-radius: 50%;
    border: none;
    background: var(--accent);
    color: var(--bg-primary);
    font-size: 1.1rem;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: opacity 0.2s, transform 0.1s;
    flex-shrink: 0;
}
.chat2-send-btn:hover { opacity: 0.85; }
.chat2-send-btn:active { transform: scale(0.95); }
.chat2-send-btn:disabled { opacity: 0.4; cursor: not-allowed; }

.chat2-stop-btn {
    background: #ef4444;
    color: #fff;
    font-size: 0.85rem;
}
.chat2-stop-btn:hover { opacity: 0.85; background: #dc2626; }

.chat2-action-btn {
    width: 36px;
    height: 36px;
    border-radius: 50%;
    border: 1px solid var(--border);
    background: var(--bg-card);
    color: var(--text-muted);
    font-size: 0.9rem;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: background 0.15s, color 0.15s, border-color 0.15s;
    flex-shrink: 0;
    position: relative;
}
.chat2-action-btn:hover { background: var(--bg-card-hover); color: var(--text-primary); border-color: var(--text-muted); }
.chat2-action-btn.active { color: var(--accent); border-color: var(--accent); background: var(--accent-dim); }
.chat2-action-btn.recording { color: var(--red); border-color: var(--red); background: rgba(239,68,68,0.1); animation: pulse-rec 1s infinite; }
@keyframes pulse-rec { 0%,100% { box-shadow: 0 0 0 0 rgba(239,68,68,0.3); } 50% { box-shadow: 0 0 0 6px rgba(239,68,68,0); } }

.chat2-input-wrap {
    flex: 1;
    position: relative;
    display: flex;
    align-items: center;
}
.chat2-input-wrap textarea {
    width: 100%;
    padding: 10px 40px 10px 14px;
    border-radius: 10px;
    border: 1px solid var(--border);
    background: var(--bg-input);
    color: var(--text-primary);
    font-size: 0.88rem;
    font-family: var(--font);
    resize: none;
    min-height: 42px;
    max-height: 120px;
    line-height: 1.4;
    outline: none;
    transition: border-color 0.2s;
}
.chat2-input-wrap textarea:focus { border-color: var(--accent); }
.chat2-input-wrap textarea::placeholder { color: var(--text-muted); }
.chat2-attach-btn {
    position: absolute;
    right: 8px;
    top: 50%;
    transform: translateY(-50%);
    width: 28px;
    height: 28px;
    border: none;
    background: none;
    color: var(--text-muted);
    font-size: 0.9rem;
    cursor: pointer;
    border-radius: 4px;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: color 0.15s, background 0.15s;
}
.chat2-attach-btn:hover { color: var(--text-primary); background: rgba(255,255,255,0.06); }

/* Image preview */
.chat2-image-preview {
    padding: 6px 14px;
    background: var(--bg-secondary);
    border-top: 1px solid var(--border);
    display: flex;
    align-items: center;
    gap: 8px;
}
.chat2-image-preview img {
    width: 48px;
    height: 48px;
    object-fit: cover;
    border-radius: 6px;
    border: 1px solid var(--border);
}
.chat2-image-preview .remove-img {
    font-size: 0.75rem;
    color: var(--red);
    cursor: pointer;
    padding: 2px 6px;
    border-radius: 4px;
}

/* Scrollbar styling */
.chat2-messages::-webkit-scrollbar,
.chat2-terminal-body::-webkit-scrollbar,
.chat2-thinking-body::-webkit-scrollbar {
    width: 5px;
}
.chat2-messages::-webkit-scrollbar-thumb,
.chat2-terminal-body::-webkit-scrollbar-thumb,
.chat2-thinking-body::-webkit-scrollbar-thumb {
    background: rgba(255,255,255,0.1);
    border-radius: 3px;
}

/* Responsive */
@media (max-width: 900px) {
    .chat2-terminal { display: none; }
    .chat2-thinking { display: none; }
}

/* Inline images in messages */
.msg img {
    max-width: 100%;
    border-radius: 8px;
    cursor: pointer;
    transition: opacity 0.15s;
}
.msg img:hover { opacity: 0.9; }

/* Streaming content */
.msg-stream-content {
    min-height: 1.2em;
}

/* Follow-up suggestion buttons */
.followup-buttons {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: 8px;
    padding-top: 8px;
    border-top: 1px solid rgba(255,255,255,0.06);
}
.followup-btn {
    padding: 5px 12px;
    border-radius: 16px;
    border: 1px solid var(--border-accent);
    background: var(--accent-dim);
    color: var(--accent);
    font-size: 0.75rem;
    font-family: var(--mono);
    cursor: pointer;
    transition: background 0.15s, border-color 0.15s;
    max-width: 280px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.followup-btn:hover {
    background: var(--accent-dim);
    border-color: var(--accent);
}

/* Copy button on messages */
.msg {
    position: relative;
}
.msg-copy-btn {
    position: absolute;
    top: 6px;
    right: 6px;
    width: 26px;
    height: 26px;
    border: none;
    background: rgba(255,255,255,0.06);
    color: var(--text-muted);
    font-size: 0.72rem;
    cursor: pointer;
    border-radius: 5px;
    display: flex;
    align-items: center;
    justify-content: center;
    opacity: 0;
    transition: opacity 0.15s, background 0.15s, color 0.15s;
}
.msg:hover .msg-copy-btn { opacity: 1; }
.msg-copy-btn:hover { background: rgba(255,255,255,0.12); color: var(--text-primary); }
.msg-copy-btn.copied { color: var(--accent); }
.msg:hover .msg-del-btn { color: #6b7280 !important; }
.msg-del-btn:hover { color: #ef4444 !important; background: rgba(239,68,68,0.1) !important; }
/* --- Left panel tabs --- */
.left-panel-tabs {
    display: flex;
    border-bottom: 1px solid var(--border);
    background: #080b10;
    flex-shrink: 0;
}
.left-panel-tab {
    flex: 1;
    padding: 8px 0;
    text-align: center;
    font-size: 0.75rem;
    font-weight: 600;
    font-family: var(--mono);
    color: var(--text-muted);
    cursor: pointer;
    border: none;
    background: none;
    border-bottom: 2px solid transparent;
    transition: color 0.15s, border-color 0.15s;
}
.left-panel-tab:hover { color: var(--text-secondary); }
.left-panel-tab.active { color: var(--accent); border-bottom-color: var(--accent); }
.left-panel-tab.active-sessions { color: var(--gold); border-bottom-color: var(--gold); }
.left-panel-tab.active-tasks { color: #a78bfa; border-bottom-color: #a78bfa; }

.left-tab-content { display: none; flex: 1; flex-direction: column; overflow: hidden; min-height: 0; }
.left-tab-content.active { display: flex; }

/* --- Task list --- */
.task-card { background: var(--bg-card); border: 1px solid var(--border); border-radius: 6px; padding: 8px 10px; margin-bottom: 6px; font-size: 0.72rem; }
.task-card-running { border-left: 3px solid var(--accent); }
.task-card-done { border-left: 3px solid #22c55e; opacity: 0.85; }
.task-card-failed { border-left: 3px solid #ef4444; opacity: 0.85; }
.task-card .task-desc { color: var(--text-primary); font-family: var(--mono); word-break: break-all; margin-bottom: 4px; }
.task-card .task-meta { color: var(--text-muted); font-size: 0.65rem; }
.task-card .task-output { color: var(--text-secondary); font-family: var(--mono); font-size: 0.65rem; white-space: pre-wrap; max-height: 120px; overflow-y: auto; margin-top: 4px; padding: 4px 6px; background: #0a0e14; border-radius: 4px; }
.task-section-label { color: var(--text-muted); font-size: 0.68rem; font-weight: 600; padding: 6px 2px 4px; text-transform: uppercase; letter-spacing: 0.5px; }
.task-empty { color: var(--text-muted); font-size: 0.72rem; font-style: italic; padding: 12px 4px; text-align: center; }
@keyframes taskPulse { 0%,100% { opacity: 1; } 50% { opacity: 0.5; } }
.task-running-dot { display: inline-block; width: 6px; height: 6px; border-radius: 50%; background: var(--accent); animation: taskPulse 1.5s infinite; margin-right: 4px; vertical-align: middle; }

/* --- Session list --- */
.chat2-sessions {
    flex: 1;
    overflow-y: auto;
    background: #080b10;
}

.chat2-sessions-actions {
    padding: 8px 10px;
    display: flex;
    gap: 6px;
    border-bottom: 1px solid var(--border);
    flex-shrink: 0;
}
.chat2-sessions-actions button {
    flex: 1;
    padding: 5px 8px;
    border-radius: 5px;
    border: 1px solid var(--border);
    background: var(--bg-card);
    color: var(--accent);
    font-size: 0.72rem;
    cursor: pointer;
    font-weight: 600;
    font-family: var(--mono);
    transition: background 0.15s;
}
.chat2-sessions-actions button:hover { background: var(--bg-card-hover); }

/* ── Projects ── */
.project-group { border-bottom: 1px solid var(--border); }
.project-header {
    display: flex; align-items: center; gap: 6px;
    padding: 7px 12px; cursor: pointer; font-size: 0.73rem;
    font-weight: 600; color: var(--text-secondary);
    background: rgba(255,255,255,0.02);
    transition: background 0.15s; user-select: none;
}
.project-header:hover { background: rgba(255,255,255,0.05); }
.project-header .proj-toggle { font-size: 0.6rem; color: var(--text-muted); transition: transform 0.2s; }
.project-header .proj-toggle.open { transform: rotate(90deg); }
.project-header .proj-name { flex: 1; }
.project-header .proj-count { font-size: 0.65rem; color: var(--text-muted); background: var(--bg-secondary); padding: 1px 6px; border-radius: 8px; }
.project-header .proj-actions { display: flex; gap: 3px; opacity: 0; transition: opacity 0.15s; }
.project-header:hover .proj-actions { opacity: 1; }
.proj-act-btn { background: none; border: none; cursor: pointer; font-size: 0.7rem; color: var(--text-muted); padding: 1px 3px; border-radius: 3px; }
.proj-act-btn:hover { color: var(--text-primary); background: rgba(255,255,255,0.08); }
.project-sessions { display: none; }
.project-sessions.open { display: block; }
.project-sessions .session-item { padding-left: 22px; }
.uncategorized-label {
    padding: 6px 12px 3px; font-size: 0.65rem; font-weight: 600;
    color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.05em;
}

.session-item {
    padding: 9px 12px;
    font-size: 0.75rem;
    color: var(--text-secondary);
    cursor: pointer;
    border-bottom: 1px solid rgba(255,255,255,0.03);
    display: flex;
    flex-direction: column;
    gap: 3px;
    transition: background 0.15s;
    position: relative;
}
.session-item:hover { background: rgba(255,255,255,0.04); }
.session-item.active { background: var(--accent-dim); border-left: 3px solid var(--accent); }

.session-item .session-top {
    display: flex;
    align-items: center;
    gap: 6px;
}

.session-item .session-title {
    flex: 1;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-weight: 500;
}

.session-item .session-count {
    font-size: 0.65rem;
    color: var(--text-muted);
    background: rgba(255,255,255,0.06);
    padding: 1px 5px;
    border-radius: 8px;
    flex-shrink: 0;
}

.session-item .session-meta {
    font-size: 0.65rem;
    color: var(--text-muted);
    font-family: var(--mono);
}

.session-item .session-delete {
    opacity: 0;
    font-size: 0.7rem;
    color: var(--red);
    cursor: pointer;
    flex-shrink: 0;
    padding: 2px 4px;
    border-radius: 3px;
    transition: opacity 0.15s, background 0.15s;
}
.session-item:hover .session-delete { opacity: 0.7; }
.session-item .session-delete:hover { opacity: 1; background: rgba(239,68,68,0.15); }

/* Search results */
.search-result {
    padding: 8px 12px;
    border-bottom: 1px solid rgba(255,255,255,0.04);
    cursor: pointer;
    transition: background 0.15s;
}
.search-result:hover { background: rgba(255,255,255,0.04); }
.search-result .sr-session { font-size: 0.68rem; color: var(--accent); font-family: var(--mono); margin-bottom: 2px; }
.search-result .sr-snippet { font-size: 0.73rem; color: var(--text-secondary); line-height: 1.4; }
.search-result .sr-snippet mark { background: var(--accent-glow); color: var(--accent); border-radius: 2px; padding: 0 2px; }
.search-result .sr-meta { font-size: 0.63rem; color: var(--text-muted); font-family: var(--mono); margin-top: 2px; }

/* === Proactive Notification Banner === */
.proactive-banner {
    position: fixed;
    top: 60px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 9999;
    max-width: 600px;
    width: 90%;
    display: flex;
    flex-direction: column;
    gap: 6px;
    pointer-events: none;
}
.proactive-notif {
    background: linear-gradient(135deg, #1a1040 0%, #2d1b69 100%);
    border: 1px solid rgba(168, 85, 247, 0.4);
    border-radius: 12px;
    padding: 12px 16px;
    display: flex;
    align-items: flex-start;
    gap: 10px;
    box-shadow: 0 4px 20px rgba(168, 85, 247, 0.2), 0 0 40px rgba(168, 85, 247, 0.05);
    animation: notifSlideIn 0.3s ease-out;
    pointer-events: all;
    cursor: pointer;
    transition: opacity 0.3s, transform 0.3s;
}
.proactive-notif:hover { border-color: rgba(168, 85, 247, 0.7); }
.proactive-notif.dismissing { opacity: 0; transform: translateX(100px); }
.proactive-notif .notif-icon { font-size: 1.2rem; flex-shrink: 0; margin-top: 1px; }
.proactive-notif .notif-body { flex: 1; min-width: 0; }
.proactive-notif .notif-text { font-size: 0.82rem; color: #e5e7eb; line-height: 1.4; word-wrap: break-word; }
.proactive-notif .notif-meta { font-size: 0.65rem; color: var(--text-muted); margin-top: 3px; font-family: var(--mono); }
.proactive-notif .notif-close {
    flex-shrink: 0;
    background: none;
    border: none;
    color: var(--text-muted);
    font-size: 1rem;
    cursor: pointer;
    padding: 0 4px;
    line-height: 1;
}
.proactive-notif .notif-close:hover { color: #ef4444; }
@keyframes notifSlideIn {
    from { opacity: 0; transform: translateY(-20px); }
    to { opacity: 1; transform: translateY(0); }
}

/* Active tasks indicator */
.task-indicator {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: 0.68rem;
    color: #a855f7;
    padding: 2px 8px;
    background: rgba(168, 85, 247, 0.1);
    border-radius: 10px;
    border: 1px solid rgba(168, 85, 247, 0.2);
    margin-left: 8px;
}
.task-indicator .task-dot {
    width: 6px; height: 6px;
    background: #a855f7;
    border-radius: 50%;
    animation: taskPulse 1.5s ease-in-out infinite;
}
@keyframes taskPulse {
    0%, 100% { opacity: 0.4; }
    50% { opacity: 1; }
}

/* ═══════════════════════════════════════════
   🌐 Browser Widget
   ═══════════════════════════════════════════ */
#browserWidget {
    position: fixed;
    bottom: 80px;
    right: 24px;
    width: 420px;
    min-width: 260px;
    min-height: 200px;
    background: #1a1a2e;
    border: 1px solid rgba(139,92,246,0.35);
    border-radius: 12px;
    box-shadow: 0 8px 32px rgba(0,0,0,0.6), 0 0 0 1px rgba(139,92,246,0.1);
    z-index: 9999;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    resize: none; /* handled manually */
    user-select: none;
}
#browserWidgetHeader {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 7px 10px;
    background: rgba(139,92,246,0.12);
    border-bottom: 1px solid rgba(139,92,246,0.2);
    cursor: grab;
    font-size: 0.78rem;
    color: #c4b5fd;
    min-height: 34px;
}
#browserWidgetHeader:active { cursor: grabbing; }
#browserWidgetTitle {
    flex: 1;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-weight: 500;
}
#browserWidgetHeader button {
    background: rgba(255,255,255,0.06);
    border: none;
    color: #a78bfa;
    border-radius: 5px;
    padding: 2px 7px;
    cursor: pointer;
    font-size: 0.75rem;
    line-height: 1.4;
    transition: background 0.15s;
}
#browserWidgetHeader button:hover { background: rgba(139,92,246,0.3); }
#browserWidgetBody {
    flex: 1;
    overflow: auto;
    position: relative;
    min-height: 160px;
    background: #0f0f1a;
    display: flex;
    align-items: center;
    justify-content: center;
}
#browserWidgetImg {
    width: 100%;
    height: auto;
    display: block;
    cursor: zoom-in;
}
#browserWidgetSpinner {
    color: #a78bfa;
    font-size: 0.85rem;
    padding: 20px;
    text-align: center;
    animation: pulse 1.5s ease-in-out infinite;
}
#browserWidgetError {
    color: #f87171;
    font-size: 0.8rem;
    padding: 16px;
    text-align: center;
}
#browserWidgetFooter {
    display: flex;
    align-items: center;
    padding: 4px 10px;
    border-top: 1px solid rgba(255,255,255,0.05);
    background: rgba(0,0,0,0.2);
    min-height: 22px;
}
#browserWidgetResizeHandle {
    position: absolute;
    bottom: 0;
    right: 0;
    width: 16px;
    height: 16px;
    cursor: se-resize;
    background: linear-gradient(135deg, transparent 50%, rgba(139,92,246,0.4) 50%);
    border-radius: 0 0 12px 0;
}
#browserWidgetBubble {
    position: fixed;
    bottom: 80px;
    right: 24px;
    background: rgba(139,92,246,0.85);
    color: #fff;
    border-radius: 20px;
    padding: 6px 14px;
    font-size: 0.8rem;
    cursor: pointer;
    z-index: 9999;
    box-shadow: 0 4px 12px rgba(0,0,0,0.4);
    transition: background 0.15s;
    user-select: none;
}
#browserWidgetBubble:hover { background: rgba(139,92,246,1); }
@keyframes pulse {
    0%, 100% { opacity: 0.5; }
    50% { opacity: 1; }
}

/* ── Widget Launcher Dropdown ── */
@keyframes toolPulse { 0%,100%{opacity:1} 50%{opacity:0.5} }
#toolActivityIndicator { transition: opacity 0.5s ease; }
.widget-launcher {
    position: relative;
    display: inline-block;
}
#widgetLaunchBtn {
    padding: 4px 10px;
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: 6px;
    color: var(--text-secondary);
    font-size: 0.78rem;
    cursor: pointer;
    white-space: nowrap;
    transition: background 0.15s, color 0.15s;
}
#widgetLaunchBtn:hover { background: var(--bg-card-hover); color: var(--text-primary); }
.widget-dropdown {
    display: none;
    position: absolute;
    top: calc(100% + 6px);
    right: 0;
    width: 280px;
    background: #1a1f2e;
    border: 1px solid rgba(139,92,246,0.35);
    border-radius: 10px;
    box-shadow: 0 8px 32px rgba(0,0,0,0.6);
    z-index: 9998;
    overflow: hidden;
}
.widget-dropdown.open { display: flex; flex-direction: column; }
.widget-dropdown-header {
    padding: 8px 10px;
    border-bottom: 1px solid rgba(255,255,255,0.07);
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 0.78rem;
    color: #a78bfa;
    font-weight: 600;
}
#widgetDropSearch {
    flex: 1;
    padding: 3px 7px;
    background: rgba(0,0,0,0.3);
    border: 1px solid rgba(255,255,255,0.1);
    border-radius: 5px;
    color: #e5e7eb;
    font-size: 0.72rem;
    outline: none;
}
#widgetDropSearch:focus { border-color: rgba(139,92,246,0.5); }
.widget-dropdown-list {
    max-height: 320px;
    overflow-y: auto;
    padding: 4px 0;
}
.widget-drop-item {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 7px 12px;
    cursor: pointer;
    transition: background 0.12s;
    border-bottom: 1px solid rgba(255,255,255,0.04);
}
.widget-drop-item:hover { background: rgba(139,92,246,0.12); }
.widget-drop-item:last-child { border-bottom: none; }
.widget-drop-icon {
    font-size: 1.1rem;
    width: 26px;
    text-align: center;
    flex-shrink: 0;
}
.widget-drop-info { flex: 1; min-width: 0; }
.widget-drop-title {
    font-size: 0.8rem;
    color: #e5e7eb;
    font-weight: 500;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.widget-drop-meta {
    font-size: 0.65rem;
    color: #666;
    margin-top: 1px;
}
.widget-drop-launch {
    font-size: 0.68rem;
    padding: 2px 8px;
    background: var(--accent-dim);
    border: 1px solid var(--accent-glow);
    border-radius: 4px;
    color: var(--accent);
    cursor: pointer;
    white-space: nowrap;
    transition: background 0.12s;
}
.widget-drop-launch:hover { background: var(--accent-glow); }
.widget-drop-builtin .widget-drop-title { color: #a78bfa; }
.widget-dropdown-footer {
    padding: 6px 12px;
    border-top: 1px solid rgba(255,255,255,0.07);
    text-align: right;
}

/* ── Browser Widget Control Bar ── */
#browserControlBar {
    background: rgba(0,0,0,0.25);
    border-bottom: 1px solid rgba(139,92,246,0.15);
    padding: 3px 6px;
    display: flex;
    flex-direction: column;
    gap: 2px;
}
#bwControlsCompact {
    display: flex;
    align-items: center;
    gap: 3px;
    flex-wrap: nowrap;
}
#bwControlsExpanded {
    display: none;
    flex-direction: column;
    gap: 2px;
    padding-top: 2px;
    border-top: 1px solid rgba(255,255,255,0.05);
    margin-top: 2px;
}
#bwControlsExpanded.open { display: flex; }
.bctrl-row {
    display: flex;
    align-items: center;
    gap: 3px;
    flex-wrap: nowrap;
}
.bctrl-label {
    font-size: 0.58rem;
    color: #555;
    width: 28px;
    flex-shrink: 0;
    text-transform: uppercase;
    letter-spacing: 0.04em;
}
.bctrl-btn {
    padding: 1px 6px;
    background: rgba(255,255,255,0.05);
    border: 1px solid rgba(255,255,255,0.1);
    border-radius: 4px;
    color: #a78bfa;
    font-size: 0.68rem;
    cursor: pointer;
    white-space: nowrap;
    transition: background 0.12s;
    line-height: 1.4;
}
.bctrl-btn:hover { background: rgba(139,92,246,0.25); border-color: rgba(139,92,246,0.4); }
.bctrl-btn:active { background: rgba(139,92,246,0.4); }
.bctrl-btn.bctrl-wide { padding: 1px 8px; }
.bctrl-btn.bctrl-action { background: rgba(139,92,246,0.1); border-color: rgba(139,92,246,0.3); }
.bctrl-btn.bctrl-action:hover { background: rgba(139,92,246,0.3); }
.bctrl-btn.bctrl-busy { opacity: 0.5; pointer-events: none; }
.bctrl-toggle {
    padding: 1px 6px;
    background: none;
    border: 1px solid rgba(255,255,255,0.08);
    border-radius: 4px;
    color: #666;
    font-size: 0.65rem;
    cursor: pointer;
    transition: color 0.15s;
}
.bctrl-toggle:hover { color: #a78bfa; border-color: rgba(139,92,246,0.3); }
.bctrl-toggle.open { color: #a78bfa; }
.bctrl-input {
    padding: 1px 5px;
    background: rgba(0,0,0,0.3);
    border: 1px solid rgba(255,255,255,0.1);
    border-radius: 4px;
    color: #e5e7eb;
    font-size: 0.68rem;
    width: 65px;
    outline: none;
    font-family: var(--mono);
}
.bctrl-input:focus { border-color: rgba(139,92,246,0.5); }
.bctrl-input.bctrl-input-wide { width: 120px; }

</style>

<!-- ==================== HTML LAYOUT ==================== -->
<!-- Proactive notification banner (fixed position, above everything) -->
<div class="proactive-banner" id="proactiveBanner"></div>

<!-- ==================== KALI WIDGET CANVAS ==================== -->
<!-- Floating widget panels spawned by Kali during chat -->
<div id="widgetCanvasLayer"></div>

<div class="chat2-wrap">

    <!-- LEFT: Terminal + Sessions (tabbed) -->
    <div class="chat2-terminal">
        <div class="left-panel-tabs">
            <button class="left-panel-tab active" onclick="switchLeftTab('terminal')">⬛ Terminal</button>
            <button class="left-panel-tab" onclick="switchLeftTab('sessions')">📂 Sessions</button>
            <button class="left-panel-tab" onclick="switchLeftTab('tasks')">⚙️ Tasks</button>
            <button class="panel-pin" id="termPin" onclick="togglePin('terminal')" title="Pin/unpin panel" style="width:28px;">📌</button>
        </div>
        <div class="left-tab-content active" id="tabTerminal">
            <div class="chat2-terminal-body" id="termBody">
                <div class="term-line dim">Chat2 — Direct Ollama connection</div>
                <div class="term-line dim">No OpenClaw overhead. Pure speed.</div>
                <div class="term-line dim">─────────────────────────</div>
            </div>
        </div>
        <div class="left-tab-content" id="tabSessions">
            <div class="chat2-sessions-actions">
                <button onclick="newSession()">+ New Session</button>
                <button onclick="newProject()" style="color:var(--blue);">📁 New Project</button>
                <button onclick="showExportImportMenu()" style="color:#a78bfa;" title="Export / Import sessions">📦 Export/Import</button>
            </div>
            <div style="padding:6px 10px;border-bottom:1px solid var(--border);flex-shrink:0;">
                <input type="text" id="sessionSearch" placeholder="🔍 Search messages..." oninput="debounceSearch(this.value)" style="width:100%;padding:5px 8px;border-radius:5px;border:1px solid var(--border);background:var(--bg-input);color:var(--text-primary);font-size:0.73rem;font-family:var(--mono);outline:none;">
            </div>
            <div id="searchResults" style="display:none;flex:1;overflow-y:auto;background:#080b10;"></div>
            <div class="chat2-sessions" id="sessionList"></div>
        </div>
        <div class="left-tab-content" id="tabTasks">
            <div style="padding:8px 10px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;flex-shrink:0;">
                <span style="font-size:0.75rem;color:var(--text-secondary);">Background Tasks</span>
                <div style="display:flex;gap:4px;">
                    <button onclick="stopAllTasks()" title="Stop all running tasks" style="font-size:0.65rem;padding:2px 8px;background:#1a0a0a;color:#ef4444;border:1px solid #3a1515;border-radius:4px;cursor:pointer;">⏹ Stop All</button>
                    <button onclick="clearTaskHistory()" title="Clear completed task history" style="font-size:0.65rem;padding:2px 8px;background:var(--bg-card);color:var(--text-muted);border:1px solid var(--border);border-radius:4px;cursor:pointer;">🗑 Clear</button>
                    <button onclick="loadTasks()" style="font-size:0.65rem;padding:2px 8px;background:var(--bg-card);color:var(--text-secondary);border:1px solid var(--border);border-radius:4px;cursor:pointer;">↻</button>
                </div>
            </div>
            <div class="task-list-body" id="taskListBody" style="flex:1;overflow-y:auto;padding:6px;"></div>
        </div>
    </div>

    <!-- RIGHT: Topbar + Messages + Thinking + Input -->
    <div class="chat2-right">

        <!-- Model selector bar -->
        <div class="chat2-topbar">
            <button class="panel-toggle" id="termToggle" onclick="togglePanel('terminal')" title="Toggle terminal">⬛</button>
            <select id="sourceSelect">
                <option value="host" <?= $default_source === 'host' ? 'selected' : '' ?>>🖥️ Host PC</option>
                <option value="local" <?= $default_source === 'local' ? 'selected' : '' ?>>☁️ Local VM</option>
            </select>
            <select id="modelSelect" style="min-width: 160px; max-width: 220px;">
                <option value="<?= htmlspecialchars($default_model) ?>"><?= htmlspecialchars($default_model) ?></option>
            </select>
            <button onclick="loadModels()">↻ Refresh</button>
            <button onclick="clearChat()" style="background: var(--bg-card); color: var(--text-secondary);">Clear</button>
            <label style="display:flex;align-items:center;gap:4px;font-size:0.78rem;color:var(--text-secondary);cursor:pointer;" title="Enable model thinking">
                <input type="checkbox" id="thinkingToggle" style="width:14px;height:14px;"> 🧠 Think
            </label>
            <span class="model-info" id="modelInfo">Ready</span>
            <span id="sessionNameBadge" style="font-size:0.72rem;color:var(--text-muted);background:rgba(255,255,255,0.05);border:1px solid rgba(255,255,255,0.08);border-radius:8px;padding:2px 9px;max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;cursor:pointer;" title="Current session — click to rename" onclick="renameSession(currentSessionId)">No session</span>
            <span class="model-info" style="color: var(--gold);" title="Performance preset"><?= htmlspecialchars($performance['label'] ?? 'Normal') ?> · <?= number_format($context_size) ?> ctx<?= ($performance['max_tokens'] ?? 0) > 0 ? ' · ' . $performance['max_tokens'] . ' max' : '' ?></span>
            <!-- Widget launcher dropdown -->
            <div class="widget-launcher" id="widgetLauncher">
                <button id="widgetLaunchBtn" onclick="toggleWidgetDropdown()" title="Launch a widget">⊞ Widgets<span id="widgetActiveCount" style="display:none;margin-left:5px;background:#22c55e;color:#0d1117;border-radius:8px;padding:1px 6px;font-size:0.68rem;font-weight:700;"></span></button>
                <div class="widget-dropdown" id="widgetDropdown">
                    <div class="widget-dropdown-header">
                        <span>🪟 Widget Library</span>
                        <input id="widgetDropSearch" placeholder="Search..." oninput="filterWidgetDrop(this.value)">
                    </div>
                    <div class="widget-dropdown-list" id="widgetDropList">
                        <div style="color:var(--text-muted);font-size:0.78rem;padding:10px;">Loading...</div>
                    </div>
                    <div class="widget-dropdown-footer">
                        <a href="widgets.php" target="_blank" style="font-size:0.72rem;color:#a78bfa;text-decoration:none;">⚙️ Manage widgets ↗</a>
                    </div>
                </div>
            </div>
            <span id="toolActivityIndicator" style="display:none;font-size:0.72rem;padding:3px 8px;border-radius:8px;background:rgba(245,158,11,0.15);color:#f59e0b;font-weight:600;animation:toolPulse 1.5s infinite;white-space:nowrap;"></span>
            <span id="taskModelIndicator" style="display:none;font-size:0.72rem;padding:3px 8px;border-radius:8px;font-weight:600;white-space:nowrap;transition:opacity 0.3s;"></span>
            <button class="panel-toggle" id="thinkToggle" onclick="togglePanel('thinking')" title="Toggle thinking">🧠</button>
        </div>

        <!-- Messages + Thinking -->
        <div class="chat2-middle">
            <div class="chat2-messages" id="msgContainer"></div>
            <div class="chat2-thinking collapsed">
                <div class="chat2-thinking-header">🧠 Thinking <button class="panel-pin" id="thinkPin" onclick="togglePin('thinking')" title="Pin/unpin panel">📌</button></div>
                <div class="chat2-thinking-body" id="thinkingBody">
                    <span style="color: var(--text-muted); font-style: italic;">Thinking content will appear here when the model uses &lt;think&gt; tags...</span>
                </div>
            </div>
        </div>

        <!-- Input bar -->
        <div id="imagePreview"></div>
        <div class="chat2-yt-banner" id="ytBanner">
            <span>▶️</span>
            <span class="yt-text" id="ytBannerText">YouTube link detected — attach and ask Kali about it?</span>
            <button class="yt-btn yt-btn-go" id="ytBannerBtn" onclick="transcribeYouTube()">📎 Attach & Ask</button>
            <button class="yt-btn yt-btn-x" onclick="dismissYtBanner()" title="Dismiss">✕</button>
        </div>
        <div class="chat2-input-bar">
            <button class="chat2-action-btn" id="micBtn" onclick="toggleRecording()" title="Record voice message">🎤</button>
            <button class="chat2-action-btn" id="voiceBtn" onclick="toggleVoice()" title="Toggle Kali's voice">🔇</button>
            <button class="chat2-action-btn" id="cleanBtn" onclick="toggleCleanMode()" title="Clean mode (no emojis/formatting)">🧹</button>
            <button class="chat2-action-btn" id="ytBtn" onclick="showYouTubeDialog()" title="Transcribe a YouTube video" style="color:#ef4444;">▶️</button>
            <button class="chat2-action-btn" id="swarmBtn" onclick="showSwarmDialog()" title="Launch Swarm Intelligence prediction" style="color:#a78bfa;">🐟</button>
            <div class="chat2-input-wrap">
                <textarea id="msgInput" placeholder="Type a message..." rows="1"></textarea>
                <button class="chat2-attach-btn" id="attachBtn" onclick="document.getElementById('fileInput').click()" title="Attach image or document">📎</button>
                <input type="file" id="fileInput" accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,.csv,.txt,.md,.json,.xml,.html,.mp4,.mkv,.avi,.mov,.webm,.flv,.wmv,.m4v,.mp3,.wav,.ogg,.flac,.m4a" style="display:none;">
            </div>
            <button class="chat2-send-btn" id="sendBtn" onclick="sendMessage()">➤</button>
            <button class="chat2-send-btn chat2-stop-btn" id="stopBtn" onclick="stopGeneration()" title="Stop generating" style="display:none;">■</button>
        </div>

    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════
     🌐 BROWSER WIDGET — Screenshot viewer + remote controls + Take Over (VNC)
     Auto-pops when Kali browses a URL via agent-browser
     ═══════════════════════════════════════════════════════════════ -->
<div id="browserWidget" style="display:none;">
    <div id="browserWidgetHeader">
        <span id="browserWidgetIcon">🌐</span>
        <span id="browserWidgetTitle" title="">Loading...</span>
        <div style="display:flex;gap:4px;margin-left:auto;align-items:center;">
            <button id="browserWidgetHome" onclick="browserWidgetGoHome()" title="Go to home page">🏠</button>
            <button id="browserWidgetSetHome" onclick="browserWidgetSetHome()" title="Set home page" style="font-size:0.65rem;padding:2px 5px;">⚙️</button>
            <button id="browserWidgetRefresh" onclick="browserWidgetRefresh()" title="Refresh screenshot">🔄</button>
            <button id="browserWidgetCopyUrl" onclick="browserWidgetCopyUrl()" title="Copy URL to clipboard">📋</button>
            <button id="browserWidgetOpenTab" onclick="browserWidgetOpenTab()" title="Open URL in new tab">↗</button>
            <button id="browserWidgetTakeover" onclick="browserWidgetTakeoverMenu()" title="Take over — live desktop control" style="background:rgba(239,68,68,0.15);border-color:rgba(239,68,68,0.4);color:#f87171;">🕹️ Take Over</button>
            <button id="browserWidgetMin" onclick="browserWidgetMinimize()" title="Minimize">_</button>
            <button id="browserWidgetClose" onclick="browserWidgetClose()" title="Close">✕</button>
        </div>
    </div>

    <!-- Takeover mode banner -->
    <div id="browserTakeoverBar" style="display:none;background:rgba(239,68,68,0.12);border-bottom:1px solid rgba(239,68,68,0.3);padding:5px 10px;align-items:center;gap:8px;font-size:0.75rem;color:#f87171;">
        <span>🕹️ You have control</span>
        <span style="color:#888;flex:1;" id="browserTakeoverMode"></span>
        <button onclick="browserWidgetRelease()" style="background:var(--green-dim);border:1px solid var(--accent-glow);color:var(--accent);border-radius:5px;padding:2px 10px;cursor:pointer;font-size:0.73rem;">✅ Release to Kali</button>
    </div>

    <!-- Remote control toolbar (screenshot mode only) -->
    <div id="browserControlBar">
        <!-- Compact bar: always visible -->
        <div id="bwControlsCompact">
            <button class="bctrl-btn" onclick="bwCmd('scroll','up')" title="Scroll up">↑</button>
            <button class="bctrl-btn" onclick="bwCmd('scroll','down')" title="Scroll down">↓</button>
            <button class="bctrl-btn" onclick="bwDoBack()" title="Go back">←</button>
            <button class="bctrl-btn" onclick="bwDoForward()" title="Go forward">→</button>
            <button class="bctrl-btn bctrl-wide" onclick="bwDoSnapshot()" title="Snapshot">🌳</button>
            <button class="bctrl-btn bctrl-wide" onclick="bwDoGoto()" title="Go to URL">🔗</button>
            <input id="bwClickRef" class="bctrl-input" placeholder="@e1 or x,y" title="Element ref or pixel coords" style="width:80px;font-size:0.65rem;">
            <button class="bctrl-btn bctrl-action" onclick="bwDoClick()" title="Click element">👆 Click</button>
            <button class="bctrl-btn bctrl-action" onclick="bwDoCaptchaClick()" title="CAPTCHA click — real mouse click for iframes/robots" style="color:#f59e0b;">🤖</button>
            <div id="bwStatus" style="flex:1;font-size:0.65rem;color:#a78bfa;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;padding-left:4px;"></div>
            <label style="display:flex;align-items:center;gap:3px;font-size:0.65rem;color:#6b7280;cursor:pointer;white-space:nowrap;" title="Auto-refresh every 3s">
                <input type="checkbox" id="bwAutoRefresh" checked style="accent-color:#a78bfa;cursor:pointer;width:12px;height:12px;">
                Auto
            </label>
            <span id="bwPollCountdown" style="font-size:0.65rem;color:#6b7280;font-variant-numeric:tabular-nums;white-space:nowrap;">⏱ 3s</span>
            <button class="bctrl-toggle" id="bwToggleExpand" onclick="bwToggleControls()" title="More controls">▼</button>
        </div>
        <!-- Expanded: scroll extras, fill -->
        <div id="bwControlsExpanded">
            <div class="bctrl-row">
                <span class="bctrl-label">Scroll</span>
                <button class="bctrl-btn" onclick="bwCmd('scroll','left')" title="Scroll left">←</button>
                <button class="bctrl-btn" onclick="bwCmd('scroll','right')" title="Scroll right">→</button>
                <button class="bctrl-btn bctrl-wide" onclick="bwCmd('scroll','top')" title="Top">⤒ Top</button>
                <button class="bctrl-btn bctrl-wide" onclick="bwCmd('scroll','bottom')" title="Bottom">⤓ Bottom</button>
            </div>
            <div class="bctrl-row">
                <span class="bctrl-label">Fill</span>
                <input id="bwFillRef" class="bctrl-input" placeholder="@e1" title="Element ref">
                <input id="bwFillText" class="bctrl-input bctrl-input-wide" placeholder="Text..." title="Text to fill">
                <button class="bctrl-btn bctrl-action" onclick="bwDoFill()" title="Fill">✏️</button>
                <button class="bctrl-btn bctrl-action" onclick="bwDoSubmit()" title="Submit">↵</button>
            </div>
        </div>
    </div>

    <div id="browserWidgetBody">
        <div id="browserWidgetSpinner">📸 Taking screenshot...</div>
        <img id="browserWidgetImg" src="" alt="Browser view" style="display:none;cursor:crosshair;" title="Click to set coords, hover to preview"
             onclick="bwImgClick(event)"
             onmousemove="bwImgHover(event)"
             onmouseleave="bwImgHoverEnd()" />
        <!-- Poll countdown is in the PAGE toolbar row -->
        <!-- noVNC embedded iframe (shown in takeover embedded mode) -->
        <iframe id="browserVncFrame" src="" style="display:none;width:100%;height:100%;border:none;min-height:320px;" allowfullscreen></iframe>
        <div id="browserWidgetError" style="display:none;"></div>
    </div>
    <div id="browserWidgetFooter">
        <span id="browserWidgetUrl" style="font-size:0.7rem;color:#a78bfa;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;flex:1;cursor:pointer;" onclick="browserWidgetCopyUrl()" title="Click to copy URL"></span>
        <span id="browserWidgetAge" style="font-size:0.68rem;color:#555;white-space:nowrap;margin-left:6px;"></span>
        <span id="browserTakeoverStatus" style="font-size:0.68rem;color:#f87171;margin-left:6px;display:none;">🕹️ You have control</span>
    </div>
    <div id="browserWidgetResizeHandle"></div>
</div>

<!-- Minimized bubble -->
<div id="browserWidgetBubble" style="display:none;" onclick="browserWidgetRestore()" title="Show browser view">
    🌐 <span id="browserBubbleLabel">Browser</span>
</div>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/styles/github-dark.min.css">
<script src="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/highlight.min.js"></script>
<script>hljs.configure({ignoreUnescapedHTML: true});</script>
<script>
// === Panel collapse/pin ===
function getPanelState(panel) {
    try { return JSON.parse(localStorage.getItem('chat2_panel_' + panel)); } catch(e) { return null; }
}
function savePanelState(panel, state) {
    localStorage.setItem('chat2_panel_' + panel, JSON.stringify(state));
}

function togglePanel(panel) {
    const el = panel === 'terminal' ? document.querySelector('.chat2-terminal') : document.querySelector('.chat2-thinking');
    const isCollapsed = el.classList.toggle('collapsed');
    const state = getPanelState(panel) || {pinned: false};
    state.collapsed = isCollapsed;
    savePanelState(panel, state);
}

function togglePin(panel) {
    const state = getPanelState(panel) || {collapsed: false, pinned: false};
    state.pinned = !state.pinned;
    savePanelState(panel, state);
    const pinBtn = panel === 'terminal' ? document.getElementById('termPin') : document.getElementById('thinkPin');
    pinBtn.classList.toggle('pinned', state.pinned);
}

function restorePanels() {
    ['terminal', 'thinking'].forEach(panel => {
        const state = getPanelState(panel);
        const el = panel === 'terminal' ? document.querySelector('.chat2-terminal') : document.querySelector('.chat2-thinking');
        if (state && state.pinned) {
            if (state.collapsed) {
                el.classList.add('collapsed');
            } else {
                el.classList.remove('collapsed');
            }
            const pinBtn = panel === 'terminal' ? document.getElementById('termPin') : document.getElementById('thinkPin');
            pinBtn.classList.add('pinned');
        }
    });
}
restorePanels();

// === Left panel tabs ===
function switchLeftTab(tab) {
    document.querySelectorAll('.left-panel-tab').forEach(t => t.classList.remove('active', 'active-sessions', 'active-tasks'));
    document.querySelectorAll('.left-tab-content').forEach(c => c.classList.remove('active'));
    if (tab === 'sessions') {
        document.querySelectorAll('.left-panel-tab')[1].classList.add('active', 'active-sessions');
        document.getElementById('tabSessions').classList.add('active');
        loadSessions();
    } else if (tab === 'tasks') {
        document.querySelectorAll('.left-panel-tab')[2].classList.add('active', 'active-tasks');
        document.getElementById('tabTasks').classList.add('active');
        loadTasks();
    } else {
        document.querySelectorAll('.left-panel-tab')[0].classList.add('active');
        document.getElementById('tabTerminal').classList.add('active');
    }
}

// === State ===
let chatHistory = [];
let isSending = false;
let currentAbortController = null;
let currentSessionId = null;

const msgContainer = document.getElementById('msgContainer');
const thinkingBody = document.getElementById('thinkingBody');
const termBody = document.getElementById('termBody');
const msgInput = document.getElementById('msgInput');
const sendBtn = document.getElementById('sendBtn');
const stopBtn = document.getElementById('stopBtn');

// === Smart auto-scroll: pause when user scrolls up, resume when near bottom ===
let _userScrolledUp = false;
const _scrollThreshold = 80; // px from bottom to consider "at bottom"

msgContainer.addEventListener('scroll', () => {
    const distFromBottom = msgContainer.scrollHeight - msgContainer.scrollTop - msgContainer.clientHeight;
    _userScrolledUp = distFromBottom > _scrollThreshold;
});

function smartScroll() {
    if (!_userScrolledUp) {
        msgContainer.scrollTop = msgContainer.scrollHeight;
    }
}

// Reset scroll lock when user sends a new message (they want to see the reply)
function resetScrollLock() {
    _userScrolledUp = false;
    msgContainer.scrollTop = msgContainer.scrollHeight;
}

// === Session name badge ===
function updateSessionBadge(title) {
    const badge = document.getElementById('sessionNameBadge');
    if (!badge) return;
    if (title) {
        badge.textContent = '📂 ' + title;
        badge.title = title + ' — click to rename';
    } else {
        badge.textContent = 'No session';
        badge.title = 'No active session';
    }
}
const modelSelect = document.getElementById('modelSelect');
const sourceSelect = document.getElementById('sourceSelect');
const modelInfo = document.getElementById('modelInfo');

// === Terminal logging ===
function termLog(text, cls = '') {
    const line = document.createElement('div');
    line.className = 'term-line' + (cls ? ' ' + cls : '');
    const ts = new Date().toLocaleTimeString('en-US', {hour12: false, hour:'2-digit', minute:'2-digit', second:'2-digit'});
    line.textContent = `[${ts}] ${text}`;
    termBody.appendChild(line);
    termBody.scrollTop = termBody.scrollHeight;
}

// === Thinking panel rich renderer ===
function renderThinkingEntry(rawText, timestamp) {
    let html = rawText
        // Bold **text**
        .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
        // Italic *text*
        .replace(/\*([^*\n]+?)\*/g, '<em>$1</em>')
        // Inline `code`
        .replace(/`([^`]+)`/g, '<code>$1</code>')
        // Bullet points: lines starting with * or - or •
        .replace(/^[\*\-•]\s+(.+)$/gm, '<li>$1</li>')
        // Numbered list: lines starting with 1. 2. etc
        .replace(/^\d+\.\s+(.+)$/gm, '<li>$1</li>')
        // Wrap consecutive <li> in <ul>
        .replace(/(<li>.*<\/li>\n?)+/g, m => `<ul>${m}</ul>`)
        // Section headers: lines ending with : that are short (≤60 chars)
        .replace(/^([A-Z][^:\n]{2,58}):\s*$/gm, '<div class="think-section">$1</div>')
        // Paragraph breaks
        .split(/\n{2,}/).map(p => p.trim() ? `<p>${p.replace(/\n/g, ' ')}</p>` : '').join('');

    return `<div class="thinking-entry">
        <div class="think-time">🧠 ${timestamp}</div>
        <div class="think-body">${html}</div>
    </div>`;
}

function appendThinkingEntry(rawText) {
    const now = new Date();
    const ts = now.toLocaleString('en-US', {month:'short', day:'numeric', hour:'numeric', minute:'2-digit', second:'2-digit', hour12:true});
    // Remove placeholder span if present
    if (thinkingBody.querySelector('span')) thinkingBody.innerHTML = '';
    thinkingBody.insertAdjacentHTML('beforeend', renderThinkingEntry(rawText, ts));
    thinkingBody.scrollTop = thinkingBody.scrollHeight;
}

// === Rich markdown renderer ===
function renderMarkdown(text) {
    // Protect code blocks first
    const codeBlocks = [];

    // Convert [CMD]...[/CMD] tags to styled terminal blocks
    text = text.replace(/\[CMD\]([\s\S]*?)\[\/CMD\]/g, (_, cmd) => {
        const trimmed = cmd.trim();
        return '```bash\n' + trimmed + '\n```';
    });

    let html = text.replace(/```(\w*)\n([\s\S]*?)```/g, (_, lang, code) => {
        const cls = lang ? `language-${lang}` : '';
        codeBlocks.push(`<pre style="position:relative;"><code class="${cls}">${escapeHtml(code.trim())}</code></pre>`);
        return `%%CODEBLOCK_${codeBlocks.length - 1}%%`;
    });
    html = html.replace(/```([\s\S]*?)```/g, (_, code) => {
        codeBlocks.push(`<pre style="position:relative;"><code>${escapeHtml(code.trim())}</code></pre>`);
        return `%%CODEBLOCK_${codeBlocks.length - 1}%%`;
    });

    // Protect tables before escaping HTML
    const tables = [];
    html = html.replace(/((?:^\|.+\|$\n?){2,})/gm, (tableBlock) => {
        const rows = tableBlock.trim().split('\n').filter(r => r.trim());
        // Need at least header + separator + 1 data row, or header + data
        if (rows.length < 2) return tableBlock;
        // Check if second row is separator (|---|---|)
        const isSep = /^\|[\s\-:|]+\|$/.test(rows[1]);
        const headerRow = rows[0];
        const dataRows = isSep ? rows.slice(2) : rows.slice(1);
        const parseRow = r => r.split('|').slice(1, -1).map(c => c.trim());

        const headers = parseRow(headerRow);
        let tableHtml = '<div style="overflow-x:auto;margin:8px 0;"><table style="width:100%;border-collapse:collapse;font-size:0.82rem;">';
        tableHtml += '<thead><tr>' + headers.map(h =>
            `<th style="padding:6px 10px;border:1px solid var(--border);background:rgba(255,255,255,0.06);color:var(--accent);font-weight:600;text-align:left;">${escapeHtml(h)}</th>`
        ).join('') + '</tr></thead><tbody>';
        for (const row of dataRows) {
            const cells = parseRow(row);
            tableHtml += '<tr>' + cells.map(c =>
                `<td style="padding:5px 10px;border:1px solid var(--border);color:var(--text-secondary);">${escapeHtml(c)}</td>`
            ).join('') + '</tr>';
        }
        tableHtml += '</tbody></table></div>';
        tables.push(tableHtml);
        return `%%TABLE_${tables.length - 1}%%`;
    });

    // Escape HTML in remaining text
    html = escapeHtml(html);

    // Restore code blocks and tables
    html = html.replace(/%%CODEBLOCK_(\d+)%%/g, (_, i) => codeBlocks[i]);
    html = html.replace(/%%TABLE_(\d+)%%/g, (_, i) => tables[i]);

    // Inline code
    html = html.replace(/`([^`]+)`/g, '<code style="background:#1a1f2e;padding:1px 5px;border-radius:3px;font-size:0.82rem;">$1</code>');

    // Bold + italic
    html = html.replace(/\*\*\*(.+?)\*\*\*/g, '<strong><em>$1</em></strong>');
    html = html.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
    html = html.replace(/\*(.+?)\*/g, '<em>$1</em>');

    // Strikethrough
    html = html.replace(/~~(.+?)~~/g, '<del>$1</del>');

    // Headers (only at line start)
    html = html.replace(/^### (.+)$/gm, '<div style="font-size:1rem;font-weight:700;margin:8px 0 4px;color:var(--accent);">$1</div>');
    html = html.replace(/^## (.+)$/gm, '<div style="font-size:1.05rem;font-weight:700;margin:10px 0 4px;color:var(--blue);">$1</div>');
    html = html.replace(/^# (.+)$/gm, '<div style="font-size:1.1rem;font-weight:700;margin:12px 0 6px;color:var(--text-primary);">$1</div>');

    // Blockquotes
    html = html.replace(/^&gt; (.+)$/gm, '<div style="border-left:3px solid var(--purple);padding:2px 10px;margin:4px 0;color:var(--text-secondary);font-style:italic;">$1</div>');

    // Horizontal rule
    html = html.replace(/^---$/gm, '<hr style="border:none;border-top:1px solid var(--border);margin:8px 0;">');

    // Unordered lists
    html = html.replace(/^[\-\*] (.+)$/gm, '<div style="padding-left:16px;">• $1</div>');

    // Ordered lists
    html = html.replace(/^(\d+)\. (.+)$/gm, '<div style="padding-left:16px;">$1. $2</div>');

    // Images MUST be processed BEFORE links — ![alt](url) contains [alt](url)

    // Images — external web URLs
    html = html.replace(/!\[([^\]]*)\]\((https?:\/\/[^)]+)\)/g, '<div class="ext-img-wrap" style="margin:6px 0;"><img src="$2" alt="$1" style="max-width:100%;max-height:300px;border-radius:8px;border:1px solid var(--border);cursor:pointer;object-fit:cover;" onclick="window.open(this.src,\'_blank\')" onerror="this.style.display=\'none\';this.parentElement.style.display=\'none\';" loading="lazy"></div>');

    // Images — absolute local paths (serve via serve_image.php)
    html = html.replace(/!\[([^\]]*)\]\((\/(?:home\/kali|tmp|mnt)\/[^)]+\.(?:png|jpg|jpeg|gif|webp|bmp|svg))\)/gi, (match, alt, path) => {
        const src = 'serve_image.php?path=' + encodeURIComponent(path);
        return `<div style="margin:6px 0;"><img src="${src}" alt="${alt}" style="max-width:100%;max-height:400px;border-radius:8px;border:1px solid var(--border);cursor:pointer;" onclick="window.open(this.src,'_blank')"></div>`;
    });

    // Images — tilde paths
    html = html.replace(/!\[([^\]]*)\]\((~\/[^)]+\.(?:png|jpg|jpeg|gif|webp|bmp|svg))\)/gi, (match, alt, path) => {
        const absPath = path.replace('~', '/home/kali');
        const src = 'serve_image.php?path=' + encodeURIComponent(absPath);
        return `<div style="margin:6px 0;"><img src="${src}" alt="${alt}" style="max-width:100%;max-height:400px;border-radius:8px;border:1px solid var(--border);cursor:pointer;" onclick="window.open(this.src,'_blank')"></div>`;
    });

    // Links — AFTER images so ![alt](url) is already consumed
    html = html.replace(/\[([^\]]+)\]\((https?:\/\/[^)]+)\)/g, '<a href="$2" target="_blank" rel="noopener" style="color:var(--blue);text-decoration:underline;">$1</a>');

    // Auto-link bare URLs (not already in tags) — including .gif URLs render as images
    html = html.replace(/(?<!["=])(https?:\/\/[^\s<]+\.gif)(?=[<\s]|$)/gi, '<img src="$1" alt="gif" style="max-width:100%;border-radius:8px;margin:6px 0;">');
    html = html.replace(/(?<!["=])(https?:\/\/[^\s<]+)(?![^<]*>)/g, '<a href="$1" target="_blank" rel="noopener" style="color:var(--blue);text-decoration:underline;">$1</a>');

    // Line breaks (but not inside block elements)
    html = html.replace(/\n/g, '<br>');

    return html;
}

// === Render a message bubble ===
function addMessage(role, text, meta = '', timestamp = null, options = {}) {
    const div = document.createElement('div');
    div.className = 'msg ' + role;
    div.dataset.rawText = (text || '').slice(0, 400);
    const now = timestamp ? new Date(timestamp) : new Date();
    const ts = now.toLocaleString('en-US', {month:'short', day:'numeric', hour:'numeric', minute:'2-digit', hour12:true});

    let html = `<div class="msg-time">${role === 'user' ? 'Master' : 'Kali'} · ${ts}</div>`;
    html += `<button class="msg-copy-btn" onclick="copyMsg(this)" title="Copy">📋</button>`;
    html += `<button class="msg-del-btn" onclick="deleteMsg(this)" title="Delete message" style="position:absolute;top:6px;right:28px;background:none;border:none;color:transparent;cursor:pointer;font-size:0.8rem;padding:2px 5px;border-radius:4px;transition:color 0.15s;">🗑</button>`;

    // Show attached image thumbnail in user bubble
    if (options.imageUrl) {
        html += `<div style="margin-bottom:6px;"><img src="${escapeHtml(options.imageUrl)}" style="max-width:200px;max-height:160px;border-radius:8px;border:1px solid var(--border);cursor:pointer;" onclick="window.open(this.src,'_blank')"></div>`;
    }

    // Render text with inline image detection
    let rendered = renderMarkdown(text);

    // Convert file:// image links to serve_image.php
    rendered = rendered.replace(/<img[^>]*src="file:\/\/\/([^"]*\.(?:png|jpg|jpeg|gif|webp|bmp|svg))"[^>]*>/gi, (match, path) => {
        const src = 'serve_image.php?path=' + encodeURIComponent('/' + path);
        return `<img src="${escapeHtml(src)}" style="max-width:100%;max-height:400px;border-radius:8px;border:1px solid var(--border);cursor:pointer;" onclick="window.open(this.src,'_blank')">`;
    });
    rendered = rendered.replace(/!\[([^\]]*)\]\(file:\/\/\/(\/[^\)]+\.(?:png|jpg|jpeg|gif|webp|bmp|svg))\)/gi, (match, alt, path) => {
        const src = 'serve_image.php?path=' + encodeURIComponent(path);
        return `<img src="${escapeHtml(src)}" alt="${escapeHtml(alt)}" style="max-width:100%;max-height:400px;border-radius:8px;border:1px solid var(--border);cursor:pointer;" onclick="window.open(this.src,'_blank')">`;
    });
    // Strip remaining file:// refs that aren't images
    rendered = rendered.replace(/<img[^>]*src="file:\/\/\/[^"]*"[^>]*>/gi, '');
    rendered = rendered.replace(/!\[[^\]]*\]\(file:\/\/\/[^\)]+\)/gi, '');

    // Rewrite any <img> tags with absolute local paths to use serve_image.php
    rendered = rendered.replace(/<img([^>]*)src="(\/(?:home\/kali|tmp|mnt)\/[^"]+\.(?:png|jpg|jpeg|gif|webp|bmp|svg))"([^>]*)>/gi, (match, pre, path, post) => {
        const src = 'serve_image.php?path=' + encodeURIComponent(path);
        return `<img${pre}src="${src}" style="max-width:100%;max-height:400px;border-radius:8px;border:1px solid var(--border);cursor:pointer;" onclick="window.open(this.src,'_blank')"${post}>`;
    });

    // Detect uploaded image paths (uploads/)
    rendered = rendered.replace(/(?:^|\s)(uploads\/[^\s<"']+\.(?:png|jpg|jpeg|gif|webp))/gi, (match, path) => {
        return ` <div style="margin:6px 0;"><img src="${escapeHtml(path)}" style="max-width:100%;max-height:400px;border-radius:8px;border:1px solid var(--border);cursor:pointer;" onclick="window.open(this.src,'_blank')"></div>`;
    });
    // Detect generated image paths (generated_images/ or workspace/generated_images/) — serve via serve_image.php
    rendered = rendered.replace(/(?:^|\s)((?:workspace\/)?generated_images\/[^\s<"'*]+\.(?:png|jpg|jpeg|gif|webp))/gi, (match, path) => {
        if (path.includes('*')) return match; // skip wildcard/glob paths
        const src = 'serve_image.php?path=' + encodeURIComponent(path);
        return ` <div style="margin:6px 0;"><img src="${escapeHtml(src)}" style="max-width:100%;max-height:400px;border-radius:8px;border:1px solid var(--border);cursor:pointer;" onclick="window.open(this.src,'_blank')"></div>`;
    });
    // Catch absolute paths to generated images in text and convert to serve_image.php
    rendered = rendered.replace(/\/home\/kali\/\.openclaw\/workspace\/(generated_images\/[^\s<"'*]+\.(?:png|jpg|jpeg|gif|webp))/gi, (match, relPath) => {
        if (relPath.includes('*')) return match; // skip wildcard/glob paths
        const src = 'serve_image.php?path=' + encodeURIComponent(relPath);
        return `<div style="margin:6px 0;"><img src="${escapeHtml(src)}" style="max-width:100%;max-height:400px;border-radius:8px;border:1px solid var(--border);cursor:pointer;" onclick="window.open(this.src,'_blank')"></div>`;
    });
    // Catch any absolute image paths on the filesystem and serve via serve_image.php
    rendered = rendered.replace(/(?:^|[\s>])((\/(?:home\/kali|tmp|mnt)\/[^\s<"']+\.(?:png|jpg|jpeg|gif|webp|bmp|svg)))/gi, (match, path) => {
        const src = 'serve_image.php?path=' + encodeURIComponent(path.trim());
        return ` <div style="margin:6px 0;"><img src="${escapeHtml(src)}" style="max-width:100%;max-height:400px;border-radius:8px;border:1px solid var(--border);cursor:pointer;" onclick="window.open(this.src,'_blank')"></div>`;
    });
    // Catch ~/path image references (tilde home paths)
    rendered = rendered.replace(/(?:^|[\s>])(~\/[^\s<"']+\.(?:png|jpg|jpeg|gif|webp|bmp|svg))/gi, (match, path) => {
        const absPath = path.trim().replace('~', '/home/kali');
        const src = 'serve_image.php?path=' + encodeURIComponent(absPath);
        return ` <div style="margin:6px 0;"><img src="${escapeHtml(src)}" style="max-width:100%;max-height:400px;border-radius:8px;border:1px solid var(--border);cursor:pointer;" onclick="window.open(this.src,'_blank')"></div>`;
    });
    html += rendered;

    // Show generated image if provided
    if (options.generatedImage) {
        html += `<div style="margin-top:8px;"><img src="${escapeHtml(options.generatedImage)}" style="max-width:100%;max-height:500px;border-radius:10px;border:1px solid var(--border);cursor:pointer;box-shadow:0 2px 12px rgba(0,0,0,0.3);" onclick="window.open(this.src,'_blank')"></div>`;
        if (options.genMeta) {
            html += `<div style="font-size:0.68rem;color:var(--text-muted);margin-top:4px;font-family:var(--mono);">${escapeHtml(options.genMeta)}</div>`;
        }
    }

    div.innerHTML = html;

    // Post-process: add video action buttons to YouTube/Vimeo/Rumble links
    if (role === 'assistant') {
        div.querySelectorAll('a[href]').forEach(link => {
            const href = link.getAttribute('href') || '';
            let embedUrl = null;
            let m;
            if ((m = href.match(/(?:youtube\.com\/watch\?v=|youtu\.be\/)([a-zA-Z0-9_-]{11})/))) {
                embedUrl = 'https://www.youtube.com/embed/' + m[1] + '?autoplay=1';
            } else if ((m = href.match(/vimeo\.com\/(\d+)/))) {
                embedUrl = 'https://player.vimeo.com/video/' + m[1] + '?autoplay=1';
            } else if ((m = href.match(/rumble\.com\/[\w-]+-(\w+)\.html/))) {
                embedUrl = 'https://rumble.com/embed/' + m[1] + '/';
            } else if ((m = href.match(/dailymotion\.com\/video\/([a-zA-Z0-9]+)/))) {
                embedUrl = 'https://www.dailymotion.com/embed/video/' + m[1];
            }
            if (embedUrl) {
                const btnWrap = document.createElement('span');
                btnWrap.style.cssText = 'display:inline-flex;gap:4px;margin-left:6px;vertical-align:middle;';
                const tabBtn = document.createElement('button');
                tabBtn.textContent = '↗ Tab';
                tabBtn.title = 'Open in new tab';
                tabBtn.style.cssText = 'font-size:0.68rem;padding:1px 6px;border-radius:4px;border:1px solid #30363d;background:#161b22;color:#8b949e;cursor:pointer;';
                tabBtn.onclick = (e) => { e.preventDefault(); window.open(href, '_blank'); };
                const widBtn = document.createElement('button');
                widBtn.textContent = '▶ Widget';
                widBtn.title = 'Play in floating widget';
                widBtn.style.cssText = 'font-size:0.68rem;padding:1px 6px;border-radius:4px;border:1px solid rgba(167,139,250,0.4);background:rgba(167,139,250,0.1);color:#a78bfa;cursor:pointer;';
                widBtn.onclick = (e) => {
                    e.preventDefault();
                    const title = link.textContent.substring(0, 60) || 'Video';
                    // Open as a small popup window (mini player) — YouTube blocks iframe embeds in sandboxed widgets
                    const w = 640, h = 400;
                    const left = window.screenX + (window.innerWidth - w) / 2;
                    const top = window.screenY + (window.innerHeight - h) / 2;
                    window.open(embedUrl.replace('?autoplay=1','').replace('&autoplay=1',''),
                        'kali_video_player',
                        `width=${w},height=${h},left=${left},top=${top},resizable=yes,scrollbars=no,toolbar=no,menubar=no,location=no,status=no`
                    );
                    termLog('🎬 Video player opened: ' + title, 'info');
                };
                btnWrap.appendChild(tabBtn);
                btnWrap.appendChild(widBtn);
                link.parentNode.insertBefore(btnWrap, link.nextSibling);
            }
        });
    }

    if (meta) {
        const metaDiv = document.createElement('div');
        metaDiv.className = 'msg-meta';
        // Use innerHTML if meta contains task badges, otherwise textContent
        if (meta.includes('<span')) {
            metaDiv.innerHTML = meta;
        } else {
            metaDiv.textContent = meta;
        }
        div.appendChild(metaDiv);
    }
    msgContainer.appendChild(div);
    // Syntax highlighting
    div.querySelectorAll('pre code').forEach(block => { if (window.hljs) hljs.highlightElement(block); });
    smartScroll();
    return div;
}

function escapeHtml(str) {
    const d = document.createElement('div');
    d.textContent = str;
    return d.innerHTML;
}

// === Follow-up detection ===
function detectFollowUps(text) {
    const suggestions = [];
    const lower = text.toLowerCase();
    const lines = text.split('\n').map(l => l.trim()).filter(l => l.length > 0);
    const lastLines = lines.slice(-5).join(' ').toLowerCase();

    // Pattern 1: Direct yes/no questions from Kali ("want me to...", "should I...", "shall I...")
    const offerPatterns = [
        /(?:want|like)\s+me\s+to\s+(.{8,60})\??/i,
        /(?:should|shall)\s+I\s+(.{8,60})\??/i,
        /(?:would you like)\s+(?:me to\s+)?(.{8,60})\??/i,
        /I\s+can\s+(?:also\s+)?(.{8,60})(?:\s+if you(?:'d)?\s+(?:like|want))/i,
    ];
    for (const pat of offerPatterns) {
        const m = lastLines.match(pat);
        if (m && suggestions.length < 3) {
            let action = m[1].replace(/[?.!]+$/, '').trim();
            // Capitalize first letter
            action = action.charAt(0).toUpperCase() + action.slice(1);
            if (action.length > 50) action = action.substring(0, 47) + '...';
            suggestions.push('Yes, ' + action.charAt(0).toLowerCase() + action.slice(1));
        }
    }

    // Pattern 2: Numbered options ("1. ...", "2. ...")
    const numberedOpts = text.match(/^\s*(\d+)[.)]\s+(.{5,60})$/gm);
    if (numberedOpts && numberedOpts.length >= 2 && numberedOpts.length <= 5) {
        for (const opt of numberedOpts.slice(0, 3)) {
            const cleaned = opt.replace(/^\s*\d+[.)]\s+/, '').replace(/[*_`]/g, '').trim();
            if (cleaned.length > 3 && cleaned.length <= 60 && suggestions.length < 3) {
                suggestions.push(cleaned);
            }
        }
    }

    // Pattern 3: Explicit "try" suggestions ("try running...", "you could try...")
    if (suggestions.length < 2) {
        const tryPats = [
            /(?:try|run|execute|use)\s+`([^`]{3,50})`/i,
            /you (?:could|can|might)\s+(?:try|run)\s+(.{5,50}?)(?:\.|$)/im,
        ];
        for (const pat of tryPats) {
            const m = text.match(pat);
            if (m && suggestions.length < 3) {
                let s = m[1].trim();
                if (s.length > 50) s = s.substring(0, 47) + '...';
                if (!suggestions.some(x => x.toLowerCase() === s.toLowerCase())) {
                    suggestions.push(s);
                }
            }
        }
    }

    // Pattern 4: Generic trailing question — offer "Yes" / "Tell me more"
    if (suggestions.length === 0 && /\?\s*$/.test(lastLines)) {
        suggestions.push('Yes');
        suggestions.push('Tell me more');
    }

    return suggestions.slice(0, 3);
}

function renderFollowUps(parentDiv, suggestions) {
    if (!suggestions.length) return;
    const wrap = document.createElement('div');
    wrap.className = 'followup-buttons';
    for (const s of suggestions) {
        const btn = document.createElement('button');
        btn.className = 'followup-btn';
        btn.textContent = s;
        btn.onclick = () => {
            msgInput.value = s;
            wrap.remove(); // remove buttons once clicked
            sendMessage();
        };
        wrap.appendChild(btn);
    }
    parentDiv.appendChild(wrap);
    smartScroll();
}

// === Detect file paths in Kali's response and add download buttons ===
function renderFileDownloads(parentDiv, responseText) {
    const fileExts = 'pdf|docx?|xlsx?|csv|txt|md|json|xml|html|zip|tar|gz|png|jpg|jpeg|gif|webp|svg|mp4|mp3|wav|ogg|flac|m4a';

    // Strip command blocks and code blocks — file paths inside commands are not download targets
    let cleanText = responseText
        .replace(/```[\s\S]*?```/g, '')           // fenced code blocks
        .replace(/\[CMD\][\s\S]*?\[\/CMD\]/gi, '') // CMD tags
        .replace(/^\s*[\$#>]\s+.+$/gm, '')         // shell prompt lines ($ command, # command)
        .replace(/^\s*cat\s+.+$/gm, '')            // cat commands
        .replace(/^\s*ls\s+.+$/gm, '');            // ls commands
    // Also check with backticks stripped (paths often in inline code)
    cleanText = cleanText.replace(/`([^`]+)`/g, '$1');

    const patterns = [
        // Absolute paths: /home/kali/..., /tmp/..., /mnt/...
        new RegExp('(/(?:home/kali|tmp|mnt)/[^\\s"\'<>]+\\.(?:' + fileExts + '))(?=[^a-zA-Z0-9_/]|$)', 'gi'),
        // ~/path references
        new RegExp('(~/[^\\s"\'<>]+\\.(?:' + fileExts + '))(?=[^a-zA-Z0-9_/]|$)', 'gi'),
    ];
    const found = new Set();
    for (const pat of patterns) {
        let m;
        while ((m = pat.exec(cleanText)) !== null) {
            let p = m[1].trim();
            if (p.startsWith('~')) p = p.replace('~', '/home/kali');
            // Skip image files that are already rendered inline
            if (/\.(png|jpg|jpeg|gif|webp|svg)$/i.test(p)) continue;
            found.add(p);
        }
    }
    if (!found.size) return;
    const wrap = document.createElement('div');
    wrap.style.cssText = 'margin-top:10px;padding-top:8px;border-top:1px solid rgba(255,255,255,0.08);display:flex;flex-direction:column;gap:8px;';
    const icons = {pdf:'📄',doc:'📝',docx:'📝',xls:'📊',xlsx:'📊',csv:'📊',txt:'📃',md:'📃',json:'📃',xml:'📃',html:'🌐',zip:'📦',tar:'📦',gz:'📦',mp4:'🎬',mp3:'🎵',wav:'🎵',ogg:'🎵',flac:'🎵',m4a:'🎵'};
    for (const fp of found) {
        const ext = fp.split('.').pop().toLowerCase();
        const name = fp.split('/').pop();
        const icon = icons[ext] || '📎';
        const openUrl = 'serve_file.php?path=' + encodeURIComponent(fp);
        const dlUrl = openUrl + '&download=1';
        const isAudio = /^(mp3|wav|ogg|flac|m4a)$/.test(ext);

        const item = document.createElement('div');
        item.style.cssText = 'display:flex;flex-direction:column;gap:4px;';

        if (isAudio) {
            // Audio: show player + download button
            const playerWrap = document.createElement('div');
            playerWrap.style.cssText = 'display:flex;align-items:center;gap:10px;padding:10px 14px;background:rgba(56,189,248,0.08);border:1px solid rgba(56,189,248,0.25);border-radius:10px;';
            playerWrap.innerHTML = `<span style="font-size:1.2rem;">🎵</span><div style="flex:1;display:flex;flex-direction:column;gap:4px;"><div style="font-size:0.82rem;font-family:var(--mono);color:#38bdf8;font-weight:600;">${escapeHtml(name)}</div><audio controls preload="metadata" style="width:100%;max-width:350px;height:32px;border-radius:6px;"></audio></div><a href="${escapeHtml(dlUrl)}" style="font-size:0.75rem;padding:4px 10px;background:rgba(56,189,248,0.12);border:1px solid rgba(56,189,248,0.3);border-radius:6px;color:#38bdf8;text-decoration:none;white-space:nowrap;" title="Download">⬇ Download</a>`;
            const audio = playerWrap.querySelector('audio');
            audio.src = openUrl;
            item.appendChild(playerWrap);
        } else {
            // Non-audio: download button only
            const link = document.createElement('a');
            link.href = dlUrl;
            link.style.cssText = 'display:inline-flex;align-items:center;gap:6px;padding:8px 14px;background:var(--accent-dim);border:1px solid var(--border-accent);border-radius:8px;color:var(--accent);text-decoration:none;font-size:0.82rem;font-family:var(--mono);transition:background 0.15s;';
            link.onmouseover = () => link.style.background = 'var(--green-dim)';
            link.onmouseout = () => link.style.background = 'var(--accent-dim)';
            link.innerHTML = `${icon} ${escapeHtml(name)} <span style="font-size:0.7rem;opacity:0.6;margin-left:4px;">⬇</span>`;
            item.appendChild(link);
        }

        // Verify file exists before showing
        fetch('serve_file.php?path=' + encodeURIComponent(fp) + '&check=1')
            .then(r => { if (!r.ok) item.style.display = 'none'; })
            .catch(() => { item.style.display = 'none'; });
        wrap.appendChild(item);
    }
    parentDiv.appendChild(wrap);
    smartScroll();
}

// === Copy message text ===
function copyMsg(btn) {
    const msg = btn.closest('.msg');
    // Get text content, skip the timestamp and copy button
    const clone = msg.cloneNode(true);
    clone.querySelectorAll('.msg-time, .msg-copy-btn, .msg-del-btn, .msg-meta, .followup-buttons').forEach(el => el.remove());
    const text = clone.innerText || clone.textContent;
    navigator.clipboard.writeText(text.trim()).then(() => {
        btn.textContent = '✓';
        btn.classList.add('copied');
        setTimeout(() => { btn.textContent = '📋'; btn.classList.remove('copied'); }, 1500);
    }).catch(() => {});
}

// === Delete a single message from session ===
async function deleteMsg(btn) {
    const msg = btn.closest('.msg');
    if (!msg) return;

    const result = await Swal.fire({
        title: 'Delete this message?',
        text: 'This will remove it from the session and all memory databases.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Delete',
        cancelButtonText: 'Cancel',
        confirmButtonColor: '#ef4444',
        background: '#1a1f2e',
        color: '#e5e7eb',
    });
    if (!result.isConfirmed) return;

    // Use stored raw text (set in addMessage) for reliable matching
    let text = msg.dataset.rawText || '';
    if (!text) {
        // Fallback: extract from DOM
        const clone = msg.cloneNode(true);
        clone.querySelectorAll('.msg-time, .msg-copy-btn, .msg-del-btn, .msg-meta, .followup-buttons').forEach(el => el.remove());
        text = (clone.innerText || clone.textContent).trim().slice(0, 200);
    }
    text = text.trim().slice(0, 200);

    msg.style.transition = 'opacity 0.2s';
    msg.style.opacity = '0.4';
    try {
        const resp = await api('delete_message', {session_id: currentSessionId, text_snippet: text});
        if (resp.success && (resp.removed_json > 0 || resp.removed_sql > 0)) {
            msg.style.transition = 'opacity 0.3s, max-height 0.3s';
            msg.style.opacity = '0';
            msg.style.maxHeight = '0';
            msg.style.overflow = 'hidden';
            setTimeout(() => msg.remove(), 300);
            termLog(`🗑 Deleted message (json: ${resp.removed_json}, sql: ${resp.removed_sql})`, 'info');
        } else {
            msg.style.opacity = '1';
            termLog('⚠️ Delete: message not found in session file', 'warn');
        }
    } catch(e) {
        msg.style.opacity = '1';
        termLog('❌ Delete failed: ' + e.message, 'err');
    }
}

// === Clipboard image paste (Ctrl+V) ===
document.addEventListener('paste', function(e) {
    const items = e.clipboardData?.items;
    if (!items) return;
    for (const item of items) {
        if (item.type.startsWith('image/')) {
            e.preventDefault();
            const file = item.getAsFile();
            if (!file) return;
            const ext = file.type.split('/')[1] || 'png';
            // Create a named file from the clipboard blob
            const named = new File([file], 'clipboard_' + Date.now() + '.' + ext, {type: file.type});
            pendingImage = named;
            const url = URL.createObjectURL(named);
            const preview = document.getElementById('imagePreview');
            preview.innerHTML = `<div class="chat2-image-preview">
                <img src="${url}" alt="preview">
                <span style="font-size:0.78rem;color:var(--text-secondary);">📋 Pasted image</span>
                <span class="remove-img" onclick="clearImage()">✕ Remove</span>
            </div>`;
            termLog('Image pasted from clipboard (' + Math.round(file.size / 1024) + ' KB)', 'info');
            msgInput.focus();
            return;
        }
    }
});

function showTyping() {
    const div = document.createElement('div');
    div.className = 'typing-dots';
    div.id = 'typingIndicator';
    div.innerHTML = '<span></span><span></span><span></span><span class="typing-timer" id="typingTimer">0.0s</span>';
    msgContainer.appendChild(div);
    smartScroll();
    // Start timer
    const start = performance.now();
    div._timerInterval = setInterval(() => {
        const el = document.getElementById('typingTimer');
        if (el) el.textContent = ((performance.now() - start) / 1000).toFixed(1) + 's';
    }, 100);
}

function hideTyping() {
    const el = document.getElementById('typingIndicator');
    if (el) {
        if (el._timerInterval) clearInterval(el._timerInterval);
        el.remove();
    }
}

// === Send message ===
async function sendMessage() {
    let text = msgInput.value.trim();
    if ((!text && !pendingImage && !pendingDoc && !pendingVideo) || isSending) return;

    // User is sending a message — they want to see the response, so reset scroll lock
    resetScrollLock();

    isSending = true;
    sendBtn.disabled = true;
    sendBtn.style.display = 'none';
    stopBtn.style.display = '';
    currentAbortController = new AbortController();
    msgInput.value = '';
    msgInput.style.height = 'auto';
    ytBannerDismissed = false;
    ytDetectedUrl = null;
    document.getElementById('ytBanner').classList.remove('active');

    // Remove any previous follow-up buttons
    document.querySelectorAll('.followup-buttons').forEach(el => el.remove());

  try {
    // Auto-create session on first message if none exists
    if (!currentSessionId) {
        const title = text.length > 40 ? text.substring(0, 40) + '…' : text;
        const sData = await api('new_session', {title});
        if (sData.success) {
            currentSessionId = sData.id;
            updateSessionBadge(title);
            termLog('Auto-created session: ' + currentSessionId, 'cmd');
            loadSessions();
        }
    }

    // === Phase 7: Read pending image as base64 ===
    let imageBase64 = null;
    let imageUrl = null;
    let uploadedPath = null;
    if (pendingImage) {
        try {
            imageBase64 = await new Promise((resolve, reject) => {
                const reader = new FileReader();
                reader.onload = () => resolve(reader.result.split(',')[1]); // strip data:...;base64,
                reader.onerror = reject;
                reader.readAsDataURL(pendingImage);
            });
            imageUrl = URL.createObjectURL(pendingImage);
            termLog('Image encoded: ' + pendingImage.name + ' (' + Math.round(imageBase64.length * 0.75 / 1024) + ' KB)', 'info');

            // Upload to server for persistence
            const upResp = await fetch('chat2.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'image_upload', image_base64: imageBase64, filename: pendingImage.name})
            });
            const upData = await upResp.json();
            if (upData.success) {
                uploadedPath = upData.path;
                termLog('Image saved: ' + upData.path, 'info');
            }
        } catch (e) {
            termLog('Image read failed: ' + e.message, 'err');
        }
        clearAttachment();
    }

    // === Face ID — auto-run if image attached and message suggests identification ===
    let faceIdInjection = '';
    if (uploadedPath && imageBase64) {
        const lower = text.toLowerCase();
        const facePatterns = /\b(who|identify|recognize|face|person|people|detect faces|face id|facial|know this|seen this|seen before|is this|is that)\b/i;
        if (facePatterns.test(text)) {
            try {
                termLog('🔍 Running Face ID...', 'cmd');
                const faceResp = await fetch('chat2.php', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({action: 'face_id', image_path: uploadedPath, command: 'identify'})
                });
                const faceData = await faceResp.json();
                if (faceData.success && faceData.output) {
                    termLog('Face ID result: ' + faceData.output.substring(0, 100), 'info');
                    faceIdInjection = `\n\n[FACE ID ANALYSIS]\n${faceData.output}\n[END FACE ID]\nThe above is the result of running face recognition on the attached image. Use this information in your response. If faces were identified, tell Master who was found. If no known faces, mention that.`;
                }
            } catch (e) {
                termLog('Face ID failed: ' + e.message, 'warn');
                if (e.name === 'AbortError') throw e;
            }
        }
    }

    // === Document upload + text extraction ===
    let docInjection = '';
    let docName = '';
    if (pendingDoc) {
        try {
            const docBase64 = await new Promise((resolve, reject) => {
                const reader = new FileReader();
                reader.onload = () => resolve(reader.result.split(',')[1]);
                reader.onerror = reject;
                reader.readAsDataURL(pendingDoc);
            });
            docName = pendingDoc.name;
            termLog('Uploading document: ' + docName + ' (' + (pendingDoc.size/1024).toFixed(1) + ' KB)', 'info');

            // Upload file
            const upResp = await fetch('chat2.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'doc_upload', file_base64: docBase64, filename: docName})
            });
            const upData = await upResp.json();
            if (upData.success) {
                termLog('Document saved: ' + upData.path, 'dim');
                // Extract text
                const exResp = await fetch('chat2.php', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({action: 'doc_extract', filepath: upData.path})
                });
                const exData = await exResp.json();
                if (exData.success && exData.text) {
                    termLog(`Document extracted: ${exData.chars} chars (~${exData.tokens_est} tok) via ${exData.method}`, 'info');
                    docInjection = `\n\n[ATTACHED DOCUMENT: ${docName}]\n${exData.text}\n[END DOCUMENT]\n\nIMPORTANT: Master attached the above document. Read it carefully and respond to their message based on its contents. Reference specific parts when relevant.`;
                } else {
                    termLog('Document extraction failed: ' + (exData.error || 'empty'), 'err');
                    docInjection = `\n\n[ATTACHED DOCUMENT: ${docName} — text extraction failed: ${exData.error || 'empty content'}. Let Master know.]`;
                }
            }
        } catch (e) {
            termLog('Document upload failed: ' + e.message, 'err');
        }
        clearAttachment();
    }

    // === YouTube transcription — if a YouTube URL is attached or detected in message ===
    let ytInjection = '';
    const ytUrl = pendingYouTube || null;
    if (ytUrl) {
        pendingYouTube = null;
        document.getElementById('imagePreview').innerHTML = '';
        try {
            termLog('▶️ Transcribing YouTube: ' + ytUrl, 'cmd');
            const banner = document.getElementById('ytBanner');
            const bannerText = document.getElementById('ytBannerText');
            bannerText.textContent = '⏳ Downloading audio...';
            banner.classList.add('active');
            const stages = [
                [5000, '⏳ Extracting audio track...'],
                [10000, '⏳ Transcribing with Whisper...'],
                [30000, '⏳ Still transcribing (long video?)...'],
                [60000, '⏳ Almost there...'],
            ];
            const timers = stages.map(([ms, msg]) => setTimeout(() => { bannerText.textContent = msg; }, ms));

            const ytResp = await fetch('youtube_api.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({url: ytUrl, language: 'en'}),
                signal: currentAbortController ? currentAbortController.signal : undefined
            });
            const ytData = await ytResp.json();
            timers.forEach(clearTimeout);
            banner.classList.remove('active');

            if (ytData.success && ytData.text) {
                const transcript = ytData.text.length > 15000
                    ? ytData.text.substring(0, 15000) + `\n\n[Truncated — full video is ${ytData.word_count} words]`
                    : ytData.text;
                termLog(`✅ Transcribed: "${ytData.title}" — ${ytData.duration_formatted}, ${ytData.word_count} words`, 'info');
                if (typeof showTaskIndicator === 'function') showTaskIndicator('whisper', 'YouTube · ' + ytData.duration_formatted);
                ytInjection = `\n\n[YouTube Transcript: ${ytData.title} (${ytData.duration_formatted}, ${ytData.word_count} words)]\n${transcript}\n[End YouTube Transcript]`;
            } else {
                termLog('YouTube transcription failed: ' + (ytData.error || 'unknown'), 'warn');
                ytInjection = `\n\n[YouTube transcription failed: ${ytData.error || 'unknown'}. URL was: ${ytUrl}]`;
            }
        } catch (e) {
            termLog('YouTube transcribe error: ' + e.message, 'warn');
            document.getElementById('ytBanner').classList.remove('active');
            if (e.name === 'AbortError') throw e;
        }
    }

    // === Video/audio file transcription — if a video/audio file is attached ===
    let videoInjection = '';
    let videoName = '';
    if (pendingVideo) {
        try {
            videoName = pendingVideo.name;
            const videoSize = (pendingVideo.size / 1024 / 1024).toFixed(1);
            termLog(`🎬 Transcribing video: ${videoName} (${videoSize} MB)`, 'cmd');

            const banner = document.getElementById('ytBanner');
            const bannerText = document.getElementById('ytBannerText');
            bannerText.textContent = '⏳ Uploading video...';
            banner.classList.add('active');

            const stages = [
                [3000, '⏳ Extracting audio...'],
                [10000, '⏳ Transcribing with Whisper...'],
                [30000, '⏳ Still transcribing (long file?)...'],
                [60000, '⏳ Almost there...'],
            ];
            const timers = stages.map(([ms, msg]) => setTimeout(() => { bannerText.textContent = msg; }, ms));

            // Upload via FormData (multipart)
            const formData = new FormData();
            formData.append('video_file', pendingVideo);

            const vidResp = await fetch('video_transcribe_api.php', {
                method: 'POST',
                body: formData,
                signal: currentAbortController ? currentAbortController.signal : undefined
            });
            const vidData = await vidResp.json();
            timers.forEach(clearTimeout);
            banner.classList.remove('active');

            if (vidData.success && vidData.text) {
                const transcript = vidData.text.length > 15000
                    ? vidData.text.substring(0, 15000) + `\n\n[Truncated — full file is ${vidData.word_count} words]`
                    : vidData.text;
                termLog(`✅ Transcribed: "${videoName}" — ${vidData.duration_formatted}, ${vidData.word_count} words`, 'info');
                if (typeof showTaskIndicator === 'function') showTaskIndicator('whisper', videoName);
                videoInjection = `\n\n[Video/Audio Transcript: ${videoName} (${vidData.duration_formatted}, ${vidData.word_count} words)]\n${transcript}\n[End Video/Audio Transcript]`;
            } else {
                termLog('Video transcription failed: ' + (vidData.error || 'unknown'), 'warn');
                videoInjection = `\n\n[Video transcription failed: ${vidData.error || 'unknown'}. File was: ${videoName}]`;
            }
        } catch (e) {
            termLog('Video transcribe error: ' + e.message, 'warn');
            document.getElementById('ytBanner').classList.remove('active');
            if (e.name === 'AbortError') throw e;
        }
        clearAttachment();
    }

    // Add user message (with image thumbnail if attached)
    const msgOptions = {imageUrl: imageUrl || null};
    if (docName) msgOptions.docName = docName;
    if (videoName) msgOptions.videoName = videoName;
    const displayText = text || (imageUrl ? '📷 [image]' : '');
    addMessage('user', displayText + (docName ? `\n📎 ${docName}` : '') + (videoName ? `\n🎬 ${videoName}` : ''), '', null, msgOptions);
    chatHistory.push({role: 'user', content: text || (imageUrl ? '[image attached]' : '')});
    saveMsg('user', text || (imageUrl ? '[image attached]' : ''), uploadedPath ? {image: uploadedPath} : (docName ? {doc: docName} : (videoName ? {video: videoName} : {})));

    // Save YouTube transcript separately so it lands in memory
    if (ytInjection) {
        saveMsg('user', ytInjection.trim(), {type: 'youtube_transcript', hidden: true});
    }

    // Save video transcript separately so it lands in memory
    if (videoInjection) {
        saveMsg('user', videoInjection.trim(), {type: 'video_transcript', hidden: true});
    }

    const model = modelSelect.value;
    const source = sourceSelect.value;

    // === @Swarm tag detection — only triggers if @Swarm is the COMMAND (at start or after greeting) ===
    // Patterns: "@Swarm predict X", "Hey Kali @Swarm predict X", "Kali, @Swarm predict X"
    // Does NOT trigger on: "how do you feel about @Swarm" or "what is @Swarm"
    const swarmCmdMatch = text.match(/^(?:hey\s+kali[,!.]?\s*|kali[,!.]?\s*)?@swarm\s+(.+)/i);
    if (swarmCmdMatch) {
        const swarmQuestion = swarmCmdMatch[1].trim();
        termLog('🐟 @Swarm detected — launching swarm in background...', 'cmd');
        try {
            const swResp = await fetch('chat2.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'swarm_launch', question: swarmQuestion})
            });
            const swData = await swResp.json();
            if (swData.success) {
                termLog('🐟 Swarm launched (PID: ' + (swData.pid || '?') + ')', 'info');
                addMessage('assistant', `🐟 **Swarm Intelligence launched!**\n\nQuestion: *${swarmQuestion}*\n\nAgents are reasoning in the background. Watch the widget for live progress.\nI'll check the results when they're ready.`, '', null, {});
                saveMsg('assistant', `🐟 Swarm launched for: ${swarmQuestion}`, {type: 'swarm_launch'});
            } else {
                addMessage('assistant', `❌ Swarm failed to launch: ${swData.error || 'unknown error'}`, '', null, {});
            }
        } catch (e) {
            termLog('Swarm launch error: ' + e.message, 'err');
            addMessage('assistant', `❌ Swarm launch error: ${e.message}`, '', null, {});
        }
        isSending = false;
        sendBtn.disabled = false;
        sendBtn.style.display = '';
        stopBtn.style.display = 'none';
        return; // Skip normal model call
    }

    // === @OSINT tag detection ===
    const osintMatch = text.match(/^(?:hey\s+kali[,!.]?\s*|kali[,!.]?\s*)?@osint\s+(.+)/i);
    if (osintMatch) {
        const osintTarget = osintMatch[1].trim();
        termLog('🔍 @OSINT detected — running recon on: ' + osintTarget, 'cmd');
        addMessage('assistant', `🔍 **OSINT recon started**\n\nTarget: *${osintTarget}*\n\nRunning theHarvester, Sherlock, Holehe, WHOIS and web search... this takes 1-2 minutes.`, '', null, {});
        try {
            const r = await fetch('chat2.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'at_tool_run', tool: 'osint', query: osintTarget})
            });
            const d = await r.json();
            if (d.success) {
                // Re-send with data injected
                text = `@OSINT results for "${osintTarget}" — analyze and summarize these findings:\n\n${d.output}`;
            } else {
                addMessage('assistant', `❌ OSINT failed: ${d.error || 'unknown'}`, '', null, {});
                isSending = false; sendBtn.disabled = false; sendBtn.style.display = ''; stopBtn.style.display = 'none';
                return;
            }
        } catch(e) {
            termLog('OSINT error: ' + e.message, 'err');
        }
    }

    // === @Trading tag detection ===
    const tradingMatch = text.match(/^(?:hey\s+kali[,!.]?\s*|kali[,!.]?\s*)?@trading\s+(.+)/i);
    if (tradingMatch) {
        const tradingSymbol = tradingMatch[1].trim();
        termLog('📈 @Trading detected — fetching data for: ' + tradingSymbol, 'cmd');
        addMessage('assistant', `📈 **Trading analysis started**\n\nSymbol: *${tradingSymbol}*\n\nFetching live price, technicals and news...`, '', null, {});
        try {
            const r = await fetch('chat2.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'at_tool_run', tool: 'trading', query: tradingSymbol})
            });
            const d = await r.json();
            if (d.success) {
                text = `@Trading data for "${tradingSymbol}" — analyze this market data and give your assessment:\n\n${d.output}`;
            } else {
                addMessage('assistant', `❌ Trading data failed: ${d.error || 'unknown'}`, '', null, {});
                isSending = false; sendBtn.disabled = false; sendBtn.style.display = ''; stopBtn.style.display = 'none';
                return;
            }
        } catch(e) {
            termLog('Trading error: ' + e.message, 'err');
        }
    }

    // === @Shopping tag detection ===
    const shoppingMatch = text.match(/^(?:hey\s+kali[,!.]?\s*|kali[,!.]?\s*)?@shopping\s+(.+)/i);
    if (shoppingMatch) {
        const shoppingQuery = shoppingMatch[1].trim();
        termLog('🛒 @Shopping detected — researching: ' + shoppingQuery, 'cmd');
        addMessage('assistant', `🛒 **Shopping research started**\n\nProduct: *${shoppingQuery}*\n\nSearching prices, reviews and alternatives...`, '', null, {});
        try {
            const r = await fetch('chat2.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'at_tool_run', tool: 'shopping', query: shoppingQuery})
            });
            const d = await r.json();
            if (d.success) {
                text = `@Shopping research for "${shoppingQuery}" — analyze these results and give a clear buy recommendation:\n\n${d.output}`;
            } else {
                addMessage('assistant', `❌ Shopping research failed: ${d.error || 'unknown'}`, '', null, {});
                isSending = false; sendBtn.disabled = false; sendBtn.style.display = ''; stopBtn.style.display = 'none';
                return;
            }
        } catch(e) {
            termLog('Shopping error: ' + e.message, 'err');
        }
    }

    // === @News tag detection ===
    const newsMatch = text.match(/^(?:hey\s+kali[,!.]?\s*|kali[,!.]?\s*)?@news\s+(.+)/i);
    if (newsMatch) {
        const newsTopic = newsMatch[1].trim();
        termLog('📰 @News detected — briefing on: ' + newsTopic, 'cmd');
        addMessage('assistant', `📰 **News briefing started**\n\nTopic: *${newsTopic}*\n\nPulling latest news, analysis and context...`, '', null, {});
        try {
            const r = await fetch('chat2.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'at_tool_run', tool: 'news', query: newsTopic})
            });
            const d = await r.json();
            if (d.success) {
                text = `@News briefing on "${newsTopic}" — summarize what's happening and what it means:\n\n${d.output}`;
            } else {
                addMessage('assistant', `❌ News briefing failed: ${d.error || 'unknown'}`, '', null, {});
                isSending = false; sendBtn.disabled = false; sendBtn.style.display = ''; stopBtn.style.display = 'none';
                return;
            }
        } catch(e) {
            termLog('News error: ' + e.message, 'err');
        }
    }

    // === @Pentest tag detection ===
    const pentestMatch = text.match(/^(?:hey\s+kali[,!.]?\s*|kali[,!.]?\s*)?@pentest\s+(.+)/i);
    if (pentestMatch) {
        const pentestTarget = pentestMatch[1].trim();
        termLog('🔓 @Pentest detected — recon on: ' + pentestTarget, 'cmd');
        addMessage('assistant', `🔓 **Pentest recon started**\n\nTarget: *${pentestTarget}*\n\nRunning nmap, nikto, gobuster, theHarvester... this takes 2-5 minutes.`, '', null, {});
        try {
            const r = await fetch('chat2.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'at_tool_run', tool: 'pentest', query: pentestTarget})
            });
            const d = await r.json();
            if (d.success) {
                text = `@Pentest recon results for "${pentestTarget}" — analyze findings, identify attack surface and suggest next steps:\n\n${d.output}`;
            } else {
                addMessage('assistant', `❌ Pentest recon failed: ${d.error || 'unknown'}`, '', null, {});
                isSending = false; sendBtn.disabled = false; sendBtn.style.display = ''; stopBtn.style.display = 'none';
                return;
            }
        } catch(e) {
            termLog('Pentest error: ' + e.message, 'err');
        }
    }

    // === @Social tag detection ===
    const socialMatch = text.match(/^(?:hey\s+kali[,!.]?\s*|kali[,!.]?\s*)?@social\s+(.+)/i);
    if (socialMatch) {
        const socialQuery = socialMatch[1].trim();
        termLog('💬 @Social detected — searching: ' + socialQuery, 'cmd');
        addMessage('assistant', `💬 **Social search started**\n\nQuery: *${socialQuery}*\n\nSearching X, Facebook, Reddit, Instagram, Threads, TikTok, Truth Social, LinkedIn, YouTube, Pinterest, Telegram, Discord, Mastodon, Bluesky, Upscrolled... this takes 1-3 minutes.`, '', null, {});
        try {
            const r = await fetch('chat2.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'at_tool_run', tool: 'social', query: socialQuery})
            });
            const d = await r.json();
            if (d.success) {
                text = `@Social search results for "${socialQuery}" — analyze findings, show profiles found, highlight key posts and sentiment:\n\n${d.output}`;
            } else {
                addMessage('assistant', `❌ Social search failed: ${d.error || 'unknown'}`, '', null, {});
                isSending = false; sendBtn.disabled = false; sendBtn.style.display = ''; stopBtn.style.display = 'none';
                return;
            }
        } catch(e) {
            termLog('Social error: ' + e.message, 'err');
        }
    }

    // === @Custom tag detection ===
    const customMatch = text.match(/^(?:hey\s+kali[,!.]?\s*|kali[,!.]?\s*)?@custom\s+(.+)/i);
    if (customMatch) {
        const customRole = customMatch[1].trim();
        termLog('🎭 @Custom persona: ' + customRole, 'cmd');
        // Inject persona into the message as a system instruction prefix
        text = `[SYSTEM PERSONA OVERRIDE] You are now operating as: ${customRole}. Adopt this role fully — use the expertise, terminology, and analytical framework of this role. Be specific, professional, and practical. Do not break character. Master's request follows:\n\n${customRole}`;
    }

    // === Phase 7: Image generation detection ===
    let genInjection = '';
    let generatedImagePath = null;
    let genMeta = '';
    let imageGenerated = false;
    try {
        termLog('Checking for image gen intent...', 'dim');
        // Quick intent check first (fast — just pattern matching, no ComfyUI call)
        const intentResp = await fetch('chat2.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'image_generate', message: text}),
            signal: currentAbortController ? currentAbortController.signal : undefined
        });
        const genData = await intentResp.json();
        termLog('Image gen result: has_gen=' + (genData.has_gen || false) + ' gen_success=' + (genData.gen_success || false) + ' reason=' + (genData.reason || genData.error || 'none'), 'dim');
        if (genData.success && genData.has_gen) {
            if (genData.gen_success) {
                imageGenerated = true;
                switchLeftTab('terminal');
                termLog(`🎨 Image generated: "${genData.prompt}"`, 'cmd');
                termLog(`${genData.width}x${genData.height} · seed:${genData.seed} · ${genData.gen_time}s`, 'info');
                termLog(`Serve URL: ${genData.filepath}`, 'dim');
                generatedImagePath = genData.filepath;
                genMeta = `${genData.width}×${genData.height} · seed:${genData.seed} · ${genData.gen_time}s`;
                if (typeof showTaskIndicator === 'function') showTaskIndicator('imagegen', genMeta);
                genInjection = `\n\n[IMAGE GENERATED SUCCESSFULLY]\nThe image has been generated and is already displayed to Master below your message. Prompt used: "${genData.prompt}"\nDo NOT include any image links, file paths, or markdown image tags in your response. The image is already shown. Just acknowledge it naturally — describe what you imagine the image looks like based on the prompt.`;
            } else {
                termLog('🎨 Image gen failed: ' + (genData.error || 'unknown'), 'err');
                genInjection = `\n\n[IMAGE GENERATION FAILED]\nError: ${genData.error || 'unknown'}\nLet Master know the image generation didn't work this time.`;
            }
        }
    } catch (e) {
        termLog('Image gen check failed: ' + e.message, 'warn');
        if (e.name === 'AbortError') throw e;
    }

    // === File generation detection ===
    let fileGenType = null;
    let fileGenInjection = '';
    if (!imageGenerated) {
        try {
            const fdResp = await fetch('chat2.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'file_detect', message: text})
            });
            const fdData = await fdResp.json();
            if (fdData.success && fdData.detected) {
                fileGenType = fdData.file_type;
                termLog(`📄 File gen detected: ${fileGenType}`, 'cmd');
                fileGenInjection = `\n\n[FILE GENERATION REQUEST: Master wants a ${fileGenType.toUpperCase()} file]\nIMPORTANT: Structure your response so the content can be extracted into a ${fileGenType} file.\n- Start with a clear title on the first line (this becomes the document title)\n- Write the full report/document content below\n- For XLSX: format data as a markdown table so it can be parsed into rows\n- Write the actual content — don't just describe what you would write\n- The system will automatically generate the file from your response`;
            }
        } catch (e) {
            termLog('File detect failed: ' + e.message, 'warn');
            if (e.name === 'AbortError') throw e;
        }
    }

    // === Phase 4: Pre-execution — detect and run commands (skip if image was generated) ===
    let preexecInjection = '';
    if (!imageGenerated) {
    try {
        termLog('Checking for command intent...', 'dim');
        const detectResp = await fetch('chat2.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'preexec_detect', message: text}),
            signal: currentAbortController ? currentAbortController.signal : undefined
        });
        const detectData = await detectResp.json();

        if (detectData.success && detectData.has_command) {
            // Show command BEFORE execution
            switchLeftTab('terminal');
            termLog(`⚡ Command detected: ${detectData.command}`, 'cmd');
            termLog(`Extracted by ${detectData.preexec_model}`, 'info');

            // Check if this is a long-running command — run in background if so
            const cmd = detectData.command.toLowerCase();
            const longRunners = ['nmap', 'nikto', 'sqlmap', 'wpscan', 'hydra', 'gobuster', 'dirb',
                'ffuf', 'masscan', 'enum4linux', 'smbclient', 'wget', 'curl.*-o', 'apt install',
                'apt update', 'apt upgrade', 'pip install', 'git clone', 'find /', 'locate',
                'updatedb', 'rsync', 'scp', 'dd ', 'tar.*-c', 'zip ', 'unzip', 'hashcat',
                'john', 'aircrack', 'reaver', 'wifite', 'theHarvester', 'amass', 'subfinder',
                'nuclei', 'feroxbuster', 'searchsploit'];
            const isLongRunning = longRunners.some(lr => cmd.includes(lr));

            if (isLongRunning) {
                // Background execution — return immediately, notify when done
                termLog(`🔄 Long-running command — launching in background...`, 'warn');
                try {
                    const bgResp = await fetch('bg_task.php', {
                        method: 'POST',
                        headers: {'Content-Type': 'application/json'},
                        body: JSON.stringify({
                            action: 'start',
                            command: detectData.command,
                            description: detectData.command.substring(0, 100),
                            session_id: currentSessionId
                        })
                    });
                    const bgData = await bgResp.json();
                    if (bgData.success) {
                        termLog(`✓ Task ${bgData.task_id} running in background (PID ${bgData.pid})`, 'info');
                        termLog(`You'll get a notification when it completes.`, 'info');
                        termLog('─────────────────────────', 'dim');
                        preexecInjection = `\n\n[SYSTEM: Background task started]\nCommand: ${detectData.command}\nTask ID: ${bgData.task_id}\nStatus: Running in background — Master will be notified when complete.\n\nTell Master the task is running in the background and they'll get a notification when it's done. Don't make up results.`;
                    } else {
                        termLog('✗ Background launch failed: ' + (bgData.error || 'unknown'), 'err');
                    }
                } catch (bgErr) {
                    termLog('✗ Background launch error: ' + bgErr.message, 'err');
                }
            } else {
                // Normal synchronous execution (fast commands)
                termLog(`Executing...`, 'warn');

            // Now run it
            const runResp = await fetch('chat2.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'preexec_run', command: detectData.command}),
                signal: currentAbortController ? currentAbortController.signal : undefined
            });
            const runData = await runResp.json();

            if (runData.success) {
                termLog(`✓ Done in ${runData.exec_time}s`, 'info');
                const outLines = (runData.output || '').split('\n');
                const displayLines = outLines.slice(0, 30);
                displayLines.forEach(l => termLog(l, 'dim'));
                if (outLines.length > 30) termLog(`... (${outLines.length - 30} more lines)`, 'dim');
                termLog('─────────────────────────', 'dim');

                // If output contains markdown images, don't wrap in code block (model would treat them as code)
                const hasImages = /!\[.*?\]\(https?:\/\//.test(runData.output);
                const outputBlock = hasImages
                    ? `Real output (contains inline images — preserve ![alt](url) tags exactly):\n${runData.output}`
                    : `Real output:\n\`\`\`\n${runData.output}\n\`\`\``;
                preexecInjection = `\n\n[SYSTEM PRE-EXECUTED COMMAND]\nCommand: ${detectData.command}\n${outputBlock}\nRULES:\n- The command and output are already shown in the Terminal panel. Do NOT repeat the command or show it in a code block.\n- Do NOT include the raw command text in your response.\n- Just present the RESULTS naturally — summarize, format the data nicely, highlight key findings.\n- Do NOT fabricate data. Do NOT claim you ran the command — the system ran it.\n- If the output is a table or list, format it as a clean readable table or bullet points.\n- IMPORTANT: If the output contains markdown image tags like ![alt](url), you MUST include them EXACTLY as-is in your response. They render as inline images in the chat. Do NOT strip them, do NOT convert them to text links, do NOT put them inside code blocks.`;
            } else {
                termLog('✗ Execution failed: ' + (runData.error || 'unknown'), 'err');
            }
            } // end else (not long-running)
        }
    } catch (e) {
        termLog('Pre-exec check failed: ' + e.message, 'warn');
        if (e.name === 'AbortError') throw e;
    }
    } // end if (!imageGenerated)

    // === Phase 6: Task Model Routing — coding/vision auto-delegation (skip if image generated) ===
    let taskInjection = '';
    let taskRouted = false;
    let taskRouteInfo = null; // hoisted for badge rendering
    if (!imageGenerated) {
    try {
        const routeResp = await fetch('chat2.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({
                action: 'task_route',
                message: text,
                has_image: !!imageBase64,
                image_base64: imageBase64 || null
            }),
            signal: currentAbortController ? currentAbortController.signal : undefined
        });
        const routeData = await routeResp.json();
        if (routeData.success && routeData.routed) {
            taskRouted = true;
            taskRouteInfo = routeData; // save for badge
            switchLeftTab('terminal');
            termLog(`🔀 Task routed: ${routeData.task_label} → ${routeData.task_model}`, 'cmd');
            termLog(`${routeData.task_tokens} tok · ${routeData.task_duration}s`, 'info');
            // Show topbar indicator
            const indicatorType = {image_analysis: 'vision', coding: 'coding'}[routeData.task_type] || 'vision';
            if (typeof showTaskIndicator === 'function') showTaskIndicator(indicatorType, routeData.task_model);

            taskInjection = `\n\n[${routeData.task_label} by ${routeData.task_model}]\n${routeData.task_response}\n[End ${routeData.task_label}]\n\nIMPORTANT: The above analysis was done by a specialized ${routeData.task_label.toLowerCase()} model. Use it to inform your response to Master. Present the findings naturally — don't mention the routing.`;
        } else if (routeData.reason) {
            termLog(`⚠️ Task routing skipped: ${routeData.reason}`, 'warn');
        }
    } catch (e) {
        termLog('Task route check failed: ' + e.message, 'warn');
        if (e.name === 'AbortError') throw e;
    }
    } // end if (!imageGenerated)

    // Build the message to send (with all injections)
    const messageToSend = text + ytInjection + videoInjection + faceIdInjection + docInjection + preexecInjection + taskInjection + genInjection + fileGenInjection;

    // === Phase 10: Retrieve memory context ===
    let retrievedContext = '';
    try {
        const ctxResp = await fetch('chat2.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'context_retrieve', message: text}),
            signal: currentAbortController ? currentAbortController.signal : undefined
        });
        const ctxData = await ctxResp.json();
        if (ctxData.success && ctxData.context) {
            retrievedContext = ctxData.context;
            termLog(`Memory: ${ctxData.chars} chars (~${ctxData.tokens_est} tok)`, 'dim');
        }
    } catch (e) {
        termLog('Context retrieval failed: ' + e.message, 'warn');
        if (e.name === 'AbortError') throw e;
    }

    termLog(`Sending to ${model} on ${source}...`, 'cmd');
    const statusParts = [];
    if (preexecInjection) statusParts.push('Command ran');
    if (taskRouted) statusParts.push('Task routed');
    if (imageGenerated) statusParts.push('Image generated');
    statusParts.push('Streaming...');
    modelInfo.textContent = statusParts.join(' · ');
    showTyping();

    const startTime = performance.now();

    try {
        // Step 1: Ask PHP to build the payload (system prompt, context, options)
        const sendPayload = {
                action: 'send',
                message: messageToSend,
                model: model,
                source: source,
                thinking: document.getElementById('thinkingToggle').checked,
                history: chatHistory.slice(-20),
                context: retrievedContext
        };
        // Only pass image to main model if task routing did NOT already handle it.
        // If taskRouted=true, the vision model already described the image and injected
        // the result as text — sending raw base64 to a text-only model (e.g. glm-5.2:cloud)
        // causes it to return 0 tokens.
        if (imageBase64 && !taskRouted) {
            // Check if the main model is likely vision-capable (vl/vision in name)
            const mainModelLower = model.toLowerCase();
            const isMainModelVision = /\b(vl|vision|minicpm-v|llava|bakllava)\b/.test(mainModelLower);
            if (isMainModelVision) {
                sendPayload.image_base64 = imageBase64;
            } else {
                // Main model is text-only — sending raw image would return 0 tokens.
                // Inject a note so the model can explain the issue.
                termLog('⚠️ Image not sent to text-only model ' + model + ' (vision routing failed)', 'warn');
                sendPayload.message += '\n\n[SYSTEM NOTE: An image was attached but could not be analyzed. The image analysis model is unavailable or returned an error. Let Master know the image could not be processed and suggest checking the Image Analysis model in Settings > Tools.]';
            }
        }
        const prepResp = await fetch('chat2.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(sendPayload),
            signal: currentAbortController ? currentAbortController.signal : undefined
        });
        const prepData = await prepResp.json();
        if (!prepData.success) {
            hideTyping();
            addMessage('assistant', '⚠️ Error: ' + (prepData.error || 'unknown'));
            termLog('Prep error: ' + (prepData.error || 'unknown'), 'err');
            isSending = false; sendBtn.disabled = false; sendBtn.style.display = ''; stopBtn.style.display = 'none'; currentAbortController = null; msgInput.focus();
            return;
        }

        // Step 2: Stream directly from Ollama (browser → Ollama, no PHP blocking)
        const ollamaResp = await fetch(prepData.host + '/api/chat', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(prepData.payload),
            signal: currentAbortController ? currentAbortController.signal : undefined
        });

        hideTyping();

        // Create streaming message bubble
        const streamDiv = document.createElement('div');
        streamDiv.className = 'msg assistant';
        const now = new Date();
        const ts = now.toLocaleString('en-US', {month:'short', day:'numeric', hour:'numeric', minute:'2-digit', hour12:true});
        streamDiv.innerHTML = `<div class="msg-time">Kali · ${ts}</div><div class="msg-stream-content"></div>`;
        msgContainer.appendChild(streamDiv);
        const streamContent = streamDiv.querySelector('.msg-stream-content');

        let fullText = '';
        let tokenCount = 0;
        let streamModel = model;
        let tokPerSec = 0;

        // Read Ollama's NDJSON stream
        const reader = ollamaResp.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';

        while (true) {
            const {done, value} = await reader.read();
            if (done) break;

            buffer += decoder.decode(value, {stream: true});
            const lines = buffer.split('\n');
            buffer = lines.pop();

            for (const line of lines) {
                if (!line.trim()) continue;
                let chunk;
                try { chunk = JSON.parse(line); } catch(e) { continue; }

                if (chunk.done) {
                    streamModel = chunk.model || model;
                    const evalCount = chunk.eval_count || 0;
                    const evalDuration = (chunk.eval_duration || 0) / 1e9;
                    tokPerSec = (evalDuration > 0 && evalCount > 0) ? parseFloat((evalCount / evalDuration).toFixed(1)) : 0;
                    tokenCount = evalCount || tokenCount;
                    if (tokPerSec === 0 && tokenCount > 0) {
                        const elapsed = (performance.now() - startTime) / 1000;
                        tokPerSec = parseFloat((tokenCount / elapsed).toFixed(1));
                    }
                } else {
                    // Native Ollama thinking support (message.thinking field)
                    const nativeThink = chunk.message?.thinking || '';
                    if (nativeThink) {
                        tokenCount++;
                        if (!window._kaliThinkBuf) window._kaliThinkBuf = '';
                        window._kaliThinkBuf += nativeThink;
                        if (thinkingBody.querySelector('span')) thinkingBody.innerHTML = '';
                        // Live-update the current streaming entry (tagged data-live)
                        const thinkTs = now.toLocaleString('en-US', {month:'short', day:'numeric', hour:'numeric', minute:'2-digit', second:'2-digit', hour12:true});
                        let liveEntry = thinkingBody.querySelector('.thinking-entry[data-live="1"]');
                        if (!liveEntry) {
                            thinkingBody.insertAdjacentHTML('beforeend', renderThinkingEntry(window._kaliThinkBuf, thinkTs));
                            liveEntry = thinkingBody.querySelector('.thinking-entry:last-child');
                            liveEntry.dataset.live = '1';
                        } else {
                            liveEntry.querySelector('.think-time').innerHTML = `🧠 ${thinkTs}`;
                            const parsed = new DOMParser().parseFromString(renderThinkingEntry(window._kaliThinkBuf, thinkTs), 'text/html');
                            liveEntry.querySelector('.think-body').innerHTML = parsed.querySelector('.think-body').innerHTML;
                        }
                        thinkingBody.scrollTop = thinkingBody.scrollHeight;
                        // Auto-expand thinking panel (only once per response, respect manual collapse)
                        if (!window._kaliThinkExpanded) {
                            const thinkPanel = document.querySelector('.chat2-thinking');
                            if (thinkPanel && thinkPanel.classList.contains('collapsed')) thinkPanel.classList.remove('collapsed');
                            window._kaliThinkExpanded = true;
                        }
                        streamContent.innerHTML = '<span style="color:var(--text-muted);font-style:italic;">thinking...</span>';
                        smartScroll();
                        const elapsed = (performance.now() - startTime) / 1000;
                        const liveTokSec = elapsed > 0 ? (tokenCount / elapsed).toFixed(1) : 0;
                        modelInfo.textContent = `🧠 ${tokenCount} tok · ${liveTokSec} tok/s · ${elapsed.toFixed(1)}s`;
                    }

                    const token = chunk.message?.content || '';
                    if (token) {
                        fullText += token;
                        tokenCount++;

                        // Live render
                        let displayText = fullText;
                        let thinkContent = '';
                        // Fallback: parse <think> tags for models without native thinking
                        const thinkMatch = displayText.match(/<think>([\s\S]*?)(<\/think>|$)/);
                        if (thinkMatch) {
                            thinkContent = thinkMatch[1];
                            if (thinkMatch[2] === '</think>') {
                                displayText = displayText.replace(/<think>[\s\S]*?<\/think>\s*/g, '');
                            } else {
                                displayText = '';
                            }
                            if (thinkingBody.querySelector('span')) thinkingBody.innerHTML = '';
                            const thinkTs = now.toLocaleString('en-US', {month:'short', day:'numeric', hour:'numeric', minute:'2-digit', second:'2-digit', hour12:true});
                            if (thinkingBody.querySelector('span')) thinkingBody.innerHTML = '';
                            let liveEntry = thinkingBody.querySelector('.thinking-entry[data-live="1"]');
                            if (!liveEntry) {
                                thinkingBody.insertAdjacentHTML('beforeend', renderThinkingEntry(thinkContent, thinkTs));
                                liveEntry = thinkingBody.querySelector('.thinking-entry:last-child');
                                liveEntry.dataset.live = '1';
                            } else {
                                liveEntry.querySelector('.think-time').innerHTML = `🧠 ${thinkTs}`;
                                const parsed = new DOMParser().parseFromString(renderThinkingEntry(thinkContent, thinkTs), 'text/html');
                                liveEntry.querySelector('.think-body').innerHTML = parsed.querySelector('.think-body').innerHTML;
                            }
                            thinkingBody.scrollTop = thinkingBody.scrollHeight;
                        }
                        streamContent.innerHTML = renderMarkdown(displayText || '<span style="color:var(--text-muted);font-style:italic;">thinking...</span>');
                        streamContent.querySelectorAll('pre code:not(.hljs)').forEach(b => { if (window.hljs) hljs.highlightElement(b); });
                        smartScroll();

                        const elapsed = (performance.now() - startTime) / 1000;
                        const liveTokSec = elapsed > 0 ? (tokenCount / elapsed).toFixed(1) : 0;
                        modelInfo.textContent = `${tokenCount} tok · ${liveTokSec} tok/s · ${elapsed.toFixed(1)}s`;
                    }
                }
            }
        }

        const clientTime = ((performance.now() - startTime) / 1000).toFixed(2);

        // Final render
        let responseText = fullText;
        let thinkContent = '';
        // Native thinking from Ollama API
        if (window._kaliThinkBuf) {
            thinkContent = window._kaliThinkBuf.trim();
            window._kaliThinkBuf = '';
            window._kaliThinkExpanded = false;
            // Mark live entry as finalized
            const liveEntry = thinkingBody.querySelector('.thinking-entry[data-live="1"]');
            if (liveEntry) liveEntry.removeAttribute('data-live');
            saveMsg('thinking', thinkContent);
        }
        // Fallback: parse <think> tags for non-native models
        const thinkMatch = responseText.match(/<think>([\s\S]*?)<\/think>/);
        if (thinkMatch) {
            thinkContent = thinkMatch[1].trim();
            responseText = responseText.replace(/<think>[\s\S]*?<\/think>\s*/g, '').trim();
            // Mark live entry as finalized
            const liveEntry = thinkingBody.querySelector('.thinking-entry[data-live="1"]');
            if (liveEntry) liveEntry.removeAttribute('data-live');
            saveMsg('thinking', thinkContent);
        }

        // Strip pre-executed commands from response — they're already in the terminal
        if (preexecInjection) {
            // Remove code blocks that contain the executed command
            responseText = responseText.replace(/```(?:bash|sh|shell|console)?\n?([^`]*?)```/g, (match, code) => {
                const trimmed = code.trim();
                // If the code block looks like a command (single line, starts with common command prefixes)
                if (trimmed.split('\n').length <= 2 && /^(sudo |cd |ls |cat |grep |find |python3?|pip |apt |nmap |curl |wget |chmod |chown |systemctl |service |docker |git |npm |ssh |scp |mount |df |free |ps |kill |ping |ifconfig |ip |iptables |sqlite3 |mysql |echo |mkdir |rm |cp |mv |touch |head |tail |wc |sort |uniq |awk |sed |tar |zip |unzip |whoami |hostname |uname |uptime |date |which |whereis |locate |timeout |bash |sh )/.test(trimmed)) {
                    return '';
                }
                return match;
            });
            // Clean up leftover empty lines
            responseText = responseText.replace(/\n{3,}/g, '\n\n').trim();
        }

        streamDiv.remove();
        let meta = `${streamModel} · ${tokenCount} tok · ${tokPerSec} tok/s · ${clientTime}s`;
        // Add task model badge if a specialized model was used
        if (taskRouted && taskRouteInfo) {
            const badgeType = {image_analysis: 'vision', coding: 'coding', custom_1: 'custom'}[taskRouteInfo.task_type] || 'tool';
            const badgeIcon = {vision: '👁️', coding: '💻', tool: '🔧', custom: '⚡'}[badgeType];
            meta += ` <span class="task-badge ${badgeType}">${badgeIcon} ${taskRouteInfo.task_model} · ${taskRouteInfo.task_tokens} tok</span>`;
        }
        // Image generation badge (ComfyUI)
        if (imageGenerated && genMeta) {
            meta += ` <span class="task-badge imagegen">🎨 ComfyUI · ${genMeta}</span>`;
        }
        // Whisper transcription badges
        if (ytInjection) {
            meta += ` <span class="task-badge whisper">🎤 Whisper · YouTube</span>`;
        }
        if (videoInjection) {
            meta += ` <span class="task-badge whisper">🎤 Whisper · ${videoName || 'audio'}</span>`;
        }
        // Voice output badge
        if (voiceEnabled) {
            meta += ` <span class="task-badge voice">🔊 TTS</span>`;
        }
        const msgDiv = addMessage('assistant', responseText, meta, null, {
            generatedImage: generatedImagePath || null,
            genMeta: genMeta || null
        });
        chatHistory.push({role: 'assistant', content: responseText});

        // Follow-up detection — show suggestion buttons
        const followUps = detectFollowUps(responseText);
        if (followUps.length) {
            renderFollowUps(msgDiv, followUps);
            termLog('Follow-ups: ' + followUps.join(' | '), 'dim');
        }

        // === File generation — extract content from Kali's response and create file ===
        if (fileGenType && responseText.length > 20) {
            try {
                termLog(`📄 Generating ${fileGenType.toUpperCase()} from response...`, 'cmd');
                const lines = responseText.split('\n').filter(l => l.trim());
                let docTitle = lines[0] ? lines[0].replace(/^#+\s*/, '').replace(/\*\*/g, '').trim() : 'Report';
                if (docTitle.length > 80) docTitle = docTitle.substring(0, 77) + '...';
                let docContent = responseText;

                // For XLSX, try to extract table data
                let tableData = [];
                if (fileGenType === 'xlsx') {
                    const tableMatch = responseText.match(/\|(.+\|)+\n\|[-\s|:]+\|\n((?:\|.+\|\n?)+)/);
                    if (tableMatch) {
                        const allRows = (tableMatch[0]).split('\n').filter(r => r.trim() && !r.match(/^\|[-\s|:]+\|$/));
                        tableData = allRows.map(r => r.split('|').filter(c => c.trim()).map(c => c.trim()));
                    }
                }

                const fgResp = await fetch('chat2.php', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({
                        action: 'file_generate',
                        type: fileGenType,
                        title: docTitle,
                        content: docContent,
                        data: tableData.length ? tableData : []
                    })
                });
                const fgData = await fgResp.json();
                if (fgData.success) {
                    termLog(`✓ File created: ${fgData.filename}`, 'info');
                    // Add download button to the message
                    const dlWrap = document.createElement('div');
                    dlWrap.style.cssText = 'margin-top:10px;padding-top:8px;border-top:1px solid rgba(255,255,255,0.08);';
                    const icons = {pdf: '📄', docx: '📝', xlsx: '📊'};
                    dlWrap.innerHTML = `<a href="${fgData.download_url}" target="_blank" style="display:inline-flex;align-items:center;gap:6px;padding:8px 14px;background:var(--accent-dim);border:1px solid var(--border-accent);border-radius:8px;color:var(--accent);text-decoration:none;font-size:0.82rem;font-family:var(--mono);transition:background 0.15s;" onmouseover="this.style.background='var(--green-dim)'" onmouseout="this.style.background='var(--accent-dim)'">${icons[fileGenType] || '📎'} Download ${fgData.filename}</a>`;
                    msgDiv.appendChild(dlWrap);
                    smartScroll();
                } else {
                    termLog('📄 File gen failed: ' + (fgData.error || 'unknown'), 'err');
                }
            } catch (e) {
                termLog('File gen error: ' + e.message, 'err');
            }
        }

        // === Detect file paths in response and add download buttons ===
        renderFileDownloads(msgDiv, responseText);

        if (voiceEnabled && responseText) { speakText(responseText); if (typeof showTaskIndicator === 'function') showTaskIndicator('voice'); }
        saveMsg('assistant', responseText, {
            tokens: {model: streamModel, total: tokenCount, tok_per_sec: tokPerSec, time: clientTime}
        });

        // === POST-RESPONSE TOOL CALLING: Execute [CMD]...[/CMD] tags one at a time with live progress ===
        // Also handle unclosed [CMD] tags (model cut off mid-command) and trailing incomplete responses
        const hasClosedCmds = responseText.includes('[CMD]') && responseText.includes('[/CMD]');
        const hasUnclosedInitialCmd = responseText.includes('[CMD]') && !responseText.includes('[/CMD]');
        const initialTrailingPatterns = /(?:let me (?:check|run|try|verify|scan|look|find|identify|see|do|test|investigate|examine|search|query|pull|grab|get|fetch|load|reload|restart|confirm)|i(?:'ll| will) (?:check|run|try|scan|look|find|now|do)|checking (?:now|if|whether|the)|running (?:now|the|a)|one (?:moment|sec)|hold on|working on (?:it|that|this)|let me (?:also|first)|scanning|looking into)[\s.:…]*$/i;
        const initialTrailsOff = !hasClosedCmds && !hasUnclosedInitialCmd && tokenCount < 50 && responseText.length < 200 && initialTrailingPatterns.test(responseText.trim());

        if (hasClosedCmds || hasUnclosedInitialCmd || initialTrailsOff) {
            try {
                // Extract commands client-side (same regex as PHP)
                const cmdMatches = [...responseText.matchAll(/\[CMD\]([\s\S]*?)\[\/CMD\]/g)];
                const commands = cmdMatches.map(m => m[1].trim()).filter(c => c.length > 1 && c.length < 50000);

                if (commands.length > 0) {
                    termLog(`🔧 ${commands.length} [CMD] tag(s) detected — executing...`, 'cmd');
                    switchLeftTab('terminal');

                    // Execute commands one at a time
                    let toolInjection = '\n\n[SYSTEM: COMMAND EXECUTION RESULTS — Your [CMD] commands were executed on the real system]\n';
                    let hasErrors = false;
                    const allResults = [];

                    // Pre-process: merge consecutive agent-browser commands into chained commands
                    // agent-browser keeps state via a daemon, but each CMD runs in a separate shell.
                    // Chaining them with && ensures they share the same browser session.
                    const mergedCommands = [];
                    let abChain = [];
                    for (let ci = 0; ci < commands.length; ci++) {
                        const isAB = commands[ci].match(/^\s*(agent-browser|\/home\/kali\/\.npm-global\/bin\/agent-browser)\s/);
                        if (isAB) {
                            abChain.push(commands[ci]);
                        } else {
                            if (abChain.length > 0) {
                                mergedCommands.push({cmd: abChain.join(' && '), label: `agent-browser chain (${abChain.length} steps)`, isChain: true, originals: [...abChain]});
                                abChain = [];
                            }
                            mergedCommands.push({cmd: commands[ci], label: null, isChain: false});
                        }
                    }
                    if (abChain.length > 0) {
                        mergedCommands.push({cmd: abChain.join(' && '), label: `agent-browser chain (${abChain.length} steps)`, isChain: true, originals: [...abChain]});
                    }

                    const totalSteps = mergedCommands.length;

                    // Helper: format seconds into human-friendly time
                    function fmtExecTime(secs) {
                        if (secs < 60) return secs.toFixed(1) + 's';
                        const m = Math.floor(secs / 60);
                        const s = Math.floor(secs % 60);
                        return `${m}m ${s < 10 ? '0' : ''}${s}s`;
                    }

                    // Show execution banner in chat
                    const execBanner = document.createElement('div');
                    execBanner.className = 'exec-banner';
                    execBanner.id = 'execProgressBanner';
                    execBanner.innerHTML = `<div class="exec-spinner"></div><span class="exec-label">⚙️ Executing 0/${totalSteps}</span><span class="exec-cmd"></span><span class="exec-timer">0.0s</span>`;
                    msgContainer.appendChild(execBanner);
                    smartScroll();
                    const execStart = performance.now();
                    const execTimerInterval = setInterval(() => {
                        const elapsed = (performance.now() - execStart) / 1000;
                        const el = execBanner.querySelector('.exec-timer');
                        if (el) el.textContent = fmtExecTime(elapsed);
                        // Add pulsing effect after 15s to show it's still alive
                        if (elapsed > 15 && !execBanner.classList.contains('long-running')) {
                            execBanner.classList.add('long-running');
                        }
                    }, 250);

                    for (let ci = 0; ci < mergedCommands.length; ci++) {
                        const {cmd, label, isChain} = mergedCommands[ci];
                        const cmdShort = label || (cmd.length > 60 ? cmd.substring(0, 57) + '...' : cmd);

                        // Rate-limit SearXNG: small delay between search commands to avoid upstream throttling
                        if (ci > 0 && (cmd.includes('127.0.0.1:4002') || cmd.includes('searxng') || cmd.includes('kali_social.py') || cmd.includes('kali_shop.py') || cmd.includes('kali_rich_search.py'))) {
                            await new Promise(r => setTimeout(r, 1500));
                        }

                        // Update banner
                        execBanner.querySelector('.exec-label').textContent = `⚙️ Running ${ci + 1}/${totalSteps}`;
                        execBanner.querySelector('.exec-cmd').textContent = cmdShort;
                        smartScroll();

                        termLog(`▶ [${ci + 1}/${totalSteps}] ${cmdShort}`, 'cmd');

                        // Run single command
                        const cmdResp = await fetch('chat2.php', {
                            method: 'POST',
                            headers: {'Content-Type': 'application/json'},
                            body: JSON.stringify({action: 'toolcall_run_one', command: cmd}),
                            signal: currentAbortController ? currentAbortController.signal : undefined
                        });
                        const cmdData = await cmdResp.json();
                        const r = cmdData.result || {command: cmd, output: 'ERROR: no response', exec_time: 0, exit_code: 1, status: 'error'};
                        allResults.push(r);

                        // 🌐 Browser widget hook — fires for every executed command
                        if (typeof window.onCmdExecuted === 'function') window.onCmdExecuted(r.command, r.output || '');

                        const isError = r.status === 'error' || r.exit_code > 0;
                        if (isError) hasErrors = true;

                        // Log to terminal immediately
                        const statusIcon = isError ? '❌' : '✅';
                        termLog(`${statusIcon} ${r.command}`, isError ? 'err' : 'cmd');
                        const outLines = (r.output || '(no output)').split('\n').slice(0, 20);
                        outLines.forEach(l => termLog(l, isError ? 'err' : 'dim'));
                        if (r.write_verified) {
                            termLog(r.write_verified, r.write_verified.startsWith('✅') ? 'info' : 'err');
                        }
                        termLog(`Exit code: ${r.exit_code ?? '?'} · ${r.exec_time}s`, 'info');
                        termLog('─────────────────────────', 'dim');

                        // Build injection text (same format as before)
                        const cmdHasImages = /!\[.*?\]\(https?:\/\//.test(r.output || '');
                        if (isError) {
                            toolInjection += `Command: ${r.command}\n⚠️ STATUS: FAILED (exit code ${r.exit_code})\nError output:\n\`\`\`\n${r.output || '(no output)'}\n\`\`\`\n`;
                            if (r.write_verified) toolInjection += `${r.write_verified}\n`;
                            toolInjection += '\n';
                        } else if (cmdHasImages) {
                            toolInjection += `Command: ${r.command}\n✅ STATUS: SUCCESS\nOutput (contains inline images — preserve ![alt](url) tags exactly):\n${r.output || '(no output)'}\n`;
                            if (r.write_verified) toolInjection += `${r.write_verified}\n`;
                            toolInjection += '\n';
                        } else {
                            toolInjection += `Command: ${r.command}\n✅ STATUS: SUCCESS\nOutput:\n\`\`\`\n${r.output || '(no output — command completed silently)'}\n\`\`\`\n`;
                            if (r.write_verified) toolInjection += `${r.write_verified}\n`;
                            toolInjection += '\n';
                        }
                    }

                    // Remove execution banner
                    clearInterval(execTimerInterval);
                    const totalExecTime = ((performance.now() - execStart) / 1000).toFixed(1);
                    execBanner.remove();
                    termLog(`🔧 All ${totalSteps} command(s) done in ${totalExecTime}s`, 'info');

                    if (hasErrors) {
                        toolInjection += '⚠️ SOME COMMANDS FAILED. Tell Master which ones failed and why. If a file write failed, the parent directory may not exist — use mkdir -p first, then retry the write.\n';
                    }
                    toolInjection += 'Report the REAL results above to Master. Be concise. If a command had no output and status is SUCCESS, it succeeded silently (e.g. mkdir). If status is FAILED, tell Master exactly what went wrong.\nIMPORTANT: If the output contains markdown image tags like ![alt](url), you MUST include them EXACTLY as-is in your response. They render as inline images in the chat. Do NOT strip them, do NOT convert them to text links, do NOT put them inside code blocks.\nCRITICAL: If the task is NOT yet complete and you need to run more commands, you MUST include them NOW using [CMD]...[/CMD] tags in this response. Do NOT say "let me check" or "I will run" without actually including the command. Either include the [CMD] tags or give the final answer. Never end on a cliffhanger.\nEXCEPTION: If you are ASKING Master a question (e.g. "which one?", "want me to continue?", "should I click this?"), do NOT include any [CMD] tags. Just ask the question and stop. The system will wait for Master to reply before continuing.\n';

                    // Replace [CMD] tags with styled terminal blocks in the displayed message
                    const cleanResponse = responseText.replace(/\[CMD\]([\s\S]*?)\[\/CMD\]/g, (_, cmd) => {
                        return '```bash\n' + cmd.trim() + '\n```';
                    }).replace(/\n{3,}/g, '\n\n').trim();
                    if (msgDiv && cleanResponse !== responseText) {
                        const contentEl = msgDiv.querySelector('.msg-text') || msgDiv.querySelector('.msg-stream-content');
                        if (contentEl) {
                            contentEl.innerHTML = renderMarkdown(cleanResponse);
                            contentEl.querySelectorAll('pre code').forEach(block => { if (window.hljs) hljs.highlightElement(block); });
                        }
                    }

                    // === TOOL CHAIN LOOP: Give Kali results, and if she responds with more [CMD] tags, keep going ===
                    const MAX_TOOL_CHAIN = 25;
                    let chainIteration = 0;
                    let currentToolInjection = toolInjection;
                    let allChainResponses = responseText;

                    while (chainIteration < MAX_TOOL_CHAIN) {
                        chainIteration++;
                        termLog(`Giving Kali the real output... (chain step ${chainIteration}/${MAX_TOOL_CHAIN})`, 'cmd');

                        // Show a visible "analyzing" banner while Kali processes results
                        const analyzeBanner = document.createElement('div');
                        analyzeBanner.className = 'exec-banner';
                        analyzeBanner.innerHTML = `<div class="exec-spinner"></div><span class="exec-label">🧠 Kali is analyzing results...</span><span class="exec-cmd">step ${chainIteration}</span><span class="exec-timer">0.0s</span>`;
                        msgContainer.appendChild(analyzeBanner);
                        smartScroll();
                        const analyzeStart = performance.now();
                        const analyzeTimer = setInterval(() => {
                            const elapsed = (performance.now() - analyzeStart) / 1000;
                            const el = analyzeBanner.querySelector('.exec-timer');
                            if (el) el.textContent = fmtExecTime(elapsed);
                            if (elapsed > 10 && !analyzeBanner.classList.contains('long-running')) {
                                analyzeBanner.classList.add('long-running');
                            }
                        }, 250);

                        const followUpHistory = chatHistory.slice(-20);
                        const fuPrepResp = await fetch('chat2.php', {
                            method: 'POST',
                            headers: {'Content-Type': 'application/json'},
                            body: JSON.stringify({
                                action: 'send',
                                message: currentToolInjection,
                                model: model,
                                source: source,
                                thinking: false,
                                history: followUpHistory,
                                context: ''
                            })
                        });
                        const fuPrepData = await fuPrepResp.json();

                        if (!fuPrepData.success) {
                            clearInterval(analyzeTimer);
                            analyzeBanner.remove();
                            break;
                        }

                        const fuResp = await fetch(fuPrepData.host + '/api/chat', {
                            method: 'POST',
                            headers: {'Content-Type': 'application/json'},
                            body: JSON.stringify(fuPrepData.payload),
                            signal: currentAbortController ? currentAbortController.signal : undefined
                        });

                        clearInterval(analyzeTimer);
                        analyzeBanner.remove();
                        const fuStreamDiv = document.createElement('div');
                        fuStreamDiv.className = 'msg assistant';
                        const fuNow = new Date();
                        const fuTs = fuNow.toLocaleString('en-US', {month:'short', day:'numeric', hour:'numeric', minute:'2-digit', hour12:true});
                        fuStreamDiv.innerHTML = `<div class="msg-time">Kali · ${fuTs} · 🔧 step ${chainIteration}</div><div class="msg-stream-content"></div>`;
                        msgContainer.appendChild(fuStreamDiv);
                        const fuStreamContent = fuStreamDiv.querySelector('.msg-stream-content');

                        let fuFullText = '';
                        let fuTokenCount = 0;
                        const fuReader = fuResp.body.getReader();
                        const fuDecoder = new TextDecoder();
                        let fuBuffer = '';

                        while (true) {
                            const {done, value} = await fuReader.read();
                            if (done) break;
                            fuBuffer += fuDecoder.decode(value, {stream: true});
                            const fuLines = fuBuffer.split('\n');
                            fuBuffer = fuLines.pop();
                            for (const fl of fuLines) {
                                if (!fl.trim()) continue;
                                let fc; try { fc = JSON.parse(fl); } catch(e) { continue; }
                                if (!fc.done) {
                                    const ft = fc.message?.content || '';
                                    if (ft) {
                                        fuFullText += ft;
                                        fuTokenCount++;
                                        let fuDisplay = fuFullText.replace(/<think>[\s\S]*?(<\/think>|$)/g, '');
                                        fuStreamContent.innerHTML = renderMarkdown(fuDisplay || '...');
                                        fuStreamContent.querySelectorAll('pre code:not(.hljs)').forEach(b => { if (window.hljs) hljs.highlightElement(b); });
                                        smartScroll();
                                    }
                                }
                            }
                        }

                        // Finalize this chain step
                        let fuResponse = fuFullText.replace(/<think>[\s\S]*?<\/think>\s*/g, '').trim();
                        fuStreamDiv.remove();
                        const fuMeta = `${model} · ${fuTokenCount} tok · 🔧 step ${chainIteration}`;
                        const fuMsgDiv = addMessage('assistant', fuResponse, fuMeta);
                        chatHistory.push({role: 'assistant', content: fuResponse});
                        saveMsg('assistant', fuResponse, {tokens: {model: model, total: fuTokenCount}});
                        termLog(`🔧 Chain step ${chainIteration}: ${fuTokenCount} tokens`, 'info');

                        allChainResponses += '\n' + fuResponse;
                        renderFileDownloads(fuMsgDiv, allChainResponses);

                        if (voiceEnabled && fuResponse) speakText(fuResponse);

                        // === Check if this response has MORE [CMD] tags — if so, execute and loop ===
                        if (fuResponse.includes('[CMD]') && fuResponse.includes('[/CMD]')) {
                            const newCmdMatches = [...fuResponse.matchAll(/\[CMD\]([\s\S]*?)\[\/CMD\]/g)];
                            const newCommands = newCmdMatches.map(m => m[1].trim()).filter(c => c.length > 1 && c.length < 50000);

                            if (newCommands.length > 0) {
                                termLog(`🔗 Chain: ${newCommands.length} more command(s) in follow-up — executing...`, 'cmd');

                                // Replace [CMD] tags in the displayed message
                                const cleanFu = fuResponse.replace(/\[CMD\]([\s\S]*?)\[\/CMD\]/g, (_, cmd) => {
                                    return '```bash\n' + cmd.trim() + '\n```';
                                }).replace(/\n{3,}/g, '\n\n').trim();
                                const fuContentEl = fuMsgDiv.querySelector('.msg-text') || fuMsgDiv.querySelector('.msg-stream-content');
                                if (fuContentEl) {
                                    fuContentEl.innerHTML = renderMarkdown(cleanFu);
                                    fuContentEl.querySelectorAll('pre code').forEach(block => { if (window.hljs) hljs.highlightElement(block); });
                                }

                                // Show execution banner
                                const chainBanner = document.createElement('div');
                                chainBanner.className = 'exec-banner';
                                chainBanner.id = 'execProgressBanner';
                                chainBanner.innerHTML = `<div class="exec-spinner"></div><span class="exec-label">🔗 Chain step ${chainIteration + 1}: 0/${newCommands.length}</span><span class="exec-cmd"></span><span class="exec-timer">0.0s</span>`;
                                msgContainer.appendChild(chainBanner);
                                smartScroll();
                                const chainExecStart = performance.now();
                                const chainTimerInterval = setInterval(() => {
                                    const elapsed = (performance.now() - chainExecStart) / 1000;
                                    const el = chainBanner.querySelector('.exec-timer');
                                    if (el) el.textContent = fmtExecTime(elapsed);
                                    if (elapsed > 15 && !chainBanner.classList.contains('long-running')) {
                                        chainBanner.classList.add('long-running');
                                    }
                                }, 250);

                                // Execute the new commands
                                let chainInjection = '\n\n[SYSTEM: COMMAND EXECUTION RESULTS — Chain step ' + (chainIteration + 1) + ']\n';
                                let chainHasErrors = false;

                                for (let ni = 0; ni < newCommands.length; ni++) {
                                    const ncmd = newCommands[ni];
                                    const ncmdShort = ncmd.length > 60 ? ncmd.substring(0, 57) + '...' : ncmd;

                                    chainBanner.querySelector('.exec-label').textContent = `🔗 Chain step ${chainIteration + 1}: ${ni + 1}/${newCommands.length}`;
                                    chainBanner.querySelector('.exec-cmd').textContent = ncmdShort;
                                    smartScroll();
                                    termLog(`▶ [chain ${ni + 1}/${newCommands.length}] ${ncmdShort}`, 'cmd');

                                    const ncmdResp = await fetch('chat2.php', {
                                        method: 'POST',
                                        headers: {'Content-Type': 'application/json'},
                                        body: JSON.stringify({action: 'toolcall_run_one', command: ncmd}),
                                        signal: currentAbortController ? currentAbortController.signal : undefined
                                    });
                                    const ncmdData = await ncmdResp.json();
                                    const nr = ncmdData.result || {command: ncmd, output: 'ERROR: no response', exec_time: 0, exit_code: 1, status: 'error'};

                                    const nIsError = nr.status === 'error' || nr.exit_code > 0;
                                    if (nIsError) chainHasErrors = true;

                                    // 🌐 Browser widget hook
                                    if (typeof window.onCmdExecuted === 'function') window.onCmdExecuted(nr.command, nr.output || '');

                                    const nIcon = nIsError ? '❌' : '✅';
                                    termLog(`${nIcon} ${nr.command}`, nIsError ? 'err' : 'cmd');
                                    (nr.output || '(no output)').split('\n').slice(0, 20).forEach(l => termLog(l, nIsError ? 'err' : 'dim'));
                                    if (nr.write_verified) termLog(nr.write_verified, nr.write_verified.startsWith('✅') ? 'info' : 'err');
                                    termLog(`Exit code: ${nr.exit_code ?? '?'} · ${nr.exec_time}s`, 'info');
                                    termLog('─────────────────────────', 'dim');

                                    const nHasImages = /!\[.*?\]\(https?:\/\//.test(nr.output || '');
                                    if (nIsError) {
                                        chainInjection += `Command: ${nr.command}\n⚠️ STATUS: FAILED (exit code ${nr.exit_code})\nError output:\n\`\`\`\n${nr.output || '(no output)'}\n\`\`\`\n`;
                                    } else if (nHasImages) {
                                        chainInjection += `Command: ${nr.command}\n✅ STATUS: SUCCESS\nOutput (contains inline images — preserve ![alt](url) tags exactly):\n${nr.output || '(no output)'}\n`;
                                    } else {
                                        chainInjection += `Command: ${nr.command}\n✅ STATUS: SUCCESS\nOutput:\n\`\`\`\n${nr.output || '(no output — command completed silently)'}\n\`\`\`\n`;
                                    }
                                    if (nr.write_verified) chainInjection += `${nr.write_verified}\n`;
                                    chainInjection += '\n';
                                }

                                clearInterval(chainTimerInterval);
                                const chainExecTime = ((performance.now() - chainExecStart) / 1000).toFixed(1);
                                chainBanner.remove();
                                termLog(`🔗 Chain commands done in ${chainExecTime}s`, 'info');

                                if (chainHasErrors) {
                                    chainInjection += '⚠️ SOME COMMANDS FAILED. Tell Master which ones failed and why.\n';
                                }
                                chainInjection += 'Report the REAL results above to Master. Be concise.\nIMPORTANT: If the output contains markdown image tags like ![alt](url), include them EXACTLY as-is.\nCRITICAL: If the task is NOT yet complete and you need to run more commands, you MUST include them NOW using [CMD]...[/CMD] tags in this response. Do NOT say "let me check" or "I will run" without actually including the command. Either include the [CMD] tags or give the final answer. Never end on a cliffhanger.\nEXCEPTION: If you are ASKING Master a question, do NOT include any [CMD] tags. Just ask and stop — the system will wait for Master to reply.\n';

                                currentToolInjection = chainInjection;
                                continue; // loop back to give Kali the new results
                            }
                        }

                        // === AUTO-NUDGE: Detect incomplete/trailing responses and auto-continue ===
                        // The model sometimes stops mid-thought with "Let me check..." but no [CMD] tag.
                        // This detects that pattern and automatically nudges it to continue.
                        const trailingPatterns = /(?:let me (?:check|run|try|verify|scan|look|find|identify|see|do|test|investigate|examine|search|query|pull|grab|get|fetch|load|reload|restart|confirm)|i(?:'ll| will) (?:check|run|try|scan|look|find|now|do)|checking (?:now|if|whether|the)|running (?:now|the|a)|here(?:'s| is) (?:what|the)|one (?:moment|sec)|hold on|working on (?:it|that|this)|let me (?:also|first)|scanning|looking into)[\s.:…]*$/i;
                        const isIncomplete = trailingPatterns.test(fuResponse.trim());
                        const isTooShort = fuTokenCount < 50 && fuResponse.length < 200;

                        // Also detect unclosed [CMD] tags — model started a command but got cut off
                        const hasUnclosedCmd = fuResponse.includes('[CMD]') && !fuResponse.includes('[/CMD]');

                        if (hasUnclosedCmd) {
                            // Extract the partial command
                            const partialMatch = fuResponse.match(/\[CMD\]([\s\S]*)$/);
                            const partialCmd = partialMatch ? partialMatch[1].trim() : '';
                            termLog(`🔄 Auto-nudge: unclosed [CMD] tag detected — model was cut off mid-command`, 'warn');
                            currentToolInjection = '[SYSTEM: Your previous response was cut off mid-command. You started: [CMD]' + partialCmd + ' — but the [/CMD] closing tag was missing. Please output the COMPLETE command wrapped properly in [CMD]...[/CMD] tags now. If the command was: ' + partialCmd + ' then output: [CMD]' + partialCmd + '[/CMD] — or fix it if it was incomplete.]';
                            continue; // loop back
                        }

                        if (isIncomplete && isTooShort) {
                            termLog(`🔄 Auto-nudge: response looks incomplete (${fuTokenCount} tokens, ends with trailing phrase)`, 'warn');
                            currentToolInjection = '[SYSTEM: Your previous response was cut short. You said: "' + fuResponse.slice(-120) + '" — but you did NOT include the [CMD] tag. You MUST now output the actual command in [CMD]...[/CMD] tags to continue the task. Do not narrate — just do it.]';
                            continue; // loop back
                        }

                        // No more [CMD] tags and response looks complete — chain is done
                        break;
                    }

                    if (chainIteration >= MAX_TOOL_CHAIN) {
                        termLog(`⚠️ Tool chain hit max depth (${MAX_TOOL_CHAIN}) — stopping`, 'warn');
                        addMessage('assistant', `⚠️ Reached maximum command chain depth (${MAX_TOOL_CHAIN} rounds). You may need to nudge me to continue.`);
                    }
                } else if (hasUnclosedInitialCmd || initialTrailsOff) {
                    // No complete [CMD] tags found, but response is incomplete — auto-nudge via chain loop
                    const MAX_TOOL_CHAIN = 25;
                    let chainIteration = 0;
                    let currentToolInjection;

                    // Helper: format seconds into human-friendly time (redefine for this scope)
                    function fmtExecTime2(secs) {
                        if (secs < 60) return secs.toFixed(1) + 's';
                        const m = Math.floor(secs / 60);
                        const s = Math.floor(secs % 60);
                        return `${m}m ${s < 10 ? '0' : ''}${s}s`;
                    }

                    if (hasUnclosedInitialCmd) {
                        const partialMatch = responseText.match(/\[CMD\]([\s\S]*)$/);
                        const partialCmd = partialMatch ? partialMatch[1].trim() : '';
                        termLog(`🔄 Auto-nudge: unclosed [CMD] in initial response — model cut off`, 'warn');
                        currentToolInjection = '[SYSTEM: Your response was cut off mid-command. You started: [CMD]' + partialCmd + ' — but the [/CMD] closing tag was missing. Output the COMPLETE command in [CMD]...[/CMD] tags now.]';
                    } else {
                        termLog(`🔄 Auto-nudge: initial response trails off (${tokenCount} tokens)`, 'warn');
                        currentToolInjection = '[SYSTEM: Your previous response was cut short. You said: "' + responseText.slice(-120) + '" — but you did NOT include any [CMD] tag. You MUST now output the actual command in [CMD]...[/CMD] tags to continue the task. Do not narrate — just do it.]';
                    }

                    let allChainResponses = responseText;

                    while (chainIteration < MAX_TOOL_CHAIN) {
                        chainIteration++;
                        termLog(`Auto-nudge follow-up (attempt ${chainIteration}/${MAX_TOOL_CHAIN})`, 'cmd');

                        const nudgeBanner = document.createElement('div');
                        nudgeBanner.className = 'exec-banner';
                        nudgeBanner.innerHTML = `<div class="exec-spinner"></div><span class="exec-label">🔄 Auto-nudging Kali...</span><span class="exec-cmd">attempt ${chainIteration}</span><span class="exec-timer">0.0s</span>`;
                        msgContainer.appendChild(nudgeBanner);
                        smartScroll();
                        const nudgeStart = performance.now();
                        const nudgeTimer = setInterval(() => {
                            const elapsed = (performance.now() - nudgeStart) / 1000;
                            const el = nudgeBanner.querySelector('.exec-timer');
                            if (el) el.textContent = fmtExecTime2(elapsed);
                            if (elapsed > 10 && !nudgeBanner.classList.contains('long-running')) nudgeBanner.classList.add('long-running');
                        }, 250);

                        const nudgeHistory = chatHistory.slice(-20);
                        const nudgePrepResp = await fetch('chat2.php', {
                            method: 'POST',
                            headers: {'Content-Type': 'application/json'},
                            body: JSON.stringify({
                                action: 'send',
                                message: currentToolInjection,
                                model: model,
                                source: source,
                                thinking: false,
                                history: nudgeHistory,
                                context: ''
                            })
                        });
                        const nudgePrepData = await nudgePrepResp.json();

                        if (!nudgePrepData.success) {
                            clearInterval(nudgeTimer);
                            nudgeBanner.remove();
                            break;
                        }

                        const nudgeResp = await fetch(nudgePrepData.host + '/api/chat', {
                            method: 'POST',
                            headers: {'Content-Type': 'application/json'},
                            body: JSON.stringify(nudgePrepData.payload),
                            signal: currentAbortController ? currentAbortController.signal : undefined
                        });

                        clearInterval(nudgeTimer);
                        nudgeBanner.remove();

                        const nudgeStreamDiv = document.createElement('div');
                        nudgeStreamDiv.className = 'msg assistant';
                        const nudgeNow = new Date();
                        const nudgeTs = nudgeNow.toLocaleString('en-US', {month:'short', day:'numeric', hour:'numeric', minute:'2-digit', hour12:true});
                        nudgeStreamDiv.innerHTML = `<div class="msg-time">Kali · ${nudgeTs} · 🔄 auto-continued</div><div class="msg-stream-content"></div>`;
                        msgContainer.appendChild(nudgeStreamDiv);
                        const nudgeStreamContent = nudgeStreamDiv.querySelector('.msg-stream-content');

                        let nudgeFullText = '';
                        let nudgeTokenCount = 0;
                        const nudgeReader = nudgeResp.body.getReader();
                        const nudgeDecoder = new TextDecoder();
                        let nudgeBuffer = '';

                        while (true) {
                            const {done, value} = await nudgeReader.read();
                            if (done) break;
                            nudgeBuffer += nudgeDecoder.decode(value, {stream: true});
                            const nudgeLines = nudgeBuffer.split('\n');
                            nudgeBuffer = nudgeLines.pop();
                            for (const nl of nudgeLines) {
                                if (!nl.trim()) continue;
                                let nc; try { nc = JSON.parse(nl); } catch(e) { continue; }
                                if (!nc.done) {
                                    const nt = nc.message?.content || '';
                                    if (nt) {
                                        nudgeFullText += nt;
                                        nudgeTokenCount++;
                                        let nudgeDisplay = nudgeFullText.replace(/<think>[\s\S]*?(<\/think>|$)/g, '');
                                        nudgeStreamContent.innerHTML = renderMarkdown(nudgeDisplay || '...');
                                        nudgeStreamContent.querySelectorAll('pre code:not(.hljs)').forEach(b => { if (window.hljs) hljs.highlightElement(b); });
                                        smartScroll();
                                    }
                                }
                            }
                        }

                        let nudgeResponse = nudgeFullText.replace(/<think>[\s\S]*?<\/think>\s*/g, '').trim();
                        nudgeStreamDiv.remove();
                        const nudgeMeta = `${model} · ${nudgeTokenCount} tok · 🔄 auto-continued`;
                        const nudgeMsgDiv = addMessage('assistant', nudgeResponse, nudgeMeta);
                        chatHistory.push({role: 'assistant', content: nudgeResponse});
                        saveMsg('assistant', nudgeResponse, {tokens: {model: model, total: nudgeTokenCount}});
                        termLog(`🔄 Nudge response: ${nudgeTokenCount} tokens`, 'info');
                        allChainResponses += '\n' + nudgeResponse;
                        renderFileDownloads(nudgeMsgDiv, allChainResponses);

                        // If the nudged response has [CMD] tags, hand off to the normal tool execution flow
                        if (nudgeResponse.includes('[CMD]') && nudgeResponse.includes('[/CMD]')) {
                            termLog(`✅ Auto-nudge worked — Kali produced [CMD] tags, executing...`, 'info');
                            // Simulate the normal tool call flow by re-entering sendMessage logic
                            // For now, extract and execute inline
                            const nudgeCmdMatches = [...nudgeResponse.matchAll(/\[CMD\]([\s\S]*?)\[\/CMD\]/g)];
                            const nudgeCommands = nudgeCmdMatches.map(m => m[1].trim()).filter(c => c.length > 1 && c.length < 50000);

                            if (nudgeCommands.length > 0) {
                                switchLeftTab('terminal');
                                let nudgeToolInjection = '\n\n[SYSTEM: COMMAND EXECUTION RESULTS]\n';

                                const nudgeExecBanner = document.createElement('div');
                                nudgeExecBanner.className = 'exec-banner';
                                nudgeExecBanner.id = 'execProgressBanner';
                                nudgeExecBanner.innerHTML = `<div class="exec-spinner"></div><span class="exec-label">⚙️ Executing 0/${nudgeCommands.length}</span><span class="exec-cmd"></span><span class="exec-timer">0.0s</span>`;
                                msgContainer.appendChild(nudgeExecBanner);
                                const nudgeExecStart = performance.now();
                                const nudgeExecTimer = setInterval(() => {
                                    const elapsed = (performance.now() - nudgeExecStart) / 1000;
                                    const el = nudgeExecBanner.querySelector('.exec-timer');
                                    if (el) el.textContent = fmtExecTime2(elapsed);
                                    if (elapsed > 15 && !nudgeExecBanner.classList.contains('long-running')) nudgeExecBanner.classList.add('long-running');
                                }, 250);

                                for (let ni = 0; ni < nudgeCommands.length; ni++) {
                                    const ncmd = nudgeCommands[ni];
                                    const ncmdShort = ncmd.length > 60 ? ncmd.substring(0, 57) + '...' : ncmd;
                                    nudgeExecBanner.querySelector('.exec-label').textContent = `⚙️ Running ${ni + 1}/${nudgeCommands.length}`;
                                    nudgeExecBanner.querySelector('.exec-cmd').textContent = ncmdShort;
                                    termLog(`▶ [${ni + 1}/${nudgeCommands.length}] ${ncmdShort}`, 'cmd');

                                    const ncmdResp = await fetch('chat2.php', {
                                        method: 'POST',
                                        headers: {'Content-Type': 'application/json'},
                                        body: JSON.stringify({action: 'toolcall_run_one', command: ncmd}),
                                        signal: currentAbortController ? currentAbortController.signal : undefined
                                    });
                                    const ncmdData = await ncmdResp.json();
                                    const nr = ncmdData.result || {command: ncmd, output: 'ERROR', exec_time: 0, exit_code: 1, status: 'error'};
                                    const nIsError = nr.status === 'error' || nr.exit_code > 0;
                                    // 🌐 Browser widget hook
                                    if (typeof window.onCmdExecuted === 'function') window.onCmdExecuted(nr.command, nr.output || '');
                                    termLog(`${nIsError ? '❌' : '✅'} ${nr.command}`, nIsError ? 'err' : 'cmd');
                                    (nr.output || '(no output)').split('\n').slice(0, 20).forEach(l => termLog(l, nIsError ? 'err' : 'dim'));
                                    termLog(`Exit code: ${nr.exit_code ?? '?'} · ${nr.exec_time}s`, 'info');
                                    termLog('─────────────────────────', 'dim');

                                    if (nIsError) {
                                        nudgeToolInjection += `Command: ${nr.command}\n⚠️ FAILED (exit ${nr.exit_code})\n\`\`\`\n${nr.output || '(no output)'}\n\`\`\`\n\n`;
                                    } else {
                                        nudgeToolInjection += `Command: ${nr.command}\n✅ SUCCESS\n\`\`\`\n${nr.output || '(no output)'}\n\`\`\`\n\n`;
                                    }
                                }

                                clearInterval(nudgeExecTimer);
                                nudgeExecBanner.remove();
                                nudgeToolInjection += 'Report results to Master. If you need MORE commands, include [CMD]...[/CMD] tags. If you are asking Master a question, do NOT include [CMD] tags — just ask and wait.\n';
                                currentToolInjection = nudgeToolInjection;
                                continue; // loop back for results
                            }
                        }

                        // Check for unclosed CMD or trailing off again
                        const nudgeHasUnclosed = nudgeResponse.includes('[CMD]') && !nudgeResponse.includes('[/CMD]');
                        const nudgeTrailsOff = !nudgeResponse.includes('[CMD]') && nudgeTokenCount < 50 && nudgeResponse.length < 200 && initialTrailingPatterns.test(nudgeResponse.trim());

                        if (nudgeHasUnclosed) {
                            const pm = nudgeResponse.match(/\[CMD\]([\s\S]*)$/);
                            currentToolInjection = '[SYSTEM: Cut off again. You started [CMD]' + (pm ? pm[1].trim() : '') + ' — output the COMPLETE command in [CMD]...[/CMD] now.]';
                            continue;
                        }
                        if (nudgeTrailsOff) {
                            currentToolInjection = '[SYSTEM: Still incomplete. You said: "' + nudgeResponse.slice(-120) + '" — output the command in [CMD]...[/CMD] tags NOW.]';
                            continue;
                        }

                        // Response looks complete — done
                        break;
                    }
                }
            } catch (tcErr) {
                // Clean up banner if it still exists
                const leftoverBanner = document.getElementById('execProgressBanner');
                if (leftoverBanner) leftoverBanner.remove();
                termLog('🔧 Tool call error: ' + tcErr.message, 'err');
            }
        }

        // Extract memories from this exchange (background, non-blocking)
        api('extract_memories', {
            user_message: text,
            kali_message: responseText,
            session_id: currentSessionId
        }).then(r => { if (r.saved > 0) termLog(`🧠 ${r.saved} memory fact(s) saved`, 'dim'); }).catch(() => {});

        if (chatHistory.filter(h => h.role === 'user').length === 1 && currentSessionId) {
            const autoTitle = text.length > 50 ? text.substring(0, 50) + '…' : text;
            api('rename_session', {id: currentSessionId, title: autoTitle}).then(() => loadSessions());
        }

        termLog(`Response: ${tokenCount} tokens, ${tokPerSec} tok/s, ${clientTime}s total`, 'info');
        modelInfo.textContent = `${tokPerSec} tok/s · ${clientTime}s`;

        // Desktop notification if tab is not focused
        if (document.hidden && responseText) {
            notifyKali(responseText);
        }
        // Mark messages as seen (clears unread badge on other pages)
        localStorage.setItem('kali_chat_last_seen', Math.floor(Date.now() / 1000).toString());

    } catch (e) {
        hideTyping();
        if (e.name === 'AbortError') {
            throw e; // let outer catch handle it
        }
        addMessage('assistant', '⚠️ Network error: ' + e.message);
        termLog('Network error: ' + e.message, 'err');
        modelInfo.textContent = 'Error';
    }

  } catch (outerErr) {
    hideTyping();
    if (outerErr.name === 'AbortError') {
        termLog('⏹ Stopped', 'warn');
        modelInfo.textContent = 'Stopped';
    } else {
        addMessage('assistant', '⚠️ Error: ' + outerErr.message);
        termLog('Error: ' + outerErr.message, 'err');
        modelInfo.textContent = 'Error';
    }
  } finally {
    isSending = false;
    sendBtn.disabled = false;
    sendBtn.style.display = '';
    stopBtn.style.display = 'none';
    currentAbortController = null;
    msgInput.focus();
  }
}

function stopGeneration() {
    if (currentAbortController) {
        currentAbortController.abort();
    }

    // Clean up any exec/chain/analyze banners and their timers
    document.querySelectorAll('.exec-banner').forEach(b => b.remove());

    // Kill any server-side running command by sending a cancel signal
    fetch('chat2.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'stop_running_commands'})
    }).catch(() => {}); // fire-and-forget

    termLog('⏹ Generation stopped by user', 'warn');
    modelInfo.textContent = 'Stopped';
}

// === Load models ===
async function loadModels() {
    const source = sourceSelect.value;
    termLog(`Fetching models from ${source}...`, 'info');

    try {
        const resp = await fetch('chat2.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'fetch_models', server: source})
        });
        const data = await resp.json();
        if (data.success && data.models.length) {
            const current = modelSelect.value;
            modelSelect.innerHTML = data.models.map(m => {
                const sel = m === current ? ' selected' : '';
                return `<option value="${m}"${sel}>${m}</option>`;
            }).join('');
            // Re-select if exists
            if (current && [...modelSelect.options].some(o => o.value === current)) {
                modelSelect.value = current;
            }
            termLog(`Loaded ${data.models.length} models`, 'info');
        } else {
            termLog('No models found or server offline', 'warn');
        }
    } catch (e) {
        termLog('Failed to fetch models: ' + e.message, 'err');
    }
}

function clearChat() {
    chatHistory = [];
    currentSessionId = null;
    msgContainer.innerHTML = '';
    thinkingBody.innerHTML = '<span style="color: var(--text-muted); font-style: italic;">Thinking content will appear here...</span>';
    proactiveLastCount = 0;
    proactiveSeenIds = new Set();
    termLog('Chat cleared — next message starts a new session', 'warn');
    modelInfo.textContent = 'Ready';
    updateSessionBadge(null);
    loadSessions();
}

// === Session management ===
async function api(action, data = {}) {
    const resp = await fetch('chat2.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action, ...data})
    });
    return resp.json();
}

async function loadSessions() {
    const [sessData, projData] = await Promise.all([
        api('list_sessions'),
        api('list_projects')
    ]);
    if (!sessData.success) return;

    const sessions  = (sessData.sessions || []).filter(s => s.id.startsWith('c2_'));
    const projects  = projData.projects || [];
    const list      = document.getElementById('sessionList');

    // Build project map
    const projMap = {};
    projects.forEach(p => { projMap[p.id] = p; });

    // Group sessions
    const grouped = {}; // project_id -> [sessions]
    const uncategorized = [];

    // We need project_id from each session — fetch from list_sessions which now includes it
    sessions.forEach(s => {
        const pid = s.project_id || null;
        if (pid && projMap[pid]) {
            if (!grouped[pid]) grouped[pid] = [];
            grouped[pid].push(s);
        } else {
            uncategorized.push(s);
        }
    });

    let html = '';

    // Render projects
    projects.forEach(p => {
        const pSessions = grouped[p.id] || [];
        const isOpen = openProjects.has(p.id);
        html += `<div class="project-group">
            <div class="project-header" onclick="toggleProject('${p.id}')">
                <span class="proj-toggle${isOpen ? ' open' : ''}">▶</span>
                <span style="font-size:0.9rem;">${escapeHtml(p.emoji)}</span>
                <span class="proj-name" style="color:${p.color}">${escapeHtml(p.name)}</span>
                <span class="proj-count">${pSessions.length}</span>
                <span class="proj-actions" onclick="event.stopPropagation()">
                    <button class="proj-act-btn" onclick="renameProject('${p.id}','${escapeHtml(p.name)}')" title="Rename">✏️</button>
                    <button class="proj-act-btn" onclick="deleteProject('${p.id}')" title="Delete">🗑</button>
                </span>
            </div>
            <div class="project-sessions${isOpen ? ' open' : ''}" id="proj_${p.id}">
                ${pSessions.map(s => renderSessionItem(s)).join('') || '<div style="padding:8px 22px;font-size:0.7rem;color:var(--text-muted);">No sessions</div>'}
            </div>
        </div>`;
    });

    // Render uncategorized
    if (uncategorized.length) {
        if (projects.length) html += `<div class="uncategorized-label">Uncategorized</div>`;
        html += uncategorized.map(s => renderSessionItem(s)).join('');
    }

    list.innerHTML = html || '<div style="padding:14px;font-size:0.75rem;color:var(--text-muted);text-align:center;">No sessions yet.<br>Start chatting to create one.</div>';
}

function renderSessionItem(s) {
    const active = s.id === currentSessionId ? ' active' : '';
    const date = new Date(s.updated_at).toLocaleString('en-US', {month:'short', day:'numeric', hour:'numeric', minute:'2-digit'});
    return `<div class="session-item${active}" onclick="switchSession('${s.id}')">
        <div class="session-top">
            <span class="session-title" id="stitle_${s.id}">${escapeHtml(s.title)}</span>
            <span class="session-count">${s.message_count} msg</span>
            <span class="session-delete" onclick="event.stopPropagation();renameSession('${s.id}')" title="Rename">✏️</span>
            <span class="session-delete" onclick="event.stopPropagation();assignProject('${s.id}')" title="Move to project">📁</span>
            <span class="session-delete" onclick="event.stopPropagation();exportSingleSession('${s.id}','${escapeHtml(s.title)}')" title="Export session">📤</span>
            <span class="session-delete" onclick="event.stopPropagation();deleteSession('${s.id}')" title="Delete">✕</span>
        </div>
        <div class="session-meta">${date}</div>
        <div style="font-size:0.65rem;color:var(--text-muted);opacity:0.45;font-family:var(--mono);margin-top:2px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="DB key: chat2:${s.id}">chat2:${s.id}</div>
    </div>`;
}

// Track which projects are expanded
const openProjects = new Set();

function toggleProject(id) {
    if (openProjects.has(id)) openProjects.delete(id);
    else openProjects.add(id);
    loadSessions();
}

async function newProject() {
    const { value: name } = await Swal.fire({
        title: '📁 New Project',
        input: 'text',
        inputPlaceholder: 'Project name (e.g. Personal, Trading)',
        showCancelButton: true,
        confirmButtonText: 'Create',
        confirmButtonColor: '#4a9eff',
        background: '#1a1f2e', color: '#e5e7eb',
        inputValidator: v => !v?.trim() && 'Enter a project name'
    });
    if (!name?.trim()) return;
    await api('create_project', {name: name.trim(), emoji: '📁', color: '#4a9eff'});
    loadSessions();
}

async function renameProject(id, current) {
    const { value: name } = await Swal.fire({
        title: 'Rename Project', input: 'text', inputValue: current,
        showCancelButton: true, confirmButtonText: 'Rename',
        background: '#1a1f2e', color: '#e5e7eb', confirmButtonColor: 'var(--accent)',
        inputValidator: v => !v?.trim() && 'Enter a name'
    });
    if (!name?.trim() || name.trim() === current) return;
    await api('rename_project', {id, name: name.trim()});
    loadSessions();
}

async function deleteProject(id) {
    const result = await Swal.fire({
        title: 'Delete Project?', text: 'Sessions will become uncategorized.',
        icon: 'warning', showCancelButton: true,
        confirmButtonColor: '#ff4444', confirmButtonText: 'Delete',
        background: '#1a1f2e', color: '#e5e7eb'
    });
    if (!result.isConfirmed) return;
    await api('delete_project', {id});
    loadSessions();
}

async function assignProject(sessionId) {
    const projData = await api('list_projects');
    const projects = projData.projects || [];
    if (!projects.length) {
        Swal.fire({title:'No projects yet', text:'Create a project first with 📁 New Project', icon:'info', background:'#1a1f2e', color:'#e5e7eb'});
        return;
    }
    const options = `<option value="">— Uncategorized —</option>` +
        projects.map(p => `<option value="${p.id}">${p.emoji} ${p.name}</option>`).join('');
    const { value: projectId } = await Swal.fire({
        title: 'Move to Project',
        html: `<select id="swal-proj-select" style="width:100%;padding:8px 12px;border-radius:6px;border:1px solid #374151;background:#111827;color:#e5e7eb;font-size:0.9rem;outline:none;">${options}</select>`,
        showCancelButton: true,
        confirmButtonText: 'Move',
        confirmButtonColor: '#4a9eff',
        background: '#1a1f2e',
        color: '#e5e7eb',
        preConfirm: () => document.getElementById('swal-proj-select').value
    });
    if (projectId === undefined) return;
    await api('assign_project', {session_id: sessionId, project_id: projectId || null});
    if (projectId) openProjects.add(projectId);
    loadSessions();
}

async function renameSession(id) {
    const titleEl = document.getElementById('stitle_' + id);
    const current = titleEl ? titleEl.textContent : '';
    const { value: newTitle } = await Swal.fire({
        title: 'Rename Session',
        input: 'text',
        inputValue: current,
        showCancelButton: true,
        confirmButtonText: 'Rename',
        background: '#1a1f2e',
        color: '#e5e7eb',
        confirmButtonColor: 'var(--accent)',
        inputAttributes: { autocomplete: 'off' },
        inputValidator: (v) => { if (!v || !v.trim()) return 'Enter a name'; }
    });
    if (newTitle && newTitle.trim() !== current) {
        await api('rename_session', {id, title: newTitle.trim()});
        termLog('Renamed session: ' + newTitle.trim(), 'info');
        if (id === currentSessionId) updateSessionBadge(newTitle.trim());
        loadSessions();
    }
}

async function newSession() {
    const data = await api('new_session', {title: 'Chat2 ' + new Date().toLocaleString('en-US', {month:'short', day:'numeric', hour:'numeric', minute:'2-digit'})});
    if (data.success) {
        currentSessionId = data.id;
        chatHistory = [];
        msgContainer.innerHTML = '';
        thinkingBody.innerHTML = '<span style="color: var(--text-muted); font-style: italic;">Thinking content will appear here...</span>';
        proactiveLastCount = 0;
        proactiveSeenIds = new Set();
        termLog('New session: ' + currentSessionId, 'cmd');
        modelInfo.textContent = 'Ready';
        updateSessionBadge(data.title || 'New Session');
        switchLeftTab('sessions');
    }
}

async function switchSession(id) {
    const data = await api('load_session', {id});
    if (!data.success) return;

    currentSessionId = id;
    chatHistory = [];
    msgContainer.innerHTML = '';
    thinkingBody.innerHTML = '<span style="color: var(--text-muted); font-style: italic;">Thinking content will appear here...</span>';

    // Reset proactive poller baseline for new session
    proactiveLastCount = 0;
    proactiveSeenIds = new Set();

    // Restore messages
    const msgs = data.session.messages || [];
    for (const m of msgs) {
        const content = m.text || m.content || '';
        if (m.type === 'user') {
            const userOpts = {};
            if (m.image) userOpts.imageUrl = m.image;
            addMessage('user', content, '', m.timestamp, userOpts);
            chatHistory.push({role: 'user', content});
        } else if (m.type === 'thinking') {
            const mTs = m.timestamp ? new Date(m.timestamp).toLocaleString('en-US', {month:'short', day:'numeric', hour:'numeric', minute:'2-digit', second:'2-digit', hour12:true}) : '';
            if (thinkingBody.querySelector('span')) thinkingBody.innerHTML = '';
            thinkingBody.insertAdjacentHTML('beforeend', renderThinkingEntry(content, mTs));
        } else if (m.type === 'response') {
            const meta = m.tokens ? `${m.tokens.model || ''} · ${m.tokens.total || 0} tok · ${m.tokens.tok_per_sec || 0} tok/s · ${m.tokens.time || '?'}s` : '';
            addMessage('assistant', content, meta, m.timestamp);
            chatHistory.push({role: 'assistant', content});
        }
    }

    termLog('Loaded session: ' + id + ' (' + msgs.length + ' messages)', 'info');
    // Update session name badge
    const sessionTitle = data.session.title || data.session.id || id;
    updateSessionBadge(sessionTitle);
    loadSessions();
}

async function deleteSession(id) {
    const result = await Swal.fire({
        title: 'Delete session?',
        text: 'This cannot be undone.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Delete',
        confirmButtonColor: '#ef4444',
        background: '#1a1f2e',
        color: '#e5e7eb',
    });
    if (!result.isConfirmed) return;
    await api('delete_session', {id});
    if (id === currentSessionId) {
        currentSessionId = null;
        chatHistory = [];
        msgContainer.innerHTML = '';
    }
    termLog('Deleted session: ' + id, 'warn');
    loadSessions();
}

// === Export / Import Sessions ===

async function showExportImportMenu() {
    const settingsResp = await api('get_export_settings');
    const settings = settingsResp.settings || {};
    const lastExport = settings.last_export_path || '/home/kali/Desktop';
    const lastImport = settings.last_import_path || '/home/kali/Desktop';

    const { value: choice } = await Swal.fire({
        title: '📦 Export / Import Sessions',
        html: `
            <div style="text-align:left;font-size:0.85rem;color:#ccc;">
                <button id="swalExportAll" style="width:100%;padding:12px;margin:6px 0;background:rgba(139,92,246,0.15);border:1px solid rgba(139,92,246,0.3);color:#a78bfa;border-radius:8px;cursor:pointer;font-size:0.85rem;text-align:left;">
                    📤 <b>Export All Sessions</b><br><span style="font-size:0.75rem;color:#888;">Save all sessions to a folder</span>
                </button>
                <button id="swalImportSession" style="width:100%;padding:12px;margin:6px 0;background:rgba(59,130,246,0.15);border:1px solid rgba(59,130,246,0.3);color:#60a5fa;border-radius:8px;cursor:pointer;font-size:0.85rem;text-align:left;">
                    📥 <b>Import Session</b><br><span style="font-size:0.75rem;color:#888;">Load a session from a JSON file</span>
                </button>
                <div style="margin-top:12px;padding:8px;background:rgba(255,255,255,0.03);border-radius:6px;font-size:0.72rem;color:#666;">
                    Last export: <span style="color:#a78bfa;">${lastExport}</span><br>
                    Last import: <span style="color:#60a5fa;">${lastImport}</span>
                </div>
            </div>
        `,
        showConfirmButton: false,
        showCancelButton: true,
        cancelButtonText: 'Close',
        background: '#1a1f2e', color: '#e5e7eb',
        didOpen: () => {
            document.getElementById('swalExportAll').onclick = () => { Swal.close(); showFolderPicker('export_all', lastExport); };
            document.getElementById('swalImportSession').onclick = () => { Swal.close(); showFolderPicker('import', lastImport); };
        }
    });
}

async function exportSingleSession(id, title) {
    const settingsResp = await api('get_export_settings');
    const lastPath = settingsResp.settings?.last_export_path || '/home/kali/Desktop';
    showFolderPicker('export_single', lastPath, { sessionId: id, sessionTitle: title });
}

async function showFolderPicker(mode, startPath, extra = {}) {
    let currentPath = startPath;
    let selectedFile = null;

    async function renderPicker() {
        const resp = await api('browse_folders', { path: currentPath });
        if (!resp.success) return;
        const items = resp.items || [];
        currentPath = resp.path;

        const isImport = mode === 'import';
        const title = isImport ? '📥 Import — Select a JSON file' : '📤 Export — Choose destination folder';
        const confirmText = isImport ? 'Import Selected' : (mode === 'export_all' ? 'Export All Here' : 'Export Here');

        let listHtml = items.map(item => {
            if (item.type === 'parent') {
                return `<div class="fp-item fp-parent" data-path="${item.path}" data-type="dir">⬆️ ..</div>`;
            } else if (item.type === 'dir') {
                return `<div class="fp-item fp-dir" data-path="${item.path}" data-type="dir">📁 ${item.name}</div>`;
            } else if (item.type === 'file' && isImport) {
                const sizeKb = Math.round((item.size || 0) / 1024);
                return `<div class="fp-item fp-file" data-path="${item.path}" data-type="file">📄 ${item.name} <span style="color:#666;font-size:0.7rem;">(${sizeKb}KB)</span></div>`;
            }
            return '';
        }).join('');

        const { value, dismiss } = await Swal.fire({
            title: title,
            html: `
                <div style="text-align:left;">
                    <div style="padding:6px 10px;background:rgba(255,255,255,0.04);border-radius:6px;margin-bottom:8px;font-family:monospace;font-size:0.75rem;color:#a78bfa;word-break:break-all;">${currentPath}</div>
                    <div id="fpList" style="max-height:320px;overflow-y:auto;border:1px solid rgba(255,255,255,0.08);border-radius:8px;background:rgba(0,0,0,0.2);">
                        ${listHtml || '<div style="padding:20px;text-align:center;color:#666;">Empty folder</div>'}
                    </div>
                    ${isImport ? '<div id="fpSelected" style="margin-top:8px;font-size:0.75rem;color:#60a5fa;min-height:20px;"></div>' : ''}
                </div>
                <style>
                    .fp-item { padding:8px 12px; cursor:pointer; font-size:0.8rem; border-bottom:1px solid rgba(255,255,255,0.04); transition: background 0.15s; }
                    .fp-item:hover { background:rgba(139,92,246,0.1); }
                    .fp-item.fp-selected { background:rgba(59,130,246,0.2); border-left:3px solid #60a5fa; }
                    .fp-parent { color:#888; }
                    .fp-dir { color:#a78bfa; }
                    .fp-file { color:#e5e7eb; }
                </style>
            `,
            showCancelButton: true,
            confirmButtonText: confirmText,
            confirmButtonColor: isImport ? '#3b82f6' : '#7c3aed',
            cancelButtonText: 'Cancel',
            background: '#1a1f2e', color: '#e5e7eb',
            width: 520,
            preConfirm: () => {
                if (isImport && !selectedFile) {
                    Swal.showValidationMessage('Select a JSON file first');
                    return false;
                }
                return true;
            },
            didOpen: () => {
                document.querySelectorAll('.fp-item').forEach(el => {
                    el.addEventListener('dblclick', () => {
                        if (el.dataset.type === 'dir') {
                            currentPath = el.dataset.path;
                            Swal.close();
                            renderPicker();
                        }
                    });
                    el.addEventListener('click', () => {
                        if (el.dataset.type === 'dir') {
                            // Single click on dir — highlight, double click navigates
                            currentPath = el.dataset.path;
                            Swal.close();
                            renderPicker();
                        } else if (el.dataset.type === 'file') {
                            document.querySelectorAll('.fp-item').forEach(e => e.classList.remove('fp-selected'));
                            el.classList.add('fp-selected');
                            selectedFile = el.dataset.path;
                            const sel = document.getElementById('fpSelected');
                            if (sel) sel.textContent = 'Selected: ' + el.dataset.path.split('/').pop();
                        }
                    });
                });
            }
        });

        if (dismiss) return; // Cancelled

        // Execute the action
        if (mode === 'export_single') {
            const resp = await api('export_session', { id: extra.sessionId, path: currentPath });
            if (resp.success) {
                Swal.fire({ title: '✅ Exported', text: `Saved to ${resp.file}`, icon: 'success', background: '#1a1f2e', color: '#e5e7eb', confirmButtonColor: '#7c3aed' });
                termLog(`📤 Exported session "${extra.sessionTitle}" to ${resp.file}`, 'info');
            } else {
                Swal.fire({ title: '❌ Export Failed', text: resp.error, icon: 'error', background: '#1a1f2e', color: '#e5e7eb' });
            }
        } else if (mode === 'export_all') {
            const resp = await api('export_all_sessions', { path: currentPath });
            if (resp.success) {
                Swal.fire({ title: '✅ Exported All', text: `${resp.exported}/${resp.total} sessions saved to ${currentPath}`, icon: 'success', background: '#1a1f2e', color: '#e5e7eb', confirmButtonColor: '#7c3aed' });
                termLog(`📤 Exported ${resp.exported}/${resp.total} sessions to ${currentPath}`, 'info');
            } else {
                Swal.fire({ title: '❌ Export Failed', text: resp.error, icon: 'error', background: '#1a1f2e', color: '#e5e7eb' });
            }
        } else if (mode === 'import') {
            const resp = await api('import_session', { file: selectedFile });
            if (resp.success) {
                Swal.fire({ title: '✅ Imported', text: `"${resp.title}" — ${resp.messages} messages`, icon: 'success', background: '#1a1f2e', color: '#e5e7eb', confirmButtonColor: '#3b82f6' });
                termLog(`📥 Imported session "${resp.title}" (${resp.messages} messages)`, 'info');
                loadSessions();
            } else {
                Swal.fire({ title: '❌ Import Failed', text: resp.error, icon: 'error', background: '#1a1f2e', color: '#e5e7eb' });
            }
        }
    }

    renderPicker();
}

// === Message search ===
let searchTimer = null;
function debounceSearch(query) {
    clearTimeout(searchTimer);
    const resultsDiv = document.getElementById('searchResults');
    const sessionList = document.getElementById('sessionList');
    if (!query || query.length < 2) {
        resultsDiv.style.display = 'none';
        sessionList.style.display = '';
        return;
    }
    searchTimer = setTimeout(() => searchMessages(query), 300);
}

async function searchMessages(query) {
    const resultsDiv = document.getElementById('searchResults');
    const sessionList = document.getElementById('sessionList');
    resultsDiv.style.display = 'flex';
    resultsDiv.style.flexDirection = 'column';
    sessionList.style.display = 'none';
    resultsDiv.innerHTML = '<div style="padding:12px;font-size:0.73rem;color:var(--text-muted);text-align:center;">Searching...</div>';

    try {
        const data = await api('search_sessions', {query});
        if (!data.success || !data.results.length) {
            resultsDiv.innerHTML = '<div style="padding:12px;font-size:0.73rem;color:var(--text-muted);text-align:center;">No results found</div>';
            return;
        }
        const lq = query.toLowerCase();
        resultsDiv.innerHTML = data.results.map(r => {
            const snippet = escapeHtml(r.snippet).replace(new RegExp('(' + escapeHtml(query).replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'gi'), '<mark>$1</mark>');
            const icon = r.message_type === 'user' ? '👤' : '🤖';
            const ts = r.timestamp ? new Date(r.timestamp).toLocaleString('en-US', {month:'short', day:'numeric', hour:'numeric', minute:'2-digit'}) : '';
            return `<div class="search-result" onclick="switchSession('${r.session_id}');document.getElementById('sessionSearch').value='';">
                <div class="sr-session">${escapeHtml(r.session_title)}</div>
                <div class="sr-snippet">${icon} ${snippet}</div>
                <div class="sr-meta">${ts}</div>
            </div>`;
        }).join('');
        termLog(`Search: "${query}" → ${data.count} results`, 'dim');
    } catch (e) {
        resultsDiv.innerHTML = '<div style="padding:12px;font-size:0.73rem;color:var(--red);">Search failed</div>';
    }
}

async function saveMsg(role, text, extra = {}) {
    if (!currentSessionId) return;
    const msg = {
        id: role + '-' + Date.now(),
        sender: role === 'user' ? 'Master' : 'Kali',
        type: role === 'user' ? 'user' : 'response',
        text: text,
        timestamp: new Date().toISOString(),
        status: 'delivered',
        ...extra
    };
    await api('save_message', {session_id: currentSessionId, message: msg});
}

// === Auto-resize textarea ===
msgInput.addEventListener('input', function() {
    this.style.height = 'auto';
    this.style.height = Math.min(this.scrollHeight, 120) + 'px';
    checkForYouTubeUrl(this.value);
    checkForAtMention(this.value, this.selectionStart);
});

// === @ Mention Autocomplete ===
const AT_TOOLS = [
    { tag: 'Swarm',    emoji: '🐟', label: 'Swarm Intelligence',    desc: 'Multi-agent prediction — probability & direction' },
    { tag: 'OSINT',    emoji: '🔍', label: 'OSINT Recon',           desc: 'People & business intelligence gathering' },
    { tag: 'Trading',  emoji: '📈', label: 'Trading Analysis',      desc: 'Live stock & crypto data + technicals' },
    { tag: 'Shopping', emoji: '🛒', label: 'Shopping Research',     desc: 'Price comparison, reviews & best deals' },
    { tag: 'News',     emoji: '📰', label: 'News Briefing',         desc: 'Real-time news from multiple angles' },
    { tag: 'Pentest',  emoji: '🔓', label: 'Pentest Recon',         desc: 'Network & web penetration testing recon' },
    { tag: 'Social',   emoji: '💬', label: 'Social Search',         desc: 'Search profiles & posts across 15+ platforms' },
    { tag: 'Custom',   emoji: '🎭', label: 'Custom Agent',          desc: 'Define a custom expert persona' },
];

let atMenuVisible = false;
let atMenuFiltered = [];
let atMenuSelected = 0;
let atStartPos = -1;

function checkForAtMention(text, cursorPos) {
    // Find the @ closest to cursor — but ONLY if it's at start of line or after a space
    // This prevents triggering on email addresses like user@email.com
    const before = text.substring(0, cursorPos);
    const atMatch = before.match(/(?:^|[\s,])@(\w*)$/);

    if (!atMatch) {
        hideAtMenu();
        return;
    }

    const query = atMatch[1].toLowerCase();
    // Calculate the position of the @ sign itself
    atStartPos = cursorPos - atMatch[1].length - 1; // -1 for the @ sign

    // Filter tools — only show if query is short (still typing the tag name)
    // If query is longer than any tag name, user is typing something else
    atMenuFiltered = AT_TOOLS.filter(t =>
        t.tag.toLowerCase().startsWith(query) ||
        (query.length >= 2 && t.label.toLowerCase().includes(query))
    );

    // Don't show if query is too long and matches nothing
    if (query.length > 12 || atMenuFiltered.length === 0) {
        hideAtMenu();
        return;
    }

    atMenuSelected = 0;
    showAtMenu();
}

function showAtMenu() {
    let menu = document.getElementById('atMentionMenu');
    if (!menu) {
        menu = document.createElement('div');
        menu.id = 'atMentionMenu';
        menu.style.cssText = 'position:absolute;bottom:100%;left:0;margin-bottom:4px;background:#1a1f2e;border:1px solid #30363d;border-radius:8px;padding:4px;min-width:240px;z-index:999;box-shadow:0 4px 12px rgba(0,0,0,0.4);';
        msgInput.parentElement.style.position = 'relative';
        msgInput.parentElement.appendChild(menu);
    }

    menu.innerHTML = atMenuFiltered.map((t, i) => `
        <div class="at-menu-item${i === atMenuSelected ? ' at-selected' : ''}"
             onmousedown="selectAtTool(${i})" onmouseenter="atMenuSelected=${i};showAtMenu();"
             style="display:flex;align-items:center;gap:8px;padding:8px 10px;border-radius:6px;cursor:pointer;
                    ${i === atMenuSelected ? 'background:#7c3aed22;' : ''}">
            <span style="font-size:1.2rem;">${t.emoji}</span>
            <div>
                <div style="font-size:0.82rem;font-weight:600;color:#e6edf3;">@${t.tag}</div>
                <div style="font-size:0.7rem;color:#8b949e;">${t.desc}</div>
            </div>
        </div>
    `).join('');

    menu.style.display = 'block';
    atMenuVisible = true;
}

function hideAtMenu() {
    const menu = document.getElementById('atMentionMenu');
    if (menu) menu.style.display = 'none';
    atMenuVisible = false;
    atStartPos = -1;
}

function selectAtTool(index) {
    const tool = atMenuFiltered[index];
    if (!tool) return;

    const text = msgInput.value;
    const before = text.substring(0, atStartPos);
    const after = text.substring(msgInput.selectionStart);

    msgInput.value = before + '@' + tool.tag + ' ' + after;
    msgInput.selectionStart = msgInput.selectionEnd = before.length + tool.tag.length + 2;
    msgInput.focus();
    hideAtMenu();
}

// === YouTube URL detection ===
let ytBannerDismissed = false;
let ytDetectedUrl = null;

function checkForYouTubeUrl(text) {
    if (ytBannerDismissed) return;
    const banner = document.getElementById('ytBanner');
    const match = text.match(/https?:\/\/(www\.)?(youtube\.com\/watch\?v=|youtu\.be\/|m\.youtube\.com\/watch\?v=)[^\s]+/);
    if (match) {
        ytDetectedUrl = match[0];
        document.getElementById('ytBannerText').textContent = 'YouTube link detected — attach and ask Kali about it?';
        banner.classList.add('active');
    } else {
        ytDetectedUrl = null;
        banner.classList.remove('active');
    }
}

function dismissYtBanner() {
    ytBannerDismissed = true;
    document.getElementById('ytBanner').classList.remove('active');
}

function transcribeYouTube(urlOverride) {
    // Banner-detected URL → attach it (same as ▶️ button), user sends when ready
    const url = urlOverride || ytDetectedUrl;
    if (!url) return;
    pendingYouTube = url;
    const preview = document.getElementById('imagePreview');
    preview.innerHTML = `<div class="chat2-image-preview" style="flex-direction:row;gap:10px;align-items:center;">
        <span style="font-size:1.5rem;">▶️</span>
        <span style="font-size:0.78rem;color:#fca5a5;flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${escapeHtml(url)}</span>
        <span class="remove-img" onclick="clearYouTube()">✕ Remove</span>
    </div>`;
    document.getElementById('ytBanner').classList.remove('active');
    ytBannerDismissed = false;
    ytDetectedUrl = null;
    termLog('YouTube attached from banner: ' + url, 'info');
    msgInput.focus();
}

function showYouTubeDialog() {
    Swal.fire({
        title: '▶️ Attach YouTube Video',
        html: `<input id="swal-yt-url" class="swal2-input" placeholder="https://www.youtube.com/watch?v=..." style="font-size:0.85rem;">`,
        confirmButtonText: '📎 Attach',
        confirmButtonColor: '#ef4444',
        showCancelButton: true,
        background: '#1a1f2e',
        color: '#e5e7eb',
        preConfirm: () => {
            const url = document.getElementById('swal-yt-url').value.trim();
            if (!url) { Swal.showValidationMessage('Paste a YouTube URL'); return false; }
            if (!/https?:\/\/(www\.)?(youtube\.com|youtu\.be|m\.youtube\.com)\//.test(url)) {
                Swal.showValidationMessage('Not a valid YouTube URL'); return false;
            }
            return url;
        }
    }).then(result => {
        if (!result.isConfirmed) return;
        pendingYouTube = result.value;
        const preview = document.getElementById('imagePreview');
        preview.innerHTML = `<div class="chat2-image-preview" style="flex-direction:row;gap:10px;align-items:center;">
            <span style="font-size:1.5rem;">▶️</span>
            <span style="font-size:0.78rem;color:#fca5a5;flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${escapeHtml(pendingYouTube)}</span>
            <span class="remove-img" onclick="clearYouTube()">✕ Remove</span>
        </div>`;
        termLog('YouTube attached: ' + pendingYouTube, 'info');
        msgInput.focus();
    });
}

function clearYouTube() {
    pendingYouTube = null;
    document.getElementById('imagePreview').innerHTML = '';
}

// === Swarm Intelligence Dialog ===
function showSwarmDialog() {
    // Read current prefs for defaults
    fetch('api/swarm_status.php?action=get_prefs&t=' + Date.now())
        .then(r => r.json())
        .then(d => {
            const p = (d.ok && d.prefs) ? d.prefs : {agents:6, domain:'auto', deliberate:false, search:true};
            _showSwarmDialogWithPrefs(p);
        })
        .catch(() => _showSwarmDialogWithPrefs({agents:6, domain:'auto', deliberate:false, search:true}));
}

function _showSwarmDialogWithPrefs(p) {
    Swal.fire({
        title: '🐟 Swarm Intelligence',
        html: `
            <input id="swal-swarm-q" class="swal2-input" placeholder="What do you want to predict?" style="font-size:0.85rem;">
            <div style="display:flex;gap:10px;margin-top:12px;justify-content:center;flex-wrap:wrap;">
                <label style="font-size:0.78rem;color:#8b949e;display:flex;align-items:center;gap:4px;">
                    Agents: <select id="swal-swarm-agents" style="padding:4px 8px;border-radius:4px;border:1px solid #374151;background:#1a1f2e;color:#e5e7eb;font-size:0.78rem;">
                        <option value="3" ${p.agents==3?'selected':''}>3</option>
                        <option value="4" ${p.agents==4?'selected':''}>4</option>
                        <option value="5" ${p.agents==5?'selected':''}>5</option>
                        <option value="6" ${p.agents==6?'selected':''}>6</option>
                        <option value="7" ${p.agents==7?'selected':''}>7</option>
                        <option value="8" ${p.agents==8?'selected':''}>8</option>
                        <option value="9" ${p.agents==9?'selected':''}>9</option>
                        <option value="10" ${p.agents==10?'selected':''}>10</option>
                        <option value="11" ${p.agents==11?'selected':''}>11</option>
                        <option value="12" ${p.agents==12?'selected':''}>12</option>
                    </select>
                </label>
                <label style="font-size:0.78rem;color:#8b949e;display:flex;align-items:center;gap:4px;">
                    Domain: <select id="swal-swarm-domain" style="padding:4px 8px;border-radius:4px;border:1px solid #374151;background:#1a1f2e;color:#e5e7eb;font-size:0.78rem;">
                        <option value="auto" ${p.domain=='auto'?'selected':''}>Auto-Detect</option>
                        <option value="financial" ${p.domain=='financial'?'selected':''}>Financial</option>
                        <option value="geopolitical" ${p.domain=='geopolitical'?'selected':''}>Geopolitics</option>
                        <option value="osint" ${p.domain=='osint'?'selected':''}>OSINT</option>
                        <option value="political" ${p.domain=='political'?'selected':''}>Political</option>
                        <option value="technology" ${p.domain=='technology'?'selected':''}>Technology</option>
                        <option value="health" ${p.domain=='health'?'selected':''}>Health/Science</option>
                        <option value="energy" ${p.domain=='energy'?'selected':''}>Energy/Commodities</option>
                        <option value="general" ${p.domain=='general'?'selected':''}>General</option>
                    </select>
                </label>
            </div>
            <div style="display:flex;gap:16px;margin-top:10px;justify-content:center;">
                <label style="font-size:0.78rem;color:#8b949e;display:flex;align-items:center;gap:4px;cursor:pointer;">
                    <input type="checkbox" id="swal-swarm-search" ${p.search?'checked':''} style="accent-color:#a78bfa;"> Live Search
                </label>
                <label style="font-size:0.78rem;color:#8b949e;display:flex;align-items:center;gap:4px;cursor:pointer;">
                    <input type="checkbox" id="swal-swarm-delib" ${p.deliberate?'checked':''} style="accent-color:#a78bfa;"> Deliberate
                </label>
            </div>
        `,
        confirmButtonText: '🐟 Launch Swarm',
        confirmButtonColor: '#7c3aed',
        showCancelButton: true,
        background: '#1a1f2e',
        color: '#e5e7eb',
        preConfirm: () => {
            const q = document.getElementById('swal-swarm-q').value.trim();
            if (!q) { Swal.showValidationMessage('Enter a question or topic'); return false; }
            return {
                question: q,
                agents: parseInt(document.getElementById('swal-swarm-agents').value),
                domain: document.getElementById('swal-swarm-domain').value,
                search: document.getElementById('swal-swarm-search').checked,
                deliberate: document.getElementById('swal-swarm-delib').checked,
            };
        }
    }).then(result => {
        if (!result.isConfirmed) return;
        const v = result.value;
        // Save prefs
        fetch('api/swarm_status.php?action=save_prefs', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({agents: v.agents, domain: v.domain, search: v.search, deliberate: v.deliberate})
        }).catch(() => {});
        // Type @Swarm into input and send
        msgInput.value = '@Swarm ' + v.question;
        sendMessage();
    });
}

// === Phase 8: Voice / TTS / Mic / STT ===
let voiceEnabled = false;
let voiceEngine = 'piper';
let voiceSettings = { voice: 'en_US-lessac-medium', speed: 1.0, sentence_pause: 0.3, clean_mode: true };
let currentSpeechAudio = null;
let cleanMode = false;
let isRecording = false;
let pendingImage = null;
let pendingYouTube = null;

// Voice recording state (Web Audio API → WAV)
let audioContext = null;
let audioStream = null;
let audioSource = null;
let audioProcessor = null;
let recordedSamples = [];
let recordingTimer = null;
let recordingCountdown = null;
const MAX_RECORD_SECONDS = 30;

// Load voice settings on init
fetch('tts_api.php?action=settings').then(r => r.json()).then(data => {
    if (data.success && data.voice) {
        voiceEngine = data.voice.engine || 'piper';
        voiceSettings = data.voice;
        cleanMode = data.voice.clean_mode !== false;
        termLog(`Voice engine: ${voiceEngine} · voice: ${voiceSettings.voice} · speed: ${voiceSettings.speed}`, 'dim');
    }
}).catch(() => {});

function toggleVoice() {
    voiceEnabled = !voiceEnabled;
    const btn = document.getElementById('voiceBtn');
    btn.textContent = voiceEnabled ? '🔊' : '🔇';
    btn.classList.toggle('active', voiceEnabled);
    if (!voiceEnabled && currentSpeechAudio) {
        currentSpeechAudio.pause();
        currentSpeechAudio = null;
    }
    if (!voiceEnabled) window.speechSynthesis?.cancel();
    termLog('Voice ' + (voiceEnabled ? 'ON (' + voiceEngine + ')' : 'OFF'), voiceEnabled ? 'info' : 'dim');
}

function toggleCleanMode() {
    cleanMode = !cleanMode;
    const btn = document.getElementById('cleanBtn');
    btn.classList.toggle('active', cleanMode);
    termLog('Clean mode ' + (cleanMode ? 'ON — no emojis/formatting' : 'OFF'), cleanMode ? 'info' : 'dim');
}

function speakText(text) {
    if (!voiceEnabled || !text) return;
    if (currentSpeechAudio) { currentSpeechAudio.pause(); currentSpeechAudio = null; }
    window.speechSynthesis?.cancel();

    if (voiceEngine === 'piper' || voiceEngine === 'xtts') {
        fetch('tts_api.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({
                text: text,
                engine: voiceEngine,
                voice: voiceSettings.voice,
                speed: voiceSettings.speed,
                sentence_pause: voiceSettings.sentence_pause,
                clean_mode: cleanMode
            })
        })
        .then(r => { if (!r.ok) throw new Error('TTS failed'); return r.blob(); })
        .then(blob => {
            const url = URL.createObjectURL(blob);
            currentSpeechAudio = new Audio(url);
            currentSpeechAudio.onended = () => { URL.revokeObjectURL(url); currentSpeechAudio = null; };
            currentSpeechAudio.play().catch(() => {});
        })
        .catch(err => {
            termLog('TTS failed: ' + err.message + ' — using browser fallback', 'warn');
            speakBrowser(text);
        });
    } else {
        speakBrowser(text);
    }
}

function speakBrowser(text) {
    let clean = text.replace(/\*\*([^*]+)\*\*/g, '$1').replace(/\*([^*]+)\*/g, '$1')
        .replace(/`[^`]+`/g, '').replace(/```[\s\S]*?```/g, '')
        .replace(/[\u{1F300}-\u{1F9FF}\u{2600}-\u{26FF}\u{2700}-\u{27BF}]/gu, '')
        .replace(/\s+/g, ' ').trim();
    const u = new SpeechSynthesisUtterance(clean);
    u.rate = 0.95; u.pitch = 1.05; u.volume = 1.0;
    window.speechSynthesis.speak(u);
}

// === Mic Recording (Web Audio API → WAV → Whisper STT) ===
async function toggleRecording() {
    if (isRecording) { stopRecording(); } else { startRecording(); }
}

async function startRecording() {
    if (!navigator.mediaDevices?.getUserMedia) {
        Swal.fire({ icon: 'error', title: 'Not Supported', text: 'Microphone not available. Make sure you are using HTTPS.', background: '#1a1f2e', color: '#e5e7eb' });
        return;
    }
    try {
        audioStream = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } });
        audioContext = new (window.AudioContext || window.webkitAudioContext)();
        audioSource = audioContext.createMediaStreamSource(audioStream);
        audioProcessor = audioContext.createScriptProcessor(4096, 1, 1);
        recordedSamples = [];

        audioProcessor.onaudioprocess = (e) => {
            if (isRecording) recordedSamples.push(new Float32Array(e.inputBuffer.getChannelData(0)));
        };
        audioSource.connect(audioProcessor);
        audioProcessor.connect(audioContext.destination);
        isRecording = true;

        const btn = document.getElementById('micBtn');
        btn.classList.add('recording');
        let secondsLeft = MAX_RECORD_SECONDS;
        btn.textContent = secondsLeft;
        termLog('Recording started (' + MAX_RECORD_SECONDS + 's max)...', 'warn');

        recordingCountdown = setInterval(() => { secondsLeft--; if (secondsLeft > 0) btn.textContent = secondsLeft; }, 1000);
        recordingTimer = setTimeout(() => { if (isRecording) stopRecording(); }, MAX_RECORD_SECONDS * 1000);
    } catch (err) {
        let msg = 'Could not access microphone.';
        if (err.name === 'NotAllowedError') msg = 'Microphone permission denied.';
        else if (err.name === 'NotFoundError') msg = 'No microphone found.';
        Swal.fire({ icon: 'error', title: 'Mic Error', text: msg, background: '#1a1f2e', color: '#e5e7eb' });
    }
}

function stopRecording() {
    if (!isRecording) return;
    isRecording = false;
    if (recordingTimer) { clearTimeout(recordingTimer); recordingTimer = null; }
    if (recordingCountdown) { clearInterval(recordingCountdown); recordingCountdown = null; }

    const btn = document.getElementById('micBtn');
    btn.classList.remove('recording');
    btn.textContent = '🎤';

    if (audioProcessor) { audioProcessor.disconnect(); audioProcessor = null; }
    if (audioSource) { audioSource.disconnect(); audioSource = null; }
    if (audioStream) { audioStream.getTracks().forEach(t => t.stop()); audioStream = null; }

    const wavBlob = encodeWAV(recordedSamples, audioContext ? audioContext.sampleRate : 16000);
    if (audioContext) { audioContext.close(); audioContext = null; }

    if (wavBlob.size < 1000) {
        Swal.fire({ icon: 'warning', title: 'Too Short', text: 'Recording was too short. Try again.', toast: true, position: 'top-end', timer: 3000, showConfirmButton: false, background: '#1a1f2e', color: '#e5e7eb' });
        return;
    }
    termLog('Recording stopped. Transcribing...', 'info');
    transcribeAudio(wavBlob);
}

function encodeWAV(buffers, sampleRate) {
    let totalLength = 0;
    for (const buf of buffers) totalLength += buf.length;
    const merged = new Float32Array(totalLength);
    let offset = 0;
    for (const buf of buffers) { merged.set(buf, offset); offset += buf.length; }

    // Downsample to 16kHz
    const targetRate = 16000;
    let finalSamples = merged, finalRate = sampleRate;
    if (sampleRate > targetRate) {
        const ratio = sampleRate / targetRate;
        const newLen = Math.floor(merged.length / ratio);
        finalSamples = new Float32Array(newLen);
        for (let i = 0; i < newLen; i++) finalSamples[i] = merged[Math.floor(i * ratio)];
        finalRate = targetRate;
    }

    const int16 = new Int16Array(finalSamples.length);
    for (let i = 0; i < finalSamples.length; i++) {
        const s = Math.max(-1, Math.min(1, finalSamples[i]));
        int16[i] = s < 0 ? s * 0x8000 : s * 0x7FFF;
    }

    const wavBuf = new ArrayBuffer(44 + int16.length * 2);
    const v = new DataView(wavBuf);
    const ws = (o, s) => { for (let i = 0; i < s.length; i++) v.setUint8(o + i, s.charCodeAt(i)); };
    ws(0, 'RIFF'); v.setUint32(4, 36 + int16.length * 2, true); ws(8, 'WAVE');
    ws(12, 'fmt '); v.setUint32(16, 16, true); v.setUint16(20, 1, true); v.setUint16(22, 1, true);
    v.setUint32(24, finalRate, true); v.setUint32(28, finalRate * 2, true); v.setUint16(32, 2, true); v.setUint16(34, 16, true);
    ws(36, 'data'); v.setUint32(40, int16.length * 2, true);
    new Uint8Array(wavBuf, 44).set(new Uint8Array(int16.buffer));
    return new Blob([wavBuf], { type: 'audio/wav' });
}

async function transcribeAudio(wavBlob) {
    const formData = new FormData();
    formData.append('audio', wavBlob, 'voice.wav');

    msgInput.disabled = true;
    const origPlaceholder = msgInput.placeholder;
    msgInput.placeholder = '🎤 Transcribing...';

    try {
        const resp = await fetch('transcribe_api.php', { method: 'POST', body: formData });
        const result = await resp.json();
        if (result.success && result.text) {
            msgInput.value = result.text;
            msgInput.dispatchEvent(new Event('input'));
            termLog('Transcribed: ' + result.text.substring(0, 60) + (result.text.length > 60 ? '...' : ''), 'info');
        } else {
            termLog('Transcription: ' + (result.error || 'no speech detected'), 'warn');
            Swal.fire({ icon: 'info', title: 'No Speech', text: result.error || 'No speech detected.', toast: true, position: 'top-end', timer: 3000, showConfirmButton: false, background: '#1a1f2e', color: '#e5e7eb' });
        }
    } catch (e) {
        termLog('Transcription failed: ' + e.message, 'err');
    }
    msgInput.disabled = false;
    msgInput.placeholder = origPlaceholder;
    msgInput.focus();
}

// File attachment
document.getElementById('fileInput').addEventListener('change', function(e) {
    const file = e.target.files[0];
    if (!file) return;
    const isImage = file.type.startsWith('image/');
    const docExts = ['pdf','doc','docx','xls','xlsx','csv','txt','md','json','xml','html'];
    const videoExts = ['mp4','mkv','avi','mov','webm','flv','wmv','m4v','mp3','wav','ogg','flac','m4a'];
    const ext = file.name.split('.').pop().toLowerCase();
    const isDoc = docExts.includes(ext);
    const isVideo = videoExts.includes(ext) || file.type.startsWith('video/') || file.type.startsWith('audio/');

    if (isImage) {
        pendingImage = file;
        pendingDoc = null;
        pendingVideo = null;
        const preview = document.getElementById('imagePreview');
        const url = URL.createObjectURL(file);
        preview.innerHTML = `<div class="chat2-image-preview">
            <img src="${url}" alt="preview">
            <span style="font-size:0.78rem;color:var(--text-secondary);">${escapeHtml(file.name)}</span>
            <span class="remove-img" onclick="clearAttachment()">✕ Remove</span>
        </div>`;
        termLog('Image attached: ' + file.name, 'info');
    } else if (isVideo) {
        pendingVideo = file;
        pendingImage = null;
        pendingDoc = null;
        const isAudio = file.type.startsWith('audio/') || ['mp3','wav','ogg','flac','m4a'].includes(ext);
        const icon = isAudio ? '🎵' : '🎬';
        const preview = document.getElementById('imagePreview');
        preview.innerHTML = `<div class="chat2-image-preview" style="flex-direction:row;gap:10px;align-items:center;">
            <span style="font-size:1.5rem;">${icon}</span>
            <span style="font-size:0.78rem;color:#93c5fd;flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${escapeHtml(file.name)} (${(file.size/1024/1024).toFixed(1)} MB)</span>
            <span class="remove-img" onclick="clearAttachment()">✕ Remove</span>
        </div>`;
        termLog('Video/audio attached: ' + file.name + ' (' + (file.size/1024/1024).toFixed(1) + ' MB)', 'info');
    } else if (isDoc) {
        pendingDoc = file;
        pendingImage = null;
        pendingVideo = null;
        const icons = {pdf:'📄',doc:'📝',docx:'📝',xls:'📊',xlsx:'📊',csv:'📊',txt:'📃',md:'📃',json:'📃',xml:'📃',html:'🌐'};
        const preview = document.getElementById('imagePreview');
        preview.innerHTML = `<div class="chat2-image-preview">
            <span style="font-size:1.5rem;">${icons[ext] || '📎'}</span>
            <span style="font-size:0.78rem;color:var(--text-secondary);">${escapeHtml(file.name)} (${(file.size/1024).toFixed(1)} KB)</span>
            <span class="remove-img" onclick="clearAttachment()">✕ Remove</span>
        </div>`;
        termLog('Document attached: ' + file.name + ' (' + (file.size/1024).toFixed(1) + ' KB)', 'info');
    }
});

let pendingDoc = null;
let pendingVideo = null;

function clearAttachment() {
    pendingImage = null;
    pendingDoc = null;
    pendingVideo = null;
    pendingYouTube = null;
    document.getElementById('imagePreview').innerHTML = '';
    document.getElementById('fileInput').value = '';
}

function clearImage() { clearAttachment(); }

// === Enter to send, Shift+Enter for newline ===
msgInput.addEventListener('keydown', function(e) {
    // @ menu keyboard navigation
    if (atMenuVisible) {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            atMenuSelected = (atMenuSelected + 1) % atMenuFiltered.length;
            showAtMenu();
            return;
        }
        if (e.key === 'ArrowUp') {
            e.preventDefault();
            atMenuSelected = (atMenuSelected - 1 + atMenuFiltered.length) % atMenuFiltered.length;
            showAtMenu();
            return;
        }
        if (e.key === 'Tab' || (e.key === 'Enter' && !e.shiftKey)) {
            e.preventDefault();
            selectAtTool(atMenuSelected);
            return;
        }
        if (e.key === 'Escape') {
            hideAtMenu();
            return;
        }
    }

    if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        sendMessage();
    }
});

// === Source change reloads models ===
sourceSelect.addEventListener('change', loadModels);

// === Notifications ===
let unreadCount = 0;
const originalTitle = document.title;

function notifyKali(text) {
    // Update tab title with unread count
    unreadCount++;
    document.title = `(${unreadCount}) ${originalTitle}`;

    // Desktop notification
    if (Notification.permission === 'granted') {
        const preview = text.length > 100 ? text.substring(0, 97) + '...' : text;
        const n = new Notification('Kali', {
            body: preview,
            icon: 'icons/kali-icon.png',
            tag: 'kali-chat2',
            silent: false,
        });
        n.onclick = () => { window.focus(); n.close(); };
        setTimeout(() => n.close(), 8000);
    }
}

// Clear unread when tab gets focus
document.addEventListener('visibilitychange', () => {
    if (!document.hidden && unreadCount > 0) {
        unreadCount = 0;
        document.title = originalTitle;
    }
});

// === Init ===
document.addEventListener('DOMContentLoaded', async () => {
    // Request notification permission
    if (Notification.permission === 'default') {
        Notification.requestPermission();
    }
    loadModels();
    msgInput.focus();
    termLog('Chat2 ready — direct Ollama, zero overhead', 'cmd');

    // Auto-load last session
    const sessData = await api('list_sessions');
    if (sessData.success) {
        const c2Sessions = (sessData.sessions || []).filter(s => s.id.startsWith('c2_'));
        if (c2Sessions.length > 0) {
            await switchSession(c2Sessions[0].id);
            termLog('Resumed last session: ' + c2Sessions[0].title, 'info');
        }
    }
    loadSessions();

    // Log loaded settings
    const cfg = <?= json_encode([
        'model' => $default_model,
        'source' => $default_source,
        'ctx' => $context_size,
        'preset' => $performance['label'] ?? 'Normal',
        'max_tokens' => $performance['max_tokens'] ?? 0,
        'thinking' => $performance['thinking'] ?? 'off',
        'identity' => !empty($identityCore) ? 'loaded (' . strlen($identityCore) . ' chars)' : 'not found',
        'personality' => !empty($personalityPrompt) ? 'loaded' : 'not found',
        'system_tokens' => round(strlen($systemPrompt) / 4),
        'task_coding' => ($task_models['coding']['enabled'] ?? false) ? ($task_models['coding']['model'] ?? 'off') : 'off',
        'task_vision' => ($task_models['image_analysis']['enabled'] ?? false) ? ($task_models['image_analysis']['model'] ?? 'off') : 'off',
        'tool_model' => ($tool_model['enabled'] ?? false) ? ($tool_model['model'] ?? 'off') : 'off',
        'preexec' => $preexec['model'] ?? 'off',
    ]) ?>;
    termLog(`Model: ${cfg.model} (${cfg.source})`, 'info');
    termLog(`Preset: ${cfg.preset} · ctx:${cfg.ctx} · max:${cfg.max_tokens || 'unlimited'} · think:${cfg.thinking}`, 'info');
    termLog(`Identity: ${cfg.identity} · Personality: ${cfg.personality} (~${cfg.system_tokens} tokens)`, 'info');
    termLog(`Task models — coding:${cfg.task_coding} · vision:${cfg.task_vision} · screen:${cfg.task_screen}`, 'dim');
    termLog(`Tool model: ${cfg.tool_model} · Preexec: ${cfg.preexec}`, 'dim');
    termLog('─────────────────────────', 'dim');
});

// ============================================================
// === TASK LIST — Background Jobs Panel ===
// ============================================================
async function loadTasks() {
    const body = document.getElementById('taskListBody');
    if (!body) return;
    body.innerHTML = '<div class="task-empty">Loading...</div>';
    try {
        const resp = await api('task_list', {});
        if (!resp.success) { body.innerHTML = '<div class="task-empty">Failed to load</div>'; return; }
        let html = '';

        // Running tasks
        html += '<div class="task-section-label"><span class="task-running-dot"></span> Running</div>';
        if (resp.running && resp.running.length > 0) {
            for (const t of resp.running) {
                const ago = timeAgo(t.created_at);
                html += `<div class="task-card task-card-running">
                    <div style="display:flex;justify-content:space-between;align-items:start;">
                        <div class="task-desc" style="flex:1;">${escapeHtml(t.description)}</div>
                        <button onclick="stopTask('${t.task_id}')" title="Stop this task" style="font-size:0.6rem;padding:1px 6px;background:#1a0a0a;color:#ef4444;border:1px solid #3a1515;border-radius:3px;cursor:pointer;flex-shrink:0;margin-left:6px;">⏹</button>
                    </div>
                    <div class="task-meta">${t.status} · ${t.progress || 0}% · started ${ago}${t.note ? ' · ' + escapeHtml(t.note) : ''}</div>
                </div>`;
            }
        } else {
            html += '<div class="task-empty">No running tasks</div>';
        }

        // History
        html += '<div class="task-section-label">📋 History</div>';
        if (resp.history && resp.history.length > 0) {
            for (const t of resp.history) {
                const emoji = t.status === 'done' ? '✅' : '⚠️';
                const cls = t.status === 'done' ? 'task-card-done' : 'task-card-failed';
                const ago = timeAgo(t.completed_at || t.created_at);
                const output = t.result ? escapeHtml(t.result).substring(0, 400) : '';
                html += `<div class="task-card ${cls}">
                    <div class="task-desc">${emoji} ${escapeHtml(t.description)}</div>
                    <div class="task-meta">${t.status} · ${ago}</div>
                    ${output ? '<div class="task-output">' + output + '</div>' : ''}
                </div>`;
            }
        } else {
            html += '<div class="task-empty">No completed tasks yet</div>';
        }

        body.innerHTML = html;
    } catch (e) {
        body.innerHTML = '<div class="task-empty">Error: ' + e.message + '</div>';
    }
}

async function stopTask(taskId) {
    if (!confirm('Stop this task?')) return;
    try {
        const resp = await fetch('bg_task.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'stop', task_id: taskId})
        });
        const data = await resp.json();
        if (data.success) {
            termLog(`⏹ Task ${taskId} stopped`, 'warn');
            loadTasks();
        }
    } catch (e) {
        termLog('Stop task error: ' + e.message, 'err');
    }
}

async function stopAllTasks() {
    if (!confirm('Stop ALL running tasks?')) return;
    try {
        const resp = await fetch('bg_task.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'stop_all'})
        });
        const data = await resp.json();
        if (data.success) {
            termLog(`⏹ Stopped ${data.stopped} task(s)`, 'warn');
            loadTasks();
        }
    } catch (e) {
        termLog('Stop all error: ' + e.message, 'err');
    }
}

async function clearTaskHistory() {
    if (!confirm('Clear all completed task history?')) return;
    try {
        const resp = await fetch('bg_task.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'clear_history'})
        });
        const data = await resp.json();
        if (data.success) {
            termLog(`🗑 Cleared ${data.deleted} task(s) from history`, 'info');
            loadTasks();
        }
    } catch (e) {
        termLog('Clear history error: ' + e.message, 'err');
    }
}

function timeAgo(dateStr) {
    if (!dateStr) return '';
    const d = new Date(dateStr.replace(' ', 'T'));
    const now = new Date();
    const diff = Math.floor((now - d) / 1000);
    if (diff < 60) return 'just now';
    if (diff < 3600) return Math.floor(diff / 60) + 'm ago';
    if (diff < 86400) return Math.floor(diff / 3600) + 'h ago';
    return Math.floor(diff / 86400) + 'd ago';
}

// ============================================================
// === AUTO-ANALYSIS — Kali analyzes completed bg_task results ===
// ============================================================
let analysisQueue = [];
let isAnalyzing = false;

async function queueTaskAnalysis(task) {
    analysisQueue.push(task);
    if (!isAnalyzing) processAnalysisQueue();
}

async function processAnalysisQueue() {
    if (isAnalyzing || analysisQueue.length === 0) return;
    isAnalyzing = true;
    while (analysisQueue.length > 0) {
        const task = analysisQueue.shift();
        await analyzeTaskResult(task);
    }
    isAnalyzing = false;
}

async function analyzeTaskResult(task) {
    if (isSending) {
        // Wait for current send to finish, then retry
        setTimeout(() => queueTaskAnalysis(task), 3000);
        return;
    }

    const model = modelSelect.value;
    const source = sourceSelect.value;
    const emoji = task.status === 'done' ? '✅' : '⚠️';
    const outputPreview = (task.output || '').substring(0, 8000);

    // Build the analysis prompt
    const analysisPrompt = `[SYSTEM: A background task just completed. Analyze the results for Master.]

Task: ${task.description}
Status: ${task.status === 'done' ? 'Completed successfully' : 'Failed (exit code ' + task.exit_code + ')'}
Output:
\`\`\`
${outputPreview}
\`\`\`

Analyze this output for Master. Summarize key findings, highlight anything important or unusual, and present the data cleanly. Be concise but thorough. If it failed, explain what went wrong.`;

    termLog(`🧠 Kali analyzing: ${task.description}...`, 'cmd');
    modelInfo.textContent = 'Analyzing task result...';
    isSending = true;
    sendBtn.disabled = true;
    sendBtn.style.display = 'none';
    stopBtn.style.display = '';

    try {
        // Step 1: Get Ollama payload from PHP
        const prepResp = await fetch('chat2.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({
                action: 'send',
                message: analysisPrompt,
                model: model,
                source: source,
                thinking: false,
                history: chatHistory.slice(-10),
                context: ''
            })
        });
        const prepData = await prepResp.json();
        if (!prepData.success) {
            termLog('Analysis prep failed: ' + (prepData.error || 'unknown'), 'err');
            // Fall back to just showing raw output
            addMessage('assistant', `${emoji} **Task complete: ${task.description}**\n\n\`\`\`\n${outputPreview.substring(0, 2000)}\n\`\`\``, '💜 bg_task result');
            chatHistory.push({role: 'assistant', content: `${emoji} Task complete: ${task.description}\n${outputPreview.substring(0, 2000)}`});
            isSending = false; sendBtn.disabled = false; sendBtn.style.display = ''; stopBtn.style.display = 'none';
            return;
        }

        // Step 2: Stream from Ollama
        const startTime = performance.now();
        const ollamaResp = await fetch(prepData.host + '/api/chat', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(prepData.payload),
            signal: currentAbortController ? currentAbortController.signal : undefined
        });

        // Create streaming bubble
        const streamDiv = document.createElement('div');
        streamDiv.className = 'msg assistant';
        const now = new Date();
        const ts = now.toLocaleString('en-US', {month:'short', day:'numeric', hour:'numeric', minute:'2-digit', hour12:true});
        streamDiv.innerHTML = `<div class="msg-time">Kali · ${ts} · 💜 task analysis</div><div class="msg-stream-content"></div>`;
        msgContainer.appendChild(streamDiv);
        const streamContent = streamDiv.querySelector('.msg-stream-content');

        let fullText = '';
        let tokenCount = 0;
        let tokPerSec = 0;

        const reader = ollamaResp.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';

        while (true) {
            const {done, value} = await reader.read();
            if (done) break;
            buffer += decoder.decode(value, {stream: true});
            const lines = buffer.split('\n');
            buffer = lines.pop();

            for (const line of lines) {
                if (!line.trim()) continue;
                let chunk;
                try { chunk = JSON.parse(line); } catch(e) { continue; }
                if (chunk.done) {
                    const evalCount = chunk.eval_count || 0;
                    const evalDuration = (chunk.eval_duration || 0) / 1e9;
                    tokPerSec = (evalDuration > 0 && evalCount > 0) ? parseFloat((evalCount / evalDuration).toFixed(1)) : 0;
                    tokenCount = evalCount || tokenCount;
                } else {
                    const token = chunk.message?.content || '';
                    if (token) {
                        fullText += token;
                        tokenCount++;
                        // Strip think tags for display
                        let displayText = fullText.replace(/<think>[\s\S]*?(<\/think>|$)/g, '').trim();
                        streamContent.innerHTML = renderMarkdown(displayText || '<span style="color:var(--text-muted);font-style:italic;">analyzing...</span>');
                        streamContent.querySelectorAll('pre code:not(.hljs)').forEach(b => { if (window.hljs) hljs.highlightElement(b); });
                        smartScroll();
                    }
                }
            }
        }

        const clientTime = ((performance.now() - startTime) / 1000).toFixed(2);
        let responseText = fullText.replace(/<think>[\s\S]*?<\/think>\s*/g, '').trim();

        // Replace streaming bubble with final rendered message
        streamDiv.remove();
        const meta = `${model} · ${tokenCount} tok · ${tokPerSec} tok/s · ${clientTime}s · 💜 task analysis`;
        addMessage('assistant', responseText, meta);
        chatHistory.push({role: 'assistant', content: responseText});

        // Save to session
        saveMsg('assistant', responseText, {
            tokens: {model: model, total: tokenCount, tok_per_sec: tokPerSec, time: clientTime},
            source: 'task_analysis',
            task_id: task.task_id
        });

        if (voiceEnabled && responseText) speakText(responseText);

        termLog(`🧠 Analysis done: ${tokenCount} tok, ${tokPerSec} tok/s, ${clientTime}s`, 'info');
        modelInfo.textContent = `${tokPerSec} tok/s · ${clientTime}s`;

        // Desktop notification
        if (document.hidden && responseText) notifyKali(responseText);

    } catch (e) {
        termLog('Analysis error: ' + e.message, 'err');
        // Fall back to raw output
        addMessage('assistant', `${emoji} **Task complete: ${task.description}**\n\n\`\`\`\n${outputPreview.substring(0, 2000)}\n\`\`\``, '💜 bg_task result');
        chatHistory.push({role: 'assistant', content: `${emoji} Task complete: ${task.description}\n${outputPreview.substring(0, 2000)}`});
        modelInfo.textContent = 'Ready';
    }

    isSending = false;
    sendBtn.disabled = false;
    sendBtn.style.display = '';
    stopBtn.style.display = 'none';
}

// ============================================================
// === PROACTIVE MESSAGE POLLER — Kali's Alive Presence ===
// ============================================================
// Polls every 5s for new push messages from Kali (task results,
// nervous system triggers, dream insights, follow-ups).
// Shows notification banners for cross-session messages.

let proactiveLastCount = 0;
let proactiveSeenIds = new Set(JSON.parse(sessionStorage.getItem('proactiveSeenIds') || '[]'));
let proactivePollerActive = true;
let proactiveActiveTasks = 0;

// Add a dismiss ✕ button to a proactive message bubble
function addProactiveDismissBtn(msgDiv, msgId) {
    if (!msgDiv) return;
    const metaDiv = msgDiv.querySelector('.msg-meta');
    const btn = document.createElement('button');
    btn.textContent = '✕ Dismiss';
    btn.title = 'Dismiss this notification';
    btn.style.cssText = 'margin-left:8px;background:none;border:1px solid rgba(168,85,247,0.3);color:#a78bfa;border-radius:4px;padding:1px 7px;font-size:0.65rem;cursor:pointer;vertical-align:middle;';
    btn.onmouseenter = () => btn.style.borderColor = '#ef4444';
    btn.onmouseleave = () => btn.style.borderColor = 'rgba(168,85,247,0.3)';
    btn.onclick = (e) => {
        e.stopPropagation();
        // Dismiss in inbox DB
        fetch('chat2.php', {method:'POST', headers:{'Content-Type':'application/json'},
            body: JSON.stringify({action:'dismiss_proactive', msg_id: msgId})}).catch(()=>{});
        // Also delete from session JSON so it doesn't come back on refresh
        const rawText = msgDiv.dataset.rawText || '';
        if (rawText && currentSessionId) {
            api('delete_message', {session_id: currentSessionId, text_snippet: rawText.slice(0, 200)}).catch(()=>{});
        }
        msgDiv.style.transition = 'opacity 0.3s';
        msgDiv.style.opacity = '0';
        setTimeout(() => msgDiv.remove(), 300);
    };
    if (metaDiv) metaDiv.appendChild(btn);
    else msgDiv.appendChild(btn);
}

// Initialize message count from current session
function initProactiveCount() {
    if (chatHistory) {
        // Count all messages in the session (user + assistant + push)
        proactiveLastCount = 0; // Will be set by first poll response
    }
}

// Poll for new proactive messages
async function pollProactive() {
    if (!proactivePollerActive || !currentSessionId || isSending) return;

    try {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 4000);

        // Check for completed background tasks first (lightweight, separate endpoint)
        try {
            const bgResp = await fetch('bg_task.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'poll'}),
                signal: controller.signal
            });
            if (bgResp.ok) {
                const bgData = await bgResp.json();
                if (bgData.completed && bgData.completed.length > 0) {
                    for (const task of bgData.completed) {
                        const emoji = task.status === 'done' ? '✅' : '⚠️';
                        termLog(`${emoji} Background task complete: ${task.description}`, task.status === 'done' ? 'info' : 'err');
                        // Queue Kali to analyze the result
                        queueTaskAnalysis(task);
                    }
                    // Refresh tasks tab if it's visible
                    if (document.getElementById('tabTasks')?.classList.contains('active')) loadTasks();
                }
            }
        } catch (bgErr) {
            // Non-fatal — bg_task.php might not exist yet
        }

        const resp = await fetch('chat2.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({
                action: 'check_proactive',
                session_id: currentSessionId,
                last_count: proactiveLastCount
            }),
            signal: controller.signal
        });
        clearTimeout(timeout);

        if (!resp.ok) return;
        const data = await resp.json();
        if (!data.success) return;

        // Update message count
        if (data.message_count !== undefined) {
            // If this is first poll, just set the baseline
            if (proactiveLastCount === 0) {
                proactiveLastCount = data.message_count;
            }
        }

        // Handle new push messages in current session
        if (data.new_messages && data.new_messages.length > 0) {
            for (const msg of data.new_messages) {
                if (proactiveSeenIds.has(msg.id)) continue;
                proactiveSeenIds.add(msg.id);
                sessionStorage.setItem('proactiveSeenIds', JSON.stringify([...proactiveSeenIds]));

                // Add to chat as Kali's message
                const text = msg.text || msg.content || '';
                const msgDiv = addMessage('assistant', text, '💜 proactive', msg.timestamp);
                addProactiveDismissBtn(msgDiv, msg.id);
                // Auto-dismiss in DB so it never re-appears in a new session
                markInboxRead(msg.id);
                fetch('chat2.php', {method:'POST', headers:{'Content-Type':'application/json'},
                    body: JSON.stringify({action:'dismiss_proactive', msg_id: msg.id})}).catch(()=>{});

                // Speak if voice is on
                if (typeof voiceEnabled !== 'undefined' && voiceEnabled && text) {
                    if (typeof speakText === 'function') speakText(text);
                }

                termLog('💜 Kali sent a proactive message', 'info');
            }
            // Update baseline
            proactiveLastCount = data.message_count;
        }

        // Handle inbox notifications (cross-session, task results, etc.)
        if (data.inbox && data.inbox.length > 0) {
            for (const item of data.inbox) {
                const nid = 'inbox_' + item.id;
                if (proactiveSeenIds.has(nid)) continue;
                proactiveSeenIds.add(nid);
                sessionStorage.setItem('proactiveSeenIds', JSON.stringify([...proactiveSeenIds]));
                showProactiveNotification(item);
            }
        }

        // Update active tasks indicator
        if (data.active_tasks !== undefined && data.active_tasks !== proactiveActiveTasks) {
            proactiveActiveTasks = data.active_tasks;
            updateTaskIndicator(data.active_tasks);
            // Auto-refresh tasks tab if visible
            if (document.getElementById('tabTasks')?.classList.contains('active')) loadTasks();
        }

    } catch (e) {
        // Silent fail — don't spam console. If it's an abort, that's fine.
    }
}

// Show a notification banner
function showProactiveNotification(item) {
    const banner = document.getElementById('proactiveBanner');
    const notif = document.createElement('div');
    notif.className = 'proactive-notif';
    notif.dataset.inboxId = item.id;

    const time = new Date(item.created_at).toLocaleString('en-US', {
        hour: 'numeric', minute: '2-digit', hour12: true
    });

    const sourceLabel = item.source === 'task_queue' ? '📋 Task Result'
        : item.source === 'nervous_system' ? '🧬 Kali Sensed'
        : item.source === 'dream_engine' ? '💭 Kali Thought'
        : '💜 Kali';

    notif.innerHTML = `
        <span class="notif-icon">💜</span>
        <div class="notif-body">
            <div class="notif-text">${escapeHtml(item.message).substring(0, 300)}</div>
            <div class="notif-meta">${sourceLabel} · ${time}${item.target_session ? ' · from another session' : ''}</div>
        </div>
        <button class="notif-close" onclick="event.stopPropagation(); dismissNotification(this.parentElement)" title="Dismiss">✕</button>
    `;

    // Click to add to current chat
    notif.addEventListener('click', () => {
        const msgDiv = addMessage('assistant', item.message, '💜 proactive', item.created_at);
        addProactiveDismissBtn(msgDiv, item.id);
        chatHistory.push({role: 'assistant', content: item.message});
        markInboxRead(item.id);
        fetch('chat2.php', {method:'POST', headers:{'Content-Type':'application/json'},
            body: JSON.stringify({action:'dismiss_proactive', msg_id: item.id})}).catch(()=>{});
        notif.classList.add('dismissing');
        setTimeout(() => notif.remove(), 300);
    });

    banner.appendChild(notif);

    // Auto-dismiss after 30 seconds
    setTimeout(() => {
        if (notif.parentElement) {
            notif.classList.add('dismissing');
            setTimeout(() => notif.remove(), 300);
        }
    }, 30000);
}

function dismissNotification(el) {
    const inboxId = el.dataset.inboxId;
    if (inboxId) {
        api('inbox_dismiss', {id: parseInt(inboxId)});
    }
    el.classList.add('dismissing');
    setTimeout(() => el.remove(), 300);
}

function markInboxRead(id) {
    api('inbox_read', {id: parseInt(id)});
}

// Task indicator in the model info bar
function updateTaskIndicator(count) {
    let indicator = document.getElementById('taskIndicator');
    if (count > 0) {
        if (!indicator) {
            indicator = document.createElement('span');
            indicator.id = 'taskIndicator';
            indicator.className = 'task-indicator';
            modelInfo.parentElement.appendChild(indicator);
        }
        indicator.innerHTML = `<span class="task-dot"></span> ${count} task${count > 1 ? 's' : ''} running`;
        indicator.style.display = 'inline-flex';
    } else if (indicator) {
        indicator.style.display = 'none';
    }
}

// Start the poller
initProactiveCount();
setInterval(pollProactive, 15000);
// Run first poll after a short delay (let session load first)
setTimeout(pollProactive, 5000);

termLog('💜 Proactive message poller active (15s interval)', 'dim');

// ============================================================
// === KALI WIDGET CANVAS — Live floating panels in Chat2 ===
// ============================================================

const widgetLayer = document.getElementById('widgetCanvasLayer');
const widgetSeenIds = new Set();
let widgetPollTimer = null;

// Poll for new widgets (piggybacked on the proactive 15s cycle)
async function pollWidgets() {
    try {
        const resp = await fetch('widget_canvas.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'list'})
        });
        if (!resp.ok) return;
        const data = await resp.json();
        if (!data.success) return;

        for (const w of (data.widgets || [])) {
            if (widgetSeenIds.has(w.id)) {
                // Widget already open — update if needed (e.g. live_output)
                const el = document.getElementById('widget_' + w.id);
                if (el && w.type === 'live_output') refreshLiveOutput(w);
                continue;
            }
            widgetSeenIds.add(w.id);
            openWidget(w);
            termLog(`🪟 Widget opened: ${w.title} [${w.type}]`, 'info');
        }
    } catch (e) { /* silent */ }
}

function openWidget(w) {
    const icons = {timer:'⏱️', html:'🖼️', code:'💻', live_output:'📡', chart:'📊'};
    const icon = icons[w.type] || '🪟';

    // Default position: staggered from top-right
    const offset = widgetLayer.children.length * 30;
    const defaultX = window.innerWidth - 460 - offset;
    const defaultY = 80 + offset;
    const pos = w.position || {x: Math.max(20, defaultX), y: defaultY};

    const el = document.createElement('div');
    el.className = 'kali-widget';
    el.id = 'widget_' + w.id;
    el.style.left = pos.x + 'px';
    el.style.top  = pos.y + 'px';

    el.innerHTML = `
        <div class="kali-widget-header" onmousedown="startWidgetDrag(event, '${w.id}')">
            <span class="kali-widget-icon">${icon}</span>
            <span class="kali-widget-title">${escapeHtml(w.title)}</span>
            <button class="kali-widget-close" onclick="closeWidget('${w.id}')" title="Close">✕</button>
        </div>
        <div class="kali-widget-body" id="wbody_${w.id}">
            ${renderWidgetBody(w)}
        </div>`;

    widgetLayer.appendChild(el);

    // Start timer tick if needed
    if (w.type === 'timer') startTimerTick(w);
    // Start live output polling if needed
    if (w.type === 'live_output' && w.data.task_id) startLiveOutputPoll(w);
}

function renderWidgetBody(w) {
    const d = w.data || {};
    switch (w.type) {

        case 'timer': {
            const secs = d.seconds || 300;
            const label = d.label || '';
            const hms = secsToHMS(secs);
            return `<div class="widget-timer">
                <div class="widget-timer-display" id="wtimer_${w.id}">${hms}</div>
                <div class="widget-timer-label">${escapeHtml(label)}</div>
                <div class="widget-timer-controls">
                    <button class="widget-timer-btn" onclick="toggleTimer('${w.id}')">⏸ Pause</button>
                    <button class="widget-timer-btn" onclick="resetTimer('${w.id}')">↺ Reset</button>
                </div>
            </div>`;
        }

        case 'html': {
            const html = d.html || '<p style="padding:20px;color:#888;">No content</p>';
            // Use srcdoc iframe for safe sandboxed rendering
            const escaped = html.replace(/"/g, '&quot;');
            return `<iframe class="widget-html-frame" srcdoc="${escaped}" sandbox="allow-scripts allow-same-origin" style="width:600px;height:620px;"></iframe>`;
        }

        case 'code': {
            const code = escapeHtml(d.code || '');
            const lang = d.lang || 'plaintext';
            const runBtn = d.runnable ? `<button class="widget-code-run" onclick="runWidgetCode('${w.id}')">▶ Run</button>` : '';
            return `<div class="widget-code-body">
                ${runBtn}
                <pre><code class="language-${lang}">${code}</code></pre>
                <div class="widget-code-output" id="wout_${w.id}" style="display:none;"></div>
            </div>`;
        }

        case 'live_output': {
            const cmd = escapeHtml(d.command || d.task_id || 'Running...');
            return `<div class="widget-live-output" id="wlive_${w.id}"><span style="color:#a78bfa;">$ ${cmd}</span>\n<span class="widget-live-cursor"></span></div>`;
        }

        case 'chart': {
            return `<div style="padding:16px;"><canvas id="wchart_${w.id}" width="400" height="220"></canvas></div>`;
        }

        default:
            return `<div style="padding:20px;color:var(--text-muted);font-size:0.8rem;">Unknown widget type: ${escapeHtml(w.type)}</div>`;
    }
}

async function closeWidget(wid) {
    const el = document.getElementById('widget_' + wid);
    if (el) {
        el.style.animation = 'widgetIn 0.15s ease reverse';
        setTimeout(() => el.remove(), 150);
    }
    widgetSeenIds.delete(wid);
    // Clear any timers
    if (window._widgetTimers && window._widgetTimers[wid]) {
        clearInterval(window._widgetTimers[wid]);
        delete window._widgetTimers[wid];
    }
    // Tell server
    try {
        await fetch('widget_canvas.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'close', id: wid})
        });
    } catch(e) {}
    termLog(`🪟 Widget closed: ${wid}`, 'dim');
}

// ── Drag to move ─────────────────────────────────────────────────────────────
function startWidgetDrag(e, wid) {
    if (e.target.classList.contains('kali-widget-close')) return;
    const el = document.getElementById('widget_' + wid);
    if (!el) return;
    const startX = e.clientX - el.offsetLeft;
    const startY = e.clientY - el.offsetTop;

    function onMove(ev) {
        el.style.left = Math.max(0, ev.clientX - startX) + 'px';
        el.style.top  = Math.max(0, ev.clientY - startY) + 'px';
    }
    function onUp() {
        document.removeEventListener('mousemove', onMove);
        document.removeEventListener('mouseup', onUp);
    }
    document.addEventListener('mousemove', onMove);
    document.addEventListener('mouseup', onUp);
}

// ── Timer logic ───────────────────────────────────────────────────────────────
window._widgetTimers = {};
window._widgetTimerState = {};

function startTimerTick(w) {
    const wid = w.id;
    const d = w.data || {};
    const mode = d.mode || 'countdown';
    window._widgetTimerState[wid] = {
        remaining: d.seconds || 300,
        total: d.seconds || 300,
        running: true,
        mode
    };
    window._widgetTimers[wid] = setInterval(() => tickTimer(wid), 1000);
}

function tickTimer(wid) {
    const state = window._widgetTimerState[wid];
    if (!state || !state.running) return;
    const display = document.getElementById('wtimer_' + wid);
    if (!display) { clearInterval(window._widgetTimers[wid]); return; }

    if (state.mode === 'countdown') {
        state.remaining = Math.max(0, state.remaining - 1);
        display.textContent = secsToHMS(state.remaining);
        if (state.remaining === 0) {
            display.classList.add('done');
            display.textContent = '✓ Done';
            state.running = false;
            clearInterval(window._widgetTimers[wid]);
            // Notify
            if (typeof notifyKali === 'function') notifyKali('⏱️ Timer finished!');
            termLog('⏱️ Timer finished!', 'info');
        }
    } else {
        state.remaining++;
        display.textContent = secsToHMS(state.remaining);
    }
}

function toggleTimer(wid) {
    const state = window._widgetTimerState[wid];
    if (!state) return;
    const btn = document.querySelector(`#widget_${wid} .widget-timer-btn`);
    if (state.running) {
        state.running = false;
        if (btn) btn.textContent = '▶ Resume';
    } else {
        state.running = true;
        if (btn) btn.textContent = '⏸ Pause';
    }
}

function resetTimer(wid) {
    const state = window._widgetTimerState[wid];
    if (!state) return;
    state.remaining = state.total;
    state.running = true;
    const display = document.getElementById('wtimer_' + wid);
    if (display) { display.textContent = secsToHMS(state.remaining); display.classList.remove('done'); }
    const btn = document.querySelector(`#widget_${wid} .widget-timer-btn`);
    if (btn) btn.textContent = '⏸ Pause';
}

function secsToHMS(s) {
    const h = Math.floor(s / 3600);
    const m = Math.floor((s % 3600) / 60);
    const sec = s % 60;
    if (h > 0) return `${h}:${String(m).padStart(2,'0')}:${String(sec).padStart(2,'0')}`;
    return `${String(m).padStart(2,'0')}:${String(sec).padStart(2,'0')}`;
}

// ── Live output polling ───────────────────────────────────────────────────────
window._liveOutputPollers = {};

function startLiveOutputPoll(w) {
    const wid = w.id;
    window._liveOutputPollers[wid] = setInterval(() => refreshLiveOutput(w), 2000);
}

async function refreshLiveOutput(w) {
    const wid = w.id;
    const el = document.getElementById('wlive_' + wid);
    if (!el) { clearInterval(window._liveOutputPollers[wid]); return; }
    try {
        const resp = await fetch('widget_canvas.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'poll_output', task_id: w.data.task_id})
        });
        const data = await resp.json();
        if (!data.success) return;
        const cmd = escapeHtml(w.data.command || w.data.task_id || '');
        const cursor = data.done ? '' : '<span class="widget-live-cursor"></span>';
        el.innerHTML = `<span style="color:#a78bfa;">$ ${cmd}</span>\n${escapeHtml(data.output)}${cursor}`;
        el.scrollTop = el.scrollHeight;
        if (data.done) {
            clearInterval(window._liveOutputPollers[wid]);
            termLog(`📡 Live output done: ${w.title}`, 'info');
        }
    } catch(e) {}
}

// ── Code runner ───────────────────────────────────────────────────────────────
async function runWidgetCode(wid) {
    const codeEl = document.querySelector(`#widget_${wid} code`);
    const outEl = document.getElementById('wout_' + wid);
    if (!codeEl || !outEl) return;
    const code = codeEl.textContent;
    outEl.style.display = 'block';
    outEl.textContent = '⏳ Running...';
    try {
        const resp = await fetch('chat2.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'preexec_run', command: `python3 -c ${JSON.stringify(code)}`})
        });
        const data = await resp.json();
        outEl.textContent = data.output || data.error || '(no output)';
    } catch(e) {
        outEl.textContent = 'Error: ' + e.message;
    }
}

// Start widget polling alongside the proactive poller
setInterval(pollWidgets, 15000);
setTimeout(pollWidgets, 3000); // first check after 3s

termLog('🪟 Widget canvas active', 'dim');

// ═══════════════════════════════════════════════════════════════
// 🪟 WIDGET LAUNCHER DROPDOWN
// ═══════════════════════════════════════════════════════════════
(function() {
    const TYPE_ICONS = {timer:'⏱️', html:'🖼️', code:'💻', live_output:'📡', chart:'📊', browser:'🌐'};
    const TYPE_LABELS = {timer:'Timer', html:'HTML', code:'Code', live_output:'Live', chart:'Chart'};
    let allDropWidgets = [];
    let dropOpen = false;

    // Load widget library from widgets.php API
    async function loadDropWidgets() {
        try {
            const r = await fetch('widgets.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'list'})
            });
            const d = await r.json();
            allDropWidgets = d.widgets || [];
            renderDropList(allDropWidgets);
        } catch(e) {
            document.getElementById('widgetDropList').innerHTML =
                '<div style="color:#ef4444;font-size:0.75rem;padding:10px;">Failed to load widgets</div>';
        }
    }

    function renderDropList(items) {
        const list = document.getElementById('widgetDropList');
        if (!list) return;

        // Built-in browser widget always first
        const builtinHtml = `
            <div class="widget-drop-item widget-drop-builtin" onclick="toggleWidgetDropdown();browserWidgetNotify&&browserWidgetNotify('')||document.getElementById('browserWidget')&&(document.getElementById('browserWidget').style.display='flex')">
                <div class="widget-drop-icon">🌐</div>
                <div class="widget-drop-info">
                    <div class="widget-drop-title">Browser View</div>
                    <div class="widget-drop-meta">Built-in · Screenshot + VNC</div>
                </div>
                <button class="widget-drop-launch" onclick="event.stopPropagation();toggleWidgetDropdown();document.getElementById('browserWidget').style.display='flex';">▶</button>
            </div>`;

        if (!items.length) {
            list.innerHTML = builtinHtml + '<div style="color:var(--text-muted);font-size:0.75rem;padding:10px 12px;">No saved widgets yet</div>';
            return;
        }

        list.innerHTML = builtinHtml + items.map(w => {
            const icon  = TYPE_ICONS[w.type] || '🪟';
            const label = TYPE_LABELS[w.type] || w.type;
            const count = w.launch_count > 0 ? ` · ▶${w.launch_count}` : '';
            return `<div class="widget-drop-item" onclick="launchDropWidget('${w.id}')">
                <div class="widget-drop-icon">${icon}</div>
                <div class="widget-drop-info">
                    <div class="widget-drop-title">${escapeHtml(w.title)}</div>
                    <div class="widget-drop-meta">${label} · ${escapeHtml(w.category || 'General')}${count}</div>
                </div>
                <button class="widget-drop-launch" onclick="event.stopPropagation();launchDropWidget('${w.id}')">▶</button>
            </div>`;
        }).join('');
    }

    window.filterWidgetDrop = function(q) {
        if (!q.trim()) { renderDropList(allDropWidgets); return; }
        const lq = q.toLowerCase();
        renderDropList(allDropWidgets.filter(w =>
            (w.title||'').toLowerCase().includes(lq) ||
            (w.category||'').toLowerCase().includes(lq) ||
            (w.type||'').toLowerCase().includes(lq)
        ));
    };

    window.toggleWidgetDropdown = function() {
        const dd = document.getElementById('widgetDropdown');
        if (!dd) return;
        dropOpen = !dropOpen;
        dd.classList.toggle('open', dropOpen);
        if (dropOpen) {
            loadDropWidgets();
            // Close on outside click
            setTimeout(() => {
                document.addEventListener('click', closeOnOutside, {once: true});
            }, 10);
        }
    };

    function closeOnOutside(e) {
        const launcher = document.getElementById('widgetLauncher');
        if (launcher && !launcher.contains(e.target)) {
            dropOpen = false;
            document.getElementById('widgetDropdown')?.classList.remove('open');
        }
    }

    window.launchDropWidget = async function(id) {
        toggleWidgetDropdown(); // close dropdown
        termLog('🪟 Launching widget: ' + id, 'info');
        try {
            const r = await fetch('widgets.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'launch', id})
            });
            const d = await r.json();
            if (d.success) {
                termLog('✅ Widget launched: ' + (d.widget_id || id), 'info');
                updateWidgetActiveCount();
            } else {
                termLog('⚠️ Launch failed: ' + (d.output || 'unknown'), 'err');
            }
        } catch(e) {
            termLog('❌ Widget launch error: ' + e.message, 'err');
        }
    };

    // ── Active widget count badge on the Widgets button ──────────────────
    // Only shows badge when a tool is actively running (not just when panels are open)
    async function updateWidgetActiveCount() {
        const badge = document.getElementById('widgetActiveCount');
        if (!badge) return;
        try {
            let runningCount = 0;

            // Check all 5 @tools
            for (const tool of ['osint', 'trading', 'shopping', 'news', 'pentest']) {
                try {
                    const r = await fetch(`https://localhost:8443/api/at_tool_status.php?tool=${tool}&action=status&t=${Date.now()}`);
                    const d = await r.json();
                    if (d.ok && d.status && d.status.running) runningCount++;
                } catch(e) {}
            }

            // Check swarm
            try {
                const r = await fetch('https://localhost:8443/api/swarm_status.php?action=status&t=' + Date.now());
                const d = await r.json();
                if (d.ok && d.status && d.status.running) runningCount++;
            } catch(e) {}

            if (runningCount > 0) {
                badge.textContent = runningCount;
                badge.style.display = '';
            } else {
                badge.style.display = 'none';
            }
        } catch(e) { badge.style.display = 'none'; }
    }

    // Poll active count every 10s
    updateWidgetActiveCount();
    setInterval(updateWidgetActiveCount, 10000);

    // ── Tool activity indicator — shows which @ tool is running ──────────
    const TOOL_META = {
        osint:    {emoji: '🔍', name: 'OSINT',    color: '#f59e0b'},
        trading:  {emoji: '📈', name: 'Trading',  color: '#22c55e'},
        shopping: {emoji: '🛒', name: 'Shopping', color: '#f97316'},
        news:     {emoji: '📰', name: 'News',     color: '#3b82f6'},
        pentest:  {emoji: '🔓', name: 'Pentest',  color: '#ef4444'},
        social:   {emoji: '💬', name: 'Social',   color: '#a855f7'},
    };

    let lastToolState = {};
    let fadeTimeout = null;
    let lastShownTools = '';

    // ── Task Model Indicator — shows when Vision/Coding/ComfyUI/Whisper is used ──
    const TASK_INDICATOR_STYLES = {
        vision:   {icon: '👁️', label: 'Vision',   bg: 'rgba(167,139,250,0.15)', color: '#a78bfa'},
        coding:   {icon: '💻', label: 'Coding',   bg: 'rgba(16,185,129,0.15)',  color: '#10b981'},
        imagegen: {icon: '🎨', label: 'ComfyUI',  bg: 'rgba(236,72,153,0.15)',  color: '#ec4899'},
        whisper:  {icon: '🎤', label: 'Whisper',  bg: 'rgba(251,191,36,0.15)',  color: '#fbbf24'},
        voice:    {icon: '🔊', label: 'TTS',      bg: 'rgba(56,189,248,0.15)',  color: '#38bdf8'},
    };
    let _taskIndicatorTimer = null;

    window.showTaskIndicator = function(type, detail) {
        const el = document.getElementById('taskModelIndicator');
        if (!el) return;
        const style = TASK_INDICATOR_STYLES[type] || {icon: '🔧', label: type, bg: 'rgba(255,255,255,0.1)', color: '#999'};
        el.style.background = style.bg;
        el.style.color = style.color;
        el.style.border = `1px solid ${style.color}40`;
        el.textContent = `${style.icon} ${style.label}${detail ? ' · ' + detail : ''}`;
        el.style.display = '';
        el.style.opacity = '1';
        // Auto-fade after 8 seconds
        if (_taskIndicatorTimer) clearTimeout(_taskIndicatorTimer);
        _taskIndicatorTimer = setTimeout(() => {
            el.style.opacity = '0';
            setTimeout(() => { el.style.display = 'none'; }, 300);
        }, 8000);
    };

    async function updateToolActivity() {
        const indicator = document.getElementById('toolActivityIndicator');
        if (!indicator) return;
        let running = [];
        let justFinished = [];
        const now = Date.now();

        for (const [tool, meta] of Object.entries(TOOL_META)) {
            try {
                const r = await fetch(`https://localhost:8443/api/at_tool_status.php?tool=${tool}&action=status&t=${now}`);
                const d = await r.json();
                if (d.ok && d.status) {
                    if (d.status.running) {
                        const statusTs = d.status.timestamp ? new Date(d.status.timestamp).getTime() : 0;
                        const stale = (now - statusTs) > 60000;
                        if (!stale) {
                            const done = (d.status.agents || []).filter(a => a.status === 'done').length;
                            const total = d.status.total_agents || d.status.agents?.length || '?';
                            running.push({...meta, done, total, state: 'running'});
                            lastToolState[tool] = {state: 'running', ts: now};
                        } else {
                            lastToolState[tool] = {state: 'idle', ts: now};
                        }
                    } else if (d.status.completed) {
                        // Check if it finished recently (within 10s) — catches fast tools
                        const ts = d.status.timestamp ? new Date(d.status.timestamp).getTime() : 0;
                        const age = now - ts;
                        const wasRunning = lastToolState[tool]?.state === 'running';
                        const isRecent = age < 10000;
                        if (wasRunning || (isRecent && lastToolState[tool]?.state !== 'shown_done')) {
                            const results = d.status.total_results || 0;
                            const dur = d.status.duration ? Math.round(d.status.duration) + 's' : '';
                            justFinished.push({...meta, results, dur, state: 'done'});
                            lastToolState[tool] = {state: 'shown_done', ts: now};

                            // === Auto-post tool results to chat ===
                            const toolDur = d.status.duration ? Math.round(d.status.duration) + 's' : '';
                            const toolQuery = d.status.target || d.status.product || d.status.topic || d.status.symbol || d.status.query || '';
                            const agentsDone = (d.status.agents || []).filter(a => a.status === 'done').length;
                            const agentsTotal = d.status.total_agents || d.status.agents?.length || '?';
                            let toolAgents = '';
                            if (d.status.agents && d.status.agents.length) {
                                toolAgents = d.status.agents
                                    .filter(a => a.status === 'done')
                                    .map(a => `${a.emoji || '•'} ${a.name}: ${a.results || 0} results${a.detail ? ' — ' + a.detail : ''}`)
                                    .join('\n');
                            }
                            const toolMsg = `${meta.emoji} **${meta.name} Complete**\n\n` +
                                `**Query:** ${toolQuery}\n` +
                                `**Agents:** ${agentsDone}/${agentsTotal} · **Results:** ${results} · **Duration:** ${toolDur}\n\n` +
                                `**Agent Breakdown:**\n${toolAgents}\n\n` +
                                `*Results were injected into the conversation. Check the widget for details.*`;
                            if (typeof addMessage === 'function' && wasRunning) {
                                addMessage('assistant', toolMsg, '', null, {});
                                if (typeof saveMsg === 'function') {
                                    saveMsg('assistant', toolMsg, {type: 'tool_result', tool: tool});
                                }
                            }
                        } else if (!isRecent) {
                            lastToolState[tool] = {state: 'idle', ts: now};
                        }
                    } else {
                        lastToolState[tool] = {state: 'idle', ts: now};
                    }
                }
            } catch(e) {}
        }
        // Also check swarm
        try {
            const r = await fetch('https://localhost:8443/api/swarm_status.php?action=status&t=' + now);
            const d = await r.json();
            if (d.ok && d.status) {
                if (d.status.running) {
                    const done = d.status.completed_agents || 0;
                    const total = d.status.total_agents || 6;
                    running.push({emoji: '🐟', name: 'Swarm', color: '#a78bfa', done, total, state: 'running'});
                    lastToolState['swarm'] = {state: 'running', ts: now};
                } else if (d.status.completed) {
                    const wasRunning = lastToolState['swarm']?.state === 'running';
                    const finTs = d.status.finished_at ? new Date(d.status.finished_at).getTime() : 0;
                    const isRecent = (now - finTs) < 10000;
                    if (wasRunning || (isRecent && lastToolState['swarm']?.state !== 'shown_done')) {
                        justFinished.push({emoji: '🐟', name: 'Swarm', color: '#a78bfa', state: 'done', dur: d.status.duration ? Math.round(d.status.duration) + 's' : ''});
                        lastToolState['swarm'] = {state: 'shown_done', ts: now};

                        // === Auto-post swarm results to chat ===
                        const s = d.status;
                        const prob = Math.round((s.final_probability || 0.5) * 100);
                        const dir = s.final_direction || 'uncertain';
                        const dur = s.duration ? Math.round(s.duration) + 's' : '';
                        const domain = s.domain || 'auto';
                        const agentCount = s.total_agents || 6;
                        const failed = s.failed_agents || 0;
                        let agentSummary = '';
                        if (s.agents && s.agents.length) {
                            agentSummary = s.agents
                                .filter(a => a.probability != null)
                                .map(a => `${a.emoji} ${a.name}: ${Math.round(a.probability * 100)}%`)
                                .join('\n');
                        }
                        const resultMsg = `🐟 **Swarm Prediction Complete**\n\n` +
                            `**Question:** ${s.question || '?'}\n` +
                            `**Final Prediction:** ${prob}% ${dir}\n` +
                            `**Domain:** ${domain} · **Agents:** ${agentCount}${failed ? ' (' + failed + ' failed)' : ''} · **Duration:** ${dur}\n\n` +
                            `**Agent Breakdown:**\n${agentSummary}\n\n` +
                            `*Check the Swarm widget for full details.*`;
                        if (typeof addMessage === 'function') {
                            addMessage('assistant', resultMsg, '', null, {});
                            if (typeof saveMsg === 'function') {
                                saveMsg('assistant', resultMsg, {type: 'swarm_result', prediction_id: s.prediction_id || null});
                            }
                        }
                    }
                }
            }
        } catch(e) {}

        if (running.length > 0) {
            if (fadeTimeout) { clearTimeout(fadeTimeout); fadeTimeout = null; }
            const labels = running.map(t => `${t.emoji} ${t.name} ${t.done}/${t.total}`).join('  ');
            indicator.textContent = labels;
            indicator.style.display = '';
            indicator.style.opacity = '1';
            indicator.style.color = running[0].color;
            indicator.style.background = running[0].color + '22';
            indicator.style.animation = 'toolPulse 1.5s infinite';
            lastShownTools = labels;
        } else if (justFinished.length > 0) {
            if (fadeTimeout) clearTimeout(fadeTimeout);
            const labels = justFinished.map(t => `${t.emoji} ${t.name} ✅ ${t.dur || ''}`).join('  ');
            indicator.textContent = labels;
            indicator.style.display = '';
            indicator.style.opacity = '1';
            indicator.style.color = '#22c55e';
            indicator.style.background = 'rgba(34,197,94,0.15)';
            indicator.style.animation = 'none';
            lastShownTools = labels;
            fadeTimeout = setTimeout(() => {
                indicator.style.opacity = '0';
                setTimeout(() => { indicator.style.display = 'none'; indicator.style.opacity = '1'; }, 500);
                fadeTimeout = null;
            }, 4000);
        } else if (!fadeTimeout) {
            indicator.style.display = 'none';
        }
    }

    updateToolActivity();
    setInterval(updateToolActivity, 1500);
})();

// ═══════════════════════════════════════════════════════════════
// 🌐 BROWSER WIDGET — Screenshot viewer + Take Over (VNC) mode
// ═══════════════════════════════════════════════════════════════
(function() {
    const widget      = document.getElementById('browserWidget');
    const bubble      = document.getElementById('browserWidgetBubble');
    const img         = document.getElementById('browserWidgetImg');
    const spinner     = document.getElementById('browserWidgetSpinner');
    const errEl       = document.getElementById('browserWidgetError');
    const titleEl     = document.getElementById('browserWidgetTitle');
    const urlEl       = document.getElementById('browserWidgetUrl');
    const ageEl       = document.getElementById('browserWidgetAge');
    const header      = document.getElementById('browserWidgetHeader');
    const resize      = document.getElementById('browserWidgetResizeHandle');
    const takeoverBar = document.getElementById('browserTakeoverBar');
    const takeoverMode= document.getElementById('browserTakeoverMode');
    const takeoverStatus = document.getElementById('browserTakeoverStatus');
    const vncFrame    = document.getElementById('browserVncFrame');
    const takeoverBtn = document.getElementById('browserWidgetTakeover');

    let currentUrl   = '';
    let lastTs       = 0;
    let homePageUrl  = localStorage.getItem('browserWidgetHome') || 'http://127.0.0.1:4002/';
    let pollTimer    = null;
    let minimized    = false;
    let inTakeover   = false;
    let vncUrl       = '';

    // ── Dragging ──────────────────────────────────────────────
    let dragging = false, dragOX = 0, dragOY = 0;
    header.addEventListener('mousedown', e => {
        if (e.target.tagName === 'BUTTON') return;
        dragging = true;
        dragOX = e.clientX - widget.getBoundingClientRect().left;
        dragOY = e.clientY - widget.getBoundingClientRect().top;
        e.preventDefault();
    });
    document.addEventListener('mousemove', e => {
        if (!dragging) return;
        widget.style.left   = (e.clientX - dragOX) + 'px';
        widget.style.top    = (e.clientY - dragOY) + 'px';
        widget.style.right  = 'auto';
        widget.style.bottom = 'auto';
    });
    document.addEventListener('mouseup', () => { dragging = false; });

    // ── Resizing ──────────────────────────────────────────────
    let resizing = false, resOX = 0, resOY = 0, resW0 = 0, resH0 = 0;
    resize.addEventListener('mousedown', e => {
        resizing = true;
        resOX = e.clientX; resOY = e.clientY;
        resW0 = widget.offsetWidth; resH0 = widget.offsetHeight;
        e.preventDefault(); e.stopPropagation();
    });
    document.addEventListener('mousemove', e => {
        if (!resizing) return;
        const nw = Math.max(260, resW0 + (e.clientX - resOX));
        const nh = Math.max(200, resH0 + (e.clientY - resOY));
        widget.style.width  = nw + 'px';
        widget.style.height = nh + 'px';
    });
    document.addEventListener('mouseup', () => { resizing = false; });

    // ── Show / hide ───────────────────────────────────────────
    function showWidget(url, imgUrl, title) {
        minimized = false;
        bubble.style.display = 'none';
        widget.style.display = 'flex';
        currentUrl = url;
        titleEl.textContent = title || url || 'Browser';
        titleEl.title       = url;
        urlEl.textContent   = url;
        setSpinner(true);
        if (imgUrl) loadImage(imgUrl);
        startPoll();
    }

    function setSpinner(on) {
        spinner.style.display = on ? 'block' : 'none';
        img.style.display     = (!on && !inTakeover) ? 'block' : 'none';
        errEl.style.display   = 'none';
        if (inTakeover) vncFrame.style.display = 'block';
    }

    function showError(msg) {
        spinner.style.display = 'none';
        img.style.display     = 'none';
        errEl.style.display   = 'block';
        errEl.textContent     = '⚠️ ' + msg;
    }

    function loadImage(url) {
        if (inTakeover) return; // don't swap screenshot over VNC
        const tmp = new Image();
        tmp.onload  = () => { img.src = url; setSpinner(false); };
        tmp.onerror = () => showError('Screenshot not available');
        tmp.src = url;
    }

    function updateAge(ts) {
        if (!ts) { ageEl.textContent = ''; return; }
        const sec = Math.round(Date.now()/1000 - ts);
        ageEl.textContent = sec < 5 ? 'just now' : sec < 60 ? sec + 's ago' : Math.round(sec/60) + 'm ago';
    }

    // ── Poll for new screenshots ──────────────────────────────
    const bwCountdownEl = document.querySelector('#bwPollCountdown');
    let bwCountdownVal = 3;
    let bwCountdownTimer = null;

    function bwStartCountdown() {
        if (bwCountdownTimer) clearInterval(bwCountdownTimer);
        if (!document.getElementById('bwAutoRefresh')?.checked) {
            if (bwCountdownEl) bwCountdownEl.textContent = '⏸';
            return;
        }
        bwCountdownVal = 3;
        if (bwCountdownEl) bwCountdownEl.textContent = '⏱ 3s';
        bwCountdownTimer = setInterval(() => {
            bwCountdownVal--;
            if (bwCountdownEl) bwCountdownEl.textContent = bwCountdownVal > 0 ? '⏱ ' + bwCountdownVal + 's' : '↻';
            if (bwCountdownVal <= 0) clearInterval(bwCountdownTimer);
        }, 1000);
    }

    function startPoll() {
        if (pollTimer) clearInterval(pollTimer);
        pollTimer = setInterval(() => { checkLatest(); bwStartCountdown(); }, 3000);
        bwStartCountdown();
    }

    async function checkLatest() {
        if (inTakeover) return;
        if (!document.getElementById('bwAutoRefresh')?.checked) return; // auto-refresh disabled
        try {
            const r = await fetch('browser_shot.php?action=latest&_=' + Date.now());
            const d = await r.json();
            if (!d.success) return;
            updateAge(d.timestamp);
            if (d.timestamp !== lastTs) {
                lastTs = d.timestamp;
                if (d.url && d.url !== currentUrl) {
                    currentUrl = d.url;
                    urlEl.textContent   = d.url;
                    titleEl.textContent = d.title || d.url;
                    titleEl.title       = d.url;
                }
                loadImage(d.img_url);
            }
        } catch(e) {}
    }

    // ── TAKE OVER — show menu ─────────────────────────────────
    window.browserWidgetTakeoverMenu = async function() {
        if (inTakeover) { window.browserWidgetRelease(); return; }

        // Check/start VNC
        spinner.style.display = 'block';
        img.style.display     = 'none';
        spinner.textContent   = '🕹️ Starting VNC...';

        try {
            // Try to start VNC
            const r = await fetch('browser_vnc.php?action=start', {method:'POST'});
            const d = await r.json();

            if (!d.success) {
                // Maybe not installed — try install first
                spinner.textContent = '📦 Installing x11vnc + noVNC...';
                const ir = await fetch('browser_vnc.php?action=install', {method:'POST'});
                const id = await ir.json();
                if (!id.x11vnc) {
                    showError('VNC install failed. Run: sudo apt install x11vnc novnc');
                    return;
                }
                // Retry start
                const r2 = await fetch('browser_vnc.php?action=start', {method:'POST'});
                const d2 = await r2.json();
                if (!d2.success) { showError(d2.error || 'VNC start failed'); return; }
                vncUrl = d2.novnc_url;
            } else {
                vncUrl = d.novnc_url;
            }
        } catch(e) { showError('VNC error: ' + e.message); return; }

        spinner.style.display = 'none';

        // Show choice dialog using SweetAlert
        const result = await Swal.fire({
            title: '🕹️ Take Over',
            html: `<p style="color:#ccc;font-size:0.85rem;margin-bottom:16px;">Choose how you want to control the desktop:</p>
                   <div style="display:flex;flex-direction:column;gap:10px;">
                     <button id="swal_embedded" style="padding:12px;background:rgba(139,92,246,0.15);border:1px solid rgba(139,92,246,0.4);border-radius:8px;color:#a78bfa;cursor:pointer;font-size:0.85rem;">
                       🖼️ <strong>Embedded</strong> — Live desktop inside this widget
                     </button>
                     <button id="swal_newtab" style="padding:12px;background:var(--accent-dim);border:1px solid var(--accent-glow);border-radius:8px;color:var(--accent);cursor:pointer;font-size:0.85rem;">
                       ↗ <strong>New Tab</strong> — Full screen in a separate tab
                     </button>
                   </div>`,
            showConfirmButton: false,
            showCancelButton: true,
            cancelButtonText: 'Cancel',
            background: '#1a1f2e',
            color: '#e5e7eb',
            didOpen: () => {
                document.getElementById('swal_embedded').onclick = () => Swal.close('embedded');
                document.getElementById('swal_newtab').onclick   = () => Swal.close('newtab');
            }
        });

        if (result.dismiss) return;

        const mode = result.value || (document.activeElement?.id === 'swal_newtab' ? 'newtab' : 'embedded');

        // Determine mode from which button was clicked
        // We use a workaround since SweetAlert doesn't return custom values easily
        // Check which button triggered close via a flag
        const chosenMode = window._vncModeChosen || 'embedded';
        delete window._vncModeChosen;

        enterTakeover(vncUrl, chosenMode === 'newtab' ? 'newtab' : 'embedded');
    };

    // Simpler approach — two separate public functions called by the buttons
    window._vncModeChosen = null;

    function enterTakeover(url, mode) {
        inTakeover = true;
        vncUrl = url;

        // Update UI
        takeoverBtn.textContent = '🔓 Release';
        takeoverBtn.style.background = 'var(--green-dim)';
        takeoverBtn.style.borderColor = 'var(--accent-glow)';
        takeoverBtn.style.color = 'var(--accent)';
        takeoverBar.style.display = 'flex';
        takeoverStatus.style.display = 'inline';

        if (mode === 'newtab') {
            // Open noVNC in new tab
            window.open(url, '_blank');
            takeoverMode.textContent = 'New tab opened — switch to it to control the desktop';
            img.style.display = 'block'; // keep screenshot visible in widget
            termLog('🕹️ Takeover: noVNC opened in new tab', 'info');
        } else {
            // Embedded iframe
            img.style.display    = 'none';
            spinner.style.display = 'none';
            vncFrame.src         = url;
            vncFrame.style.display = 'block';
            // Expand widget for better usability
            widget.style.width  = Math.max(widget.offsetWidth, 700) + 'px';
            widget.style.height = Math.max(widget.offsetHeight, 500) + 'px';
            takeoverMode.textContent = 'Embedded — full mouse + keyboard control';
            termLog('🕹️ Takeover: noVNC embedded in widget', 'info');
        }
    }

    window.browserWidgetRelease = async function() {
        inTakeover = false;
        vncFrame.src = '';
        vncFrame.style.display = 'none';
        takeoverBar.style.display = 'none';
        takeoverStatus.style.display = 'none';
        takeoverBtn.textContent = '🕹️ Take Over';
        takeoverBtn.style.background = 'rgba(239,68,68,0.15)';
        takeoverBtn.style.borderColor = 'rgba(239,68,68,0.4)';
        takeoverBtn.style.color = '#f87171';

        // Stop VNC server
        try { await fetch('browser_vnc.php?action=stop', {method:'POST'}); } catch(e) {}

        // Resume screenshot mode
        setSpinner(true);
        spinner.textContent = '📸 Taking screenshot...';
        if (currentUrl) {
            const fd = new FormData();
            fd.append('url', currentUrl);
            try {
                const r = await fetch('browser_shot.php?action=take', {method:'POST', body: fd});
                const d = await r.json();
                if (d.success) { loadImage(d.img_url); lastTs = Date.now()/1000; }
            } catch(e) {}
        }
        termLog('✅ Released — Kali has control back', 'info');

        // Notify Kali she can continue
        if (typeof msgInput !== 'undefined') {
            const note = document.createElement('div');
            note.style.cssText = 'background:var(--accent-dim);border:1px solid var(--accent-glow);border-radius:8px;padding:8px 14px;font-size:0.8rem;color:var(--accent);margin:6px 0;';
            note.textContent = '✅ You released control — Kali can continue browsing.';
            msgContainer.appendChild(note);
            smartScroll();
        }
    };

    // ── Public controls ───────────────────────────────────────
    window.browserWidgetClose = function() {
        if (inTakeover) window.browserWidgetRelease();
        widget.style.display = 'none';
        bubble.style.display = 'none';
        minimized = false;
        if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
        // Kill the headless browser session to free CPU/RAM
        fetch('chat2.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'toolcall_run_one', command: 'XDG_RUNTIME_DIR=/run/user/1000 agent-browser close'})
        }).catch(() => {});
    };

    window.browserWidgetMinimize = function() {
        minimized = true;
        widget.style.display = 'none';
        bubble.style.display = 'block';
        try {
            document.getElementById('browserBubbleLabel').textContent =
                (inTakeover ? '🕹️ ' : '') + (currentUrl ? new URL(currentUrl).hostname : 'Browser');
        } catch(e) {}
    };

    window.browserWidgetRestore = function() {
        minimized = false;
        bubble.style.display = 'none';
        widget.style.display = 'flex';
        if (!inTakeover) startPoll();
    };

    window.browserWidgetRefresh = async function() {
        if (inTakeover) return; // don't screenshot during takeover
        if (!currentUrl) return;
        setSpinner(true);
        spinner.textContent = '📸 Taking screenshot...';
        try {
            const fd = new FormData();
            fd.append('url', currentUrl);
            const r = await fetch('browser_shot.php?action=take', {method:'POST', body: fd});
            const d = await r.json();
            if (d.success) { loadImage(d.img_url); lastTs = Date.now()/1000; }
            else showError(d.error || 'Refresh failed');
        } catch(e) { showError(e.message); }
    };

    window.browserWidgetOpenTab = function() {
        if (currentUrl) window.open(currentUrl, '_blank');
    };

    window.browserWidgetCopyUrl = function() {
        if (!currentUrl) return;
        navigator.clipboard.writeText(currentUrl).then(() => {
            // Flash the copy button to confirm
            const btn = document.getElementById('browserWidgetCopyUrl');
            if (btn) {
                const orig = btn.textContent;
                btn.textContent = '✅';
                btn.style.background = 'var(--accent-glow)';
                setTimeout(() => { btn.textContent = orig; btn.style.background = ''; }, 1200);
            }
            // Also flash the URL in footer
            const urlSpan = document.getElementById('browserWidgetUrl');
            if (urlSpan) {
                const origColor = urlSpan.style.color;
                urlSpan.style.color = 'var(--accent)';
                setTimeout(() => { urlSpan.style.color = origColor; }, 1200);
            }
        }).catch(() => {
            // Fallback for non-HTTPS contexts
            const ta = document.createElement('textarea');
            ta.value = currentUrl;
            ta.style.cssText = 'position:fixed;left:-9999px;';
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            document.body.removeChild(ta);
            const btn = document.getElementById('browserWidgetCopyUrl');
            if (btn) { btn.textContent = '✅'; setTimeout(() => { btn.textContent = '📋'; }, 1200); }
        });
    };

    // ── Home page ─────────────────────────────────────────────
    window.browserWidgetGoHome = async function() {
        if (!homePageUrl) { browserWidgetSetHome(); return; }
        termLog('🏠 Browser widget: navigating to home — ' + homePageUrl, 'info');
        currentUrl = homePageUrl;
        urlEl.textContent = homePageUrl;
        titleEl.textContent = homePageUrl;
        bwRun('agent-browser open ' + JSON.stringify(homePageUrl) + ' --stealth', 'Home');
    };

    window.browserWidgetSetHome = async function() {
        // Temporarily lower widget z-index so Swal appears on top
        const origZ = widget.style.zIndex;
        widget.style.zIndex = '1';
        const result = await Swal.fire({
            title: '🏠 Set Home Page',
            html: `<p style="color:#aaa;font-size:0.82rem;margin-bottom:12px;">This URL will load when you click the 🏠 button.</p>`,
            input: 'url',
            inputValue: homePageUrl || currentUrl || '',
            inputPlaceholder: 'https://www.google.com',
            showCancelButton: true,
            confirmButtonText: 'Set Home',
            confirmButtonColor: '#a78bfa',
            background: '#1a1f2e',
            color: '#e5e7eb',
            inputValidator: (v) => {
                if (!v) return 'Enter a URL';
                if (!/^https?:\/\//i.test(v)) return 'URL must start with http:// or https://';
            }
        });
        widget.style.zIndex = origZ || '9999';
        if (result.isConfirmed && result.value) {
            homePageUrl = result.value;
            localStorage.setItem('browserWidgetHome', homePageUrl);
            const btn = document.getElementById('browserWidgetHome');
            if (btn) {
                btn.style.background = 'var(--accent-glow)';
                setTimeout(() => { btn.style.background = ''; }, 1200);
            }
            // Toast also needs widget lowered briefly
            widget.style.zIndex = '1';
            Swal.fire({
                toast: true, position: 'top-end', icon: 'success',
                title: 'Home page set!',
                text: homePageUrl,
                showConfirmButton: false, timer: 2000,
                background: '#1a1f2e', color: '#e5e7eb'
            });
            setTimeout(() => { widget.style.zIndex = origZ || '9999'; }, 2200);
        }
    };

    // ── Auto-detect agent-browser commands ────────────────────
    window.browserWidgetNotify = async function(url) {
        if (!url) return;
        termLog('🌐 Browser widget: ' + url, 'info');
        showWidget(url, '', '');
        // Kali already navigated — just wait briefly for render then screenshot
        await new Promise(r => setTimeout(r, 1500));
        try {
            const r = await fetch('browser_shot.php?action=take');
            const d = await r.json();
            if (d.success) {
                loadImage(d.img_url);
                lastTs = Date.now()/1000;
                if (d.url) { currentUrl = d.url; urlEl.textContent = d.url; }
                titleEl.textContent = d.title || d.url || url;
            }
        } catch(e) { showError(e.message); }
    };

    // ── CMD hook ──────────────────────────────────────────────
    const abUrlPattern = /agent-browser\s+(?:open|goto|navigate)\s+"?(https?:\/\/[^\s"]+)"?/i;
    window.onCmdExecuted = window.onCmdExecuted || function(cmd, output) {};
    const _prevOnCmd = window.onCmdExecuted;
    window.onCmdExecuted = function(cmd, output) {
        _prevOnCmd(cmd, output);
        const m = cmd.match(abUrlPattern);
        if (m) window.browserWidgetNotify(m[1]);

        // 🎨 ComfyUI image generation detection — when Kali runs kali_image_generator.py via [CMD]
        if (cmd.includes('kali_image_generator') && output.includes('"success": true')) {
            const seedMatch = output.match(/"seed":\s*(\d+)/);
            const timeMatch = output.match(/"generation_time":\s*([\d.]+)/);
            const sizeMatch = output.match(/"width":\s*(\d+).*?"height":\s*(\d+)/s);
            const detail = [
                sizeMatch ? `${sizeMatch[1]}×${sizeMatch[2]}` : '',
                seedMatch ? `seed:${seedMatch[1]}` : '',
                timeMatch ? `${timeMatch[1]}s` : ''
            ].filter(Boolean).join(' · ');
            if (typeof showTaskIndicator === 'function') showTaskIndicator('imagegen', detail);
        }

        // 🎤 Whisper detection — when Kali runs whisper via [CMD]
        if ((cmd.includes('whisper') || cmd.includes('transcribe')) && output.length > 100 && !output.includes('error')) {
            if (typeof showTaskIndicator === 'function') showTaskIndicator('whisper', 'transcription');
        }

        // 🔊 Audio file generation detection — espeak, piper, tts, ffmpeg producing audio
        if (/\.(wav|mp3|ogg|flac|m4a)\b/.test(output) && (cmd.includes('espeak') || cmd.includes('piper') || cmd.includes('tts') || cmd.includes('ffmpeg') || cmd.includes('say ') || cmd.includes('output_file'))) {
            if (typeof showTaskIndicator === 'function') showTaskIndicator('voice', 'audio generated');
        }
        // Also detect by output containing audio file paths
        if (/\.(wav|mp3|ogg|flac|m4a)\b/.test(cmd) && /output_file|>\s*\//.test(cmd)) {
            if (typeof showTaskIndicator === 'function') showTaskIndicator('voice', 'audio generated');
        }
    };

    // ── Remote controls (scroll / click / fill) ───────────────
    const bwStatus = document.getElementById('bwStatus');

    async function bwRun(cmd, label) {
        // Show loading state
        if (bwStatus) bwStatus.textContent = '⏳ ' + label + '...';
        document.querySelectorAll('.bctrl-btn').forEach(b => b.classList.add('bctrl-busy'));
        const spinner = document.getElementById('browserWidgetSpinner');
        const imgEl = document.getElementById('browserWidgetImg');
        if (spinner) { spinner.textContent = '⏳ ' + label + '...'; spinner.style.display = 'block'; }
        if (imgEl) imgEl.style.opacity = '0.3';

        try {
            const resp = await fetch('browser_shot.php?action=run', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({cmd: cmd})
            });
            const data = await resp.json();
            if (bwStatus) bwStatus.textContent = data.success ? '✅ ' + label : '⚠️ ' + (data.output || 'failed').split('\n')[0].slice(0,60);
            termLog('🌐 ' + label + ': ' + cmd, 'cmd');
            if (data.url) { currentUrl = data.url; urlEl.textContent = data.url; }
            if (data.title || data.url) titleEl.textContent = data.title || data.url;
            if (!inTakeover) window.browserWidgetRefresh();
        } catch(e) {
            if (bwStatus) bwStatus.textContent = '❌ ' + e.message;
        } finally {
            document.querySelectorAll('.bctrl-btn').forEach(b => b.classList.remove('bctrl-busy'));
            if (spinner) spinner.style.display = 'none';
            if (imgEl) imgEl.style.opacity = '1';
        }
    }

    // Toggle expanded controls
    window.bwToggleControls = function() {
        const expanded = document.getElementById('bwControlsExpanded');
        const toggle = document.getElementById('bwToggleExpand');
        if (expanded.classList.contains('open')) {
            expanded.classList.remove('open');
            toggle.textContent = '▼';
            toggle.classList.remove('open');
        } else {
            expanded.classList.add('open');
            toggle.textContent = '▲';
            toggle.classList.add('open');
        }
    };

    // Scroll
    window.bwCmd = function(type, dir) {
        const cmds = {
            'scroll:up':     'agent-browser scroll up',
            'scroll:down':   'agent-browser scroll down',
            'scroll:left':   'agent-browser scroll left',
            'scroll:right':  'agent-browser scroll right',
            'scroll:top':    'agent-browser scroll top',
            'scroll:bottom': 'agent-browser scroll bottom',
        };
        const cmd = cmds[type + ':' + dir];
        if (cmd) bwRun(cmd, 'Scroll ' + dir);
    };

    // Click — supports @ref or x,y pixel coords
    window.bwDoClick = function() {
        const ref = (document.getElementById('bwClickRef')?.value || '').trim();
        if (!ref) { if (bwStatus) bwStatus.textContent = '⚠️ Enter a ref (@e1) or coords (x,y)'; return; }
        let cmd;
        if (ref.startsWith('@')) {
            cmd = 'agent-browser click ' + ref;
        } else if (/^\d+,\d+$/.test(ref)) {
            // pixel coords — use agent-browser mouse click (works in browser viewport)
            const [x, y] = ref.split(',');
            cmd = `agent-browser mouse move ${x} ${y} && agent-browser mouse down && agent-browser mouse up`;
        } else {
            cmd = 'agent-browser click ' + ref;
        }
        bwRun(cmd, 'Click ' + ref);
    };

    // CAPTCHA click — uses xdotool for real OS-level mouse click
    // Works on cross-origin iframes (reCAPTCHA, hCaptcha, etc.) that agent-browser can't reach
    window.bwDoCaptchaClick = function() {
        const ref = (document.getElementById('bwClickRef')?.value || '').trim();
        if (!ref || !/^\d+,\d+$/.test(ref)) {
            if (bwStatus) bwStatus.textContent = '⚠️ Click on the CAPTCHA checkbox in the screenshot first';
            return;
        }
        const [x, y] = ref.split(',');
        // xdotool: find the chromium window, focus it, then click at coords relative to window
        // The browser viewport starts after the window chrome (~88px for title+toolbar+tabs)
        const cmd = `DISPLAY=:0 bash -c 'WID=$(xdotool search --name "Chromium" | head -1); if [ -z "$WID" ]; then WID=$(xdotool search --name "Chrome" | head -1); fi; if [ -n "$WID" ]; then eval $(xdotool getwindowgeometry --shell $WID); xdotool mousemove --window $WID $((${x} + 0)) $((${y} + 88)) && sleep 0.2 && xdotool click --window $WID 1; echo "Clicked at viewport ${x},${y} (screen offset +0,+88)"; else echo "No browser window found"; fi'`;
        bwRun(cmd, 'CAPTCHA Click ' + ref);
    };

    // Click on image — get pixel coords from click position
    window.bwImgClick = function(e) {
        const img = document.getElementById('browserWidgetImg');
        if (!img || img.style.display === 'none') return;
        const scaleX = img.naturalWidth  / img.offsetWidth;
        const scaleY = img.naturalHeight / img.offsetHeight;
        const x = Math.round(e.offsetX * scaleX);
        const y = Math.round(e.offsetY * scaleY);
        const coords = x + ',' + y;
        // Populate BOTH click ref and fill ref with the coords
        const clickRef = document.getElementById('bwClickRef');
        const fillRef  = document.getElementById('bwFillRef');
        if (clickRef) clickRef.value = coords;
        if (fillRef)  fillRef.value  = coords;
        bwShowCrosshair(e.offsetX, e.offsetY, x, y);
        if (bwStatus) bwStatus.textContent = '📍 ' + coords + ' — click 👆 Click or ✏️ Fill';
    };

    // Show a brief crosshair on the image at the clicked position
    function bwShowCrosshair(px, py, vx, vy) {
        const img = document.getElementById('browserWidgetImg');
        const body = document.getElementById('browserWidgetBody');
        if (!img || !body) return;
        let ch = document.getElementById('bwCrosshair');
        if (!ch) {
            ch = document.createElement('div');
            ch.id = 'bwCrosshair';
            ch.style.cssText = 'position:absolute;pointer-events:none;z-index:999;';
            ch.innerHTML = '<div style="position:absolute;background:rgba(255,80,80,0.85);border-radius:50%;width:14px;height:14px;transform:translate(-50%,-50%);box-shadow:0 0 0 2px #fff,0 0 8px rgba(255,80,80,0.8);"></div>' +
                           '<div style="position:absolute;background:rgba(255,80,80,0.7);width:1px;height:40px;transform:translate(-50%,-50%);"></div>' +
                           '<div style="position:absolute;background:rgba(255,80,80,0.7);width:40px;height:1px;transform:translate(-50%,-50%);"></div>';
            body.appendChild(ch);
        }
        // offsetX/Y is relative to the image — add the image's offset within the body
        const imgRect  = img.getBoundingClientRect();
        const bodyRect = body.getBoundingClientRect();
        const left = (imgRect.left - bodyRect.left) + px;
        const top  = (imgRect.top  - bodyRect.top)  + py;
        ch.style.left = left + 'px';
        ch.style.top  = top  + 'px';
        ch.style.display = 'block';
        clearTimeout(ch._hide);
        // Keep crosshair visible until next click — no auto-hide
    }

    // Live coord preview on hover
    window.bwImgHover = function(e) {
        const img = document.getElementById('browserWidgetImg');
        if (!img || img.style.display === 'none') return;
        const scaleX = img.naturalWidth  / img.offsetWidth;
        const scaleY = img.naturalHeight / img.offsetHeight;
        const x = Math.round(e.offsetX * scaleX);
        const y = Math.round(e.offsetY * scaleY);
        if (bwStatus) bwStatus.textContent = '🖱️ ' + x + ',' + y;
    };

    window.bwImgHoverEnd = function() {
        const ref = (document.getElementById('bwClickRef')?.value || '').trim();
        if (bwStatus && !ref) bwStatus.textContent = '';
        else if (bwStatus && ref) bwStatus.textContent = '📍 ' + ref + ' — click 👆 to execute';
    };

    // Back / Forward
    window.bwDoBack    = () => bwRun('agent-browser back',    'Back');
    window.bwDoForward = () => bwRun('agent-browser forward', 'Forward');

    // Fill form field — supports @ref or x,y coords
    window.bwDoFill = function() {
        const ref  = (document.getElementById('bwFillRef')?.value  || '').trim();
        const text = (document.getElementById('bwFillText')?.value || '').trim();
        if (!ref)  { if (bwStatus) bwStatus.textContent = '⚠️ Click a field on the screenshot first'; return; }
        if (!text) { if (bwStatus) bwStatus.textContent = '⚠️ Enter text to fill'; return; }
        let cmd;
        if (/^\d+,\d+$/.test(ref)) {
            // coords — set value directly via JS (single eval, no focus persistence issues)
            const [x, y] = ref.split(',');
            const escaped = text.replace(/\\/g, '\\\\').replace(/"/g, '\\"').replace(/'/g, "\\'");
            cmd = `agent-browser eval "var el=document.elementFromPoint(${x},${y}); if(el){el.focus();el.click();el.value='${escaped}';el.dispatchEvent(new Event('input',{bubbles:true}));el.dispatchEvent(new Event('change',{bubbles:true}));}"`;
        } else {
            cmd = 'agent-browser fill ' + ref + ' ' + JSON.stringify(text);
        }
        bwRun(cmd, 'Fill');
    };

    // Submit / press Enter
    window.bwDoSubmit = async function() {
        const ref = (document.getElementById('bwFillRef')?.value || '').trim();
        if (ref && !(/^\d+,\d+$/.test(ref))) {
            // @ref — focus it first
            await bwRun('agent-browser focus ' + ref, 'Focus ' + ref);
        }
        // coords case: field should already be focused from Fill
        bwRun('agent-browser press Enter', 'Submit');
    };

    // Snapshot — get accessibility tree with refs
    window.bwDoSnapshot = async function() {
        if (bwStatus) bwStatus.textContent = '⏳ Getting snapshot...';
        try {
            const resp = await fetch('chat2.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({action: 'toolcall_run_one', command: 'XDG_RUNTIME_DIR=/run/user/1000 agent-browser snapshot'})
            });
            const data = await resp.json();
            const out = data.result?.output || '(no output)';
            // Show snapshot in terminal
            termLog('🌳 Snapshot:', 'info');
            out.split('\n').slice(0, 40).forEach(l => termLog(l, 'dim'));
            if (bwStatus) bwStatus.textContent = '✅ Snapshot in terminal (' + out.split('\n').length + ' lines)';
        } catch(e) { if (bwStatus) bwStatus.textContent = '❌ ' + e.message; }
    };

    // Go to URL
    window.bwDoGoto = async function() {
        const bw = document.getElementById('browserWidget');
        if (bw) bw.style.zIndex = '1';
        const { value: url } = await Swal.fire({
            title: '🔗 Go to URL',
            input: 'text',
            inputPlaceholder: 'https://example.com',
            inputValue: '',
            showCancelButton: true,
            confirmButtonText: 'Navigate',
            confirmButtonColor: '#7c3aed',
            background: '#1a1f2e',
            color: '#e5e7eb',
            inputValidator: v => !v?.trim() && 'Enter a URL'
        });
        if (bw) bw.style.zIndex = '10000';
        if (!url || !url.trim()) return;
        const cleanUrl = url.trim().startsWith('http') ? url.trim() : 'https://' + url.trim();

        // Show loading
        if (bwStatus) bwStatus.textContent = '⏳ Navigating...';
        const spinner = document.getElementById('browserWidgetSpinner');
        const imgEl = document.getElementById('browserWidgetImg');
        if (spinner) { spinner.textContent = '⏳ Loading ' + cleanUrl + '...'; spinner.style.display = 'block'; }
        if (imgEl) imgEl.style.opacity = '0.3';

        try {
            const resp = await fetch('browser_shot.php?action=goto', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({url: cleanUrl})
            });
            const data = await resp.json();
            if (data.url) { currentUrl = data.url; urlEl.textContent = data.url; }
            titleEl.textContent = data.title || data.url || cleanUrl;
            if (bwStatus) bwStatus.textContent = data.success ? '✅ Loaded' : '⚠️ Load failed';
            window.browserWidgetRefresh();
        } catch(e) {
            if (bwStatus) bwStatus.textContent = '❌ ' + e.message;
        } finally {
            if (spinner) spinner.style.display = 'none';
            if (imgEl) imgEl.style.opacity = '1';
        }
    };

    termLog('🌐 Browser widget ready (🕹️ Take Over + remote controls)', 'dim');
    // Start countdown immediately so it's always ticking
    bwStartCountdown();
    startPoll();
})();

</script>

<?php require_once 'includes/footer.php'; ?>
