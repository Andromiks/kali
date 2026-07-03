<?php
/**
 * Kali Dashboard Configuration
 * SQL-based authentication with bcrypt password hashing
 */

// ── Session security ──
// MUST run BEFORE session_start() — these are session-cookie settings that
// take effect when the session is opened. Calling them after session_start()
// throws "Session ini settings cannot be changed when a session is active"
// for every single request.
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_lifetime', 86400);
    ini_set('session.gc_maxlifetime', 86400);
    ini_set('session.cookie_path', '/');
    ini_set('session.cookie_domain', '');
    // cookie_secure breaks login over plain http (e.g. test VMs without HTTPS).
    // Only enforce when the request is actually HTTPS.
    $is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    ini_set('session.cookie_secure', $is_https ? '1' : '0');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.use_strict_mode', '1');
}

session_start();

// ── mbstring polyfill ──
// The dashboard recommends php-mbstring but doesn't strictly require it for
// every code path. If it's missing, define byte-safe equivalents for the
// mb_* functions we use. This keeps onboarding (api/save_ai_name.php,
// kali_mind.php, includes/db.php truncation) working even on a stripped-down
// PHP install where the user forgot the apt line.
if (!function_exists('mb_strlen')) {
    function mb_strlen($s, $enc = null) { return strlen((string)$s); }
}
if (!function_exists('mb_substr')) {
    function mb_substr($s, $start, $length = null, $enc = null) {
        $s = (string)$s;
        if ($length === null) return substr($s, (int)$start);
        return substr($s, (int)$start, (int)$length);
    }
}
if (!function_exists('mb_strtolower')) {
    function mb_strtolower($s, $enc = null) { return strtolower((string)$s); }
}
if (!function_exists('mb_strtoupper')) {
    function mb_strtoupper($s, $enc = null) { return strtoupper((string)$s); }
}
if (!function_exists('mb_stripos')) {
    function mb_stripos($haystack, $needle, $offset = 0, $enc = null) {
        return stripos((string)$haystack, (string)$needle, (int)$offset);
    }
}
if (!function_exists('mb_strpos')) {
    function mb_strpos($haystack, $needle, $offset = 0, $enc = null) {
        return strpos((string)$haystack, (string)$needle, (int)$offset);
    }
}
if (!function_exists('mb_convert_encoding')) {
    // Best-effort fallback — without iconv/mbstring we can't truly convert,
    // so we just return the input. Email decoding will be slightly less robust
    // for non-UTF-8 charsets, but won't crash.
    function mb_convert_encoding($s, $to, $from = null) { return $s; }
}

// ── Database paths ──
// Path-relative resolution so the dashboard works on any install location:
// Master's dev box (/home/kali/.openclaw/), test VMs (/home/user/kali/),
// or wherever a stranger clones the repo on GitHub.
$DB_PATH = realpath(__DIR__ . '/../memory_system/kali_memory.db');
if (!$DB_PATH) {
    // DB doesn't exist yet (fresh install before first chat). Compute the
    // expected path so other code can ensureMemoryDb() at that location.
    $DB_PATH = dirname(__FILE__) . '/../memory_system/kali_memory.db';
    // Resolve the parent dir even if the DB file isn't there yet.
    $parent = realpath(dirname($DB_PATH));
    if ($parent) $DB_PATH = $parent . '/kali_memory.db';
}

// ── Session security ──
// (See top of file — moved before session_start to avoid PHP warnings. Plus
// cookie_secure now respects HTTP vs HTTPS so test VMs without TLS work.)

// ── Timezone ──
date_default_timezone_set('America/Toronto');

// ── Auth Database ──
define('AUTH_DB', dirname(__FILE__) . '/auth.db');

/**
 * Get auth database connection, create tables if needed.
 */
function getAuthDB(): ?PDO {
    static $pdo = null;
    if ($pdo) return $pdo;

    try {
        $isNew = !file_exists(AUTH_DB);
        $pdo = new PDO('sqlite:' . AUTH_DB, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA journal_mode=WAL');

        // Create tables on first run
        if ($isNew) {
            $pdo->exec('
                CREATE TABLE IF NOT EXISTS users (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    username TEXT NOT NULL UNIQUE COLLATE NOCASE,
                    password_hash TEXT NOT NULL,
                    display_name TEXT,
                    role TEXT DEFAULT "admin",
                    is_active INTEGER DEFAULT 1,
                    failed_attempts INTEGER DEFAULT 0,
                    locked_until DATETIME,
                    last_login DATETIME,
                    last_ip TEXT,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );
                CREATE TABLE IF NOT EXISTS login_log (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    username TEXT,
                    ip_address TEXT,
                    user_agent TEXT,
                    success INTEGER DEFAULT 0,
                    reason TEXT,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );
                CREATE TABLE IF NOT EXISTS sessions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    session_token TEXT NOT NULL UNIQUE,
                    ip_address TEXT,
                    user_agent TEXT,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    expires_at DATETIME,
                    FOREIGN KEY (user_id) REFERENCES users(id)
                );
            ');
            // Set restrictive permissions on the auth database
            chmod(AUTH_DB, 0600);
        } else {
            // Ensure tables exist even if file already existed
            $pdo->exec('
                CREATE TABLE IF NOT EXISTS users (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    username TEXT NOT NULL UNIQUE COLLATE NOCASE,
                    password_hash TEXT NOT NULL,
                    display_name TEXT,
                    role TEXT DEFAULT "admin",
                    is_active INTEGER DEFAULT 1,
                    failed_attempts INTEGER DEFAULT 0,
                    locked_until DATETIME,
                    last_login DATETIME,
                    last_ip TEXT,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );
                CREATE TABLE IF NOT EXISTS login_log (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    username TEXT,
                    ip_address TEXT,
                    user_agent TEXT,
                    success INTEGER DEFAULT 0,
                    reason TEXT,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );
                CREATE TABLE IF NOT EXISTS sessions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    session_token TEXT NOT NULL UNIQUE,
                    ip_address TEXT,
                    user_agent TEXT,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    expires_at DATETIME,
                    FOREIGN KEY (user_id) REFERENCES users(id)
                );
            ');
        }

        return $pdo;
    } catch (PDOException $e) {
        error_log("Auth DB error: " . $e->getMessage());
        return null;
    }
}

/**
 * Check if any users exist (for setup flow).
 */
function hasUsers(): bool {
    $db = getAuthDB();
    if (!$db) return false;
    $count = $db->query("SELECT COUNT(*) FROM users")->fetchColumn();
    return (int)$count > 0;
}

/**
 * Create a new user with bcrypt-hashed password.
 */
function createUser(string $username, string $password, string $displayName = '', string $role = 'admin'): bool {
    $db = getAuthDB();
    if (!$db) return false;

    // Validate
    $username = trim($username);
    if (strlen($username) < 2 || strlen($username) > 50) return false;
    if (strlen($password) < 6) return false;

    $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);

    try {
        $stmt = $db->prepare("INSERT INTO users (username, password_hash, display_name, role) VALUES (?, ?, ?, ?)");
        $stmt->execute([$username, $hash, $displayName ?: $username, $role]);
        return true;
    } catch (PDOException $e) {
        // Duplicate username
        return false;
    }
}

/**
 * Authenticate a user. Returns user row on success, null on failure.
 * Handles account lockout after 5 failed attempts (15 min lockout).
 */
function authenticateUser(string $username, string $password): ?array {
    $db = getAuthDB();
    if (!$db) return null;

    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);

    $stmt = $db->prepare("SELECT * FROM users WHERE username = ? AND is_active = 1");
    $stmt->execute([trim($username)]);
    $user = $stmt->fetch();

    if (!$user) {
        logLogin($username, $ip, $ua, false, 'User not found');
        return null;
    }

    // Check lockout
    if ($user['failed_attempts'] >= 5 && $user['locked_until']) {
        if (strtotime($user['locked_until']) > time()) {
            $remaining = ceil((strtotime($user['locked_until']) - time()) / 60);
            logLogin($username, $ip, $ua, false, "Account locked ({$remaining}m remaining)");
            return null;
        }
        // Lockout expired, reset
        $db->prepare("UPDATE users SET failed_attempts = 0, locked_until = NULL WHERE id = ?")->execute([$user['id']]);
    }

    // Verify password
    if (!password_verify($password, $user['password_hash'])) {
        $attempts = $user['failed_attempts'] + 1;
        $lockUntil = $attempts >= 5 ? date('Y-m-d H:i:s', time() + 900) : null; // 15 min lockout
        $db->prepare("UPDATE users SET failed_attempts = ?, locked_until = ? WHERE id = ?")
           ->execute([$attempts, $lockUntil, $user['id']]);
        logLogin($username, $ip, $ua, false, "Wrong password (attempt $attempts)");
        return null;
    }

    // Success — reset failed attempts, update last login
    $db->prepare("UPDATE users SET failed_attempts = 0, locked_until = NULL, last_login = ?, last_ip = ?, updated_at = ? WHERE id = ?")
       ->execute([date('Y-m-d H:i:s'), $ip, date('Y-m-d H:i:s'), $user['id']]);

    // Rehash if needed (PHP version upgrade, cost change)
    if (password_needs_rehash($user['password_hash'], PASSWORD_BCRYPT, ['cost' => 12])) {
        $newHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([$newHash, $user['id']]);
    }

    logLogin($username, $ip, $ua, true, 'Success');
    return $user;
}

/**
 * Log a login attempt.
 */
function logLogin(string $username, string $ip, string $ua, bool $success, string $reason = ''): void {
    $db = getAuthDB();
    if (!$db) return;
    try {
        $db->prepare("INSERT INTO login_log (username, ip_address, user_agent, success, reason) VALUES (?, ?, ?, ?, ?)")
           ->execute([$username, $ip, $ua, $success ? 1 : 0, $reason]);
    } catch (PDOException $e) {
        // Silently fail — don't break login over logging
    }
}

/**
 * Require authentication. Redirects to login or setup.
 */
function requireLogin(): void {
    if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
        // Check if we need setup first
        if (!hasUsers()) {
            require_once __DIR__ . '/includes/settings_manager.php';
            $sc = sm_load_settings();
            if (empty($sc['setup']['welcome_seen'])) {
                header('Location: /welcome.php');
            } else {
                header('Location: /setup.php');
            }
            exit;
        }
        header('Location: /login.php');
        exit;
    }
}

/**
 * Get the currently logged-in user info.
 */
function getCurrentUser(): ?array {
    if (!isset($_SESSION['user_id'])) return null;
    $db = getAuthDB();
    if (!$db) return null;
    $stmt = $db->prepare("SELECT id, username, display_name, role, last_login FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    return $stmt->fetch() ?: null;
}

/**
 * Change password for a user.
 */
function changePassword(int $userId, string $currentPassword, string $newPassword): array {
    $db = getAuthDB();
    if (!$db) return ['success' => false, 'error' => 'Database unavailable'];

    if (strlen($newPassword) < 6) return ['success' => false, 'error' => 'Password must be at least 6 characters'];

    $stmt = $db->prepare("SELECT password_hash FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    if (!$user) return ['success' => false, 'error' => 'User not found'];

    if (!password_verify($currentPassword, $user['password_hash'])) {
        return ['success' => false, 'error' => 'Current password is incorrect'];
    }

    $hash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]);
    $db->prepare("UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?")
       ->execute([$hash, date('Y-m-d H:i:s'), $userId]);

    return ['success' => true];
}

function getCurrentDateTime(): string {
    return date('l, F d, Y - h:i A') . ' EST';
}

// Legacy compatibility — keep these for any code that still references them
$VALID_USERNAME = null;
$VALID_PASSWORD = null;
?>
