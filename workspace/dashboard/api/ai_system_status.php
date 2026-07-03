<?php
/**
 * ai_system_status.php — Real-data feed for the sidebar "Kali's Mind" panel
 *
 * Returns a small JSON payload (~1-2 KB) with live counts, 14-day histograms,
 * and the most recent entry for three learning signals:
 *   - learned   (kali_task_lessons)
 *   - corrected (kali_error_fixes)
 *   - thinking  (kali_thoughts)
 *
 * Intended to be polled every ~30 seconds from chat_window.php's sidebar.
 */
require_once __DIR__ . '/../config.php';
requireLogin();

header('Content-Type: application/json');
header('Cache-Control: no-store');

// Resolve memory DB path: prefer config.php's $DB_PATH (which has fallback
// discovery), then DB_MEMORY constant from includes/db.php. Auto-creates
// the DB so the panel returns zero counts (not an error) on a fresh install
// where the DB hasn't been touched yet.
require_once __DIR__ . '/../includes/db.php';
ensureMemoryDb();
$dbPath = $DB_PATH ?? (defined('DB_MEMORY') ? DB_MEMORY : '/home/kali/.openclaw/workspace/memory_system/kali_memory.db');

if (!file_exists($dbPath)) {
    echo json_encode(['success' => false, 'error' => 'memory db missing']);
    exit;
}

try {
    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'error' => 'db open failed']);
    exit;
}

/**
 * Table-exists helper — some tables may not exist on a fresh install.
 */
function tableExists(PDO $db, string $name): bool {
    $q = $db->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=? LIMIT 1");
    $q->execute([$name]);
    return (bool) $q->fetchColumn();
}

/**
 * Build a 14-day histogram of row counts from a table + timestamp column.
 * Returns an int[14] array, oldest day first, newest day last.
 */
function histogram14d(PDO $db, string $table, string $tsCol): array {
    $days = array_fill(0, 14, 0);
    if (!tableExists($db, $table)) return $days;

    // Use SQLite's date() over the timestamp column; group by day offset from today
    $sql = "SELECT CAST((julianday('now','localtime') - julianday($tsCol,'localtime')) AS INTEGER) AS age_d,
                   COUNT(*) AS n
            FROM $table
            WHERE $tsCol >= datetime('now','-14 days','localtime')
            GROUP BY age_d";
    try {
        $rows = $db->query($sql)->fetchAll();
        foreach ($rows as $r) {
            $age = (int) $r['age_d'];
            if ($age >= 0 && $age < 14) {
                // index 13 = today, index 0 = 13 days ago
                $days[13 - $age] = (int) $r['n'];
            }
        }
    } catch (Throwable $e) {
        // return zeros if query fails — honest empty state
    }
    return $days;
}

/**
 * Count rows added since a given SQLite "now, -Xd" cutoff.
 */
function countSince(PDO $db, string $table, string $tsCol, string $cutoff): int {
    if (!tableExists($db, $table)) return 0;
    try {
        $q = $db->prepare("SELECT COUNT(*) FROM $table WHERE $tsCol >= datetime('now','$cutoff','localtime')");
        $q->execute();
        return (int) $q->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Count rows with an absolute ISO timestamp lower bound.
 * Used for "since this session started" queries where the lower bound
 * comes from the client (page-load timestamp, session start, etc.).
 */
function countSinceTs(PDO $db, string $table, string $tsCol, string $sinceIso): int {
    if (!tableExists($db, $table) || !$sinceIso) return 0;
    try {
        $q = $db->prepare("SELECT COUNT(*) FROM $table WHERE $tsCol >= ?");
        $q->execute([$sinceIso]);
        return (int) $q->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

function totalCount(PDO $db, string $table): int {
    if (!tableExists($db, $table)) return 0;
    try { return (int) $db->query("SELECT COUNT(*) FROM $table")->fetchColumn(); }
    catch (Throwable $e) { return 0; }
}

/**
 * Truncate a string cleanly to N chars with ellipsis, stripping newlines first.
 * Uses byte-safe strlen/substr (mbstring extension may not be enabled) with
 * a tail-trim to avoid leaving a half-byte on UTF-8 boundaries.
 */
function snippet(?string $s, int $max = 90): string {
    if (!$s) return '';
    $s = preg_replace('/\s+/', ' ', trim($s));
    if (strlen($s) <= $max) return $s;
    $cut = substr($s, 0, $max - 1);
    // Don't leave the string ending on an incomplete UTF-8 continuation byte
    while (strlen($cut) > 0 && (ord($cut[strlen($cut)-1]) & 0xC0) === 0x80) {
        $cut = substr($cut, 0, -1);
    }
    return rtrim($cut, " .,:;—-") . '…';
}

/**
 * Relative-time string from an ISO or SQLite datetime string.
 */
function relTime(?string $ts): string {
    if (!$ts) return '';
    $t = strtotime($ts);
    if (!$t) return '';
    $delta = max(0, time() - $t);
    if ($delta < 60)       return $delta . 's ago';
    if ($delta < 3600)     return intdiv($delta, 60) . 'm ago';
    if ($delta < 86400)    return intdiv($delta, 3600) . 'h ago';
    if ($delta < 86400*14) return intdiv($delta, 86400) . 'd ago';
    return date('M j', $t);
}

// Optional session start timestamp from client — filters "this session" counts.
// Accepts ISO 8601 from JS; normalized to SQLite datetime format.
$sessionStartIso = null;
$raw = $_GET['since'] ?? $_POST['since'] ?? '';
if ($raw) {
    $t = strtotime($raw);
    if ($t && $t > strtotime('-7 days') && $t <= time() + 60) {
        // Sanity-clamp: only accept a "since" timestamp within the last 7 days
        $sessionStartIso = date('Y-m-d H:i:s', $t);
    }
}

// ---------------- LEARNED (kali_task_lessons) ----------------
$learned = [
    'total'     => totalCount($db, 'kali_task_lessons'),
    'today'     => countSince($db, 'kali_task_lessons', 'first_learned', '-1 day'),
    'week'      => countSince($db, 'kali_task_lessons', 'first_learned', '-7 days'),
    'session'   => $sessionStartIso ? countSinceTs($db, 'kali_task_lessons', 'first_learned', $sessionStartIso) : 0,
    'histogram' => histogram14d($db, 'kali_task_lessons', 'first_learned'),
    'latest'    => null,
];
if (tableExists($db, 'kali_task_lessons')) {
    try {
        $row = $db->query("SELECT lesson, category, first_learned
                           FROM kali_task_lessons
                           WHERE active = 1
                           ORDER BY id DESC LIMIT 1")->fetch();
        if ($row) {
            $learned['latest'] = [
                'text'     => snippet($row['lesson'] ?? '', 110),
                'category' => $row['category'] ?? '',
                'when'     => relTime($row['first_learned'] ?? null),
                'ts'       => $row['first_learned'] ?? null,
            ];
        }
    } catch (Throwable $e) {}
}

// ---------------- CORRECTED (kali_error_fixes) ----------------
$corrected = [
    'total'     => totalCount($db, 'kali_error_fixes'),
    'today'     => countSince($db, 'kali_error_fixes', 'first_seen', '-1 day'),
    'week'      => countSince($db, 'kali_error_fixes', 'first_seen', '-7 days'),
    'session'   => $sessionStartIso ? countSinceTs($db, 'kali_error_fixes', 'first_seen', $sessionStartIso) : 0,
    'histogram' => histogram14d($db, 'kali_error_fixes', 'first_seen'),
    'latest'    => null,
];
if (tableExists($db, 'kali_error_fixes')) {
    try {
        $row = $db->query("SELECT fix_description, error_normalized, category, first_seen
                           FROM kali_error_fixes
                           WHERE active = 1
                           ORDER BY id DESC LIMIT 1")->fetch();
        if ($row) {
            // Prefer fix_description; fall back to the error it caught so we always show real content
            $fix = trim((string)($row['fix_description'] ?? ''));
            if ($fix === '') {
                $err = trim((string)($row['error_normalized'] ?? ''));
                // Strip ANSI color codes commonly found in captured errors
                $err = preg_replace('/\x1b\[[0-9;]*m/', '', $err);
                $text = $err !== '' ? 'caught: ' . $err : '';
            } else {
                $text = $fix;
            }
            $corrected['latest'] = [
                'text'     => snippet($text, 110),
                'category' => $row['category'] ?? '',
                'when'     => relTime($row['first_seen'] ?? null),
                'ts'       => $row['first_seen'] ?? null,
            ];
        }
    } catch (Throwable $e) {}
}

// ---------------- THINKING (kali_thoughts) ----------------
$thinking = [
    'total'     => totalCount($db, 'kali_thoughts'),
    'today'     => countSince($db, 'kali_thoughts', 'created_at', '-1 day'),
    'week'      => countSince($db, 'kali_thoughts', 'created_at', '-7 days'),
    'session'   => $sessionStartIso ? countSinceTs($db, 'kali_thoughts', 'created_at', $sessionStartIso) : 0,
    'histogram' => histogram14d($db, 'kali_thoughts', 'created_at'),
    'latest'    => null,
];
if (tableExists($db, 'kali_thoughts')) {
    try {
        $row = $db->query("SELECT thought, category, created_at
                           FROM kali_thoughts
                           ORDER BY id DESC LIMIT 1")->fetch();
        if ($row) {
            $thinking['latest'] = [
                'text'     => snippet($row['thought'] ?? '', 120),
                'category' => $row['category'] ?? '',
                'when'     => relTime($row['created_at'] ?? null),
                'ts'       => $row['created_at'] ?? null,
            ];
        }
    } catch (Throwable $e) {}
}

echo json_encode([
    'success'   => true,
    'ts'        => date('c'),
    'learned'   => $learned,
    'corrected' => $corrected,
    'thinking'  => $thinking,
]);
