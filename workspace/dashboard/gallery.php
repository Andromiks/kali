<?php
require_once 'config.php';
require_once 'includes/db.php';
requireLogin();

$page_title = '🖼️ Image Gallery';

// === API: Get images from database ===
if (isset($_GET['api'])) {
    header('Content-Type: application/json');

    $sort = $_GET['sort'] ?? 'newest';
    $model = $_GET['model'] ?? '';
    $search = $_GET['search'] ?? '';
    $page = max(1, intval($_GET['page'] ?? 1));
    $perPage = 24;
    $offset = ($page - 1) * $perPage;

    $where = [];
    $params = [];

    if ($model) {
        $where[] = 'model = ?';
        $params[] = $model;
    }
    if ($search) {
        $where[] = '(prompt LIKE ? OR negative_prompt LIKE ?)';
        $params[] = "%{$search}%";
        $params[] = "%{$search}%";
    }

    $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $orderSQL = $sort === 'oldest' ? 'ORDER BY created_at ASC' : 'ORDER BY created_at DESC';

    try {
        $db = new PDO('sqlite:' . DB_MEMORY);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Total count
        $countStmt = $db->prepare("SELECT COUNT(*) FROM kali_generated_images {$whereSQL}");
        $countStmt->execute($params);
        $total = $countStmt->fetchColumn();

        // Fetch page
        $stmt = $db->prepare("SELECT * FROM kali_generated_images {$whereSQL} {$orderSQL} LIMIT ? OFFSET ?");
        $allParams = array_merge($params, [$perPage, $offset]);
        $stmt->execute($allParams);
        $images = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Get distinct models for filter
        $models = $db->query("SELECT DISTINCT model FROM kali_generated_images ORDER BY model")->fetchAll(PDO::FETCH_COLUMN);

        echo json_encode([
            'success' => true,
            'images' => $images,
            'total' => $total,
            'page' => $page,
            'pages' => ceil($total / $perPage),
            'models' => $models
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// === API: Delete image ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['delete'])) {
    header('Content-Type: application/json');
    $data = json_decode(file_get_contents('php://input'), true);
    $id = intval($data['id'] ?? 0);

    if (!$id) { echo json_encode(['success' => false, 'error' => 'No ID']); exit; }

    try {
        $db = new PDO('sqlite:' . DB_MEMORY);
        $stmt = $db->prepare("SELECT filepath FROM kali_generated_images WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row && file_exists($row['filepath'])) {
            unlink($row['filepath']);
        }
        $db->prepare("DELETE FROM kali_generated_images WHERE id = ?")->execute([$id]);
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

require_once 'includes/header.php';
?>

<style>
.gallery-toolbar {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 16px;
}
.gallery-toolbar input, .gallery-toolbar select {
    background: var(--bg-input);
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    color: var(--text-primary);
    padding: 8px 12px;
    font-size: 0.82rem;
    font-family: var(--font);
}
.gallery-toolbar select { min-width: 160px; }
.gallery-toolbar input[type="text"] { flex: 1; min-width: 200px; }

.gallery-view-btns { display: flex; gap: 4px; }
.gallery-view-btn {
    padding: 6px 12px;
    background: var(--bg-input);
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    color: var(--text-muted);
    cursor: pointer;
    font-size: 0.82rem;
    transition: all var(--transition);
}
.gallery-view-btn.active, .gallery-view-btn:hover {
    background: var(--accent-dim);
    color: var(--accent);
    border-color: var(--border-accent);
}

.gallery-stats {
    font-size: 0.78rem;
    color: var(--text-muted);
    margin-left: auto;
}

/* Grid view */
.gallery-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
    gap: 16px;
}
.gallery-item {
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    overflow: hidden;
    cursor: pointer;
    transition: all var(--transition);
    position: relative;
}
.gallery-item:hover {
    border-color: var(--accent);
    box-shadow: 0 4px 16px var(--green-dim);
    transform: translateY(-2px);
}
.gallery-thumb {
    width: 100%;
    aspect-ratio: 1;
    object-fit: cover;
    display: block;
    background: var(--bg-primary);
}
.gallery-item-info {
    padding: 10px 12px;
}
.gallery-item-prompt {
    font-size: 0.78rem;
    color: var(--text-secondary);
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
    line-height: 1.4;
    margin-bottom: 6px;
}
.gallery-item-meta {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 0.7rem;
    color: var(--text-muted);
}
.gallery-item-model {
    background: rgba(167,139,250,0.15);
    color: var(--purple);
    padding: 1px 6px;
    border-radius: 3px;
    font-size: 0.65rem;
    font-weight: 600;
}
.gallery-item-delete {
    position: absolute;
    top: 8px;
    right: 8px;
    background: rgba(0,0,0,0.7);
    color: var(--red);
    border: none;
    border-radius: 50%;
    width: 28px;
    height: 28px;
    cursor: pointer;
    font-size: 0.8rem;
    display: none;
    align-items: center;
    justify-content: center;
    transition: all var(--transition);
}
.gallery-item:hover .gallery-item-delete { display: flex; }
.gallery-item-delete:hover { background: var(--red); color: #fff; }

/* List view */
.gallery-list { display: flex; flex-direction: column; gap: 8px; }
.gallery-list-item {
    display: flex;
    align-items: center;
    gap: 16px;
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    padding: 10px 16px;
    cursor: pointer;
    transition: all var(--transition);
}
.gallery-list-item:hover {
    border-color: var(--accent);
    background: var(--bg-card-hover);
}
.gallery-list-thumb {
    width: 64px;
    height: 64px;
    object-fit: cover;
    border-radius: var(--radius-sm);
    flex-shrink: 0;
    background: var(--bg-primary);
}
.gallery-list-info { flex: 1; min-width: 0; }
.gallery-list-prompt {
    font-size: 0.82rem;
    color: var(--text-primary);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    margin-bottom: 4px;
}
.gallery-list-meta {
    font-size: 0.72rem;
    color: var(--text-muted);
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
}

/* Lightbox modal */
.gallery-modal-overlay {
    position: fixed;
    top: 0; left: 0; width: 100%; height: 100%;
    background: rgba(0,0,0,0.9);
    z-index: 1000;
    display: flex;
    align-items: center;
    justify-content: center;
    opacity: 0;
    transition: opacity 0.3s;
}
.gallery-modal-overlay.show { opacity: 1; }
.gallery-modal {
    max-width: 90vw;
    max-height: 90vh;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 16px;
}
.gallery-modal img {
    max-width: 90vw;
    max-height: 75vh;
    object-fit: contain;
    border-radius: var(--radius);
    box-shadow: 0 8px 32px rgba(0,0,0,0.5);
}
.gallery-modal-info {
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    padding: 16px 24px;
    max-width: 700px;
    width: 100%;
    font-size: 0.82rem;
}
.gallery-modal-info .prompt-text {
    color: var(--text-primary);
    margin-bottom: 10px;
    line-height: 1.5;
}
.gallery-modal-info .meta-row {
    display: flex;
    gap: 16px;
    flex-wrap: wrap;
    font-size: 0.75rem;
    color: var(--text-muted);
}
.gallery-modal-info .meta-row span { white-space: nowrap; }
.gallery-modal-close {
    position: fixed;
    top: 20px;
    right: 24px;
    background: none;
    border: none;
    color: #fff;
    font-size: 2rem;
    cursor: pointer;
    z-index: 1001;
    opacity: 0.7;
    transition: opacity var(--transition);
}
.gallery-modal-close:hover { opacity: 1; }
.gallery-modal-nav {
    position: fixed;
    top: 50%;
    transform: translateY(-50%);
    background: rgba(255,255,255,0.1);
    border: none;
    color: #fff;
    font-size: 2rem;
    padding: 16px 12px;
    cursor: pointer;
    z-index: 1001;
    border-radius: var(--radius-sm);
    opacity: 0.5;
    transition: opacity var(--transition);
}
.gallery-modal-nav:hover { opacity: 1; background: rgba(255,255,255,0.2); }
.gallery-modal-nav.prev { left: 16px; }
.gallery-modal-nav.next { right: 16px; }

/* Pagination */
.gallery-pagination {
    display: flex;
    justify-content: center;
    align-items: center;
    gap: 8px;
    margin-top: 24px;
}
.gallery-pagination button {
    padding: 6px 14px;
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    color: var(--text-secondary);
    cursor: pointer;
    font-size: 0.82rem;
    transition: all var(--transition);
}
.gallery-pagination button:hover { border-color: var(--accent); color: var(--accent); }
.gallery-pagination button:disabled { opacity: 0.3; cursor: default; }
.gallery-pagination .page-info { font-size: 0.78rem; color: var(--text-muted); }

.gallery-empty {
    text-align: center;
    padding: 60px 20px;
    color: var(--text-muted);
    font-size: 0.9rem;
}
.gallery-empty .empty-icon { font-size: 3rem; margin-bottom: 12px; }
</style>

<div class="card mb-2">
    <h3 style="margin:0 0 4px;color:#f59e0b;">🖼️ Image Gallery</h3>
    <p class="text-sm text-muted" style="margin:0;">All images generated by Kali</p>
</div>

<!-- Toolbar -->
<div class="card mb-2">
    <div class="gallery-toolbar">
        <input type="text" id="gallery-search" placeholder="🔍 Search prompts..." onkeyup="debounceLoad()">
        <select id="gallery-model" onchange="loadGallery()">
            <option value="">All Models</option>
        </select>
        <select id="gallery-sort" onchange="loadGallery()">
            <option value="newest">Newest First</option>
            <option value="oldest">Oldest First</option>
        </select>
        <div class="gallery-view-btns">
            <button class="gallery-view-btn active" onclick="setView('grid')" id="btn-grid">▦ Grid</button>
            <button class="gallery-view-btn" onclick="setView('list')" id="btn-list">☰ List</button>
        </div>
        <span class="gallery-stats" id="gallery-stats"></span>
    </div>
</div>

<!-- Gallery container -->
<div id="gallery-container"></div>

<!-- Pagination -->
<div class="gallery-pagination" id="gallery-pagination"></div>

<!-- Lightbox modal (injected by JS) -->
<div id="gallery-lightbox"></div>

<script>
let currentView = 'grid';
let currentPage = 1;
let allImages = [];
let debounceTimer = null;

function debounceLoad() {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(() => { currentPage = 1; loadGallery(); }, 300);
}

function setView(view) {
    currentView = view;
    document.getElementById('btn-grid').classList.toggle('active', view === 'grid');
    document.getElementById('btn-list').classList.toggle('active', view === 'list');
    renderGallery();
}

function loadGallery() {
    const search = document.getElementById('gallery-search').value.trim();
    const model = document.getElementById('gallery-model').value;
    const sort = document.getElementById('gallery-sort').value;

    const params = new URLSearchParams({api: '1', page: currentPage, sort, model, search});
    fetch(`gallery.php?${params}`)
        .then(r => r.json())
        .then(data => {
            if (!data.success) return;
            allImages = data.images;

            // Populate model filter (once)
            const modelSelect = document.getElementById('gallery-model');
            if (modelSelect.options.length <= 1 && data.models.length > 0) {
                data.models.forEach(m => {
                    const opt = document.createElement('option');
                    opt.value = m;
                    // Short display name
                    opt.textContent = m.replace('.safetensors', '').substring(0, 30);
                    modelSelect.appendChild(opt);
                });
            }

            document.getElementById('gallery-stats').textContent = `${data.total} image${data.total !== 1 ? 's' : ''}`;
            renderGallery();
            renderPagination(data.page, data.pages, data.total);
        });
}

function getImageSrc(img) {
    return `serve_image.php?path=${encodeURIComponent(img.filepath)}`;
}

function shortModel(m) {
    return (m || '').replace('.safetensors', '').replace(/_/g, ' ').substring(0, 20);
}

function formatDate(d) {
    if (!d) return '';
    const dt = new Date(d.replace(' ', 'T') + 'Z');
    return dt.toLocaleDateString('en-US', {month:'short', day:'numeric'}) + ' ' + dt.toLocaleTimeString('en-US', {hour:'numeric', minute:'2-digit'});
}

function esc(s) {
    const d = document.createElement('div');
    d.textContent = s || '';
    return d.innerHTML;
}

function renderGallery() {
    const container = document.getElementById('gallery-container');
    if (allImages.length === 0) {
        container.innerHTML = `<div class="gallery-empty"><div class="empty-icon">🎨</div>No images yet. Ask Kali to generate something!</div>`;
        return;
    }

    if (currentView === 'grid') {
        container.innerHTML = `<div class="gallery-grid">${allImages.map((img, i) => `
            <div class="gallery-item" onclick="openLightbox(${i})">
                <button class="gallery-item-delete" onclick="event.stopPropagation();deleteImage(${img.id})" title="Delete">✕</button>
                <img class="gallery-thumb" src="${getImageSrc(img)}" alt="${esc(img.prompt)}" loading="lazy">
                <div class="gallery-item-info">
                    <div class="gallery-item-prompt">${esc(img.prompt)}</div>
                    <div class="gallery-item-meta">
                        <span class="gallery-item-model">${esc(shortModel(img.model))}</span>
                        <span>${img.width}×${img.height}</span>
                        <span>${img.generation_time}s</span>
                    </div>
                </div>
            </div>
        `).join('')}</div>`;
    } else {
        container.innerHTML = `<div class="gallery-list">${allImages.map((img, i) => `
            <div class="gallery-list-item" onclick="openLightbox(${i})">
                <img class="gallery-list-thumb" src="${getImageSrc(img)}" alt="" loading="lazy">
                <div class="gallery-list-info">
                    <div class="gallery-list-prompt">${esc(img.prompt)}</div>
                    <div class="gallery-list-meta">
                        <span class="gallery-item-model">${esc(shortModel(img.model))}</span>
                        <span>${img.width}×${img.height}</span>
                        <span>${img.steps} steps</span>
                        <span>CFG ${img.cfg}</span>
                        <span>Seed: ${img.seed}</span>
                        <span>${img.generation_time}s</span>
                        <span>${formatDate(img.created_at)}</span>
                    </div>
                </div>
            </div>
        `).join('')}</div>`;
    }
}

function renderPagination(page, pages, total) {
    const el = document.getElementById('gallery-pagination');
    if (pages <= 1) { el.innerHTML = ''; return; }
    el.innerHTML = `
        <button onclick="goPage(${page - 1})" ${page <= 1 ? 'disabled' : ''}>← Prev</button>
        <span class="page-info">Page ${page} of ${pages}</span>
        <button onclick="goPage(${page + 1})" ${page >= pages ? 'disabled' : ''}>Next →</button>
    `;
}

function goPage(p) {
    currentPage = p;
    loadGallery();
    window.scrollTo({top: 0, behavior: 'smooth'});
}

function openLightbox(index) {
    const img = allImages[index];
    if (!img) return;

    const overlay = document.getElementById('gallery-lightbox');
    overlay.innerHTML = `
        <div class="gallery-modal-overlay" onclick="if(event.target===this)closeLightbox()">
            <button class="gallery-modal-close" onclick="closeLightbox()">✕</button>
            <button class="gallery-modal-nav prev" onclick="event.stopPropagation();navLightbox(${index - 1})">‹</button>
            <button class="gallery-modal-nav next" onclick="event.stopPropagation();navLightbox(${index + 1})">›</button>
            <div class="gallery-modal">
                <img src="${getImageSrc(img)}" alt="${esc(img.prompt)}">
                <div class="gallery-modal-info">
                    <div class="prompt-text">${esc(img.prompt)}</div>
                    ${img.negative_prompt ? `<div style="color:var(--text-muted);font-size:0.75rem;margin-bottom:8px;">Negative: ${esc(img.negative_prompt)}</div>` : ''}
                    <div class="meta-row">
                        <span>🎨 ${esc(shortModel(img.model))}</span>
                        <span>📐 ${img.width}×${img.height}</span>
                        <span>🔢 ${img.steps} steps</span>
                        <span>⚖️ CFG ${img.cfg}</span>
                        <span>🎲 Seed: ${img.seed}</span>
                        <span>⏱️ ${img.generation_time}s</span>
                        <span>📅 ${formatDate(img.created_at)}</span>
                    </div>
                </div>
            </div>
        </div>
    `;
    requestAnimationFrame(() => {
        const ov = overlay.querySelector('.gallery-modal-overlay');
        if (ov) ov.classList.add('show');
    });

    document.addEventListener('keydown', lightboxKeyHandler);
}

function closeLightbox() {
    const overlay = document.getElementById('gallery-lightbox');
    const ov = overlay.querySelector('.gallery-modal-overlay');
    if (ov) {
        ov.classList.remove('show');
        setTimeout(() => { overlay.innerHTML = ''; }, 300);
    } else {
        overlay.innerHTML = '';
    }
    document.removeEventListener('keydown', lightboxKeyHandler);
}

function navLightbox(index) {
    if (index < 0) index = allImages.length - 1;
    if (index >= allImages.length) index = 0;
    openLightbox(index);
}

function lightboxKeyHandler(e) {
    if (e.key === 'Escape') closeLightbox();
    if (e.key === 'ArrowLeft') {
        const current = allImages.findIndex(img => document.querySelector('.gallery-modal img')?.src.includes(encodeURIComponent(img.filepath)));
        if (current >= 0) navLightbox(current - 1);
    }
    if (e.key === 'ArrowRight') {
        const current = allImages.findIndex(img => document.querySelector('.gallery-modal img')?.src.includes(encodeURIComponent(img.filepath)));
        if (current >= 0) navLightbox(current + 1);
    }
}

function deleteImage(id) {
    Swal.fire({
        title: 'Delete image?',
        text: 'This will delete the file and remove it from history.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#ff4444',
        confirmButtonText: 'Delete'
    }).then(result => {
        if (!result.isConfirmed) return;
        fetch('gallery.php?delete=1', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({id})
        })
        .then(r => r.json())
        .then(data => {
            if (data.success) loadGallery();
            else Swal.fire('Error', data.error || 'Failed', 'error');
        });
    });
}

// Init
loadGallery();
</script>

<?php require_once 'includes/footer.php'; ?>
