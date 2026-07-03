<?php
require_once 'config.php';
require_once 'includes/db.php';
requireLogin();

$page_title = '🪟 Widgets';
$LIBRARY_DIR  = '/home/kali/.openclaw/workspace/widgets/library';
$LIBRARY_FILE = $LIBRARY_DIR . '/_library.json';
$WM = '/home/kali/.openclaw/workspace/kali_widget_manager.py';

// ── API handler ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input  = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = $input['action'] ?? '';

    function loadLibrary($LIBRARY_FILE) {
        if (!file_exists($LIBRARY_FILE)) return [];
        $lib = json_decode(file_get_contents($LIBRARY_FILE), true) ?: [];
        return array_values($lib);
    }

    function loadEntry($LIBRARY_DIR, $id) {
        $f = $LIBRARY_DIR . '/' . basename($id) . '.json';
        return file_exists($f) ? json_decode(file_get_contents($f), true) : null;
    }

    function saveEntry($LIBRARY_DIR, $LIBRARY_FILE, $entry) {
        if (!is_dir($LIBRARY_DIR)) mkdir($LIBRARY_DIR, 0755, true);
        $f = $LIBRARY_DIR . '/' . $entry['id'] . '.json';
        file_put_contents($f, json_encode($entry, JSON_PRETTY_PRINT));
        // Rebuild index
        $lib = [];
        foreach (glob($LIBRARY_DIR . '/lib_*.json') as $fp) {
            $e = json_decode(file_get_contents($fp), true);
            if ($e) $lib[$e['id']] = array_intersect_key($e, array_flip([
                'id','type','title','description','category',
                'created_at','updated_at','launch_count','last_launched'
            ]));
        }
        file_put_contents($LIBRARY_FILE, json_encode($lib, JSON_PRETTY_PRINT));
    }

    // List
    if ($action === 'list') {
        $items = loadLibrary($LIBRARY_FILE);
        // Attach full data for each
        $full = [];
        foreach ($items as $item) {
            $e = loadEntry($LIBRARY_DIR, $item['id']);
            if ($e) $full[] = $e;
        }
        usort($full, fn($a,$b) => strcmp($b['updated_at'] ?? '', $a['updated_at'] ?? ''));
        echo json_encode(['success' => true, 'widgets' => $full]);
        exit;
    }

    // Launch
    if ($action === 'launch') {
        $id = $input['id'] ?? '';
        $out = shell_exec("python3 $WM --lib-launch " . escapeshellarg($id) . " 2>&1");
        $wid = null;
        if (preg_match('/✅ Launched: (\S+)/', $out, $m)) $wid = $m[1];
        echo json_encode(['success' => (bool)$wid, 'widget_id' => $wid, 'output' => trim($out)]);
        exit;
    }

    // Save new
    if ($action === 'save') {
        $type  = $input['type']  ?? 'html';
        $title = trim($input['title'] ?? 'Untitled');
        $desc  = trim($input['description'] ?? '');
        $cat   = trim($input['category'] ?? 'General');
        $data  = $input['data']  ?? [];
        $id    = 'lib_' . substr(md5($title . microtime()), 0, 10);
        $now   = date('Y-m-d H:i:s');
        $entry = compact('id','type','title','description','category','data') + [
            'desc' => $desc,
            'description' => $desc,
            'category' => $cat,
            'created_at' => $now, 'updated_at' => $now,
            'launch_count' => 0, 'last_launched' => null
        ];
        saveEntry($LIBRARY_DIR, $LIBRARY_FILE, $entry);
        echo json_encode(['success' => true, 'id' => $id]);
        exit;
    }

    // Update
    if ($action === 'update') {
        $id    = $input['id'] ?? '';
        $entry = loadEntry($LIBRARY_DIR, $id);
        if (!$entry) { echo json_encode(['success' => false, 'error' => 'Not found']); exit; }
        if (isset($input['title']))       $entry['title']       = trim($input['title']);
        if (isset($input['description'])) $entry['description'] = trim($input['description']);
        if (isset($input['category']))    $entry['category']    = trim($input['category']);
        if (isset($input['data']))        $entry['data']        = array_merge($entry['data'] ?? [], $input['data']);
        $entry['updated_at'] = date('Y-m-d H:i:s');
        saveEntry($LIBRARY_DIR, $LIBRARY_FILE, $entry);
        echo json_encode(['success' => true]);
        exit;
    }

    // Delete
    if ($action === 'delete') {
        $id = basename($input['id'] ?? '');
        $f  = $LIBRARY_DIR . '/' . $id . '.json';
        if (file_exists($f)) unlink($f);
        // Rebuild index
        $lib = [];
        foreach (glob($LIBRARY_DIR . '/lib_*.json') as $fp) {
            $e = json_decode(file_get_contents($fp), true);
            if ($e) $lib[$e['id']] = $e;
        }
        file_put_contents($LIBRARY_FILE, json_encode($lib, JSON_PRETTY_PRINT));
        echo json_encode(['success' => true]);
        exit;
    }

    echo json_encode(['success' => false, 'error' => 'Unknown action']);
    exit;
}

require_once 'includes/header.php';
?>

<style>
.widgets-layout { display: flex; gap: 20px; min-height: 70vh; }

/* Sidebar */
.widgets-sidebar {
    width: 200px;
    flex-shrink: 0;
    display: flex;
    flex-direction: column;
    gap: 4px;
}
.widgets-sidebar h3 {
    font-size: 0.72rem;
    color: var(--text-muted);
    text-transform: uppercase;
    letter-spacing: 0.08em;
    padding: 0 8px;
    margin: 0 0 8px;
}
.cat-item {
    padding: 7px 12px;
    border-radius: 7px;
    font-size: 0.82rem;
    color: var(--text-secondary);
    cursor: pointer;
    display: flex;
    justify-content: space-between;
    align-items: center;
    transition: background 0.15s, color 0.15s;
    border: 1px solid transparent;
}
.cat-item:hover { background: rgba(255,255,255,0.05); color: var(--text-primary); }
.cat-item.active { background: rgba(167,139,250,0.12); color: #a78bfa; border-color: rgba(167,139,250,0.25); }
.cat-count { font-size: 0.68rem; background: rgba(255,255,255,0.08); padding: 1px 6px; border-radius: 8px; }

/* Main area */
.widgets-main { flex: 1; min-width: 0; }
.widgets-toolbar {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 18px;
    flex-wrap: wrap;
}
.widgets-search {
    flex: 1;
    min-width: 180px;
    padding: 8px 12px;
    background: var(--bg-input);
    border: 1px solid var(--border);
    border-radius: 8px;
    color: var(--text-primary);
    font-size: 0.83rem;
    outline: none;
}
.widgets-search:focus { border-color: rgba(167,139,250,0.5); }
.btn-new-widget {
    padding: 8px 18px;
    background: rgba(167,139,250,0.15);
    border: 1px solid rgba(167,139,250,0.35);
    border-radius: 8px;
    color: #a78bfa;
    font-size: 0.83rem;
    cursor: pointer;
    white-space: nowrap;
    transition: background 0.15s;
}
.btn-new-widget:hover { background: rgba(167,139,250,0.25); }

/* Widget cards grid */
.widgets-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
    gap: 14px;
}
.widget-card {
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 16px;
    display: flex;
    flex-direction: column;
    gap: 10px;
    transition: border-color 0.15s, box-shadow 0.15s;
    position: relative;
}
.widget-card:hover {
    border-color: rgba(167,139,250,0.3);
    box-shadow: 0 4px 20px rgba(0,0,0,0.3);
}
.widget-card-header { display: flex; align-items: flex-start; gap: 10px; }
.widget-card-icon {
    font-size: 1.4rem;
    width: 36px;
    height: 36px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgba(167,139,250,0.1);
    border-radius: 8px;
    flex-shrink: 0;
}
.widget-card-meta { flex: 1; min-width: 0; }
.widget-card-title {
    font-size: 0.9rem;
    font-weight: 600;
    color: var(--text-primary);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.widget-card-type {
    font-size: 0.68rem;
    color: var(--text-muted);
    font-family: var(--mono);
    margin-top: 2px;
}
.widget-card-desc {
    font-size: 0.78rem;
    color: var(--text-secondary);
    line-height: 1.4;
    min-height: 18px;
}
.widget-card-cat {
    display: inline-block;
    font-size: 0.68rem;
    padding: 2px 8px;
    border-radius: 8px;
    background: rgba(255,255,255,0.06);
    color: var(--text-muted);
    border: 1px solid rgba(255,255,255,0.08);
}
.widget-card-footer {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-top: 4px;
    flex-wrap: wrap;
}
.widget-card-footer .launch-btn {
    flex: 1;
    padding: 7px 0;
    background: var(--accent-dim);
    border: 1px solid var(--border-accent);
    border-radius: 7px;
    color: var(--accent);
    font-size: 0.8rem;
    cursor: pointer;
    text-align: center;
    transition: background 0.15s;
}
.widget-card-footer .launch-btn:hover { background: var(--accent-glow); }
.widget-card-footer .icon-btn {
    width: 32px;
    height: 32px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgba(255,255,255,0.04);
    border: 1px solid var(--border);
    border-radius: 7px;
    cursor: pointer;
    font-size: 0.85rem;
    transition: background 0.15s;
    color: var(--text-muted);
}
.widget-card-footer .icon-btn:hover { background: rgba(255,255,255,0.1); color: var(--text-primary); }
.widget-card-footer .icon-btn.del:hover { background: rgba(239,68,68,0.15); color: #ef4444; border-color: rgba(239,68,68,0.3); }
.widget-launch-count {
    font-size: 0.65rem;
    color: var(--text-muted);
    margin-left: auto;
}
.widgets-empty {
    grid-column: 1/-1;
    text-align: center;
    padding: 60px 20px;
    color: var(--text-muted);
    font-size: 0.9rem;
}
.widgets-empty .empty-icon { font-size: 3rem; margin-bottom: 12px; }
</style>

<div class="widgets-layout">

    <!-- Sidebar: categories -->
    <div class="widgets-sidebar">
        <h3>Categories</h3>
        <div class="cat-item active" data-cat="all" onclick="filterCat('all', this)">
            All <span class="cat-count" id="catCount_all">0</span>
        </div>
        <div id="catList"></div>
        <div style="margin-top:16px;padding:0 8px;">
            <button onclick="showNewCatDialog()" style="width:100%;padding:6px;background:none;border:1px dashed rgba(255,255,255,0.15);border-radius:6px;color:var(--text-muted);font-size:0.75rem;cursor:pointer;">+ New Category</button>
        </div>
    </div>

    <!-- Main: toolbar + grid -->
    <div class="widgets-main">
        <div class="widgets-toolbar">
            <input class="widgets-search" id="widgetSearch" placeholder="🔍 Search widgets..." oninput="filterSearch(this.value)">
            <button class="btn-new-widget" onclick="showCreateDialog()">＋ New Widget</button>
        </div>
        <div class="widgets-grid" id="widgetsGrid">
            <div class="widgets-empty"><div class="empty-icon">🪟</div>No saved widgets yet.<br>Ask Kali to create one, or click <strong>+ New Widget</strong>.</div>
        </div>
    </div>
</div>

<script>
const TYPE_ICONS = {timer:'⏱️', html:'🖼️', code:'💻', live_output:'📡', chart:'📊', browser:'🌐'};
const TYPE_LABELS = {timer:'Timer', html:'HTML / Mockup', code:'Code', live_output:'Live Output', chart:'Chart', browser:'Browser View'};

let allWidgets = [];
let activeCat  = 'all';
let searchQ    = '';

async function api(action, data = {}) {
    const r = await fetch('widgets.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action, ...data})
    });
    return r.json();
}

async function loadWidgets() {
    const data = await api('list');
    if (!data.success) return;
    allWidgets = data.widgets || [];
    renderAll();
}

function renderAll() {
    let items = allWidgets;
    if (activeCat !== 'all') items = items.filter(w => (w.category || 'General') === activeCat);
    if (searchQ) {
        const q = searchQ.toLowerCase();
        items = items.filter(w =>
            (w.title || '').toLowerCase().includes(q) ||
            (w.description || '').toLowerCase().includes(q) ||
            (w.category || '').toLowerCase().includes(q)
        );
    }
    renderGrid(items);
    renderCats();
}

function renderGrid(items) {
    const grid = document.getElementById('widgetsGrid');
    if (!items.length) {
        grid.innerHTML = `<div class="widgets-empty"><div class="empty-icon">🪟</div>${activeCat !== 'all' ? 'No widgets in this category.' : 'No saved widgets yet.<br>Ask Kali to create one, or click <strong>+ New Widget</strong>.'}</div>`;
        return;
    }
    grid.innerHTML = items.map(w => {
        const icon  = TYPE_ICONS[w.type] || '🪟';
        const label = TYPE_LABELS[w.type] || w.type;
        const desc  = w.description ? `<div class="widget-card-desc">${escHtml(w.description)}</div>` : '<div class="widget-card-desc" style="color:var(--text-muted);font-style:italic;">No description</div>';
        const count = w.launch_count > 0 ? `<span class="widget-launch-count">▶ ${w.launch_count}x</span>` : '';
        return `<div class="widget-card" id="wcard_${w.id}">
            <div class="widget-card-header">
                <div class="widget-card-icon">${icon}</div>
                <div class="widget-card-meta">
                    <div class="widget-card-title">${escHtml(w.title)}</div>
                    <div class="widget-card-type">${label}</div>
                </div>
            </div>
            ${desc}
            <div><span class="widget-card-cat">${escHtml(w.category || 'General')}</span></div>
            <div class="widget-card-footer">
                <button class="launch-btn" onclick="launchWidget('${w.id}')">▶ Launch</button>
                <button class="icon-btn" onclick="editWidget('${w.id}')" title="Edit">✏️</button>
                <button class="icon-btn del" onclick="deleteWidget('${w.id}', '${escHtml(w.title)}')" title="Delete">🗑</button>
                ${count}
            </div>
        </div>`;
    }).join('');
}

function renderCats() {
    const cats = {};
    allWidgets.forEach(w => {
        const c = w.category || 'General';
        cats[c] = (cats[c] || 0) + 1;
    });
    document.getElementById('catCount_all').textContent = allWidgets.length;
    const list = document.getElementById('catList');
    list.innerHTML = Object.entries(cats).sort().map(([c, n]) =>
        `<div class="cat-item${activeCat === c ? ' active' : ''}" data-cat="${escHtml(c)}" onclick="filterCat('${escHtml(c)}', this)">
            ${escHtml(c)} <span class="cat-count">${n}</span>
        </div>`
    ).join('');
}

function filterCat(cat, el) {
    activeCat = cat;
    document.querySelectorAll('.cat-item').forEach(e => e.classList.remove('active'));
    el.classList.add('active');
    renderAll();
}

function filterSearch(q) {
    searchQ = q;
    renderAll();
}

async function launchWidget(id) {
    const btn = document.querySelector(`#wcard_${id} .launch-btn`);
    if (btn) { btn.textContent = '⏳ Launching...'; btn.disabled = true; }
    const data = await api('launch', {id});
    if (data.success) {
        Swal.fire({
            toast: true, position: 'top-end', icon: 'success',
            title: 'Widget launched in Chat2!',
            text: 'Switch to Chat2 to see it.',
            showConfirmButton: false, timer: 3000,
            background: '#1a1f2e', color: '#e5e7eb'
        });
        // Update launch count in UI
        await loadWidgets();
    } else {
        Swal.fire({ icon: 'error', title: 'Launch failed', text: data.output || 'Unknown error', background: '#1a1f2e', color: '#e5e7eb' });
        if (btn) { btn.textContent = '▶ Launch'; btn.disabled = false; }
    }
}

async function deleteWidget(id, title) {
    const result = await Swal.fire({
        title: 'Delete widget?',
        text: `"${title}" will be permanently removed.`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Delete',
        confirmButtonColor: '#ef4444',
        background: '#1a1f2e', color: '#e5e7eb'
    });
    if (!result.isConfirmed) return;
    await api('delete', {id});
    await loadWidgets();
}

async function editWidget(id) {
    const w = allWidgets.find(x => x.id === id);
    if (!w) return;

    // Build data fields based on type
    let dataFields = '';
    const d = w.data || {};
    if (w.type === 'timer') {
        dataFields = `<label style="font-size:0.8rem;color:var(--text-muted);">Duration (seconds)</label>
            <input id="sw_seconds" class="swal2-input" type="number" value="${d.seconds || 300}" style="margin:4px 0 10px;">`;
    } else if (w.type === 'html') {
        dataFields = `<label style="font-size:0.8rem;color:var(--text-muted);">HTML Content</label>
            <textarea id="sw_html" class="swal2-textarea" style="height:120px;font-family:monospace;font-size:0.75rem;">${escHtml(d.html || '')}</textarea>`;
    } else if (w.type === 'code') {
        dataFields = `<label style="font-size:0.8rem;color:var(--text-muted);">Code</label>
            <textarea id="sw_code" class="swal2-textarea" style="height:100px;font-family:monospace;font-size:0.75rem;">${escHtml(d.code || '')}</textarea>
            <label style="font-size:0.8rem;color:var(--text-muted);">Language</label>
            <input id="sw_lang" class="swal2-input" value="${escHtml(d.lang || 'python')}" style="margin:4px 0 10px;">`;
    } else if (w.type === 'live_output') {
        dataFields = `<label style="font-size:0.8rem;color:var(--text-muted);">Command</label>
            <input id="sw_command" class="swal2-input" value="${escHtml(d.command || '')}" style="margin:4px 0 10px;font-family:monospace;">`;
    }

    const { value: formValues } = await Swal.fire({
        title: 'Edit Widget',
        html: `
            <label style="font-size:0.8rem;color:var(--text-muted);">Name</label>
            <input id="sw_title" class="swal2-input" value="${escHtml(w.title)}" style="margin:4px 0 10px;">
            <label style="font-size:0.8rem;color:var(--text-muted);">Description</label>
            <input id="sw_desc" class="swal2-input" value="${escHtml(w.description || '')}" placeholder="Optional description" style="margin:4px 0 10px;">
            <label style="font-size:0.8rem;color:var(--text-muted);">Category</label>
            <input id="sw_cat" class="swal2-input" value="${escHtml(w.category || 'General')}" style="margin:4px 0 16px;">
            ${dataFields}`,
        showCancelButton: true,
        confirmButtonText: 'Save',
        confirmButtonColor: '#a78bfa',
        background: '#1a1f2e', color: '#e5e7eb',
        preConfirm: () => {
            const result = {
                title: document.getElementById('sw_title').value.trim(),
                description: document.getElementById('sw_desc').value.trim(),
                category: document.getElementById('sw_cat').value.trim() || 'General',
                data: {}
            };
            if (!result.title) { Swal.showValidationMessage('Name is required'); return false; }
            if (w.type === 'timer' && document.getElementById('sw_seconds'))
                result.data.seconds = parseInt(document.getElementById('sw_seconds').value) || 300;
            if (w.type === 'html' && document.getElementById('sw_html'))
                result.data.html = document.getElementById('sw_html').value;
            if (w.type === 'code') {
                if (document.getElementById('sw_code')) result.data.code = document.getElementById('sw_code').value;
                if (document.getElementById('sw_lang')) result.data.lang = document.getElementById('sw_lang').value;
            }
            if (w.type === 'live_output' && document.getElementById('sw_command'))
                result.data.command = document.getElementById('sw_command').value.trim();
            return result;
        }
    });
    if (!formValues) return;
    await api('update', {id, ...formValues});
    await loadWidgets();
}

async function showCreateDialog() {
    const { value: type } = await Swal.fire({
        title: 'Widget Type',
        input: 'select',
        inputOptions: {
            timer: '⏱️ Timer — countdown or stopwatch',
            html: '🖼️ HTML — mockup, animation, prototype',
            code: '💻 Code — syntax-highlighted snippet',
            live_output: '📡 Live Output — stream a shell command',
        },
        inputPlaceholder: 'Choose type...',
        showCancelButton: true,
        confirmButtonText: 'Next →',
        confirmButtonColor: '#a78bfa',
        background: '#1a1f2e', color: '#e5e7eb'
    });
    if (!type) return;

    let dataFields = '';
    if (type === 'timer') {
        dataFields = `<label style="font-size:0.8rem;color:var(--text-muted);">Duration (seconds)</label>
            <input id="sw_seconds" class="swal2-input" type="number" value="300" placeholder="e.g. 1500 = 25 min" style="margin:4px 0 10px;">
            <label style="font-size:0.8rem;color:var(--text-muted);">Mode</label>
            <select id="sw_mode" class="swal2-select" style="margin:4px 0 10px;width:100%;padding:8px;background:var(--bg-input);border:1px solid var(--border);border-radius:6px;color:var(--text-primary);">
                <option value="countdown">Countdown</option>
                <option value="stopwatch">Stopwatch</option>
            </select>`;
    } else if (type === 'html') {
        dataFields = `<label style="font-size:0.8rem;color:var(--text-muted);">HTML Content</label>
            <textarea id="sw_html" class="swal2-textarea" placeholder="Paste your HTML here..." style="height:140px;font-family:monospace;font-size:0.75rem;"></textarea>`;
    } else if (type === 'code') {
        dataFields = `<label style="font-size:0.8rem;color:var(--text-muted);">Code</label>
            <textarea id="sw_code" class="swal2-textarea" placeholder="Paste your code here..." style="height:120px;font-family:monospace;font-size:0.75rem;"></textarea>
            <label style="font-size:0.8rem;color:var(--text-muted);">Language</label>
            <input id="sw_lang" class="swal2-input" value="python" style="margin:4px 0 10px;">`;
    } else if (type === 'live_output') {
        dataFields = `<label style="font-size:0.8rem;color:var(--text-muted);">Shell Command</label>
            <input id="sw_command" class="swal2-input" placeholder="e.g. nmap -sn 192.168.0.0/24" style="margin:4px 0 10px;font-family:monospace;">`;
    }

    const { value: formValues } = await Swal.fire({
        title: `New ${TYPE_LABELS[type]} Widget`,
        html: `
            <label style="font-size:0.8rem;color:var(--text-muted);">Name</label>
            <input id="sw_title" class="swal2-input" placeholder="Widget name" style="margin:4px 0 10px;">
            <label style="font-size:0.8rem;color:var(--text-muted);">Description (optional)</label>
            <input id="sw_desc" class="swal2-input" placeholder="What does this do?" style="margin:4px 0 10px;">
            <label style="font-size:0.8rem;color:var(--text-muted);">Category</label>
            <input id="sw_cat" class="swal2-input" value="General" style="margin:4px 0 16px;">
            ${dataFields}`,
        showCancelButton: true,
        confirmButtonText: 'Save Widget',
        confirmButtonColor: '#a78bfa',
        background: '#1a1f2e', color: '#e5e7eb',
        preConfirm: () => {
            const result = {
                type,
                title: document.getElementById('sw_title').value.trim(),
                description: document.getElementById('sw_desc').value.trim(),
                category: document.getElementById('sw_cat').value.trim() || 'General',
                data: {}
            };
            if (!result.title) { Swal.showValidationMessage('Name is required'); return false; }
            if (type === 'timer') {
                result.data.seconds = parseInt(document.getElementById('sw_seconds')?.value) || 300;
                result.data.mode    = document.getElementById('sw_mode')?.value || 'countdown';
                result.data.label   = result.title;
            }
            if (type === 'html')        result.data.html    = document.getElementById('sw_html')?.value || '';
            if (type === 'code') {
                result.data.code     = document.getElementById('sw_code')?.value || '';
                result.data.lang     = document.getElementById('sw_lang')?.value || 'python';
                result.data.runnable = true;
            }
            if (type === 'live_output') result.data.command = document.getElementById('sw_command')?.value.trim() || '';
            return result;
        }
    });
    if (!formValues) return;
    const res = await api('save', formValues);
    if (res.success) {
        Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: 'Widget saved!', showConfirmButton: false, timer: 2000, background: '#1a1f2e', color: '#e5e7eb' });
        await loadWidgets();
    }
}

function showNewCatDialog() {
    Swal.fire({
        title: 'New Category',
        input: 'text',
        inputPlaceholder: 'Category name',
        showCancelButton: true,
        confirmButtonText: 'Create',
        confirmButtonColor: '#a78bfa',
        background: '#1a1f2e', color: '#e5e7eb',
        inputValidator: v => { if (!v || !v.trim()) return 'Enter a name'; }
    }).then(r => {
        if (r.isConfirmed) {
            filterCat(r.value.trim(), { classList: { add: () => {}, remove: () => {} } });
            Swal.fire({ toast: true, position: 'top-end', icon: 'info', title: 'Category ready — save a widget to it!', showConfirmButton: false, timer: 2500, background: '#1a1f2e', color: '#e5e7eb' });
        }
    });
}

function escHtml(s) {
    return String(s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

// ── Built-in Browser Widget card ─────────────────────────────────────────────
function renderBuiltinBrowserCard() {
    if (document.getElementById('builtin_browser_card')) return;
    const grid = document.getElementById('widgetsGrid');
    if (!grid) return;
    const card = document.createElement('div');
    card.className = 'widget-card';
    card.id = 'builtin_browser_card';
    card.style.borderColor = 'rgba(139,92,246,0.35)';
    card.innerHTML = `
        <div class="widget-card-header">
            <div class="widget-card-icon" style="background:rgba(139,92,246,0.15);">🌐</div>
            <div class="widget-card-meta">
                <div class="widget-card-title">Browser View</div>
                <div class="widget-card-type">Built-in · Screenshot Viewer</div>
            </div>
        </div>
        <div class="widget-card-desc">Floating screenshot panel — pops up when Kali browses a URL. Scroll, click, fill forms, Take Over with live VNC.</div>
        <div><span class="widget-card-cat" style="background:rgba(139,92,246,0.1);border-color:rgba(139,92,246,0.25);color:#a78bfa;">Built-in</span></div>
        <div class="widget-card-footer">
            <button class="launch-btn" onclick="window.open('chat_window.php','_blank')" style="background:rgba(139,92,246,0.15);border-color:rgba(139,92,246,0.35);color:#a78bfa;">▶ Open in Chat</button>
            <button class="icon-btn" onclick="window.open('browser_shot.php?action=img&t='+Date.now(),'_blank')" title="View latest screenshot">🖼️</button>
        </div>
        <div style="font-size:0.68rem;color:var(--text-muted);margin-top:4px;">
            Screenshot: <code style="font-size:0.68rem;color:#a78bfa;">/tmp/kali_browser/latest.png</code>
        </div>`;
    grid.insertBefore(card, grid.firstChild);
}

// Init
loadWidgets();
// Inject built-in card after widgets load (short delay to let renderGrid finish)
setTimeout(() => { if (activeCat === 'all') renderBuiltinBrowserCard(); }, 300);
</script>

<?php require_once 'includes/footer.php'; ?>
