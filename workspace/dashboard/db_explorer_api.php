<?php
// Suppress ALL errors from appearing in output — log them instead
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// Start output buffering immediately so nothing leaks before our JSON
ob_start();

session_start();
header('Content-Type: application/json; charset=utf-8');

// Auth check
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    ob_clean();
    echo json_encode(['ok' => false, 'error' => 'Not authenticated']);
    exit;
}

define('WORKSPACE_PATH', '/home/kali/.openclaw/workspace');

$dbs = [
    'kali_memory'   => WORKSPACE_PATH . '/memory_system/kali_memory.db',
    'kali_learning' => WORKSPACE_PATH . '/kali_learning.db',
];
foreach (glob(WORKSPACE_PATH . '/*.db') ?: [] as $f) {
    $key = basename($f, '.db');
    if (!isset($dbs[$key])) $dbs[$key] = $f;
}

$dbKey = $_GET['db'] ?? '';
$table = $_GET['table'] ?? '';
$limit = (int)($_GET['limit'] ?? 200);
$limitSql = $limit > 0 ? "LIMIT $limit" : "";

if (!$dbKey || !$table || !isset($dbs[$dbKey])) {
    ob_clean();
    echo json_encode(['ok' => false, 'error' => 'Invalid db or table']);
    exit;
}

$dbPath = $dbs[$dbKey];
if (!file_exists($dbPath)) {
    ob_clean();
    echo json_encode(['ok' => false, 'error' => 'DB file not found: ' . $dbPath]);
    exit;
}

try {
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Validate table exists
    $exists = $pdo->query(
        "SELECT name FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($table)
    )->fetchColumn();

    if (!$exists) {
        ob_clean();
        echo json_encode(['ok' => false, 'error' => 'Table not found: ' . $table]);
        exit;
    }

    $rows = $pdo->query("SELECT * FROM `$table` $limitSql")->fetchAll(PDO::FETCH_ASSOC);

    // Clean strings — no mbstring needed
    array_walk_recursive($rows, function (&$v) {
        if (is_string($v)) {
            // Strip control chars except tab, newline, carriage return
            $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v);
        }
    });

    $result = json_encode(
        ['ok' => true, 'rows' => $rows, 'count' => count($rows)],
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );

    if ($result === false) {
        ob_clean();
        echo json_encode(['ok' => false, 'error' => 'JSON encode failed: ' . json_last_error_msg()]);
        exit;
    }

    ob_clean();
    echo $result;

} catch (Throwable $e) {
    ob_clean();
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
