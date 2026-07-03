<?php
/**
 * Centralized Database Access Layer
 * Single PDO connection for all dashboard pages
 * Replaces all shell_exec + sqlite3 calls
 */

// ── Resolve workspace path relative to this file (no hardcoded user dir).
// includes/db.php → /workspace/dashboard/includes  → workspace is two ../
$_workspace_path = realpath(__DIR__ . '/../..');
if (!$_workspace_path) {
    // Fallback for unusual deployments — match the legacy hardcoded path.
    $_workspace_path = '/home/kali/.openclaw/workspace';
}
define('WORKSPACE_PATH', $_workspace_path);

// Database paths (centralized, derived from WORKSPACE_PATH so they work on
// any install location — fresh test VMs, dev boxes, production).
define('DB_MEMORY',   WORKSPACE_PATH . '/memory_system/kali_memory.db');
define('DB_LEARNING', WORKSPACE_PATH . '/kali_learning.db');
define('DB_NETWORK',  WORKSPACE_PATH . '/network_monitor/network_surveillance.db');

/**
 * Ensure the memory DB exists with the schema chat needs. Called lazily —
 * on every chat write so missing tables get topped up over upgrades.
 *
 * On a fresh install (test VM, new user clone) the DB doesn't exist. Rather
 * than silently dropping every save, we create it on-demand with the minimal
 * schema chat2.php expects: sessions + messages + messages_fts +
 * unified_conversations + conversation_memories + lessons + error_fixes.
 *
 * IMPORTANT: This always runs CREATE TABLE IF NOT EXISTS, even when the DB
 * file already exists. That way installs from older tarballs (where the DB
 * was created with a smaller schema) get the new tables auto-added on first
 * save. Don't bail early on file_exists — schema upgrades depend on this.
 */
function ensureMemoryDb(): bool {
    $dir = dirname(DB_MEMORY);
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0755, true)) return false;
    }
    try {
        $pdo = new PDO('sqlite:' . DB_MEMORY);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS sessions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                session_key TEXT UNIQUE NOT NULL,
                label TEXT,
                channel TEXT DEFAULT 'chat2',
                message_count INTEGER DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE IF NOT EXISTS messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                session_id INTEGER NOT NULL,
                role TEXT NOT NULL,
                content TEXT NOT NULL,
                model TEXT,
                tokens_used INTEGER,
                metadata TEXT,
                timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (session_id) REFERENCES sessions(id)
            );
            CREATE INDEX IF NOT EXISTS idx_messages_session ON messages(session_id);
            CREATE INDEX IF NOT EXISTS idx_messages_timestamp ON messages(timestamp);
            CREATE VIRTUAL TABLE IF NOT EXISTS messages_fts USING fts5(
                content, role, session_id, content=messages
            );
            CREATE TABLE IF NOT EXISTS unified_conversations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                session_key TEXT NOT NULL,
                channel TEXT NOT NULL,
                role TEXT NOT NULL,
                content TEXT NOT NULL,
                timestamp TIMESTAMP NOT NULL,
                message_hash TEXT UNIQUE,
                model TEXT,
                tokens_used INTEGER
            );
            CREATE INDEX IF NOT EXISTS idx_uc_session ON unified_conversations(session_key);
            CREATE INDEX IF NOT EXISTS idx_uc_timestamp ON unified_conversations(timestamp);
            CREATE TABLE IF NOT EXISTS conversation_memories (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                session_id TEXT,
                category TEXT NOT NULL,
                content TEXT NOT NULL,
                source_user TEXT,
                importance INTEGER DEFAULT 5,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            );
            CREATE VIRTUAL TABLE IF NOT EXISTS conversation_memories_fts USING fts5(
                content, category, content=conversation_memories
            );
            CREATE TABLE IF NOT EXISTS kali_self_assessments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                health_percentage REAL,
                status TEXT,
                timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE IF NOT EXISTS kali_thoughts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                thought TEXT NOT NULL,
                category TEXT,
                acted_upon INTEGER DEFAULT 0,
                timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            );
            -- Live-learning tables. The [LEARN] tag handler in chat_window.php
            -- writes here when Kali emits a lesson; the Kali's Mind sidebar
            -- reads here for the Learned/Fixed counters.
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
            CREATE TABLE IF NOT EXISTS kali_error_fixes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                error_signature TEXT,
                error_text TEXT NOT NULL,
                fix_description TEXT,
                fix_command TEXT,
                times_seen INTEGER DEFAULT 1,
                times_fix_worked INTEGER DEFAULT 0,
                first_seen TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                last_seen TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                active INTEGER DEFAULT 1
            );
            CREATE INDEX IF NOT EXISTS idx_fixes_first ON kali_error_fixes(first_seen);
        ");
        @chmod(DB_MEMORY, 0644);
        return true;
    } catch (Exception $e) {
        error_log('ensureMemoryDb failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * Get a PDO connection for a given database path.
 * Connections are cached per-request.
 */
function getDB(string $dbPath): ?PDO {
    static $connections = [];

    if (isset($connections[$dbPath])) {
        return $connections[$dbPath];
    }

    if (!file_exists($dbPath)) {
        return null;
    }

    try {
        $pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 5
        ]);
        $pdo->exec('PRAGMA journal_mode=WAL');
        $connections[$dbPath] = $pdo;
        return $pdo;
    } catch (PDOException $e) {
        error_log("DB connection failed for $dbPath: " . $e->getMessage());
        return null;
    }
}

/**
 * Execute a query and return a single scalar value.
 */
function dbScalar(string $dbPath, string $query, array $params = []) {
    $db = getDB($dbPath);
    if (!$db) return null;

    try {
        $stmt = $db->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    } catch (PDOException $e) {
        error_log("dbScalar error: " . $e->getMessage());
        return null;
    }
}

/**
 * Execute a query and return all rows.
 */
function dbRows(string $dbPath, string $query, array $params = []): array {
    $db = getDB($dbPath);
    if (!$db) return [];

    try {
        $stmt = $db->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        error_log("dbRows error: " . $e->getMessage());
        return [];
    }
}

/**
 * Execute a query and return a single row.
 */
function dbRow(string $dbPath, string $query, array $params = []): ?array {
    $db = getDB($dbPath);
    if (!$db) return null;

    try {
        $stmt = $db->prepare($query);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row ?: null;
    } catch (PDOException $e) {
        error_log("dbRow error: " . $e->getMessage());
        return null;
    }
}

/**
 * Check if a table exists in a database.
 */
function dbTableExists(string $dbPath, string $table): bool {
    $result = dbScalar($dbPath, "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=?", [$table]);
    return (int)$result > 0;
}

/**
 * Get the current AI model name.
 *
 * Reads from settings.json first (default_model + default_source), since that's
 * the source of truth. Falls back to the native Kali CLI for installations that
 * still mirror config there (legacy). Returns 'Unknown' only if both miss.
 */
function getCurrentModel(): string {
    static $model = null;
    if ($model !== null) return $model;

    // Primary: read default_model directly from settings.json
    $settings_file = __DIR__ . '/../settings.json';
    if (file_exists($settings_file)) {
        $cfg = json_decode(file_get_contents($settings_file), true) ?: [];
        $defaultModel = trim((string)($cfg['default_model'] ?? ''));
        if ($defaultModel !== '') {
            $source = $cfg['default_source'] ?? 'host';
            $prefix = (str_contains($defaultModel, ':cloud') || $source === 'local')
                    ? 'ollama/' : 'ollama/';
            $model = $prefix . $defaultModel;
            return $model;
        }
    }

    // Fallback: native Kali CLI (only present on fully-installed VMs)
    $kali_cli = '/home/kali/.kali/bin/kali';
    if (is_executable($kali_cli)) {
        $output = @shell_exec(escapeshellarg($kali_cli) . ' config get agents.defaults.model.primary 2>/dev/null');
        if ($output) {
            $model = trim($output);
            if ($model !== '') return $model;
        }
    }

    $model = 'Unknown';
    return $model;
}

/**
 * Get Kali's presence data (used by presence bar and APIs).
 */
function getKaliPresenceData(): array {
    $presence = [
        'status' => 'ALIVE',
        'pulse' => '💚',
        'health' => 100,
        'last_activity' => 'Just now',
        'current_action' => 'Active',
        'messages_count' => 0,
        'mood' => 'Ever-obedient',
        'color' => '#00ff88',
        'model' => getCurrentModel()
    ];

    $count = dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM messages");
    $presence['messages_count'] = (int)($count ?? 0);

    $lastMsg = dbScalar(DB_MEMORY, "SELECT MAX(timestamp) FROM messages WHERE timestamp > datetime('now', '-1 day')");
    if ($lastMsg) {
        $diff = time() - strtotime($lastMsg);
        if ($diff < 60) {
            $presence['last_activity'] = 'Just now';
        } elseif ($diff < 3600) {
            $presence['last_activity'] = floor($diff / 60) . 'm ago';
        } else {
            $presence['last_activity'] = floor($diff / 3600) . 'h ago';
            $presence['color'] = '#ffc107';
        }
    } else {
        $presence['last_activity'] = 'Idle';
        $presence['color'] = '#888';
        $presence['pulse'] = '💤';
    }

    $health = dbRow(DB_MEMORY, "SELECT health_percentage, status FROM kali_self_assessments ORDER BY timestamp DESC LIMIT 1");
    if ($health) {
        $presence['health'] = round((float)$health['health_percentage'], 1);
        if ($health['status'] === 'DEGRADED') {
            $presence['color'] = '#ffc107';
            $presence['mood'] = 'Optimizing';
        } elseif ($health['status'] === 'CRITICAL') {
            $presence['color'] = '#ff4444';
            $presence['status'] = 'WARNING';
            $presence['pulse'] = '⚠️';
        }
    }

    $thought = dbScalar(DB_MEMORY, "SELECT thought FROM kali_thoughts ORDER BY timestamp DESC LIMIT 1");
    if ($thought && strlen($thought) > 10) {
        $presence['mood'] = mb_substr($thought, 0, 50) . (mb_strlen($thought) > 50 ? '...' : '');
    }

    return $presence;
}
