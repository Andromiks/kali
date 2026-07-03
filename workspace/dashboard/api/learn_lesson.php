<?php
/**
 * learn_lesson.php — Records a lesson Kali learned mid-conversation.
 *
 * Triggered when Kali emits a [LEARN category | lesson text][/LEARN] tag in
 * her reply and the client-side chat handler detects it.
 *
 * Input (POST JSON):
 *   {
 *     "category": "short_slug",   // optional, defaults to "conversation"
 *     "lesson":   "sentence",     // required, 10-500 chars
 *     "session":  "session_id",   // optional, stored as evidence context
 *     "source":   "chat_window"   // optional, origin marker
 *   }
 *
 * Output:
 *   { "success": true, "id": <rowid>, "total": <new total> }
 *   { "success": false, "error": "reason" }
 *
 * Writes to kali_task_lessons so the sidebar Kali's Mind panel picks it
 * up on the next poll (and we can also trigger an immediate refresh).
 */
require_once __DIR__ . '/../config.php';
requireLogin();

header('Content-Type: application/json');
header('Cache-Control: no-store');

// Accept JSON or form input
$raw = file_get_contents('php://input');
$input = $raw ? json_decode($raw, true) : null;
if (!is_array($input)) $input = $_POST;

$lesson   = trim((string)($input['lesson']   ?? ''));
$category = trim((string)($input['category'] ?? 'conversation'));
$session  = trim((string)($input['session']  ?? ''));
$source   = trim((string)($input['source']   ?? 'chat_window'));

// Validate — real data only, no garbage inserts
if ($lesson === '') {
    echo json_encode(['success' => false, 'error' => 'empty lesson']); exit;
}
if (strlen($lesson) < 10) {
    echo json_encode(['success' => false, 'error' => 'lesson too short (min 10 chars)']); exit;
}
if (strlen($lesson) > 500) {
    // Truncate at a safe char boundary — avoid chopping a multi-byte UTF-8 char in half.
    $lesson = substr($lesson, 0, 500);
    // If the last byte looks like an incomplete UTF-8 sequence, trim until it's clean
    while (strlen($lesson) > 0 && (ord($lesson[strlen($lesson)-1]) & 0xC0) === 0x80) {
        $lesson = substr($lesson, 0, -1);
    }
}
// Normalize category to a safe slug
if ($category === '' || !preg_match('/^[a-z0-9_]{2,40}$/', $category)) {
    $category = 'conversation';
}

// Resolve memory DB path: prefer config.php's $DB_PATH (which has fallback
// discovery), then DB_MEMORY constant from includes/db.php, then last-resort
// the legacy hardcoded path. Auto-creates the DB on first call so fresh
// installs don't fail with "memory db missing".
require_once __DIR__ . '/../includes/db.php';
ensureMemoryDb();
$dbPath = $DB_PATH ?? (defined('DB_MEMORY') ? DB_MEMORY : '/home/kali/.openclaw/workspace/memory_system/kali_memory.db');
if (!file_exists($dbPath)) {
    echo json_encode(['success' => false, 'error' => 'memory db missing']); exit;
}

try {
    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'error' => 'db open failed']); exit;
}

// Belt-and-suspenders: ensure the lesson table exists at this exact moment.
// ensureMemoryDb() above should have created it, but on installs that opened
// the DB before the schema-upgrade landed (or where the include order broke),
// inserting into a missing table fails. Create-if-not-exists costs nothing.
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS kali_task_lessons (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            category TEXT,
            lesson TEXT NOT NULL,
            evidence TEXT,
            confidence REAL DEFAULT 0.5,
            times_confirmed INTEGER DEFAULT 1,
            first_learned TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            last_confirmed TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            active INTEGER DEFAULT 1
        );
        CREATE INDEX IF NOT EXISTS idx_lessons_first ON kali_task_lessons(first_learned);
        CREATE INDEX IF NOT EXISTS idx_lessons_category ON kali_task_lessons(category);
    ");
} catch (Throwable $e) {
    // Non-fatal — if the table already exists we'll just try the insert.
    error_log('learn_lesson.php: table-ensure failed: ' . $e->getMessage());
}

// Duplicate-guard: if the exact same lesson already exists in the last hour,
// bump last_confirmed + times_confirmed instead of inserting a copy.
try {
    $dup = $db->prepare("SELECT id, times_confirmed FROM kali_task_lessons
                          WHERE lesson = :lesson
                            AND first_learned >= datetime('now','-1 hour','localtime')
                          LIMIT 1");
    $dup->execute([':lesson' => $lesson]);
    $existing = $dup->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        $u = $db->prepare("UPDATE kali_task_lessons
                             SET times_confirmed = times_confirmed + 1,
                                 last_confirmed  = datetime('now','localtime')
                           WHERE id = :id");
        $u->execute([':id' => (int)$existing['id']]);
        $total = (int) $db->query("SELECT COUNT(*) FROM kali_task_lessons")->fetchColumn();
        echo json_encode([
            'success' => true,
            'id'      => (int) $existing['id'],
            'total'   => $total,
            'dedup'   => true,
        ]);
        exit;
    }

    // Evidence JSON holds the source context so we can trace it later.
    $evidence = json_encode([
        'source'     => $source,
        'session_id' => $session ?: null,
        'via'        => 'live_chat_learn_tag',
    ]);

    $ins = $db->prepare("INSERT INTO kali_task_lessons
        (category, lesson, evidence, confidence, times_confirmed, first_learned, last_confirmed, active)
        VALUES (:category, :lesson, :evidence, :confidence, 1,
                datetime('now','localtime'), datetime('now','localtime'), 1)");
    $ins->execute([
        ':category'   => $category,
        ':lesson'     => $lesson,
        ':evidence'   => $evidence,
        ':confidence' => 0.8, // high — Master taught it directly
    ]);

    $newId = (int) $db->lastInsertId();
    $total = (int) $db->query("SELECT COUNT(*) FROM kali_task_lessons")->fetchColumn();

    echo json_encode([
        'success' => true,
        'id'      => $newId,
        'total'   => $total,
        'dedup'   => false,
    ]);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'error' => 'insert failed: ' . $e->getMessage()]);
}
