<?php
/**
 * VISUAL MEMORY — Kali's Eyes
 * Shows all captured screenshots from kali_visual_memory/
 * Reads INDEX.jsonl for metadata, scans filesystem for unindexed images
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

$page_title = '👁️ Visual Memory';

$visual_dir = '/home/kali/.openclaw/workspace/kali_visual_memory';
$web_base = 'serve_image.php?path=kali_visual_memory';

// === Load indexed captures ===
$indexed = [];
$index_file = $visual_dir . '/INDEX.jsonl';
if (file_exists($index_file)) {
    foreach (file($index_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $d = json_decode($line, true);
        if ($d && isset($d['path'])) {
            $indexed[$d['path']] = $d;
        }
    }
}

// === Scan filesystem for ALL images (catch unindexed ones) ===
$all_images = [];
$scan_dirs = ['dashboard', 'system', 'evolution', 'chat', 'diary', 'visual', 'screenshots', 'recent', 'login', 'page2', 'ui_map', 'window_state'];

foreach ($scan_dirs as $subdir) {
    $dir_path = $visual_dir . '/' . $subdir;
    if (!is_dir($dir_path)) continue;
    foreach (glob($dir_path . '/*.{png,jpg,jpeg,webp,gif}', GLOB_BRACE) as $img) {
        $rel = $subdir . '/' . basename($img);
        $all_images[$rel] = [
            'path' => $rel,
            'full_path' => $img,
            'category' => $subdir,
            'filename' => basename($img),
            'size' => filesize($img),
            'modified' => filemtime($img),
        ];
    }
}

// Also check root level images
foreach (glob($visual_dir . '/*.{png,jpg,jpeg,webp,gif}', GLOB_BRACE) as $img) {
    $rel = basename($img);
    $all_images[$rel] = [
        'path' => $rel,
        'full_path' => $img,
        'category' => 'uncategorized',
        'filename' => basename($img),
        'size' => filesize($img),
        'modified' => filemtime($img),
    ];
}

// === Merge: indexed metadata + filesystem scan ===
$captures = [];
foreach ($all_images as $rel => $img) {
    $entry = [
        'path' => $img['path'],
        'category' => $img['category'],
        'filename' => $img['filename'],
        'size' => $img['size'],
        'modified' => $img['modified'],
        'description' => '',
        'timestamp' => '',
    ];

    // Overlay indexed metadata if available
    if (isset($indexed[$rel])) {
        $ix = $indexed[$rel];
        $entry['description'] = $ix['description'] ?? '';
        $entry['timestamp'] = $ix['timestamp'] ?? '';
    }

    // Parse timestamp from filename if not in index
    if (empty($entry['timestamp'])) {
        if (preg_match('/(\d{8})[_-](\d{6})/', $img['filename'], $m)) {
            $entry['timestamp'] = $m[1] . '_' . $m[2];
        } elseif (preg_match('/(\d{4})-(\d{2})-(\d{2})[_-](\d{2})-(\d{2})-(\d{2})/', $img['filename'], $m)) {
            $entry['timestamp'] = $m[1].$m[2].$m[3] . '_' . $m[4].$m[5].$m[6];
        }
    }

    // Auto-description from filename if missing
    if (empty($entry['description'])) {
        $name = pathinfo($img['filename'], PATHINFO_FILENAME);
        $entry['description'] = ucfirst(str_replace(['_', '-'], ' ', preg_replace('/^\d{8}[_-]?\d{0,6}[_-]?/', '', $name)));
        if (empty(trim($entry['description']))) {
            $entry['description'] = ucfirst($img['category']) . ' capture';
        }
    }

    $captures[] = $entry;
}

// Sort by modified time (newest first)
usort($captures, fn($a, $b) => $b['modified'] - $a['modified']);

// Category breakdown
$by_category = [];
foreach ($captures as $cap) {
    $by_category[$cap['category']][] = $cap;
}
ksort($by_category);

// Stats
$total_size = array_sum(array_column($captures, 'size'));

// Filter
$filter = $_GET['cat'] ?? 'all';

require_once 'includes/header.php';
?>

<style>
.vis-hero {
    text-align: center; padding: 24px;
    background: linear-gradient(135deg, rgba(0,212,255,0.05), rgba(168,85,247,0.05));
    border-radius: var(--radius-lg); border: 1px solid rgba(255,255,255,0.06);
    margin-bottom: 16px;
}
.vis-hero-title { font-size: 1.4rem; font-weight: 700; color: var(--blue); margin-bottom: 4px; }
.vis-hero-sub { font-size: 0.82rem; color: var(--text-muted); }

.vis-stats {
    display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-bottom: 16px;
}
.vis-stat {
    text-align: center; padding: 14px 8px;
    background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.06);
    border-radius: var(--radius-lg);
}
.vis-stat-val { font-size: 1.4rem; font-weight: 700; }
.vis-stat-lbl { font-size: 0.65rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; margin-top: 2px; }

.vis-filters {
    display: flex; gap: 5px; margin-bottom: 16px; flex-wrap: wrap;
}
.vis-filter {
    padding: 6px 14px; border: 1px solid var(--border); background: var(--bg-card);
    color: var(--text-secondary); border-radius: 18px; font-size: 0.78rem;
    text-decoration: none; transition: all 0.15s;
}
.vis-filter:hover { border-color: var(--border-accent); color: var(--accent); }
.vis-filter.active { background: var(--accent-dim); border-color: var(--border-accent); color: var(--accent); font-weight: 600; }
.vis-filter .fc { font-size: 0.68rem; padding: 1px 5px; border-radius: 6px; background: rgba(255,255,255,0.08); font-weight: 700; margin-left: 3px; }

.vis-gallery {
    display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 14px;
}
.vis-card {
    background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.06);
    border-radius: var(--radius-lg); overflow: hidden; transition: all 0.2s ease;
    cursor: pointer;
}
.vis-card:hover { border-color: rgba(255,255,255,0.15); transform: translateY(-3px); box-shadow: 0 8px 30px rgba(0,0,0,0.3); }
.vis-card img {
    width: 100%; height: 190px; object-fit: cover; object-position: top;
    border-bottom: 1px solid rgba(255,255,255,0.06);
    transition: transform 0.3s ease;
}
.vis-card:hover img { transform: scale(1.03); }
.vis-card-body { padding: 12px 14px; }
.vis-card-cat {
    font-size: 0.65rem; padding: 2px 8px; border-radius: 8px; font-weight: 600;
    display: inline-block; margin-bottom: 6px;
}
.vcc-dashboard { background: rgba(0,255,136,0.1); color: var(--accent); }
.vcc-system { background: rgba(0,212,255,0.1); color: var(--blue); }
.vcc-evolution { background: rgba(255,193,7,0.1); color: var(--gold); }
.vcc-chat { background: rgba(168,85,247,0.1); color: #a855f7; }
.vcc-diary { background: rgba(255,105,180,0.1); color: #ff69b4; }
.vcc-screenshots { background: rgba(0,212,255,0.1); color: var(--blue); }
.vcc-default { background: rgba(255,255,255,0.06); color: var(--text-secondary); }

.vis-card-desc { font-size: 0.82rem; color: var(--text-secondary); line-height: 1.4; margin-bottom: 6px; }
.vis-card-meta { font-size: 0.7rem; color: var(--text-muted); display: flex; justify-content: space-between; }

/* Lightbox */
.lightbox {
    display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0;
    background: rgba(0,0,0,0.92); z-index: 9999;
    justify-content: center; align-items: center;
    padding: 20px; cursor: pointer;
}
.lightbox.open { display: flex; }
.lightbox img {
    max-width: 95vw; max-height: 90vh; border-radius: 8px;
    box-shadow: 0 0 60px rgba(0,0,0,0.5);
}
.lightbox-info {
    position: fixed; bottom: 20px; left: 50%; transform: translateX(-50%);
    background: rgba(0,0,0,0.8); padding: 10px 20px; border-radius: 20px;
    color: var(--text-secondary); font-size: 0.82rem; text-align: center;
    max-width: 600px; backdrop-filter: blur(10px);
}
.lightbox-close {
    position: fixed; top: 20px; right: 24px;
    font-size: 1.5rem; color: rgba(255,255,255,0.6); cursor: pointer;
    background: none; border: none; z-index: 10000;
}
.lightbox-close:hover { color: white; }

.vis-empty {
    text-align: center; padding: 60px 20px;
    background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.06);
    border-radius: var(--radius-lg);
}

@media (max-width: 700px) {
    .vis-stats { grid-template-columns: 1fr 1fr; }
    .vis-gallery { grid-template-columns: 1fr; }
}
</style>

<!-- HERO -->
<div class="vis-hero">
    <div style="font-size: 2.5rem; margin-bottom: 6px;">👁️</div>
    <div class="vis-hero-title">Kali's Visual Memory</div>
    <div class="vis-hero-sub">What Kali has seen · <?php echo count($captures); ?> captures across <?php echo count($by_category); ?> categories</div>
</div>

<!-- STATS -->
<div class="vis-stats">
    <div class="vis-stat">
        <div class="vis-stat-val" style="color: var(--accent);"><?php echo count($captures); ?></div>
        <div class="vis-stat-lbl">Total Captures</div>
    </div>
    <div class="vis-stat">
        <div class="vis-stat-val" style="color: var(--blue);"><?php echo count($by_category); ?></div>
        <div class="vis-stat-lbl">Categories</div>
    </div>
    <div class="vis-stat">
        <div class="vis-stat-val" style="color: var(--gold);"><?php echo round($total_size / 1024 / 1024, 1); ?>MB</div>
        <div class="vis-stat-lbl">Storage</div>
    </div>
    <div class="vis-stat">
        <div class="vis-stat-val" style="color: #a855f7;"><?php echo count($indexed); ?></div>
        <div class="vis-stat-lbl">Indexed</div>
    </div>
</div>

<!-- FILTERS -->
<div class="vis-filters">
    <a href="visual_memory.php" class="vis-filter <?php echo $filter === 'all' ? 'active' : ''; ?>">All <span class="fc"><?php echo count($captures); ?></span></a>
    <?php foreach ($by_category as $cat => $items): ?>
    <a href="visual_memory.php?cat=<?php echo urlencode($cat); ?>" class="vis-filter <?php echo $filter === $cat ? 'active' : ''; ?>">
        <?php echo ucfirst(htmlspecialchars($cat)); ?> <span class="fc"><?php echo count($items); ?></span>
    </a>
    <?php endforeach; ?>
</div>

<!-- GALLERY -->
<?php
$filtered = ($filter !== 'all') ? array_filter($captures, fn($c) => $c['category'] === $filter) : $captures;
?>

<?php if (empty($filtered)): ?>
<div class="vis-empty">
    <div style="font-size: 3rem; margin-bottom: 12px;">📷</div>
    <div style="font-size: 1.1rem; color: var(--text-muted); margin-bottom: 6px;">No captures<?php echo $filter !== 'all' ? ' in ' . htmlspecialchars($filter) : ''; ?></div>
    <div style="font-size: 0.82rem; color: var(--text-muted);">Kali hasn't captured anything here yet</div>
</div>
<?php else: ?>
<div class="vis-gallery">
    <?php foreach ($filtered as $i => $cap):
        $cat = $cap['category'];
        $cat_class = match($cat) {
            'dashboard' => 'vcc-dashboard', 'system' => 'vcc-system', 'evolution' => 'vcc-evolution',
            'chat' => 'vcc-chat', 'diary' => 'vcc-diary', 'screenshots' => 'vcc-screenshots',
            default => 'vcc-default',
        };
        $ts = $cap['timestamp'];
        $display_date = '';
        if (preg_match('/(\d{4})(\d{2})(\d{2})_(\d{2})(\d{2})(\d{2})/', $ts, $m)) {
            $display_date = date('M d, Y H:i', mktime($m[4], $m[5], $m[6], $m[2], $m[3], $m[1]));
        } else {
            $display_date = date('M d, Y H:i', $cap['modified']);
        }
        $size_kb = round($cap['size'] / 1024);
    ?>
    <div class="vis-card" onclick="openLightbox('<?php echo htmlspecialchars($web_base . '/' . $cap['path'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars($cap['description'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars($display_date, ENT_QUOTES); ?>')">
        <img src="<?php echo htmlspecialchars($web_base . '/' . $cap['path']); ?>"
             alt="<?php echo htmlspecialchars($cap['description']); ?>" loading="lazy">
        <div class="vis-card-body">
            <span class="vis-card-cat <?php echo $cat_class; ?>"><?php echo ucfirst(htmlspecialchars($cat)); ?></span>
            <div class="vis-card-desc"><?php echo htmlspecialchars($cap['description']); ?></div>
            <div class="vis-card-meta">
                <span><?php echo $display_date; ?></span>
                <span><?php echo $size_kb; ?>KB</span>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- LIGHTBOX -->
<div class="lightbox" id="lightbox" onclick="closeLightbox(event)">
    <button class="lightbox-close" onclick="closeLightbox(event)">✕</button>
    <img id="lightboxImg" src="" alt="">
    <div class="lightbox-info" id="lightboxInfo"></div>
</div>

<script>
function openLightbox(src, desc, date) {
    const lb = document.getElementById('lightbox');
    document.getElementById('lightboxImg').src = src;
    document.getElementById('lightboxInfo').textContent = desc + ' · ' + date;
    lb.classList.add('open');
    document.body.style.overflow = 'hidden';
}

function closeLightbox(e) {
    if (e.target.tagName === 'IMG') return; // don't close when clicking the image
    document.getElementById('lightbox').classList.remove('open');
    document.body.style.overflow = '';
}

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') closeLightbox(e);
});
</script>

<?php require_once 'includes/footer.php'; ?>
