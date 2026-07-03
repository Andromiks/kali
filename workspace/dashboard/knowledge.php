<?php
/**
 * KALI KNOWLEDGE BASE - File Organization & Search
 * Drop files in ~/Desktop/Knowledge/inbox/, Kali sorts them by topic.
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

$page_title = '📚 Knowledge';
require_once 'includes/header.php';
?>

<style>
.kb-layout { display: grid; grid-template-columns: 240px 1fr; gap: 16px; }
@media (max-width: 900px) { .kb-layout { grid-template-columns: 1fr; } }

.kb-sidebar {
    background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-lg);
    padding: 16px; position: sticky; top: 16px;
    max-height: calc(100vh - 80px); overflow-y: auto;
}
.kb-sidebar-title { font-size: 0.85rem; font-weight: 600; color: var(--accent); margin-bottom: 12px; }
.kb-topic-item {
    display: flex; align-items: center; justify-content: space-between;
    padding: 6px 10px; border-radius: var(--radius-sm); cursor: pointer;
    font-size: 0.82rem; color: var(--text-secondary); transition: all var(--transition); margin-bottom: 1px;
}
.kb-topic-item:hover { background: rgba(255,255,255,0.04); color: var(--text-primary); }
.kb-topic-item.active { background: var(--accent-dim); color: var(--accent); font-weight: 600; }
.kb-topic-count {
    font-size: 0.7rem; background: var(--bg-secondary); padding: 1px 7px;
    border-radius: 10px; color: var(--text-muted); font-weight: 600; flex-shrink: 0;
}
/* Tree nodes */
.kb-tree-node { margin-bottom: 1px; }
.kb-tree-parent {
    display: flex; align-items: center; gap: 4px; padding: 6px 10px;
    border-radius: var(--radius-sm); cursor: pointer; font-size: 0.82rem;
    color: var(--text-secondary); transition: all var(--transition);
}
.kb-tree-parent:hover { background: rgba(255,255,255,0.04); color: var(--text-primary); }
.kb-tree-parent.active { background: var(--accent-dim); color: var(--accent); font-weight: 600; }
.kb-tree-toggle {
    font-size: 0.65rem; width: 14px; flex-shrink: 0; transition: transform 0.2s; display: inline-block;
    color: var(--text-muted);
}
.kb-tree-toggle.open { transform: rotate(90deg); }
.kb-tree-label { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.kb-tree-children { padding-left: 18px; display: none; }
.kb-tree-children.open { display: block; }
.kb-tree-child {
    display: flex; align-items: center; justify-content: space-between;
    padding: 5px 10px; border-radius: var(--radius-sm); cursor: pointer;
    font-size: 0.79rem; color: var(--text-muted); transition: all var(--transition); margin-bottom: 1px;
}
.kb-tree-child:hover { background: rgba(255,255,255,0.04); color: var(--text-primary); }
.kb-tree-child.active { background: var(--accent-dim); color: var(--accent); font-weight: 600; }

.kb-toolbar {
    display: flex; align-items: center; justify-content: space-between;
    flex-wrap: wrap; gap: 10px; margin-bottom: 16px;
}
.kb-toolbar-left { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.kb-toolbar-right { display: flex; align-items: center; gap: 8px; }
.kb-search {
    padding: 7px 14px; font-size: 0.85rem; width: 260px;
    background: var(--bg-input); border: 1px solid var(--border); color: var(--text-primary);
    border-radius: var(--radius-sm); outline: none; transition: border-color var(--transition);
}
.kb-search:focus { border-color: var(--accent); }
.kb-count { font-size: 0.8rem; color: var(--text-muted); }

/* Breadcrumb */
.kb-breadcrumb {
    display: flex; align-items: center; gap: 6px; font-size: 0.8rem;
    color: var(--text-muted); margin-bottom: 12px; flex-wrap: wrap;
}
.kb-breadcrumb-item { cursor: pointer; color: var(--accent); }
.kb-breadcrumb-item:hover { text-decoration: underline; }
.kb-breadcrumb-sep { color: var(--text-muted); }
.kb-breadcrumb-current { color: var(--text-primary); font-weight: 600; }

/* Folder cards (shown when browsing a folder with subfolders) */
.kb-folder-grid {
    display: grid; grid-template-columns: repeat(auto-fill, minmax(160px, 1fr));
    gap: 10px; margin-bottom: 16px;
}
.kb-folder-card {
    background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-sm);
    padding: 14px 12px; cursor: pointer; transition: all var(--transition);
    display: flex; flex-direction: column; align-items: center; gap: 8px; text-align: center;
}
.kb-folder-card:hover { border-color: var(--accent); background: var(--accent-dim); }
.kb-folder-card-icon { font-size: 2rem; }
.kb-folder-card-name { font-size: 0.8rem; font-weight: 600; color: var(--text-primary); word-break: break-word; }
.kb-folder-card-count { font-size: 0.72rem; color: var(--text-muted); }

.kb-section-label {
    font-size: 0.75rem; font-weight: 600; color: var(--text-muted); text-transform: uppercase;
    letter-spacing: 0.05em; margin: 12px 0 6px;
}

.kb-grid { display: flex; flex-direction: column; gap: 4px; }
.kb-file {
    display: grid; grid-template-columns: 36px 1fr 120px 80px 120px 120px 130px;
    align-items: center; gap: 10px; padding: 10px 14px;
    background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-sm);
    cursor: pointer; transition: all var(--transition); font-size: 0.84rem;
}
.kb-file:hover { border-color: var(--accent); }
.kb-file-icon { font-size: 1.3rem; text-align: center; }
.kb-file-info { min-width: 0; }
.kb-file-name { font-weight: 600; color: var(--text-primary); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.kb-file-meta { font-size: 0.72rem; color: var(--text-muted); }
.kb-file-topic {
    font-size: 0.72rem; padding: 2px 8px; border-radius: 10px;
    background: var(--accent-dim); color: var(--accent); font-weight: 600; text-align: center;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.kb-file-topic.inbox { background: rgba(255,193,7,0.15); color: var(--gold); }
.kb-file-topic.untracked { background: rgba(255,255,255,0.05); color: var(--text-muted); }
.kb-file-size { font-size: 0.78rem; color: var(--text-muted); text-align: right; font-family: var(--mono); }
.kb-file-date { font-size: 0.72rem; color: var(--text-muted); text-align: right; white-space: nowrap; }
.kb-file-header {
    display: grid; grid-template-columns: 36px 1fr 120px 80px 120px 120px 130px;
    align-items: center; gap: 10px; padding: 6px 14px;
    font-size: 0.72rem; font-weight: 600; color: var(--text-muted); text-transform: uppercase;
    letter-spacing: 0.04em; border-bottom: 1px solid var(--border); margin-bottom: 2px;
    user-select: none;
}
.kb-file-header span { cursor: default; }
.kb-file-header .right { text-align: right; }
.kb-file-header .sortable { cursor: pointer; transition: color 0.15s; }
.kb-file-header .sortable:hover { color: var(--accent); }
.kb-file-header .sortable.active { color: var(--accent); }
.kb-file-header .sort-arrow { font-size: 0.6rem; margin-left: 2px; }
.kb-file-words { font-size: 0.78rem; color: var(--text-muted); text-align: right; }
.kb-file-actions { text-align: center; }
.kb-file-action {
    background: none; border: none; cursor: pointer; font-size: 0.8rem;
    color: var(--text-muted); padding: 2px; transition: color var(--transition);
}
.kb-file-action:hover { color: var(--text-primary); }

.kb-empty { text-align: center; padding: 60px 20px; color: var(--text-muted); }
.kb-empty-icon { font-size: 3rem; margin-bottom: 12px; }

.kb-stats-bar {
    display: flex; gap: 16px; flex-wrap: wrap; margin-bottom: 16px;
    padding: 12px 16px; background: var(--bg-card); border: 1px solid var(--border);
    border-radius: var(--radius-sm); font-size: 0.8rem; color: var(--text-secondary);
}
.kb-stat-val { color: var(--accent); font-weight: 600; }
</style>

<!-- STATS BAR -->
<div class="kb-stats-bar" id="statsBar">
    <span>📂 Total: <span class="kb-stat-val" id="statTotal">0</span></span>
    <span>📥 Inbox: <span class="kb-stat-val" id="statInbox">0</span></span>
    <span>📁 Sorted: <span class="kb-stat-val" id="statSorted">0</span></span>
    <span>📝 Words: <span class="kb-stat-val" id="statWords">0</span></span>
    <span>💾 Size: <span class="kb-stat-val" id="statSize">0</span></span>
</div>

<div class="kb-layout">
    <!-- SIDEBAR -->
    <div class="kb-sidebar">
        <div class="kb-sidebar-title">📂 Topics</div>
        <div id="topicList">
            <div class="kb-topic-item active" data-topic="all" onclick="selectTopic('all', this)">
                <span>📚 All Files</span>
                <span class="kb-topic-count" id="topicCountAll">0</span>
            </div>
            <div class="kb-topic-item" data-topic="root" onclick="selectTopic('root', this)">
                <span>📂 Root</span>
                <span class="kb-topic-count" id="topicCountRoot">0</span>
            </div>
            <div class="kb-topic-item" data-topic="inbox" onclick="selectTopic('inbox', this)">
                <span>📥 Inbox</span>
                <span class="kb-topic-count" id="topicCountInbox">0</span>
            </div>
            <div id="topicDynamic"></div>
        </div>
        <div style="margin-top:16px;padding-top:12px;border-top:1px solid var(--border);">
            <a href="face_db.php" style="display:flex;align-items:center;gap:8px;padding:8px 10px;border-radius:var(--radius-sm);font-size:0.82rem;color:#a78bfa;text-decoration:none;transition:all 0.2s;font-weight:600;" onmouseover="this.style.background='rgba(167,139,250,0.1)'" onmouseout="this.style.background='transparent'">
                🔍 Face ID Database
            </a>
        </div>
    </div>

    <!-- MAIN -->
    <div>
        <div class="kb-toolbar">
            <div class="kb-toolbar-left">
                <input type="text" class="kb-search" id="searchInput" placeholder="🔍 Search files..." oninput="debounceSearch()">
                <span class="kb-count" id="fileCount"></span>
            </div>
            <div class="kb-toolbar-right">
                <button class="btn btn-outline btn-sm" onclick="createFolder()" title="New folder">📁 New Folder</button>
                <button class="btn btn-outline btn-sm" onclick="createFile()" title="New file">📄 New File</button>
                <button class="btn btn-outline btn-sm" onclick="scanFiles()">📥 Index Inbox</button>
                <button class="btn btn-outline btn-sm" onclick="scanFiles('all')">📑 Index All</button>
            </div>
        </div>
        <!-- Breadcrumb navigation -->
        <div class="kb-breadcrumb" id="breadcrumb" style="display:none;"></div>
        <!-- Subfolder cards -->
        <div id="subfolderGrid" style="display:none;">
            <div class="kb-section-label">📁 Subfolders</div>
            <div class="kb-folder-grid" id="subfolderCards"></div>
        </div>
        <!-- File list -->
        <div id="filesSection">
            <div class="kb-section-label" id="filesSectionLabel" style="display:none;">📄 Files</div>
            <div class="kb-grid" id="fileList"></div>
        </div>
    </div>
</div>

<!-- FILE DETAIL MODAL -->
<div class="cal-modal-overlay" id="fileModal">
    <div class="cal-modal" style="width:600px;">
        <h3 id="fModalTitle">📄 File Details</h3>
        <input type="hidden" id="fEditId" value="">

        <div class="cal-modal-row">
            <label>Topic</label>
            <div style="display:flex;gap:6px;">
                <input type="text" id="fTopic" placeholder="Topic folder name" style="flex:1;">
                <button class="btn btn-sm" onclick="sortFile()">Move</button>
            </div>
        </div>
        <div class="cal-modal-row">
            <label>Tags (comma-separated)</label>
            <input type="text" id="fTags" placeholder="security, networking, tools">
        </div>
        <div class="cal-modal-row">
            <label>Summary</label>
            <textarea id="fSummary" placeholder="Brief description of this file..."></textarea>
        </div>
        <div class="cal-modal-row">
            <label>Extracted Text (preview)</label>
            <div id="fExtractedText" style="max-height:200px;overflow-y:auto;padding:8px;background:var(--bg-secondary);border-radius:var(--radius-sm);font-size:0.78rem;color:var(--text-secondary);white-space:pre-wrap;font-family:var(--mono);"></div>
        </div>
        <div class="cal-modal-row" style="font-size:0.78rem;color:var(--text-muted);">
            <span id="fMeta"></span>
        </div>
        <div class="cal-modal-actions">
            <button class="btn btn-outline btn-sm" onclick="closeFileModal()">Close</button>
            <button class="btn btn-sm" style="background:var(--red);" onclick="deleteFile()">Delete</button>
            <button class="btn btn-outline btn-sm" id="fOpenBtn" onclick="openFileInTab()" title="Open file in new tab">↗ Open</button>
            <button class="btn btn-sm" onclick="saveFileMeta()">Save Tags & Summary</button>
        </div>
    </div>
</div>

<script>
let currentTopic = 'all';   // full path like "security/tools"
let files = [];
let diskTree = [];           // folder tree from disk
let searchTimer = null;
let sortCol = '';            // '', 'name', 'topic', 'size', 'modified', 'created'
let sortDir = 'asc';        // 'asc' or 'desc'

const TYPE_ICONS = {
    pdf:'📕', docx:'📘', xlsx:'📊', pptx:'📙', txt:'📄',
    md:'📝', csv:'📊', json:'🔧', html:'🌐', image:'🖼️',
    code:'💻', other:'📎'
};

document.addEventListener('DOMContentLoaded', () => {
    loadFolderTree();
    loadFiles();
    loadStats();
});

// ── Load folder tree from DISK ──
async function loadFolderTree() {
    try {
        const r = await fetch('knowledge_api.php?action=folders');
        const d = await r.json();
        if (!d.ok) return;
        diskTree = d.tree || [];
        document.getElementById('topicCountAll').textContent = d.total || 0;
        document.getElementById('topicCountInbox').textContent = d.inbox_count || 0;
        document.getElementById('topicCountRoot').textContent = d.root_files || 0;
        document.getElementById('topicDynamic').innerHTML = renderDiskTree(diskTree);
    } catch(e) { console.error(e); }
}

function renderDiskTree(nodes) {
    let html = '';
    nodes.forEach(node => {
        const hasChildren = node.children && node.children.length > 0;
        const isActive = currentTopic === node.path;
        const isOpen = currentTopic === node.path || currentTopic.startsWith(node.path + '/');

        if (hasChildren) {
            html += `<div class="kb-tree-node">
                <div class="kb-tree-parent${isActive ? ' active' : ''}" onclick="selectTopic('${escAttr(node.path)}', this)">
                    <span class="kb-tree-toggle${isOpen ? ' open' : ''}" onclick="event.stopPropagation();toggleTree(this)">▶</span>
                    <span class="kb-tree-label">📁 ${escHtml(node.name)}</span>
                    <span class="kb-topic-count">${node.total_files}</span>
                </div>
                <div class="kb-tree-children${isOpen ? ' open' : ''}">
                    ${renderDiskTree(node.children)}
                </div>
            </div>`;
        } else {
            html += `<div class="kb-tree-child${isActive ? ' active' : ''}" onclick="selectTopic('${escAttr(node.path)}', this)">
                <span>📁 ${escHtml(node.name)}</span>
                <span class="kb-topic-count">${node.total_files}</span>
            </div>`;
        }
    });
    return html;
}

function toggleTree(toggleEl) {
    const parent = toggleEl.closest('.kb-tree-node');
    const children = parent.querySelector('.kb-tree-children');
    const isOpen = children.classList.toggle('open');
    toggleEl.classList.toggle('open', isOpen);
}

// ── Load files: disk browse for folders, DB search for search/inbox/all ──
async function loadFiles() {
    const search = document.getElementById('searchInput').value.trim();

    // Use disk browse when in a specific folder and not searching
    if (currentTopic !== 'all' && currentTopic !== 'inbox' && !search) {
        if (currentTopic === 'root') {
            await browseFolder('');
        } else {
            await browseFolder(currentTopic);
        }
        return;
    }

    // Fall back to DB for all/inbox/search
    const params = new URLSearchParams({action: 'list'});
    if (currentTopic !== 'all') params.set('topic', currentTopic);
    if (search) params.set('search', search);

    try {
        const r = await fetch('knowledge_api.php?' + params.toString());
        const d = await r.json();
        if (d.ok) {
            files = d.files || [];
            renderView();
        }
    } catch(e) { console.error(e); }
}

async function browseFolder(path) {
    try {
        const r = await fetch('knowledge_api.php?action=browse&path=' + encodeURIComponent(path));
        const d = await r.json();
        if (d.ok) {
            files = d.files || [];
            renderView();
        }
    } catch(e) { console.error(e); }
}

async function loadStats() {
    try {
        const r = await fetch('knowledge_api.php?action=stats');
        const d = await r.json();
        if (!d.ok) return;
        const s = d.stats;
        document.getElementById('statTotal').textContent = s.total;
        document.getElementById('statInbox').textContent = s.inbox;
        document.getElementById('statSorted').textContent = s.sorted;
        document.getElementById('statWords').textContent = s.total_words.toLocaleString();
        document.getElementById('statSize').textContent = formatSize(s.total_size);
    } catch(e) {}
}

function debounceSearch() {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => loadFiles(), 300);
}

function selectTopic(topic, el) {
    currentTopic = topic;
    document.querySelectorAll('.kb-topic-item, .kb-tree-parent, .kb-tree-child').forEach(t => t.classList.remove('active'));
    if (el) el.classList.add('active');
    else {
        // Re-highlight after programmatic navigation (breadcrumb/folder card clicks)
        document.getElementById('topicDynamic').innerHTML = renderDiskTree(diskTree);
    }
    document.getElementById('searchInput').value = '';
    loadFiles();
}

// ── Render: breadcrumb + subfolders + files ──
function renderView() {
    renderBreadcrumb();
    renderSubfolders();
    renderFiles();
}

function renderBreadcrumb() {
    const bc = document.getElementById('breadcrumb');
    if (currentTopic === 'all' || currentTopic === 'inbox') { bc.style.display = 'none'; return; }
    bc.style.display = 'flex';
    const parts = currentTopic.split('/');
    let html = `<span class="kb-breadcrumb-item" onclick="selectTopic('all',null)">📚 All</span>`;
    parts.forEach((p, i) => {
        const path = parts.slice(0, i+1).join('/');
        html += `<span class="kb-breadcrumb-sep">/</span>`;
        if (i === parts.length - 1) {
            html += `<span class="kb-breadcrumb-current">📁 ${escHtml(p)}</span>`;
        } else {
            html += `<span class="kb-breadcrumb-item" onclick="selectTopic('${escAttr(path)}',null)">📁 ${escHtml(p)}</span>`;
        }
    });
    bc.innerHTML = html;
}

// Find a node in the disk tree by path
function findTreeNode(nodes, path) {
    for (const n of nodes) {
        if (n.path === path) return n;
        if (path.startsWith(n.path + '/') && n.children) {
            const found = findTreeNode(n.children, path);
            if (found) return found;
        }
    }
    return null;
}

function renderSubfolders() {
    const grid = document.getElementById('subfolderGrid');
    const cards = document.getElementById('subfolderCards');
    const search = document.getElementById('searchInput').value.trim();

    if (currentTopic === 'inbox' || search) { grid.style.display = 'none'; return; }

    let children = [];
    if (currentTopic === 'all') {
        // Top-level folders from disk tree
        children = diskTree;
    } else if (currentTopic === 'root') {
        children = diskTree;
    } else {
        const node = findTreeNode(diskTree, currentTopic);
        children = (node && node.children) ? node.children : [];
    }

    if (!children.length) { grid.style.display = 'none'; return; }

    grid.style.display = 'block';
    cards.innerHTML = children.map(c =>
        `<div class="kb-folder-card" onclick="selectTopic('${escAttr(c.path)}', null)">
            <div class="kb-folder-card-icon">📁</div>
            <div class="kb-folder-card-name">${escHtml(c.name)}</div>
            <div class="kb-folder-card-count">${c.total_files} file${c.total_files !== 1 ? 's' : ''}${c.modified_at ? ' · ' + c.modified_at : ''}</div>
            <div style="display:flex;gap:4px;margin-top:4px;">
                <button class="kb-file-action" onclick="event.stopPropagation();renameItem('${escAttr(c.path)}','folder')" title="Rename">✏️</button>
                <button class="kb-file-action" onclick="event.stopPropagation();moveItem('${escAttr(c.path)}','folder')" title="Move">📦</button>
                <button class="kb-file-action" onclick="event.stopPropagation();copyItem('${escAttr(c.path)}','folder')" title="Copy">📋</button>
                <button class="kb-file-action" onclick="event.stopPropagation();deleteFromDisk('${escAttr(c.path)}','folder','${escAttr(c.name)}')" title="Delete">🗑️</button>
            </div>
        </div>`
    ).join('');
}

function toggleSort(col) {
    if (sortCol === col) {
        sortDir = sortDir === 'asc' ? 'desc' : 'asc';
    } else {
        sortCol = col;
        sortDir = 'asc';
    }
    renderView();
}

function sortFiles(fileList) {
    if (!sortCol) return fileList;
    const sorted = [...fileList];
    sorted.sort((a, b) => {
        let va, vb;
        switch (sortCol) {
            case 'name':
                va = (a.filename || '').toLowerCase();
                vb = (b.filename || '').toLowerCase();
                return sortDir === 'asc' ? va.localeCompare(vb) : vb.localeCompare(va);
            case 'topic':
                va = (a.topic || '').toLowerCase();
                vb = (b.topic || '').toLowerCase();
                return sortDir === 'asc' ? va.localeCompare(vb) : vb.localeCompare(va);
            case 'size':
                va = a.file_size || 0;
                vb = b.file_size || 0;
                return sortDir === 'asc' ? va - vb : vb - va;
            case 'modified':
                va = a.modified_at || '';
                vb = b.modified_at || '';
                return sortDir === 'asc' ? va.localeCompare(vb) : vb.localeCompare(va);
            case 'created':
                va = a.created_at || '';
                vb = b.created_at || '';
                return sortDir === 'asc' ? va.localeCompare(vb) : vb.localeCompare(va);
            default: return 0;
        }
    });
    return sorted;
}

function renderFiles() {
    const container = document.getElementById('fileList');
    const label = document.getElementById('filesSectionLabel');
    const subfolderGrid = document.getElementById('subfolderGrid');
    const hasSubfolders = subfolderGrid.style.display !== 'none';

    document.getElementById('fileCount').textContent = `${files.length} file${files.length !== 1 ? 's' : ''}`;
    label.style.display = (hasSubfolders && files.length > 0) ? 'block' : 'none';

    const sortedFiles = sortFiles(files);

    if (!sortedFiles.length) {
        container.innerHTML = hasSubfolders ? '' :
            `<div class="kb-empty"><div class="kb-empty-icon">📂</div><div>No files found. Drop files in ~/Desktop/Knowledge/inbox/ and click Scan.</div></div>`;
        return;
    }

    const sortArrow = (col) => {
        if (sortCol !== col) return '';
        return `<span class="sort-arrow">${sortDir === 'asc' ? '▲' : '▼'}</span>`;
    };
    const headerRow = `<div class="kb-file-header">
        <span></span>
        <span class="sortable${sortCol==='name'?' active':''}" onclick="toggleSort('name')">Name${sortArrow('name')}</span>
        <span class="sortable${sortCol==='topic'?' active':''}" onclick="toggleSort('topic')">Topic${sortArrow('topic')}</span>
        <span class="right sortable${sortCol==='size'?' active':''}" onclick="toggleSort('size')">Size${sortArrow('size')}</span>
        <span class="right sortable${sortCol==='modified'?' active':''}" onclick="toggleSort('modified')">Modified${sortArrow('modified')}</span>
        <span class="right sortable${sortCol==='created'?' active':''}" onclick="toggleSort('created')">Created${sortArrow('created')}</span>
        <span>Actions</span>
    </div>`;

    container.innerHTML = headerRow + sortedFiles.map(f => {
        const icon = TYPE_ICONS[f.file_type] || '📎';
        const isInbox = f.status === 'inbox';
        const isUntracked = f.status === 'untracked' || !f.in_db;
        const topicClass = isInbox ? 'inbox' : (isUntracked ? 'untracked' : '');
        const topicLabel = f.topic || (isInbox ? 'inbox' : '—');
        const tags = f.tags ? `<span style="color:var(--blue);font-size:0.7rem;">🏷️ ${escHtml(f.tags)}</span>` : '';
        const untrackedBadge = isUntracked
            ? `<span style="font-size:0.68rem;color:var(--text-muted);background:rgba(255,255,255,0.06);padding:1px 6px;border-radius:8px;">not scanned</span>`
            : '';
        // Compute relative path for file management actions
        const relPath = f.filepath.replace(knowledgeBase + '/', '');
        // If file has a DB id, use modal; otherwise just show name
        const clickHandler = f.id
            ? `onclick="window.open('knowledge_api.php?action=open&id=${f.id}','_blank')" style="cursor:pointer;"`
            : `onclick="openUntrackedFile('${escAttr(f.filepath)}')" style="cursor:pointer;"`;
        return `<div class="kb-file" ${clickHandler}>
            <div class="kb-file-icon">${icon}</div>
            <div class="kb-file-info">
                <div class="kb-file-name">${escHtml(f.filename)}</div>
                <div class="kb-file-meta">${f.file_type} · ${f.word_count ? f.word_count+'w' : formatSize(f.file_size)} ${tags} ${untrackedBadge}</div>
            </div>
            <div class="kb-file-topic ${topicClass}">${escHtml(topicLabel)}</div>
            <div class="kb-file-size">${formatSize(f.file_size)}</div>
            <div class="kb-file-date" title="Modified">${f.modified_at || '—'}</div>
            <div class="kb-file-date" title="Created">${f.created_at || '—'}</div>
            <div class="kb-file-actions" style="display:flex;gap:2px;">
                ${f.id ? `<button class="kb-file-action" onclick="event.stopPropagation();openFileModal(${f.id})" title="Details">⋯</button>` : ''}
                <button class="kb-file-action" onclick="event.stopPropagation();renameItem('${escAttr(relPath)}','file')" title="Rename">✏️</button>
                <button class="kb-file-action" onclick="event.stopPropagation();moveItem('${escAttr(relPath)}','file')" title="Move">📦</button>
                <button class="kb-file-action" onclick="event.stopPropagation();copyItem('${escAttr(relPath)}','file')" title="Copy">📋</button>
                <button class="kb-file-action" onclick="event.stopPropagation();deleteFromDisk('${escAttr(relPath)}','file','${escAttr(f.filename)}')" title="Delete from disk">🗑️</button>
            </div>
        </div>`;
    }).join('');
}

// ── File Modal ──
async function openFileModal(id) {
    try {
        const r = await fetch(`knowledge_api.php?action=get&id=${id}`);
        const d = await r.json();
        if (!d.ok) return;
        const f = d.file;
        document.getElementById('fEditId').value = f.id;
        document.getElementById('fModalTitle').textContent = `${TYPE_ICONS[f.file_type] || '📎'} ${f.filename}`;
        document.getElementById('fTopic').value = f.topic || '';
        document.getElementById('fTags').value = f.tags || '';
        document.getElementById('fSummary').value = f.summary || '';
        document.getElementById('fExtractedText').textContent = f.extracted_text || '(no text extracted)';
        document.getElementById('fMeta').textContent = `Type: ${f.file_type} · Size: ${formatSize(f.file_size)} · Words: ${f.word_count} · Status: ${f.status} · Path: ${f.filepath}`;
        document.getElementById('fileModal').classList.add('show');
    } catch(e) { console.error(e); }
}

function openFileInTab() {
    const id = document.getElementById('fEditId').value;
    if (!id) return;
    window.open(`knowledge_api.php?action=open&id=${id}`, '_blank');
}

function openUntrackedFile(filepath) {
    window.open('knowledge_api.php?action=open_path&path=' + encodeURIComponent(filepath), '_blank');
}

function closeFileModal() {
    document.getElementById('fileModal').classList.remove('show');
}

async function saveFileMeta() {
    const id = document.getElementById('fEditId').value;
    if (!id) return;

    // Save tags
    let fd = new FormData();
    fd.append('id', id);
    fd.append('tags', document.getElementById('fTags').value);
    await fetch('knowledge_api.php?action=tag', {method:'POST', body:fd});

    // Save summary
    fd = new FormData();
    fd.append('id', id);
    fd.append('summary', document.getElementById('fSummary').value);
    await fetch('knowledge_api.php?action=summarize', {method:'POST', body:fd});

    Swal.fire({icon:'success', title:'Saved', timer:1200, showConfirmButton:false});
    loadFiles();
    loadFolderTree();
}

async function sortFile() {
    const id = document.getElementById('fEditId').value;
    const topic = document.getElementById('fTopic').value.trim();
    if (!id || !topic) { Swal.fire('Error', 'Enter a topic name', 'error'); return; }

    const fd = new FormData();
    fd.append('id', id);
    fd.append('topic', topic);
    const r = await fetch('knowledge_api.php?action=sort', {method:'POST', body:fd});
    const d = await r.json();
    if (d.ok) {
        closeFileModal();
        loadFiles(); loadFolderTree(); loadStats();
        Swal.fire({icon:'success', title:`Moved to ${topic}/`, timer:1500, showConfirmButton:false});
    } else {
        Swal.fire('Error', d.error || 'Failed', 'error');
    }
}

async function deleteFile() {
    const id = document.getElementById('fEditId').value;
    if (!id) return;
    const result = await Swal.fire({title:'Remove from knowledge base?', text:'File stays on disk', icon:'warning', showCancelButton:true, confirmButtonColor:'#ef4444', confirmButtonText:'Remove'});
    if (!result.isConfirmed) return;

    const fd = new FormData(); fd.append('id', id);
    await fetch('knowledge_api.php?action=delete', {method:'POST', body:fd});
    closeFileModal();
    loadFiles(); loadFolderTree(); loadStats();
}

async function scanFiles(scope) {
    Swal.fire({title:'Scanning...', text:'Looking for new files', allowOutsideClick:false, didOpen:()=>Swal.showLoading()});
    const fd = new FormData();
    fd.append('scope', scope || 'inbox');
    try {
        const r = await fetch('knowledge_api.php?action=scan', {method:'POST', body:fd});
        const d = await r.json();
        Swal.fire({icon:'success', title:'Scan Complete', html:`<pre style="text-align:left;font-size:0.75rem;max-height:300px;overflow:auto;">${escHtml(d.output || 'Done')}</pre>`, confirmButtonText:'OK'});
        loadFolderTree();
        loadFiles();
        loadStats();
    } catch(e) { Swal.fire('Error', 'Scan failed', 'error'); }
}

// ── Helpers ──
const knowledgeBase = '<?= getenv("HOME") ?>/Desktop/KNOWLEDGE';

// ── File Management Functions ──
async function createFolder() {
    const { value: name } = await Swal.fire({
        title: '📁 New Folder',
        input: 'text',
        inputPlaceholder: 'Folder name',
        showCancelButton: true,
        confirmButtonText: 'Create',
        confirmButtonColor: 'var(--accent)',
        background: '#1a1f2e', color: '#e5e7eb',
        inputValidator: v => { if (!v || !v.trim()) return 'Enter a name'; }
    });
    if (!name) return;
    const fd = new FormData();
    fd.append('parent', currentTopic === 'all' || currentTopic === 'inbox' ? '' : currentTopic);
    fd.append('name', name.trim());
    const r = await fetch('knowledge_api.php?action=create_folder', {method:'POST', body:fd});
    const d = await r.json();
    if (d.ok) {
        Swal.fire({icon:'success', title:'Created', text:d.message, timer:1500, showConfirmButton:false, background:'#1a1f2e', color:'#e5e7eb'});
        loadFolderTree(); loadFiles();
    } else {
        Swal.fire({icon:'error', title:'Error', text:d.error, background:'#1a1f2e', color:'#e5e7eb'});
    }
}

async function createFile() {
    const { value: formValues } = await Swal.fire({
        title: '📄 New File',
        html: `<input id="sw_fname" class="swal2-input" placeholder="File name (e.g. notes.md)">
               <textarea id="sw_fcontent" class="swal2-textarea" placeholder="Content (optional)" style="height:100px;font-family:monospace;font-size:0.8rem;"></textarea>`,
        showCancelButton: true,
        confirmButtonText: 'Create',
        confirmButtonColor: 'var(--accent)',
        background: '#1a1f2e', color: '#e5e7eb',
        preConfirm: () => {
            const name = document.getElementById('sw_fname').value.trim();
            if (!name) { Swal.showValidationMessage('Enter a file name'); return false; }
            return { name, content: document.getElementById('sw_fcontent').value };
        }
    });
    if (!formValues) return;
    const fd = new FormData();
    fd.append('parent', currentTopic === 'all' || currentTopic === 'inbox' ? '' : currentTopic);
    fd.append('name', formValues.name);
    fd.append('content', formValues.content);
    const r = await fetch('knowledge_api.php?action=create_file', {method:'POST', body:fd});
    const d = await r.json();
    if (d.ok) {
        Swal.fire({icon:'success', title:'Created', text:d.message, timer:1500, showConfirmButton:false, background:'#1a1f2e', color:'#e5e7eb'});
        loadFolderTree(); loadFiles(); loadStats();
    } else {
        Swal.fire({icon:'error', title:'Error', text:d.error, background:'#1a1f2e', color:'#e5e7eb'});
    }
}

async function renameItem(path, type) {
    const oldName = path.split('/').pop();
    const { value: newName } = await Swal.fire({
        title: `✏️ Rename ${type}`,
        input: 'text',
        inputValue: oldName,
        showCancelButton: true,
        confirmButtonText: 'Rename',
        confirmButtonColor: '#a78bfa',
        background: '#1a1f2e', color: '#e5e7eb',
        inputValidator: v => { if (!v || !v.trim()) return 'Enter a name'; }
    });
    if (!newName || newName === oldName) return;
    const fd = new FormData();
    fd.append('path', path);
    fd.append('new_name', newName.trim());
    const r = await fetch('knowledge_api.php?action=rename', {method:'POST', body:fd});
    const d = await r.json();
    if (d.ok) {
        Swal.fire({icon:'success', title:'Renamed', text:d.message, timer:1500, showConfirmButton:false, background:'#1a1f2e', color:'#e5e7eb'});
        loadFolderTree(); loadFiles(); loadStats();
    } else {
        Swal.fire({icon:'error', title:'Error', text:d.error, background:'#1a1f2e', color:'#e5e7eb'});
    }
}

async function moveItem(source, type) {
    // Build folder list for picker
    const folders = ['(root)'];
    function collectPaths(nodes, prefix) {
        nodes.forEach(n => {
            folders.push(n.path);
            if (n.children) collectPaths(n.children, n.path);
        });
    }
    collectPaths(diskTree, '');

    const { value: dest } = await Swal.fire({
        title: `📦 Move ${type}`,
        text: `Moving: ${source.split('/').pop()}`,
        input: 'select',
        inputOptions: Object.fromEntries(folders.map(f => [f === '(root)' ? '' : f, f])),
        showCancelButton: true,
        confirmButtonText: 'Move',
        confirmButtonColor: '#a78bfa',
        background: '#1a1f2e', color: '#e5e7eb',
        didOpen: () => {
            const sel = Swal.getInput();
            if (sel) { sel.style.background = '#0d1117'; sel.style.color = '#e5e7eb'; sel.style.border = '1px solid #30363d'; sel.style.borderRadius = '6px'; sel.style.padding = '8px'; }
        }
    });
    if (dest === undefined) return;
    const fd = new FormData();
    fd.append('source', source);
    fd.append('dest', dest);
    const r = await fetch('knowledge_api.php?action=move', {method:'POST', body:fd});
    const d = await r.json();
    if (d.ok) {
        Swal.fire({icon:'success', title:'Moved', text:d.message, timer:1500, showConfirmButton:false, background:'#1a1f2e', color:'#e5e7eb'});
        loadFolderTree(); loadFiles(); loadStats();
    } else {
        Swal.fire({icon:'error', title:'Error', text:d.error, background:'#1a1f2e', color:'#e5e7eb'});
    }
}

async function copyItem(source, type) {
    const folders = ['(root / same location)'];
    function collectPaths(nodes) {
        nodes.forEach(n => { folders.push(n.path); if (n.children) collectPaths(n.children); });
    }
    collectPaths(diskTree);

    const { value: dest } = await Swal.fire({
        title: `📋 Copy ${type}`,
        text: `Copying: ${source.split('/').pop()}`,
        input: 'select',
        inputOptions: Object.fromEntries(folders.map(f => [f === '(root / same location)' ? '' : f, f])),
        showCancelButton: true,
        confirmButtonText: 'Copy',
        confirmButtonColor: '#a78bfa',
        background: '#1a1f2e', color: '#e5e7eb',
        didOpen: () => {
            const sel = Swal.getInput();
            if (sel) { sel.style.background = '#0d1117'; sel.style.color = '#e5e7eb'; sel.style.border = '1px solid #30363d'; sel.style.borderRadius = '6px'; sel.style.padding = '8px'; }
        }
    });
    if (dest === undefined) return;
    const fd = new FormData();
    fd.append('source', source);
    fd.append('dest', dest);
    const r = await fetch('knowledge_api.php?action=copy', {method:'POST', body:fd});
    const d = await r.json();
    if (d.ok) {
        Swal.fire({icon:'success', title:'Copied', text:d.message, timer:1500, showConfirmButton:false, background:'#1a1f2e', color:'#e5e7eb'});
        loadFolderTree(); loadFiles(); loadStats();
    } else {
        Swal.fire({icon:'error', title:'Error', text:d.error, background:'#1a1f2e', color:'#e5e7eb'});
    }
}

async function deleteFromDisk(path, type, name) {
    const result = await Swal.fire({
        title: `🗑️ Delete ${type}?`,
        html: `<b>${escHtml(name)}</b><br><span style="color:#ef4444;font-size:0.85rem;">This permanently deletes from disk!</span>`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Delete',
        confirmButtonColor: '#ef4444',
        background: '#1a1f2e', color: '#e5e7eb',
    });
    if (!result.isConfirmed) return;
    const fd = new FormData();
    fd.append('path', path);
    const r = await fetch('knowledge_api.php?action=delete_disk', {method:'POST', body:fd});
    const d = await r.json();
    if (d.ok) {
        Swal.fire({icon:'success', title:'Deleted', text:d.message, timer:1500, showConfirmButton:false, background:'#1a1f2e', color:'#e5e7eb'});
        loadFolderTree(); loadFiles(); loadStats();
    } else {
        Swal.fire({icon:'error', title:'Error', text:d.error, background:'#1a1f2e', color:'#e5e7eb'});
    }
}

// ── Utilities ──
function formatSize(bytes) {
    if (!bytes) return '0B';
    if (bytes < 1024) return bytes + 'B';
    if (bytes < 1024*1024) return (bytes/1024).toFixed(1) + 'KB';
    if (bytes < 1024*1024*1024) return (bytes/(1024*1024)).toFixed(1) + 'MB';
    return (bytes/(1024*1024*1024)).toFixed(1) + 'GB';
}
function escHtml(s) { const d = document.createElement('div'); d.textContent = s || ''; return d.innerHTML; }
function escAttr(s) { return (s||'').replace(/'/g, "\\'").replace(/"/g, '&quot;'); }

document.getElementById('fileModal').addEventListener('click', function(e) {
    if (e.target === this) closeFileModal();
});
</script>

<?php require_once 'includes/footer.php'; ?>
