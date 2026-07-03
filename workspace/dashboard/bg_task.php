<?php
/**
 * Background Task Runner & Monitor
 * 
 * Starts commands in background, tracks them in kali_task_queue,
 * and delivers results via kali_push when complete.
 *
 * Actions:
 *   start         — Launch a command in background, return task_id immediately
 *   check         — Check status of a specific task
 *   poll          — Lightweight poll for completed tasks (no session load)
 *   stop          — Kill a single running task by task_id
 *   stop_all      — Kill all running tasks
 *   clear_history — Delete all completed/failed task records
 */

date_default_timezone_set('America/Toronto');

$memDb = '/home/kali/.openclaw/workspace/memory_system/kali_memory.db';
$taskDir = '/home/kali/.openclaw/workspace/dashboard/bg_tasks/';

if (!is_dir($taskDir)) {
    mkdir($taskDir, 0755, true);
}

// Ensure tables exist
try {
    $db = new PDO('sqlite:' . $memDb);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec("CREATE TABLE IF NOT EXISTS kali_task_queue (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        task_id TEXT UNIQUE NOT NULL,
        description TEXT NOT NULL,
        status TEXT DEFAULT 'pending',
        progress INTEGER DEFAULT 0,
        source_session TEXT,
        result TEXT,
        note TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        completed_at DATETIME,
        delivered INTEGER DEFAULT 0,
        delivered_at DATETIME,
        delivery_channel TEXT,
        priority TEXT DEFAULT 'normal'
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS kali_proactive_inbox (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        message TEXT NOT NULL,
        source TEXT DEFAULT 'bg_task',
        source_id TEXT,
        target_session TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        read INTEGER DEFAULT 0,
        read_at DATETIME,
        dismissed INTEGER DEFAULT 0
    )");
} catch (Exception $e) {
    // Will try again on request
}

// Handle request
header('Content-Type: application/json');
$input = json_decode(file_get_contents('php://input'), true) ?: [];
$action = $input['action'] ?? ($_GET['action'] ?? '');

// === START: Launch background command ===
if ($action === 'start') {
    $command = trim($input['command'] ?? '');
    $description = trim($input['description'] ?? $command);
    $session_id = $input['session_id'] ?? '';

    if (empty($command)) {
        echo json_encode(['success' => false, 'error' => 'No command']);
        exit;
    }

    $task_id = 'task_' . substr(md5(uniqid(mt_rand(), true)), 0, 12);
    $outFile = $taskDir . $task_id . '.out';
    $pidFile = $taskDir . $task_id . '.pid';
    $statusFile = $taskDir . $task_id . '.status';

    // Handle sudo — password read from secrets.json (services.system.sudo_password)
    $cmdToRun = $command;
    if (preg_match('/^sudo\s/', $cmdToRun)) {
        require_once __DIR__ . '/includes/settings_manager.php';
        $_sudoPw = (string)(sm_dotted_get(sm_load_secrets(), 'system.sudo_password') ?? '');
        if ($_sudoPw === '') {
            echo json_encode(['success' => false, 'error' => 'sudo command rejected: system.sudo_password not configured. Set it in Settings → Services or remove the sudo prefix.']);
            exit;
        }
        $cmdToRun = "echo " . escapeshellarg($_sudoPw) . " | sudo -S " . substr($cmdToRun, 5);
    }

    // Write task to queue
    try {
        $db = new PDO('sqlite:' . $memDb);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $stmt = $db->prepare("INSERT INTO kali_task_queue (task_id, description, status, source_session, priority) VALUES (?, ?, 'in_progress', ?, 'normal')");
        $stmt->execute([$task_id, $description, $session_id]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => 'DB error: ' . $e->getMessage()]);
        exit;
    }

    // Launch in background — write a request file, the watcher daemon picks it up
    $requestFile = $taskDir . $task_id . '.request';
    $requestData = json_encode([
        'task_id' => $task_id,
        'command' => $cmdToRun,
        'description' => $description,
        'session_id' => $session_id,
        'task_dir' => $taskDir,
        'created_at' => date('c'),
    ]);
    file_put_contents($requestFile, $requestData);
    file_put_contents($pidFile, '0'); // placeholder until watcher starts it

    echo json_encode([
        'success' => true,
        'task_id' => $task_id,
        'pid' => 0,
        'description' => $description,
    ]);
    exit;
}

// === POLL: Check for completed background tasks (lightweight) ===
if ($action === 'poll') {
    $results = [];

    // Scan task dir for .status files (means command finished)
    $statusFiles = glob($taskDir . 'task_*.status');
    foreach ($statusFiles as $sf) {
        $task_id = basename($sf, '.status');
        $outFile = $taskDir . $task_id . '.out';
        $pidFile = $taskDir . $task_id . '.pid';

        $exitCode = trim(file_get_contents($sf));
        $output = file_exists($outFile) ? file_get_contents($outFile) : '';

        // Truncate large output
        if (strlen($output) > 20000) {
            $output = substr($output, 0, 20000) . "\n\n[...truncated at 20KB...]";
        }

        // Update task queue
        $success = ($exitCode === '0');
        $status = $success ? 'done' : 'failed';
        $resultText = $success
            ? ($output ?: 'Command completed successfully.')
            : "Exit code $exitCode\n$output";

        try {
            $db = new PDO('sqlite:' . $memDb);
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            // Get task info
            $stmt = $db->prepare("SELECT description, source_session FROM kali_task_queue WHERE task_id = ?");
            $stmt->execute([$task_id]);
            $task = $stmt->fetch(PDO::FETCH_ASSOC);

            // Update task
            $stmt = $db->prepare("UPDATE kali_task_queue SET status = ?, result = ?, completed_at = datetime('now', 'localtime'), delivered = 1, delivered_at = datetime('now', 'localtime') WHERE task_id = ?");
            $stmt->execute([$status, $resultText, $task_id]);

            // Build notification message
            $desc = $task ? $task['description'] : $task_id;
            $shortOutput = strlen($output) > 500 ? substr($output, 0, 500) . '...' : $output;
            $emoji = $success ? '✅' : '⚠️';
            $notifMsg = "{$emoji} Task complete: {$desc}\n\n{$shortOutput}";

            // Write to proactive inbox
            $stmt = $db->prepare("INSERT INTO kali_proactive_inbox (message, source, source_id, target_session) VALUES (?, 'bg_task', ?, ?)");
            $stmt->execute([$notifMsg, $task_id, $task['source_session'] ?? null]);

            // Push to session
            $session_id = $task['source_session'] ?? '';
            $pushScript = '/home/kali/.openclaw/workspace/dashboard/kali_push.sh';
            if (file_exists($pushScript)) {
                $pushCmd = 'bash ' . escapeshellarg($pushScript) . ' ' . escapeshellarg($notifMsg);
                if ($session_id) {
                    $pushCmd .= ' ' . escapeshellarg($session_id);
                }
                shell_exec($pushCmd . ' 2>/dev/null');
            }

            $results[] = [
                'task_id' => $task_id,
                'status' => $status,
                'description' => $desc,
                'output' => $shortOutput,
                'exit_code' => (int)$exitCode,
            ];
        } catch (Exception $e) {
            // Non-fatal
        }

        // Clean up task files
        @unlink($sf);
        @unlink($outFile);
        @unlink($pidFile);
    }

    echo json_encode(['success' => true, 'completed' => $results, 'count' => count($results)]);
    exit;
}

// === CHECK: Get status of a specific task ===
if ($action === 'check') {
    $task_id = $input['task_id'] ?? '';
    if (empty($task_id)) {
        echo json_encode(['success' => false, 'error' => 'No task_id']);
        exit;
    }

    $pidFile = $taskDir . $task_id . '.pid';
    $statusFile = $taskDir . $task_id . '.status';
    $outFile = $taskDir . $task_id . '.out';

    if (file_exists($statusFile)) {
        // Task finished
        $exitCode = trim(file_get_contents($statusFile));
        $output = file_exists($outFile) ? file_get_contents($outFile) : '';
        echo json_encode([
            'success' => true,
            'status' => ($exitCode === '0') ? 'done' : 'failed',
            'exit_code' => (int)$exitCode,
            'output' => substr($output, 0, 20000),
        ]);
    } elseif (file_exists($pidFile)) {
        // Still running — check if PID is alive
        $pid = (int)trim(file_get_contents($pidFile));
        $alive = $pid > 0 && file_exists("/proc/$pid");
        echo json_encode([
            'success' => true,
            'status' => $alive ? 'running' : 'unknown',
            'pid' => $pid,
        ]);
    } else {
        echo json_encode(['success' => true, 'status' => 'not_found']);
    }
    exit;
}

// === STOP: Kill a single running task ===
if ($action === 'stop') {
    $task_id = trim($input['task_id'] ?? '');
    if (empty($task_id)) {
        echo json_encode(['success' => false, 'error' => 'No task_id']);
        exit;
    }

    $pidFile = $taskDir . $task_id . '.pid';
    $requestFile = $taskDir . $task_id . '.request';
    $outFile = $taskDir . $task_id . '.out';
    $statusFile = $taskDir . $task_id . '.status';
    $killed = false;

    // Kill the process if running
    if (file_exists($pidFile)) {
        $pid = (int)trim(file_get_contents($pidFile));
        if ($pid > 0 && file_exists("/proc/$pid")) {
            // Kill process group to catch child processes too
            posix_kill(-$pid, 9) || posix_kill($pid, 9);
            $killed = true;
        }
    }

    // Remove request file if watcher hasn't picked it up yet
    @unlink($requestFile);

    // Clean up task files
    @unlink($pidFile);
    @unlink($outFile);
    @unlink($statusFile);

    // Update DB
    try {
        $db = new PDO('sqlite:' . $memDb);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $stmt = $db->prepare("UPDATE kali_task_queue SET status = 'failed', result = 'Stopped by user', completed_at = datetime('now', 'localtime'), updated_at = datetime('now', 'localtime') WHERE task_id = ? AND status IN ('pending', 'in_progress')");
        $stmt->execute([$task_id]);
    } catch (Exception $e) {}

    echo json_encode(['success' => true, 'task_id' => $task_id, 'killed' => $killed]);
    exit;
}

// === STOP_ALL: Kill all running tasks ===
if ($action === 'stop_all') {
    $stopped = 0;

    // Kill all processes from .pid files
    $pidFiles = glob($taskDir . 'task_*.pid');
    foreach ($pidFiles as $pf) {
        $pid = (int)trim(file_get_contents($pf));
        if ($pid > 0 && file_exists("/proc/$pid")) {
            posix_kill(-$pid, 9) || posix_kill($pid, 9);
            $stopped++;
        }
    }

    // Remove all task files
    foreach (glob($taskDir . 'task_*') as $f) {
        @unlink($f);
    }

    // Update DB — mark all running/pending as stopped
    try {
        $db = new PDO('sqlite:' . $memDb);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec("UPDATE kali_task_queue SET status = 'failed', result = 'Stopped by user (stop all)', completed_at = datetime('now', 'localtime'), updated_at = datetime('now', 'localtime') WHERE status IN ('pending', 'in_progress')");
    } catch (Exception $e) {}

    echo json_encode(['success' => true, 'stopped' => $stopped]);
    exit;
}

// === CLEAR_HISTORY: Delete completed/failed task records ===
if ($action === 'clear_history') {
    $deleted = 0;
    try {
        $db = new PDO('sqlite:' . $memDb);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $stmt = $db->query("SELECT COUNT(*) as c FROM kali_task_queue WHERE status IN ('done', 'failed')");
        $deleted = (int)$stmt->fetch(PDO::FETCH_ASSOC)['c'];
        $db->exec("DELETE FROM kali_task_queue WHERE status IN ('done', 'failed')");
    } catch (Exception $e) {}

    echo json_encode(['success' => true, 'deleted' => $deleted]);
    exit;
}

echo json_encode(['success' => false, 'error' => 'Unknown action. Use: start, poll, check, stop, stop_all, clear_history']);
