<?php
/**
 * KALI CONTACTS - Contact Management System
 * Categories, multiple detail types, favorites, map location, search
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

$page_title = '👥 Contacts';
require_once 'includes/header.php';
?>
<style>
/* ── Layout ── */
.ct-layout { display: grid; grid-template-columns: 220px 1fr; gap: 16px; height: calc(100vh - 90px); }
@media (max-width: 900px) { .ct-layout { grid-template-columns: 1fr; height: auto; } }

/* ── Sidebar ── */
.ct-sidebar {
    background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-lg);
    padding: 14px; display: flex; flex-direction: column; gap: 2px;
    overflow-y: auto; max-height: calc(100vh - 90px);
}
.ct-sidebar-title { font-size: 0.78rem; font-weight: 700; color: var(--accent); text-transform: uppercase; letter-spacing: 0.06em; margin-bottom: 8px; padding: 0 4px; }
.ct-cat-item {
    display: flex; align-items: center; justify-content: space-between; gap: 6px;
    padding: 7px 10px; border-radius: var(--radius-sm); cursor: pointer;
    font-size: 0.82rem; color: var(--text-secondary); transition: all var(--transition); margin-bottom: 1px;
}
.ct-cat-item:hover { background: rgba(255,255,255,0.04); color: var(--text-primary); }
.ct-cat-item.active { background: var(--accent-dim); color: var(--accent); font-weight: 600; }
.ct-cat-icon { font-size: 0.95rem; }
.ct-cat-count { font-size: 0.68rem; background: var(--bg-secondary); padding: 1px 6px; border-radius: 8px; color: var(--text-muted); font-weight: 600; flex-shrink: 0; }
.ct-cat-actions { display: flex; gap: 2px; opacity: 0; transition: opacity var(--transition); }
.ct-cat-item:hover .ct-cat-actions { opacity: 1; }
.ct-cat-action-btn { background: none; border: none; cursor: pointer; font-size: 0.68rem; color: var(--text-muted); padding: 2px 3px; border-radius: 3px; transition: color var(--transition); }
.ct-cat-action-btn:hover { color: var(--text-primary); }
.ct-cat-action-btn.delete:hover { color: var(--red); }
.ct-add-cat { display: flex; align-items: center; gap: 6px; padding: 7px 10px; font-size: 0.78rem; color: var(--text-muted); cursor: pointer; border-radius: var(--radius-sm); transition: all var(--transition); margin-top: 6px; border-top: 1px solid var(--border); padding-top: 10px; }
.ct-add-cat:hover { color: var(--accent); }

/* ── Main ── */
.ct-main { display: flex; flex-direction: column; gap: 12px; min-width: 0; overflow: hidden; }
.ct-toolbar { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
.ct-toolbar-left { display: flex; align-items: center; gap: 10px; flex: 1; }
.ct-toolbar-right { display: flex; align-items: center; gap: 8px; }
.ct-search { padding: 8px 14px; font-size: 0.85rem; flex: 1; max-width: 320px; background: var(--bg-input); border: 1px solid var(--border); color: var(--text-primary); border-radius: var(--radius-sm); outline: none; transition: border-color var(--transition); }
.ct-search:focus { border-color: var(--accent); }
.ct-count { font-size: 0.78rem; color: var(--text-muted); white-space: nowrap; }
.ct-view-btns { display: flex; gap: 2px; background: var(--bg-secondary); border-radius: var(--radius-sm); padding: 2px; }
.ct-view-btn { padding: 5px 12px; border-radius: var(--radius-sm); cursor: pointer; font-size: 0.78rem; color: var(--text-secondary); background: transparent; border: none; transition: all var(--transition); }
.ct-view-btn.active { background: var(--accent); color: var(--bg-primary); font-weight: 600; }

/* ── Content area: list + detail panel side by side ── */
.ct-content { display: flex; gap: 14px; flex: 1; min-height: 0; overflow: hidden; }
.ct-contacts-pane { flex: 1; overflow-y: auto; min-width: 0; }
.ct-detail-panel {
    width: 340px; flex-shrink: 0; background: var(--bg-card); border: 1px solid var(--border);
    border-radius: var(--radius-lg); overflow-y: auto; display: none; flex-direction: column;
}
.ct-detail-panel.open { display: flex; }

/* ── Cards ── */
.ct-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 10px; }
.ct-card {
    background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-lg);
    padding: 16px; cursor: pointer; transition: all var(--transition); position: relative;
}
.ct-card:hover { border-color: var(--accent); transform: translateY(-1px); box-shadow: 0 4px 20px rgba(0,0,0,0.3); }
.ct-card.selected { border-color: var(--accent); background: var(--accent-dim); }
.ct-card-top { display: flex; align-items: center; gap: 12px; margin-bottom: 10px; }
.ct-avatar { width: 46px; height: 46px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 1.1rem; font-weight: 700; color: #fff; flex-shrink: 0; overflow: hidden; }
.ct-avatar img { width: 100%; height: 100%; object-fit: cover; border-radius: 50%; }
.ct-card-info { flex: 1; min-width: 0; }
.ct-card-name { font-size: 0.92rem; font-weight: 600; color: var(--text-primary); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ct-card-sub { font-size: 0.72rem; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-top: 1px; }
.ct-card-fav { position: absolute; top: 10px; right: 10px; font-size: 0.9rem; cursor: pointer; opacity: 0.3; transition: opacity var(--transition); }
.ct-card-fav:hover, .ct-card-fav.active { opacity: 1; }
.ct-card-details { display: flex; flex-direction: column; gap: 3px; }
.ct-card-detail { display: flex; align-items: center; gap: 6px; font-size: 0.76rem; color: var(--text-secondary); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ct-card-detail-icon { font-size: 0.72rem; width: 14px; text-align: center; flex-shrink: 0; }
.ct-card-cat { display: inline-block; font-size: 0.63rem; padding: 2px 7px; border-radius: 8px; font-weight: 600; margin-top: 8px; }
.ct-card-map-thumb { margin-top: 8px; border-radius: 6px; overflow: hidden; height: 70px; background: var(--bg-secondary); display: flex; align-items: center; justify-content: center; cursor: pointer; border: 1px solid var(--border); transition: border-color var(--transition); font-size: 0.72rem; color: var(--text-muted); gap: 4px; }
.ct-card-map-thumb:hover { border-color: var(--accent); color: var(--accent); }

/* ── List View ── */
.ct-list { display: flex; flex-direction: column; gap: 2px; }
.ct-list-item { display: grid; grid-template-columns: 40px 1fr 160px 120px 30px; align-items: center; gap: 10px; padding: 9px 14px; background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-sm); cursor: pointer; transition: all var(--transition); font-size: 0.84rem; }
.ct-list-item:hover { border-color: var(--accent); }
.ct-list-item.selected { border-color: var(--accent); background: var(--accent-dim); }
.ct-list-name { font-weight: 600; color: var(--text-primary); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ct-list-detail { color: var(--text-secondary); font-size: 0.78rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

/* ── Detail Panel ── */
.ct-dp-header { padding: 16px; border-bottom: 1px solid var(--border); display: flex; align-items: center; gap: 12px; }
.ct-dp-avatar { width: 56px; height: 56px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 1.3rem; font-weight: 700; color: #fff; flex-shrink: 0; overflow: hidden; position: relative; }
.ct-dp-avatar img { width: 100%; height: 100%; object-fit: cover; border-radius: 50%; }
.ct-dp-name { font-size: 1rem; font-weight: 700; color: var(--text-primary); }
.ct-dp-sub { font-size: 0.75rem; color: var(--text-muted); margin-top: 2px; }
.ct-dp-close { margin-left: auto; background: none; border: none; cursor: pointer; color: var(--text-muted); font-size: 1.1rem; padding: 4px; border-radius: 4px; }
.ct-dp-close:hover { color: var(--text-primary); background: rgba(255,255,255,0.06); }
.ct-dp-body { padding: 14px; flex: 1; overflow-y: auto; }
.ct-dp-section { margin-bottom: 16px; }
.ct-dp-section-title { font-size: 0.68rem; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.06em; margin-bottom: 8px; }
.ct-dp-row { display: flex; align-items: flex-start; gap: 10px; padding: 6px 0; border-bottom: 1px solid rgba(255,255,255,0.04); font-size: 0.82rem; }
.ct-dp-row:last-child { border-bottom: none; }
.ct-dp-row-icon { font-size: 0.85rem; width: 20px; text-align: center; flex-shrink: 0; margin-top: 1px; }
.ct-dp-row-val { color: var(--text-primary); flex: 1; word-break: break-word; }
.ct-dp-row-val a { color: var(--accent); text-decoration: none; }
.ct-dp-row-val a:hover { text-decoration: underline; }
.ct-dp-row-label { font-size: 0.68rem; color: var(--text-muted); }
.ct-dp-map { border-radius: 8px; overflow: hidden; border: 1px solid var(--border); margin-top: 8px; }
.ct-dp-map iframe { width: 100%; height: 180px; border: none; display: block; }
.ct-dp-map-link { display: flex; align-items: center; gap: 6px; padding: 7px 10px; font-size: 0.78rem; color: var(--accent); text-decoration: none; border-top: 1px solid var(--border); transition: background var(--transition); }
.ct-dp-map-link:hover { background: var(--accent-dim); }
.ct-dp-actions { padding: 12px 14px; border-top: 1px solid var(--border); display: flex; gap: 8px; }
.ct-dp-actions .btn { flex: 1; font-size: 0.78rem; }

/* ── Empty ── */
.ct-empty { text-align: center; padding: 60px 20px; color: var(--text-muted); }
.ct-empty-icon { font-size: 3rem; margin-bottom: 12px; }

/* ── Modal Overlay ── */
.ct-modal-overlay {
    display: none; position: fixed; inset: 0; z-index: 1000;
    background: rgba(0,0,0,0.7); backdrop-filter: blur(4px);
    align-items: center; justify-content: center; padding: 20px;
}
.ct-modal-overlay.show { display: flex; }
.ct-modal-box {
    background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-lg);
    width: 600px; max-width: 100%; max-height: 90vh; overflow-y: auto;
    padding: 24px; position: relative;
}
.ct-modal-box h3 { margin: 0 0 18px; font-size: 1.05rem; color: var(--text-primary); }
.ct-modal-row { margin-bottom: 12px; }
.ct-modal-row label { display: block; font-size: 0.75rem; color: var(--text-muted); margin-bottom: 4px; font-weight: 600; }
.ct-modal-row input, .ct-modal-row select, .ct-modal-row textarea {
    width: 100%; padding: 8px 10px; font-size: 0.85rem;
    background: var(--bg-input); border: 1px solid var(--border); color: var(--text-primary);
    border-radius: var(--radius-sm); outline: none; box-sizing: border-box;
    transition: border-color var(--transition);
}
.ct-modal-row input:focus, .ct-modal-row select:focus, .ct-modal-row textarea:focus { border-color: var(--accent); }
.ct-modal-row textarea { resize: vertical; min-height: 70px; }
.ct-modal-actions { display: flex; gap: 8px; justify-content: flex-end; margin-top: 18px; padding-top: 14px; border-top: 1px solid var(--border); }
.ct-detail-row { display: flex; gap: 6px; align-items: center; margin-bottom: 5px; background: var(--bg-secondary); border-radius: var(--radius-sm); padding: 5px 8px; }
.ct-detail-row select { width: 130px; flex-shrink: 0; padding: 5px 6px; font-size: 0.8rem; background: var(--bg-input); border: 1px solid var(--border); color: var(--text-primary); border-radius: var(--radius-sm); }
.ct-detail-row input { padding: 5px 8px; font-size: 0.8rem; background: var(--bg-input); border: 1px solid var(--border); color: var(--text-primary); border-radius: var(--radius-sm); }
.ct-detail-row .detail-value { flex: 1; }
.ct-detail-row .detail-label { width: 80px; flex-shrink: 0; font-size: 0.75rem; }
.color-pick { width: 22px; height: 22px; border-radius: 50%; cursor: pointer; border: 2px solid transparent; transition: transform 0.15s; display: inline-block; }
.color-pick:hover { transform: scale(1.15); }
.color-pick.selected { border-color: #fff; transform: scale(1.1); }
</style>

<!-- LAYOUT -->
<div class="ct-layout">
    <!-- SIDEBAR -->
    <div class="ct-sidebar">
        <div class="ct-sidebar-title">Categories</div>
        <div class="ct-cat-item active" data-cat="all" onclick="selectCategory('all', this)">
            <span><span class="ct-cat-icon">👥</span> All Contacts</span>
            <span class="ct-cat-count" id="catCountAll">0</span>
        </div>
        <div class="ct-cat-item" data-cat="fav" onclick="selectCategory('fav', this)">
            <span><span class="ct-cat-icon">⭐</span> Favorites</span>
            <span class="ct-cat-count" id="catCountFav">—</span>
        </div>
        <div id="catDynamic"></div>
        <div class="ct-add-cat" onclick="addCategory()">＋ Add Category</div>
    </div>

    <!-- MAIN -->
    <div class="ct-main">
        <div class="ct-toolbar">
            <div class="ct-toolbar-left">
                <input type="text" class="ct-search" id="searchInput" placeholder="🔍 Search contacts..." oninput="debounceSearch()">
                <span class="ct-count" id="contactCount"></span>
            </div>
            <div class="ct-toolbar-right">
                <div class="ct-view-btns">
                    <button class="ct-view-btn active" id="btnGrid" onclick="setView('grid')">▦ Cards</button>
                    <button class="ct-view-btn" id="btnList" onclick="setView('list')">☰ List</button>
                </div>
                <button class="btn btn-sm" onclick="openContactModal()">＋ New Contact</button>
            </div>
        </div>

        <div class="ct-content">
            <div class="ct-contacts-pane" id="contactsPane"></div>
            <!-- DETAIL PANEL -->
            <div class="ct-detail-panel" id="detailPanel">
                <div class="ct-dp-header" id="dpHeader"></div>
                <div class="ct-dp-body" id="dpBody"></div>
                <div class="ct-dp-actions">
                    <button class="btn btn-outline btn-sm" onclick="editFromPanel()">✏️ Edit</button>
                    <button class="btn btn-sm" style="background:var(--red);flex:0.5;" onclick="deleteFromPanel()">🗑</button>
                    <button class="btn btn-outline btn-sm" onclick="closeDetailPanel()">✕ Close</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Hidden photo upload input -->
<input type="file" id="photoFileInput" accept="image/*" style="display:none;">

<!-- CONTACT MODAL -->
<div class="ct-modal-overlay" id="contactModal">
    <div class="ct-modal-box">
        <h3 id="cModalTitle">👤 New Contact</h3>
        <input type="hidden" id="cEditId" value="">

        <!-- Photo picker at top -->
        <div style="display:flex;align-items:center;gap:16px;margin-bottom:16px;padding-bottom:16px;border-bottom:1px solid var(--border);">
            <div id="cAvatarPreview" onclick="document.getElementById('cPhotoInput').click()" style="width:72px;height:72px;border-radius:50%;background:#6366f1;display:flex;align-items:center;justify-content:center;font-size:1.6rem;font-weight:700;color:#fff;cursor:pointer;overflow:hidden;flex-shrink:0;border:2px dashed rgba(255,255,255,0.2);transition:border-color 0.2s;position:relative;" title="Click to add photo">
                <span id="cAvatarInitials">?</span>
            </div>
            <div>
                <div style="font-size:0.82rem;color:var(--text-primary);font-weight:600;">Profile Photo</div>
                <div style="font-size:0.72rem;color:var(--text-muted);margin-top:2px;">Click avatar to upload · JPG, PNG, WebP · max 5MB</div>
                <div style="display:flex;gap:6px;margin-top:6px;">
                    <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('cPhotoInput').click()" style="font-size:0.72rem;padding:3px 10px;">📷 Choose Photo</button>
                    <button type="button" id="cRemovePhotoBtn" class="btn btn-sm" onclick="removeModalPhoto()" style="font-size:0.72rem;padding:3px 10px;background:var(--red);display:none;">✕ Remove</button>
                </div>
            </div>
            <input type="file" id="cPhotoInput" accept="image/*" style="display:none;">
        </div>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:0 14px;">
            <div class="ct-modal-row">
                <label>Name *</label>
                <input type="text" id="cName" placeholder="Full name">
            </div>
            <div class="ct-modal-row">
                <label>Nickname</label>
                <input type="text" id="cNickname" placeholder="Optional">
            </div>
            <div class="ct-modal-row">
                <label>Company</label>
                <input type="text" id="cCompany" placeholder="Optional">
            </div>
            <div class="ct-modal-row">
                <label>Job Title</label>
                <input type="text" id="cJobTitle" placeholder="Optional">
            </div>
            <div class="ct-modal-row">
                <label>Birthday</label>
                <input type="date" id="cBirthday">
            </div>
            <div class="ct-modal-row">
                <label>Category</label>
                <select id="cCategory"><option value="">— None —</option></select>
            </div>
        </div>

        <div class="ct-modal-row">
            <label>📍 Location / Address</label>
            <input type="text" id="cLocation" placeholder="e.g. Toronto, ON or full address">
            <div id="cLocationPreview" style="margin-top:5px;display:none;">
                <a id="cLocationLink" href="#" target="_blank" style="font-size:0.78rem;color:var(--accent);">🗺️ View on Google Maps</a>
            </div>
        </div>

        <div class="ct-modal-row">
            <label>Avatar Color</label>
            <div style="display:flex;gap:6px;margin-top:4px;flex-wrap:wrap;" id="cColorPicks">
                <?php foreach(['#6366f1','#10b981','#3b82f6','#f59e0b','#ef4444','#8b5cf6','#ec4899','#06b6d4','#84cc16'] as $c): ?>
                <span class="color-pick" data-color="<?= $c ?>" style="background:<?= $c ?>;" onclick="pickContactColor(this)"></span>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="ct-modal-row">
            <label>Contact Details</label>
            <div id="detailRows"></div>
            <button class="btn btn-outline btn-sm" type="button" onclick="addDetailRow()" style="margin-top:6px;">＋ Add Detail</button>
        </div>

        <div class="ct-modal-row">
            <label>Notes</label>
            <textarea id="cNotes" placeholder="Any notes about this contact..."></textarea>
        </div>

        <div class="ct-modal-actions">
            <button class="btn btn-outline btn-sm" onclick="closeContactModal()">Cancel</button>
            <button class="btn btn-sm" id="cDeleteBtn" style="display:none;background:var(--red);" onclick="deleteContact()">Delete</button>
            <button class="btn btn-sm" onclick="saveContact()">Save</button>
        </div>
    </div>
</div>

<script>
let currentCat = 'all';
let currentView = 'grid';
let contacts = [];
let categories = [];
let selectedColor = '#6366f1';
let searchTimer = null;
let selectedContactId = null;
let pendingPhotoFile = null;  // photo staged for upload on save

const DETAIL_TYPES = [
    {value:'email',    label:'📧 Email'},
    {value:'phone',    label:'📱 Phone'},
    {value:'address',  label:'📍 Address'},
    {value:'telegram', label:'✈️ Telegram'},
    {value:'whatsapp', label:'💬 WhatsApp'},
    {value:'discord',  label:'🎮 Discord'},
    {value:'signal',   label:'🔒 Signal'},
    {value:'website',  label:'🌐 Website'},
    {value:'twitter',  label:'🐦 Twitter/X'},
    {value:'github',   label:'🐙 GitHub'},
    {value:'linkedin', label:'💼 LinkedIn'},
    {value:'other',    label:'📝 Other'},
];

document.addEventListener('DOMContentLoaded', () => {
    loadCategories();
    loadContacts();
    // Update map preview as user types location
    document.getElementById('cLocation').addEventListener('input', updateLocationPreview);
});

// ── Data ──
async function loadCategories() {
    try {
        const r = await fetch('contacts_api.php?action=categories');
        const d = await r.json();
        if (d.ok) {
            categories = d.categories || [];
            document.getElementById('catCountAll').textContent = d.total || 0;
            renderCategorySidebar();
            populateCategorySelect();
        }
    } catch(e) { console.error(e); }
}

async function loadContacts() {
    const params = new URLSearchParams({action: 'list'});
    if (currentCat === 'fav') params.set('favorites', '1');
    else if (currentCat !== 'all') params.set('category', currentCat);
    const search = document.getElementById('searchInput').value.trim();
    if (search) params.set('search', search);
    try {
        const r = await fetch('contacts_api.php?' + params.toString());
        const d = await r.json();
        if (d.ok) { contacts = d.contacts || []; renderContacts(); }
    } catch(e) { console.error(e); }
}

function debounceSearch() {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => loadContacts(), 300);
}

// ── Sidebar ──
function renderCategorySidebar() {
    const container = document.getElementById('catDynamic');
    container.innerHTML = categories.map(cat => {
        const isActive = currentCat == cat.id ? ' active' : '';
        return `<div class="ct-cat-item${isActive}" data-cat="${cat.id}" onclick="selectCategory('${cat.id}', this)">
            <span><span class="ct-cat-icon">${cat.icon}</span> ${escHtml(cat.name)}</span>
            <span style="display:flex;align-items:center;gap:4px;">
                <span class="ct-cat-count">${cat.contact_count}</span>
                <span class="ct-cat-actions">
                    <button class="ct-cat-action-btn" onclick="event.stopPropagation();editCategory(${cat.id},'${escAttr(cat.name)}','${cat.color}','${escAttr(cat.icon)}')" title="Edit">✏️</button>
                    <button class="ct-cat-action-btn delete" onclick="event.stopPropagation();deleteCategory(${cat.id},'${escAttr(cat.name)}')" title="Delete">🗑️</button>
                </span>
            </span>
        </div>`;
    }).join('');
}

function selectCategory(cat, el) {
    currentCat = cat;
    document.querySelectorAll('.ct-cat-item').forEach(c => c.classList.remove('active'));
    if (el) el.classList.add('active');
    closeDetailPanel();
    loadContacts();
}

// ── Render ──
function renderContacts() {
    const pane = document.getElementById('contactsPane');
    document.getElementById('contactCount').textContent = `${contacts.length} contact${contacts.length !== 1 ? 's' : ''}`;
    if (!contacts.length) {
        pane.innerHTML = `<div class="ct-empty"><div class="ct-empty-icon">👥</div><div>No contacts found</div></div>`;
        return;
    }
    if (currentView === 'grid') {
        pane.innerHTML = '<div class="ct-grid">' + contacts.map(c => renderCard(c)).join('') + '</div>';
    } else {
        pane.innerHTML = '<div class="ct-list">' + contacts.map(c => renderListItem(c)).join('') + '</div>';
    }
}

function renderCard(c) {
    const initials = getInitials(c.name);
    const favClass = c.favorite == 1 ? ' active' : '';
    const selClass = c.id === selectedContactId ? ' selected' : '';
    const sub = [c.job_title, c.company].filter(Boolean).join(' · ');
    const catBadge = c.category_name
        ? `<span class="ct-card-cat" style="background:${c.category_color}22;color:${c.category_color};">${c.category_icon||''} ${escHtml(c.category_name)}</span>` : '';

    let detailsHtml = (c.details||[]).slice(0,3).map(d =>
        `<div class="ct-card-detail"><span class="ct-card-detail-icon">${detailIcon(d.detail_type)}</span>${escHtml(d.value)}</div>`
    ).join('');

    // Map thumbnail if address exists
    const addr = getAddress(c);
    const mapThumb = addr ? `<div class="ct-card-map-thumb" onclick="event.stopPropagation();openMap('${escAttr(addr)}')">📍 ${escHtml(addr.length > 40 ? addr.slice(0,40)+'…' : addr)}</div>` : '';

    const avatarInner = c.photo
        ? `<img src="contact_photos/${escHtml(c.photo)}?v=${Date.now()}" alt="">`
        : initials;

    return `<div class="ct-card${selClass}" onclick="openDetailPanel(${c.id})">
        <span class="ct-card-fav${favClass}" onclick="event.stopPropagation();toggleFav(${c.id})">${c.favorite==1?'⭐':'☆'}</span>
        <div class="ct-card-top">
            <div class="ct-avatar" style="background:${c.photo?'transparent':c.avatar_color||'#6366f1'}">${avatarInner}</div>
            <div class="ct-card-info">
                <div class="ct-card-name">${escHtml(c.name)}</div>
                ${sub ? `<div class="ct-card-sub">${escHtml(sub)}</div>` : ''}
            </div>
        </div>
        <div class="ct-card-details">${detailsHtml}</div>
        ${catBadge}
        ${mapThumb}
    </div>`;
}

function renderListItem(c) {
    const initials = getInitials(c.name);
    const primary = getPrimaryDetail(c.details);
    const selClass = c.id === selectedContactId ? ' selected' : '';
    const catBadge = c.category_name
        ? `<span style="font-size:0.7rem;color:${c.category_color}">${c.category_icon||''} ${escHtml(c.category_name)}</span>`
        : '<span style="color:var(--text-muted);font-size:0.7rem;">—</span>';
    const avatarInner = c.photo ? `<img src="contact_photos/${escHtml(c.photo)}" alt="">` : initials;
    return `<div class="ct-list-item${selClass}" onclick="openDetailPanel(${c.id})">
        <div class="ct-avatar" style="background:${c.photo?'transparent':c.avatar_color||'#6366f1'};width:36px;height:36px;font-size:0.82rem;">${avatarInner}</div>
        <div><span class="ct-list-name">${escHtml(c.name)}</span>${c.company?` <span style="color:var(--text-muted);font-size:0.75rem;">· ${escHtml(c.company)}</span>`:''}${c.location?` <span style="color:var(--text-muted);font-size:0.72rem;">📍 ${escHtml(c.location)}</span>`:''}</div>
        <div class="ct-list-detail">${primary ? detailIcon(primary.detail_type)+' '+escHtml(primary.value) : '—'}</div>
        ${catBadge}
        <span style="cursor:pointer;opacity:0.4;font-size:0.85rem;" onclick="event.stopPropagation();toggleFav(${c.id})">${c.favorite==1?'⭐':'☆'}</span>
    </div>`;
}

function setView(v) {
    currentView = v;
    document.getElementById('btnGrid').classList.toggle('active', v==='grid');
    document.getElementById('btnList').classList.toggle('active', v==='list');
    renderContacts();
}

// ── Detail Panel ──
async function openDetailPanel(id) {
    selectedContactId = id;
    renderContacts(); // re-render to show selected state
    try {
        const r = await fetch(`contacts_api.php?action=get&id=${id}`);
        const d = await r.json();
        if (!d.ok) return;
        const c = d.contact;
        const initials = getInitials(c.name);
        const sub = [c.job_title, c.company].filter(Boolean).join(' · ');

        // Header
        const avatarHtml = c.photo
            ? `<img src="contact_photos/${escHtml(c.photo)}?v=${Date.now()}" alt="">`
            : initials;
        document.getElementById('dpHeader').innerHTML = `
            <div class="ct-dp-avatar" style="background:${c.photo?'transparent':c.avatar_color||'#6366f1'};cursor:pointer;" onclick="triggerPhotoUpload(${c.id})" title="Click to change photo">
                ${avatarHtml}
                <div style="position:absolute;bottom:0;right:0;background:var(--accent);border-radius:50%;width:18px;height:18px;display:flex;align-items:center;justify-content:center;font-size:0.6rem;">📷</div>
            </div>
            <div style="flex:1;min-width:0;">
                <div class="ct-dp-name">${escHtml(c.name)}${c.favorite==1?' ⭐':''}</div>
                ${sub ? `<div class="ct-dp-sub">${escHtml(sub)}</div>` : ''}
                ${c.category_name ? `<div style="margin-top:4px;"><span style="font-size:0.68rem;padding:2px 7px;border-radius:8px;background:${c.category_color}22;color:${c.category_color};font-weight:600;">${c.category_icon||''} ${escHtml(c.category_name)}</span></div>` : ''}
            </div>
            <button class="ct-dp-close" onclick="closeDetailPanel()">✕</button>`;

        // Body
        let body = '';

        // Contact details
        if (c.details && c.details.length) {
            body += `<div class="ct-dp-section"><div class="ct-dp-section-title">Contact</div>`;
            c.details.forEach(det => {
                const icon = detailIcon(det.detail_type);
                let val = escHtml(det.value);
                if (det.detail_type === 'email') val = `<a href="mailto:${escHtml(det.value)}">${escHtml(det.value)}</a>`;
                else if (det.detail_type === 'phone') val = `<a href="tel:${escHtml(det.value)}">${escHtml(det.value)}</a>`;
                else if (det.detail_type === 'website') val = `<a href="${escHtml(det.value)}" target="_blank">${escHtml(det.value)}</a>`;
                else if (det.detail_type === 'address') val = `<a href="https://maps.google.com/?q=${encodeURIComponent(det.value)}" target="_blank">${escHtml(det.value)}</a>`;
                const label = det.label ? `<div class="ct-dp-row-label">${escHtml(det.label)}</div>` : '';
                body += `<div class="ct-dp-row"><span class="ct-dp-row-icon">${icon}</span><div class="ct-dp-row-val">${val}${label}</div></div>`;
            });
            body += `</div>`;
        }

        // Location / Map
        const addr = c.location || getAddress(c);
        if (addr) {
            const mapSrc = `https://maps.google.com/maps?q=${encodeURIComponent(addr)}&output=embed&z=14`;
            body += `<div class="ct-dp-section">
                <div class="ct-dp-section-title">📍 Location</div>
                <div style="font-size:0.82rem;color:var(--text-secondary);margin-bottom:8px;">${escHtml(addr)}</div>
                <div class="ct-dp-map">
                    <iframe src="${mapSrc}" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
                    <a class="ct-dp-map-link" href="https://maps.google.com/?q=${encodeURIComponent(addr)}" target="_blank">🗺️ Open in Google Maps ↗</a>
                </div>
            </div>`;
        }

        // Info
        const infoRows = [];
        if (c.nickname) infoRows.push(['🏷️', 'Nickname', c.nickname]);
        if (c.birthday) infoRows.push(['🎂', 'Birthday', formatBirthday(c.birthday)]);
        if (c.notes) infoRows.push(['📝', 'Notes', c.notes]);
        if (infoRows.length) {
            body += `<div class="ct-dp-section"><div class="ct-dp-section-title">Info</div>`;
            infoRows.forEach(([icon, lbl, val]) => {
                body += `<div class="ct-dp-row"><span class="ct-dp-row-icon">${icon}</span><div class="ct-dp-row-val"><div class="ct-dp-row-label">${lbl}</div>${escHtml(val)}</div></div>`;
            });
            body += `</div>`;
        }

        document.getElementById('dpBody').innerHTML = body;
        document.getElementById('detailPanel').classList.add('open');
        document.getElementById('detailPanel').dataset.contactId = id;
    } catch(e) { console.error(e); }
}

function closeDetailPanel() {
    selectedContactId = null;
    document.getElementById('detailPanel').classList.remove('open');
    renderContacts();
}

function editFromPanel() {
    const id = document.getElementById('detailPanel').dataset.contactId;
    if (id) openEditContact(parseInt(id));
}

async function deleteFromPanel() {
    const id = document.getElementById('detailPanel').dataset.contactId;
    if (!id) return;
    document.getElementById('cEditId').value = id;
    deleteContact();
}

// ── Map helpers ──
function getAddress(c) {
    if (c.location) return c.location;
    const addrDetail = (c.details||[]).find(d => d.detail_type === 'address');
    return addrDetail ? addrDetail.value : null;
}

function openMap(addr) {
    window.open('https://maps.google.com/?q=' + encodeURIComponent(addr), '_blank');
}

function updateLocationPreview() {
    const val = document.getElementById('cLocation').value.trim();
    const preview = document.getElementById('cLocationPreview');
    const link = document.getElementById('cLocationLink');
    if (val) {
        preview.style.display = 'block';
        link.href = 'https://maps.google.com/?q=' + encodeURIComponent(val);
    } else {
        preview.style.display = 'none';
    }
}

// ── Favorite ──
async function toggleFav(id) {
    const fd = new FormData(); fd.append('id', id);
    const r = await fetch('contacts_api.php?action=toggle_favorite', {method:'POST', body:fd});
    const d = await r.json();
    if (d.ok) { loadContacts(); loadCategories(); }
}

// ── Modal Photo Helpers ──
function resetAvatarPreview(imgSrc, color, text) {
    const el = document.getElementById('cAvatarPreview');
    el.style.background = color || '#6366f1';
    if (imgSrc) {
        el.innerHTML = `<img src="${imgSrc}" style="width:100%;height:100%;object-fit:cover;border-radius:50%;">`;
    } else {
        el.innerHTML = `<span id="cAvatarInitials">${text || '?'}</span>`;
    }
}

function setAvatarPreviewPhoto(src) {
    const el = document.getElementById('cAvatarPreview');
    el.style.background = 'transparent';
    el.innerHTML = `<img src="${src}" style="width:100%;height:100%;object-fit:cover;border-radius:50%;">`;
    el.style.borderColor = 'var(--accent)';
}

function removeModalPhoto() {
    pendingPhotoFile = null;
    const name = document.getElementById('cName').value.trim();
    resetAvatarPreview(null, selectedColor, name ? getInitials(name) : '?');
    document.getElementById('cRemovePhotoBtn').style.display = 'none';
    document.getElementById('cPhotoInput').value = '';
    // If editing existing contact, also delete from server
    const id = document.getElementById('cEditId').value;
    if (id) {
        const fd = new FormData(); fd.append('id', id);
        fetch('contacts_api.php?action=delete_photo', {method:'POST', body:fd});
    }
}

// Live initials update as name is typed
document.addEventListener('DOMContentLoaded', () => {
    document.getElementById('cName').addEventListener('input', function() {
        const initEl = document.getElementById('cAvatarInitials');
        if (initEl) initEl.textContent = this.value.trim() ? getInitials(this.value.trim()) : '?';
    });

    // Photo file picker in modal
    document.getElementById('cPhotoInput').addEventListener('change', function() {
        if (!this.files[0]) return;
        pendingPhotoFile = this.files[0];
        const url = URL.createObjectURL(pendingPhotoFile);
        setAvatarPreviewPhoto(url);
        document.getElementById('cRemovePhotoBtn').style.display = '';
    });
});

// ── Contact Modal ──
function openContactModal(data) {
    document.getElementById('cEditId').value = '';
    document.getElementById('cName').value = '';
    document.getElementById('cNickname').value = '';
    document.getElementById('cCompany').value = '';
    document.getElementById('cJobTitle').value = '';
    document.getElementById('cBirthday').value = '';
    document.getElementById('cLocation').value = '';
    document.getElementById('cCategory').value = '';
    document.getElementById('cNotes').value = '';
    document.getElementById('cDeleteBtn').style.display = 'none';
    document.getElementById('cModalTitle').textContent = '👤 New Contact';
    document.getElementById('cLocationPreview').style.display = 'none';
    selectedColor = '#6366f1';
    highlightColor();
    document.getElementById('detailRows').innerHTML = '';
    addDetailRow();
    // Reset photo
    pendingPhotoFile = null;
    document.getElementById('cRemovePhotoBtn').style.display = 'none';
    resetAvatarPreview(null, '#6366f1', '?');

    if (data) {
        document.getElementById('cEditId').value = data.id;
        document.getElementById('cName').value = data.name || '';
        document.getElementById('cNickname').value = data.nickname || '';
        document.getElementById('cCompany').value = data.company || '';
        document.getElementById('cJobTitle').value = data.job_title || '';
        document.getElementById('cBirthday').value = data.birthday || '';
        document.getElementById('cLocation').value = data.location || '';
        document.getElementById('cCategory').value = data.category_id || '';
        document.getElementById('cNotes').value = data.notes || '';
        document.getElementById('cDeleteBtn').style.display = '';
        document.getElementById('cModalTitle').textContent = '✏️ Edit Contact';
        selectedColor = data.avatar_color || '#6366f1';
        highlightColor();
        updateLocationPreview();
        // Show existing photo or initials
        pendingPhotoFile = null;
        if (data.photo) {
            setAvatarPreviewPhoto(`contact_photos/${data.photo}?v=${Date.now()}`);
        } else {
            resetAvatarPreview(null, data.avatar_color || '#6366f1', getInitials(data.name));
        }
        document.getElementById('cRemovePhotoBtn').style.display = data.photo ? '' : 'none';
        document.getElementById('detailRows').innerHTML = '';
        if (data.details && data.details.length) {
            data.details.forEach(d => addDetailRow(d.detail_type, d.label, d.value, d.is_primary));
        } else { addDetailRow(); }
    }
    document.getElementById('contactModal').classList.add('show');
}

function closeContactModal() { document.getElementById('contactModal').classList.remove('show'); }

async function openEditContact(id) {
    const r = await fetch(`contacts_api.php?action=get&id=${id}`);
    const d = await r.json();
    if (d.ok) {
        const c = d.contact;
        // Auto-migrate legacy notes (Phone: x | Address: y | notes text)
        if (c.notes && (!c.details || !c.details.length)) {
            const migrated = migrateLegacyNotes(c);
            c.details = migrated.details;
            c.notes   = migrated.notes;
        }
        openContactModal(c);
    }
}

// Parse old "Phone: x | Address: y | free text" format into detail rows
function migrateLegacyNotes(c) {
    const raw = c.notes || '';
    const typeMap = {
        'phone': 'phone', 'tel': 'phone', 'mobile': 'phone', 'cell': 'phone',
        'email': 'email',
        'address': 'address', 'addr': 'address',
        'website': 'website', 'web': 'website', 'url': 'website',
        'telegram': 'telegram', 'whatsapp': 'whatsapp',
        'twitter': 'twitter', 'github': 'github', 'linkedin': 'linkedin',
    };
    const details = [];
    const leftover = [];
    const parts = raw.split('|').map(p => p.trim()).filter(Boolean);
    parts.forEach(part => {
        const m = part.match(/^([^:]+):\s*(.+)$/);
        if (m) {
            const key = m[1].trim().toLowerCase();
            const val = m[2].trim();
            const detType = typeMap[key] || null;
            if (detType) {
                details.push({detail_type: detType, label: '', value: val, is_primary: details.length === 0 ? 1 : 0});
                return;
            }
        }
        leftover.push(part);
    });
    return { details, notes: leftover.join(' | ') };
}

// ── Detail Rows ──
function addDetailRow(type, label, value, isPrimary) {
    const container = document.getElementById('detailRows');
    const row = document.createElement('div');
    row.className = 'ct-detail-row';
    row.innerHTML = `
        <select class="detail-type">${DETAIL_TYPES.map(t=>`<option value="${t.value}"${t.value===(type||'email')?'selected':''}>${t.label}</option>`).join('')}</select>
        <input type="text" class="detail-value" placeholder="Value" value="${escHtml(value||'')}">
        <input type="text" class="detail-label" placeholder="Label (opt)" value="${escHtml(label||'')}">
        <label title="Set as primary" style="cursor:pointer;font-size:0.8rem;color:var(--gold);flex-shrink:0;">
            <input type="radio" name="primaryDetail" class="detail-primary" ${isPrimary==1?'checked':''} style="display:none;">
            <span class="primary-star">${isPrimary==1?'★':'☆'}</span>
        </label>
        <button type="button" onclick="this.parentElement.remove()" style="background:none;border:none;cursor:pointer;color:var(--red);font-size:1rem;padding:0 2px;flex-shrink:0;">✕</button>`;

    // Toggle star on click
    const radio = row.querySelector('.detail-primary');
    const star  = row.querySelector('.primary-star');
    row.querySelector('label').addEventListener('click', () => {
        radio.checked = true;
        document.querySelectorAll('#detailRows .primary-star').forEach(s => s.textContent = '☆');
        star.textContent = '★';
    });

    container.appendChild(row);
}

function collectDetails() {
    return [...document.querySelectorAll('#detailRows .ct-detail-row')].map(row => ({
        type:  row.querySelector('.detail-type')?.value || 'other',
        label: row.querySelector('.detail-label')?.value || '',
        value: row.querySelector('.detail-value')?.value?.trim() || '',
        is_primary: row.querySelector('.detail-primary')?.checked ? 1 : 0,
    })).filter(d => d.value);
}

// ── Save / Delete ──
async function saveContact() {
    const name = document.getElementById('cName').value.trim();
    if (!name) { Swal.fire('Error', 'Name is required', 'error'); return; }
    const editId = document.getElementById('cEditId').value;
    const fd = new FormData();
    if (editId) fd.append('id', editId);
    fd.append('name', name);
    fd.append('nickname', document.getElementById('cNickname').value);
    fd.append('company', document.getElementById('cCompany').value);
    fd.append('job_title', document.getElementById('cJobTitle').value);
    fd.append('birthday', document.getElementById('cBirthday').value);
    fd.append('location', document.getElementById('cLocation').value);
    fd.append('category_id', document.getElementById('cCategory').value);
    fd.append('notes', document.getElementById('cNotes').value);
    fd.append('avatar_color', selectedColor);
    fd.append('details', JSON.stringify(collectDetails()));
    try {
        const r = await fetch(`contacts_api.php?action=${editId?'update':'create'}`, {method:'POST', body:fd});
        const d = await r.json();
        if (d.ok) {
            const savedId = editId || d.id;
            // Upload pending photo if any
            if (pendingPhotoFile && savedId) {
                const pfd = new FormData();
                pfd.append('id', savedId);
                pfd.append('photo', pendingPhotoFile);
                await fetch('contacts_api.php?action=upload_photo', {method:'POST', body:pfd});
                pendingPhotoFile = null;
            }
            closeContactModal();
            loadContacts(); loadCategories();
            if (savedId && selectedContactId == savedId) openDetailPanel(parseInt(savedId));
            Swal.fire({icon:'success', title: editId?'Updated':'Created', timer:1200, showConfirmButton:false});
        } else { Swal.fire('Error', d.error||'Failed', 'error'); }
    } catch(e) { Swal.fire('Error', 'Network error', 'error'); }
}

async function deleteContact() {
    const id = document.getElementById('cEditId').value;
    if (!id) return;
    const result = await Swal.fire({title:'Delete contact?', text:'This cannot be undone', icon:'warning', showCancelButton:true, confirmButtonColor:'#ef4444', confirmButtonText:'Delete'});
    if (!result.isConfirmed) return;
    const fd = new FormData(); fd.append('id', id);
    const r = await fetch('contacts_api.php?action=delete', {method:'POST', body:fd});
    const d = await r.json();
    if (d.ok) {
        closeContactModal(); closeDetailPanel();
        loadContacts(); loadCategories();
        Swal.fire({icon:'success', title:'Deleted', timer:1200, showConfirmButton:false});
    }
}

// ── Color Picker ──
function pickContactColor(el) {
    selectedColor = el.dataset.color;
    highlightColor();
    // Update avatar preview background if no photo staged
    if (!pendingPhotoFile && !document.querySelector('#cAvatarPreview img')) {
        document.getElementById('cAvatarPreview').style.background = selectedColor;
    }
}
function highlightColor() {
    document.querySelectorAll('#cColorPicks .color-pick').forEach(p => p.classList.toggle('selected', p.dataset.color === selectedColor));
}

// ── Category Select ──
function populateCategorySelect() {
    const sel = document.getElementById('cCategory');
    sel.innerHTML = '<option value="">— None —</option>' + categories.map(c => `<option value="${c.id}">${c.icon} ${escHtml(c.name)}</option>`).join('');
}

// ── Category CRUD ──
async function addCategory() {
    const {value: v} = await Swal.fire({title:'New Category', html:`<input id="sn" class="swal2-input" placeholder="Name"><input id="si" class="swal2-input" placeholder="Emoji icon" value="👤">`, focusConfirm:false, showCancelButton:true, preConfirm:()=>({name:document.getElementById('sn').value, icon:document.getElementById('si').value||'👤'})});
    if (!v?.name) return;
    const fd = new FormData(); fd.append('name', v.name); fd.append('icon', v.icon);
    const r = await fetch('contacts_api.php?action=add_category', {method:'POST', body:fd});
    const d = await r.json();
    if (d.ok) loadCategories(); else Swal.fire('Error', d.error||'Failed', 'error');
}

async function editCategory(id, name, color, icon) {
    const {value: v} = await Swal.fire({title:'Edit Category', html:`<input id="sn" class="swal2-input" value="${name}"><input id="si" class="swal2-input" value="${icon}">`, focusConfirm:false, showCancelButton:true, preConfirm:()=>({name:document.getElementById('sn').value, icon:document.getElementById('si').value})});
    if (!v?.name) return;
    const fd = new FormData(); fd.append('id', id); fd.append('name', v.name); fd.append('icon', v.icon);
    await fetch('contacts_api.php?action=update_category', {method:'POST', body:fd});
    loadCategories();
}

async function deleteCategory(id, name) {
    const result = await Swal.fire({title:`Delete "${name}"?`, text:'Contacts will become uncategorized', icon:'warning', showCancelButton:true, confirmButtonColor:'#ef4444', confirmButtonText:'Delete'});
    if (!result.isConfirmed) return;
    const fd = new FormData(); fd.append('id', id);
    await fetch('contacts_api.php?action=delete_category', {method:'POST', body:fd});
    if (currentCat == id) selectCategory('all', document.querySelector('[data-cat="all"]'));
    loadCategories(); loadContacts();
}

// ── Helpers ──
function getInitials(name) { return (name||'').split(' ').map(w=>w[0]).slice(0,2).join('').toUpperCase(); }
function getPrimaryDetail(details) { if (!details?.length) return null; return details.find(d=>d.is_primary==1)||details[0]; }
function detailIcon(type) { return {email:'📧',phone:'📱',address:'📍',telegram:'✈️',whatsapp:'💬',discord:'🎮',signal:'🔒',website:'🌐',twitter:'🐦',github:'🐙',linkedin:'💼',other:'📝'}[type]||'📝'; }
function formatBirthday(d) { if (!d) return ''; try { return new Date(d+'T00:00:00').toLocaleDateString('en-US',{month:'long',day:'numeric',year:'numeric'}); } catch(e) { return d; } }
function escHtml(s) { const d=document.createElement('div'); d.textContent=s||''; return d.innerHTML; }
function escAttr(s) { return (s||'').replace(/'/g,"\\'").replace(/"/g,'&quot;'); }

// ── Photo Upload ──
function triggerPhotoUpload(contactId) {
    const input = document.getElementById('photoFileInput');
    input.dataset.contactId = contactId;
    input.click();
}

document.getElementById('photoFileInput').addEventListener('change', async function() {
    const id = this.dataset.contactId;
    if (!id || !this.files[0]) return;
    const fd = new FormData();
    fd.append('id', id);
    fd.append('photo', this.files[0]);
    const r = await fetch('contacts_api.php?action=upload_photo', {method:'POST', body:fd});
    const d = await r.json();
    this.value = '';
    if (d.ok) {
        loadContacts();
        openDetailPanel(parseInt(id)); // refresh panel
        Swal.fire({icon:'success', title:'Photo updated', timer:1200, showConfirmButton:false});
    } else {
        Swal.fire('Error', d.error || 'Upload failed', 'error');
    }
});

document.getElementById('contactModal').addEventListener('click', function(e) { if (e.target===this) closeContactModal(); });
</script>
<?php require_once 'includes/footer.php'; ?>
