<?php
/**
 * KALI DEV — Live IDE View
 * See everything Kali does: terminal output, code she writes, file edits, diffs.
 * Like Kiro's transparent tool-use view, but for Kali.
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

$page_title = '🖥️ Kali Dev';
require_once 'includes/header.php';
?>

<style>
/* === Dev IDE Layout === */
.dev-wrap {
    display: flex;
    height: calc(100vh - 100px);
    gap: 0;
    background: var(--bg-primary);
    border-radius: var(--radius);
    overflow: hidden;
    border: 1px solid var(--border);
}

/* --- Left: Action Stream (Terminal) --- */
.dev-terminal {
    width: 420px;
    min-width: 320px;
    background: #0a0d12;
    border-right: 1px solid var(--border);
    display: flex;
    flex-direction: column;
    resize: horizontal;
    overflow: hidden;
}

.dev-terminal-header {
    padding: 8px 14px;
    font-size: 0.78rem;
    font-weight: 600;
    color: var(--accent);
    background: var(--accent-dim);
    border-bottom: 1px solid var(--border);
    font-family: var(--mono);
    display: flex;
    align-items: center;
    gap: 8px;
    flex-shrink: 0;
}

.dev-terminal-header .status-dot {
    width: 8px; height: 8px;
    border-radius: 50%;
    background: var(--accent);
    animation: pulse-dot 2s infinite;
}
.dev-terminal-header .status-dot.disconnected { background: var(--red); animation: none; }
@keyframes pulse-dot { 0%,100% { opacity: 1; } 50% { opacity: 0.4; } }

.dev-terminal-header .action-count {
    margin-left: auto;
    font-size: 0.7rem;
    color: var(--text-muted);
}

.dev-filter-bar {
    display: flex;
    gap: 4px;
    padding: 6px 10px;
    background: rgba(255,255,255,0.02);
    border-bottom: 1px solid var(--border);
    flex-shrink: 0;
    flex-wrap: wrap;
}

.dev-filter-btn {
    padding: 3px 8px;
    border-radius: 4px;
    border: 1px solid var(--border);
    background: transparent;
    color: var(--text-muted);
    font-size: 0.68rem;
    font-family: var(--mono);
    cursor: pointer;
    transition: all 0.15s;
}
.dev-filter-btn:hover { border-color: var(--text-secondary); color: var(--text-secondary); }
.dev-filter-btn.active { border-color: var(--accent); color: var(--accent); background: var(--accent-dim); }

.dev-terminal-body {
    flex: 1;
    overflow-y: auto;
    padding: 8px;
    font-family: var(--mono);
    font-size: 0.73rem;
    line-height: 1.55;
    color: #e5e7eb;
}

/* Action entries in terminal */
.action-entry {
    margin-bottom: 6px;
    padding: 6px 8px;
    border-radius: 4px;
    border-left: 3px solid transparent;
    transition: background 0.15s;
    cursor: pointer;
}
.action-entry:hover { background: rgba(255,255,255,0.03); }
.action-entry.selected { background: var(--accent-dim); border-left-color: var(--accent); }

.action-entry .action-header {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 2px;
}

.action-entry .action-icon {
    font-size: 0.8rem;
    flex-shrink: 0;
}

.action-entry .action-type {
    font-size: 0.65rem;
    padding: 1px 5px;
    border-radius: 3px;
    font-weight: 600;
    text-transform: uppercase;
    flex-shrink: 0;
}
.action-type.command { background: var(--green-dim); color: var(--accent); }
.action-type.file_write { background: rgba(0,212,255,0.15); color: var(--blue); }
.action-type.file_read { background: rgba(167,139,250,0.15); color: var(--purple); }
.action-type.file_edit { background: rgba(255,193,7,0.15); color: var(--gold); }
.action-type.file_delete { background: rgba(255,68,68,0.15); color: var(--red); }
.action-type.think { background: rgba(167,139,250,0.1); color: var(--purple); }
.action-type.log { background: rgba(255,255,255,0.05); color: var(--text-muted); }

.action-entry .action-desc {
    font-size: 0.72rem;
    color: var(--text-secondary);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    flex: 1;
}

.action-entry .action-time {
    font-size: 0.62rem;
    color: var(--text-muted);
    flex-shrink: 0;
}

.action-entry .action-status {
    font-size: 0.62rem;
    padding: 0 4px;
    border-radius: 3px;
    flex-shrink: 0;
}
.action-status.done { color: var(--accent); }
.action-status.error { color: var(--red); }
.action-status.running { color: var(--gold); animation: pulse-dot 1s infinite; }
.action-status.timeout { color: var(--red); }

.action-entry .action-output {
    margin-top: 4px;
    padding: 4px 6px;
    background: rgba(0,0,0,0.3);
    border-radius: 3px;
    font-size: 0.68rem;
    color: #9ca3af;
    max-height: 80px;
    overflow-y: auto;
    white-space: pre-wrap;
    word-break: break-all;
}

/* --- Right: Code Viewer + Output --- */
.dev-right {
    flex: 1;
    display: flex;
    flex-direction: column;
    min-width: 0;
}

.dev-right-header {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 14px;
    background: var(--bg-secondary);
    border-bottom: 1px solid var(--border);
    flex-shrink: 0;
}

.dev-tabs {
    display: flex;
    gap: 2px;
}

.dev-tab {
    padding: 5px 12px;
    border-radius: 6px 6px 0 0;
    border: 1px solid transparent;
    border-bottom: none;
    background: transparent;
    color: var(--text-muted);
    font-size: 0.75rem;
    font-family: var(--mono);
    cursor: pointer;
    transition: all 0.15s;
}
.dev-tab:hover { color: var(--text-secondary); background: rgba(255,255,255,0.03); }
.dev-tab.active { color: var(--accent); background: var(--bg-card); border-color: var(--border); }

.dev-file-path {
    margin-left: auto;
    font-size: 0.72rem;
    color: var(--text-muted);
    font-family: var(--mono);
    max-width: 400px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

/* Code panel */
.dev-code-panel {
    flex: 1;
    overflow: hidden;
    display: none;
    flex-direction: column;
}
.dev-code-panel.active { display: flex; }

.dev-code-body {
    flex: 1;
    overflow: auto;
    background: #0d1117;
    padding: 0;
    position: relative;
}

.dev-code-body pre {
    margin: 0;
    padding: 12px;
    font-family: var(--mono);
    font-size: 0.78rem;
    line-height: 1.6;
    color: #e5e7eb;
    white-space: pre;
    tab-size: 4;
}

.dev-code-body .line-numbers {
    position: absolute;
    left: 0;
    top: 0;
    padding: 12px 8px 12px 12px;
    text-align: right;
    color: #4b5563;
    font-family: var(--mono);
    font-size: 0.78rem;
    line-height: 1.6;
    user-select: none;
    border-right: 1px solid var(--border);
    background: rgba(0,0,0,0.2);
    min-width: 48px;
}

.dev-code-body .code-content {
    margin-left: 56px;
}

/* Output panel */
.dev-output-body {
    flex: 1;
    overflow: auto;
    background: #0a0d12;
    padding: 12px;
    font-family: var(--mono);
    font-size: 0.75rem;
    line-height: 1.55;
    color: #e5e7eb;
    white-space: pre-wrap;
    word-break: break-all;
}

/* Diff panel */
.dev-diff-body {
    flex: 1;
    overflow: auto;
    background: #0d1117;
    padding: 12px;
    font-family: var(--mono);
    font-size: 0.75rem;
    line-height: 1.55;
}

.diff-line { padding: 1px 8px; }
.diff-line.add { background: var(--accent-dim); color: #7ee787; }
.diff-line.remove { background: rgba(255,68,68,0.08); color: #ff7b72; }
.diff-line.context { color: #8b949e; }
.diff-line.header { color: var(--blue); font-weight: 600; }

/* Empty state */
.dev-empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    height: 100%;
    color: var(--text-muted);
    gap: 12px;
}
.dev-empty .empty-icon { font-size: 3rem; opacity: 0.3; }
.dev-empty .empty-text { font-size: 0.85rem; }
.dev-empty .empty-hint { font-size: 0.75rem; color: var(--text-muted); opacity: 0.6; }

/* Responsive */
@media (max-width: 900px) {
    .dev-wrap { flex-direction: column; }
    .dev-terminal { width: 100%; height: 40vh; border-right: none; border-bottom: 1px solid var(--border); resize: vertical; }
}

/* === Helper banner === */
.dev-helper {
    position: relative;
    margin: 14px 14px 18px;
    padding: 16px 48px 16px 18px;
    background: linear-gradient(135deg, rgba(0,212,255,0.06), rgba(167,139,250,0.04));
    border: 1px solid rgba(0,212,255,0.22);
    border-radius: 12px;
    display: flex;
    gap: 16px;
    align-items: flex-start;
    box-shadow: 0 4px 18px rgba(0,0,0,0.15);
}
.dev-helper-icon {
    font-size: 1.6rem;
    flex-shrink: 0;
    margin-top: 2px;
    opacity: 0.9;
}
.dev-helper-body { flex: 1; min-width: 0; }
.dev-helper-title {
    font-size: 0.95rem;
    font-weight: 700;
    color: var(--accent, #00d4ff);
    margin-bottom: 6px;
    letter-spacing: 0.3px;
}
.dev-helper-text {
    font-size: 0.86rem;
    color: var(--text-primary, #e6edf7);
    line-height: 1.5;
    margin-bottom: 10px;
}
.dev-helper-uses {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 14px;
    margin-bottom: 10px;
}
.dev-helper-use {
    font-size: 0.78rem;
    color: var(--text-muted, #94a3b8);
    line-height: 1.45;
    flex: 1 1 280px;
    min-width: 240px;
}
.dev-helper-use strong { color: var(--text-primary, #e6edf7); font-weight: 600; }
.dev-helper-related {
    font-size: 0.78rem;
    color: var(--text-muted, #94a3b8);
    border-top: 1px solid rgba(255,255,255,0.06);
    padding-top: 8px;
}
.dev-helper-related a {
    color: var(--accent, #00d4ff);
    text-decoration: none;
    margin: 0 2px;
}
.dev-helper-related a:hover { text-decoration: underline; }
.dev-helper-close {
    position: absolute;
    top: 8px;
    right: 8px;
    width: 28px;
    height: 28px;
    border-radius: 50%;
    border: 1px solid rgba(255,255,255,0.08);
    background: rgba(0,0,0,0.2);
    color: var(--text-muted, #94a3b8);
    font-size: 1.1rem;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: all 0.15s;
    line-height: 1;
}
.dev-helper-close:hover {
    background: rgba(255,255,255,0.08);
    color: var(--text-primary, #e6edf7);
}
.dev-helper.hidden { display: none; }

/* When helper is visible, the dev-wrap shrinks to fit underneath */
.dev-helper:not(.hidden) ~ .dev-wrap { height: calc(100vh - 260px); }
</style>

<!-- === Helper banner — explains what this page is for === -->
<div class="dev-helper" id="devHelper">
    <button class="dev-helper-close" onclick="dismissDevHelper()" title="Got it — hide forever">×</button>
    <div class="dev-helper-icon">🖥️</div>
    <div class="dev-helper-body">
        <div class="dev-helper-title">What is this page?</div>
        <div class="dev-helper-text">
            <strong>Kali Dev</strong> is a live transparency window — see exactly what Kali is doing right now.
            Every command she runs, every file she reads or writes, streamed as it happens.
            <span style="color: var(--text-muted);">Think of it as her terminal session, but visible to you.</span>
        </div>
        <div class="dev-helper-uses">
            <span class="dev-helper-use"><strong>Watch her work</strong> autonomously without asking — see what cron jobs do</span>
            <span class="dev-helper-use"><strong>Debug</strong> when something looks off — see actual command output</span>
            <span class="dev-helper-use"><strong>Audit</strong> her behavior — every CMD she ran today is here</span>
        </div>
        <div class="dev-helper-related">
            Related: <a href="kali_mind.php">🧠 Mind</a> for what she's thinking,
            <a href="coding.php">💻 Coder</a> for writing code with her,
            <a href="health.php">🩺 Health</a> for service status.
        </div>
    </div>
</div>

<!-- === HTML Layout === -->
<div class="dev-wrap">

    <!-- LEFT: Action Stream -->
    <div class="dev-terminal">
        <div class="dev-terminal-header">
            <div class="status-dot" id="streamDot"></div>
            <span>⚡ Kali Actions</span>
            <span class="action-count" id="actionCount">0 actions</span>
        </div>
        <div class="dev-filter-bar">
            <button class="dev-filter-btn active" data-filter="all">All</button>
            <button class="dev-filter-btn" data-filter="command">Commands</button>
            <button class="dev-filter-btn" data-filter="file_write">Writes</button>
            <button class="dev-filter-btn" data-filter="file_edit">Edits</button>
            <button class="dev-filter-btn" data-filter="file_read">Reads</button>
            <button class="dev-filter-btn" data-filter="think">Thinking</button>
        </div>
        <div class="dev-terminal-body" id="actionStream">
            <div class="dev-empty">
                <div class="empty-icon">🖥️</div>
                <div class="empty-text">Waiting for Kali's actions...</div>
                <div class="empty-hint">Actions will appear here in real-time as Kali works</div>
            </div>
        </div>
    </div>

    <!-- RIGHT: Code / Output / Diff viewer -->
    <div class="dev-right">
        <div class="dev-right-header">
            <div class="dev-tabs">
                <button class="dev-tab active" data-panel="code" onclick="switchDevTab('code')">📄 Code</button>
                <button class="dev-tab" data-panel="output" onclick="switchDevTab('output')">📟 Output</button>
                <button class="dev-tab" data-panel="diff" onclick="switchDevTab('diff')">🔀 Diff</button>
            </div>
            <div class="dev-file-path" id="currentFilePath">No file selected</div>
        </div>

        <!-- Code Panel -->
        <div class="dev-code-panel active" id="panelCode">
            <div class="dev-code-body" id="codeBody">
                <div class="dev-empty">
                    <div class="empty-icon">📝</div>
                    <div class="empty-text">Click an action to see the code</div>
                    <div class="empty-hint">File writes and edits will show the code here with syntax highlighting</div>
                </div>
            </div>
        </div>

        <!-- Output Panel -->
        <div class="dev-code-panel" id="panelOutput">
            <div class="dev-output-body" id="outputBody">
                <div class="dev-empty">
                    <div class="empty-icon">📟</div>
                    <div class="empty-text">Command output will appear here</div>
                    <div class="empty-hint">Click a command action to see its full output</div>
                </div>
            </div>
        </div>

        <!-- Diff Panel -->
        <div class="dev-code-panel" id="panelDiff">
            <div class="dev-diff-body" id="diffBody">
                <div class="dev-empty">
                    <div class="empty-icon">🔀</div>
                    <div class="empty-text">Diffs will appear here</div>
                    <div class="empty-hint">File edits will show what changed</div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Highlight.js for syntax highlighting -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/highlightjs/cdn-release@11.9.0/build/styles/github-dark.min.css">
<script src="https://cdn.jsdelivr.net/gh/highlightjs/cdn-release@11.9.0/build/highlight.min.js"></script>

<script>
// === State ===
let allActions = [];
let activeFilter = 'all';
let selectedActionId = null;
let eventSource = null;
let lastActionId = '';
let pollTimer = null;
const actionStream = document.getElementById('actionStream');
const actionCount = document.getElementById('actionCount');
const streamDot = document.getElementById('streamDot');

// === Tab switching ===
function switchDevTab(tab) {
    document.querySelectorAll('.dev-tab').forEach(t => t.classList.remove('active'));
    document.querySelectorAll('.dev-code-panel').forEach(p => p.classList.remove('active'));
    document.querySelector(`.dev-tab[data-panel="${tab}"]`).classList.add('active');
    document.getElementById('panel' + tab.charAt(0).toUpperCase() + tab.slice(1)).classList.add('active');
}

// === Filter buttons ===
document.querySelectorAll('.dev-filter-btn').forEach(btn => {
    btn.addEventListener('click', () => {
        document.querySelectorAll('.dev-filter-btn').forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
        activeFilter = btn.dataset.filter;
        renderActions();
    });
});

// === Render actions in the stream ===
function renderActions() {
    const filtered = activeFilter === 'all'
        ? allActions
        : allActions.filter(a => a.type === activeFilter);

    if (filtered.length === 0) {
        actionStream.innerHTML = `<div class="dev-empty">
            <div class="empty-icon">🖥️</div>
            <div class="empty-text">No ${activeFilter === 'all' ? '' : activeFilter + ' '}actions yet</div>
            <div class="empty-hint">Actions will appear here in real-time as Kali works</div>
        </div>`;
        return;
    }

    // Only re-render if needed (append new ones)
    const existingIds = new Set(
        Array.from(actionStream.querySelectorAll('.action-entry')).map(el => el.dataset.id)
    );

    // If filter changed, full re-render
    if (actionStream.querySelector('.dev-empty') || 
        actionStream.children.length === 0 ||
        activeFilter !== actionStream.dataset.lastFilter) {
        actionStream.innerHTML = '';
        actionStream.dataset.lastFilter = activeFilter;
        filtered.forEach(a => actionStream.appendChild(createActionEl(a)));
    } else {
        // Append only new
        filtered.forEach(a => {
            if (!existingIds.has(a.id)) {
                actionStream.appendChild(createActionEl(a));
            } else {
                // Update status if changed
                const el = actionStream.querySelector(`[data-id="${a.id}"]`);
                if (el) {
                    const statusEl = el.querySelector('.action-status');
                    if (statusEl && statusEl.textContent !== a.status) {
                        statusEl.textContent = a.status;
                        statusEl.className = 'action-status ' + a.status;
                    }
                }
            }
        });
    }

    actionCount.textContent = allActions.length + ' actions';
    actionStream.scrollTop = actionStream.scrollHeight;
}

function createActionEl(action) {
    const el = document.createElement('div');
    el.className = 'action-entry' + (action.id === selectedActionId ? ' selected' : '');
    el.dataset.id = action.id;

    const icons = {
        command: '⚡', file_write: '📝', file_read: '📖', file_edit: '✏️',
        file_delete: '🗑️', think: '🧠', log: '📋'
    };
    const icon = icons[action.type] || '▸';
    const ts = action.timestamp ? new Date(action.timestamp).toLocaleTimeString('en-US', {
        hour12: false, hour: '2-digit', minute: '2-digit', second: '2-digit'
    }) : '';

    let desc = action.description || action.command || action.file_path || '';
    if (desc.length > 80) desc = desc.substring(0, 77) + '...';

    let outputPreview = '';
    if (action.type === 'command' && action.output && action.status !== 'running') {
        const lines = action.output.split('\n').slice(0, 3).join('\n');
        if (lines.trim()) {
            outputPreview = `<div class="action-output">${escapeHtml(lines)}</div>`;
        }
    }

    let durationStr = '';
    if (action.duration_ms !== undefined && action.duration_ms !== null) {
        durationStr = action.duration_ms < 1000
            ? action.duration_ms + 'ms'
            : (action.duration_ms / 1000).toFixed(1) + 's';
    }

    el.innerHTML = `
        <div class="action-header">
            <span class="action-icon">${icon}</span>
            <span class="action-type ${action.type}">${action.type.replace('_', ' ')}</span>
            <span class="action-desc">${escapeHtml(desc)}</span>
            ${durationStr ? `<span class="action-time">${durationStr}</span>` : ''}
            <span class="action-status ${action.status || 'done'}">${action.status || 'done'}</span>
            <span class="action-time">${ts}</span>
        </div>
        ${outputPreview}
    `;

    el.addEventListener('click', () => selectAction(action));
    return el;
}

// === Select an action — show details in right panel ===
function selectAction(action) {
    selectedActionId = action.id;

    // Highlight in stream
    document.querySelectorAll('.action-entry').forEach(el => el.classList.remove('selected'));
    const el = actionStream.querySelector(`[data-id="${action.id}"]`);
    if (el) el.classList.add('selected');

    const filePath = document.getElementById('currentFilePath');

    // Show appropriate panel based on action type
    if (action.type === 'command') {
        switchDevTab('output');
        filePath.textContent = action.command || '';
        document.getElementById('outputBody').innerHTML =
            `<pre style="margin:0;color:#e5e7eb;white-space:pre-wrap;">${escapeHtml(action.output || '(no output)')}</pre>`;

    } else if (action.type === 'file_write' || action.type === 'file_read') {
        switchDevTab('code');
        filePath.textContent = action.file_path || '';
        showCode(action.content || '', action.metadata?.language || 'text', action.file_path);

    } else if (action.type === 'file_edit') {
        // Show diff if available, otherwise show code
        const meta = action.metadata;
        let diffText = '';
        if (typeof meta === 'string') {
            try { const m = JSON.parse(meta); diffText = m.diff || ''; } catch(e) {}
        } else {
            diffText = meta?.diff || '';
        }

        if (diffText) {
            switchDevTab('diff');
            filePath.textContent = action.file_path || '';
            showDiff(diffText);
        } else {
            switchDevTab('code');
            filePath.textContent = action.file_path || '';
            showCode(action.content || '', action.metadata?.language || 'text', action.file_path);
        }

    } else if (action.type === 'think') {
        switchDevTab('output');
        filePath.textContent = '🧠 Thinking';
        document.getElementById('outputBody').innerHTML =
            `<pre style="margin:0;color:var(--purple);white-space:pre-wrap;">${escapeHtml(action.description || '')}</pre>`;

    } else {
        switchDevTab('output');
        filePath.textContent = action.type;
        document.getElementById('outputBody').innerHTML =
            `<pre style="margin:0;color:#e5e7eb;white-space:pre-wrap;">${escapeHtml(action.description || action.output || '')}</pre>`;
    }
}

// === Show code with line numbers and syntax highlighting ===
function showCode(content, language, filePath) {
    const codeBody = document.getElementById('codeBody');
    if (!content) {
        // Try to fetch from server if we have a path
        if (filePath) {
            fetch('api/dev_stream.php?mode=file&path=' + encodeURIComponent(filePath))
                .then(r => r.json())
                .then(data => {
                    if (data.success) {
                        renderCode(data.content, data.language);
                    } else {
                        codeBody.innerHTML = `<div class="dev-empty"><div class="empty-text">${data.error}</div></div>`;
                    }
                })
                .catch(() => {
                    codeBody.innerHTML = `<div class="dev-empty"><div class="empty-text">Failed to load file</div></div>`;
                });
            return;
        }
        codeBody.innerHTML = `<div class="dev-empty"><div class="empty-text">No content</div></div>`;
        return;
    }
    renderCode(content, language);
}

function renderCode(content, language) {
    const codeBody = document.getElementById('codeBody');
    const lines = content.split('\n');
    const lineNums = lines.map((_, i) => i + 1).join('\n');

    let highlighted = escapeHtml(content);
    if (window.hljs) {
        try {
            const result = language && language !== 'text'
                ? hljs.highlight(content, {language: language, ignoreIllegals: true})
                : hljs.highlightAuto(content);
            highlighted = result.value;
        } catch(e) {}
    }

    codeBody.innerHTML = `
        <div class="line-numbers">${lineNums}</div>
        <div class="code-content"><pre style="margin:0;"><code>${highlighted}</code></pre></div>
    `;
}

// === Show diff with coloring ===
function showDiff(diffText) {
    const diffBody = document.getElementById('diffBody');
    const lines = diffText.split('\n');
    let html = '';
    for (const line of lines) {
        if (line.startsWith('+++') || line.startsWith('---') || line.startsWith('@@')) {
            html += `<div class="diff-line header">${escapeHtml(line)}</div>`;
        } else if (line.startsWith('+')) {
            html += `<div class="diff-line add">${escapeHtml(line)}</div>`;
        } else if (line.startsWith('-')) {
            html += `<div class="diff-line remove">${escapeHtml(line)}</div>`;
        } else {
            html += `<div class="diff-line context">${escapeHtml(line)}</div>`;
        }
    }
    diffBody.innerHTML = html || '<div class="dev-empty"><div class="empty-text">No diff available</div></div>';
}

// === Escape HTML ===
function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

// === SSE Connection ===
function connectStream() {
    if (eventSource) eventSource.close();

    eventSource = new EventSource('api/dev_stream.php?mode=stream');
    streamDot.classList.remove('disconnected');

    eventSource.onmessage = (event) => {
        try {
            const action = JSON.parse(event.data);
            if (action.type === 'heartbeat' || action.type === 'reconnect') return;
            handleAction(action);
        } catch(e) {}
    };

    eventSource.onerror = () => {
        streamDot.classList.add('disconnected');
        // SSE will auto-reconnect, but also fall back to polling
        if (!pollTimer) {
            pollTimer = setInterval(pollActions, 2000);
        }
    };

    eventSource.onopen = () => {
        streamDot.classList.remove('disconnected');
        if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
    };
}

// === Polling fallback ===
function pollActions() {
    fetch('api/dev_stream.php?mode=poll&after=' + encodeURIComponent(lastActionId) + '&limit=30')
        .then(r => r.json())
        .then(data => {
            if (data.success && data.actions) {
                data.actions.forEach(handleAction);
            }
        })
        .catch(() => {});
}

// === Handle incoming action ===
function handleAction(action) {
    if (!action.id) return;

    // Update or add
    const idx = allActions.findIndex(a => a.id === action.id);
    if (idx >= 0) {
        allActions[idx] = action;
    } else {
        allActions.push(action);
        lastActionId = action.id;
    }

    // Auto-select latest file_write/file_edit for live coding view
    if ((action.type === 'file_write' || action.type === 'file_edit') && action.status === 'done') {
        selectAction(action);
    }

    renderActions();
}

// === Load initial history ===
function loadHistory() {
    fetch('api/dev_stream.php?mode=history&limit=50')
        .then(r => r.json())
        .then(data => {
            if (data.success && data.actions) {
                data.actions.forEach(a => {
                    // Parse metadata if it's a string
                    if (typeof a.metadata === 'string') {
                        try { a.metadata = JSON.parse(a.metadata); } catch(e) {}
                    }
                    // Map DB column names to expected names
                    if (a.action_type && !a.type) a.type = a.action_type;
                    allActions.push(a);
                    if (a.id) lastActionId = a.id;
                });
                renderActions();
            }
        })
        .catch(() => {})
        .finally(() => {
            // Start live stream after history loads
            connectStream();
        });
}

// === Init ===
loadHistory();

// Cleanup on page leave
window.addEventListener('beforeunload', () => {
    if (eventSource) eventSource.close();
    if (pollTimer) clearInterval(pollTimer);
});

// === Helper banner: respect user's dismissal across reloads ===
(function() {
    if (localStorage.getItem('dev_helper_dismissed') === 'yes') {
        const helper = document.getElementById('devHelper');
        if (helper) helper.classList.add('hidden');
    }
})();
function dismissDevHelper() {
    localStorage.setItem('dev_helper_dismissed', 'yes');
    const helper = document.getElementById('devHelper');
    if (helper) helper.classList.add('hidden');
}
</script>

<?php require_once 'includes/footer.php'; ?>
