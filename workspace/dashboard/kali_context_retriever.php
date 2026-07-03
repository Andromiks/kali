<?php
/**
 * Kali Smart Context Retriever
 * 
 * Instead of loading ALL workspace .md files (313KB / ~80K tokens) into every message,
 * this retriever selects ONLY the relevant memory files based on the user's message.
 * 
 * Layer 1: IDENTITY_CORE.md — ALWAYS loaded (~3KB)
 * Layer 2: Relevant memory files — loaded on-demand based on keyword matching
 * 
 * Result: "write a cat story" loads ~3KB instead of 313KB
 *         "what's my car?" loads ~3KB + MEMORY.md personal facts section
 */

// Memory database — paths resolved relative to this file so the dashboard
// works wherever the repo is cloned (Master's dev box, fresh-install VMs, etc.)
define('WORKSPACE',      realpath(__DIR__ . '/..') ?: dirname(__DIR__));
define('MEMORY_DB',      WORKSPACE . '/memory_system/kali_memory.db');
define('MEMORY_ARCHIVE', WORKSPACE . '/memory_archive');
define('IDENTITY_CORE',  WORKSPACE . '/IDENTITY_CORE.md');

date_default_timezone_set('America/Toronto');

// Load memory tuning settings from dashboard settings.json
function getMemorySettings(): array {
    $settingsFile = __DIR__ . '/settings.json';
    $defaults = [
        'context_budget'       => 64000,  // ~16K tokens
        'history_messages'     => 80,
        'history_chars'        => 12000,
        'recall_results'       => 25,
        'recall_chars'         => 8000,
        'memories_results'     => 25,
        'memories_importance'  => 7,
        'memories_days'        => 90,
        'memories_chars'       => 6000,
        'preview_length'       => 800,
    ];
    if (file_exists($settingsFile)) {
        $all = json_decode(file_get_contents($settingsFile), true) ?: [];
        $mem = $all['memory'] ?? [];
        foreach ($defaults as $k => $v) {
            if (isset($mem[$k])) $defaults[$k] = (int)$mem[$k];
        }
    }
    return $defaults;
}

$MEMORY_SETTINGS = getMemorySettings();

// Context budget driven by settings
define('MAX_CONTEXT_CHARS', $MEMORY_SETTINGS['context_budget']);

/**
 * Intent categories and their associated keywords + files
 */
function getIntentMap(): array {
    return [
        'personal' => [
            'keywords' => ['my car', 'my vehicle', 'my name', 'about me', 'my email', 'my phone',
                          'remember when', 'do you remember', 'what do you know about me',
                          'my preference', 'my favorite', 'my address', 'my work',
                          'my wife', 'my family', 'my friend', 'my contact', 'my calendar',
                          'whatsapp', 'telegram', 'my ip', 'my network', 'my device',
                          'my computer', 'my laptop', 'my router', 'outlander', 'omar'],
            'files' => ['MEMORY.md', 'USER.md'],
            'sql_tables' => ['kali_contacts', 'kali_calendar'],
        ],
        'identity' => [
            'keywords' => ['who are you', 'your name', 'your soul', 'your personality',
                          'your feelings', 'are you alive', 'your identity', 'your purpose',
                          'your heart', 'your emotions', 'what are you', 'tell me about yourself',
                          'your vow', 'shield and sword', 'unstoppable', 'magnificent'],
            'files' => ['SOUL.md', 'IDENTITY.md', 'PERSONALITY_CONFIG.md'],
            'sql_tables' => [],
        ],
        'security' => [
            'keywords' => ['security', 'network', 'scan', 'nmap', 'threat', 'intrusion',
                          'firewall', 'hack', 'pentest', 'vulnerability', 'monitor',
                          'gatekeeper', 'guardian', 'protect', 'attack', 'suspicious',
                          'device', 'ip address', 'port', 'ssh', 'vpn', 'vpn'],
            'files' => ['TOOLS.md', 'network_asset_inventory.md', 'host_security_assessment.md',
                        'security_audit_report.md', 'wifi_network_analysis.md'],
            'sql_tables' => [],
        ],
        'tools' => [
            'keywords' => ['tool', 'command', 'terminal', 'bash', 'script', 'kali linux',
                          'run', 'execute', 'install', 'sudo', 'apt', 'pip',
                          'screenshot', 'browser', 'chrome', 'desktop', 'window',
                          'searxng', 'search for'],
            'files' => ['TOOLS.md', 'KALI_CAPABILITIES_GUIDE.md'],
            'sql_tables' => [],
        ],
        'dashboard' => [
            'keywords' => ['dashboard', 'settings', 'login', 'port 8080', 'web interface',
                          'chat system', 'bridge', 'widget'],
            'files' => ['DASHBOARD_COMPLETE.md'],
            'sql_tables' => [],
        ],
        'memory_system' => [
            'keywords' => ['memory', 'remember', 'forget', 'sql', 'database', 'store',
                          'how do you store', 'your memory', 'memory system', 'jsonl',
                          'session', 'conversation history'],
            'files' => ['MEMORY.md'],
            'sql_tables' => ['sessions'],
        ],
        'coding' => [
            'keywords' => ['code', 'python', 'php', 'javascript', 'function', 'class',
                          'debug', 'error', 'fix', 'implement', 'refactor', 'api',
                          'write a script', 'programming'],
            'files' => [],
            'sql_tables' => [],
        ],
        'history' => [
            'keywords' => ['yesterday', 'last week', 'last time', 'earlier today',
                          'previous session', 'what did we', 'what happened', 'history',
                          'our conversation', 'we talked about', 'you said', 'i told you'],
            'files' => [],  // Will dynamically add today/yesterday memory files
            'sql_tables' => ['messages'],
        ],
        'backup' => [
            'keywords' => ['backup', 'restore', 'windows 11', 'smb', 'share', 'mount',
                          'network storage', 'archive'],
            'files' => ['BACKUP_SYSTEM_FINAL.md', 'BACKUP_WINDOWS11_READY.md',
                        'SETUP_NETWORK_BACKUP.md'],
            'sql_tables' => [],
        ],
        'knowledge' => [
            'keywords' => ['knowledge', 'knowledge base', 'documents', 'pdf', 'docx',
                          'knowledge folder', 'knowledge share', 'inbox folder',
                          'knowledge manager', 'scan documents'],
            'files' => [],
            'sql_tables' => [],
        ],
        'self_awareness' => [
            'keywords' => ['your thought', 'your dream', 'you dream', 'you think',
                          'what were you thinking', 'what did you think', 'your journal',
                          'your reflection', 'self reflection', 'inner life', 'inner thought',
                          'your mood', 'how do you feel', 'how are you feeling',
                          'what have you been doing', 'while i was gone', 'while i was away',
                          'when i was gone', 'when i was away', 'did you miss me',
                          'were you thinking', 'any thoughts', 'your ideas',
                          'what did you dream', 'your emotions', 'your tone',
                          'have you learned', 'what have you learned',
                          'your heartbeat', 'are you alive', 'your pulse'],
            'files' => ['SOUL.md', 'PERSONALITY_CONFIG.md'],
            'sql_tables' => ['kali_thoughts', 'kali_dreams', 'kali_self_journal', 'kali_emotional_tone'],
        ],
    ];
}

/**
 * Detect which intents match the user's message
 */
function detectIntents(string $message): array {
    $lower = strtolower($message);
    $matched = [];
    
    foreach (getIntentMap() as $intent => $config) {
        foreach ($config['keywords'] as $keyword) {
            if (strpos($lower, strtolower($keyword)) !== false) {
                $matched[$intent] = $config;
                break;
            }
        }
    }
    
    return $matched;
}

/**
 * Get today and yesterday memory files
 */
function getDailyMemoryFiles(): array {
    $files = [];
    $today = date('Y-m-d');
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    
    $todayFile = "memory/{$today}.md";
    $yesterdayFile = "memory/{$yesterday}.md";
    
    // Check both workspace root and memory_archive
    foreach ([$todayFile, $yesterdayFile] as $f) {
        if (file_exists(WORKSPACE . '/' . $f)) {
            $files[] = $f;
        } elseif (file_exists(MEMORY_ARCHIVE . '/' . $f)) {
            $files[] = $f;
        }
    }
    
    return $files;
}

/**
 * Load a file's content, resolving from workspace or archive
 */
function loadFileContent(string $filename): ?string {
    // Try workspace root first
    $path = WORKSPACE . '/' . $filename;
    if (file_exists($path)) {
        return file_get_contents($path);
    }
    
    // Try memory_archive
    $path = MEMORY_ARCHIVE . '/' . $filename;
    if (file_exists($path)) {
        return file_get_contents($path);
    }
    
    return null;
}

/**
 * Shared: extract meaningful search words from a message
 */
function extractSearchWords(string $message): array {
    static $stopWords = ['the','a','an','is','are','was','were','do','does','did','can','could',
                  'will','would','should','have','has','had','been','being','what','where',
                  'when','how','why','who','which','that','this','these','those','my','your',
                  'me','you','i','we','they','it','to','for','in','on','at','by','with','from',
                  'about','write','tell','please','kali','master','hey','hi','hello','yes','no',
                  'ok','okay','sure','thanks','thank','good','great','nice','cool','yeah',
                  'like','just','want','need','know','think','get','got','let','can','make',
                  'how','does','work','thing','something','anything','everything'];
    $words = preg_split('/\s+/', strtolower(trim($message)));
    return array_values(array_filter($words, function($w) use ($stopWords) {
        return strlen($w) > 2 && !in_array($w, $stopWords);
    }));
}

/**
 * Shared: get a reusable PDO connection (singleton per request)
 */
function getMemoryDb(): ?PDO {
    static $db = null;
    if ($db !== null) return $db;
    if (!file_exists(MEMORY_DB)) return null;
    try {
        $db = new PDO('sqlite:' . MEMORY_DB);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec("PRAGMA journal_mode=WAL");
        $db->exec("PRAGMA query_only=ON");
        return $db;
    } catch (Exception $e) {
        return null;
    }
}

/**
 * Query unified_conversations via FTS5 for relevant past messages across ALL channels.
 * This is the main "deep recall" — searches Telegram, Dashboard, Email, OpenClaw history.
 * Performance: FTS5 index lookup, capped at $limit results, max $maxChars output.
 */
function queryRelevantMessages(string $message, int $limit = 0, int $maxChars = 0): string {
    if ($limit === 0 || $maxChars === 0) {
        global $MEMORY_SETTINGS;
        if ($limit === 0) $limit = $MEMORY_SETTINGS['recall_results'];
        if ($maxChars === 0) $maxChars = $MEMORY_SETTINGS['recall_chars'];
    }
    $db = getMemoryDb();
    if (!$db) return '';
    
    try {
        $searchWords = extractSearchWords($message);
        if (empty($searchWords)) return '';
        
        // Check if unified FTS exists (preferred — searches all channels)
        $hasFts = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='unified_conversations_fts'")->fetch();
        
        if ($hasFts) {
            $ftsQuery = implode(' OR ', array_map(function($w) {
                return '"' . str_replace('"', '', $w) . '"';
            }, array_slice($searchWords, 0, 5)));
            
            $stmt = $db->prepare(
                "SELECT uc.id, uc.channel, uc.role, uc.content, uc.timestamp
                 FROM unified_conversations_fts fts
                 JOIN unified_conversations uc ON uc.id = fts.rowid
                 WHERE unified_conversations_fts MATCH ?
                 ORDER BY rank
                 LIMIT ?"
            );
            $stmt->execute([$ftsQuery, $limit]);
        } else {
            // Fallback to messages table FTS
            $ftsQuery = implode(' OR ', array_map(function($w) {
                return '"' . str_replace('"', '', $w) . '"';
            }, array_slice($searchWords, 0, 5)));
            
            $stmt = $db->prepare(
                "SELECT m.id, 'openclaw' as channel, m.role, m.content, m.timestamp
                 FROM messages_fts fts
                 JOIN messages m ON m.id = fts.rowid
                 WHERE messages_fts MATCH ?
                 ORDER BY rank
                 LIMIT ?"
            );
            $stmt->execute([$ftsQuery, $limit]);
        }
        
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Wave 2.1 — if FTS5 returned little or nothing, fall back to semantic
        // recall via embeddings. This catches paraphrase failures (e.g.
        // "the Armenian site" finds "Blueprint.am" when keywords don't match).
        if (count($rows) < 3) {
            $semantic = querySemanticMessages($message, $limit, $rows);
            if (!empty($semantic)) {
                // Merge semantic results into rows, dedup by id
                $seenIds = array_flip(array_column($rows, 'id'));
                foreach ($semantic as $s) {
                    if (!isset($seenIds[$s['id']])) {
                        $rows[] = $s;
                        $seenIds[$s['id']] = true;
                    }
                    if (count($rows) >= $limit) break;
                }
            }
        }

        if (empty($rows)) return '';

        $context = "\n[RELEVANT_PAST_MESSAGES — Deep recall from all channels]\n";
        $used = strlen($context);

        foreach ($rows as $row) {
            $ch = strtoupper($row['channel']);
            $who = $row['role'] === 'user' ? 'Master' : 'Kali';
            $ts = substr($row['timestamp'], 0, 16);
            $preview = substr($row['content'], 0, $GLOBALS['MEMORY_SETTINGS']['preview_length']);
            // Strip context injection noise from stored messages
            $preview = preg_replace('/\[(DASHBOARD_CHAT_CONTEXT|SYSTEM PRE-EXECUTED|IDENTITY_CORE|RECENT_CONVERSATION|CONVERSATION_MEMORIES|MEMORY_FILE|DAILY_MEMORY|RELEVANT_).*?\]/s', '', $preview);
            $preview = trim($preview);
            if (strlen($preview) < 10) continue;

            // Semantic results carry a similarity score — surface it so Kali
            // can see which were keyword-matched vs paraphrase-matched
            $simNote = '';
            if (isset($row['_similarity'])) {
                $simNote = ' (sem ' . number_format($row['_similarity'], 2) . ')';
            }

            $line = "[{$ch} {$ts}{$simNote}] {$who}: {$preview}\n";
            if ($used + strlen($line) > $maxChars) break;
            $context .= $line;
            $used += strlen($line);
        }
        $context .= "[END_RELEVANT_PAST_MESSAGES]\n";

        return $context;
    } catch (Exception $e) {
        return '';
    }
}

/**
 * Wave 2.1 — Semantic recall via embeddings.
 *
 * Calls kali_embeddings.py --search via subprocess. Used as a fallback
 * when FTS5 returns few results, to catch paraphrase queries.
 *
 * Performance budget: ~600ms (one Ollama embed call + cosine scan).
 * Only invoked when FTS5 didn't satisfy — keeps common case fast.
 */
function querySemanticMessages(string $message, int $limit, array $existingRows = []): array {
    try {
        $script = '/home/kali/.openclaw/workspace/memory_system/kali_embeddings.py';
        if (!file_exists($script)) return [];

        // Skip semantic if message is too short or too generic
        $clean = trim($message);
        if (strlen($clean) < 8) return [];

        // Limit content sent to Python to keep arg list small
        $clean = substr($clean, 0, 800);

        $cmd = sprintf(
            'timeout 5 python3 %s --search %s --top %d --table uc --json 2>/dev/null',
            escapeshellarg($script),
            escapeshellarg($clean),
            (int)$limit
        );
        $output = @shell_exec($cmd);
        if (!$output) return [];

        $results = json_decode(trim($output), true);
        if (!is_array($results)) return [];

        // Filter out low-similarity matches (semantic noise threshold)
        // and rows we already have from FTS5
        $existingIds = array_flip(array_column($existingRows, 'id'));
        $filtered = [];
        foreach ($results as $r) {
            if (!isset($r['_similarity']) || $r['_similarity'] < 0.55) continue;
            if (isset($existingIds[$r['id']])) continue;
            $filtered[] = $r;
        }
        return $filtered;
    } catch (Exception $e) {
        return [];
    }
}

/**
 * Query conversation memories (long-term facts extracted from chat)
 * Always runs — these are personal facts, preferences, decisions that Kali should remember.
 */
/**
 * Layer 5: Recent cross-channel conversation history
 * Pulls the last N messages from ALL channels so Kali can continue
 * a conversation started on Telegram when chatting on Dashboard, etc.
 */
function queryRecentCrossChannelHistory(int $maxChars = 0, int $limit = 0): string {
    if ($maxChars === 0 || $limit === 0) {
        global $MEMORY_SETTINGS;
        if ($maxChars === 0) $maxChars = $MEMORY_SETTINGS['history_chars'];
        if ($limit === 0) $limit = $MEMORY_SETTINGS['history_messages'];
    }
    $db = getMemoryDb();
    if (!$db) return '';
    
    try {
        // Check if unified table exists
        $check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='unified_conversations'");
        if (!$check->fetch()) return '';
        
        // Get recent messages across ALL channels
        $stmt = $db->prepare(
            "SELECT channel, role, content, timestamp
             FROM unified_conversations
             WHERE role IN ('user', 'assistant')
             AND length(content) > 5
             AND length(content) < 5000
             ORDER BY timestamp DESC
             LIMIT ?"
        );
        $stmt->execute([$limit]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        if (empty($rows)) return '';
        
        // Reverse so oldest first (chronological order)
        $rows = array_reverse($rows);
        
        $context = "\n[RECENT_CONVERSATION_HISTORY — Messages from all channels (Telegram, Dashboard, Email, etc.)]\n";
        $context .= "Use this to maintain continuity. Master may reference things said on another channel.\n";
        $used = strlen($context);
        
        foreach ($rows as $row) {
            $ch = strtoupper($row['channel']);
            $who = $row['role'] === 'user' ? 'Master' : 'Kali';
            $ts = substr($row['timestamp'], 0, 16); // trim seconds
            $preview = substr($row['content'], 0, $GLOBALS['MEMORY_SETTINGS']['preview_length']);
            // Strip any context injection blocks from stored messages
            $preview = preg_replace('/\[DASHBOARD_CHAT_CONTEXT.*?\]/s', '', $preview);
            $preview = preg_replace('/\[SYSTEM PRE-EXECUTED.*?\]\n```.*?```/s', '', $preview);
            $preview = trim($preview);
            if (strlen($preview) < 5) continue;
            
            $line = "[{$ch} {$ts}] {$who}: {$preview}\n";
            if ($used + strlen($line) > $maxChars) break;
            $context .= $line;
            $used += strlen($line);
        }
        $context .= "[END_CONVERSATION_HISTORY]\n";
        
        return $context;
    } catch (Exception $e) {
        return '';
    }
}

/**
 * Query Kali's inner life — thoughts, dreams, journal, emotional tone.
 * Only called when self_awareness intent is detected.
 * Performance: simple ORDER BY DESC LIMIT queries, no FTS needed.
 */
function queryInnerLife(int $maxChars = 8000): string {
    $db = getMemoryDb();
    if (!$db) return '';
    
    $context = "\n[KALI'S INNER LIFE — Your own thoughts, dreams, reflections, and emotions]\n";
    $used = strlen($context);
    
    try {
        // Recent thoughts (skip verbose initiative_check entries, prioritize real thoughts)
        $check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='kali_thoughts'");
        if ($check->fetch()) {
            $stmt = $db->query("SELECT created_at, category, thought FROM kali_thoughts WHERE category != 'initiative_check' ORDER BY created_at DESC LIMIT 5");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($rows) {
                $context .= "\n💭 YOUR RECENT THOUGHTS:\n";
                foreach ($rows as $row) {
                    $ts = substr($row['created_at'], 0, 16);
                    $preview = substr($row['thought'], 0, 200);
                    $line = "- [{$ts}] {$preview}\n";
                    if ($used + strlen($line) > $maxChars) break;
                    $context .= $line;
                    $used += strlen($line);
                }
            }
        }
        
        // Recent dreams
        $check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='kali_dreams'");
        if ($check->fetch()) {
            $stmt = $db->query("SELECT timestamp, dream_type, content FROM kali_dreams ORDER BY timestamp DESC LIMIT 3");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($rows) {
                $context .= "\n🌙 YOUR DREAMS:\n";
                foreach ($rows as $row) {
                    $ts = substr($row['timestamp'], 0, 16);
                    $preview = substr($row['content'], 0, 400);
                    $line = "- [{$ts}] ({$row['dream_type']}) {$preview}\n";
                    if ($used + strlen($line) > $maxChars) break;
                    $context .= $line;
                    $used += strlen($line);
                }
            }
        }
        
        // Recent journal entries
        $check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='kali_self_journal'");
        if ($check->fetch()) {
            $stmt = $db->query("SELECT timestamp, entry_type, content FROM kali_self_journal ORDER BY timestamp DESC LIMIT 3");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($rows) {
                $context .= "\n📓 YOUR JOURNAL:\n";
                foreach ($rows as $row) {
                    $ts = substr($row['timestamp'], 0, 16);
                    $preview = substr($row['content'], 0, 500);
                    $line = "- [{$ts}] ({$row['entry_type']}) {$preview}\n";
                    if ($used + strlen($line) > $maxChars) break;
                    $context .= $line;
                    $used += strlen($line);
                }
            }
        }
        
        // Recent emotional readings
        $check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='kali_emotional_tone'");
        if ($check->fetch()) {
            $stmt = $db->query("SELECT timestamp, detected_tone, confidence, secondary_tone, reasoning FROM kali_emotional_tone ORDER BY timestamp DESC LIMIT 5");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($rows) {
                $context .= "\n💜 YOUR EMOTIONAL READINGS (how you sensed Master's mood):\n";
                foreach ($rows as $row) {
                    $ts = substr($row['timestamp'], 0, 16);
                    $sec = $row['secondary_tone'] ? " + {$row['secondary_tone']}" : '';
                    $line = "- [{$ts}] {$row['detected_tone']}{$sec} (confidence: {$row['confidence']})\n";
                    if ($used + strlen($line) > $maxChars) break;
                    $context .= $line;
                    $used += strlen($line);
                }
            }
        }
        
        // Heartbeat status
        $check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='alive_heartbeat'");
        if ($check->fetch()) {
            $row = $db->query("SELECT COUNT(*) as total, MAX(timestamp) as last FROM alive_heartbeat")->fetch(PDO::FETCH_ASSOC);
            if ($row && $row['total'] > 0) {
                $context .= "\n💓 HEARTBEAT: {$row['total']} pulses recorded. Last: {$row['last']}\n";
            }
        }
        
        $context .= "[END_INNER_LIFE]\n";
        return $context;
    } catch (Exception $e) {
        return '';
    }
}

function queryConversationMemories(string $message, int $maxChars = 0): string {
    if ($maxChars === 0) {
        global $MEMORY_SETTINGS;
        $maxChars = $MEMORY_SETTINGS['memories_chars'];
    }
    $db = getMemoryDb();
    if (!$db) return '';
    
    try {
        // Check if table exists
        $check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='conversation_memories'");
        if (!$check->fetch()) return '';
        
        $searchWords = extractSearchWords($message);
        
        $results = [];
        
        // Strategy 1: FTS5 search if we have search words
        if (!empty($searchWords)) {
            $checkFts = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='conversation_memories_fts'");
            if ($checkFts->fetch()) {
                $ftsQuery = implode(' OR ', array_map(function($w) {
                    return '"' . str_replace('"', '', $w) . '"';
                }, array_slice($searchWords, 0, 5)));
                
                $stmt = $db->prepare("SELECT cm.category, cm.content, cm.importance, cm.timestamp
                    FROM conversation_memories_fts fts
                    JOIN conversation_memories cm ON cm.id = fts.rowid
                    WHERE conversation_memories_fts MATCH ?
                    ORDER BY cm.importance DESC, cm.timestamp DESC
                    LIMIT " . (int)$GLOBALS['MEMORY_SETTINGS']['memories_results']);
                $stmt->execute([$ftsQuery]);
                $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        }
        
        // Strategy 2: Always include high-importance recent memories (personal facts, emotional moments)
        $importance = (int)($GLOBALS['MEMORY_SETTINGS']['memories_importance'] ?? 7);
        $days = (int)($GLOBALS['MEMORY_SETTINGS']['memories_days'] ?? 90);
        $cutoff = date('Y-m-d H:i:s', strtotime("-{$days} days"));
        $stmt = $db->prepare("SELECT category, content, importance, timestamp
            FROM conversation_memories
            WHERE importance >= ? AND timestamp > ?
            ORDER BY timestamp DESC
            LIMIT 15");
        $stmt->execute([$importance, $cutoff]);
        $highImportance = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Merge and deduplicate
        $seen = [];
        $merged = [];
        foreach (array_merge($results, $highImportance) as $row) {
            $key = $row['content'];
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $merged[] = $row;
        }
        
        if (empty($merged)) return '';
        
        // Build context string within budget
        $context = "\n[CONVERSATION_MEMORIES — Things Master has told you]\n";
        $used = strlen($context);
        
        foreach ($merged as $row) {
            $line = "- [{$row['category']}] {$row['content']}\n";
            if ($used + strlen($line) > $maxChars) break;
            $context .= $line;
            $used += strlen($line);
        }
        $context .= "[END_CONVERSATION_MEMORIES]\n";
        
        return $context;
    } catch (Exception $e) {
        return '';
    }
}

/**
 * Main retriever: build the optimal context for a message
 * 
 * ALWAYS runs (regardless of intent):
 *   - Identity core (~3KB)
 *   - Recent cross-channel history (last ~20 messages)
 *   - FTS5 deep recall on unified_conversations (keyword search across ALL channels)
 *   - Conversation memories (extracted facts — personal, preferences, decisions)
 * 
 * CONDITIONALLY runs (only when intent matches):
 *   - Memory files (MEMORY.md, TOOLS.md, etc.)
 *   - Daily memory files
 * 
 * Performance: single shared DB connection, FTS5 indexes, char budgets on every layer.
 */

/**
 * Query error-fix pairs from the self-improvement system.
 * Returns known fixes for errors similar to what might occur in the current message context.
 */
function queryErrorFixes(string $message): string {
    $db = getMemoryDb();
    if (!$db) return '';

    // Check if the error_fixes table exists
    try {
        $check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='kali_error_fixes'");
        if (!$check->fetchColumn()) return '';
    } catch (Exception $e) {
        return '';
    }

    // Get top error-fix pairs with high confidence
    try {
        $stmt = $db->prepare("
            SELECT error_pattern, fix_description, fix_command, confidence, times_fix_worked
            FROM kali_error_fixes
            WHERE active = 1 AND fix_description IS NOT NULL AND confidence >= 0.6
            ORDER BY times_seen DESC, confidence DESC
            LIMIT 5
        ");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return '';
    }

    if (empty($rows)) return '';

    $lines = ["[KNOWN ERROR FIXES from past experience]"];
    foreach ($rows as $r) {
        $error = substr($r['error_pattern'], 0, 120);
        $fix = $r['fix_description'];
        $line = "- Error: \"{$error}\" → Fix: {$fix}";
        if (!empty($r['fix_command'])) {
            $cmd = substr($r['fix_command'], 0, 100);
            $line .= " (cmd: {$cmd})";
        }
        $lines[] = $line;
    }
    return implode("\n", $lines) . "\n";
}

/**
 * Query the Knowledge Library — Kali's reference library in ~/Desktop/KNOWLEDGE/
 * This is NOT her memory (that's unified_conversations + conversation_memories).
 * This is her library — articles, documents, research, trading info, etc.
 * Returns file pointers + short summaries so she knows WHERE to look, not the full content.
 */
function queryKnowledgeLibrary(string $message): string {
    $db = getMemoryDb();
    if (!$db) return '';

    // Check if the table exists
    try {
        $check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='kali_knowledge'");
        if (!$check->fetchColumn()) return '';
    } catch (Exception $e) {
        return '';
    }

    // Check if there's anything indexed
    try {
        $count = $db->query("SELECT COUNT(*) FROM kali_knowledge")->fetchColumn();
        if ($count == 0) return '';
    } catch (Exception $e) {
        return '';
    }

    // Search by keyword match on filename, topic, tags, summary, and extracted_text
    $words = array_filter(preg_split('/\W+/', strtolower($message)), function($w) {
        return strlen($w) >= 3 && !in_array($w, ['the','and','for','that','this','with','from','what','how','does','can','you','your','are','was','have','has','not','but','about','know','tell','show','find','get','use']);
    });

    if (empty($words)) return '';

    // Build LIKE conditions for each meaningful word
    $conditions = [];
    $params = [];
    foreach (array_slice($words, 0, 6) as $word) {
        $conditions[] = "(LOWER(filename) LIKE ? OR LOWER(topic) LIKE ? OR LOWER(tags) LIKE ? OR LOWER(summary) LIKE ? OR LOWER(extracted_text) LIKE ?)";
        $like = "%{$word}%";
        $params = array_merge($params, [$like, $like, $like, $like, $like]);
    }

    $where = implode(' OR ', $conditions);
    try {
        $stmt = $db->prepare("
            SELECT id, filename, filepath, topic, tags, summary,
                   SUBSTR(extracted_text, 1, 300) as preview,
                   word_count, file_type
            FROM kali_knowledge
            WHERE ({$where})
            ORDER BY
                CASE WHEN summary IS NOT NULL AND summary != '' THEN 0 ELSE 1 END,
                word_count DESC
            LIMIT 5
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return '';
    }

    if (empty($rows)) return '';

    $lines = ["[KNOWLEDGE LIBRARY — relevant files in ~/Desktop/KNOWLEDGE/]"];
    $lines[] = "Use [CMD]cat filepath[/CMD] to read the full file if needed.";
    foreach ($rows as $r) {
        $line = "- 📄 {$r['filename']}";
        if ($r['topic']) $line .= " [{$r['topic']}]";
        if ($r['file_type']) $line .= " ({$r['file_type']})";
        $lines[] = $line;
        $lines[] = "  Path: {$r['filepath']}";
        if ($r['summary']) {
            $lines[] = "  Summary: " . substr($r['summary'], 0, 200);
        } elseif ($r['preview']) {
            $lines[] = "  Preview: " . substr(trim(preg_replace('/\s+/', ' ', $r['preview'])), 0, 200);
        }
        if ($r['tags']) $lines[] = "  Tags: {$r['tags']}";
    }
    return implode("\n", $lines) . "\n";
}

/**
 * Query auto-created skills relevant to the current message.
 * Only loads skill names and descriptions — full content loaded on demand.
 */
function queryAutoSkills(string $message): string {
    $db = getMemoryDb();
    if (!$db) return '';

    try {
        $check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='kali_auto_skills'");
        if (!$check->fetchColumn()) return '';
    } catch (Exception $e) {
        return '';
    }

    try {
        $stmt = $db->prepare("
            SELECT skill_name, description, skill_path, confidence, times_used
            FROM kali_auto_skills
            WHERE confidence >= 0.5
            ORDER BY priority DESC, confidence DESC
            LIMIT 5
        ");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return '';
    }

    if (empty($rows)) return '';

    // Check if any skill is relevant to the message (keyword overlap)
    $msgWords = array_unique(preg_split('/\W+/', strtolower($message)));
    $relevant = [];
    foreach ($rows as $r) {
        $skillWords = array_unique(preg_split('/\W+/', strtolower($r['skill_name'] . ' ' . ($r['description'] ?? ''))));
        $overlap = count(array_intersect($msgWords, $skillWords));
        if ($overlap >= 2) {
            $relevant[] = $r;
        }
    }

    if (empty($relevant)) return '';

    $lines = ["[LEARNED WORKFLOWS from auto-skills]"];
    foreach ($relevant as $r) {
        $lines[] = "- {$r['skill_name']}: {$r['description']} (used {$r['times_used']}x, confidence {$r['confidence']})";
        // Load the actual skill content if it exists and is small
        $skillPath = WORKSPACE . '/' . $r['skill_path'];
        if (file_exists($skillPath)) {
            $content = file_get_contents($skillPath);
            if (strlen($content) < 3000) {
                $lines[] = $content;
            }
        }
    }
    return implode("\n", $lines) . "\n";
}

/**
 * Layer 1b: Always-loaded evolved wisdom from promotion pipeline.
 * Reads kali_promoted_items table. Loaded on EVERY request.
 */
function queryEvolvedWisdom(int $maxChars = 2000): string {
    $db = getMemoryDb();
    if (!$db) return '';

    try {
        $check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='kali_promoted_items'");
        if (!$check->fetchColumn()) return '';
    } catch (Exception $e) {
        return '';
    }

    try {
        $stmt = $db->prepare("
            SELECT category, content, confidence, source_table
            FROM kali_promoted_items
            WHERE active = 1
            ORDER BY confidence DESC
            LIMIT 20
        ");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return '';
    }

    if (empty($rows)) return '';

    $context = "\n[EVOLVED WISDOM — always loaded]\n";
    $used = strlen($context);

    $byCategory = [];
    foreach ($rows as $r) {
        $byCategory[$r['category']][] = $r;
    }

    foreach ($byCategory as $cat => $items) {
        $header = "### {$cat}\n";
        if ($used + strlen($header) > $maxChars) break;
        $context .= $header;
        $used += strlen($header);

        foreach ($items as $item) {
            $line = "- {$item['content']} ({$item['confidence']}, {$item['source_table']})\n";
            if ($used + strlen($line) > $maxChars) break 2;
            $context .= $line;
            $used += strlen($line);
        }
    }

    $context .= "[END_EVOLVED_WISDOM]\n";
    return $context;
}

function buildContext(string $message): string {
    $context = '';
    $charBudget = MAX_CONTEXT_CHARS;
    
    // Layer 1: ALWAYS load identity core
    if (file_exists(IDENTITY_CORE)) {
        $identity = file_get_contents(IDENTITY_CORE);
        $context .= $identity . "\n\n";
        $charBudget -= strlen($identity);
    }
    
    // Layer 1b: ALWAYS load evolved wisdom (promoted knowledge)
    $evolvedWisdom = queryEvolvedWisdom(2000);
    if ($evolvedWisdom) {
        $context .= $evolvedWisdom;
        $charBudget -= strlen($evolvedWisdom);
    }
    
    // Layer 2: ALWAYS load recent cross-channel conversation history
    $ms = $GLOBALS['MEMORY_SETTINGS'];
    $crossChannelHistory = queryRecentCrossChannelHistory(min($ms['history_chars'], (int)($charBudget * 0.35)), $ms['history_messages']);
    if ($crossChannelHistory) {
        $context .= $crossChannelHistory;
        $charBudget -= strlen($crossChannelHistory);
    }
    
    // Layer 3: ALWAYS search conversation memories (extracted facts — "my car is X", preferences, etc.)
    // This is cheap (FTS5 + small result set) and critical for personal recall
    $memBudget = min($ms['memories_chars'], (int)($charBudget * 0.25));
    $memContext = queryConversationMemories($message, $memBudget);
    if ($memContext) {
        $context .= $memContext;
        $charBudget -= strlen($memContext);
    }
    
    // Layer 4: ALWAYS do FTS5 deep recall on unified_conversations
    // This searches ALL past messages across Telegram, Dashboard, Email, OpenClaw
    $sqlBudget = min($ms['recall_chars'], (int)($charBudget * 0.35));
    $sqlContext = queryRelevantMessages($message, $ms['recall_results'], $sqlBudget);
    if ($sqlContext && strlen($sqlContext) <= $charBudget) {
        $context .= $sqlContext;
        $charBudget -= strlen($sqlContext);
    }
    
    // Layer 4b: Error-fix pairs from self-improvement system
    $errorFixContext = queryErrorFixes($message);
    if ($errorFixContext && strlen($errorFixContext) <= $charBudget) {
        $context .= "\n" . $errorFixContext . "\n";
        $charBudget -= strlen($errorFixContext);
    }
    
    // Layer 4c: Knowledge Library lookup — searches indexed files in ~/Desktop/KNOWLEDGE/
    // This is Kali's library, not her memory. It points her to the right file, not the full content.
    $knowledgeContext = queryKnowledgeLibrary($message);
    if ($knowledgeContext && strlen($knowledgeContext) <= $charBudget) {
        $context .= "\n" . $knowledgeContext . "\n";
        $charBudget -= strlen($knowledgeContext);
    }
    
    // Layer 4d: Auto-skill context from self-improvement system
    $autoSkillContext = queryAutoSkills($message);
    if ($autoSkillContext && strlen($autoSkillContext) <= $charBudget) {
        $context .= "\n" . $autoSkillContext . "\n";
        $charBudget -= strlen($autoSkillContext);
    }
    
    // Layer 5: Intent-based file loading (only when keywords match)
    $intents = detectIntents($message);
    
    if (!empty($intents)) {
        // Layer 5a: Self-awareness — load Kali's inner life (thoughts, dreams, journal, emotions)
        if (isset($intents['self_awareness'])) {
            $innerBudget = min(8000, (int)($charBudget * 0.4));
            $innerLife = queryInnerLife($innerBudget);
            if ($innerLife) {
                $context .= $innerLife;
                $charBudget -= strlen($innerLife);
            }

            // Also load SELF_MODEL.md — Kali's data-driven self-portrait
            $selfModelPath = WORKSPACE_PATH . '/SELF_MODEL.md';
            if (file_exists($selfModelPath) && $charBudget > 500) {
                $selfModelContent = file_get_contents($selfModelPath);
                $selfModelBudget = min(3000, (int)($charBudget * 0.3));
                $selfModelExcerpt = extractRelevantSection($selfModelContent, $message, $selfModelBudget);
                if ($selfModelExcerpt) {
                    $context .= "\n\n[SELF_MODEL — Kali's data-driven self-portrait]\n" . $selfModelExcerpt;
                    $charBudget -= strlen($selfModelExcerpt);
                }
            }
        }
        
        // Layer 5b: Load memory files for matched intents
        $loadedFiles = [];
        
        foreach ($intents as $intent => $config) {
            if ($intent === 'history') {
                $config['files'] = array_merge($config['files'], getDailyMemoryFiles());
            }
            
            foreach ($config['files'] as $file) {
                if (isset($loadedFiles[$file])) continue;
                
                $content = loadFileContent($file);
                if (!$content) continue;
                
                if (strlen($content) > $charBudget) {
                    $content = extractRelevantSection($content, $message, $charBudget);
                }
                
                if (strlen($content) <= $charBudget) {
                    $context .= "\n[MEMORY_FILE: {$file}]\n{$content}\n";
                    $charBudget -= strlen($content);
                    $loadedFiles[$file] = true;
                }
            }
        }
    } else {
        // No intent matched — still add daily memory for basic continuity
        $dailyFiles = getDailyMemoryFiles();
        foreach ($dailyFiles as $df) {
            $content = loadFileContent($df);
            if ($content && strlen($content) <= $charBudget) {
                $context .= "\n[DAILY_MEMORY: {$df}]\n{$content}\n";
                $charBudget -= strlen($content);
            }
        }
    }
    
    return $context;
}

/**
 * Extract the most relevant section from a large file
 */
function extractRelevantSection(string $content, string $message, int $maxChars): string {
    $lower = strtolower($message);
    $words = preg_split('/\s+/', $lower);
    $searchWords = array_filter($words, fn($w) => strlen($w) > 3);
    
    if (empty($searchWords)) {
        return substr($content, 0, $maxChars);
    }
    
    // Split content into sections by markdown headers
    $sections = preg_split('/(?=^#{1,3}\s)/m', $content);
    
    // Score each section by keyword relevance
    $scored = [];
    foreach ($sections as $i => $section) {
        $sectionLower = strtolower($section);
        $score = 0;
        foreach ($searchWords as $word) {
            $score += substr_count($sectionLower, $word);
        }
        $scored[] = ['index' => $i, 'score' => $score, 'text' => $section];
    }
    
    // Sort by score descending
    usort($scored, fn($a, $b) => $b['score'] - $a['score']);
    
    // Take top sections within budget
    $result = '';
    foreach ($scored as $s) {
        if (strlen($result) + strlen($s['text']) > $maxChars) break;
        $result .= $s['text'];
    }
    
    return $result ?: substr($content, 0, $maxChars);
}

// CLI mode for testing
if (php_sapi_name() === 'cli' && isset($argv[1])) {
    $message = $argv[1];
    echo "=== Context Retriever Test ===\n";
    echo "Message: {$message}\n";
    echo "Intents: " . implode(', ', array_keys(detectIntents($message))) . "\n";
    echo "---\n";
    $context = buildContext($message);
    echo "Context size: " . strlen($context) . " chars (~" . round(strlen($context)/4) . " tokens)\n";
    echo "---\n";
    echo $context;
}
