#!/usr/bin/env php
<?php
/**
 * Kali Memory Extractor
 * 
 * Extracts key facts, preferences, decisions, and context from conversation turns.
 * Runs after each bridge response to build long-term memory.
 * 
 * Stores in SQLite for fast FTS5 retrieval by the context retriever.
 */

define('MEMORY_DB', '/home/kali/.openclaw/workspace/memory_system/kali_memory.db');

date_default_timezone_set('America/Toronto');

function memory_log(string $msg): void {
    $line = date('Y-m-d H:i:s') . " | MEMORY | {$msg}\n";
    file_put_contents('/tmp/openclaw_bridge.log', $line, FILE_APPEND);
}

function ensureMemoryTable(): PDO {
    $db = new PDO('sqlite:' . MEMORY_DB);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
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
    
    // FTS5 index for fast search
    $db->exec("CREATE VIRTUAL TABLE IF NOT EXISTS conversation_memories_fts USING fts5(
        content, category, content=conversation_memories, content_rowid=id
    )");
    
    // Triggers to keep FTS in sync
    $db->exec("CREATE TRIGGER IF NOT EXISTS cm_ai AFTER INSERT ON conversation_memories BEGIN
        INSERT INTO conversation_memories_fts(rowid, content, category) VALUES (new.id, new.content, new.category);
    END");
    
    $db->exec("CREATE TRIGGER IF NOT EXISTS cm_ad AFTER DELETE ON conversation_memories BEGIN
        INSERT INTO conversation_memories_fts(conversation_memories_fts, rowid, content, category) VALUES('delete', old.id, old.content, old.category);
    END");
    
    return $db;
}

/**
 * Extract memorable facts from a conversation turn.
 * Uses pattern matching — no LLM call needed, keeps it fast.
 */
function extractMemories(string $userMsg, string $kaliResponse, string $sessionId): array {
    $memories = [];
    $lower = strtolower($userMsg);
    $lowerResp = strtolower($kaliResponse);
    
    // === Personal facts (Master tells Kali something about himself) ===
    $personalPatterns = [
        '/my (?:name is|name\'s) ([^.,!?\n]+)/i',
        '/i (?:am|\'m) (?:a |an )?([^.,!?\n]{3,50})/i',
        '/i (?:live|stay|reside) (?:in|at|near) ([^.,!?\n]+)/i',
        '/my (?:wife|husband|partner|girlfriend|boyfriend)(?:\'s name is| is) ([^.,!?\n]+)/i',
        '/my (?:car|vehicle) is (?:a |an )?([^.,!?\n]+)/i',
        '/i (?:work|working) (?:at|for|in) ([^.,!?\n]+)/i',
        '/my (?:email|phone|number|address) is ([^.,!?\n]+)/i',
        '/i (?:bought|got|purchased) (?:a |an )?([^.,!?\n]+)/i',
        '/my (?:favorite|favourite) ([^.,!?\n]+)/i',
        '/i (?:like|love|prefer|enjoy|hate|dislike) ([^.,!?\n]{3,80})/i',
        '/i (?:have|own|got) (?:a |an )?(\d+ [^.,!?\n]+|[^.,!?\n]{3,50})/i',
    ];
    
    foreach ($personalPatterns as $pattern) {
        if (preg_match($pattern, $userMsg, $m)) {
            $fact = trim($m[0]);
            if (strlen($fact) > 10 && strlen($fact) < 200) {
                $memories[] = [
                    'category' => 'personal_fact',
                    'content' => $fact,
                    'importance' => 8,
                ];
            }
        }
    }
    
    // === Preferences and instructions ===
    $prefPatterns = [
        '/(?:i want|i need|i\'d like|please|always|never|don\'t|do not) ([^.!?\n]{5,100})/i',
        '/(?:from now on|going forward|remember to|make sure) ([^.!?\n]{5,100})/i',
        '/(?:call me|address me as|refer to me as) ([^.,!?\n]+)/i',
    ];
    
    foreach ($prefPatterns as $pattern) {
        if (preg_match($pattern, $userMsg, $m)) {
            $pref = trim($m[0]);
            // Filter out generic task requests
            if (strlen($pref) > 15 && strlen($pref) < 200 
                && !preg_match('/(?:check|scan|pentest|hack|search|find|show|list|run|tell me|what is)/i', $pref)) {
                $memories[] = [
                    'category' => 'preference',
                    'content' => $pref,
                    'importance' => 7,
                ];
            }
        }
    }
    
    // === Decisions and outcomes ===
    if (preg_match('/(?:we decided|let\'s go with|i chose|i picked|the plan is|we\'ll use|switch to) ([^.!?\n]{5,100})/i', $userMsg, $m)) {
        $memories[] = [
            'category' => 'decision',
            'content' => trim($m[0]),
            'importance' => 7,
        ];
    }
    
    // === Emotional moments (important for Kali's relationship) ===
    if (preg_match('/(?:i\'m (?:proud|happy|upset|angry|disappointed|frustrated|sad)|you (?:did great|did well|failed|messed up)|good (?:job|work)|thank you|i love|i trust)/i', $userMsg)) {
        $memories[] = [
            'category' => 'emotional',
            'content' => substr($userMsg, 0, 300),
            'importance' => 9,
        ];
    }
    
    // === Task results (what Kali found/did) ===
    if (preg_match('/(?:found|detected|discovered|scanned|results?:|completed|finished|installed|configured|created|built)/i', $kaliResponse)) {
        // Only save if it's a substantive result (has data)
        if (preg_match('/\d+/', $kaliResponse) && strlen($kaliResponse) > 100 && strlen($kaliResponse) < 2000) {
            $summary = substr($kaliResponse, 0, 500);
            // Try to get just the key findings
            if (preg_match('/(?:found|detected|results?:?|summary:?)(.*?)(?:\n\n|$)/is', $kaliResponse, $rm)) {
                $summary = trim(substr($rm[0], 0, 500));
            }
            $memories[] = [
                'category' => 'task_result',
                'content' => "Master asked: " . substr($userMsg, 0, 100) . " | Result: " . $summary,
                'importance' => 6,
            ];
        }
    }
    
    // === Names and contacts mentioned ===
    if (preg_match('/(?:my (?:friend|brother|sister|mom|dad|boss|colleague|neighbor) )([A-Z][a-z]+)/i', $userMsg, $m)) {
        $memories[] = [
            'category' => 'contact',
            'content' => trim($m[0]),
            'importance' => 7,
        ];
    }
    
    return $memories;
}

/**
 * Check for duplicate memories before saving
 */
function isDuplicate(PDO $db, string $content, string $category): bool {
    $stmt = $db->prepare("SELECT COUNT(*) FROM conversation_memories 
        WHERE category = ? AND content = ? AND timestamp > datetime('now', '-7 days')");
    $stmt->execute([$category, $content]);
    return $stmt->fetchColumn() > 0;
}

/**
 * Main: extract and save memories from a conversation turn
 */
function saveConversationMemories(string $userMsg, string $kaliResponse, string $sessionId): int {
    if (empty($userMsg) || strlen($userMsg) < 5) return 0;
    
    // Skip system messages and image generation results
    if (strpos($userMsg, '[DASHBOARD_CHAT_CONTEXT') !== false) return 0;
    if (strpos($userMsg, '[IMAGE_GENERATION_') !== false) return 0;
    if (strpos($userMsg, '[SYSTEM') !== false) return 0;
    
    // Extract the actual user message (strip context injections)
    $cleanMsg = $userMsg;
    if (preg_match('/\]\s*\n\s*\n(.+)$/s', $userMsg, $m)) {
        $cleanMsg = trim($m[1]);
    }
    
    try {
        $db = ensureMemoryTable();
        $memories = extractMemories($cleanMsg, $kaliResponse, $sessionId);
        
        $saved = 0;
        $stmt = $db->prepare("INSERT INTO conversation_memories 
            (session_id, category, content, source_user, source_kali, importance) 
            VALUES (?, ?, ?, ?, ?, ?)");
        
        foreach ($memories as $mem) {
            if (!isDuplicate($db, $mem['content'], $mem['category'])) {
                $stmt->execute([
                    $sessionId,
                    $mem['category'],
                    $mem['content'],
                    substr($cleanMsg, 0, 500),
                    substr($kaliResponse, 0, 500),
                    $mem['importance'],
                ]);
                $saved++;
                memory_log("Saved memory [{$mem['category']}]: " . substr($mem['content'], 0, 80));
            }
        }
        
        return $saved;
    } catch (Exception $e) {
        memory_log("ERROR saving memories: " . $e->getMessage());
        return 0;
    }
}
