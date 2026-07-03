<?php
require_once 'config.php';
require_once 'ChatSessionManager.php';
requireLogin();

$sessionManager = new ChatSessionManager();

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $action = $_POST['action'] ?? '';
    switch ($action) {
        case 'create_session':
            $title = $_POST['title'] ?? null;
            $session_id = $sessionManager->createSession($title);
            echo json_encode(['success' => true, 'session_id' => $session_id]);
            break;
        case 'delete_session':
            $session_id = $_POST['session_id'] ?? '';
            $success = $sessionManager->deleteSession($session_id);
            echo json_encode(['success' => $success]);
            break;
        case 'rename_session':
            $session_id = $_POST['session_id'] ?? '';
            $new_title = $_POST['title'] ?? '';
            $success = $sessionManager->renameSession($session_id, $new_title);
            echo json_encode(['success' => $success]);
            break;
        default:
            echo json_encode(['success' => false, 'error' => 'Invalid action']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['api'])) {
    header('Content-Type: application/json');
    switch ($_GET['api']) {
        case 'sessions':
            $sessions = $sessionManager->getAllSessions();
            echo json_encode(['sessions' => $sessions]);
            break;
        case 'session':
            $session_id = $_GET['session_id'] ?? '';
            $session = $sessionManager->getSession($session_id);
            echo json_encode(['session' => $session]);
            break;
        default:
            echo json_encode(['error' => 'Invalid API endpoint']);
    }
    exit;
}

$page_title = '🗂️ Chat Sessions';
require_once 'includes/header.php';
?>

<style>
.sess-toolbar {
    display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
    padding: 12px 16px; margin-bottom: 14px;
    background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius);
}
.sess-toolbar h2 { margin: 0; font-size: 1rem; font-weight: 600; color: var(--accent); flex-shrink: 0; }
.sess-toolbar .spacer { flex: 1; }
.sess-filter {
    padding: 7px 12px; border: 1px solid var(--border); border-radius: var(--radius-sm);
    font-size: 0.82rem; background: var(--bg-input); color: var(--text-primary); outline: none;
    transition: border-color var(--transition);
}
.sess-filter:focus { border-color: var(--accent); }
.sess-search { width: 200px; }

.sess-table { width: 100%; border-collapse: collapse; }
.sess-table th {
    text-align: left; padding: 10px 14px; font-size: 0.72rem; font-weight: 600;
    color: var(--accent); text-transform: uppercase; letter-spacing: 0.04em;
    border-bottom: 1px solid var(--border); background: var(--bg-secondary);
}
.sess-table td {
    padding: 10px 14px; font-size: 0.85rem; color: var(--text-secondary);
    border-bottom: 1px solid var(--border);
}
.sess-table tr { cursor: pointer; transition: background 0.1s; }
.sess-table tbody tr:hover { background: var(--accent-dim); }
.sess-table .title-cell { font-weight: 500; max-width: 350px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--text-primary); }
.sess-table .date-cell { font-size: 0.78rem; color: var(--text-muted); white-space: nowrap; font-family: var(--mono); }
.sess-table .count-cell {
    display: inline-flex; align-items: center; justify-content: center;
    background: var(--blue-dim); color: var(--blue); padding: 2px 10px;
    border-radius: 12px; font-size: 0.75rem; font-weight: 600; min-width: 24px;
}
.sess-table .actions-cell { display: flex; gap: 4px; }
.act-btn {
    padding: 4px 8px; border: 1px solid var(--border); border-radius: 4px;
    font-size: 0.72rem; cursor: pointer; background: var(--bg-card); color: var(--text-muted);
    transition: all 0.15s; line-height: 1;
}
.act-btn:hover { background: var(--bg-secondary); color: var(--text-primary); border-color: rgba(255,255,255,0.15); }
.act-btn.del:hover { background: var(--red-dim); color: var(--red); border-color: rgba(255,68,68,0.3); }

.sess-empty { text-align: center; padding: 40px; color: var(--text-muted); font-size: 0.9rem; }
.sess-stats { font-size: 0.75rem; color: var(--text-muted); padding: 8px 14px; }
.table-wrap { border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; background: var(--bg-card); }
.table-scroll { max-height: calc(100vh - 320px); overflow-y: auto; }
</style>

<div style="max-width: 1100px; margin: 0 auto;">
    <div class="sess-toolbar">
        <h2>💬 Sessions</h2>
        <div class="spacer"></div>
        <input type="text" class="sess-filter sess-search" id="searchInput" placeholder="Search..." oninput="filterSessions()">
        <input type="date" class="sess-filter" id="dateFrom" onchange="filterSessions()" title="From date">
        <span class="text-xs text-muted">to</span>
        <input type="date" class="sess-filter" id="dateTo" onchange="filterSessions()" title="To date">
        <button class="btn btn-sm btn-outline" onclick="clearFilters()">Clear</button>
        <button class="btn btn-sm" onclick="createNewSession()">+ New</button>
    </div>

    <div class="table-wrap">
        <div class="table-scroll">
            <table class="sess-table">
                <thead>
                    <tr>
                        <th style="width:40%">Title</th>
                        <th>Created</th>
                        <th>Updated</th>
                        <th>Msgs</th>
                        <th style="width:100px">Actions</th>
                    </tr>
                </thead>
                <tbody id="sessionsBody"></tbody>
            </table>
        </div>
        <div id="emptyState" class="sess-empty" style="display:none;">No sessions found</div>
    </div>
    <div class="sess-stats" id="statsBar"></div>
</div>

<script>
let allSessions = [];

function loadSessions() {
    fetch('chat_sessions.php?api=sessions')
        .then(r => r.json())
        .then(data => {
            allSessions = (data.sessions || []).sort((a, b) => new Date(b.updated_at) - new Date(a.updated_at));
            filterSessions();
        })
        .catch(err => console.error('Error:', err));
}

function filterSessions() {
    const search = document.getElementById('searchInput').value.toLowerCase();
    const from = document.getElementById('dateFrom').value;
    const to = document.getElementById('dateTo').value;
    let filtered = allSessions.filter(s => {
        if (search && !s.title.toLowerCase().includes(search)) return false;
        const created = s.created_at.split(' ')[0];
        if (from && created < from) return false;
        if (to && created > to) return false;
        return true;
    });
    displaySessions(filtered);
}

function clearFilters() {
    document.getElementById('searchInput').value = '';
    document.getElementById('dateFrom').value = '';
    document.getElementById('dateTo').value = '';
    filterSessions();
}

function displaySessions(sessions) {
    const body = document.getElementById('sessionsBody');
    const empty = document.getElementById('emptyState');
    const stats = document.getElementById('statsBar');
    if (sessions.length === 0) { body.innerHTML = ''; empty.style.display = 'block'; stats.textContent = ''; return; }
    empty.style.display = 'none';
    const totalMsgs = sessions.reduce((sum, s) => sum + (s.message_count || 0), 0);
    stats.textContent = `${sessions.length} session${sessions.length !== 1 ? 's' : ''} · ${totalMsgs} total messages`;
    body.innerHTML = sessions.map(s => `
        <tr onclick="openSession('${s.id}')">
            <td class="title-cell" title="${esc(s.title)}">${esc(s.title)}</td>
            <td class="date-cell">${fmtDate(s.created_at)}</td>
            <td class="date-cell">${fmtDate(s.updated_at)}</td>
            <td><span class="count-cell">${s.message_count || 0}</span></td>
            <td onclick="event.stopPropagation()"><div class="actions-cell">
                <button class="act-btn" onclick="renameSession('${s.id}','${esc(s.title)}')">✏️</button>
                <button class="act-btn del" onclick="deleteSession('${s.id}')">🗑️</button>
            </div></td>
        </tr>
    `).join('');
}

async function createNewSession() {
    const { value: title } = await Swal.fire({ title: 'New Session', input: 'text', inputPlaceholder: 'Session title (optional)', showCancelButton: true, confirmButtonText: 'Create', confirmButtonColor: 'var(--accent)', background: '#1a1f2e', color: '#e5e7eb' });
    if (title === undefined) return;
    const fd = new FormData(); fd.append('action', 'create_session'); if (title) fd.append('title', title);
    fetch('chat_sessions.php', { method: 'POST', body: fd }).then(r => r.json()).then(d => { if (d.success) window.location.href = `chat.php?session=${d.session_id}`; });
}

async function deleteSession(id) {
    const result = await Swal.fire({ title: 'Delete Session?', text: 'This cannot be undone.', icon: 'warning', showCancelButton: true, confirmButtonColor: '#ff4444', confirmButtonText: 'Delete', background: '#1a1f2e', color: '#e5e7eb' });
    if (!result.isConfirmed) return;
    const fd = new FormData(); fd.append('action', 'delete_session'); fd.append('session_id', id);
    fetch('chat_sessions.php', { method: 'POST', body: fd }).then(r => r.json()).then(d => { if (d.success) loadSessions(); });
}

async function renameSession(id, current) {
    const { value: title } = await Swal.fire({ title: 'Rename Session', input: 'text', inputValue: current, showCancelButton: true, confirmButtonText: 'Rename', inputValidator: v => !v && 'Enter a name', background: '#1a1f2e', color: '#e5e7eb' });
    if (!title || title === current) return;
    const fd = new FormData(); fd.append('action', 'rename_session'); fd.append('session_id', id); fd.append('title', title);
    fetch('chat_sessions.php', { method: 'POST', body: fd }).then(r => r.json()).then(d => { if (d.success) loadSessions(); });
}

function openSession(id) { window.location.href = `chat.php?session=${id}`; }
function fmtDate(str) { if (!str) return '—'; const d = new Date(str.replace(' ','T')+'Z'); if (isNaN(d)) return str; const p = n => String(n).padStart(2,'0'); return `${d.getFullYear()}-${p(d.getMonth()+1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`; }
function esc(t) { const d = document.createElement('div'); d.textContent = t; return d.innerHTML; }

document.addEventListener('DOMContentLoaded', loadSessions);
</script>

<?php require_once 'includes/footer.php'; ?>
