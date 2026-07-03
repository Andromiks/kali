<?php
/**
 * Email Memory Capture
 * Logs sent and received emails to the unified_conversations table
 * so Kali can recall email exchanges across all channels.
 */

define('UNIFIED_MEMORY_DB', '/home/kali/.openclaw/workspace/memory_system/kali_memory.db');

date_default_timezone_set('America/Toronto');

function logEmailToMemory(string $direction, string $subject, string $body, string $from, string $to, string $timestamp = ''): bool {
    if (empty($body) && empty($subject)) return false;
    
    try {
        $db = new PDO('sqlite:' . UNIFIED_MEMORY_DB);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        
        // Ensure table exists
        $db->exec("CREATE TABLE IF NOT EXISTS unified_conversations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            session_key TEXT NOT NULL,
            channel TEXT NOT NULL DEFAULT 'unknown',
            role TEXT NOT NULL CHECK(role IN ('user', 'assistant', 'system', 'tool')),
            content TEXT NOT NULL,
            timestamp DATETIME NOT NULL,
            message_hash TEXT UNIQUE,
            model TEXT,
            tokens_used INTEGER,
            metadata TEXT
        )");
        
        $ts = $timestamp ?: date('c');
        
        // Determine role: if Kali sent it, she's assistant. If received, it's user.
        $role = ($direction === 'sent') ? 'assistant' : 'user';
        
        // Build a readable summary
        $content = "[Email {$direction}] Subject: {$subject}\n";
        $content .= "From: {$from} → To: {$to}\n";
        $content .= "---\n";
        // Truncate body to keep it reasonable
        $content .= substr(trim($body), 0, 2000);
        
        $hash = md5("email|{$ts}|{$role}|{$subject}|" . substr($body, 0, 200));
        $sessionKey = 'email-' . date('Y-m-d');
        
        $stmt = $db->prepare(
            "INSERT OR IGNORE INTO unified_conversations 
             (session_key, channel, role, content, timestamp, message_hash, metadata)
             VALUES (?, 'email', ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $sessionKey,
            $role,
            $content,
            $ts,
            $hash,
            json_encode(['subject' => $subject, 'from' => $from, 'to' => $to, 'direction' => $direction])
        ]);
        
        // Also save to conversation_memories if it's from Master (received email)
        if ($direction === 'received' && strlen($body) > 10) {
            try {
                $db->exec("CREATE TABLE IF NOT EXISTS conversation_memories (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    session_id TEXT,
                    timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
                    category TEXT NOT NULL,
                    content TEXT NOT NULL,
                    source_user TEXT,
                    source_kali TEXT,
                    importance INTEGER DEFAULT 5
                )");
                $memContent = "Email from {$from}: {$subject} — " . substr($body, 0, 500);
                $db->prepare(
                    "INSERT INTO conversation_memories (session_id, category, content, source_user, importance)
                     VALUES (?, 'email_received', ?, ?, 7)"
                )->execute([$sessionKey, $memContent, substr($body, 0, 500)]);
            } catch (Exception $e) {
                // Non-fatal
            }
        }
        
        return true;
    } catch (Exception $e) {
        error_log("Email memory capture error: " . $e->getMessage());
        return false;
    }
}
