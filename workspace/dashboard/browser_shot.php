<?php
/**
 * browser_shot.php — Fast browser widget backend
 * Serves screenshots and executes agent-browser commands for the widget.
 * Designed for speed — single shell calls, async screenshots, minimal blocking.
 */
require_once 'config.php';
requireLogin();

$action = $_GET['action'] ?? 'latest';

$shotDir  = '/tmp/kali_browser/';
$shotFile = $shotDir . 'latest.png';
$metaFile = $shotDir . 'meta.json';
@mkdir($shotDir, 0755, true);

// Helper: run agent-browser command with proper env
function ab($cmd, $timeout = 10) {
    $full = "timeout $timeout bash -c 'export XDG_RUNTIME_DIR=/run/user/1000 DISPLAY=:0 PATH=/home/kali/.npm-global/bin:/usr/local/bin:/usr/bin:/bin; $cmd' 2>&1";
    return trim(shell_exec($full) ?? '');
}

// Helper: update meta.json with current browser state (runs fast ~0.3s)
function updateMeta($metaFile) {
    $url = ab('agent-browser get url 2>/dev/null', 3);
    $title = ab('agent-browser get title 2>/dev/null', 3);
    if (strlen($title) > 500) $title = '';
    file_put_contents($metaFile, json_encode([
        'url' => $url, 'title' => $title, 'taken_at' => date('c'),
    ]));
    return ['url' => $url, 'title' => $title];
}

// === LATEST: Return screenshot metadata (no shell calls — instant) ===
if ($action === 'latest') {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    if (!file_exists($shotFile)) {
        echo json_encode(['success' => false, 'reason' => 'no_screenshot']);
        exit;
    }
    $meta = file_exists($metaFile) ? (json_decode(file_get_contents($metaFile), true) ?: []) : [];
    echo json_encode([
        'success' => true,
        'url' => $meta['url'] ?? '', 'title' => $meta['title'] ?? '',
        'timestamp' => filemtime($shotFile),
        'age_sec' => time() - filemtime($shotFile),
        'img_url' => 'browser_shot.php?action=img&t=' . filemtime($shotFile),
    ]);
    exit;
}

// === IMG: Serve the PNG (no shell calls — instant) ===
if ($action === 'img') {
    if (!file_exists($shotFile)) { http_response_code(404); exit; }
    header('Content-Type: image/png');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Content-Length: ' . filesize($shotFile));
    readfile($shotFile);
    exit;
}

// === TAKE: Screenshot current page (1 shell call ~0.5s) ===
if ($action === 'take') {
    header('Content-Type: application/json');
    ab("agent-browser screenshot $shotFile", 8);
    if (file_exists($shotFile) && filesize($shotFile) > 0) {
        $meta = updateMeta($metaFile);
        echo json_encode(['success' => true, 'img_url' => 'browser_shot.php?action=img&t=' . time()] + $meta);
    } else {
        echo json_encode(['success' => false, 'error' => 'Screenshot failed']);
    }
    exit;
}

// === RUN: Execute browser command + auto-screenshot (fast) ===
if ($action === 'run') {
    header('Content-Type: application/json');
    $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $browserCmd = trim($input['cmd'] ?? '');
    if (!$browserCmd) { echo json_encode(['success' => false, 'error' => 'No command']); exit; }

    // Sanitize: escape single quotes in the command for bash -c '...'
    $safeCmd = str_replace("'", "'\\''", $browserCmd);

    // Execute the command
    $output = ab($safeCmd, 15);
    // Success heuristic: no explicit error marker (✗) in output.
    // agent-browser commands output ✗ on failure and ✓ or nothing on success.
    $success = (strpos($output, "\xe2\x9c\x97") === false && strpos($output, 'Error') === false)
            || strpos($output, "\xe2\x9c\x93") !== false
            || strpos($output, 'Done') !== false
            || $output === '';

    // Take screenshot + update meta in one combined call
    ab("agent-browser screenshot $shotFile 2>/dev/null", 5);
    $meta = updateMeta($metaFile);

    echo json_encode(['success' => $success, 'output' => $output] + $meta);
    exit;
}

// === GOTO: Navigate to URL + screenshot (for Go to URL button) ===
if ($action === 'goto') {
    header('Content-Type: application/json');
    $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $url = trim($input['url'] ?? '');
    if (!$url) { echo json_encode(['success' => false, 'error' => 'No URL']); exit; }
    $safeUrl = str_replace("'", "'\\''", $url);

    // Navigate, brief wait for render, screenshot — all in one call
    $output = ab("agent-browser open '$safeUrl' --stealth && sleep 1.5 && agent-browser screenshot $shotFile", 20);
    $success = file_exists($shotFile) && filesize($shotFile) > 0;
    $meta = updateMeta($metaFile);

    echo json_encode(['success' => $success, 'output' => $output] + $meta);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'error' => 'Unknown action']);
