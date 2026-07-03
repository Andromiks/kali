<?php
/**
 * api/cmd_exec.php — Standalone command execution endpoint
 *
 * Replaces dependency on chat2.php:toolcall_run_one for chat_window.php.
 * Adds Wave 1.2 runtime guards (LessonEnforcer) before every exec.
 *
 * Behavior:
 *   - Long-running tools (nmap, maigret, etc.) → bg_task watcher (unchanged)
 *   - All other commands → check guards via kali_metacognition.py first
 *   - If guard says 'block' → return blocked result, do NOT exec
 *   - If guard says 'warn' → exec and prepend warning to output
 *   - If guard says 'suggest' → exec and append suggestion to output
 *   - Logs every guard hit to kali_command_guards.times_triggered
 *
 * Wave 1.2 — May 15, 2026
 */

session_start();
header('Content-Type: application/json');

if (empty($_SESSION['user_id']) && empty($_SESSION['authenticated'])) {
    $isLocal = ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1' || ($_SERVER['REMOTE_ADDR'] ?? '') === '::1';
    if (!$isLocal) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'unauthorized']);
        exit;
    }
}

$raw  = file_get_contents('php://input');
$body = json_decode($raw ?: '{}', true) ?: [];
$cmd  = trim($body['command'] ?? '');
$sessionId = trim($body['session_id'] ?? '');  // chat_window passes this for skill grouping
$skipGuard = !empty($body['skip_guard']);  // explicit override; not used by JS, only for daemons

if ($cmd === '' || strlen($cmd) > 50000) {
    echo json_encode(['success' => false, 'error' => 'invalid command']);
    exit;
}

// Sanitize session id (allow only safe chars)
if ($sessionId !== '' && !preg_match('/^[A-Za-z0-9_:.\\-]+$/', $sessionId)) {
    $sessionId = '';
}

// ──────────────────────────────────────────────────────────────────────
// Long-running tools route to bg_task — same logic as chat2 had
// ──────────────────────────────────────────────────────────────────────
$isLongRunning = (bool)preg_match(
    '/\b(nmap|nikto|gobuster|ffuf|wpscan|sqlmap|hydra|enum4linux|subfinder|nuclei|amass|' .
    'recon-ng|dmitry|fierce|dnsrecon|wafw00f|whatweb|maigret|sherlock|spiderfoot|' .
    'theHarvester|holehe|ghunt|phoneinfoga|masscan|dirb|dirbuster|wfuzz|' .
    'apt(?:\s+install|\s+upgrade|\s+dist-upgrade))\b/i',
    $cmd
);

if ($isLongRunning) {
    $taskId = 'cmd_' . substr(md5($cmd . microtime()), 0, 12);
    $bgDir  = __DIR__ . '/../bg_tasks';
    @mkdir($bgDir, 0755, true);
    $cmdToRun = $cmd;
    if (preg_match('/^sudo\s/', $cmdToRun)) {
        require_once __DIR__ . '/../includes/settings_manager.php';
        $_sudoPw = (string)(sm_dotted_get(sm_load_secrets(), 'system.sudo_password') ?? '');
        if ($_sudoPw === '') {
            echo json_encode(['success' => false, 'error' => 'sudo command rejected: system.sudo_password not configured.']);
            exit;
        }
        $cmdToRun = "echo " . escapeshellarg($_sudoPw) . " | sudo -S " . substr($cmdToRun, 5);
    }
    $reqFile = $bgDir . '/' . $taskId . '.request';
    file_put_contents($reqFile, json_encode([
        'task_id'     => $taskId,
        'command'     => $cmdToRun,
        'description' => substr($cmd, 0, 80),
    ]));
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

// ──────────────────────────────────────────────────────────────────────
// Wave 1.2 — Runtime guard check
// ──────────────────────────────────────────────────────────────────────
$guardWarnings = [];
$guardSuggestions = [];
$guardBlocked = false;
$guardBlockReason = '';

if (!$skipGuard) {
    $guardScript = '/home/kali/.openclaw/workspace/kali_metacognition.py';
    if (is_file($guardScript)) {
        // Use --check ... --json for structured output
        $checkCmd = sprintf(
            'timeout 6 python3 %s --check %s --json 2>/dev/null',
            escapeshellarg($guardScript),
            escapeshellarg($cmd)
        );
        $checkOut = @shell_exec($checkCmd) ?? '';
        $checkOut = trim($checkOut);
        if ($checkOut !== '') {
            $checkData = json_decode($checkOut, true);
            if (is_array($checkData)) {
                if (empty($checkData['safe']) && !empty($checkData['blocks'])) {
                    $guardBlocked = true;
                    $guardBlockReason = trim(implode("\n", $checkData['blocks']));
                }
                if (!empty($checkData['warnings']) && is_array($checkData['warnings'])) {
                    $guardWarnings = array_map('trim', $checkData['warnings']);
                }
                if (!empty($checkData['suggestions']) && is_array($checkData['suggestions'])) {
                    $guardSuggestions = array_map('trim', $checkData['suggestions']);
                }
            }
        }
    }
}

if ($guardBlocked) {
    // Guard prevented execution. Return as a "result" so Kali sees the block
    // in the SAME format she gets normal exec results — she can read and revise.
    echo json_encode(['success' => true, 'result' => [
        'command'   => $cmd,
        'output'    => "🛡️ GUARD BLOCKED THIS COMMAND\n" . $guardBlockReason .
                       "\n\nKali should revise the command and try again, or explain to Master why this was blocked.",
        'exec_time' => 0,
        'exit_code' => 1,
        'status'    => 'blocked',
        'guard_blocked' => true,
        'guard_reason'  => $guardBlockReason,
    ]]);
    // Best-effort: increment a "prevented" counter on matched guards
    @shell_exec('python3 -c ' . escapeshellarg("
import sqlite3
conn = sqlite3.connect('/home/kali/.openclaw/workspace/memory_system/kali_memory.db', timeout=5)
conn.execute('UPDATE kali_command_guards SET times_prevented = times_prevented + 1 WHERE active = 1 AND guard_action = \"block\"')
conn.commit(); conn.close()
"));
    exit;
}

// ──────────────────────────────────────────────────────────────────────
// Execute the command
// ──────────────────────────────────────────────────────────────────────
$cmdToRun = $cmd;
if (preg_match('/^sudo\s/', $cmdToRun)) {
    require_once __DIR__ . '/../includes/settings_manager.php';
    $_sudoPw = (string)(sm_dotted_get(sm_load_secrets(), 'system.sudo_password') ?? '');
    if ($_sudoPw === '') {
        echo json_encode(['success' => false, 'error' => 'sudo command rejected: system.sudo_password not configured.']);
        exit;
    }
    $cmdToRun = "echo " . escapeshellarg($_sudoPw) . " | sudo -S " . substr($cmdToRun, 5);
}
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

$timeout = 90;
if (preg_match('/agent-browser|maigret|sherlock|spiderfoot|theHarvester|holehe|ghunt|phoneinfoga|nmap|nikto|gobuster|ffuf|wpscan|sqlmap|hydra|enum4linux|subfinder|nuclei|amass|recon-ng|maltego|dmitry|fierce|dnsrecon|wafw00f|whatweb/i', $cmd)) {
    $timeout = 300;
}

$rawOutput = shell_exec("timeout {$timeout} bash " . escapeshellarg($tmpScript) . " </dev/null 2>&1") ?? '';
@unlink($tmpScript);

$exitCode = -1;
if (preg_match('/__EXIT_CODE__=(\d+)/', $rawOutput, $ecm)) {
    $exitCode = (int)$ecm[1];
    $rawOutput = preg_replace('/\n?__EXIT_CODE__=\d+\s*$/', '', $rawOutput);
}

$output = preg_replace('/\[sudo\] password for \w+:\s*/', '', $rawOutput);
$execTime = round(microtime(true) - $execStart, 1);

// Prepend guard warnings, append guard suggestions to the output Kali sees
if (!empty($guardWarnings)) {
    $output = "🛡️ GUARD WARNING(S):\n  - " . implode("\n  - ", $guardWarnings) .
              "\n\n--- COMMAND OUTPUT BELOW ---\n" . $output;
}
if (!empty($guardSuggestions)) {
    $output = $output . "\n\n--- GUARD SUGGESTIONS ---\n  - " . implode("\n  - ", $guardSuggestions);
}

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
} elseif ($exitCode === -1) {
    $status = 'unknown';
}

echo json_encode(['success' => true, 'result' => [
    'command'        => $cmd,
    'output'         => $output,
    'exec_time'      => $execTime,
    'exit_code'      => $exitCode,
    'status'         => $status,
    'write_verified' => $writeVerified,
    'guard_warnings' => $guardWarnings,
    'guard_suggestions' => $guardSuggestions,
]]);

// ──────────────────────────────────────────────────────────────────────
// Wave 1.3 — Log to kali_task_retrospective with session_id
// This is what enables the skill creator to group commands by session.
// Fire-and-forget background process. Never blocks the response.
// ──────────────────────────────────────────────────────────────────────
$workspace = '/home/kali/.openclaw/workspace';
$retroScript = $workspace . '/kali_task_retrospective.py';
$errorScript = $workspace . '/kali_error_memory.py';
$logHelper   = __DIR__ . '/../kali_log_helper.py';

if (is_file($retroScript) && is_file($logHelper)) {
    // Retrospective logging — write a tmp JSON file the helper picks up
    $tmpRetro = tempnam('/tmp', 'kali_retro_');
    if ($tmpRetro) {
        file_put_contents($tmpRetro, json_encode([
            'cmd'        => $cmd,
            'exit_code'  => $exitCode,
            'duration'   => number_format($execTime, 1, '.', ''),
            'output'     => substr($output, 0, 2000),
            'error'      => $exitCode !== 0 ? substr($output, 0, 1000) : null,
            'session_id' => $sessionId !== '' ? ('chat_window:' . $sessionId) : null,
            'channel'    => 'chat_window',
        ]));
        @shell_exec(sprintf(
            'python3 %s --mode retro --file %s </dev/null >/dev/null 2>&1 &',
            escapeshellarg($logHelper),
            escapeshellarg($tmpRetro)
        ));
    }

    // Error logging
    if ($exitCode !== 0 && is_file($errorScript)) {
        $tmpErr = tempnam('/tmp', 'kali_errlog_');
        if ($tmpErr) {
            file_put_contents($tmpErr, json_encode([
                'output' => substr($output, 0, 1000),
                'command' => $cmd,
            ]));
            @shell_exec(sprintf(
                'python3 %s --mode error --file %s </dev/null >/dev/null 2>&1 &',
                escapeshellarg($logHelper),
                escapeshellarg($tmpErr)
            ));
        }
    }

    // Auto-pair fix if previous failed and this succeeded
    if ($exitCode === 0 && is_file($errorScript)) {
        $tmpFix = tempnam('/tmp', 'kali_fix_');
        if ($tmpFix) {
            file_put_contents($tmpFix, $cmd);
            @shell_exec(sprintf(
                'python3 %s --mode fixpair --file %s </dev/null >/dev/null 2>&1 &',
                escapeshellarg($logHelper),
                escapeshellarg($tmpFix)
            ));
        }
    }
}
