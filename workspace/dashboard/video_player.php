<?php
// KALI Universal Video Player — Search, Browse, Watch in Widget or New Tab
session_start();
require_once 'auth.php';

$darkMode = isset($_SESSION['dark_mode']) ? $_SESSION['dark_mode'] : true;
$bg = $darkMode ? '#0d1117' : '#ffffff';
$text = $darkMode ? '#e5e7eb' : '#1f2937';
$card = $darkMode ? '#161b22' : '#f3f4f6';
$border = $darkMode ? '#30363d' : '#d1d5db';
$accent = '#a78bfa';
$accentHover = '#8b5cf6';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Kali — Video Player</title>
<style>
* { margin:0; padding:0; box-sizing:border-box; }
body { background:<?=$bg?>; color:<?=$text?>; font-family:'Segoe UI',system-ui,sans-serif; padding:20px; }
h1 { color:<?=$accent?>; margin-bottom:20px; font-size:1.5rem; }
.search-bar { display:flex; gap:10px; margin-bottom:25px; }
.search-bar input {
    flex:1; padding:12px 16px; background:<?=$card?>; border:1px solid <?=$border?>;
    border-radius:8px; color:<?=$text?>; font-size:1rem; outline:none;
}
.search-bar input:focus { border-color:<?=$accent?>; }
.search-bar select {
    padding:12px 16px; background:<?=$card?>; border:1px solid <?=$border?>;
    border-radius:8px; color:<?=$text?>; font-size:0.9rem; outline:none; cursor:pointer;
}
.search-bar button {
    padding:12px 24px; background:<?=$accent?>; color:#fff; border:none;
    border-radius:8px; font-size:1rem; cursor:pointer; font-weight:600;
}
.search-bar button:hover { background:<?=$accentHover?>; }
.results { display:grid; grid-template-columns:repeat(auto-fill,minmax(300px,1fr)); gap:16px; }
.video-card {
    background:<?=$card?>; border:1px solid <?=$border?>; border-radius:10px;
    overflow:hidden; cursor:pointer; transition:all 0.2s;
}
.video-card:hover { border-color:<?=$accent?>; transform:translateY(-2px); box-shadow:0 4px 20px rgba(167,139,250,0.15); }
.thumb-wrap { position:relative; width:100%; padding-top:56.25%; overflow:hidden; }
.thumb-wrap img { position:absolute; top:0; left:0; width:100%; height:100%; object-fit:cover; }
.thumb-wrap .duration {
    position:absolute; bottom:8px; right:8px; background:rgba(0,0,0,0.85);
    color:#fff; padding:2px 6px; border-radius:4px; font-size:0.75rem;
}
.card-info { padding:12px; }
.card-info .title { font-weight:600; font-size:0.95rem; margin-bottom:4px; line-height:1.3; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }
.card-info .meta { font-size:0.8rem; color:<?=$darkMode?'#8b949e':'#6b7280'?>; }
.play-icon {
    position:absolute; top:50%; left:50%; transform:translate(-50%,-50%);
    width:48px; height:48px; background:rgba(167,139,250,0.9); border-radius:50%;
    display:flex; align-items:center; justify-content:center; opacity:0;
    transition:opacity 0.2s;
}
.video-card:hover .play-icon { opacity:1; }
.play-icon::after { content:''; display:block; width:0; height:0; border-top:10px solid transparent; border-bottom:10px solid transparent; border-left:16px solid #fff; margin-left:4px; }

/* Modal */
.modal-overlay {
    display:none; position:fixed; top:0; left:0; width:100%; height:100%;
    background:rgba(0,0,0,0.7); z-index:10000; align-items:center; justify-content:center;
}
.modal-overlay.active { display:flex; }
.modal-box {
    background:<?=$card?>; border:1px solid <?=$border?>; border-radius:14px;
    padding:28px; min-width:340px; max-width:440px; text-align:center;
    box-shadow:0 20px 60px rgba(0,0,0,0.5);
}
.modal-box .modal-thumb { width:100%; border-radius:8px; margin-bottom:14px; }
.modal-box h3 { font-size:1.05rem; margin-bottom:6px; line-height:1.3; }
.modal-box .modal-meta { font-size:0.8rem; color:<?=$darkMode?'#8b949e':'#6b7280'?>; margin-bottom:20px; }
.modal-btn {
    display:block; width:100%; padding:14px; margin-bottom:10px;
    border:1px solid <?=$border?>; border-radius:8px; background:<?=$bg?>;
    color:<?=$text?>; font-size:0.95rem; cursor:pointer; font-weight:500;
    transition:all 0.2s; text-align:left; padding-left:44px; position:relative;
}
.modal-btn:hover { border-color:<?=$accent?>; background:rgba(167,139,250,0.1); }
.modal-btn .icon { position:absolute; left:14px; top:50%; transform:translateY(-50%); font-size:1.2rem; }
.modal-btn.disabled { opacity:0.4; cursor:not-allowed; pointer-events:none; }
.modal-cancel {
    margin-top:6px; background:none; border:none; color:<?=$darkMode?'#8b949e':'#6b7280'?>;
    cursor:pointer; font-size:0.85rem;
}
.modal-cancel:hover { color:<?=$accent?>; }
.loading { text-align:center; padding:40px; color:<?=$darkMode?'#8b949e':'#6b7280'?>; }
.loading .spinner { display:inline-block; width:24px; height:24px; border:3px solid <?=$border?>; border-top-color:<?=$accent?>; border-radius:50%; animation:spin 0.8s linear infinite; margin-bottom:8px; }
@keyframes spin { to { transform:rotate(360deg); } }
.empty { text-align:center; padding:60px 20px; color:<?=$darkMode?'#8b949e':'#6b7280'?>; }
.empty .icon { font-size:3rem; margin-bottom:12px; }
</style>
</head>
<body>

<h1>🎬 Video Player</h1>

<div class="search-bar">
    <input type="text" id="searchInput" placeholder="Search videos..." onkeydown="if(event.key==='Enter')doSearch()">
    <select id="searchType">
        <option value="youtube">YouTube</option>
        <option value="vimeo">Vimeo</option>
        <option value="rumble">Rumble</option>
        <option value="dailymotion">Dailymotion</option>
        <option value="tiktok">TikTok</option>
        <option value="all">All Platforms</option>
    </select>
    <button onclick="doSearch()">🔍 Search</button>
</div>

<div id="results" class="results"></div>
<div id="loading" class="loading" style="display:none"><div class="spinner"></div><br>Searching...</div>
<div id="empty" class="empty" style="display:none"><div class="icon">🎬</div><br>Search for any video — watch it right here</div>

<!-- Popup Modal -->
<div class="modal-overlay" id="videoModal">
    <div class="modal-box">
        <img class="modal-thumb" id="modalThumb" src="" alt="">
        <h3 id="modalTitle"></h3>
        <div class="modal-meta" id="modalMeta"></div>
        <button class="modal-btn" id="btnWidget" onclick="playWidget()"><span class="icon">▶️</span> Play in Widget</button>
        <button class="modal-btn" id="btnNewTab" onclick="openNewTab()"><span class="icon">🔗</span> Open in New Tab</button>
        <button class="modal-btn" id="btnTranscript" onclick="getTranscript()"><span class="icon">📝</span> Get Transcript</button>
        <button class="modal-cancel" onclick="closeModal()">Cancel</button>
    </div>
</div>

<script>
let currentVideo = null;

const PLATFORMS = {
    youtube: {
        name: 'YouTube',
        embedUrl: id => `https://www.youtube.com/embed/${id}?autoplay=1`,
        canEmbed: true,
        extractId: url => { const m = url.match(/(?:v=|youtu\.be\/|embed\/)([a-zA-Z0-9_-]{11})/); return m ? m[1] : null; }
    },
    vimeo: {
        name: 'Vimeo',
        embedUrl: id => `https://player.vimeo.com/video/${id}?autoplay=1`,
        canEmbed: true,
        extractId: url => { const m = url.match(/vimeo\.com\/(\d+)/); return m ? m[1] : null; }
    },
    rumble: {
        name: 'Rumble',
        embedUrl: id => `https://rumble.com/embed/${id}/`,
        canEmbed: true,
        extractId: url => { const m = url.match(/rumble\.com\/[\w-]+-(\w+)\.html/); return m ? m[1] : null; }
    },
    dailymotion: {
        name: 'Dailymotion',
        embedUrl: id => `https://www.dailymotion.com/embed/video/${id}?autoplay=1`,
        canEmbed: true,
        extractId: url => { const m = url.match(/dailymotion\.com\/video\/([a-zA-Z0-9]+)/); return m ? m[1] : null; }
    },
    tiktok: {
        name: 'TikTok',
        embedUrl: id => `https://www.tiktok.com/embed/v2/${id}`,
        canEmbed: true,
        extractId: url => { const m = url.match(/video\/(\d+)/); return m ? m[1] : null; }
    },
    twitter: { name: 'Twitter/X', embedUrl: null, canEmbed: false, extractId: null },
    reddit: { name: 'Reddit', embedUrl: null, canEmbed: false, extractId: null }
};

function detectPlatform(url) {
    for (const [key, p] of Object.entries(PLATFORMS)) {
        if (url.includes(key === 'twitter' ? 'x.com' || 'twitter.com' : key + '.com') || url.includes(key === 'twitter' ? 'twitter.com' : '')) {
            if (key === 'twitter' && !url.includes('x.com') && !url.includes('twitter.com')) continue;
            const id = p.extractId ? p.extractId(url) : null;
            return { platform: key, name: p.name, videoId: id, canEmbed: p.canEmbed, embedUrl: id && p.embedUrl ? p.embedUrl(id) : null };
        }
    }
    // Direct video file
    if (url.match(/\.(mp4|webm|ogg|m3u8)(\?|$)/i)) {
        return { platform: 'direct', name: 'Direct Video', videoId: null, canEmbed: true, embedUrl: url };
    }
    return { platform: 'unknown', name: 'Unknown', videoId: null, canEmbed: false, embedUrl: null };
}

async function doSearch() {
    const query = document.getElementById('searchInput').value.trim();
    const type = document.getElementById('searchType').value;
    if (!query) return;

    document.getElementById('results').innerHTML = '';
    document.getElementById('loading').style.display = 'block';
    document.getElementById('empty').style.display = 'none';

    try {
        const resp = await fetch(`video_search_api.php?q=${encodeURIComponent(query)}&type=${type}`);
        const data = await resp.json();
        document.getElementById('loading').style.display = 'none';
        if (!data.videos || data.videos.length === 0) {
            document.getElementById('empty').style.display = 'block';
            return;
        }
        renderResults(data.videos);
    } catch(e) {
        document.getElementById('loading').style.display = 'none';
        document.getElementById('results').innerHTML = '<div class="empty"><div class="icon">⚠️</div><br>Search failed — try again</div>';
    }
}

function renderResults(videos) {
    const container = document.getElementById('results');
    container.innerHTML = videos.map(v => `
        <div class="video-card" onclick='openModal(${JSON.stringify(v).replace(/'/g,"&#39;")})'>
            <div class="thumb-wrap">
                <img src="${v.thumbnail || ''}" alt="" onerror="this.src='data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 320 180%22><rect fill=%22%23161b22%22 width=%22320%22 height=%22180%22/><text x=%2250%25%22 y=%2250%25%22 fill=%22%23a78bfa%22 text-anchor=%22middle%22 font-size=%2240%22>🎬</text></svg>'">
                <div class="play-icon"></div>
                ${v.duration ? `<div class="duration">${v.duration}</div>` : ''}
            </div>
            <div class="card-info">
                <div class="title">${escapeHtml(v.title)}</div>
                <div class="meta">${escapeHtml(v.channel || '')} ${v.views ? '· ' + v.views : ''}</div>
            </div>
        </div>
    `).join('');
}

function escapeHtml(str) {
    const d = document.createElement('div'); d.textContent = str; return d.innerHTML;
}

function openModal(video) {
    currentVideo = video;
    const info = detectPlatform(video.url);
    video._platform = info;

    document.getElementById('modalThumb').src = video.thumbnail || '';
    document.getElementById('modalTitle').textContent = video.title;
    document.getElementById('modalMeta').textContent = `${info.name}${video.channel ? ' · ' + video.channel : ''}${video.views ? ' · ' + video.views : ''}`;

    const btnWidget = document.getElementById('btnWidget');
    if (info.canEmbed && info.embedUrl) {
        btnWidget.classList.remove('disabled');
    } else {
        btnWidget.classList.add('disabled');
    }

    document.getElementById('videoModal').classList.add('active');
}

function closeModal() {
    document.getElementById('videoModal').classList.remove('active');
    currentVideo = null;
}

function playWidget() {
    if (!currentVideo) return;
    const info = currentVideo._platform;
    if (!info.canEmbed || !info.embedUrl) return;

    const embedSrc = info.embedUrl;
    const html = `<!DOCTYPE html><html><body style="margin:0;padding:0;background:#000;overflow:hidden;">
<iframe src="${embedSrc}" width="100%" height="100%" frameborder="0" allow="autoplay;encrypted-media;picture-in-picture" allowfullscreen style="position:absolute;top:0;left:0;width:100%;height:100%;"></iframe>
</body></html>`;

    // Write temp HTML and spawn widget
    fetch('video_widget_spawn.php', {
        method: 'POST',
        headers: {'Content-Type':'application/json'},
        body: JSON.stringify({ title: currentVideo.title, html: html })
    }).then(r => r.json()).then(data => {
        closeModal();
        if (data.status === 'ok') {
            // Could show a toast
        }
    });
}

function openNewTab() {
    if (!currentVideo) return;
    window.open(currentVideo.url, '_blank');
    closeModal();
}

function getTranscript() {
    if (!currentVideo) return;
    closeModal();
    // Fire off transcript request
    fetch('video_transcript_api.php', {
        method: 'POST',
        headers: {'Content-Type':'application/json'},
        body: JSON.stringify({ url: currentVideo.url, title: currentVideo.title })
    }).then(r => r.json()).then(data => {
        if (data.status === 'processing') {
            alert('Transcript is being generated — Kali will deliver it when ready.');
        }
    });
}

// Close modal on overlay click
document.getElementById('videoModal').addEventListener('click', function(e) {
    if (e.target === this) closeModal();
});

// Close on Escape
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeModal(); });

// Show empty state on load
document.getElementById('empty').style.display = 'block';
</script>

</body>
</html>
