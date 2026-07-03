<?php
/**
 * swarm_status.php — Swarm Intelligence Widget API
 * Returns current swarm run status + recent prediction history + prefs management
 */
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: no-cache, no-store, must-revalidate');

$statusFile = '/tmp/kali_swarm_status.json';
$prefsFile = '/tmp/kali_swarm_prefs.json';
$dbPath = '/home/kali/.openclaw/workspace/memory_system/kali_memory.db';

$action = $_GET['action'] ?? 'status';

// ── Active widget count ───────────────────────────────────────
if ($action === 'active_count') {
    $activeFile = '/home/kali/.openclaw/workspace/widgets/_active.json';
    $active = [];
    if (file_exists($activeFile)) {
        $raw = json_decode(file_get_contents($activeFile), true);
        // Can be array or object
        if (is_array($raw)) {
            $active = array_values(array_filter($raw, fn($w) => ($w['status'] ?? '') === 'active'));
        }
    }
    // Also get library list with launch counts for the dropdown
    $libraryFile = '/home/kali/.openclaw/workspace/widgets/library/_library.json';
    $library = [];
    if (file_exists($libraryFile)) {
        $lib = json_decode(file_get_contents($libraryFile), true) ?: [];
        foreach ($lib as $id => $entry) {
            $library[$id] = [
                'id' => $id,
                'title' => $entry['title'] ?? $id,
                'launch_count' => $entry['launch_count'] ?? 0,
            ];
        }
    }
    echo json_encode(['ok' => true, 'count' => count($active), 'active' => $active, 'library' => array_values($library)]);
    exit;
}

// ── Stop running swarm ────────────────────────────────────────
if ($action === 'stop') {
    $script = '/home/kali/.openclaw/workspace/kali_swarm.py';
    $output = shell_exec("python3 $script --stop 2>&1");
    echo json_encode(['ok' => true, 'output' => trim($output)]);
    exit;
}

// ── Rerun prediction ──────────────────────────────────────────
if ($action === 'rerun') {
    $question = trim($_GET['question'] ?? '');
    if (!$question) {
        echo json_encode(['ok' => false, 'error' => 'No question provided']);
        exit;
    }
    // Read widget prefs for agents/domain/search/deliberate
    $prefs = file_exists($prefsFile) ? json_decode(file_get_contents($prefsFile), true) : [];
    $agents = max(3, min(12, intval($prefs['agents'] ?? 6)));
    $domain = in_array($prefs['domain'] ?? '', ['auto','financial','geopolitical','osint','political','technology','health','energy','general']) ? $prefs['domain'] : 'auto';
    $deliberate = !empty($prefs['deliberate']) ? '--deliberate' : '';
    $search = ($prefs['search'] ?? true) ? '--search' : '';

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
    $pid = null;
    if (preg_match('/PID:\s*(\d+)/', $output, $m)) {
        $pid = intval($m[1]);
    }
    echo json_encode(['ok' => true, 'pid' => $pid, 'output' => trim($output)]);
    exit;
}

// ── Delete prediction ─────────────────────────────────────────
if ($action === 'delete') {
    $id = intval($_GET['id'] ?? 0);
    if (!$id) {
        echo json_encode(['ok' => false, 'error' => 'No ID provided']);
        exit;
    }
    $script = '/home/kali/.openclaw/workspace/kali_swarm.py';
    $output = shell_exec("python3 $script --delete $id 2>&1");
    echo json_encode(['ok' => true, 'output' => trim($output)]);
    exit;
}

// ── Delete all predictions ────────────────────────────────────
if ($action === 'delete_all') {
    $script = '/home/kali/.openclaw/workspace/kali_swarm.py';
    $output = shell_exec("python3 $script --delete-all 2>&1");
    echo json_encode(['ok' => true, 'output' => trim($output)]);
    exit;
}

// ── Save widget prefs ─────────────────────────────────────────
if ($action === 'save_prefs') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input) {
        echo json_encode(['ok' => false, 'error' => 'Invalid JSON']);
        exit;
    }
    $prefs = [
        'agents' => max(3, min(12, intval($input['agents'] ?? 6))),
        'domain' => in_array($input['domain'] ?? '', ['auto','financial','geopolitical','osint','political','technology','health','energy','general','crypto','geopolitics','tech']) ? $input['domain'] : 'auto',
        'deliberate' => !empty($input['deliberate']),
        'search' => $input['search'] !== false,
    ];
    file_put_contents($prefsFile, json_encode($prefs));
    echo json_encode(['ok' => true]);
    exit;
}

// ── Get widget prefs ──────────────────────────────────────────
if ($action === 'get_prefs') {
    $prefs = ['agents' => 6, 'domain' => 'auto', 'deliberate' => false, 'search' => true];
    if (file_exists($prefsFile)) {
        $saved = json_decode(file_get_contents($prefsFile), true);
        if ($saved) $prefs = array_merge($prefs, $saved);
    }
    echo json_encode(['ok' => true, 'prefs' => $prefs]);
    exit;
}

// ── Live status ───────────────────────────────────────────────
if ($action === 'status') {
    if (file_exists($statusFile)) {
        $raw = file_get_contents($statusFile);
        $status = json_decode($raw, true) ?: [];
    } else {
        $status = ['running' => false, 'completed' => false];
    }
    echo json_encode(['ok' => true, 'status' => $status]);
    exit;
}

// ── History ───────────────────────────────────────────────────
if ($action === 'history') {
    try {
        $db = new PDO("sqlite:$dbPath");
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $stmt = $db->query("
            SELECT id, question, final_probability, final_direction, created_at, was_correct
            FROM kali_swarm_predictions
            ORDER BY created_at DESC LIMIT 10
        ");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['ok' => true, 'predictions' => $rows]);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage(), 'predictions' => []]);
    }
    exit;
}

// ── Stats ─────────────────────────────────────────────────────
if ($action === 'stats') {
    try {
        $db = new PDO("sqlite:$dbPath");
        $total = $db->query("SELECT COUNT(*) FROM kali_swarm_predictions")->fetchColumn();
        $correct = $db->query("SELECT COUNT(*) FROM kali_swarm_predictions WHERE was_correct = 1")->fetchColumn();
        $resolved = $db->query("SELECT COUNT(*) FROM kali_swarm_predictions WHERE was_correct IS NOT NULL")->fetchColumn();
        echo json_encode([
            'ok' => true,
            'total' => (int)$total,
            'correct' => (int)$correct,
            'resolved' => (int)$resolved,
            'accuracy' => $resolved > 0 ? round($correct / $resolved * 100) : null
        ]);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

echo json_encode(['ok' => false, 'error' => 'Unknown action']);
