<?php
/**
 * KALI DB EXPLORER — SSMS-style SQLite browser
 */
require_once 'config.php';
requireLogin();

$page_title = '🗄️ DB Explorer';
require_once 'includes/header.php';

// Discover all SQLite DBs
$dbs = [
    'kali_memory'   => WORKSPACE_PATH . '/memory_system/kali_memory.db',
    'kali_learning' => WORKSPACE_PATH . '/kali_learning.db',
];
// Also scan workspace root for any other .db files
foreach (glob(WORKSPACE_PATH . '/*.db') as $f) {
    $key = basename($f, '.db');
    if (!isset($dbs[$key])) $dbs[$key] = $f;
}

// Build schema for all DBs
$schema = [];
foreach ($dbs as $dbKey => $dbPath) {
    if (!file_exists($dbPath)) continue;
    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        $tableData = [];
        foreach ($tables as $tbl) {
            $cols = $pdo->query("PRAGMA table_info(`$tbl`)")->fetchAll(PDO::FETCH_ASSOC);
            $count = $pdo->query("SELECT COUNT(*) FROM `$tbl`")->fetchColumn();
            $tableData[$tbl] = ['cols' => $cols, 'rows' => (int)$count];
        }
        $schema[$dbKey] = [
            'path'   => $dbPath,
            'size'   => round(filesize($dbPath) / 1024 / 1024, 2),
            'tables' => $tableData,
        ];
    } catch (Exception $e) {
        $schema[$dbKey] = ['path' => $dbPath, 'error' => $e->getMessage(), 'tables' => []];
    }
}
?>
<style>
.dbe-layout {
    display: grid;
    grid-template-columns: 280px 4px 1fr;
    gap: 0;
    height: calc(100vh - 70px);
    border: 1px solid var(--border);
    border-radius: var(--radius-lg);
    overflow: hidden;
    background: var(--bg-primary);
}

/* ── Resize handle ── */
.dbe-resizer {
    background: var(--border);
    cursor: col-resize;
    transition: background 0.15s;
    position: relative;
    z-index: 10;
}
.dbe-resizer:hover, .dbe-resizer.dragging { background: var(--accent); }

/* ── Left Tree Panel ── */
.dbe-tree {
    background: #0d1117;
    border-right: 1px solid var(--border);
    overflow-y: auto;
    font-size: 0.8rem;
    font-family: var(--mono);
}
.dbe-tree-header {
    padding: 10px 12px;
    font-size: 0.72rem;
    font-weight: 700;
    color: var(--text-muted);
    text-transform: uppercase;
    letter-spacing: 0.06em;
    border-bottom: 1px solid var(--border);
    background: #080b10;
    display: flex;
    align-items: center;
    gap: 6px;
}
.dbe-db-node { border-bottom: 1px solid rgba(255,255,255,0.04); }
.dbe-db-header {
    display: flex; align-items: center; gap: 6px;
    padding: 8px 10px; cursor: pointer;
    color: var(--text-primary); font-weight: 600; font-size: 0.8rem;
    transition: background 0.15s;
}
.dbe-db-header:hover { background: rgba(255,255,255,0.04); }
.dbe-db-toggle { font-size: 0.6rem; color: var(--text-muted); transition: transform 0.2s; width: 10px; }
.dbe-db-toggle.open { transform: rotate(90deg); }
.dbe-db-tables { display: none; padding-left: 8px; }
.dbe-db-tables.open { display: block; }
.dbe-tables-label {
    display: flex; align-items: center; gap: 5px;
    padding: 5px 10px; font-size: 0.72rem; color: var(--text-muted);
    cursor: pointer;
}
.dbe-tables-label:hover { color: var(--text-secondary); }
.dbe-table-node {
    display: flex; align-items: center; gap: 6px;
    padding: 5px 10px 5px 22px; cursor: pointer;
    color: var(--text-secondary); font-size: 0.78rem;
    border-radius: 4px; margin: 1px 4px;
    transition: background 0.1s;
}
.dbe-table-node:hover { background: rgba(255,255,255,0.05); color: var(--text-primary); }
.dbe-table-node.active { background: rgba(0,255,136,0.1); color: var(--accent); }
.dbe-table-count {
    margin-left: auto; font-size: 0.65rem; color: var(--text-muted);
    background: var(--bg-secondary); padding: 1px 5px; border-radius: 6px;
}
.dbe-col-list { display: none; padding-left: 14px; }
.dbe-col-list.open { display: block; }
.dbe-col-item {
    display: flex; align-items: center; gap: 5px;
    padding: 3px 10px 3px 22px; font-size: 0.72rem; color: var(--text-muted);
}
.dbe-col-type { color: #4a9eff; font-size: 0.68rem; }
.dbe-col-pk { color: var(--gold); font-size: 0.65rem; }

/* ── Right Content Panel ── */
.dbe-content {
    display: flex; flex-direction: column; overflow: hidden; background: var(--bg-primary);
}
.dbe-content-header {
    padding: 10px 16px; border-bottom: 1px solid var(--border);
    background: #080b10; display: flex; align-items: center; gap: 10px; flex-shrink: 0;
}
.dbe-tab-bar {
    display: flex; gap: 2px; border-bottom: 1px solid var(--border);
    background: #0a0d12; padding: 0 12px; flex-shrink: 0;
}
.dbe-tab {
    padding: 7px 16px; font-size: 0.78rem; cursor: pointer;
    color: var(--text-muted); border-bottom: 2px solid transparent;
    transition: all 0.15s; font-family: var(--mono);
}
.dbe-tab:hover { color: var(--text-primary); }
.dbe-tab.active { color: var(--accent); border-bottom-color: var(--accent); }
.dbe-pane { flex: 1; overflow: auto; padding: 14px 16px; display: none; }
.dbe-pane.active { display: block; }

/* ── Columns table ── */
.dbe-cols-table { width: 100%; border-collapse: collapse; font-size: 0.8rem; font-family: var(--mono); }
.dbe-cols-table th {
    text-align: left; padding: 7px 12px; font-size: 0.7rem; font-weight: 700;
    color: var(--accent); text-transform: uppercase; letter-spacing: 0.04em;
    border-bottom: 1px solid var(--border); background: #0a0d12; position: sticky; top: 0;
}
.dbe-cols-table td { padding: 6px 12px; border-bottom: 1px solid rgba(255,255,255,0.04); color: var(--text-secondary); }
.dbe-cols-table tr:hover td { background: rgba(255,255,255,0.02); }
.dbe-cols-table .col-name { color: var(--text-primary); font-weight: 600; }
.dbe-cols-table .col-type { color: #4a9eff; }
.dbe-cols-table .col-pk { color: var(--gold); }
.dbe-cols-table .col-nn { color: var(--red); font-size: 0.7rem; }
.dbe-cols-table .col-def { color: var(--text-muted); font-size: 0.72rem; }

/* ── Data preview table ── */
.dbe-data-wrap { overflow: auto; }
.dbe-data-table { border-collapse: collapse; font-size: 0.78rem; font-family: var(--mono); white-space: nowrap; }
.dbe-data-table th {
    padding: 6px 12px; background: #0a0d12; color: var(--accent);
    font-size: 0.7rem; text-transform: uppercase; letter-spacing: 0.03em;
    border: 1px solid var(--border); position: sticky; top: 0; font-weight: 700;
}
.dbe-data-table td {
    padding: 5px 12px; border: 1px solid rgba(255,255,255,0.05);
    color: var(--text-secondary); max-width: 300px; overflow: hidden;
    text-overflow: ellipsis;
}
.dbe-data-table tr:nth-child(even) td { background: rgba(255,255,255,0.015); }
.dbe-data-table tr:hover td { background: rgba(0,255,136,0.04); }
.dbe-null { color: var(--text-muted); font-style: italic; font-size: 0.7rem; }

/* ── Tree search ── */
.dbe-tree-search {
    padding: 7px 10px; border-bottom: 1px solid var(--border); background: #080b10;
}
.dbe-tree-search input {
    width: 100%; padding: 5px 8px; font-size: 0.75rem; font-family: var(--mono);
    background: var(--bg-input); border: 1px solid var(--border); color: var(--text-primary);
    border-radius: 4px; outline: none; box-sizing: border-box;
}
.dbe-tree-search input:focus { border-color: var(--accent); }
.dbe-table-node.hidden { display: none; }

/* ── Data toolbar ── */
.dbe-data-toolbar {
    display: flex; align-items: center; gap: 8px; padding: 8px 14px;
    border-bottom: 1px solid var(--border); background: #0a0d12; flex-shrink: 0;
}
.dbe-data-toolbar input {
    flex: 1; padding: 5px 10px; font-size: 0.8rem; font-family: var(--mono);
    background: var(--bg-input); border: 1px solid var(--border); color: var(--text-primary);
    border-radius: 4px; outline: none;
}
.dbe-data-toolbar input:focus { border-color: var(--accent); }
.dbe-data-toolbar select {
    padding: 5px 8px; font-size: 0.78rem; font-family: var(--mono);
    background: var(--bg-input); border: 1px solid var(--border); color: var(--text-primary);
    border-radius: 4px; outline: none; cursor: pointer;
}
.dbe-data-toolbar .dbe-row-count { font-size: 0.72rem; color: var(--text-muted); white-space: nowrap; font-family: var(--mono); }
.dbe-highlight { background: rgba(255,193,7,0.25); color: #fff; border-radius: 2px; }
.dbe-welcome {
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    height: 100%; color: var(--text-muted); gap: 10px;
}
.dbe-welcome-icon { font-size: 3rem; }
.dbe-status-bar {
    padding: 5px 14px; font-size: 0.7rem; color: var(--text-muted);
    border-top: 1px solid var(--border); background: #080b10;
    font-family: var(--mono); flex-shrink: 0; display: flex; gap: 16px;
}
</style>

<div class="dbe-layout">
    <!-- LEFT: Object Explorer -->
    <div class="dbe-tree" id="dbeTree">
        <div class="dbe-tree-header">🗄️ Object Explorer</div>
        <div class="dbe-tree-search">
            <input type="text" id="treeSearch" placeholder="🔍 Filter tables..." oninput="filterTree(this.value)">
        </div>
        <?php foreach ($schema as $dbKey => $db): ?>
        <div class="dbe-db-node">
            <div class="dbe-db-header" onclick="toggleDb('<?= $dbKey ?>')">
                <span class="dbe-db-toggle" id="dbtoggle_<?= $dbKey ?>">▶</span>
                <span>🗃️</span>
                <span><?= htmlspecialchars($dbKey) ?></span>
                <span style="margin-left:auto;font-size:0.65rem;color:var(--text-muted);"><?= $db['size'] ?>MB</span>
            </div>
            <div class="dbe-db-tables" id="dbtables_<?= $dbKey ?>">
                <?php if (isset($db['error'])): ?>
                    <div style="padding:6px 14px;color:var(--red);font-size:0.72rem;"><?= htmlspecialchars($db['error']) ?></div>
                <?php else: ?>
                <div class="dbe-tables-label" onclick="toggleTablesGroup('<?= $dbKey ?>')">
                    <span style="font-size:0.6rem;">▶</span> 📋 Tables (<?= count($db['tables']) ?>)
                </div>
                <div id="tablesgroup_<?= $dbKey ?>">
                <?php foreach ($db['tables'] as $tbl => $info): ?>
                <div>
                    <div class="dbe-table-node" id="tnode_<?= $dbKey ?>_<?= $tbl ?>"
                         onclick="selectTable('<?= $dbKey ?>', '<?= addslashes($tbl) ?>')">
                        <span>📄</span>
                        <span><?= htmlspecialchars($tbl) ?></span>
                        <span class="dbe-table-count"><?= number_format($info['rows']) ?></span>
                    </div>
                </div>
                <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- RESIZE HANDLE -->
    <div class="dbe-resizer" id="dbeResizer"></div>

    <!-- RIGHT: Content -->
    <div class="dbe-content">
        <div class="dbe-content-header" id="contentHeader">
            <span style="color:var(--text-muted);font-size:0.82rem;font-family:var(--mono);">Select a table from the Object Explorer</span>
        </div>
        <div class="dbe-tab-bar" id="tabBar" style="display:none;">
            <div class="dbe-tab active" onclick="switchPane('columns', this)">📋 Columns</div>
            <div class="dbe-tab" onclick="switchPane('data', this)">📊 Data</div>
            <div class="dbe-tab" onclick="switchPane('info', this)">ℹ️ Info</div>
        </div>
        <div class="dbe-pane active" id="pane-welcome">
            <div class="dbe-welcome">
                <div class="dbe-welcome-icon">🗄️</div>
                <div style="font-size:0.9rem;">Select a table to explore</div>
                <div style="font-size:0.78rem;">Click any table in the Object Explorer on the left</div>
            </div>
        </div>
        <div class="dbe-pane" id="pane-columns"></div>
        <div class="dbe-pane" id="pane-data"></div>
        <div class="dbe-pane" id="pane-info"></div>
        <div class="dbe-status-bar" id="statusBar">
            <span id="statusDb">—</span>
            <span id="statusTable">—</span>
            <span id="statusRows">—</span>
        </div>
    </div>
</div>

<script>
const schema = <?= json_encode($schema) ?>;
let activeDb = null, activeTable = null;
let allRows = [];   // full dataset for client-side search

// ── Tree filter ──
function filterTree(q) {
    q = q.toLowerCase().trim();
    document.querySelectorAll('.dbe-table-node').forEach(node => {
        const name = node.querySelector('span:nth-child(2)')?.textContent.toLowerCase() || '';
        node.classList.toggle('hidden', q && !name.includes(q));
    });
    // Auto-expand all DBs when searching
    if (q) {
        Object.keys(schema).forEach(dbKey => {
            document.getElementById('dbtables_' + dbKey)?.classList.add('open');
            document.getElementById('dbtoggle_' + dbKey)?.classList.add('open');
        });
    }
}

function toggleDb(dbKey) {
    const tables = document.getElementById('dbtables_' + dbKey);
    const toggle = document.getElementById('dbtoggle_' + dbKey);
    const open = tables.classList.toggle('open');
    toggle.classList.toggle('open', open);
}

function toggleTablesGroup(dbKey) {
    const el = document.getElementById('tablesgroup_' + dbKey);
    el.style.display = el.style.display === 'none' ? '' : 'none';
}

function selectTable(dbKey, tbl) {
    if (activeDb && activeTable) {
        document.getElementById('tnode_' + activeDb + '_' + activeTable)?.classList.remove('active');
    }
    activeDb = dbKey; activeTable = tbl;
    document.getElementById('tnode_' + dbKey + '_' + tbl)?.classList.add('active');

    const db = schema[dbKey];
    const info = db.tables[tbl];

    document.getElementById('contentHeader').innerHTML = `
        <span style="color:var(--text-muted);font-size:0.78rem;font-family:var(--mono);">${escH(dbKey)}</span>
        <span style="color:var(--text-muted);">›</span>
        <span style="color:var(--text-muted);font-size:0.78rem;font-family:var(--mono);">Tables</span>
        <span style="color:var(--text-muted);">›</span>
        <span style="font-weight:700;color:var(--accent);font-family:var(--mono);">${escH(tbl)}</span>
        <span style="margin-left:8px;font-size:0.7rem;background:var(--accent-dim);color:var(--accent);padding:1px 8px;border-radius:8px;">${info.rows.toLocaleString()} rows</span>`;

    document.getElementById('tabBar').style.display = 'flex';

    // Columns pane
    let colHtml = `<table class="dbe-cols-table"><thead><tr>
        <th>#</th><th>Column</th><th>Type</th><th>PK</th><th>Not Null</th><th>Default</th>
    </tr></thead><tbody>`;
    info.cols.forEach(c => {
        colHtml += `<tr>
            <td style="color:var(--text-muted);">${c.cid}</td>
            <td class="col-name">${escH(c.name)}</td>
            <td class="col-type">${escH((c.type||'any').toLowerCase())}</td>
            <td class="col-pk">${c.pk ? '🔑 PK' : ''}</td>
            <td class="col-nn">${c.notnull ? '✓' : ''}</td>
            <td class="col-def">${c.dflt_value !== null ? escH(c.dflt_value) : '<span class="dbe-null">null</span>'}</td>
        </tr>`;
    });
    colHtml += '</tbody></table>';
    document.getElementById('pane-columns').innerHTML = colHtml;

    // Info pane
    document.getElementById('pane-info').innerHTML = `
        <div style="max-width:500px;">
            <div style="background:var(--bg-card);border:1px solid var(--border);border-radius:8px;padding:14px;">
                <div style="font-size:0.72rem;color:var(--text-muted);margin-bottom:10px;text-transform:uppercase;letter-spacing:0.05em;">Table Info</div>
                <div style="display:grid;grid-template-columns:140px 1fr;gap:6px;font-size:0.82rem;">
                    <span style="color:var(--text-muted);">Table name</span><span style="font-family:var(--mono);color:var(--accent);">${escH(tbl)}</span>
                    <span style="color:var(--text-muted);">Database</span><span style="font-family:var(--mono);">${escH(dbKey)}</span>
                    <span style="color:var(--text-muted);">Row count</span><span style="font-family:var(--mono);">${info.rows.toLocaleString()}</span>
                    <span style="color:var(--text-muted);">Columns</span><span style="font-family:var(--mono);">${info.cols.length}</span>
                    <span style="color:var(--text-muted);">File</span><span style="font-family:var(--mono);font-size:0.72rem;color:var(--text-muted);">${escH(db.path)}</span>
                    <span style="color:var(--text-muted);">DB size</span><span style="font-family:var(--mono);">${db.size} MB</span>
                </div>
            </div>
        </div>`;

    document.getElementById('statusDb').textContent = '🗃️ ' + dbKey;
    document.getElementById('statusTable').textContent = '📄 ' + tbl;
    document.getElementById('statusRows').textContent = info.rows.toLocaleString() + ' rows · ' + info.cols.length + ' cols';

    loadTableData(dbKey, tbl, 200);
    switchPane('columns', document.querySelector('.dbe-tab'));
    document.getElementById('pane-welcome').classList.remove('active');
}

// ── Load data with limit ──
async function loadTableData(dbKey, tbl, limit) {
    document.getElementById('pane-data').innerHTML = `
        <div class="dbe-data-toolbar">
            <input type="text" id="dataSearch" placeholder="🔍 Search all columns..." oninput="filterData(this.value)" disabled>
            <select id="rowLimit" onchange="reloadData()" disabled>
                <option value="100">100 rows</option>
                <option value="200" selected>200 rows</option>
                <option value="500">500 rows</option>
                <option value="1000">1000 rows</option>
                <option value="0">All rows</option>
            </select>
            <span class="dbe-row-count" id="dataRowCount">Loading...</span>
        </div>
        <div id="dataTableWrap" style="overflow:auto;flex:1;"><div style="padding:20px;color:var(--text-muted);font-family:var(--mono);">Loading...</div></div>`;

    try {
        const lim = limit || parseInt(document.getElementById('rowLimit')?.value || 200);
        const r = await fetch(`db_explorer_api.php?db=${encodeURIComponent(dbKey)}&table=${encodeURIComponent(tbl)}&limit=${lim}`);
        const d = await r.json();

        document.getElementById('dataSearch').disabled = false;
        document.getElementById('rowLimit').disabled = false;

        if (!d.ok) { document.getElementById('dataTableWrap').innerHTML = `<div style="color:var(--red);padding:14px;">${escH(d.error)}</div>`; return; }

        allRows = d.rows;
        renderDataTable(allRows, '');
    } catch(e) {
        document.getElementById('dataTableWrap').innerHTML = `<div style="color:var(--red);padding:14px;">Error: ${escH(e.message)}</div>`;
    }
}

function reloadData() {
    const lim = parseInt(document.getElementById('rowLimit').value);
    loadTableData(activeDb, activeTable, lim);
}

function filterData(q) {
    renderDataTable(allRows, q.toLowerCase().trim());
}

function renderDataTable(rows, q) {
    if (!rows.length) {
        document.getElementById('dataTableWrap').innerHTML = '<div style="padding:14px;color:var(--text-muted);">No rows found.</div>';
        document.getElementById('dataRowCount').textContent = '0 rows';
        return;
    }
    const cols = Object.keys(rows[0]);

    // Filter rows
    const filtered = q ? rows.filter(row =>
        cols.some(c => row[c] !== null && String(row[c]).toLowerCase().includes(q))
    ) : rows;

    document.getElementById('dataRowCount').textContent =
        q ? `${filtered.length} / ${rows.length} rows` : `${rows.length} rows`;

    let html = '<table class="dbe-data-table"><thead><tr>' +
        cols.map(c => `<th>${escH(c)}</th>`).join('') + '</tr></thead><tbody>';

    filtered.forEach(row => {
        html += '<tr>' + cols.map(c => {
            const v = row[c];
            if (v === null) return `<td><span class="dbe-null">NULL</span></td>`;
            let s = String(v);
            const display = s.length > 120 ? s.slice(0, 120) + '…' : s;
            // Highlight search term
            if (q && s.toLowerCase().includes(q)) {
                const re = new RegExp('(' + q.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'gi');
                return `<td title="${escH(s)}">${escH(display).replace(re, '<mark class="dbe-highlight">$1</mark>')}</td>`;
            }
            return `<td title="${escH(s)}">${escH(display)}</td>`;
        }).join('') + '</tr>';
    });
    html += '</tbody></table>';
    document.getElementById('dataTableWrap').innerHTML = html;
}

function switchPane(name, el) {
    document.querySelectorAll('.dbe-pane').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.dbe-tab').forEach(t => t.classList.remove('active'));
    document.getElementById('pane-' + name).classList.add('active');
    if (el) el.classList.add('active');
}

function escH(s) { const d = document.createElement('div'); d.textContent = String(s??''); return d.innerHTML; }

document.addEventListener('DOMContentLoaded', () => {
    const firstDb = Object.keys(schema)[0];
    if (firstDb) toggleDb(firstDb);

    // ── Resizable panel ──
    const resizer = document.getElementById('dbeResizer');
    const layout  = document.querySelector('.dbe-layout');
    let dragging = false, startX = 0, startW = 0;

    resizer.addEventListener('mousedown', e => {
        dragging = true;
        startX = e.clientX;
        startW = document.getElementById('dbeTree').offsetWidth;
        resizer.classList.add('dragging');
        document.body.style.cursor = 'col-resize';
        document.body.style.userSelect = 'none';
    });
    document.addEventListener('mousemove', e => {
        if (!dragging) return;
        const newW = Math.max(160, Math.min(600, startW + (e.clientX - startX)));
        layout.style.gridTemplateColumns = `${newW}px 4px 1fr`;
    });
    document.addEventListener('mouseup', () => {
        if (!dragging) return;
        dragging = false;
        resizer.classList.remove('dragging');
        document.body.style.cursor = '';
        document.body.style.userSelect = '';
    });
});
</script>

<?php require_once 'includes/footer.php'; ?>
