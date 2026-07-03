<?php
/**
 * WIDGET CANVAS API — serves widget data to Chat2's floating panel system
 * Called by Chat2's proactive poller to check for new/updated widgets.
 * Also handles widget close requests from the UI.
 */
require_once 'config.php';
requireLogin();

header('Content-Type: application/json');

$WIDGETS_DIR = '/home/kali/.openclaw/workspace/widgets';
$ACTIVE_FILE = $WIDGETS_DIR . '/_active.json';

$input = json_decode(file_get_contents('php://input'), true) ?: [];
$action = $input['action'] ?? ($_GET['action'] ?? 'list');

// ── List active widgets ──────────────────────────────────────────────────────
if ($action === 'list') {
    if (!file_exists($ACTIVE_FILE)) {
        echo json_encode(['success' => true, 'widgets' => []]);
        exit;
    }
    $active = json_decode(file_get_contents($ACTIVE_FILE), true) ?: [];
    $widgets = [];
    foreach ($active as $wid => $meta) {
        if (($meta['status'] ?? '') !== 'active') continue;
        $wfile = $WIDGETS_DIR . '/' . $wid . '.json';
        if (!file_exists($wfile)) continue;
        $w = json_decode(file_get_contents($wfile), true);
        if ($w && ($w['status'] ?? '') === 'active') {
            $widgets[] = $w;
        }
    }
    echo json_encode(['success' => true, 'widgets' => $widgets]);
    exit;
}

// ── Get single widget ────────────────────────────────────────────────────────
if ($action === 'get') {
    $wid = $input['id'] ?? '';
    $wfile = $WIDGETS_DIR . '/' . basename($wid) . '.json';
    if (!$wid || !file_exists($wfile)) {
        echo json_encode(['success' => false, 'error' => 'Not found']);
        exit;
    }
    $w = json_decode(file_get_contents($wfile), true);
    echo json_encode(['success' => true, 'widget' => $w]);
    exit;
}

// ── Close a widget (from UI) ─────────────────────────────────────────────────
if ($action === 'close') {
    $wid = $input['id'] ?? '';
    if (!$wid) { echo json_encode(['success' => false]); exit; }

    $wfile = $WIDGETS_DIR . '/' . basename($wid) . '.json';
    if (file_exists($wfile)) {
        $w = json_decode(file_get_contents($wfile), true);
        $w['status'] = 'closed';
        $w['updated_at'] = date('Y-m-d H:i:s');
        file_put_contents($wfile, json_encode($w, JSON_PRETTY_PRINT));
    }

    // Remove from active index
    if (file_exists($ACTIVE_FILE)) {
        $active = json_decode(file_get_contents($ACTIVE_FILE), true) ?: [];
        unset($active[$wid]);
        file_put_contents($ACTIVE_FILE, json_encode($active, JSON_PRETTY_PRINT));
    }

    echo json_encode(['success' => true]);
    exit;
}

// ── Poll for live_output widget task progress ────────────────────────────────
if ($action === 'poll_output') {
    $task_id = $input['task_id'] ?? '';
    if (!$task_id) { echo json_encode(['success' => false]); exit; }

    $task_id = basename($task_id); // safety

    // First check widget-owned output files (from launch_command)
    $widget_out  = $WIDGETS_DIR . '/' . $task_id . '.out';
    $widget_done = $WIDGETS_DIR . '/' . $task_id . '.done';

    if (file_exists($widget_out)) {
        $output = file_get_contents($widget_out);
        $done   = file_exists($widget_done);
        echo json_encode([
            'success' => true,
            'output'  => substr($output, 0, 50000),
            'status'  => $done ? 'done' : 'running',
            'done'    => $done,
        ]);
        exit;
    }

    // Fallback: bg_tasks dir (for durable tasks)
    $task_dir   = '/home/kali/.openclaw/workspace/dashboard/bg_tasks';
    $out_file   = $task_dir . '/' . $task_id . '.out';
    $status_file = $task_dir . '/' . $task_id . '.status';

    $output = file_exists($out_file) ? file_get_contents($out_file) : '';
    $status = file_exists($status_file) ? trim(file_get_contents($status_file)) : 'running';

    echo json_encode([
        'success' => true,
        'output'  => substr($output, 0, 50000),
        'status'  => $status,
        'done'    => in_array($status, ['0', '1', 'done', 'failed']),
    ]);
    exit;
}

echo json_encode(['success' => false, 'error' => 'Unknown action']);
