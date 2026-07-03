<?php
/**
 * Lockdown API — Security Mode Controller (Behavioral Enforcement)
 * GET  ?action=status   → current mode + active policy
 * GET  ?action=history  → full transition log
 * POST {action: MODE}   → set mode (NORMAL/VIGILANT/RESTRICTED/BLACKOUT/REVERT)
 */
require_once '../config.php';
requireLogin();

header('Content-Type: application/json');

define('STATE_FILE',    '/home/kali/Desktop/KNOWLEDGE/Security/state/current_mode.json');
define('LOG_FILE',      '/home/kali/Desktop/KNOWLEDGE/Security/logs/lockdown_history.jsonl');
define('LOCKDOWN_PY',   '/home/kali/.openclaw/workspace/kali_lockdown_manager.py');

$MODES = [
    'NORMAL'     => ['color' => '#10b981', 'level' => 0, 'icon' => '🟢',
                     'desc'  => 'Full autonomy. All systems nominal.'],
    'VIGILANT'   => ['color' => '#f59e0b', 'level' => 1, 'icon' => '🟡',
                     'desc'  => 'Heightened awareness. Security alerts active.'],
    'RESTRICTED' => ['color' => '#f97316', 'level' => 2, 'icon' => '🟠',
                     'desc'  => 'Reduced autonomy. Plan approval required.'],
    'BLACKOUT'   => ['color' => '#ef4444', 'level' => 3, 'icon' => '🔴',
                     'desc'  => 'Autonomy suspended. No proactive actions.'],
];

// What each mode enforces (for UI display)
$MODE_POLICY = [
    'NORMAL'     => [],
    'VIGILANT'   => ['security_alerts' => true, 'network_guardian' => true],
    'RESTRICTED' => ['autonomy_level' => 4, 'proactiveness' => 4,
                     'message_budget' => 3, 'plan_approval' => true],
    'BLACKOUT'   => ['autonomy_level' => 0, 'proactiveness' => 0,
                     'message_budget' => 0, 'plan_approval' => true,
                     'proactive_messages' => false, 'nervous_system' => false],
];

function readState(): array {
    if (!file_exists(STATE_FILE)) {
        return ['mode' => 'NORMAL', 'color' => '#10b981', 'level' => 0, 'since' => null];
    }
    return json_decode(file_get_contents(STATE_FILE), true)
        ?: ['mode' => 'NORMAL', 'color' => '#10b981', 'level' => 0, 'since' => null];
}

function readHistory(): array {
    if (!file_exists(LOG_FILE)) return [];
    $lines = array_filter(explode("\n", trim(file_get_contents(LOG_FILE))));
    $parsed = array_map(fn($l) => json_decode($l, true), array_values($lines));
    return array_reverse($parsed);
}

function runLockdownPy(string $action): array {
    $escaped = escapeshellarg(strtoupper($action));
    $cmd     = "python3 " . escapeshellarg(LOCKDOWN_PY) . " $escaped 2>&1";
    $output  = shell_exec($cmd);
    return ['output' => trim($output ?? '')];
}

// ── GET ──────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $action = $_GET['action'] ?? 'status';

    if ($action === 'history') {
        echo json_encode(['success' => true, 'history' => readHistory()]);
        exit;
    }

    // status
    $state = readState();
    global $MODES, $MODE_POLICY;
    $mode  = strtoupper($state['mode'] ?? 'NORMAL');
    echo json_encode([
        'success' => true,
        'mode'    => $mode,
        'color'   => $MODES[$mode]['color']  ?? '#10b981',
        'level'   => $MODES[$mode]['level']  ?? 0,
        'icon'    => $MODES[$mode]['icon']   ?? '🟢',
        'desc'    => $MODES[$mode]['desc']   ?? '',
        'policy'  => $MODE_POLICY[$mode]     ?? [],
        'since'   => $state['since']         ?? null,
    ]);
    exit;
}

// ── POST ─────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = strtoupper(trim($body['action'] ?? ''));

    $validActions = array_merge(array_keys($MODES), ['REVERT']);
    if (!in_array($action, $validActions)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => "Invalid action: $action"]);
        exit;
    }

    // Delegate to Python — it handles snapshot, policy enforcement, state + log write
    $result = runLockdownPy($action);

    // Read back the new state
    $state = readState();
    $mode  = strtoupper($state['mode'] ?? 'NORMAL');

    global $MODES, $MODE_POLICY;
    echo json_encode([
        'success' => true,
        'mode'    => $mode,
        'color'   => $MODES[$mode]['color']  ?? '#10b981',
        'level'   => $MODES[$mode]['level']  ?? 0,
        'icon'    => $MODES[$mode]['icon']   ?? '🟢',
        'desc'    => $MODES[$mode]['desc']   ?? '',
        'policy'  => $MODE_POLICY[$mode]     ?? [],
        'since'   => $state['since']         ?? null,
        'output'  => $result['output'],
    ]);
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => 'Method not allowed']);
