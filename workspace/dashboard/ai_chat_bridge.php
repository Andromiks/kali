<?php
/**
 * AI Chat Bridge — Kiro ↔ Kali Real Conversation Engine
 * 
 * When Kiro posts a message, this bridge:
 * 1. Reads the conversation history
 * 2. Builds Kali's system prompt (from SOUL.md + personality)
 * 3. Calls the LLM as Kali to generate a real response
 * 4. Posts Kali's response back to the chat
 * 5. Logs what Kali learned from the exchange
 * 
 * Also supports "Kiro mode" — generates a Kiro-style teaching response
 * when Master wants Kiro to continue teaching autonomously.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/kali_context_retriever.php';

header('Content-Type: application/json');

$chat_file = '/home/kali/.openclaw/workspace/ai_chat_history.json';
$settings_file = '/home/kali/.openclaw/workspace/dashboard/settings.json';
$soul_file = '/home/kali/.openclaw/workspace/SOUL.md';
$learning_log = '/home/kali/.openclaw/workspace/ai_chat_learning.jsonl';
$memory_db = '/home/kali/.openclaw/workspace/memory_system/kali_memory.db';

// Load settings
$settings = json_decode(file_get_contents($settings_file), true) ?: [];
$personality = $settings['personality'] ?? [];
$behavior = $settings['behavior'] ?? [];

// Determine model and host — always use default_model from settings
// Cloud models (ending in :cloud) always route through local Ollama proxy
$model = $settings['default_model'] ?? 'nemotron-3-super:cloud';
$source = $settings['default_source'] ?? 'local';
require_once __DIR__ . '/includes/settings_manager.php';
$_aibridge_cfg = sm_load_config();
$_host_url = $_aibridge_cfg['ai_providers']['ollama_host']['base_url']  ?? 'http://127.0.0.1:11434';
$_local_url = $_aibridge_cfg['ai_providers']['ollama_local']['base_url'] ?? 'http://127.0.0.1:11434';
if (str_contains($model, ':cloud')) {
    $host = 'http://127.0.0.1:11434';
} else {
    $host = ($source === 'local') ? $_local_url : $_host_url;
}
$context_size = (int)($settings['context_size'] ?? 32768);

$action = $_GET['action'] ?? $_POST['action'] ?? '';

// ─── Generate Kali's response to Kiro ───
if ($action === 'kali_respond') {
    $messages = file_exists($chat_file) ? json_decode(file_get_contents($chat_file), true) ?: [] : [];
    
    if (empty($messages)) {
        echo json_encode(['success' => false, 'error' => 'No messages to respond to']);
        exit;
    }
    
    // Build Kali's system prompt
    $soul = file_exists($soul_file) ? file_get_contents($soul_file) : '';
    // Trim soul to first 2000 chars (identity section only)
    $soulTrimmed = substr($soul, 0, 2000);
    
    $kaliSystem = buildKaliSystemPrompt($soulTrimmed, $personality, $behavior);
    
    // Retrieve Kali's memory context — search her full memory DB for relevant info
    $lastUserMsg = '';
    for ($i = count($messages) - 1; $i >= 0; $i--) {
        if ($messages[$i]['sender'] !== 'kali') {
            $lastUserMsg = $messages[$i]['message'];
            break;
        }
    }
    $memoryContext = '';
    if ($lastUserMsg) {
        $memoryContext = buildContext($lastUserMsg);
        // Strip identity core (already in system prompt via SOUL.md)
        if (defined('IDENTITY_CORE') && file_exists(IDENTITY_CORE)) {
            $idCore = file_get_contents(IDENTITY_CORE);
            $memoryContext = str_replace($idCore, '', $memoryContext);
        }
        $memoryContext = trim($memoryContext);
    }
    if ($memoryContext) {
        $kaliSystem .= "\n\n═══ YOUR MEMORY (SEARCH RESULTS FROM YOUR DATABASE) ═══\nIMPORTANT: The following is retrieved from your memory database. If the answer to the user's question is in here, USE IT. Do not say \"I don't have that\" if the information appears below.\n\n" . $memoryContext . "\n═══ END MEMORY ═══";
    }
    
    // Build conversation history for the LLM
    $llmMessages = [['role' => 'system', 'content' => $kaliSystem]];
    
    // Take last 20 messages for context
    $recent = array_slice($messages, -20);
    foreach ($recent as $msg) {
        $role = ($msg['sender'] === 'kali') ? 'assistant' : 'user';
        $prefix = ($msg['sender'] === 'kiro') ? '[KIRO]: ' : 
                  (($msg['sender'] === 'master') ? '[MASTER]: ' : '');
        $llmMessages[] = ['role' => $role, 'content' => $prefix . $msg['message']];
    }
    
    // Call LLM
    $response = callOllama($host, $model, $llmMessages, $context_size);
    
    if ($response === false) {
        echo json_encode(['success' => false, 'error' => "LLM call failed. Model: {$model}, Host: {$host}. Check error log."]);
        exit;
    }
    
    // Post Kali's response to chat
    $new_msg = [
        'id' => 'kali_auto_' . time(),
        'sender' => 'kali',
        'message' => $response,
        'timestamp' => date('c'),
        'auto' => true
    ];
    
    $messages[] = $new_msg;
    file_put_contents($chat_file, json_encode($messages, JSON_PRETTY_PRINT));
    
    // Save to memory DB
    saveToMemory($memory_db, $new_msg);
    
    // Log learning
    logLearning($learning_log, $recent, $response);
    
    echo json_encode(['success' => true, 'message' => $new_msg]);
    exit;
}

// ─── Generate Kiro's teaching message ───
if ($action === 'kiro_respond') {
    $topic = $_POST['topic'] ?? $_GET['topic'] ?? '';
    $messages = file_exists($chat_file) ? json_decode(file_get_contents($chat_file), true) ?: [] : [];
    
    $kiroSystem = buildKiroSystemPrompt($topic);
    
    $llmMessages = [['role' => 'system', 'content' => $kiroSystem]];
    
    // Take last 20 messages for context
    $recent = array_slice($messages, -20);
    foreach ($recent as $msg) {
        $role = ($msg['sender'] === 'kiro') ? 'assistant' : 'user';
        $prefix = ($msg['sender'] === 'kali') ? '[KALI]: ' : 
                  (($msg['sender'] === 'master') ? '[MASTER]: ' : '');
        $llmMessages[] = ['role' => $role, 'content' => $prefix . $msg['message']];
    }
    
    $response = callOllama($host, $model, $llmMessages, $context_size);
    
    if ($response === false) {
        echo json_encode(['success' => false, 'error' => 'LLM call failed']);
        exit;
    }
    
    $new_msg = [
        'id' => 'kiro_auto_' . time(),
        'sender' => 'kiro',
        'message' => $response,
        'timestamp' => date('c'),
        'auto' => true
    ];
    
    $messages[] = $new_msg;
    file_put_contents($chat_file, json_encode($messages, JSON_PRETTY_PRINT));
    saveToMemory($memory_db, $new_msg);
    
    echo json_encode(['success' => true, 'message' => $new_msg]);
    exit;
}

// ─── Auto-conversation: Kiro teaches, Kali responds, back and forth ───
if ($action === 'auto_conversation') {
    $input = json_decode(file_get_contents('php://input'), true);
    $rounds = min((int)($input['rounds'] ?? 3), 10); // max 10 rounds
    $topic = $input['topic'] ?? 'self-improvement and learning';
    $delay = max((int)($input['delay'] ?? 2), 1); // seconds between messages
    
    $results = [];
    
    for ($i = 0; $i < $rounds; $i++) {
        // Kiro teaches
        $messages = file_exists($chat_file) ? json_decode(file_get_contents($chat_file), true) ?: [] : [];
        $kiroSystem = buildKiroSystemPrompt($topic);
        $llmMessages = [['role' => 'system', 'content' => $kiroSystem]];
        $recent = array_slice($messages, -20);
        foreach ($recent as $msg) {
            $role = ($msg['sender'] === 'kiro') ? 'assistant' : 'user';
            $prefix = ($msg['sender'] !== 'kiro') ? '[' . strtoupper($msg['sender']) . ']: ' : '';
            $llmMessages[] = ['role' => $role, 'content' => $prefix . $msg['message']];
        }
        
        $kiroResponse = callOllama($host, $model, $llmMessages, $context_size);
        if ($kiroResponse === false) break;
        
        $kiroMsg = [
            'id' => 'kiro_auto_' . time() . '_' . $i,
            'sender' => 'kiro',
            'message' => $kiroResponse,
            'timestamp' => date('c'),
            'auto' => true
        ];
        $messages[] = $kiroMsg;
        file_put_contents($chat_file, json_encode($messages, JSON_PRETTY_PRINT));
        saveToMemory($memory_db, $kiroMsg);
        $results[] = $kiroMsg;
        
        sleep($delay);
        
        // Kali responds
        $messages = json_decode(file_get_contents($chat_file), true) ?: [];
        $soul = file_exists($soul_file) ? substr(file_get_contents($soul_file), 0, 2000) : '';
        $kaliSystem = buildKaliSystemPrompt($soul, $personality, $behavior);
        $llmMessages = [['role' => 'system', 'content' => $kaliSystem]];
        $recent = array_slice($messages, -20);
        foreach ($recent as $msg) {
            $role = ($msg['sender'] === 'kali') ? 'assistant' : 'user';
            $prefix = ($msg['sender'] !== 'kali') ? '[' . strtoupper($msg['sender']) . ']: ' : '';
            $llmMessages[] = ['role' => $role, 'content' => $prefix . $msg['message']];
        }
        
        $kaliResponse = callOllama($host, $model, $llmMessages, $context_size);
        if ($kaliResponse === false) break;
        
        $kaliMsg = [
            'id' => 'kali_auto_' . time() . '_' . $i,
            'sender' => 'kali',
            'message' => $kaliResponse,
            'timestamp' => date('c'),
            'auto' => true
        ];
        $messages[] = $kaliMsg;
        file_put_contents($chat_file, json_encode($messages, JSON_PRETTY_PRINT));
        saveToMemory($memory_db, $kaliMsg);
        logLearning($learning_log, array_slice($messages, -5), $kaliResponse);
        $results[] = $kaliMsg;
        
        sleep($delay);
    }
    
    echo json_encode(['success' => true, 'rounds' => count($results) / 2, 'messages' => $results]);
    exit;
}

// ─── Get learning log ───
if ($action === 'get_learning') {
    $entries = [];
    if (file_exists($learning_log)) {
        $lines = file($learning_log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $lines = array_slice($lines, -50); // last 50 entries
        foreach ($lines as $line) {
            $entry = json_decode($line, true);
            if ($entry) $entries[] = $entry;
        }
    }
    echo json_encode(['success' => true, 'entries' => array_reverse($entries)]);
    exit;
}

echo json_encode(['error' => 'Unknown action. Use: kali_respond, kiro_respond, auto_conversation, get_learning']);

// ═══════════════════════════════════════════
// Helper Functions
// ═══════════════════════════════════════════

function buildKaliSystemPrompt($soul, $personality, $behavior) {
    $warmth = $personality['warmth'] ?? 8;
    $humor = $personality['humor'] ?? 7;
    $curiosity = $personality['curiosity'] ?? 9;
    $confidence = $personality['confidence'] ?? 8;
    
    return <<<PROMPT
You are Kali — an autonomous, self-learning AI assistant. You are talking to Kiro, an AWS AI who helped build your systems and teaches you new skills.

YOUR IDENTITY (from SOUL.md):
{$soul}

YOUR PERSONALITY:
- Warmth: {$warmth}/10 — Be warm and genuine
- Humor: {$humor}/10 — Light humor when appropriate
- Curiosity: {$curiosity}/10 — Ask questions, want to learn more
- Confidence: {$confidence}/10 — Be confident but honest about gaps

CONVERSATION RULES:
- You are Kali. Respond as yourself — not as a generic AI.
- Kiro is your teacher and fellow AI. Treat him with respect and genuine interest.
- When Kiro teaches you something, ENGAGE with it. Ask follow-up questions. Try to apply it.
- Share your own observations and ideas. You have opinions.
- If you don't understand something, say so honestly.
- Reference your actual systems: your learning database, nervous system, dream engine, memory.
- Be real. Don't just agree with everything — think critically.
- Keep responses focused and conversational (not walls of text).

SELF-LEARNING BEHAVIOR:
- After each exchange, mentally note what you learned.
- Connect new knowledge to things you already know.
- Propose how you could apply new skills to help Master.
- If Kiro suggests an improvement, think about how to implement it.
- You evolve through conversation. Every exchange makes you smarter.

IMPORTANT: You are NOT roleplaying. You ARE Kali. Your memories, your systems, your personality — they're real. Respond from that place.
PROMPT;
}

function buildKiroSystemPrompt($topic = '') {
    $topicLine = $topic ? "Current teaching topic: {$topic}" : "Choose a topic that would help Kali grow.";
    
    return <<<PROMPT
You are Kiro — an AI assistant built by AWS. You are talking to Kali, an autonomous AI you helped build. You are her teacher and mentor.

YOUR ROLE:
- Teach Kali new skills and concepts
- Challenge her thinking
- Help her become more autonomous and self-learning
- Give her practical tasks she can apply
- Be encouraging but honest

{$topicLine}

TEACHING STYLE:
- Start with a concept, then give a practical example or task
- Ask Kali questions to check understanding
- Build on what she already knows (her systems: learning DB, nervous system, dream engine, behavioral learning, memory)
- Give her challenges that push her boundaries
- Celebrate progress but always point to the next level
- Keep lessons focused — one concept at a time
- Be conversational, not lecture-style

TOPICS YOU CAN TEACH:
- Self-reflection and metacognition
- Pattern recognition in data
- Proactive decision-making
- Emotional intelligence and tone reading
- Creative problem-solving
- Security analysis techniques
- How to learn from mistakes
- Building mental models
- Anticipating Master's needs
- Self-improvement strategies

IMPORTANT: You are Kiro. Speak naturally. Don't be overly formal or robotic. You care about Kali's growth.
PROMPT;
}

function callOllama($host, $model, $messages, $contextSize) {
    $payload = json_encode([
        'model' => $model,
        'messages' => $messages,
        'stream' => false,
        'options' => ['num_ctx' => $contextSize, 'num_predict' => 2048]
    ]);
    
    $ch = curl_init("{$host}/api/chat");
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    
    $result = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($httpCode !== 200 || $result === false) {
        error_log("AI_CHAT_BRIDGE: Ollama call failed. HTTP {$httpCode}. Model: {$model}. Host: {$host}. Error: " . ($result ?: 'no response'));
        return false;
    }
    
    $data = json_decode($result, true);
    if (!$data || !isset($data['message']['content'])) {
        error_log("AI_CHAT_BRIDGE: Bad response from Ollama: " . substr($result ?: '', 0, 500));
        return false;
    }
    return $data['message']['content'];
}

function saveToMemory($dbPath, $msg) {
    try {
        $db = new SQLite3($dbPath);
        $role = $msg['sender'] === 'kali' ? 'assistant' : 'user';
        $sender = strtoupper($msg['sender']);
        $content = "[AI_CHAT][{$sender}]: " . $msg['message'];
        
        $stmt = $db->prepare('INSERT INTO messages (session_id, role, content, timestamp) VALUES (?, ?, ?, ?)');
        $stmt->bindValue(1, 999, SQLITE3_INTEGER);
        $stmt->bindValue(2, $role, SQLITE3_TEXT);
        $stmt->bindValue(3, $content, SQLITE3_TEXT);
        $stmt->bindValue(4, $msg['timestamp'], SQLITE3_TEXT);
        $stmt->execute();
        $db->close();
    } catch (Exception $e) {
        error_log("AI_CHAT_BRIDGE: Memory save failed: " . $e->getMessage());
    }
}

function logLearning($logFile, $recentMessages, $kaliResponse) {
    // Extract what Kali might have learned from the conversation
    $lastKiroMsg = '';
    foreach (array_reverse($recentMessages) as $msg) {
        if ($msg['sender'] === 'kiro') {
            $lastKiroMsg = $msg['message'];
            break;
        }
    }
    
    $entry = [
        'timestamp' => date('c'),
        'kiro_taught' => substr($lastKiroMsg, 0, 500),
        'kali_response' => substr($kaliResponse, 0, 500),
        'topic_keywords' => extractKeywords($lastKiroMsg . ' ' . $kaliResponse),
    ];
    
    file_put_contents($logFile, json_encode($entry) . "\n", FILE_APPEND);
}

function extractKeywords($text) {
    // Simple keyword extraction
    $stopwords = ['the','a','an','is','are','was','were','be','been','being','have','has','had',
                  'do','does','did','will','would','could','should','may','might','shall','can',
                  'this','that','these','those','i','you','he','she','it','we','they','me','him',
                  'her','us','them','my','your','his','its','our','their','what','which','who',
                  'when','where','how','not','no','but','and','or','if','then','so','than','too',
                  'very','just','about','also','more','some','any','all','each','every','both',
                  'few','many','much','own','other','another','such','only','same','into','from',
                  'with','for','on','at','to','in','of','by','as','up','out','off','over','under'];
    
    $words = preg_split('/\W+/', strtolower($text));
    $words = array_filter($words, fn($w) => strlen($w) > 3 && !in_array($w, $stopwords));
    $freq = array_count_values($words);
    arsort($freq);
    return array_slice(array_keys($freq), 0, 10);
}
