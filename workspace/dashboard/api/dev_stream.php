<?php
/**
 * KALI DEV STREAM — Server-Sent Events endpoint
 * Streams Kali's tool actions to the dashboard in real-time.
 * 
 * Two modes:
 *   GET ?mode=stream  — SSE live stream (keeps connection open)
 *   GET ?mode=poll&after=<id>  — JSON poll for new actions since <id>
 *   GET ?mode=history&limit=50  — Last N actions from DB
 *   GET ?mode=file&path=<path>  — Read a file's content for the code viewer
 */
require_once __DIR__ . '/../config.php';
requireLogin();
require_once __DIR__ . '/../includes/db.php';

$mode = $_GET['mode'] ?? 'poll';

// === SSE Live Stream ===
if ($mode === 'stream') {
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    header('Connection: keep-alive');
    header('X-Accel-Buffering: no');

    $streamFile = WORKSPACE_PATH . '/kali_action_stream.jsonl';
    $lastSize = file_exists($streamFile) ? filesize($streamFile) : 0;
    $lastCheck = time();

    // Send initial heartbeat
    echo "data: " . json_encode(['type' => 'heartbeat', 'timestamp' => date('c')]) . "\n\n";
    ob_flush(); flush();

    $maxRuntime = 120; // 2 minutes max, then client reconnects
    $start = time();

    while ((time() - $start) < $maxRuntime) {
        if (!file_exists($streamFile)) {
            sleep(1);
            continue;
        }

        $currentSize = filesize($streamFile);
        clearstatcache(true, $streamFile);

        if ($currentSize > $lastSize) {
            // New data — read only the new bytes
            $fp = fopen($streamFile, 'r');
            fseek($fp, $lastSize);
            $newData = fread($fp, $currentSize - $lastSize);
            fclose($fp);
            $lastSize = $currentSize;

            $lines = explode("\n", trim($newData));
            foreach ($lines as $line) {
                $line = trim($line);
                if (empty($line)) continue;
                $action = json_decode($line, true);
                if ($action) {
                    echo "data: " . json_encode($action) . "\n\n";
                    ob_flush(); flush();
                }
            }
        } else {
            // Heartbeat every 15s
            if ((time() - $lastCheck) >= 15) {
                echo "data: " . json_encode(['type' => 'heartbeat', 'timestamp' => date('c')]) . "\n\n";
                ob_flush(); flush();
                $lastCheck = time();
            }
        }

        usleep(300000); // 300ms poll interval
        if (connection_aborted()) break;
    }

    // End of stream — client will auto-reconnect
    echo "data: " . json_encode(['type' => 'reconnect']) . "\n\n";
    ob_flush(); flush();
    exit;
}

// === JSON Poll ===
if ($mode === 'poll') {
    header('Content-Type: application/json');
    $afterId = $_GET['after'] ?? '';
    $limit = min((int)($_GET['limit'] ?? 30), 100);

    $actions = [];
    $streamFile = WORKSPACE_PATH . '/kali_action_stream.jsonl';

    if (file_exists($streamFile)) {
        $lines = file($streamFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $lines = array_reverse($lines); // newest first
        $found = empty($afterId);

        foreach ($lines as $line) {
            $action = json_decode($line, true);
            if (!$action) continue;

            if (!$found) {
                if (($action['id'] ?? '') === $afterId) $found = true;
                continue;
            }

            $actions[] = $action;
            if (count($actions) >= $limit) break;
        }
    }

    echo json_encode(['success' => true, 'actions' => array_reverse($actions)]);
    exit;
}

// === History from DB ===
if ($mode === 'history') {
    header('Content-Type: application/json');
    $limit = min((int)($_GET['limit'] ?? 50), 200);
    $type = $_GET['type'] ?? '';

    $where = '';
    $params = [];
    if ($type) {
        $where = 'WHERE action_type = ?';
        $params[] = $type;
    }

    $rows = dbRows(DB_MEMORY,
        "SELECT id, timestamp, source, action_type, description, command, file_path, 
                SUBSTR(content, 1, 5000) as content, SUBSTR(output, 1, 5000) as output, 
                status, duration_ms, metadata
         FROM kali_action_stream $where
         ORDER BY timestamp DESC LIMIT $limit", $params);

    echo json_encode(['success' => true, 'actions' => array_reverse($rows)]);
    exit;
}

// === Read File for Code Viewer ===
if ($mode === 'file') {
    header('Content-Type: application/json');
    $path = $_GET['path'] ?? '';

    if (empty($path)) {
        echo json_encode(['success' => false, 'error' => 'No path']);
        exit;
    }

    // Security: only allow reading within workspace
    $realPath = realpath($path);
    $wsReal = realpath(WORKSPACE_PATH);
    if (!$realPath || strpos($realPath, $wsReal) !== 0) {
        echo json_encode(['success' => false, 'error' => 'Access denied']);
        exit;
    }

    if (!file_exists($realPath)) {
        echo json_encode(['success' => false, 'error' => 'File not found']);
        exit;
    }

    $content = file_get_contents($realPath);
    if (strlen($content) > 100000) {
        $content = substr($content, 0, 100000) . "\n[...truncated at 100KB...]";
    }

    $ext = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
    $langMap = [
        'py' => 'python', 'js' => 'javascript', 'ts' => 'typescript',
        'php' => 'php', 'html' => 'html', 'css' => 'css', 'json' => 'json',
        'sh' => 'bash', 'sql' => 'sql', 'md' => 'markdown', 'yaml' => 'yaml',
        'yml' => 'yaml', 'xml' => 'xml', 'rb' => 'ruby', 'go' => 'go',
        'rs' => 'rust', 'java' => 'java', 'c' => 'c', 'cpp' => 'cpp',
    ];

    echo json_encode([
        'success' => true,
        'path' => $path,
        'content' => $content,
        'language' => $langMap[$ext] ?? 'text',
        'size' => filesize($realPath),
        'lines' => substr_count($content, "\n") + 1,
        'modified' => date('c', filemtime($realPath)),
    ]);
    exit;
}

echo json_encode(['success' => false, 'error' => 'Unknown mode']);
