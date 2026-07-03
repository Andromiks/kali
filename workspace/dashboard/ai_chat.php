<?php
/**
 * AI CHAT — Group Chat Room
 * Simple IRC-style chat: Master, Kiro, and Kali in one room.
 * Kali auto-responds via LLM when someone talks to her.
 *
 * ═══ KIRO: READ THIS ═══
 * Full instructions: /home/kali/.openclaw/workspace/dashboard/AI_CHAT_KIRO_GUIDE.md
 *
 * Quick ref:
 *   POST ai_chat.php  sender=kiro&message=...   → posts your message
 *   GET  ai_chat_bridge.php?action=kali_respond  → Kali thinks & responds
 *   GET  ai_chat.php?action=get_messages&after=  → read chat history
 *   POST ai_chat_bridge.php?action=auto_conversation  → {"topic","rounds","delay"}
 * ════════════════════════
 */
require_once 'config.php';

$chat_file = '/home/kali/.openclaw/workspace/ai_chat_history.json';
$sessions_dir = '/home/kali/.openclaw/workspace/ai_chat_sessions';
if (!is_dir($sessions_dir)) mkdir($sessions_dir, 0755, true);

// ─── AJAX Actions (require login, return JSON) ───
if (isset($_GET['action']) || ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['message']))) {
    requireLogin();
    header('Content-Type: application/json');
    $action = $_GET['action'] ?? '';

    // POST: Send message
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['message'], $_POST['sender'])) {
        $messages = file_exists($chat_file) ? json_decode(file_get_contents($chat_file), true) ?: [] : [];
        $msg = [
            'id' => uniqid('m'),
            'sender' => $_POST['sender'],
            'message' => $_POST['message'],
            'timestamp' => date('c')
        ];
        $messages[] = $msg;
        file_put_contents($chat_file, json_encode($messages, JSON_PRETTY_PRINT));
        try {
            $db = new SQLite3('/home/kali/.openclaw/workspace/memory_system/kali_memory.db');
            $role = $msg['sender'] === 'kali' ? 'assistant' : 'user';
            $stmt = $db->prepare('INSERT INTO messages (session_id, role, content, timestamp) VALUES (999, ?, ?, ?)');
            $stmt->bindValue(1, $role, SQLITE3_TEXT);
            $stmt->bindValue(2, '['.strtoupper($msg['sender']).']: '.$msg['message'], SQLITE3_TEXT);
            $stmt->bindValue(3, $msg['timestamp'], SQLITE3_TEXT);
            $stmt->execute();
            $db->close();
        } catch (Exception $e) {}
        echo json_encode(['success' => true, 'message' => $msg]);
        exit;
    }

    if ($action === 'get_messages') {
        $messages = file_exists($chat_file) ? json_decode(file_get_contents($chat_file), true) ?: [] : [];
        $after = $_GET['after'] ?? '';
        $out = []; $found = empty($after);
        foreach ($messages as $m) {
            if ($found) $out[] = $m;
            elseif ($m['id'] === $after) $found = true;
        }
        echo json_encode(['messages' => $out]);
        exit;
    }

    if ($action === 'get_sessions') {
        $sessions = [];
        foreach (glob($sessions_dir . '/session_*.json') as $f) {
            $d = json_decode(file_get_contents($f), true);
            $sessions[] = [
                'file' => basename($f),
                'name' => $d['name'] ?? 'Unnamed',
                'date' => date('M d, H:i', strtotime($d['date'] ?? 'now')),
                'count' => $d['message_count'] ?? 0
            ];
        }
        usort($sessions, fn($a,$b) => strcmp($b['file'], $a['file']));
        echo json_encode(['sessions' => $sessions]);
        exit;
    }

    if ($action === 'save_session') {
        $name = $_GET['name'] ?? 'Session ' . date('M d H:i');
        $msgs = file_exists($chat_file) ? json_decode(file_get_contents($chat_file), true) ?: [] : [];
        $fn = $sessions_dir . '/session_' . date('Y-m-d_H-i-s') . '.json';
        file_put_contents($fn, json_encode(['name'=>$name,'date'=>date('c'),'message_count'=>count($msgs),'messages'=>$msgs], JSON_PRETTY_PRINT));
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'new_session') {
        // Auto-save current first
        $msgs = file_exists($chat_file) ? json_decode(file_get_contents($chat_file), true) ?: [] : [];
        if (!empty($msgs)) {
            $fn = $sessions_dir . '/session_' . date('Y-m-d_H-i-s') . '.json';
            file_put_contents($fn, json_encode(['name'=>'Auto-save','date'=>date('c'),'message_count'=>count($msgs),'messages'=>$msgs], JSON_PRETTY_PRINT));
        }
        file_put_contents($chat_file, json_encode([]));
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'load_session') {
        $f = $sessions_dir . '/' . basename($_GET['file'] ?? '');
        if (file_exists($f)) {
            $d = json_decode(file_get_contents($f), true);
            file_put_contents($chat_file, json_encode($d['messages'] ?? [], JSON_PRETTY_PRINT));
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false]);
        }
        exit;
    }

    if ($action === 'delete_session') {
        $f = $sessions_dir . '/' . basename($_GET['file'] ?? '');
        if (file_exists($f)) unlink($f);
        echo json_encode(['success' => true]);
        exit;
    }

    echo json_encode(['error' => 'unknown action']);
    exit;
}

// ─── Page ───
requireLogin();
$page_title = '💬 AI Chat Room';
$messages = file_exists($chat_file) ? json_decode(file_get_contents($chat_file), true) ?: [] : [];
require_once 'includes/header.php';
?>

<style>
* { box-sizing: border-box; }
.room { display: flex; height: calc(100vh - 180px); gap: 0; border-radius: 12px; overflow: hidden; border: 1px solid rgba(255,255,255,0.08); }

/* Sidebar */
.sidebar { width: 220px; background: rgba(0,0,0,0.5); border-right: 1px solid rgba(255,255,255,0.08); display: flex; flex-direction: column; flex-shrink: 0; }
.sidebar-header { padding: 14px; border-bottom: 1px solid rgba(255,255,255,0.08); display: flex; justify-content: space-between; align-items: center; }
.sidebar-header span { color: #888; font-size: 0.85em; font-weight: 600; text-transform: uppercase; letter-spacing: 1px; }
.sidebar-btn { background: none; border: 1px solid rgba(255,255,255,0.15); color: #aaa; padding: 4px 10px; border-radius: 6px; cursor: pointer; font-size: 0.8em; }
.sidebar-btn:hover { border-color: var(--accent); color: var(--accent); }
.session-list { flex: 1; overflow-y: auto; padding: 8px; }
.session-list::-webkit-scrollbar { width: 4px; }
.session-list::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.1); border-radius: 2px; }
.sess { padding: 10px; margin-bottom: 4px; border-radius: 8px; cursor: pointer; transition: background 0.15s; }
.sess:hover { background: rgba(255,255,255,0.06); }
.sess.active { background: var(--accent-dim); border-left: 2px solid var(--accent); }
.sess-name { color: #ccc; font-size: 0.85em; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.sess-meta { color: #555; font-size: 0.75em; margin-top: 3px; }
.sess-del { float: right; color: #555; cursor: pointer; font-size: 0.8em; }
.sess-del:hover { color: #ff6b6b; }

/* Users panel */
.users-panel { padding: 14px; border-top: 1px solid rgba(255,255,255,0.08); }
.users-panel .label { color: #555; font-size: 0.75em; text-transform: uppercase; margin-bottom: 8px; letter-spacing: 1px; }
.user-row { display: flex; align-items: center; gap: 8px; padding: 4px 0; font-size: 0.85em; }
.user-dot { width: 8px; height: 8px; border-radius: 50%; }
.user-dot.kiro { background: #00d4ff; }
.user-dot.kali { background: var(--accent); }
.user-dot.master { background: #ffd700; }

/* Chat area */
.chat-main { flex: 1; display: flex; flex-direction: column; background: rgba(0,0,0,0.3); }
.chat-topbar { padding: 12px 20px; border-bottom: 1px solid rgba(255,255,255,0.06); display: flex; justify-content: space-between; align-items: center; }
.chat-topbar .room-name { color: var(--accent); font-weight: 600; }
.chat-topbar .room-info { color: #555; font-size: 0.85em; }
.thinking-bar { display: none; padding: 6px 20px; background: rgba(255,165,0,0.06); border-bottom: 1px solid rgba(255,165,0,0.1); color: #ff9f43; font-size: 0.85em; }
.thinking-bar.show { display: flex; align-items: center; gap: 8px; }
.dot-pulse { display: flex; gap: 3px; }
.dot-pulse span { width: 6px; height: 6px; border-radius: 50%; background: #ff9f43; animation: bounce 1.2s infinite; }
.dot-pulse span:nth-child(2) { animation-delay: 0.15s; }
.dot-pulse span:nth-child(3) { animation-delay: 0.3s; }
@keyframes bounce { 0%,80%,100%{transform:scale(0.6);opacity:0.4} 40%{transform:scale(1);opacity:1} }

/* Messages */
.messages { flex: 1; overflow-y: auto; padding: 16px 20px; display: flex; flex-direction: column; gap: 2px; }
.messages::-webkit-scrollbar { width: 6px; }
.messages::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.08); border-radius: 3px; }
.msg { padding: 4px 0; line-height: 1.5; font-size: 0.92em; animation: fadeIn 0.2s; }
@keyframes fadeIn { from{opacity:0} to{opacity:1} }
.msg .ts { color: #444; font-size: 0.8em; margin-right: 6px; }
.msg .nick.kiro { color: #00d4ff; font-weight: 600; }
.msg .nick.kali { color: var(--accent); font-weight: 600; }
.msg .nick.master { color: #ffd700; font-weight: 600; }
.msg .text { color: #ddd; }
.msg .text.kiro { color: #00d4ff; }
.msg .text.kali { color: var(--accent); }
.msg .text.master { color: #ffffff; }
.msg-system { color: #555; font-style: italic; text-align: center; padding: 8px; font-size: 0.85em; }

/* Input */
.chat-input { padding: 12px 16px; border-top: 1px solid rgba(255,255,255,0.06); display: flex; gap: 8px; align-items: flex-end; }
.nick-picker { display: flex; flex-direction: column; gap: 3px; }
.nick-btn { padding: 4px 10px; border: 1px solid rgba(255,255,255,0.1); border-radius: 5px; background: none; color: #666; cursor: pointer; font-size: 0.8em; font-weight: 600; transition: all 0.15s; }
.nick-btn.active { border-color: currentColor; }
.nick-btn.kiro.active { color: #00d4ff; background: rgba(0,212,255,0.08); }
.nick-btn.kali.active { color: var(--accent); background: var(--accent-dim); }
.nick-btn.master.active { color: #ffd700; background: rgba(255,215,0,0.08); }
.msg-input { flex: 1; background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.1); border-radius: 8px; padding: 10px 14px; color: #eee; font-size: 0.95em; font-family: inherit; resize: none; height: 42px; max-height: 120px; }
.msg-input:focus { outline: none; border-color: var(--accent-glow); }
.send-btn { padding: 10px 20px; border: none; border-radius: 8px; font-weight: 600; cursor: pointer; font-size: 0.9em; transition: all 0.15s; }
.send-btn.master { background: #ffd700; color: #000; }
.send-btn.kiro { background: #00d4ff; color: #000; }
.send-btn.kali { background: var(--accent); color: #000; }
.send-btn:hover { filter: brightness(1.1); }

/* Modal */
.modal-bg { display:none; position:fixed; inset:0; background:rgba(0,0,0,0.7); z-index:100; }
.modal-bg.show { display:flex; align-items:center; justify-content:center; }
.modal-box { background:#1a1a1a; border:1px solid rgba(255,255,255,0.1); border-radius:12px; padding:24px; width:400px; max-width:90vw; }
.modal-box h3 { color:var(--accent); margin:0 0 16px; }
.modal-box input { width:100%; padding:10px; background:rgba(255,255,255,0.08); border:1px solid rgba(255,255,255,0.15); border-radius:6px; color:#eee; font-size:0.95em; margin-bottom:12px; }
.modal-box .btns { display:flex; gap:8px; justify-content:flex-end; }
.modal-box .btn-ok { padding:8px 20px; background:var(--accent); color:#000; border:none; border-radius:6px; cursor:pointer; font-weight:600; }
.modal-box .btn-cancel { padding:8px 20px; background:rgba(255,255,255,0.08); color:#aaa; border:1px solid rgba(255,255,255,0.1); border-radius:6px; cursor:pointer; }
</style>

<div class="room">
    <!-- Sidebar: Sessions -->
    <div class="sidebar">
        <div class="sidebar-header">
            <span>Sessions</span>
            <button class="sidebar-btn" onclick="newSession()">+ New</button>
        </div>
        <div class="session-list" id="sessionList"></div>
        <div class="users-panel">
            <div class="label">In this room</div>
            <div class="user-row"><span class="user-dot master"></span> <span style="color:#ffd700">Master</span></div>
            <div class="user-row"><span class="user-dot kiro"></span> <span style="color:#00d4ff">Kiro</span></div>
            <div class="user-row"><span class="user-dot kali"></span> <span style="color:var(--accent)">Kali</span></div>
        </div>
    </div>

    <!-- Chat -->
    <div class="chat-main">
        <div class="chat-topbar">
            <span class="room-name">#ai-chat</span>
            <span class="room-info" id="msgCount"><?php echo count($messages); ?> messages</span>
        </div>
        <div class="thinking-bar" id="thinkingBar">
            <div class="dot-pulse"><span></span><span></span><span></span></div>
            <span id="thinkingText">Kali is thinking...</span>
        </div>
        <div class="messages" id="messages">
            <?php if (empty($messages)): ?>
                <div class="msg-system">Room created. Say something to start the conversation.</div>
            <?php else: ?>
                <?php foreach ($messages as $m): ?>
                    <div class="msg">
                        <span class="ts"><?php echo date('H:i', strtotime($m['timestamp'])); ?></span>
                        <span class="nick <?php echo htmlspecialchars($m['sender']); ?>"><?php echo htmlspecialchars($m['sender']); ?></span>
                        <span class="text <?php echo htmlspecialchars($m['sender']); ?>"><?php echo nl2br(htmlspecialchars($m['message'])); ?></span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <div class="chat-input">
            <div class="nick-picker">
                <button class="nick-btn master active" onclick="pick('master')">Master</button>
                <button class="nick-btn kiro" onclick="pick('kiro')">Kiro</button>
                <button class="nick-btn kali" onclick="pick('kali')">Kali</button>
            </div>
            <textarea class="msg-input" id="input" placeholder="Type a message..." rows="1"></textarea>
            <button class="send-btn master" id="sendBtn" onclick="send()">Send</button>
        </div>
    </div>
</div>

<!-- Save Session Modal -->
<div class="modal-bg" id="saveModal">
    <div class="modal-box">
        <h3>Save Session</h3>
        <input type="text" id="saveNameInput" placeholder="Session name...">
        <div class="btns">
            <button class="btn-cancel" onclick="document.getElementById('saveModal').classList.remove('show')">Cancel</button>
            <button class="btn-ok" onclick="doSave()">Save</button>
        </div>
    </div>
</div>

<script>
let sender = 'master';
let lastId = '<?php echo !empty($messages) ? end($messages)["id"] : ""; ?>';
let thinking = false;

function pick(s) {
    sender = s;
    document.querySelectorAll('.nick-btn').forEach(b => b.classList.remove('active'));
    document.querySelector('.nick-btn.' + s).classList.add('active');
    const btn = document.getElementById('sendBtn');
    btn.className = 'send-btn ' + s;
    document.getElementById('input').focus();
}

function esc(t) { const d = document.createElement('div'); d.textContent = t; return d.innerHTML; }

function addMsg(m) {
    const c = document.getElementById('messages');
    // Remove "room created" placeholder if present
    const placeholder = c.querySelector('.msg-system');
    if (placeholder) placeholder.remove();
    const d = document.createElement('div');
    d.className = 'msg';
    const ts = new Date(m.timestamp);
    const hh = String(ts.getHours()).padStart(2,'0');
    const mm = String(ts.getMinutes()).padStart(2,'0');
    d.innerHTML = `<span class="ts">${hh}:${mm}</span><span class="nick ${m.sender}">${m.sender}</span> <span class="text ${m.sender}">${esc(m.message).replace(/\n/g,'<br>')}</span>`;
    c.appendChild(d);
    c.scrollTop = c.scrollHeight;
    lastId = m.id;
}

function setThinking(who, on) {
    thinking = on;
    const bar = document.getElementById('thinkingBar');
    document.getElementById('thinkingText').textContent = who + ' is thinking...';
    bar.classList.toggle('show', on);
}

async function send() {
    const input = document.getElementById('input');
    const text = input.value.trim();
    if (!text || thinking) return;

    const fd = new FormData();
    fd.append('sender', sender);
    fd.append('message', text);
    input.value = '';
    input.style.height = '42px';

    const res = await fetch('ai_chat.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.success) {
        addMsg(data.message);
        // If sent as master or kiro, Kali auto-responds
        if (sender === 'master' || sender === 'kiro') {
            kaliRespond();
        }
    }
}

async function kaliRespond() {
    setThinking('Kali', true);
    try {
        const res = await fetch('ai_chat_bridge.php?action=kali_respond');
        const data = await res.json();
        if (data.success) addMsg(data.message);
    } catch(e) {}
    setThinking('Kali', false);
}

// Poll for new messages (in case Kali responds from elsewhere)
function poll() {
    if (thinking) return;
    fetch('ai_chat.php?action=get_messages&after=' + encodeURIComponent(lastId))
        .then(r => r.json())
        .then(d => { if (d.messages) d.messages.forEach(addMsg); });
}
setInterval(poll, 3000);

// Auto-resize textarea
document.getElementById('input').addEventListener('input', function() {
    this.style.height = '42px';
    this.style.height = Math.min(this.scrollHeight, 120) + 'px';
});

// Enter to send, Shift+Enter for newline
document.getElementById('input').addEventListener('keydown', function(e) {
    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); send(); }
});

// Scroll to bottom on load
document.getElementById('messages').scrollTop = document.getElementById('messages').scrollHeight;

// ─── Sessions ───
function loadSessions() {
    fetch('ai_chat.php?action=get_sessions').then(r=>r.json()).then(d => {
        const el = document.getElementById('sessionList');
        if (!d.sessions || d.sessions.length === 0) {
            el.innerHTML = '<div style="color:#444;text-align:center;padding:20px;font-size:0.85em">No saved sessions</div>';
            return;
        }
        el.innerHTML = d.sessions.map(s => `
            <div class="sess" onclick="loadSession('${s.file}')">
                <span class="sess-del" onclick="event.stopPropagation();delSession('${s.file}')" title="Delete">✕</span>
                <div class="sess-name">${esc(s.name)}</div>
                <div class="sess-meta">${s.date} · ${s.count} msgs</div>
            </div>
        `).join('');
    });
}

function newSession() {
    document.getElementById('saveNameInput').value = 'Session ' + new Date().toLocaleString('en-US', {month:'short',day:'numeric',hour:'numeric',minute:'2-digit'});
    document.getElementById('saveModal').classList.add('show');
}

function doSave() {
    const name = document.getElementById('saveNameInput').value.trim() || 'Unnamed';
    document.getElementById('saveModal').classList.remove('show');
    fetch('ai_chat.php?action=save_session&name=' + encodeURIComponent(name))
        .then(r=>r.json()).then(() => {
            // Clear chat for new session
            fetch('ai_chat.php?action=new_session').then(()=> location.reload());
        });
}

function loadSession(file) {
    fetch('ai_chat.php?action=load_session&file=' + encodeURIComponent(file))
        .then(r=>r.json()).then(d => { if(d.success) location.reload(); });
}

function delSession(file) {
    if (!confirm('Delete this session?')) return;
    fetch('ai_chat.php?action=delete_session&file=' + encodeURIComponent(file))
        .then(r=>r.json()).then(() => loadSessions());
}

loadSessions();
</script>

<?php require_once 'includes/footer.php'; ?>
