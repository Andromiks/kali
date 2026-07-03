<?php
/**
 * KALI CODING PAGE
 * IDE-like coding environment with four-panel layout:
 *   - File Tree (left), Code Editor (center), Coding Chat (right), Terminal (bottom)
 * Uses Monaco Editor (CDN), xterm.js (CDN), highlight.js (CDN)
 * Same single-file pattern as chat2.php — inline CSS + JS
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

$page_title = 'Kali Coding';

// Load settings for model configuration
$settingsFile = __DIR__ . '/settings.json';
$settings = file_exists($settingsFile) ? json_decode(file_get_contents($settingsFile), true) : [];

// Load identity files for system prompt (used by coding chat)
$identityFile = __DIR__ . '/../IDENTITY_CORE.md';
$personalityFile = __DIR__ . '/../PERSONALITY_CONFIG.md';
$identityContent = file_exists($identityFile) ? file_get_contents($identityFile) : '';
$personalityContent = file_exists($personalityFile) ? file_get_contents($personalityFile) : '';

require_once 'includes/header.php';
?>

<!-- ═══════════════════════════════════════════════════════════════
     CDN DEPENDENCIES
     ═══════════════════════════════════════════════════════════════ -->

<!-- SweetAlert2 (ensure it's loaded — header.php may load it too, that's fine) -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<!-- Monaco Editor Loader -->
<script src="https://cdn.jsdelivr.net/npm/monaco-editor@0.52.2/min/vs/loader.js"></script>

<!-- xterm.js Terminal Emulator -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/xterm@5.5.0/css/xterm.css">
<script src="https://cdn.jsdelivr.net/npm/xterm@5.5.0/lib/xterm.js"></script>
<script src="https://cdn.jsdelivr.net/npm/@xterm/addon-fit@0.10.0/lib/addon-fit.js"></script>

<!-- highlight.js for chat code blocks -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/highlightjs/cdn-release@11.9.0/build/styles/github-dark.min.css">
<script src="https://cdn.jsdelivr.net/gh/highlightjs/cdn-release@11.9.0/build/highlight.min.js"></script>
<script>
// Configure highlight.js — suppress unescaped HTML warnings for code blocks
// that contain HTML-like content (batch files, templates, etc.)
if (typeof hljs !== 'undefined') {
    hljs.configure({ ignoreUnescapedHTML: true });
}
</script>

<!-- ═══════════════════════════════════════════════════════════════
     INLINE CSS
     ═══════════════════════════════════════════════════════════════ -->
<style>
/* ── Full-width override — break out of .container max-width ── */
.container:has(.coding-container) {
    max-width: 100% !important;
    padding: 0 !important;
}
.container:has(.coding-container) .page-content {
    padding: 0 !important;
    margin: 0 !important;
}

/* ── Coding Container — full viewport ── */
.coding-container {
    display: flex;
    flex-direction: column;
    height: calc(100vh - 110px); /* viewport minus topbar + navbar */
    background: var(--bg-primary);
    overflow: hidden;
}

/* ── Top Bar — project & model selectors ── */
.coding-topbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    height: 48px;
    min-height: 48px;
    padding: 0 12px;
    background: var(--bg-secondary);
    border-bottom: 1px solid var(--border);
    gap: 12px;
    z-index: 10;
}
.topbar-section-left,
.topbar-section-center,
.topbar-section-right {
    display: flex;
    align-items: center;
    gap: 8px;
}
.topbar-section-left { flex: 0 0 auto; }
.topbar-section-center { flex: 1 1 auto; justify-content: center; }
.topbar-section-right { flex: 0 0 auto; }

.coding-topbar select {
    background: var(--bg-input);
    color: var(--text-primary);
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    padding: 6px 10px;
    font-size: 0.82rem;
    font-family: var(--font);
    cursor: pointer;
    outline: none;
    min-width: 140px;
}
#projectSelector {
    min-width: 220px;
    max-width: 350px;
}
.coding-topbar select:focus {
    border-color: var(--accent);
    box-shadow: 0 0 0 2px var(--accent-dim);
}
.coding-topbar button {
    background: var(--accent-dim);
    color: var(--accent);
    border: 1px solid var(--accent-glow);
    border-radius: var(--radius-sm);
    padding: 5px 12px;
    font-size: 0.8rem;
    cursor: pointer;
    transition: background var(--transition);
    white-space: nowrap;
}
.coding-topbar button:hover {
    background: var(--accent-glow);
}
#projectName {
    color: var(--text-secondary);
    font-size: 0.82rem;
    font-weight: 500;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 600px;
}
#projectName .path-display {
    color: var(--text-muted);
    font-weight: 400;
    font-size: 0.75rem;
    font-family: var(--mono);
}

/* ── Main Layout — three columns + bottom row ── */
.coding-main-wrapper {
    display: flex;
    flex-direction: column;
    flex: 1;
    overflow: hidden;
}
.coding-main {
    display: flex;
    flex: 1;
    overflow: hidden;
    min-height: 0;
}

/* ── Panel Base Styles ── */
.panel-left,
.panel-center,
.panel-right,
.panel-bottom {
    display: flex;
    flex-direction: column;
    overflow: hidden;
    background: var(--bg-card);
    transition: width 0.2s ease, height 0.2s ease, min-width 0.2s ease, min-height 0.2s ease;
}
.panel-left {
    width: 250px;
    min-width: 0;
    border-right: 1px solid var(--border);
}
.panel-center {
    flex: 1;
    min-width: 200px;
}
.panel-right {
    width: 350px;
    min-width: 0;
    border-left: 1px solid var(--border);
}
.panel-bottom {
    height: 200px;
    min-height: 0;
    border-top: 1px solid var(--border);
}

/* ── Collapsed panels ── */
.panel-left.collapsed,
.panel-right.collapsed {
    width: 0 !important;
    min-width: 0 !important;
    overflow: hidden;
    border: none;
}
.panel-bottom.collapsed {
    height: 0 !important;
    min-height: 0 !important;
    overflow: hidden;
    border: none;
}

/* ── Panel Headers ── */
.panel-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 6px 10px;
    background: var(--bg-secondary);
    border-bottom: 1px solid var(--border);
    font-size: 0.8rem;
    font-weight: 600;
    color: var(--text-secondary);
    min-height: 32px;
    user-select: none;
}
.panel-header span {
    display: flex;
    align-items: center;
    gap: 4px;
}
.panel-collapse-btn {
    background: none;
    border: none;
    color: var(--text-muted);
    cursor: pointer;
    font-size: 0.7rem;
    padding: 2px 6px;
    border-radius: var(--radius-sm);
    transition: all var(--transition);
    line-height: 1;
}
.panel-collapse-btn:hover {
    background: var(--bg-card-hover);
    color: var(--text-primary);
}

/* ── Panel Content ── */
.panel-content {
    flex: 1;
    overflow: auto;
    position: relative;
}

/* ── Resize Handles ── */
.resize-handle {
    background: transparent;
    z-index: 5;
    flex-shrink: 0;
}
.resize-handle:hover,
.resize-handle.active {
    background: var(--accent-glow);
}
.resize-h {
    width: 5px;
    cursor: col-resize;
}
.resize-v {
    height: 5px;
    cursor: row-resize;
}

/* ── File Tree Styles ── */
#fileTree {
    padding: 6px;
    font-size: 0.82rem;
}
#fileTree .empty-state {
    color: var(--text-muted);
    font-style: italic;
    text-align: center;
    padding: 24px 12px;
    font-size: 0.8rem;
}

/* ── Editor Tabs ── */
.editor-tabs {
    display: flex;
    align-items: center;
    background: var(--bg-secondary);
    border-bottom: 1px solid var(--border);
    min-height: 34px;
    overflow-x: auto;
    overflow-y: hidden;
    scrollbar-width: thin;
}
.editor-tabs::-webkit-scrollbar { height: 2px; }
.editor-tabs::-webkit-scrollbar-thumb { background: var(--border); }
.editor-tabs .empty-state {
    color: var(--text-muted);
    font-style: italic;
    padding: 0 14px;
    font-size: 0.8rem;
    white-space: nowrap;
}
.editor-tab {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    font-size: 0.78rem;
    color: var(--text-muted);
    cursor: pointer;
    border-right: 1px solid var(--border);
    white-space: nowrap;
    transition: all var(--transition);
    user-select: none;
}
.editor-tab:hover {
    background: var(--bg-card-hover);
    color: var(--text-primary);
}
.editor-tab.active {
    background: var(--bg-card);
    color: var(--text-primary);
    border-bottom: 2px solid var(--accent);
}
.editor-tab .unsaved-dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: var(--gold);
    display: none;
}
.editor-tab.unsaved .unsaved-dot { display: inline-block; }
.editor-tab .tab-close {
    font-size: 0.7rem;
    color: var(--text-muted);
    cursor: pointer;
    padding: 0 2px;
    border-radius: 2px;
    line-height: 1;
}
.editor-tab .tab-close:hover {
    background: var(--red-dim);
    color: var(--red);
}

/* ── Editor Container ── */
#editorContainer {
    flex: 1;
    position: relative;
    background: var(--bg-primary);
}
#editorContainer .empty-state {
    position: absolute;
    top: 50%;
    left: 50%;
    transform: translate(-50%, -50%);
    color: var(--text-muted);
    font-style: italic;
    font-size: 0.9rem;
    text-align: center;
}

/* ── Chat Panel Styles ── */
#chatContainer {
    display: flex;
    flex-direction: column;
    height: 100%;
}
.chat-messages {
    flex: 1;
    overflow-y: auto;
    padding: 10px;
    font-size: 0.83rem;
    line-height: 1.55;
}
.chat-messages .empty-state {
    color: var(--text-muted);
    font-style: italic;
    text-align: center;
    padding: 24px 12px;
    font-size: 0.8rem;
}
.chat-msg {
    margin-bottom: 12px;
    padding: 8px 12px;
    border-radius: var(--radius-sm);
    max-width: 100%;
    word-wrap: break-word;
    overflow-wrap: break-word;
}
.chat-msg.user {
    background: var(--accent-dim);
    border: 1px solid var(--accent-glow);
    color: var(--text-primary);
}
.chat-msg.assistant {
    background: var(--bg-secondary);
    border: 1px solid var(--border);
    color: var(--text-primary);
}
.chat-msg-meta {
    font-size: 0.7rem;
    color: var(--text-muted);
    margin-bottom: 4px;
    display: flex;
    align-items: center;
    gap: 6px;
}
.chat-msg-content {
    font-size: 0.82rem;
    line-height: 1.55;
}
.chat-msg-content p { margin: 4px 0; }
.chat-msg-content pre {
    background: var(--bg-primary);
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    padding: 10px;
    overflow-x: auto;
    margin: 6px 0;
    font-size: 0.78rem;
    position: relative;
}
.chat-msg-content code {
    font-family: var(--mono);
    font-size: 0.8rem;
}
.chat-msg-content code:not(pre code) {
    background: var(--bg-primary);
    padding: 1px 5px;
    border-radius: 3px;
    border: 1px solid var(--border);
}
.chat-stats {
    font-size: 0.7rem;
    color: var(--text-muted);
    font-weight: 400;
}
.chat-streaming-cursor {
    display: inline-block;
    width: 7px;
    height: 14px;
    background: var(--accent);
    animation: cursorBlink 0.8s infinite;
    vertical-align: text-bottom;
    margin-left: 2px;
}
@keyframes cursorBlink {
    0%, 50% { opacity: 1; }
    51%, 100% { opacity: 0; }
}
.chat-file-context-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: 0.7rem;
    color: var(--purple);
    background: var(--purple-dim);
    padding: 2px 8px;
    border-radius: 10px;
    margin-bottom: 4px;
}
.chat-messages pre {
    background: var(--bg-primary);
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    padding: 10px;
    overflow-x: auto;
    margin: 6px 0;
    font-size: 0.78rem;
}
.chat-messages code {
    font-family: var(--mono);
}
.chat-input-area {
    display: flex;
    gap: 8px;
    padding: 8px 10px;
    border-top: 1px solid var(--border);
    background: var(--bg-secondary);
}
.chat-input-area textarea {
    flex: 1;
    background: var(--bg-input);
    color: var(--text-primary);
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    padding: 8px 10px;
    font-family: var(--font);
    font-size: 0.82rem;
    resize: none;
    outline: none;
    line-height: 1.4;
}
.chat-input-area textarea:focus {
    border-color: var(--accent);
    box-shadow: 0 0 0 2px var(--accent-dim);
}
.chat-input-area button {
    background: var(--accent);
    color: var(--bg-primary);
    border: none;
    border-radius: var(--radius-sm);
    padding: 8px 16px;
    font-size: 0.82rem;
    font-weight: 600;
    cursor: pointer;
    transition: opacity var(--transition);
    align-self: flex-end;
}
.chat-input-area button:hover { opacity: 0.85; }

/* ── Terminal Panel Styles ── */
#terminalContainer {
    background: #000;
    height: 100%;
}
#terminalContainer .empty-state {
    color: var(--text-muted);
    font-style: italic;
    text-align: center;
    padding: 24px 12px;
    font-size: 0.8rem;
}

/* ── Topbar Panel Toggle Buttons ── */
.topbar-toggles {
    display: flex;
    gap: 4px;
    margin-left: 8px;
    border-left: 1px solid var(--border);
    padding-left: 8px;
}
.topbar-toggle-btn {
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    padding: 4px 8px;
    font-size: 0.78rem;
    cursor: pointer;
    transition: all var(--transition);
    line-height: 1;
    color: var(--text-muted);
}
.topbar-toggle-btn:hover {
    background: var(--bg-card-hover);
    color: var(--text-primary);
}
.topbar-toggle-btn.panel-hidden {
    background: var(--accent-dim);
    border-color: var(--accent-glow);
    color: var(--accent);
}

/* ── Scrollbar Styles ── */
.panel-content::-webkit-scrollbar { width: 6px; }
.panel-content::-webkit-scrollbar-track { background: transparent; }
.panel-content::-webkit-scrollbar-thumb { background: var(--border); border-radius: 3px; }
.panel-content::-webkit-scrollbar-thumb:hover { background: var(--text-muted); }
.chat-messages::-webkit-scrollbar { width: 6px; }
.chat-messages::-webkit-scrollbar-track { background: transparent; }
.chat-messages::-webkit-scrollbar-thumb { background: var(--border); border-radius: 3px; }

/* ── File Tree Item Styles (Task 5.1) ── */
.tree-item { display: flex; align-items: center; padding: 3px 6px; cursor: pointer; border-radius: 3px; }
.tree-item:hover { background: var(--bg-card-hover); }
.tree-item.active { background: var(--accent-dim); color: var(--accent); }
.tree-toggle { width: 16px; text-align: center; font-size: 0.65rem; transition: transform 0.15s; display: inline-block; color: var(--text-muted); }
.tree-toggle.expanded { transform: rotate(90deg); }
.tree-toggle.hidden { visibility: hidden; }
.tree-icon { width: 18px; text-align: center; font-size: 0.82rem; flex-shrink: 0; }
.tree-name { font-size: 0.82rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tree-children { display: none; }
.tree-children.expanded { display: block; }

/* ── Context Menu Styles (Task 5.2) ── */
.tree-context-menu { position: fixed; background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-sm); padding: 4px 0; z-index: 1000; box-shadow: var(--shadow-glow); min-width: 160px; }
.ctx-item { padding: 6px 14px; font-size: 0.82rem; cursor: pointer; color: var(--text-primary); }
.ctx-item:hover { background: var(--bg-card-hover); }
.ctx-danger { color: var(--red); }
.ctx-separator { height: 1px; background: var(--border); margin: 4px 0; }

/* ── Code Block Apply/Copy Buttons ── */
.code-block-wrapper {
    position: relative;
    margin: 8px 0;
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    overflow: hidden;
}
.code-block-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 4px 10px;
    background: rgba(255,255,255,0.04);
    border-bottom: 1px solid var(--border);
    font-size: 0.72rem;
}
.code-block-lang {
    color: var(--text-muted);
    font-family: var(--mono);
    text-transform: uppercase;
    letter-spacing: 0.5px;
}
.code-block-actions {
    display: flex;
    gap: 4px;
}
.code-block-copy-btn,
.code-block-apply-btn {
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: 3px;
    padding: 2px 8px;
    font-size: 0.72rem;
    cursor: pointer;
    color: var(--text-muted);
    transition: all var(--transition);
    line-height: 1.4;
}
.code-block-copy-btn:hover {
    background: var(--bg-card-hover);
    color: var(--text-primary);
}
.code-block-apply-btn {
    color: var(--accent);
    border-color: var(--accent-glow);
    background: var(--accent-dim);
}
.code-block-apply-btn:hover {
    background: var(--accent-glow);
    color: var(--text-primary);
}
.code-block-wrapper pre {
    margin: 0 !important;
    border: none !important;
    border-radius: 0 !important;
}

/* ═════════════════════════════════════════════════════════════════
   Helper banner — explains what Coder is for, dismissible
   ═════════════════════════════════════════════════════════════════ */
.coder-helper {
    position: relative;
    margin: 10px 12px;
    padding: 12px 44px 12px 14px;
    background: linear-gradient(135deg, rgba(0,212,255,0.07), rgba(167,139,250,0.05));
    border: 1px solid rgba(0,212,255,0.25);
    border-radius: 10px;
    display: flex;
    gap: 12px;
    align-items: flex-start;
    box-shadow: 0 4px 14px rgba(0,0,0,0.18);
}
.coder-helper-icon { font-size: 1.4rem; flex-shrink: 0; opacity: 0.92; line-height: 1; }
.coder-helper-body { flex: 1; min-width: 0; font-size: 0.82rem; line-height: 1.5; }
.coder-helper-title {
    font-weight: 700;
    color: var(--accent, #00d4ff);
    margin-bottom: 4px;
    font-size: 0.92rem;
    letter-spacing: 0.3px;
}
.coder-helper-text { color: var(--text-primary, #e6edf7); margin-bottom: 6px; }
.coder-helper-uses {
    display: flex; flex-wrap: wrap; gap: 4px 14px;
    font-size: 0.76rem; color: var(--text-muted, #94a3b8);
}
.coder-helper-uses strong { color: var(--text-primary, #e6edf7); font-weight: 600; }
.coder-helper-close {
    position: absolute; top: 6px; right: 6px;
    width: 24px; height: 24px;
    border-radius: 50%;
    border: 1px solid rgba(255,255,255,0.08);
    background: rgba(0,0,0,0.25);
    color: var(--text-muted, #94a3b8);
    font-size: 1rem;
    line-height: 1;
    cursor: pointer;
    display: flex; align-items: center; justify-content: center;
    transition: all 0.15s;
}
.coder-helper-close:hover { background: rgba(255,255,255,0.08); color: var(--text-primary, #e6edf7); }
.coder-helper.hidden { display: none; }

/* ═════════════════════════════════════════════════════════════════
   SweetAlert2 dark theme — applies globally to all Swal.fire popups
   in this page so confirm/cancel buttons match the dashboard theme
   ═════════════════════════════════════════════════════════════════ */
.swal2-container .swal2-popup {
    background: var(--bg-card, rgba(15,18,30,0.97)) !important;
    border: 1px solid rgba(0,212,255,0.20) !important;
    border-radius: 12px !important;
    color: var(--text-primary, #e6edf7) !important;
    box-shadow: 0 22px 60px rgba(0,0,0,0.55) !important;
}
.swal2-container .swal2-title { color: var(--text-primary, #e6edf7) !important; font-weight: 600 !important; }
.swal2-container .swal2-html-container { color: var(--text-secondary, #cbd5e1) !important; }
.swal2-container .swal2-input,
.swal2-container .swal2-select,
.swal2-container .swal2-textarea {
    background: var(--bg-input, rgba(0,0,0,0.30)) !important;
    color: var(--text-primary, #e6edf7) !important;
    border: 1px solid var(--border, rgba(255,255,255,0.08)) !important;
}
.swal2-container .swal2-input:focus,
.swal2-container .swal2-select:focus,
.swal2-container .swal2-textarea:focus {
    border-color: var(--accent, #00d4ff) !important;
    box-shadow: 0 0 0 3px rgba(0,212,255,0.12) !important;
}
.swal2-container .swal2-actions { gap: 8px !important; }
.swal2-container .swal2-styled.swal2-confirm {
    background: linear-gradient(135deg, #00b4d8, #00d4ff) !important;
    color: #04141a !important;
    font-weight: 600 !important;
    border: none !important;
    border-radius: 8px !important;
    padding: 9px 22px !important;
    box-shadow: 0 2px 10px rgba(0,212,255,0.25) !important;
}
.swal2-container .swal2-styled.swal2-confirm:hover { transform: translateY(-1px); box-shadow: 0 4px 14px rgba(0,212,255,0.35) !important; }
.swal2-container .swal2-styled.swal2-cancel {
    background: rgba(255,255,255,0.05) !important;
    color: var(--text-secondary, #cbd5e1) !important;
    border: 1px solid var(--border, rgba(255,255,255,0.10)) !important;
    border-radius: 8px !important;
    padding: 9px 22px !important;
    font-weight: 500 !important;
}
.swal2-container .swal2-styled.swal2-cancel:hover { background: rgba(255,255,255,0.10) !important; color: var(--text-primary, #e6edf7) !important; }
.swal2-container .swal2-styled.swal2-deny {
    background: rgba(231,76,60,0.10) !important;
    color: #ff7a87 !important;
    border: 1px solid rgba(231,76,60,0.35) !important;
    border-radius: 8px !important;
    padding: 9px 22px !important;
    font-weight: 500 !important;
}
.swal2-container .swal2-styled.swal2-deny:hover { background: rgba(231,76,60,0.18) !important; }
.swal2-container .swal2-styled:focus { box-shadow: 0 0 0 3px rgba(0,212,255,0.20) !important; }
.swal2-container .swal2-close { color: var(--text-muted, #94a3b8) !important; }
.swal2-container .swal2-close:hover { color: var(--text-primary, #e6edf7) !important; }
.swal2-container .swal2-validation-message {
    background: rgba(231,76,60,0.10) !important;
    color: #ff7a87 !important;
    border-radius: 6px !important;
}
</style>

<!-- ═══════════════════════════════════════════════════════════════
     HTML STRUCTURE
     ═══════════════════════════════════════════════════════════════ -->

<!-- Helper banner — explains what this page is for -->
<div class="coder-helper" id="coderHelper">
    <button class="coder-helper-close" onclick="dismissCoderHelper()" title="Got it — hide forever">×</button>
    <div class="coder-helper-icon">💻</div>
    <div class="coder-helper-body">
        <div class="coder-helper-title">What is this page?</div>
        <div class="coder-helper-text">
            <strong>Coder</strong> is your IDE for writing code with Kali's help — Monaco editor (same as VS Code), file tree, terminal, and a chat panel that knows about your open files. Each project gets its own isolated coding history; nothing here pollutes Kali's main memory.
        </div>
        <div class="coder-helper-uses">
            <span><strong>+ New / 📂 Open</strong> — create a project or open an existing folder (VM or Local)</span>
            <span><strong>Ctrl+S</strong> — save the current file</span>
            <span><strong>Ctrl+Enter</strong> in the chat — send a message to Kali</span>
            <span><strong>⚙️ top-right</strong> — coding settings (context size, history, terminal, etc.)</span>
        </div>
    </div>
</div>

<div class="coding-container">

    <!-- ── Top Bar: Project & Model Selectors ── -->
    <div class="coding-topbar">
        <div class="topbar-section-left">
            <select id="projectSelector" title="Select project">
                <option value="">-- Select Project --</option>
            </select>
            <button id="newProjectBtn" onclick="createNewProject()">+ New</button>
            <button onclick="openExistingProject()" title="Open existing folder as project">📂 Open</button>
            <button onclick="manageProjects()" title="Manage projects" style="font-size:0.78rem;">📋</button>
            <button onclick="saveCurrentFile()" title="Save current file (Ctrl+S)" style="font-size:0.78rem;">💾</button>
        </div>
        <div class="topbar-section-center">
            <span id="projectName">No project open</span>
        </div>
        <div class="topbar-section-right">
            <select id="modelSelector" title="Select coding model">
                <option value="">Loading models...</option>
            </select>
            <div class="topbar-toggles">
                <button class="topbar-toggle-btn" id="toggleFilesBtn" onclick="togglePanel('left')" title="Toggle file tree">📁</button>
                <button class="topbar-toggle-btn" id="toggleChatBtn" onclick="togglePanel('right')" title="Toggle chat">🤖</button>
                <button class="topbar-toggle-btn" id="toggleTermBtn" onclick="togglePanel('bottom')" title="Toggle terminal">⌨️</button>
                <button class="topbar-toggle-btn" onclick="openCodingSettings()" title="Coding settings">⚙️</button>
            </div>
        </div>
    </div>

    <!-- ── Main Area: Left + Center + Right (horizontal) ── -->
    <div class="coding-main-wrapper">
        <div class="coding-main">

            <!-- Left Panel: File Tree -->
            <div class="panel-left" id="panelLeft">
                <div class="panel-header">
                    <span>📁 Files</span>
                    <button class="panel-collapse-btn" onclick="togglePanel('left')" title="Collapse file tree">◀</button>
                </div>
                <div class="panel-content" id="fileTree">
                    <div class="empty-state">Open or create a project</div>
                </div>
            </div>

            <!-- Resize Handle: Left ↔ Center -->
            <div class="resize-handle resize-h" id="resizeLeft"></div>

            <!-- Center Panel: Code Editor -->
            <div class="panel-center" id="panelCenter">
                <div class="editor-tabs" id="editorTabs">
                    <div class="empty-state">Open a file to start editing</div>
                </div>
                <div class="editor-container" id="editorContainer">
                    <!-- Monaco editor will be mounted here -->
                </div>
            </div>

            <!-- Resize Handle: Center ↔ Right -->
            <div class="resize-handle resize-h" id="resizeRight"></div>

            <!-- Right Panel: Coding Chat -->
            <div class="panel-right" id="panelRight">
                <div class="panel-header">
                    <span>🤖 Kali</span>
                    <span class="chat-stats" id="chatStats"></span>
                    <button class="panel-collapse-btn" onclick="togglePanel('right')" title="Collapse chat">▶</button>
                </div>
                <div class="panel-content" id="chatContainer">
                    <div class="chat-messages" id="chatMessages">
                        <div class="empty-state">Ask Kali about your code</div>
                    </div>
                    <div class="chat-input-area">
                        <textarea id="chatInput" placeholder="Ask Kali... (Ctrl+Enter to send)" rows="3"></textarea>
                        <button id="chatSendBtn" onclick="sendChatMessage()">Send</button>
                    </div>
                </div>
            </div>

        </div><!-- /coding-main -->

        <!-- Resize Handle: Main ↔ Bottom -->
        <div class="resize-handle resize-v" id="resizeBottom"></div>

        <!-- Bottom Panel: Terminal -->
        <div class="panel-bottom" id="panelBottom">
            <div class="panel-header">
                <span>⌨️ Terminal</span>
                <button class="panel-collapse-btn" onclick="togglePanel('bottom')" title="Collapse terminal">▼</button>
            </div>
            <div class="panel-content" id="terminalContainer">
                <!-- xterm.js will be mounted here -->
            </div>
        </div>

    </div><!-- /coding-main-wrapper -->

    <!-- ── Context Menu for File Tree (Task 5.2) ── -->
    <div id="treeContextMenu" class="tree-context-menu" style="display:none;">
        <div class="ctx-item" onclick="ctxNewFile()">📄 New File</div>
        <div class="ctx-item" onclick="ctxNewFolder()">📁 New Folder</div>
        <div class="ctx-item" onclick="ctxRename()">✏️ Rename</div>
        <div class="ctx-separator"></div>
        <div class="ctx-item ctx-danger" onclick="ctxDelete()">🗑️ Delete</div>
    </div>

</div><!-- /coding-container -->

<!-- ═══════════════════════════════════════════════════════════════
     JAVASCRIPT — Layout, Resize, Collapse, Stubs
     ═══════════════════════════════════════════════════════════════ -->
<script>
// ── State ──
let currentProjectId = null;
let currentProjectName = '';
let currentProjectType = 'vm'; // 'vm' or 'local'
let currentProjectPath = ''; // VM path for project root
const IDENTITY_CONTENT = <?php echo json_encode($identityContent); ?>;
const PERSONALITY_CONTENT = <?php echo json_encode($personalityContent); ?>;

// ── File System Access API Detection (Task 4.2) ──
const HAS_FILE_SYSTEM_API = 'showDirectoryPicker' in window;
const localProjectHandles = new Map(); // projectId → FileSystemDirectoryHandle

// ── Local File Handles (Task 5.3) ──
const localFileHandles = new Map(); // relativePath → FileSystemFileHandle

// ── Monaco Editor State (Task 6.1) ──
let monacoEditor = null;
let editorTabs = []; // [{path, model, viewState, unsaved, language}]
let activeTabIndex = -1;

// ── DOM References ──
const panelLeft = document.getElementById('panelLeft');
const panelCenter = document.getElementById('panelCenter');
const panelRight = document.getElementById('panelRight');
const panelBottom = document.getElementById('panelBottom');
const resizeLeft = document.getElementById('resizeLeft');
const resizeRight = document.getElementById('resizeRight');
const resizeBottom = document.getElementById('resizeBottom');
const projectSelector = document.getElementById('projectSelector');
const modelSelector = document.getElementById('modelSelector');
const projectNameEl = document.getElementById('projectName');

// ═══════════════════════════════════════════════════════════════
// PANEL RESIZE
// ═══════════════════════════════════════════════════════════════

(function initResize() {
    let activeHandle = null;
    let startX = 0, startY = 0;
    let startSize = 0;

    function onMouseDown(e, handle) {
        e.preventDefault();
        activeHandle = handle;
        startX = e.clientX;
        startY = e.clientY;
        handle.classList.add('active');

        if (handle === resizeLeft) {
            startSize = panelLeft.offsetWidth;
        } else if (handle === resizeRight) {
            startSize = panelRight.offsetWidth;
        } else if (handle === resizeBottom) {
            startSize = panelBottom.offsetHeight;
        }

        document.addEventListener('mousemove', onMouseMove);
        document.addEventListener('mouseup', onMouseUp);
        document.body.style.cursor = handle.classList.contains('resize-h') ? 'col-resize' : 'row-resize';
        document.body.style.userSelect = 'none';
    }

    function onMouseMove(e) {
        if (!activeHandle) return;

        if (activeHandle === resizeLeft) {
            const dx = e.clientX - startX;
            const newWidth = Math.max(120, Math.min(600, startSize + dx));
            panelLeft.style.width = newWidth + 'px';
        } else if (activeHandle === resizeRight) {
            const dx = startX - e.clientX;
            const newWidth = Math.max(200, Math.min(700, startSize + dx));
            panelRight.style.width = newWidth + 'px';
        } else if (activeHandle === resizeBottom) {
            const dy = startY - e.clientY;
            const newHeight = Math.max(80, Math.min(500, startSize + dy));
            panelBottom.style.height = newHeight + 'px';
        }
    }

    function onMouseUp() {
        if (activeHandle) {
            activeHandle.classList.remove('active');
            activeHandle = null;
        }
        document.removeEventListener('mousemove', onMouseMove);
        document.removeEventListener('mouseup', onMouseUp);
        document.body.style.cursor = '';
        document.body.style.userSelect = '';
        saveLayout();
    }

    resizeLeft.addEventListener('mousedown', (e) => onMouseDown(e, resizeLeft));
    resizeRight.addEventListener('mousedown', (e) => onMouseDown(e, resizeRight));
    resizeBottom.addEventListener('mousedown', (e) => onMouseDown(e, resizeBottom));
})();

// ═══════════════════════════════════════════════════════════════
// PANEL COLLAPSE / EXPAND
// ═══════════════════════════════════════════════════════════════

const collapsedPanels = JSON.parse(localStorage.getItem('coding_collapsed_panels') || '{}');

function togglePanel(which) {
    let panel, btn;
    if (which === 'left') {
        panel = panelLeft;
        btn = panel.querySelector('.panel-collapse-btn');
    } else if (which === 'right') {
        panel = panelRight;
        btn = panel.querySelector('.panel-collapse-btn');
    } else if (which === 'bottom') {
        panel = panelBottom;
        btn = panel.querySelector('.panel-collapse-btn');
    } else {
        return;
    }

    const isCollapsed = panel.classList.toggle('collapsed');
    collapsedPanels[which] = isCollapsed;
    localStorage.setItem('coding_collapsed_panels', JSON.stringify(collapsedPanels));

    // Update collapse button icon
    if (which === 'left') {
        btn.textContent = isCollapsed ? '▶' : '◀';
        btn.title = isCollapsed ? 'Expand file tree' : 'Collapse file tree';
        // Hide resize handle when collapsed
        resizeLeft.style.display = isCollapsed ? 'none' : '';
    } else if (which === 'right') {
        btn.textContent = isCollapsed ? '◀' : '▶';
        btn.title = isCollapsed ? 'Expand chat' : 'Collapse chat';
        resizeRight.style.display = isCollapsed ? 'none' : '';
    } else if (which === 'bottom') {
        btn.textContent = isCollapsed ? '▲' : '▼';
        btn.title = isCollapsed ? 'Expand terminal' : 'Collapse terminal';
        resizeBottom.style.display = isCollapsed ? 'none' : '';
    }

    // Update topbar toggle button state
    const toggleBtnMap = { left: 'toggleFilesBtn', right: 'toggleChatBtn', bottom: 'toggleTermBtn' };
    const toggleBtn = document.getElementById(toggleBtnMap[which]);
    if (toggleBtn) {
        toggleBtn.classList.toggle('panel-hidden', isCollapsed);
    }
}

// Restore collapsed state on load
function restoreCollapsedPanels() {
    if (collapsedPanels.left) togglePanel('left');
    if (collapsedPanels.right) togglePanel('right');
    if (collapsedPanels.bottom) togglePanel('bottom');
}

// ═══════════════════════════════════════════════════════════════
// LAYOUT PERSISTENCE
// ═══════════════════════════════════════════════════════════════

function saveLayout() {
    const layout = {
        leftWidth: panelLeft.offsetWidth,
        rightWidth: panelRight.offsetWidth,
        bottomHeight: panelBottom.offsetHeight
    };
    const key = currentProjectId ? `coding_layout_${currentProjectId}` : 'coding_layout_default';
    localStorage.setItem(key, JSON.stringify(layout));
}

function restoreLayout() {
    const key = currentProjectId ? `coding_layout_${currentProjectId}` : 'coding_layout_default';
    const saved = localStorage.getItem(key);
    if (saved) {
        try {
            const layout = JSON.parse(saved);
            if (layout.leftWidth && !collapsedPanels.left) {
                panelLeft.style.width = layout.leftWidth + 'px';
            }
            if (layout.rightWidth && !collapsedPanels.right) {
                panelRight.style.width = layout.rightWidth + 'px';
            }
            if (layout.bottomHeight && !collapsedPanels.bottom) {
                panelBottom.style.height = layout.bottomHeight + 'px';
            }
        } catch (e) {
            console.warn('Failed to restore layout:', e);
        }
    }
}

// ═══════════════════════════════════════════════════════════════
// PROJECT MANAGEMENT (stubs — will be fully implemented in task 4)
// ═══════════════════════════════════════════════════════════════

async function loadProjects() {
    try {
        const resp = await fetch('coding_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'list_projects' })
        });
        const data = await resp.json();
        if (!data.ok) {
            console.error('Failed to load projects:', data.error);
            return;
        }

        projectSelector.innerHTML = '<option value="">-- Select Project --</option>';
        (data.projects || []).forEach(p => {
            const opt = document.createElement('option');
            opt.value = p.id;
            const typeIcon = p.type === 'local' ? '📂' : '🖥️';
            const pathHint = p.type === 'vm' ? ` — ${p.path}` : ' — Local';
            opt.textContent = `${typeIcon} ${p.name}${pathHint}`;
            opt.title = p.path + (p.last_opened_at ? ' | Last: ' + new Date(p.last_opened_at + 'Z').toLocaleString() : '');
            projectSelector.appendChild(opt);
        });

        // Auto-open last project
        const lastProject = localStorage.getItem('coding_last_project');
        if (lastProject) {
            projectSelector.value = lastProject;
            if (projectSelector.value) {
                openProject(parseInt(lastProject));
            }
        }
    } catch (err) {
        console.error('Error loading projects:', err);
    }
}

async function openProject(id) {
    if (!id) return;
    try {
        const resp = await fetch('coding_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'open_project', project_id: id })
        });
        const data = await resp.json();
        if (!data.ok) {
            console.error('Failed to open project:', data.error);
            return;
        }

        currentProjectId = id;
        currentProjectName = data.project.name;
        currentProjectType = data.project.type || 'vm';
        currentProjectPath = data.project.path || '';
        if (currentProjectType === 'vm' && currentProjectPath) {
            projectNameEl.innerHTML = `${currentProjectName} <span class="path-display">→ ${currentProjectPath}</span>`;
        } else if (currentProjectType === 'local') {
            // Show actual folder name from handle, or the stored path from DB
            let localDisplay = currentProjectPath || 'Local Project';
            if (localProjectHandles.has(id)) {
                const handleName = localProjectHandles.get(id).name || currentProjectName;
                localDisplay = handleName;
            }
            // Strip the local:// prefix if present for cleaner display
            if (localDisplay.startsWith('local://')) {
                localDisplay = localDisplay.replace('local://', '');
            }
            // Avoid showing the same name twice (e.g. "Project2 → 📂 Project2")
            if (localDisplay === currentProjectName) {
                projectNameEl.innerHTML = `${currentProjectName} <span class="path-display">→ 📂 Local Project</span>`;
            } else {
                projectNameEl.innerHTML = `${currentProjectName} <span class="path-display">→ 📂 ${localDisplay}</span>`;
            }
        } else {
            projectNameEl.textContent = currentProjectName;
        }
        localStorage.setItem('coding_last_project', id);

        // Restore layout for this project
        restoreLayout();

        // For local projects without a handle, show a friendly prompt
        // Note: showDirectoryPicker() requires a user gesture (click) — it cannot
        // be called automatically on page load. So we show a button instead.
        if (currentProjectType === 'local' && !localProjectHandles.has(id)) {
            document.getElementById('fileTree').innerHTML = `
                <div class="empty-state">
                    📂 Local folder needs to be reconnected<br>
                    <span style="font-size:0.75rem;color:var(--text-muted);display:block;margin:8px 0;">Browser requires you to re-select the folder after restart</span>
                    <button onclick="reopenLocalFolder()" style="background:var(--accent);color:var(--bg-primary);border:none;border-radius:var(--radius-sm);padding:10px 20px;cursor:pointer;font-size:0.85rem;font-weight:600;margin-top:4px;">
                        📂 Select Folder
                    </button>
                </div>`;
            // Still load chat session
            chatSessionId = null;
            chatHistory = [];
            document.getElementById('chatMessages').innerHTML = '<div class="empty-state">Ask Kali about your code</div>';
            document.getElementById('chatStats').textContent = '';
            await ensureChatSession();
            return;
        }

        // Load file tree based on project type
        if (currentProjectType === 'local' && localProjectHandles.has(id)) {
            const handle = localProjectHandles.get(id);
            // Check permission, re-request if needed
            try {
                const perm = await handle.requestPermission({ mode: 'readwrite' });
                if (perm === 'granted') {
                    const fileTreeEl = document.getElementById('fileTree');
                    fileTreeEl.innerHTML = '';
                    await loadLocalFileTree(handle, fileTreeEl);
                } else {
                    document.getElementById('fileTree').innerHTML = '<div class="empty-state">Permission denied. Please re-open the local folder.</div>';
                }
            } catch (err) {
                document.getElementById('fileTree').innerHTML = '<div class="empty-state">Permission revoked. Please re-open the local folder.</div>';
            }
        } else if (currentProjectType === 'vm') {
            await loadFileTree(currentProjectId);
        } else if (currentProjectType === 'local' && !localProjectHandles.has(id)) {
            // This shouldn't happen anymore since we prompt above, but just in case
            document.getElementById('fileTree').innerHTML = `
                <div class="empty-state">
                    Local folder not connected.<br><br>
                    <button onclick="reopenLocalFolder()" style="background:var(--accent);color:var(--bg-primary);border:none;border-radius:var(--radius-sm);padding:8px 16px;cursor:pointer;font-size:0.82rem;font-weight:600;">
                        📂 Select Folder
                    </button>
                </div>`;
        }

        // Restore editor tabs — only for VM projects or local projects with active handle
        if (currentProjectType === 'vm') {
            restoreTabState();
        } else if (currentProjectType === 'local' && localProjectHandles.has(id)) {
            restoreTabState();
        }
        // For local projects without handle, skip tab restore (files aren't accessible)

        // Load chat session for this project
        chatSessionId = null;
        chatHistory = [];
        document.getElementById('chatMessages').innerHTML = '<div class="empty-state">Ask Kali about your code</div>';
        document.getElementById('chatStats').textContent = '';
        await ensureChatSession();
    } catch (err) {
        console.error('Error opening project:', err);
    }
}

function createNewProject() {
    if (typeof Swal !== 'undefined') {
        // Build the local option conditionally based on File System Access API support
        const localOptionHtml = HAS_FILE_SYSTEM_API
            ? '<option value="local">Local (browser)</option>'
            : '';
        const fsNotice = !HAS_FILE_SYSTEM_API
            ? '<p style="font-size:0.75rem;color:var(--text-muted);margin-top:6px;">ℹ️ Local projects require Chrome or Edge desktop.</p>'
            : '';

        Swal.fire({
            title: 'New Project',
            html: `
                <input id="swal-project-name" class="swal2-input" placeholder="Project name" style="background:var(--bg-input);color:var(--text-primary);border-color:var(--border);">
                <select id="swal-project-type" class="swal2-select" style="background:var(--bg-input);color:var(--text-primary);border-color:var(--border);margin-top:8px;">
                    <option value="vm">VM (server-side)</option>
                    ${localOptionHtml}
                </select>
                ${fsNotice}
            `,
            background: 'var(--bg-card)',
            color: 'var(--text-primary)',
            confirmButtonColor: '#00d4ff',
            showCancelButton: true,
            confirmButtonText: 'Create',
            preConfirm: () => {
                const name = document.getElementById('swal-project-name').value.trim();
                const type = document.getElementById('swal-project-type').value;
                if (!name) {
                    Swal.showValidationMessage('Project name is required');
                    return false;
                }
                return { name, type };
            }
        }).then(async (result) => {
            if (!result.isConfirmed) return;

            const { name, type } = result.value;

            // For local projects, invoke showDirectoryPicker first
            if (type === 'local') {
                try {
                    const dirHandle = await window.showDirectoryPicker({ mode: 'readwrite' });
                    // Create project record in DB — pass the actual folder name from the handle
                    const resp = await fetch('coding_api.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ action: 'create_project', name, type: 'local', local_folder: dirHandle.name || name })
                    });
                    const data = await resp.json();
                    if (data.ok) {
                        localProjectHandles.set(data.project_id, dirHandle);
                        await loadProjects();
                        projectSelector.value = data.project_id;
                        openProject(data.project_id);
                    } else {
                        Swal.fire('Error', data.error || 'Failed to create project', 'error');
                    }
                } catch (err) {
                    if (err.name !== 'AbortError') {
                        Swal.fire('Error', 'Failed to open directory: ' + err.message, 'error');
                    }
                }
                return;
            }

            // VM project creation
            try {
                const resp = await fetch('coding_api.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'create_project', name, type })
                });
                const data = await resp.json();
                if (data.ok) {
                    await loadProjects();
                    projectSelector.value = data.project_id;
                    openProject(data.project_id);
                } else {
                    Swal.fire('Error', data.error || 'Failed to create project', 'error');
                }
            } catch (err) {
                Swal.fire('Error', 'Network error: ' + err.message, 'error');
            }
        });
    } else {
        alert('SweetAlert2 not loaded');
    }
}

// ═══════════════════════════════════════════════════════════════
// OPEN EXISTING PROJECT — Open a folder as a project
// ═══════════════════════════════════════════════════════════════

async function openExistingProject() {
    // Build options based on browser capabilities
    const localOptionHtml = HAS_FILE_SYSTEM_API
        ? '<option value="local">📂 Local Folder (from your device)</option>'
        : '';
    const fsNotice = !HAS_FILE_SYSTEM_API
        ? '<p style="font-size:0.75rem;color:var(--text-muted);margin-top:6px;">ℹ️ Local folders require Chrome or Edge desktop.</p>'
        : '';

    // Fetch existing VM project directories
    let vmFolders = [];
    try {
        const resp = await fetch('coding_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'list_vm_folders' })
        });
        const data = await resp.json();
        if (data.ok) vmFolders = data.folders || [];
    } catch (e) {}

    // Build VM folder options
    let vmFolderOptions = vmFolders.map(f =>
        `<option value="vm:${f.name}">${f.name} ${f.registered ? '(already registered)' : ''}</option>`
    ).join('');

    if (vmFolders.length === 0) {
        vmFolderOptions = '<option value="" disabled>No folders found in /home/kali/projects/</option>';
    }

    const { value: choice } = await Swal.fire({
        title: '📂 Open Project',
        html: `
            <div style="text-align:left;">
                <label style="font-size:0.82rem;font-weight:600;color:var(--text-secondary);display:block;margin-bottom:6px;">Source</label>
                <select id="swal-open-source" class="swal2-select" style="background:var(--bg-input);color:var(--text-primary);border-color:var(--border);width:100%;margin-bottom:12px;">
                    <option value="vm">🖥️ VM Folder (/home/kali/projects/)</option>
                    ${localOptionHtml}
                </select>
                ${fsNotice}

                <div id="swal-vm-picker" style="margin-top:8px;">
                    <label style="font-size:0.82rem;font-weight:600;color:var(--text-secondary);display:block;margin-bottom:6px;">Select Folder</label>
                    <select id="swal-vm-folder" class="swal2-select" style="background:var(--bg-input);color:var(--text-primary);border-color:var(--border);width:100%;">
                        <option value="">-- Choose a folder --</option>
                        ${vmFolderOptions}
                    </select>
                    <p style="font-size:0.72rem;color:var(--text-muted);margin-top:6px;">Or enter a custom path:</p>
                    <input id="swal-vm-custom" class="swal2-input" placeholder="/home/kali/projects/my-project"
                        style="background:var(--bg-input);color:var(--text-primary);border-color:var(--border);font-size:0.82rem;font-family:var(--mono);width:100%;box-sizing:border-box;">
                </div>
            </div>
        `,
        background: 'var(--bg-card)',
        color: 'var(--text-primary)',
        confirmButtonColor: '#00d4ff',
        showCancelButton: true,
        confirmButtonText: 'Open',
        width: 450,
        didOpen: () => {
            document.getElementById('swal-open-source').addEventListener('change', function() {
                document.getElementById('swal-vm-picker').style.display = this.value === 'vm' ? 'block' : 'none';
            });
        },
        preConfirm: () => {
            const source = document.getElementById('swal-open-source').value;
            if (source === 'local') return { source: 'local' };

            const folder = document.getElementById('swal-vm-folder').value;
            const custom = document.getElementById('swal-vm-custom').value.trim();

            if (custom) return { source: 'vm', path: custom };
            if (folder && folder.startsWith('vm:')) return { source: 'vm', name: folder.replace('vm:', '') };

            Swal.showValidationMessage('Please select a folder or enter a path');
            return false;
        }
    });

    if (!choice) return;

    if (choice.source === 'local') {
        // Open local folder via File System Access API
        try {
            const dirHandle = await window.showDirectoryPicker({ mode: 'readwrite' });
            const folderName = dirHandle.name;

            // Check if this folder is already registered as a project
            const listResp = await fetch('coding_api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'list_projects' })
            });
            const listData = await listResp.json();
            const existing = (listData.projects || []).find(p =>
                p.type === 'local' && (p.path === 'local://' + folderName || p.name === folderName)
            );

            if (existing) {
                // Re-open existing project with new handle
                localProjectHandles.set(existing.id, dirHandle);
                await loadProjects();
                projectSelector.value = existing.id;
                currentProjectId = null;
                openProject(existing.id);
                return;
            }

            // Register as new project
            const resp = await fetch('coding_api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'create_project', name: folderName, type: 'local', local_folder: folderName })
            });
            const data = await resp.json();
            if (data.ok) {
                localProjectHandles.set(data.project_id, dirHandle);
                await loadProjects();
                projectSelector.value = data.project_id;
                openProject(data.project_id);
            } else {
                Swal.fire('Error', data.error || 'Failed to register project', 'error');
            }
        } catch (err) {
            if (err.name !== 'AbortError') {
                Swal.fire('Error', 'Failed to open folder: ' + err.message, 'error');
            }
        }
    } else {
        // Open VM folder
        const folderName = choice.name || '';
        const customPath = choice.path || '';
        const projectPath = customPath || '/home/kali/projects/' + folderName;
        const projectName = folderName || projectPath.split('/').filter(Boolean).pop();

        // Check if already registered
        const listResp = await fetch('coding_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'list_projects' })
        });
        const listData = await listResp.json();
        const existing = (listData.projects || []).find(p => p.type === 'vm' && p.path === projectPath);

        if (existing) {
            // Already registered — just open it
            await loadProjects();
            projectSelector.value = existing.id;
            currentProjectId = null;
            openProject(existing.id);
            return;
        }

        // Register the existing folder as a project (don't create a new directory)
        try {
            const resp = await fetch('coding_api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'open_existing_folder', name: projectName, path: projectPath })
            });
            const data = await resp.json();
            if (data.ok) {
                await loadProjects();
                projectSelector.value = data.project_id;
                openProject(data.project_id);
            } else {
                Swal.fire('Error', data.error || 'Failed to open folder', 'error');
            }
        } catch (err) {
            Swal.fire('Error', 'Network error: ' + err.message, 'error');
        }
    }
}

// ── Re-open local folder (handle expired after page reload) ──
async function reopenLocalFolder() {
    if (!currentProjectId || currentProjectType !== 'local') return;
    try {
        const dirHandle = await window.showDirectoryPicker({ mode: 'readwrite' });
        localProjectHandles.set(currentProjectId, dirHandle);
        localFileHandles.clear();

        // Update the project name display with the actual folder name
        const folderName = dirHandle.name || currentProjectName;
        if (folderName !== currentProjectName) {
            projectNameEl.innerHTML = `${currentProjectName} <span class="path-display">→ 📂 ${folderName}</span>`;
        } else {
            projectNameEl.innerHTML = `${currentProjectName} <span class="path-display">→ 📂 Local Project</span>`;
        }

        // Load the file tree
        const fileTreeEl = document.getElementById('fileTree');
        fileTreeEl.innerHTML = '<div class="empty-state">Loading...</div>';
        fileTreeEl.innerHTML = '';
        await loadLocalFileTree(dirHandle, fileTreeEl);

        // Check if tree is empty
        if (fileTreeEl.children.length === 0) {
            fileTreeEl.innerHTML = '<div class="empty-state">Empty folder — right-click to create files</div>';
        }

        // Restore editor tabs now that we have the handle
        restoreTabState();

        // Load chat session
        chatSessionId = null;
        chatHistory = [];
        document.getElementById('chatMessages').innerHTML = '<div class="empty-state">Ask Kali about your code</div>';
        document.getElementById('chatStats').textContent = '';
        await ensureChatSession();

    } catch (err) {
        if (err.name !== 'AbortError') {
            Swal.fire('Error', 'Failed to open directory: ' + err.message, 'error');
        }
    }
}

// ── Manage Projects — list all with delete option ──
async function manageProjects() {
    try {
        const resp = await fetch('coding_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'list_projects' })
        });
        const data = await resp.json();
        if (!data.ok) {
            Swal.fire('Error', data.error || 'Failed to load projects', 'error');
            return;
        }

        const projects = data.projects || [];
        if (projects.length === 0) {
            Swal.fire({
                title: '📋 Projects',
                html: '<p style="color:var(--text-muted);">No projects yet. Click "+ New" to create one.</p>',
                background: 'var(--bg-card)',
                color: 'var(--text-primary)',
                confirmButtonColor: '#00d4ff',
            });
            return;
        }

        let html = '<div style="text-align:left;max-height:400px;overflow-y:auto;">';
        projects.forEach(p => {
            const isActive = currentProjectId == p.id;
            const typeLabel = p.type === 'local' ? '📂 Local' : '🖥️ VM';
            const lastOpened = p.last_opened_at ? new Date(p.last_opened_at + 'Z').toLocaleString() : 'Never';
            const created = p.created_at ? new Date(p.created_at + 'Z').toLocaleDateString() : '';
            const activeBadge = isActive ? ' <span style="color:var(--accent);font-size:0.7rem;">● ACTIVE</span>' : '';

            html += `<div style="padding:10px 12px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;gap:10px;">
                <div style="flex:1;min-width:0;">
                    <div style="font-weight:600;font-size:0.88rem;color:var(--text-primary);">${p.name}${activeBadge}</div>
                    <div style="font-size:0.72rem;color:var(--text-muted);margin-top:2px;">${typeLabel} · Created ${created}</div>
                    <div style="font-size:0.7rem;color:var(--text-muted);font-family:var(--mono);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${p.type === 'vm' ? p.path : 'Browser filesystem'}</div>
                    <div style="font-size:0.7rem;color:var(--text-muted);margin-top:1px;">Last opened: ${lastOpened}</div>
                </div>
                <div style="display:flex;gap:6px;flex-shrink:0;">
                    <button onclick="manageOpenProject(${p.id},'${p.type}')" style="background:var(--accent-dim);color:var(--accent);border:1px solid var(--accent-glow);border-radius:4px;padding:4px 10px;cursor:pointer;font-size:0.75rem;">Open</button>
                    <button onclick="manageDeleteProject(${p.id},'${p.name.replace(/'/g, "\\'")}','${p.type}')" style="background:var(--red-dim, rgba(239,68,68,0.1));color:var(--red, #ef4444);border:1px solid rgba(239,68,68,0.25);border-radius:4px;padding:4px 10px;cursor:pointer;font-size:0.75rem;">🗑️</button>
                </div>
            </div>`;
        });
        html += '</div>';

        Swal.fire({
            title: '📋 Projects (' + projects.length + ')',
            html: html,
            background: 'var(--bg-card)',
            color: 'var(--text-primary)',
            confirmButtonColor: '#00d4ff',
            confirmButtonText: 'Close',
            width: 550,
        });
    } catch (err) {
        Swal.fire('Error', 'Network error: ' + err.message, 'error');
    }
}

async function manageOpenProject(id, type) {
    // Close the manage modal, then open the project after a brief delay
    // to let SweetAlert finish its close animation
    Swal.close();
    setTimeout(() => {
        projectSelector.value = id;
        currentProjectId = null;
        openProject(id);
    }, 300);
}

async function manageDeleteProject(id, name, type) {
    const deleteFilesOption = type === 'vm'
        ? '<br><label style="font-size:0.8rem;color:var(--text-muted);"><input type="checkbox" id="swal-delete-files" style="margin-right:6px;">Also delete project files from disk</label>'
        : '';

    const confirm = await Swal.fire({
        title: 'Delete Project',
        html: `Are you sure you want to delete <strong>"${name}"</strong>?${deleteFilesOption}`,
        icon: 'warning',
        background: 'var(--bg-card)',
        color: 'var(--text-primary)',
        confirmButtonColor: '#e74c3c',
        showCancelButton: true,
        confirmButtonText: 'Delete',
    });
    if (!confirm.isConfirmed) return;

    const deleteFiles = type === 'vm' && document.getElementById('swal-delete-files')?.checked;

    try {
        const resp = await fetch('coding_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'delete_project', project_id: id, delete_files: deleteFiles })
        });
        const data = await resp.json();
        if (data.ok) {
            // If we deleted the active project, clear state
            if (currentProjectId == id) {
                currentProjectId = null;
                currentProjectName = '';
                currentProjectPath = '';
                projectNameEl.textContent = 'No project open';
                document.getElementById('fileTree').innerHTML = '<div class="empty-state">Open or create a project</div>';
                document.getElementById('chatMessages').innerHTML = '<div class="empty-state">Ask Kali about your code</div>';
                chatSessionId = null;
                chatHistory = [];
            }
            await loadProjects();
            Swal.fire({ title: 'Deleted', text: `"${name}" has been deleted.`, icon: 'success', timer: 1500, showConfirmButton: false, background: 'var(--bg-card)', color: 'var(--text-primary)' });
        } else {
            Swal.fire('Error', data.error || 'Failed to delete project', 'error');
        }
    } catch (err) {
        Swal.fire('Error', 'Network error: ' + err.message, 'error');
    }
}

// Project selector change handler
projectSelector.addEventListener('change', async function() {
    const id = parseInt(this.value);
    if (!id) {
        currentProjectId = null;
        currentProjectName = '';
        projectNameEl.textContent = 'No project open';
        return;
    }

    // Check for unsaved changes before switching projects
    const hasUnsaved = editorTabs.some(t => t.unsaved);
    if (hasUnsaved) {
        const previousValue = currentProjectId || '';
        const result = await Swal.fire({
            title: 'Unsaved Changes',
            text: 'You have unsaved files. Save before switching projects?',
            icon: 'warning',
            background: 'var(--bg-card)',
            color: 'var(--text-primary)',
            showDenyButton: true,
            showCancelButton: true,
            confirmButtonText: 'Save & Switch',
            denyButtonText: 'Switch Without Saving',
            cancelButtonText: 'Stay',
            confirmButtonColor: '#00d4ff',
            denyButtonColor: '#6c757d',
        });

        if (result.isConfirmed) {
            // Save all unsaved tabs then switch
            for (let i = 0; i < editorTabs.length; i++) {
                if (editorTabs[i].unsaved) {
                    switchTab(i);
                    await saveCurrentFile();
                }
            }
            openProject(id);
        } else if (result.isDenied) {
            // Discard and switch
            editorTabs.forEach(t => t.unsaved = false);
            openProject(id);
        } else {
            // Cancel — revert dropdown to previous project
            projectSelector.value = previousValue;
        }
        return;
    }

    openProject(id);
});

// ═══════════════════════════════════════════════════════════════
// MODEL SELECTOR (stub — will be fully implemented in task 9)
// ═══════════════════════════════════════════════════════════════

async function loadModels() {
    const models = [];

    // Fetch from both Ollama servers
    const servers = [
        { url: '/ollama-host/api/tags', label: 'Host' },
        { url: '/ollama-local/api/tags', label: 'Local' }
    ];

    for (const server of servers) {
        try {
            const resp = await fetch(server.url);
            if (resp.ok) {
                const data = await resp.json();
                (data.models || []).forEach(m => {
                    models.push({
                        name: m.name,
                        source: server.label,
                        size: m.size
                    });
                });
            }
        } catch (err) {
            console.warn(`Failed to fetch models from ${server.label}:`, err.message);
        }
    }

    modelSelector.innerHTML = '';
    if (models.length === 0) {
        modelSelector.innerHTML = '<option value="">No models available</option>';
        return;
    }

    models.forEach(m => {
        const opt = document.createElement('option');
        opt.value = JSON.stringify({ name: m.name, source: m.source });
        opt.textContent = `${m.name} (${m.source})`;
        modelSelector.appendChild(opt);
    });

    // Restore last selected model
    const lastModel = localStorage.getItem('coding_selected_model');
    if (lastModel) {
        for (let i = 0; i < modelSelector.options.length; i++) {
            if (modelSelector.options[i].value === lastModel) {
                modelSelector.selectedIndex = i;
                break;
            }
        }
    }
}

// Persist model selection
modelSelector.addEventListener('change', function() {
    localStorage.setItem('coding_selected_model', this.value);
});

// ═══════════════════════════════════════════════════════════════
// CODING CHAT — Streaming, File Context, Session Persistence
// ═══════════════════════════════════════════════════════════════

let chatSessionId = null;
let chatHistory = []; // [{role, content}] for Ollama context
let isChatStreaming = false;
let chatAbortController = null;

// ── Get selected model info ──
function getSelectedModel() {
    const val = modelSelector.value;
    if (!val) return null;
    try {
        return JSON.parse(val);
    } catch (e) {
        return { name: val, source: 'Host' };
    }
}

// ── Get Ollama proxy URL for the selected model ──
function getOllamaUrl() {
    const model = getSelectedModel();
    if (!model) return '/ollama-host/api/chat';
    return model.source === 'Local' ? '/ollama-local/api/chat' : '/ollama-host/api/chat';
}

// ── Build file context from active editor tab ──
function buildFileContext() {
    if (!monacoEditor || activeTabIndex < 0 || !editorTabs[activeTabIndex]) return null;

    const tab = editorTabs[activeTabIndex];
    const selection = monacoEditor.getSelection();
    const model = monacoEditor.getModel();
    if (!model) return null;

    let content, isSelection = false, startLine = 0, endLine = 0;

    // Check if there's a non-empty selection
    if (selection && !selection.isEmpty()) {
        content = model.getValueInRange(selection);
        isSelection = true;
        startLine = selection.startLineNumber;
        endLine = selection.endLineNumber;
    } else {
        content = model.getValue();
    }

    // Truncate at 30K chars
    const MAX_CONTEXT = codingSettings.maxContextChars;
    let truncated = false;
    if (content.length > MAX_CONTEXT) {
        content = content.substring(0, MAX_CONTEXT);
        truncated = true;
    }

    const language = tab.language || getLanguageFromPath(tab.path);

    return {
        path: tab.path,
        language: language,
        content: content,
        isSelection: isSelection,
        startLine: startLine,
        endLine: endLine,
        truncated: truncated
    };
}

// ── Format file context for the prompt ──
function formatFileContextPrompt(ctx) {
    if (!ctx) return '';
    let header = `--- File Context ---\nFile: ${ctx.path} (${ctx.language})`;
    if (ctx.isSelection) {
        header += `\nLines ${ctx.startLine}-${ctx.endLine} selected`;
    }
    if (ctx.truncated) {
        header += `\n[Truncated at 30,000 characters]`;
    }
    return `${header}\n\`\`\`${ctx.language}\n${ctx.content}\n\`\`\`\n--- End File Context ---\n\n`;
}

// ── Render a basic markdown string to HTML ──
let codeBlockCounter = 0;
const codeBlockStore = new Map(); // blockId → raw code string

// Escape all HTML in a string — used to sanitize untrusted message content
// before applying markdown. This prevents raw HTML in chat messages (like
// stray <button> tags from prior conversations) from rendering as real DOM.
function escapeHtml(s) {
    return String(s)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function renderMarkdown(text) {
    // 1) Extract fenced code blocks first, replace with placeholders so their
    //    content survives the upcoming HTML-escape pass.
    const codeSlots = [];
    text = text.replace(/```(\w*)\n([\s\S]*?)```/g, function(match, lang, code) {
        const blockId = 'codeblock-' + (codeBlockCounter++);
        const langLabel = lang || 'plaintext';
        const escaped = escapeHtml(code);
        codeBlockStore.set(blockId, code);
        const slotId = '\x01CODESLOT' + codeSlots.length + '\x01';
        codeSlots.push(`<div class="code-block-wrapper" data-block-id="${blockId}">
            <div class="code-block-header">
                <span class="code-block-lang">${escapeHtml(langLabel)}</span>
                <div class="code-block-actions">
                    <button class="code-block-copy-btn" onclick="copyCodeBlock('${blockId}')" title="Copy to clipboard">📋 Copy</button>
                    <button class="code-block-apply-btn" onclick="applyCodeBlock('${blockId}')" title="Apply to editor">✅ Apply</button>
                </div>
            </div>
            <pre><code class="language-${escapeHtml(langLabel)}">${escaped}</code></pre>
        </div>`);
        return slotId;
    });

    // 2) Escape all remaining HTML in the message body so stray <button>
    //    tags from old or malformed messages render as text, not real DOM.
    text = escapeHtml(text);

    // 3) Apply inline markdown ON the escaped text. Tags we emit here are
    //    literal HTML — they re-introduce intentional formatting only.
    text = text.replace(/`([^`]+)`/g, '<code>$1</code>');
    text = text.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
    text = text.replace(/\*(.+?)\*/g, '<em>$1</em>');
    text = text.replace(/\n\n/g, '</p><p>');
    text = text.replace(/\n/g, '<br>');
    text = '<p>' + text + '</p>';

    // 4) Restore code block slots
    text = text.replace(/\x01CODESLOT(\d+)\x01/g, function(_, idx) {
        return codeSlots[parseInt(idx, 10)] || '';
    });
    return text;
}

// ── Apply code block content to the editor ──
async function applyCodeBlock(blockId) {
    // Get raw code from the in-memory store
    const code = codeBlockStore.get(blockId);
    if (!code) {
        console.warn('Code block not found:', blockId);
        return;
    }

    if (!monacoEditor) {
        Swal.fire('No Editor', 'Monaco editor is not initialized.', 'warning');
        return;
    }

    // Case 1: No file open — prompt to create a new file
    if (activeTabIndex < 0 || !editorTabs[activeTabIndex]) {
        const { value: fileName } = await Swal.fire({
            title: 'Create New File',
            text: 'No file is open. Create a new file with this code?',
            input: 'text',
            inputPlaceholder: 'filename.ext',
            background: 'var(--bg-card)',
            color: 'var(--text-primary)',
            confirmButtonColor: '#00d4ff',
            showCancelButton: true,
            confirmButtonText: 'Create & Apply',
            inputValidator: (v) => { if (!v || !v.trim()) return 'File name is required'; }
        });
        if (!fileName) return;

        const filePath = fileName.trim();

        if (currentProjectType === 'local' && localProjectHandles.has(currentProjectId)) {
            // Create local file
            try {
                const handle = localProjectHandles.get(currentProjectId);
                const parts = filePath.split('/');
                let dirHandle = handle;
                for (let i = 0; i < parts.length - 1; i++) {
                    dirHandle = await dirHandle.getDirectoryHandle(parts[i], { create: true });
                }
                const fileHandle = await dirHandle.getFileHandle(parts[parts.length - 1], { create: true });
                const writable = await fileHandle.createWritable();
                await writable.write(code);
                await writable.close();
                localFileHandles.set(filePath, fileHandle);

                // Refresh tree and open the file
                const fileTreeEl = document.getElementById('fileTree');
                fileTreeEl.innerHTML = '';
                localFileHandles.clear();
                await loadLocalFileTree(handle, fileTreeEl);
                await openFileInEditor(filePath);
            } catch (err) {
                Swal.fire('Error', 'Failed to create file: ' + err.message, 'error');
            }
        } else if (currentProjectType === 'vm' && currentProjectId) {
            // Create VM file
            try {
                const resp = await fetch('coding_api.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'create_file', project_id: currentProjectId, path: filePath, content: code })
                });
                const data = await resp.json();
                if (data.ok) {
                    await loadFileTree(currentProjectId);
                    await openFileInEditor(filePath);
                } else {
                    Swal.fire('Error', data.error || 'Failed to create file', 'error');
                }
            } catch (err) {
                Swal.fire('Error', 'Network error: ' + err.message, 'error');
            }
        }
        return;
    }

    // If inline diff is enabled, show diff view instead of direct replace
    if (codingSettings.inlineDiff) {
        showDiffView(code, blockId);
        return;
    }

    // Direct apply (no diff)
    applyCodeDirect(code, blockId);
}

// ── Apply code directly without diff ──
function applyCodeDirect(code, blockId) {
    const selection = monacoEditor.getSelection();
    if (selection && !selection.isEmpty()) {
        monacoEditor.executeEdits('apply-code', [{
            range: selection,
            text: code,
            forceMoveMarkers: true
        }]);
    } else {
        const model = monacoEditor.getModel();
        if (model) {
            const fullRange = model.getFullModelRange();
            monacoEditor.executeEdits('apply-code', [{
                range: fullRange,
                text: code,
                forceMoveMarkers: true
            }]);
        }
    }

    // Mark tab as unsaved
    if (activeTabIndex >= 0 && editorTabs[activeTabIndex]) {
        editorTabs[activeTabIndex].unsaved = true;
        renderEditorTabs();
    }

    showApplyFeedback(blockId);
}

// ── Show diff view using Monaco's diff editor ──
function showDiffView(newCode, blockId) {
    if (!monacoEditor || activeTabIndex < 0 || !editorTabs[activeTabIndex]) return;

    const currentModel = monacoEditor.getModel();
    if (!currentModel) return;

    const originalCode = currentModel.getValue();
    const language = editorTabs[activeTabIndex].language || 'plaintext';
    const fileName = editorTabs[activeTabIndex].path.split('/').pop();

    // Save current editor view state
    editorTabs[activeTabIndex].viewState = monacoEditor.saveViewState();

    // Hide the normal editor and show diff container
    const editorContainer = document.getElementById('editorContainer');
    const diffContainer = document.createElement('div');
    diffContainer.id = 'diffContainer';
    diffContainer.style.cssText = 'position:absolute;top:0;left:0;right:0;bottom:0;z-index:100;display:flex;flex-direction:column;';

    // Diff header with accept/reject buttons
    const diffHeader = document.createElement('div');
    diffHeader.style.cssText = 'display:flex;align-items:center;justify-content:space-between;padding:6px 12px;background:var(--bg-secondary);border-bottom:1px solid var(--border);z-index:101;';
    diffHeader.innerHTML = `
        <span style="font-size:0.82rem;color:var(--text-secondary);font-weight:600;">
            📝 Review Changes — ${fileName}
        </span>
        <div style="display:flex;gap:8px;">
            <button id="diffRejectBtn" style="background:var(--red-dim, rgba(239,68,68,0.1));color:var(--red, #ef4444);border:1px solid rgba(239,68,68,0.25);border-radius:4px;padding:5px 14px;cursor:pointer;font-size:0.8rem;font-weight:600;">
                ✕ Reject
            </button>
            <button id="diffAcceptBtn" style="background:var(--accent);color:var(--bg-primary);border:none;border-radius:4px;padding:5px 14px;cursor:pointer;font-size:0.8rem;font-weight:600;">
                ✓ Accept Changes
            </button>
        </div>
    `;

    const diffEditorContainer = document.createElement('div');
    diffEditorContainer.id = 'diffEditorMount';
    diffEditorContainer.style.cssText = 'flex:1;overflow:hidden;';

    diffContainer.appendChild(diffHeader);
    diffContainer.appendChild(diffEditorContainer);
    editorContainer.appendChild(diffContainer);

    // Create Monaco diff editor
    const originalModel = monaco.editor.createModel(originalCode, language);
    const modifiedModel = monaco.editor.createModel(newCode, language);

    const diffEditor = monaco.editor.createDiffEditor(diffEditorContainer, {
        theme: 'kali-dark',
        automaticLayout: true,
        readOnly: true,
        renderSideBySide: true,
        fontSize: codingSettings.fontSize,
        minimap: { enabled: false },
        scrollBeyondLastLine: false,
    });

    diffEditor.setModel({
        original: originalModel,
        modified: modifiedModel,
    });

    // Accept button — apply the new code
    document.getElementById('diffAcceptBtn').addEventListener('click', () => {
        // Close diff view
        diffEditor.dispose();
        originalModel.dispose();
        modifiedModel.dispose();
        diffContainer.remove();

        // Apply the code
        const model = monacoEditor.getModel();
        if (model) {
            const fullRange = model.getFullModelRange();
            monacoEditor.executeEdits('apply-code', [{
                range: fullRange,
                text: newCode,
                forceMoveMarkers: true
            }]);
        }

        // Mark as unsaved
        if (activeTabIndex >= 0 && editorTabs[activeTabIndex]) {
            editorTabs[activeTabIndex].unsaved = true;
            renderEditorTabs();
        }

        showApplyFeedback(blockId);
    });

    // Reject button — close diff view without changes
    document.getElementById('diffRejectBtn').addEventListener('click', () => {
        diffEditor.dispose();
        originalModel.dispose();
        modifiedModel.dispose();
        diffContainer.remove();

        // Restore view state
        if (editorTabs[activeTabIndex] && editorTabs[activeTabIndex].viewState) {
            monacoEditor.restoreViewState(editorTabs[activeTabIndex].viewState);
        }
        monacoEditor.focus();
    });
}

// ── Visual feedback after applying code ──
function showApplyFeedback(blockId) {
    const btn = document.querySelector(`[onclick="applyCodeBlock('${blockId}')"]`);
    if (btn) {
        const origText = btn.textContent;
        btn.textContent = '✅ Applied!';
        btn.style.background = 'var(--green, #22c55e)';
        btn.style.color = '#fff';
        setTimeout(() => {
            btn.textContent = origText;
            btn.style.background = '';
            btn.style.color = '';
        }, 2000);
    }
}

// ── Copy code block to clipboard ──
function copyCodeBlock(blockId) {
    // Get raw code from the in-memory store
    const code = codeBlockStore.get(blockId);
    if (!code) {
        console.warn('Code block not found:', blockId);
        return;
    }

    navigator.clipboard.writeText(code).then(() => {
        const btn = document.querySelector(`[onclick="copyCodeBlock('${blockId}')"]`);
        if (btn) {
            const origText = btn.textContent;
            btn.textContent = '📋 Copied!';
            setTimeout(() => { btn.textContent = origText; }, 1500);
        }
    }).catch(err => {
        console.warn('Copy failed:', err);
    });
}

// ── Add a message bubble to the chat ──
function addChatBubble(role, content, meta = '') {
    const messagesEl = document.getElementById('chatMessages');
    // Remove empty state
    const emptyState = messagesEl.querySelector('.empty-state');
    if (emptyState) emptyState.remove();

    const bubble = document.createElement('div');
    bubble.className = `chat-msg ${role}`;

    const metaEl = document.createElement('div');
    metaEl.className = 'chat-msg-meta';
    metaEl.textContent = role === 'user' ? '👤 You' : '🤖 Kali';
    if (meta) {
        const metaSpan = document.createElement('span');
        metaSpan.textContent = meta;
        metaEl.appendChild(metaSpan);
    }

    const contentEl = document.createElement('div');
    contentEl.className = 'chat-msg-content';
    if (role === 'user') {
        contentEl.textContent = content;
    } else {
        contentEl.innerHTML = renderMarkdown(content);
    }

    bubble.appendChild(metaEl);
    bubble.appendChild(contentEl);
    messagesEl.appendChild(bubble);

    // Auto-scroll
    messagesEl.scrollTop = messagesEl.scrollHeight;

    return { bubble, contentEl, metaEl };
}

// ── Ensure a chat session exists for the current project ──
async function ensureChatSession() {
    if (chatSessionId) return chatSessionId;
    if (!currentProjectId) return null;

    // Try to load existing session
    try {
        const resp = await fetch('coding_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'list_sessions', project_id: currentProjectId })
        });
        const data = await resp.json();
        if (data.ok && data.sessions && data.sessions.length > 0) {
            chatSessionId = data.sessions[0].id;
            // Load existing messages into history
            await loadChatSession(chatSessionId);
            return chatSessionId;
        }
    } catch (e) {
        console.warn('Failed to list sessions:', e);
    }

    // Create new session
    try {
        const resp = await fetch('coding_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'create_session', project_id: currentProjectId, title: 'Coding Session' })
        });
        const data = await resp.json();
        if (data.ok) {
            chatSessionId = data.session_id;
            chatHistory = [];
            return chatSessionId;
        }
    } catch (e) {
        console.warn('Failed to create session:', e);
    }
    return null;
}

// ── Load chat session messages ──
async function loadChatSession(sessionId) {
    try {
        const resp = await fetch('coding_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'load_session', session_id: sessionId })
        });
        const data = await resp.json();
        if (data.ok && data.messages) {
            const messagesEl = document.getElementById('chatMessages');
            messagesEl.innerHTML = '';
            chatHistory = [];

            data.messages.forEach(msg => {
                if (msg.role === 'user' || msg.role === 'assistant') {
                    addChatBubble(msg.role, msg.content);
                    chatHistory.push({ role: msg.role, content: msg.content });
                }
            });

            if (data.messages.length === 0) {
                messagesEl.innerHTML = '<div class="empty-state">Ask Kali about your code</div>';
            }
        }
    } catch (e) {
        console.warn('Failed to load session:', e);
    }
}

// ── Save a message to the database ──
async function saveChatMessage(role, content, fileContext = null, model = null, tokens = 0) {
    if (!chatSessionId) return;
    try {
        await fetch('coding_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'send_message',
                session_id: chatSessionId,
                role: role,
                content: content,
                file_context: fileContext ? JSON.stringify({ path: fileContext.path, language: fileContext.language, truncated: fileContext.truncated }) : null,
                model: model,
                tokens: tokens
            })
        });
    } catch (e) {
        console.warn('Failed to save message:', e);
    }
}

// ── Get project file listing from the tree DOM ──
function getProjectFileList() {
    const treeItems = document.querySelectorAll('#fileTree .tree-item');
    if (treeItems.length === 0) return null;

    const lines = [];
    treeItems.forEach(item => {
        const path = item.dataset.path || '';
        const type = item.dataset.type || 'file';
        const depth = path.split('/').length - 1;
        const indent = '  '.repeat(depth);
        const prefix = type === 'dir' ? '📁 ' : '📄 ';
        lines.push(indent + prefix + path);
    });

    // Cap at 100 lines to avoid bloating the prompt
    if (lines.length > 100) {
        return lines.slice(0, 100).join('\n') + `\n... and ${lines.length - 100} more files`;
    }
    return lines.join('\n');
}

// ── Main send function ──
async function sendChatMessage() {
    const input = document.getElementById('chatInput');
    const message = input.value.trim();
    if (!message || isChatStreaming) return;

    const model = getSelectedModel();
    if (!model) {
        Swal.fire('No Model', 'Please select a model from the dropdown.', 'warning');
        return;
    }

    // Ensure session exists
    await ensureChatSession();

    // Build file context
    const fileCtx = buildFileContext();
    const fileContextPrompt = formatFileContextPrompt(fileCtx);

    // Show file context badge if applicable
    if (fileCtx) {
        const messagesEl = document.getElementById('chatMessages');
        const emptyState = messagesEl.querySelector('.empty-state');
        if (emptyState) emptyState.remove();
        const badge = document.createElement('div');
        badge.className = 'chat-file-context-badge';
        badge.textContent = `📂 ${fileCtx.path}` + (fileCtx.isSelection ? ` (lines ${fileCtx.startLine}-${fileCtx.endLine})` : '');
        messagesEl.appendChild(badge);
    }

    // Add user bubble
    addChatBubble('user', message);
    input.value = '';

    // Build the full user message with file context
    const fullUserMessage = fileContextPrompt + message;

    // Add to history
    chatHistory.push({ role: 'user', content: fullUserMessage });

    // Save user message to DB
    saveChatMessage('user', message, fileCtx, model.name);

    // Build project context for system prompt — STRICT project path enforcement
    let projectContext = '';
    if (currentProjectId && currentProjectName) {
        projectContext = `\n\n=== STRICT PROJECT CONTEXT ===`;
        projectContext += `\nPROJECT NAME: "${currentProjectName}"`;
        if (currentProjectType === 'vm' && currentProjectPath) {
            projectContext += `\nPROJECT ROOT: ${currentProjectPath}`;
            projectContext += `\n\nCRITICAL RULES — YOU MUST FOLLOW THESE:`;
            projectContext += `\n1. ALL file operations MUST use this project root: ${currentProjectPath}`;
            projectContext += `\n2. NEVER create, read, write, or reference files outside ${currentProjectPath}`;
            projectContext += `\n3. When creating a file, the FULL path is: ${currentProjectPath}/<filename>`;
            projectContext += `\n4. When creating a file in a subfolder: ${currentProjectPath}/<subfolder>/<filename>`;
            projectContext += `\n5. Do NOT use ~/Desktop, /home/kali/Desktop, /tmp, or any other location`;
            projectContext += `\n6. If Master asks to "create a file" or "save a file", it goes in ${currentProjectPath}/`;
            projectContext += `\n7. You are LOCKED to this project folder. No exceptions.`;
            projectContext += `\n\nExample: To create test.bat → [CMD]cat > ${currentProjectPath}/test.bat << 'EOF'\n...\nEOF[/CMD]`;
        } else if (currentProjectType === 'local') {
            projectContext += `\nTYPE: Local browser project (File System Access API)`;
            projectContext += `\n\nCRITICAL RULES — YOU MUST FOLLOW THESE:`;
            projectContext += `\n1. This is a LOCAL project — files live on Master's device, NOT on the VM`;
            projectContext += `\n2. Do NOT use [CMD] tags to create or modify files — the VM cannot access local files`;
            projectContext += `\n3. Instead, provide the complete file content in a code block`;
            projectContext += `\n4. Master will save it using the editor's Ctrl+S or the Apply button`;
            projectContext += `\n5. If Master asks to "create a file", provide the code and say "Save this as <filename>"`;
        }

        // Add project file listing so Kali knows what's in the project
        const fileList = getProjectFileList();
        if (fileList) {
            projectContext += `\n\nPROJECT FILES:\n${fileList}`;
        }

        projectContext += `\n=== END PROJECT CONTEXT ===`;
    }

    // Build system prompt
    const systemPrompt = IDENTITY_CONTENT + '\n\n' + PERSONALITY_CONTENT +
        '\n\nYou are in CODING ASSISTANT mode. Focus on helping with code. ' +
        'Be direct, provide working code, explain your reasoning. ' +
        'Read the file context carefully before responding. ' +
        'When suggesting code changes, show the complete modified code.' +
        projectContext;

    // Build messages array for Ollama
    const ollamaMessages = [
        { role: 'system', content: systemPrompt },
        ...chatHistory.slice(-codingSettings.maxChatHistory) // Keep recent messages for context window
    ];

    // Start streaming
    isChatStreaming = true;
    chatAbortController = new AbortController();
    const sendBtn = document.getElementById('chatSendBtn');
    sendBtn.textContent = 'Stop';
    sendBtn.onclick = stopChatStream;

    // Create assistant bubble with streaming cursor
    const { bubble, contentEl, metaEl } = addChatBubble('assistant', '');
    contentEl.innerHTML = '<span class="chat-streaming-cursor"></span>';

    const statsEl = document.getElementById('chatStats');
    const startTime = performance.now();
    let tokenCount = 0;
    let fullResponse = '';

    try {
        const resp = await fetch(getOllamaUrl(), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                model: model.name,
                messages: ollamaMessages,
                stream: true
            }),
            signal: chatAbortController.signal
        });

        if (!resp.ok) {
            throw new Error(`Ollama returned ${resp.status}: ${resp.statusText}`);
        }

        const reader = resp.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';

        while (true) {
            const { done, value } = await reader.read();
            if (done) break;

            buffer += decoder.decode(value, { stream: true });
            const lines = buffer.split('\n');
            buffer = lines.pop(); // Keep incomplete line in buffer

            for (const line of lines) {
                if (!line.trim()) continue;
                try {
                    const json = JSON.parse(line);
                    if (json.message && json.message.content) {
                        fullResponse += json.message.content;
                        tokenCount++;

                        // Update content with rendered markdown + cursor
                        contentEl.innerHTML = renderMarkdown(fullResponse) + '<span class="chat-streaming-cursor"></span>';

                        // Auto-scroll chat during streaming
                        const chatMsgs = document.getElementById('chatMessages');
                        chatMsgs.scrollTop = chatMsgs.scrollHeight;

                        // Update stats
                        const elapsed = (performance.now() - startTime) / 1000;
                        const tokPerSec = elapsed > 0 ? (tokenCount / elapsed).toFixed(1) : '0';
                        statsEl.textContent = `${tokPerSec} tok/s · ${elapsed.toFixed(1)}s`;
                    }
                    if (json.done) {
                        // Final stats from Ollama
                        const elapsed = (performance.now() - startTime) / 1000;
                        const tokPerSec = elapsed > 0 ? (tokenCount / elapsed).toFixed(1) : '0';
                        statsEl.textContent = `${tokPerSec} tok/s · ${elapsed.toFixed(1)}s`;
                    }
                } catch (e) {
                    // Skip malformed JSON lines
                }
            }
        }
    } catch (err) {
        if (err.name === 'AbortError') {
            fullResponse += '\n\n*[Stopped by user]*';
        } else {
            fullResponse = `⚠️ Error: ${err.message}`;
            console.error('Chat stream error:', err);
        }
    }

    // Finalize the bubble — remove cursor, render final markdown
    contentEl.innerHTML = renderMarkdown(fullResponse);

    // Syntax highlight code blocks (skip already-highlighted ones)
    contentEl.querySelectorAll('pre code').forEach(block => {
        if (typeof hljs !== 'undefined' && !block.dataset.highlighted) {
            try {
                hljs.highlightElement(block);
            } catch (e) {
                // Ignore highlight errors
            }
        }
    });

    // Auto-scroll
    const messagesEl = document.getElementById('chatMessages');
    messagesEl.scrollTop = messagesEl.scrollHeight;

    // Add to history
    chatHistory.push({ role: 'assistant', content: fullResponse });

    // Save assistant message to DB
    saveChatMessage('assistant', fullResponse, null, model.name, tokenCount);

    // Reset UI
    isChatStreaming = false;
    chatAbortController = null;
    sendBtn.textContent = 'Send';
    sendBtn.onclick = sendChatMessage;
}

function stopChatStream() {
    if (chatAbortController) {
        chatAbortController.abort();
    }
}

// Allow Ctrl+Enter to send chat
document.getElementById('chatInput').addEventListener('keydown', function(e) {
    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
        e.preventDefault();
        if (isChatStreaming) {
            stopChatStream();
        } else {
            sendChatMessage();
        }
    }
});

// ═══════════════════════════════════════════════════════════════
// UNSAVED CHANGES — Intercept nav link clicks with SweetAlert
// ═══════════════════════════════════════════════════════════════

(function initNavGuard() {
    // Intercept all nav links + logout link in the header
    document.querySelectorAll('.navbar a.nav-item, .topbar-logout').forEach(link => {
        link.addEventListener('click', function(e) {
            const hasUnsaved = editorTabs.some(t => t.unsaved);
            if (!hasUnsaved) return; // No unsaved changes — navigate normally

            e.preventDefault();
            const targetHref = this.href;

            Swal.fire({
                title: 'Unsaved Changes',
                text: 'You have unsaved files. Save before leaving?',
                icon: 'warning',
                background: 'var(--bg-card)',
                color: 'var(--text-primary)',
                showDenyButton: true,
                showCancelButton: true,
                confirmButtonText: 'Save & Leave',
                denyButtonText: 'Leave Without Saving',
                cancelButtonText: 'Stay',
                confirmButtonColor: '#00d4ff',
                denyButtonColor: '#6c757d',
            }).then(async (result) => {
                if (result.isConfirmed) {
                    // Save all unsaved tabs, then navigate
                    for (let i = 0; i < editorTabs.length; i++) {
                        if (editorTabs[i].unsaved) {
                            // Temporarily switch to each unsaved tab to save it
                            switchTab(i);
                            await saveCurrentFile();
                        }
                    }
                    window.location.href = targetHref;
                } else if (result.isDenied) {
                    // Discard changes and navigate
                    // Clear unsaved flags so beforeunload doesn't also fire
                    editorTabs.forEach(t => t.unsaved = false);
                    window.location.href = targetHref;
                }
                // Cancel — do nothing, stay on page
            });
        });
    });
})();

// ═══════════════════════════════════════════════════════════════
// FILE TREE — VM Projects (Task 5.1)
// ═══════════════════════════════════════════════════════════════

function getFileIcon(name, type) {
    if (type === 'dir') return '📁';
    const ext = name.split('.').pop().toLowerCase();
    const iconMap = {
        'py': '🐍', 'pyw': '🐍',
        'js': '📜', 'mjs': '📜', 'cjs': '📜', 'jsx': '📜',
        'ts': '📜', 'tsx': '📜',
        'php': '🐘',
        'html': '🌐', 'htm': '🌐', 'vue': '🌐', 'svelte': '🌐',
        'css': '🎨', 'scss': '🎨', 'sass': '🎨', 'less': '🎨',
        'json': '📋', 'yaml': '📋', 'yml': '📋', 'toml': '📋',
        'md': '📝', 'markdown': '📝', 'txt': '📝',
        'sh': '⚙️', 'bash': '⚙️', 'zsh': '⚙️',
        'sql': '🗃️',
        'rb': '💎',
        'java': '☕', 'kt': '☕', 'kts': '☕',
        'c': '🔧', 'cpp': '🔧', 'cc': '🔧', 'h': '🔧', 'hpp': '🔧',
        'go': '🔵',
        'rs': '🦀',
        'swift': '🐦',
        'r': '📊',
        'lua': '🌙',
        'xml': '📰', 'svg': '📰',
        'png': '🖼️', 'jpg': '🖼️', 'jpeg': '🖼️', 'gif': '🖼️', 'webp': '🖼️', 'ico': '🖼️',
        'zip': '📦', 'tar': '📦', 'gz': '📦', '7z': '📦',
        'lock': '🔒',
    };
    return iconMap[ext] || '📄';
}

async function loadFileTree(projectId, path = '.', parentEl = null, depth = 0, autoExpand = true) {
    const MAX_AUTO_EXPAND_DEPTH = codingSettings.autoExpandDepth;
    const fileTreeEl = parentEl || document.getElementById('fileTree');

    // If root call, clear the tree
    if (!parentEl) {
        fileTreeEl.innerHTML = '<div class="empty-state">Loading...</div>';
    }

    try {
        const resp = await fetch('coding_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'list_directory', project_id: projectId, path })
        });
        const data = await resp.json();
        if (!data.ok) {
            if (!parentEl) fileTreeEl.innerHTML = '<div class="empty-state">Failed to load files: ' + (data.error || '') + '</div>';
            return;
        }

        if (!parentEl) fileTreeEl.innerHTML = '';

        const files = data.files || [];
        if (files.length === 0 && !parentEl) {
            fileTreeEl.innerHTML = '<div class="empty-state">Empty project — right-click to create files</div>';
            return;
        }

        for (const f of files) {
            const relativePath = path === '.' ? f.name : path + '/' + f.name;
            const isDir = f.type === 'dir';

            const item = document.createElement('div');
            item.className = 'tree-item';
            item.dataset.path = relativePath;
            item.dataset.type = f.type;
            item.dataset.name = f.name;

            const indent = document.createElement('span');
            indent.className = 'tree-indent';
            indent.style.paddingLeft = (depth * 16) + 'px';

            const toggle = document.createElement('span');
            toggle.className = 'tree-toggle' + (isDir ? '' : ' hidden');
            toggle.textContent = '▶';

            const icon = document.createElement('span');
            icon.className = 'tree-icon';
            icon.textContent = getFileIcon(f.name, f.type);

            const name = document.createElement('span');
            name.className = 'tree-name';
            name.textContent = f.name;

            item.appendChild(indent);
            item.appendChild(toggle);
            item.appendChild(icon);
            item.appendChild(name);
            fileTreeEl.appendChild(item);

            if (isDir) {
                const childContainer = document.createElement('div');
                childContainer.className = 'tree-children';
                childContainer.dataset.path = relativePath;
                fileTreeEl.appendChild(childContainer);

                // Auto-expand directories on initial load (up to MAX depth)
                if (autoExpand && depth < MAX_AUTO_EXPAND_DEPTH) {
                    toggle.classList.add('expanded');
                    childContainer.classList.add('expanded');
                    await loadFileTree(projectId, relativePath, childContainer, depth + 1, true);
                }

                // Click to expand/collapse folder
                item.addEventListener('click', async (e) => {
                    e.stopPropagation();
                    const isExpanded = childContainer.classList.contains('expanded');
                    if (isExpanded) {
                        childContainer.classList.remove('expanded');
                        toggle.classList.remove('expanded');
                    } else {
                        toggle.classList.add('expanded');
                        childContainer.classList.add('expanded');
                        // Lazy-load children if not yet loaded
                        if (childContainer.children.length === 0) {
                            await loadFileTree(projectId, relativePath, childContainer, depth + 1, false);
                        }
                    }
                });

                // Right-click context menu
                item.addEventListener('contextmenu', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    showTreeContextMenu(e, relativePath, f.type, f.name);
                });
            } else {
                // Click to open file in editor
                item.addEventListener('click', (e) => {
                    e.stopPropagation();
                    // Remove active from all tree items
                    document.querySelectorAll('.tree-item.active').forEach(el => el.classList.remove('active'));
                    item.classList.add('active');
                    openFileInEditor(relativePath);
                });

                // Right-click context menu
                item.addEventListener('contextmenu', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    showTreeContextMenu(e, relativePath, f.type, f.name);
                });
            }
        }
    } catch (err) {
        console.error('Error loading file tree:', err);
        if (!parentEl) fileTreeEl.innerHTML = '<div class="empty-state">Error loading files</div>';
    }
}

// ═══════════════════════════════════════════════════════════════
// CONTEXT MENU — File Tree (Task 5.2)
// ═══════════════════════════════════════════════════════════════

let ctxTargetPath = '';
let ctxTargetType = '';
let ctxTargetName = '';

function showTreeContextMenu(e, path, type, name) {
    ctxTargetPath = path;
    ctxTargetType = type;
    ctxTargetName = name;
    const menu = document.getElementById('treeContextMenu');
    menu.style.display = 'block';
    menu.style.left = e.clientX + 'px';
    menu.style.top = e.clientY + 'px';

    // Ensure menu stays within viewport
    const rect = menu.getBoundingClientRect();
    if (rect.right > window.innerWidth) {
        menu.style.left = (window.innerWidth - rect.width - 5) + 'px';
    }
    if (rect.bottom > window.innerHeight) {
        menu.style.top = (window.innerHeight - rect.height - 5) + 'px';
    }
}

function hideTreeContextMenu() {
    document.getElementById('treeContextMenu').style.display = 'none';
}

// Hide context menu on click anywhere
document.addEventListener('click', hideTreeContextMenu);
document.addEventListener('contextmenu', function(e) {
    // Only hide if not clicking on a tree item
    if (!e.target.closest('.tree-item')) {
        hideTreeContextMenu();
    }
});

async function ctxNewFile() {
    hideTreeContextMenu();
    const parentPath = ctxTargetType === 'dir' ? ctxTargetPath : ctxTargetPath.substring(0, ctxTargetPath.lastIndexOf('/')) || '.';

    const { value: fileName } = await Swal.fire({
        title: 'New File',
        input: 'text',
        inputPlaceholder: 'filename.ext',
        background: 'var(--bg-card)',
        color: 'var(--text-primary)',
        confirmButtonColor: '#00d4ff',
        showCancelButton: true,
        inputValidator: (v) => { if (!v || !v.trim()) return 'File name is required'; }
    });
    if (!fileName) return;

    const newPath = parentPath === '.' ? fileName.trim() : parentPath + '/' + fileName.trim();

    if (currentProjectType === 'local' && localProjectHandles.has(currentProjectId)) {
        try {
            const handle = localProjectHandles.get(currentProjectId);
            const parts = newPath.split('/');
            let dirHandle = handle;
            for (let i = 0; i < parts.length - 1; i++) {
                dirHandle = await dirHandle.getDirectoryHandle(parts[i]);
            }
            const fileHandle = await dirHandle.getFileHandle(parts[parts.length - 1], { create: true });
            const writable = await fileHandle.createWritable();
            await writable.write('');
            await writable.close();
            // Refresh tree
            const fileTreeEl = document.getElementById('fileTree');
            fileTreeEl.innerHTML = '';
            localFileHandles.clear();
            await loadLocalFileTree(handle, fileTreeEl);
        } catch (err) {
            Swal.fire('Error', 'Failed to create file: ' + err.message, 'error');
        }
    } else {
        try {
            const resp = await fetch('coding_api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'create_file', project_id: currentProjectId, path: newPath, content: '' })
            });
            const data = await resp.json();
            if (data.ok) {
                await loadFileTree(currentProjectId);
            } else {
                Swal.fire('Error', data.error || 'Failed to create file', 'error');
            }
        } catch (err) {
            Swal.fire('Error', 'Network error: ' + err.message, 'error');
        }
    }
}

async function ctxNewFolder() {
    hideTreeContextMenu();
    const parentPath = ctxTargetType === 'dir' ? ctxTargetPath : ctxTargetPath.substring(0, ctxTargetPath.lastIndexOf('/')) || '.';

    const { value: folderName } = await Swal.fire({
        title: 'New Folder',
        input: 'text',
        inputPlaceholder: 'folder-name',
        background: 'var(--bg-card)',
        color: 'var(--text-primary)',
        confirmButtonColor: '#00d4ff',
        showCancelButton: true,
        inputValidator: (v) => { if (!v || !v.trim()) return 'Folder name is required'; }
    });
    if (!folderName) return;

    const newPath = parentPath === '.' ? folderName.trim() : parentPath + '/' + folderName.trim();

    if (currentProjectType === 'local' && localProjectHandles.has(currentProjectId)) {
        try {
            const handle = localProjectHandles.get(currentProjectId);
            const parts = newPath.split('/');
            let dirHandle = handle;
            for (const part of parts) {
                dirHandle = await dirHandle.getDirectoryHandle(part, { create: true });
            }
            const fileTreeEl = document.getElementById('fileTree');
            fileTreeEl.innerHTML = '';
            localFileHandles.clear();
            await loadLocalFileTree(handle, fileTreeEl);
        } catch (err) {
            Swal.fire('Error', 'Failed to create folder: ' + err.message, 'error');
        }
    } else {
        try {
            const resp = await fetch('coding_api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'create_folder', project_id: currentProjectId, path: newPath })
            });
            const data = await resp.json();
            if (data.ok) {
                await loadFileTree(currentProjectId);
            } else {
                Swal.fire('Error', data.error || 'Failed to create folder', 'error');
            }
        } catch (err) {
            Swal.fire('Error', 'Network error: ' + err.message, 'error');
        }
    }
}

async function ctxRename() {
    hideTreeContextMenu();
    const { value: newName } = await Swal.fire({
        title: 'Rename',
        input: 'text',
        inputValue: ctxTargetName,
        background: 'var(--bg-card)',
        color: 'var(--text-primary)',
        confirmButtonColor: '#00d4ff',
        showCancelButton: true,
        inputValidator: (v) => { if (!v || !v.trim()) return 'Name is required'; }
    });
    if (!newName || newName.trim() === ctxTargetName) return;

    const parentDir = ctxTargetPath.substring(0, ctxTargetPath.lastIndexOf('/'));
    const newPath = parentDir ? parentDir + '/' + newName.trim() : newName.trim();

    if (currentProjectType === 'local' && localProjectHandles.has(currentProjectId)) {
        // File System Access API: rename = copy content to new name + delete old
        try {
            const handle = localProjectHandles.get(currentProjectId);

            if (ctxTargetType === 'file') {
                // Read old file content
                const oldFileHandle = localFileHandles.get(ctxTargetPath);
                if (!oldFileHandle) {
                    Swal.fire('Error', 'File handle not found. Try refreshing the tree.', 'error');
                    return;
                }
                const oldFile = await oldFileHandle.getFile();
                const content = await oldFile.text();

                // Navigate to parent directory
                const parts = ctxTargetPath.split('/');
                let dirHandle = handle;
                for (let i = 0; i < parts.length - 1; i++) {
                    dirHandle = await dirHandle.getDirectoryHandle(parts[i]);
                }

                // Create new file with content
                const newFileHandle = await dirHandle.getFileHandle(newName.trim(), { create: true });
                const writable = await newFileHandle.createWritable();
                await writable.write(content);
                await writable.close();

                // Delete old file
                await dirHandle.removeEntry(parts[parts.length - 1]);

                // Update file handles map
                localFileHandles.delete(ctxTargetPath);
                localFileHandles.set(newPath, newFileHandle);
            } else {
                // Folders can't be easily renamed via File System Access API
                Swal.fire('Info', 'Folder rename is not supported for local projects. Create a new folder and move files manually.', 'info');
                return;
            }

            // Update editor tabs
            editorTabs.forEach(tab => {
                if (tab.path === ctxTargetPath || tab.path.startsWith(ctxTargetPath + '/')) {
                    tab.path = tab.path.replace(ctxTargetPath, newPath);
                }
            });
            renderEditorTabs();

            // Refresh tree
            const fileTreeEl = document.getElementById('fileTree');
            fileTreeEl.innerHTML = '';
            localFileHandles.clear();
            await loadLocalFileTree(handle, fileTreeEl);
        } catch (err) {
            Swal.fire('Error', 'Rename failed: ' + err.message, 'error');
        }
    } else {
        try {
            const resp = await fetch('coding_api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'rename', project_id: currentProjectId, old_path: ctxTargetPath, new_path: newPath })
            });
            const data = await resp.json();
            if (data.ok) {
                // Update any open editor tabs referencing the old path
                editorTabs.forEach(tab => {
                    if (tab.path === ctxTargetPath || tab.path.startsWith(ctxTargetPath + '/')) {
                        tab.path = tab.path.replace(ctxTargetPath, newPath);
                    }
                });
                renderEditorTabs();
                await loadFileTree(currentProjectId);
            } else {
                Swal.fire('Error', data.error || 'Failed to rename', 'error');
            }
        } catch (err) {
            Swal.fire('Error', 'Network error: ' + err.message, 'error');
        }
    }
}

async function ctxDelete() {
    hideTreeContextMenu();

    // Optionally skip confirmation based on settings
    if (codingSettings.confirmOnDelete) {
        const confirm = await Swal.fire({
            title: 'Delete',
            text: `Are you sure you want to delete "${ctxTargetName}"?`,
            icon: 'warning',
            background: 'var(--bg-card)',
            color: 'var(--text-primary)',
            confirmButtonColor: '#e74c3c',
            showCancelButton: true,
            confirmButtonText: 'Delete',
        });
        if (!confirm.isConfirmed) return;
    }

    if (currentProjectType === 'local' && localProjectHandles.has(currentProjectId)) {
        try {
            const handle = localProjectHandles.get(currentProjectId);
            const parts = ctxTargetPath.split('/');
            let dirHandle = handle;
            for (let i = 0; i < parts.length - 1; i++) {
                dirHandle = await dirHandle.getDirectoryHandle(parts[i]);
            }
            await dirHandle.removeEntry(parts[parts.length - 1], { recursive: true });
            // Close any open tabs for deleted files
            editorTabs = editorTabs.filter(t => t.path !== ctxTargetPath && !t.path.startsWith(ctxTargetPath + '/'));
            if (activeTabIndex >= editorTabs.length) activeTabIndex = editorTabs.length - 1;
            renderEditorTabs();
            if (activeTabIndex >= 0) switchTab(activeTabIndex);
            const fileTreeEl = document.getElementById('fileTree');
            fileTreeEl.innerHTML = '';
            localFileHandles.clear();
            await loadLocalFileTree(handle, fileTreeEl);
        } catch (err) {
            Swal.fire('Error', 'Failed to delete: ' + err.message, 'error');
        }
    } else {
        try {
            const resp = await fetch('coding_api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'delete', project_id: currentProjectId, path: ctxTargetPath })
            });
            const data = await resp.json();
            if (data.ok) {
                // Close any open tabs for deleted files
                editorTabs = editorTabs.filter(t => t.path !== ctxTargetPath && !t.path.startsWith(ctxTargetPath + '/'));
                if (activeTabIndex >= editorTabs.length) activeTabIndex = editorTabs.length - 1;
                renderEditorTabs();
                if (activeTabIndex >= 0) switchTab(activeTabIndex);
                await loadFileTree(currentProjectId);
            } else {
                Swal.fire('Error', data.error || 'Failed to delete', 'error');
            }
        } catch (err) {
            Swal.fire('Error', 'Network error: ' + err.message, 'error');
        }
    }
}

// ═══════════════════════════════════════════════════════════════
// LOCAL FILE TREE — File System Access API (Task 5.3)
// ═══════════════════════════════════════════════════════════════

async function loadLocalFileTree(handle, parentEl, path = '', depth = 0) {
    try {
        // Collect entries and sort: dirs first, then files, alphabetically
        const entries = [];
        for await (const entry of handle.values()) {
            entries.push(entry);
        }
        entries.sort((a, b) => {
            if (a.kind !== b.kind) return a.kind === 'directory' ? -1 : 1;
            return a.name.localeCompare(b.name, undefined, { sensitivity: 'base' });
        });

        for (const entry of entries) {
            // Skip hidden files/folders starting with .
            if (entry.name.startsWith('.')) continue;

            const relativePath = path ? path + '/' + entry.name : entry.name;
            const isDir = entry.kind === 'directory';

            const item = document.createElement('div');
            item.className = 'tree-item';
            item.dataset.path = relativePath;
            item.dataset.type = isDir ? 'dir' : 'file';
            item.dataset.name = entry.name;

            const indent = document.createElement('span');
            indent.className = 'tree-indent';
            indent.style.paddingLeft = (depth * 16) + 'px';

            const toggle = document.createElement('span');
            toggle.className = 'tree-toggle' + (isDir ? '' : ' hidden');
            toggle.textContent = '▶';

            const icon = document.createElement('span');
            icon.className = 'tree-icon';
            icon.textContent = getFileIcon(entry.name, isDir ? 'dir' : 'file');

            const name = document.createElement('span');
            name.className = 'tree-name';
            name.textContent = entry.name;

            item.appendChild(indent);
            item.appendChild(toggle);
            item.appendChild(icon);
            item.appendChild(name);
            parentEl.appendChild(item);

            if (isDir) {
                const childContainer = document.createElement('div');
                childContainer.className = 'tree-children';
                childContainer.dataset.path = relativePath;
                parentEl.appendChild(childContainer);

                item.addEventListener('click', async (e) => {
                    e.stopPropagation();
                    const isExpanded = childContainer.classList.contains('expanded');
                    if (isExpanded) {
                        childContainer.classList.remove('expanded');
                        toggle.classList.remove('expanded');
                    } else {
                        toggle.classList.add('expanded');
                        childContainer.classList.add('expanded');
                        if (childContainer.children.length === 0) {
                            await loadLocalFileTree(entry, childContainer, relativePath, depth + 1);
                        }
                    }
                });

                item.addEventListener('contextmenu', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    showTreeContextMenu(e, relativePath, 'dir', entry.name);
                });
            } else {
                // Store file handle for later read/write
                localFileHandles.set(relativePath, entry);

                item.addEventListener('click', (e) => {
                    e.stopPropagation();
                    document.querySelectorAll('.tree-item.active').forEach(el => el.classList.remove('active'));
                    item.classList.add('active');
                    openFileInEditor(relativePath);
                });

                item.addEventListener('contextmenu', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    showTreeContextMenu(e, relativePath, 'file', entry.name);
                });
            }
        }
    } catch (err) {
        console.error('Error loading local file tree:', err);
        parentEl.innerHTML = '<div class="empty-state">Error reading directory</div>';
    }
}

// ═══════════════════════════════════════════════════════════════
// MONACO EDITOR — Integration & Tab Management (Task 6.1)
// ═══════════════════════════════════════════════════════════════

function getLanguageFromPath(filePath) {
    const ext = filePath.split('.').pop().toLowerCase();
    const map = {
        'js': 'javascript', 'mjs': 'javascript', 'cjs': 'javascript', 'jsx': 'javascript',
        'ts': 'typescript', 'tsx': 'typescript',
        'py': 'python', 'pyw': 'python',
        'php': 'php',
        'html': 'html', 'htm': 'html', 'vue': 'html', 'svelte': 'html',
        'css': 'css', 'scss': 'scss', 'sass': 'scss', 'less': 'less',
        'json': 'json',
        'xml': 'xml', 'svg': 'xml',
        'yaml': 'yaml', 'yml': 'yaml',
        'md': 'markdown', 'markdown': 'markdown',
        'sql': 'sql',
        'sh': 'shell', 'bash': 'shell', 'zsh': 'shell',
        'bat': 'bat', 'cmd': 'bat',
        'ps1': 'powershell',
        'rb': 'ruby',
        'java': 'java',
        'c': 'c', 'h': 'c',
        'cpp': 'cpp', 'cc': 'cpp', 'cxx': 'cpp', 'hpp': 'cpp',
        'cs': 'csharp',
        'go': 'go',
        'rs': 'rust',
        'swift': 'swift',
        'kt': 'kotlin', 'kts': 'kotlin',
        'r': 'r',
        'lua': 'lua',
        'pl': 'perl', 'pm': 'perl',
        'ini': 'ini', 'toml': 'ini', 'conf': 'ini', 'cfg': 'ini',
        'dockerfile': 'dockerfile',
        'makefile': 'makefile',
        'graphql': 'graphql', 'gql': 'graphql',
        'dart': 'dart',
    };
    // Handle special filenames
    const basename = filePath.split('/').pop().toLowerCase();
    const nameMap = {
        'dockerfile': 'dockerfile', 'makefile': 'makefile',
        'gemfile': 'ruby', 'rakefile': 'ruby',
        '.gitignore': 'ini', '.env': 'ini',
    };
    if (nameMap[basename]) return nameMap[basename];
    return map[ext] || 'plaintext';
}

async function openFileInEditor(filePath) {
    if (!monacoEditor) {
        console.warn('Monaco editor not yet initialized');
        return;
    }

    // Check if file is already open in a tab
    const existingIndex = editorTabs.findIndex(t => t.path === filePath);
    if (existingIndex >= 0) {
        switchTab(existingIndex);
        return;
    }

    // Read file content
    let content = '';
    let language = getLanguageFromPath(filePath);

    if (currentProjectType === 'local' && localFileHandles.has(filePath)) {
        try {
            const fileHandle = localFileHandles.get(filePath);
            const file = await fileHandle.getFile();
            content = await file.text();
        } catch (err) {
            console.error('Error reading local file:', err);
            Swal.fire('Error', 'Failed to read file: ' + err.message, 'error');
            return;
        }
    } else {
        try {
            const resp = await fetch('coding_api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'read_file', project_id: currentProjectId, path: filePath })
            });
            const data = await resp.json();
            if (!data.ok) {
                Swal.fire('Error', data.error || 'Failed to read file', 'error');
                return;
            }
            content = data.content || '';
            if (data.language) language = data.language;
        } catch (err) {
            Swal.fire('Error', 'Network error: ' + err.message, 'error');
            return;
        }
    }

    // Create Monaco model for this file
    const uri = monaco.Uri.parse('file:///' + filePath);
    let model = monaco.editor.getModel(uri);
    if (model) {
        model.setValue(content);
    } else {
        model = monaco.editor.createModel(content, language, uri);
    }

    // Add tab
    const tab = { path: filePath, model, viewState: null, unsaved: false, language };
    editorTabs.push(tab);
    activeTabIndex = editorTabs.length - 1;

    // Set the model on the editor
    monacoEditor.setModel(model);
    renderEditorTabs();
    saveTabState();
}

function switchTab(index) {
    if (index < 0 || index >= editorTabs.length) return;
    if (!monacoEditor) return;

    // Save current view state
    if (activeTabIndex >= 0 && activeTabIndex < editorTabs.length) {
        editorTabs[activeTabIndex].viewState = monacoEditor.saveViewState();
    }

    activeTabIndex = index;
    const tab = editorTabs[index];

    // Set model and restore view state
    monacoEditor.setModel(tab.model);
    if (tab.viewState) {
        monacoEditor.restoreViewState(tab.viewState);
    }
    monacoEditor.focus();

    renderEditorTabs();
    saveTabState();

    // Highlight active file in tree
    document.querySelectorAll('.tree-item.active').forEach(el => el.classList.remove('active'));
    const treeItem = document.querySelector(`.tree-item[data-path="${CSS.escape(tab.path)}"]`);
    if (treeItem) treeItem.classList.add('active');
}

async function closeTab(index) {
    if (index < 0 || index >= editorTabs.length) return;

    const tab = editorTabs[index];

    // Prompt to save if unsaved
    if (tab.unsaved) {
        const result = await Swal.fire({
            title: 'Unsaved Changes',
            text: `Save changes to ${tab.path.split('/').pop()}?`,
            icon: 'question',
            background: 'var(--bg-card)',
            color: 'var(--text-primary)',
            showDenyButton: true,
            showCancelButton: true,
            confirmButtonText: 'Save',
            denyButtonText: 'Discard',
            confirmButtonColor: '#00d4ff',
        });
        if (result.isConfirmed) {
            await saveCurrentFile();
        } else if (result.isDismissed && !result.isDenied) {
            return; // User cancelled
        }
    }

    // Dispose the Monaco model
    if (tab.model) {
        tab.model.dispose();
    }

    // Remove tab
    editorTabs.splice(index, 1);

    // Adjust active index
    if (editorTabs.length === 0) {
        activeTabIndex = -1;
        if (monacoEditor) monacoEditor.setModel(null);
    } else if (index <= activeTabIndex) {
        activeTabIndex = Math.max(0, activeTabIndex - 1);
        switchTab(activeTabIndex);
    }

    renderEditorTabs();
    saveTabState();
}

function renderEditorTabs() {
    const tabBar = document.getElementById('editorTabs');
    if (editorTabs.length === 0) {
        tabBar.innerHTML = '<div class="empty-state">Open a file to start editing</div>';
        return;
    }

    tabBar.innerHTML = '';
    editorTabs.forEach((tab, i) => {
        const tabEl = document.createElement('div');
        tabEl.className = 'editor-tab' + (i === activeTabIndex ? ' active' : '') + (tab.unsaved ? ' unsaved' : '');

        const fileName = tab.path.split('/').pop();
        const dot = document.createElement('span');
        dot.className = 'unsaved-dot';

        const nameSpan = document.createElement('span');
        nameSpan.textContent = fileName;

        const closeBtn = document.createElement('span');
        closeBtn.className = 'tab-close';
        closeBtn.textContent = '✕';
        closeBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            closeTab(i);
        });

        tabEl.appendChild(dot);
        tabEl.appendChild(nameSpan);
        tabEl.appendChild(closeBtn);

        tabEl.addEventListener('click', () => switchTab(i));
        tabEl.title = tab.path;

        tabBar.appendChild(tabEl);
    });
}

// ═══════════════════════════════════════════════════════════════
// FILE SAVE HANDLERS (Task 6.2)
// ═══════════════════════════════════════════════════════════════

async function saveCurrentFile() {
    if (activeTabIndex < 0 || !editorTabs[activeTabIndex]) return;
    if (!monacoEditor) return;

    const tab = editorTabs[activeTabIndex];
    const content = monacoEditor.getValue();

    if (currentProjectType === 'local' && localFileHandles.has(tab.path)) {
        // Save via File System Access API
        try {
            const fileHandle = localFileHandles.get(tab.path);
            const writable = await fileHandle.createWritable();
            await writable.write(content);
            await writable.close();
            tab.unsaved = false;
            renderEditorTabs();
            saveTabState();
            showSaveIndicator(tab.path);
        } catch (err) {
            Swal.fire('Save Error', 'Failed to save file: ' + err.message, 'error');
        }
    } else {
        // Save via VM API
        try {
            const resp = await fetch('coding_api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'write_file',
                    project_id: currentProjectId,
                    path: tab.path,
                    content: content
                })
            });
            const data = await resp.json();
            if (data.ok) {
                tab.unsaved = false;
                renderEditorTabs();
                saveTabState();
                showSaveIndicator(tab.path);
            } else {
                Swal.fire('Save Error', data.error || 'Failed to save file', 'error');
            }
        } catch (err) {
            Swal.fire('Save Error', 'Network error: ' + err.message, 'error');
        }
    }
}

// ── Save indicator — brief flash on the project name area ──
function showSaveIndicator(filePath) {
    const fileName = filePath.split('/').pop();
    const el = document.getElementById('projectName');
    const original = el.innerHTML;
    el.innerHTML = `<span style="color:var(--green, #22c55e);">✓ Saved ${fileName}</span>`;
    setTimeout(() => { el.innerHTML = original; }, 1500);
}

// ═══════════════════════════════════════════════════════════════
// TAB STATE PERSISTENCE (Task 6.3)
// ═══════════════════════════════════════════════════════════════

function saveTabState() {
    if (!currentProjectId) return;
    const key = `coding_tabs_${currentProjectId}`;
    const state = {
        tabs: editorTabs.map(t => {
            const pos = t.model ? t.model.getPositionAt(0) : { lineNumber: 1, column: 1 };
            // Try to get cursor from viewState or current editor
            let cursor = { lineNumber: 1, column: 1 };
            if (t.viewState && t.viewState.cursorState && t.viewState.cursorState[0]) {
                cursor = t.viewState.cursorState[0].position || cursor;
            } else if (monacoEditor && editorTabs[activeTabIndex] === t) {
                const edPos = monacoEditor.getPosition();
                if (edPos) cursor = { lineNumber: edPos.lineNumber, column: edPos.column };
            }
            return { path: t.path, cursor };
        }),
        activeIndex: activeTabIndex
    };
    try {
        localStorage.setItem(key, JSON.stringify(state));
    } catch (e) {
        console.warn('Failed to save tab state:', e);
    }
}

async function restoreTabState() {
    if (!currentProjectId) return;
    const key = `coding_tabs_${currentProjectId}`;
    const saved = localStorage.getItem(key);
    if (!saved) return;

    try {
        const state = JSON.parse(saved);
        if (!state.tabs || !Array.isArray(state.tabs)) return;

        // Close all current tabs without prompting
        editorTabs.forEach(t => { if (t.model) t.model.dispose(); });
        editorTabs = [];
        activeTabIndex = -1;

        // Re-open each tab
        for (const tabInfo of state.tabs) {
            try {
                await openFileInEditor(tabInfo.path);
                // Restore cursor position if available
                if (tabInfo.cursor && monacoEditor && activeTabIndex >= 0) {
                    monacoEditor.setPosition(tabInfo.cursor);
                    monacoEditor.revealPositionInCenter(tabInfo.cursor);
                }
            } catch (err) {
                // Skip tabs whose files no longer exist
                console.warn('Could not restore tab:', tabInfo.path, err);
            }
        }

        // Switch to the previously active tab
        const targetIndex = state.activeIndex >= 0 && state.activeIndex < editorTabs.length
            ? state.activeIndex : (editorTabs.length > 0 ? 0 : -1);
        if (targetIndex >= 0) {
            switchTab(targetIndex);
        }

        // Restore any unsaved content from localStorage
        restoreUnsavedContent();
    } catch (e) {
        console.warn('Failed to restore tab state:', e);
    }
}

// Save tab state before page unload
window.addEventListener('beforeunload', (e) => {
    // Save current viewState before leaving
    if (monacoEditor && activeTabIndex >= 0 && editorTabs[activeTabIndex]) {
        editorTabs[activeTabIndex].viewState = monacoEditor.saveViewState();
    }
    saveTabState();
    saveUnsavedContent();

    // Warn if there are unsaved files
    const hasUnsaved = editorTabs.some(t => t.unsaved);
    if (hasUnsaved) {
        e.preventDefault();
        e.returnValue = 'You have unsaved changes. Are you sure you want to leave?';
    }
});

// ═══════════════════════════════════════════════════════════════
// CODING SETTINGS
// ═══════════════════════════════════════════════════════════════

const CODING_SETTINGS_KEY = 'coding_settings';

// Default settings
const DEFAULT_CODING_SETTINGS = {
    // Editor
    fontSize: 14,
    tabSize: 4,
    wordWrap: true,
    minimap: true,
    lineNumbers: true,
    renderWhitespace: 'selection', // 'none', 'boundary', 'selection', 'all'
    inlineDiff: true, // Show diff view when applying code from chat
    // Chat
    maxContextChars: 30000,
    maxChatHistory: 20,
    // Terminal
    terminalTimeout: 300,
    terminalFontSize: 14,
    // General
    autoExpandDepth: 4,
    confirmOnDelete: true,
};

function loadCodingSettings() {
    try {
        const saved = localStorage.getItem(CODING_SETTINGS_KEY);
        if (saved) {
            return { ...DEFAULT_CODING_SETTINGS, ...JSON.parse(saved) };
        }
    } catch (e) {}
    return { ...DEFAULT_CODING_SETTINGS };
}

function saveCodingSettings(settings) {
    localStorage.setItem(CODING_SETTINGS_KEY, JSON.stringify(settings));
}

let codingSettings = loadCodingSettings();

// Apply editor settings to Monaco
function applyEditorSettings() {
    if (!monacoEditor) return;
    monacoEditor.updateOptions({
        fontSize: codingSettings.fontSize,
        tabSize: codingSettings.tabSize,
        wordWrap: codingSettings.wordWrap ? 'on' : 'off',
        minimap: { enabled: codingSettings.minimap },
        lineNumbers: codingSettings.lineNumbers ? 'on' : 'off',
        renderWhitespace: codingSettings.renderWhitespace,
    });
}

function openCodingSettings() {
    const s = codingSettings;

    const html = `
    <div style="text-align:left;max-height:500px;overflow-y:auto;">

        <!-- Editor Section -->
        <div style="margin-bottom:16px;">
            <div style="font-weight:700;font-size:0.9rem;color:var(--accent);margin-bottom:10px;border-bottom:1px solid var(--border);padding-bottom:6px;">📝 Editor</div>

            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <label style="font-size:0.82rem;">Font Size</label>
                <input type="number" id="set-fontSize" value="${s.fontSize}" min="10" max="30" step="1"
                    style="width:70px;background:var(--bg-input);color:var(--text-primary);border:1px solid var(--border);border-radius:4px;padding:4px 8px;font-size:0.82rem;text-align:center;">
            </div>

            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <label style="font-size:0.82rem;">Tab Size</label>
                <select id="set-tabSize" style="width:70px;background:var(--bg-input);color:var(--text-primary);border:1px solid var(--border);border-radius:4px;padding:4px 8px;font-size:0.82rem;">
                    <option value="2" ${s.tabSize===2?'selected':''}>2</option>
                    <option value="4" ${s.tabSize===4?'selected':''}>4</option>
                    <option value="8" ${s.tabSize===8?'selected':''}>8</option>
                </select>
            </div>

            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <label style="font-size:0.82rem;">Word Wrap</label>
                <input type="checkbox" id="set-wordWrap" ${s.wordWrap?'checked':''}
                    style="width:18px;height:18px;accent-color:var(--accent);cursor:pointer;">
            </div>

            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <label style="font-size:0.82rem;">Minimap</label>
                <input type="checkbox" id="set-minimap" ${s.minimap?'checked':''}
                    style="width:18px;height:18px;accent-color:var(--accent);cursor:pointer;">
            </div>

            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <label style="font-size:0.82rem;">Line Numbers</label>
                <input type="checkbox" id="set-lineNumbers" ${s.lineNumbers?'checked':''}
                    style="width:18px;height:18px;accent-color:var(--accent);cursor:pointer;">
            </div>

            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <label style="font-size:0.82rem;">Show Whitespace</label>
                <select id="set-renderWhitespace" style="width:110px;background:var(--bg-input);color:var(--text-primary);border:1px solid var(--border);border-radius:4px;padding:4px 8px;font-size:0.82rem;">
                    <option value="none" ${s.renderWhitespace==='none'?'selected':''}>None</option>
                    <option value="boundary" ${s.renderWhitespace==='boundary'?'selected':''}>Boundary</option>
                    <option value="selection" ${s.renderWhitespace==='selection'?'selected':''}>Selection</option>
                    <option value="all" ${s.renderWhitespace==='all'?'selected':''}>All</option>
                </select>
            </div>

            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <label style="font-size:0.82rem;">Inline Diff on Apply</label>
                <input type="checkbox" id="set-inlineDiff" ${s.inlineDiff?'checked':''}
                    style="width:18px;height:18px;accent-color:var(--accent);cursor:pointer;">
            </div>
        </div>

        <!-- Chat Section -->
        <div style="margin-bottom:16px;">
            <div style="font-weight:700;font-size:0.9rem;color:var(--accent);margin-bottom:10px;border-bottom:1px solid var(--border);padding-bottom:6px;">🤖 Chat</div>

            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <label style="font-size:0.82rem;">Max Context (chars)</label>
                <input type="number" id="set-maxContextChars" value="${s.maxContextChars}" min="5000" max="100000" step="5000"
                    style="width:90px;background:var(--bg-input);color:var(--text-primary);border:1px solid var(--border);border-radius:4px;padding:4px 8px;font-size:0.82rem;text-align:center;">
            </div>

            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <label style="font-size:0.82rem;">Chat History (messages)</label>
                <input type="number" id="set-maxChatHistory" value="${s.maxChatHistory}" min="5" max="100" step="5"
                    style="width:90px;background:var(--bg-input);color:var(--text-primary);border:1px solid var(--border);border-radius:4px;padding:4px 8px;font-size:0.82rem;text-align:center;">
            </div>
        </div>

        <!-- Terminal Section -->
        <div style="margin-bottom:16px;">
            <div style="font-weight:700;font-size:0.9rem;color:var(--accent);margin-bottom:10px;border-bottom:1px solid var(--border);padding-bottom:6px;">⌨️ Terminal</div>

            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <label style="font-size:0.82rem;">Timeout (seconds)</label>
                <input type="number" id="set-terminalTimeout" value="${s.terminalTimeout}" min="30" max="600" step="30"
                    style="width:90px;background:var(--bg-input);color:var(--text-primary);border:1px solid var(--border);border-radius:4px;padding:4px 8px;font-size:0.82rem;text-align:center;">
            </div>

            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <label style="font-size:0.82rem;">Font Size</label>
                <input type="number" id="set-terminalFontSize" value="${s.terminalFontSize}" min="10" max="24" step="1"
                    style="width:70px;background:var(--bg-input);color:var(--text-primary);border:1px solid var(--border);border-radius:4px;padding:4px 8px;font-size:0.82rem;text-align:center;">
            </div>
        </div>

        <!-- General Section -->
        <div style="margin-bottom:8px;">
            <div style="font-weight:700;font-size:0.9rem;color:var(--accent);margin-bottom:10px;border-bottom:1px solid var(--border);padding-bottom:6px;">🔧 General</div>

            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <label style="font-size:0.82rem;">Auto-expand Depth</label>
                <input type="number" id="set-autoExpandDepth" value="${s.autoExpandDepth}" min="1" max="10" step="1"
                    style="width:70px;background:var(--bg-input);color:var(--text-primary);border:1px solid var(--border);border-radius:4px;padding:4px 8px;font-size:0.82rem;text-align:center;">
            </div>

            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <label style="font-size:0.82rem;">Confirm on Delete</label>
                <input type="checkbox" id="set-confirmOnDelete" ${s.confirmOnDelete?'checked':''}
                    style="width:18px;height:18px;accent-color:var(--accent);cursor:pointer;">
            </div>
        </div>

        <!-- Reset -->
        <div style="text-align:center;margin-top:12px;">
            <button onclick="resetCodingSettings()" style="background:none;border:1px solid var(--border);color:var(--text-muted);border-radius:4px;padding:4px 14px;font-size:0.75rem;cursor:pointer;">
                Reset to Defaults
            </button>
        </div>
    </div>`;

    Swal.fire({
        title: '⚙️ Coding Settings',
        html: html,
        background: 'var(--bg-card)',
        color: 'var(--text-primary)',
        confirmButtonColor: '#00d4ff',
        showCancelButton: true,
        confirmButtonText: 'Save',
        cancelButtonText: 'Cancel',
        width: 420,
        preConfirm: () => {
            return {
                fontSize: parseInt(document.getElementById('set-fontSize').value) || 14,
                tabSize: parseInt(document.getElementById('set-tabSize').value) || 4,
                wordWrap: document.getElementById('set-wordWrap').checked,
                minimap: document.getElementById('set-minimap').checked,
                lineNumbers: document.getElementById('set-lineNumbers').checked,
                renderWhitespace: document.getElementById('set-renderWhitespace').value,
                inlineDiff: document.getElementById('set-inlineDiff').checked,
                maxContextChars: parseInt(document.getElementById('set-maxContextChars').value) || 30000,
                maxChatHistory: parseInt(document.getElementById('set-maxChatHistory').value) || 20,
                terminalTimeout: parseInt(document.getElementById('set-terminalTimeout').value) || 300,
                terminalFontSize: parseInt(document.getElementById('set-terminalFontSize').value) || 14,
                autoExpandDepth: parseInt(document.getElementById('set-autoExpandDepth').value) || 4,
                confirmOnDelete: document.getElementById('set-confirmOnDelete').checked,
            };
        }
    }).then((result) => {
        if (result.isConfirmed) {
            codingSettings = result.value;
            saveCodingSettings(codingSettings);
            applyEditorSettings();
        }
    });
}

function resetCodingSettings() {
    // Fill the form with defaults
    document.getElementById('set-fontSize').value = DEFAULT_CODING_SETTINGS.fontSize;
    document.getElementById('set-tabSize').value = DEFAULT_CODING_SETTINGS.tabSize;
    document.getElementById('set-wordWrap').checked = DEFAULT_CODING_SETTINGS.wordWrap;
    document.getElementById('set-minimap').checked = DEFAULT_CODING_SETTINGS.minimap;
    document.getElementById('set-lineNumbers').checked = DEFAULT_CODING_SETTINGS.lineNumbers;
    document.getElementById('set-renderWhitespace').value = DEFAULT_CODING_SETTINGS.renderWhitespace;
    document.getElementById('set-inlineDiff').checked = DEFAULT_CODING_SETTINGS.inlineDiff;
    document.getElementById('set-maxContextChars').value = DEFAULT_CODING_SETTINGS.maxContextChars;
    document.getElementById('set-maxChatHistory').value = DEFAULT_CODING_SETTINGS.maxChatHistory;
    document.getElementById('set-terminalTimeout').value = DEFAULT_CODING_SETTINGS.terminalTimeout;
    document.getElementById('set-terminalFontSize').value = DEFAULT_CODING_SETTINGS.terminalFontSize;
    document.getElementById('set-autoExpandDepth').value = DEFAULT_CODING_SETTINGS.autoExpandDepth;
    document.getElementById('set-confirmOnDelete').checked = DEFAULT_CODING_SETTINGS.confirmOnDelete;
}

// ═══════════════════════════════════════════════════════════════
// INITIALIZATION
// ═══════════════════════════════════════════════════════════════

document.addEventListener('DOMContentLoaded', function() {
    restoreCollapsedPanels();
    restoreLayout();
    loadModels();

    // ── Initialize Monaco Editor first, then load projects ──
    function initMonacoAndLoadProjects() {
        if (monacoEditor) {
            loadProjects();
            return;
        }

        // Monaco already fully loaded — just create the editor
        if (typeof monaco !== 'undefined' && monaco.editor) {
            createMonacoEditor();
            loadProjects();
            return;
        }

        const monacoBase = 'https://cdn.jsdelivr.net/npm/monaco-editor@0.52.2/min';

        // Worker environment for Monaco
        window.MonacoEnvironment = {
            getWorkerUrl: function(moduleId, label) {
                return `data:text/javascript;charset=utf-8,${encodeURIComponent(
                    'self.MonacoEnvironment = { baseUrl: "' + monacoBase + '/" };' +
                    'importScripts("' + monacoBase + '/vs/base/worker/workerMain.js");'
                )}`;
            }
        };

        require.config({ paths: { vs: monacoBase + '/vs' }});

        // Monaco's AMD loader fires a "Duplicate definition" console message inside
        // defineModule (loader.js:1363) on re-resolve. It's benign — the editor
        // still initializes correctly. Suppress it during load.
        const _origWarn  = console.warn;
        const _origLog   = console.log;
        const _origError = console.error;
        const _dupFilter = function(origFn) {
            return function() {
                if (typeof arguments[0] === 'string' && arguments[0].indexOf('Duplicate definition') !== -1) return;
                return origFn.apply(console, arguments);
            };
        };
        console.warn  = _dupFilter(_origWarn);
        console.log   = _dupFilter(_origLog);
        console.error = _dupFilter(_origError);

        require(['vs/editor/editor.main'], function() {
            console.warn  = _origWarn;
            console.log   = _origLog;
            console.error = _origError;
            createMonacoEditor();
            loadProjects();
        });
    }

    function createMonacoEditor() {
        if (monacoEditor) return;

        // Define custom dark theme matching dashboard
        monaco.editor.defineTheme('kali-dark', {
            base: 'vs-dark',
            inherit: true,
            rules: [],
            colors: {
                'editor.background': '#0f172a',
                'editor.foreground': '#e2e8f0',
            }
        });

        monacoEditor = monaco.editor.create(document.getElementById('editorContainer'), {
            theme: 'kali-dark',
            automaticLayout: true,
            minimap: { enabled: codingSettings.minimap },
            fontSize: codingSettings.fontSize,
            lineNumbers: codingSettings.lineNumbers ? 'on' : 'off',
            wordWrap: codingSettings.wordWrap ? 'on' : 'off',
            scrollBeyondLastLine: false,
            renderWhitespace: codingSettings.renderWhitespace,
            tabSize: codingSettings.tabSize,
        });

        // Remove empty-state from editor container
        const emptyState = document.querySelector('#editorContainer .empty-state');
        if (emptyState) emptyState.remove();

        // Listen for content changes to mark tab as unsaved
        monacoEditor.onDidChangeModelContent(() => {
            if (activeTabIndex >= 0 && editorTabs[activeTabIndex]) {
                editorTabs[activeTabIndex].unsaved = true;
                renderEditorTabs();
                saveUnsavedContent();
            }
        });

        // Ctrl+S / Cmd+S save handler
        monacoEditor.addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.KeyS, function() {
            saveCurrentFile();
        });
    }

    initMonacoAndLoadProjects();
});

// ── Save unsaved file content to localStorage for recovery ──
function saveUnsavedContent() {
    if (!currentProjectId) return;
    const key = `coding_unsaved_${currentProjectId}`;
    const unsaved = {};
    editorTabs.forEach(tab => {
        if (tab.unsaved && tab.model) {
            unsaved[tab.path] = tab.model.getValue();
        }
    });
    if (Object.keys(unsaved).length > 0) {
        try { localStorage.setItem(key, JSON.stringify(unsaved)); } catch(e) {}
    } else {
        localStorage.removeItem(key);
    }
}

// ── Restore unsaved content after tab restore ──
function restoreUnsavedContent() {
    if (!currentProjectId) return;
    const key = `coding_unsaved_${currentProjectId}`;
    const saved = localStorage.getItem(key);
    if (!saved) return;
    try {
        const unsaved = JSON.parse(saved);
        editorTabs.forEach(tab => {
            if (unsaved[tab.path] && tab.model) {
                const currentContent = tab.model.getValue();
                const savedContent = unsaved[tab.path];
                // Only restore if content differs (file wasn't saved)
                if (currentContent !== savedContent) {
                    tab.model.setValue(savedContent);
                    tab.unsaved = true;
                }
            }
        });
        renderEditorTabs();
    } catch(e) {
        console.warn('Failed to restore unsaved content:', e);
    }
}

// === Helper banner — respects user's dismissal across reloads ===
(function() {
    if (localStorage.getItem('coder_helper_dismissed') === 'yes') {
        const el = document.getElementById('coderHelper');
        if (el) el.classList.add('hidden');
    }
})();
function dismissCoderHelper() {
    localStorage.setItem('coder_helper_dismissed', 'yes');
    const el = document.getElementById('coderHelper');
    if (el) el.classList.add('hidden');
}
</script>

<?php require_once 'includes/footer.php'; ?>
