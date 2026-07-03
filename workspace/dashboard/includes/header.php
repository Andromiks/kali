<?php
/**
 * Shared Header - Navigation, Presence Bar, Model Display
 * All pages include this for consistent layout
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/version.php';

$current_page = basename($_SERVER['PHP_SELF'], '.php');
$current_datetime = getCurrentDateTime();
$current_model = getCurrentModel();
$presence = getKaliPresenceData();

// Load settings once for the header (used by the greeting + tip badge below).
$_header_settings_file = __DIR__ . '/../settings.json';
$_header_settings = file_exists($_header_settings_file)
    ? (json_decode(file_get_contents($_header_settings_file), true) ?: [])
    : [];

// User greeting — prefer the logged-in user's display name (auth.db),
// fall back to settings.json user.display_name (set by setup wizard),
// fall back to "Master" only if neither exists.
$_user_greeting = '';
if (function_exists('getCurrentUser')) {
    $_cu = getCurrentUser();
    if ($_cu && !empty($_cu['display_name'])) {
        $_user_greeting = $_cu['display_name'];
    } elseif ($_cu && !empty($_cu['username'])) {
        $_user_greeting = $_cu['username'];
    }
}
if ($_user_greeting === '') {
    $_user_greeting = trim((string)($_header_settings['user']['display_name'] ?? '')) ?: 'Master';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title><?php echo $page_title ?? 'Kali Dashboard'; ?></title>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</head>
<body>
    <div class="container">
        <!-- TOP BAR: Model + DateTime + User -->
        <div class="topbar">
            <div class="topbar-left">
                <span class="model-badge" id="modelBadge" title="Current AI Model">
                    <span class="model-dot"></span>
                    <span id="modelName"><?php echo htmlspecialchars($current_model); ?></span>
                </span>
                <div class="dash-search" title="Search the dashboard (⌘ /)">
                    <span class="dash-search-icon">🔍</span>
                    <input type="text" id="dashSearchInput" placeholder="Search dashboard…" autocomplete="off" spellcheck="false">
                    <kbd class="dash-search-kbd">/</kbd>
                </div>
            </div>
            <div class="topbar-right">
                <button type="button" class="tip-badge" id="kaliTipBadge" title="Get a quick tip from Kali">
                    <span class="tip-badge-bulb">💡</span>
                    <span class="tip-badge-label">Tip</span>
                </button>
                <span class="presence-badge" id="kaliStatusBadge" style="background: <?php echo $presence['color']; ?>20; color: <?php echo $presence['color']; ?>; border: 1px solid <?php echo $presence['color']; ?>40;">
                    <span class="presence-pulse-mini" id="kaliPulse"><?php echo $presence['pulse']; ?></span>
                    <?php echo $presence['status']; ?>
                </span>
                <span class="presence-badge" style="background: rgba(0,212,255,0.1); color: #00d4ff; border: 1px solid rgba(0,212,255,0.25);">
                    <span id="kaliMemories"><?php echo number_format($presence['messages_count']); ?></span> memories
                </span>
                <span class="presence-badge" style="background: rgba(255,193,7,0.1); color: #ffc107; border: 1px solid rgba(255,193,7,0.25);">
                    <span id="kaliMood"><?php echo htmlspecialchars($presence['mood']); ?></span>
                </span>
                <span class="topbar-datetime" id="topbarDatetime"><?php echo $current_datetime; ?></span>
                <span class="topbar-version" id="globalVersion" style="font-size: 0.7rem; color: var(--text-muted); opacity: 0.7; cursor: pointer; transition: opacity .15s;" title="Click for what's new — built by Andromiks" onmouseover="this.style.opacity='1'" onmouseout="this.style.opacity='0.7'"><?= htmlspecialchars(KALI_VERSION_DISPLAY, ENT_QUOTES) ?></span>
                <a href="help.php" class="topbar-help" title="Help &amp; getting started" style="font-size: 0.85rem; color: var(--text-muted); text-decoration: none; padding: 4px 8px; border-radius: 6px; transition: all .15s;" onmouseover="this.style.color='#00d4ff';this.style.background='rgba(0,212,255,0.08)'" onmouseout="this.style.color='var(--text-muted)';this.style.background='transparent'">❓ Help</a>
                <span class="topbar-user">Welcome, <strong><?= htmlspecialchars($_user_greeting) ?></strong></span>
                <a href="logout.php" class="topbar-logout">Logout</a>
            </div>
        </div>

        <!-- NAVIGATION -->
        <nav class="navbar">
            <a href="kali_home.php" class="nav-item <?php echo in_array($current_page, ['kali_home', 'dashboard']) ? 'active' : ''; ?>" title="Home">
                <span class="nav-icon">🏠</span> Home
            </a>
            <a href="kali_mirror.php" class="nav-item <?php echo $current_page === 'kali_mirror' ? 'active' : ''; ?>">
                <span class="nav-icon">🪞</span> Kali
            </a>
            <a href="kali_mind.php" class="nav-item <?php echo $current_page === 'kali_mind' ? 'active' : ''; ?>">
                <span class="nav-icon">🧠</span> Mind
            </a>
            <a href="chat_window.php" class="nav-item <?php echo in_array($current_page, ['chat', 'chat2', 'chat_window']) ? 'active' : ''; ?>" id="navChat">
                <span class="nav-icon">💬</span> Chat
                <span class="chat-unread-badge" id="chatUnreadBadge" style="display:none;"></span>
            </a>
            <a href="calendar.php" class="nav-item <?php echo $current_page === 'calendar' ? 'active' : ''; ?>">
                <span class="nav-icon">📅</span> Calendar
            </a>
            <a href="cron.php" class="nav-item <?php echo $current_page === 'cron' ? 'active' : ''; ?>">
                <span class="nav-icon">🕐</span> Cron Jobs
            </a>
            <a href="contacts.php" class="nav-item <?php echo $current_page === 'contacts' ? 'active' : ''; ?>">
                <span class="nav-icon">👥</span> Contacts
            </a>
            <a href="knowledge.php" class="nav-item <?php echo $current_page === 'knowledge' ? 'active' : ''; ?>">
                <span class="nav-icon">📚</span> Knowledge
            </a>
            <a href="gallery.php" class="nav-item <?php echo $current_page === 'gallery' ? 'active' : ''; ?>">
                <span class="nav-icon">🖼️</span> Gallery
            </a>
            <a href="email.php" class="nav-item <?php echo $current_page === 'email' ? 'active' : ''; ?>">
                <span class="nav-icon">📧</span> Email
            </a>
            <a href="kali_dev.php" class="nav-item <?php echo $current_page === 'kali_dev' ? 'active' : ''; ?>">
                <span class="nav-icon">🖥️</span> Dev
            </a>
            <a href="coding.php" class="nav-item <?php echo $current_page === 'coding' ? 'active' : ''; ?>">
                <span class="nav-icon">💻</span> Coder
            </a>
            <a href="widgets.php" class="nav-item <?php echo $current_page === 'widgets' ? 'active' : ''; ?>">
                <span class="nav-icon">🪟</span> Widgets
            </a>
            <a href="settings.php" class="nav-item <?php echo $current_page === 'settings' ? 'active' : ''; ?>">
                <span class="nav-icon">⚙️</span> Settings
            </a>
            <a href="health.php" class="nav-item <?php echo $current_page === 'health' ? 'active' : ''; ?>">
                <span class="nav-icon">🩺</span> Health
            </a>
        </nav>

        <!-- PAGE CONTENT START -->
        <div class="page-content">

<style>
.nav-item { position: relative; }
.chat-unread-badge {
    position: absolute;
    top: 4px;
    right: 4px;
    min-width: 18px;
    height: 18px;
    padding: 0 5px;
    border-radius: 9px;
    background: #ff4444;
    color: #fff;
    font-size: 0.7rem;
    font-weight: 700;
    line-height: 18px;
    text-align: center;
    animation: badgePulse 2s ease-in-out infinite;
    pointer-events: none;
    z-index: 10;
}
@keyframes badgePulse {
    0%, 100% { transform: scale(1); box-shadow: 0 0 0 0 rgba(255,68,68,0.5); }
    50% { transform: scale(1.1); box-shadow: 0 0 8px 2px rgba(255,68,68,0.3); }
}

/* ─── Dashboard search bar ───────────────────────────────────── */
.dash-search {
    position: relative;
    display: flex; align-items: center;
    background: rgba(255,255,255,0.04);
    border: 1px solid rgba(255,255,255,0.08);
    border-radius: 10px;
    padding: 0 10px;
    transition: all 0.2s;
    min-width: 240px;
    max-width: 360px;
}
.dash-search:hover, .dash-search:focus-within {
    border-color: rgba(0,212,255,0.4);
    background: rgba(0,212,255,0.04);
    box-shadow: 0 0 0 3px rgba(0,212,255,0.08);
}
.dash-search-icon { font-size: 0.9rem; opacity: 0.7; margin-right: 6px; }
.dash-search input {
    flex: 1;
    background: transparent;
    border: none; outline: none;
    color: var(--text-primary, #e6edf7);
    font-size: 0.85rem;
    padding: 7px 0;
    font-family: inherit;
}
.dash-search input::placeholder { color: var(--text-muted, #94a3b8); opacity: 0.7; }
.dash-search-kbd {
    font-family: 'JetBrains Mono', monospace;
    font-size: 0.7rem;
    color: var(--text-muted, #94a3b8);
    background: rgba(255,255,255,0.06);
    border: 1px solid rgba(255,255,255,0.1);
    border-radius: 5px;
    padding: 2px 7px;
    margin-left: 8px;
}
.dash-search:focus-within .dash-search-kbd { display: none; }

/* Dropdown results */
.dash-search-results {
    position: absolute;
    top: calc(100% + 8px); left: 0; right: 0;
    background: rgba(15, 18, 30, 0.98);
    backdrop-filter: blur(20px);
    border: 1px solid rgba(0,212,255,0.18);
    border-radius: 12px;
    box-shadow: 0 20px 60px rgba(0,0,0,0.5);
    max-height: 460px;
    overflow-y: auto;
    z-index: 1000;
    display: none;
}
.dash-search-results.show { display: block; }
.dsr-section {
    padding: 8px 14px 4px;
    font-family: 'JetBrains Mono', monospace;
    font-size: 0.65rem;
    color: var(--accent, #00d4ff);
    letter-spacing: 1.5px;
    text-transform: uppercase;
    opacity: 0.7;
    border-top: 1px solid rgba(255,255,255,0.04);
}
.dsr-section:first-child { border-top: 0; }
.dsr-item {
    display: flex; align-items: center; gap: 12px;
    padding: 10px 14px;
    color: var(--text-primary, #e6edf7);
    text-decoration: none;
    font-size: 0.86rem;
    cursor: pointer;
    transition: background 0.15s;
    border-left: 2px solid transparent;
}
.dsr-item:hover, .dsr-item.active {
    background: rgba(0,212,255,0.06);
    border-left-color: var(--accent, #00d4ff);
    text-decoration: none;
}
.dsr-icon { font-size: 1.05rem; flex-shrink: 0; width: 20px; text-align: center; }
.dsr-body { flex: 1; min-width: 0; }
.dsr-title { font-weight: 500; color: var(--text-primary, #e6edf7); }
.dsr-title mark { background: rgba(0,212,255,0.2); color: #00d4ff; padding: 0 2px; border-radius: 3px; }
.dsr-desc { font-size: 0.76rem; color: var(--text-muted, #94a3b8); margin-top: 2px; line-height: 1.4; }
.dsr-arrow { color: var(--text-muted, #94a3b8); opacity: 0.5; font-size: 0.85rem; }
.dsr-item:hover .dsr-arrow { opacity: 1; color: var(--accent, #00d4ff); }
.dsr-empty {
    padding: 24px; text-align: center;
    color: var(--text-muted, #94a3b8);
    font-size: 0.85rem;
}
.dsr-empty .icon { font-size: 1.5rem; display: block; margin-bottom: 6px; opacity: 0.5; }

@media (max-width: 768px) {
    .dash-search { min-width: 160px; }
    .dash-search-kbd { display: none; }
}

/* ─── Kali Tip badge (topbar) ───────────────────────────────── */
.tip-badge {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 3px 11px;
    border-radius: 10px;
    font-size: 0.72rem;
    font-weight: 600;
    line-height: 1;
    cursor: pointer;
    color: #7fd4ff;
    background: rgba(0, 212, 255, 0.08);
    border: 1px solid rgba(0, 212, 255, 0.25);
    font-family: inherit;
    transition: all .18s ease;
    white-space: nowrap;
}
.tip-badge:hover {
    color: #aee8ff;
    background: rgba(0, 212, 255, 0.16);
    border-color: rgba(0, 212, 255, 0.5);
    transform: translateY(-1px);
    box-shadow: 0 0 0 3px rgba(0, 212, 255, 0.08);
}
.tip-badge:active { transform: translateY(0) scale(0.97); }
.tip-badge.is-busy { opacity: 0.6; pointer-events: none; }
.tip-badge-bulb {
    font-size: 0.85rem;
    animation: tipBulbBob 3.2s ease-in-out infinite;
}
@keyframes tipBulbBob {
    0%, 100% { transform: translateY(0); }
    50%      { transform: translateY(-2px); }
}
@media (prefers-reduced-motion: reduce) {
    .tip-badge-bulb { animation: none; }
}
@media (max-width: 768px) {
    .tip-badge-label { display: none; }
}
</style>

<script>
// ── Kali Tip badge — context-aware coaching popup (shared topbar) ──
(function() {
    const badge = document.getElementById('kaliTipBadge');
    if (!badge) return;

    const AI_NAME = <?php echo json_encode(trim((string)($_header_settings['ai_name'] ?? '')) ?: 'Kali'); ?>;
    const CUR_MODEL  = <?php echo json_encode((string)$current_model); ?>;
    const CUR_SOURCE = <?php echo json_encode((string)($_header_settings['default_source'] ?? 'host')); ?>;

    const esc = (s) => String(s == null ? '' : s)
        .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
        .replace(/"/g,'&quot;').replace(/'/g,'&#39;');

    const SW = {
        background: '#0a0f1a',
        color: '#e6edf7',
        confirmButtonColor: '#00d4ff',
        cancelButtonColor: '#374151',
        customClass: { popup: 'kali-swal-popup' },
    };

    let busy = false;
    async function showTip() {
        if (busy || typeof Swal === 'undefined') return;
        busy = true;
        badge.classList.add('is-busy');

        Swal.fire({
            ...SW,
            html: `
              <div style="text-align:center; padding:6px 4px;">
                <div style="width:54px;height:54px;margin:0 auto 14px;border-radius:50%;
                  background:radial-gradient(circle at 38% 35%, #d0eeff, #7ac8f5 40%, #3a8fd6 75%, #1a4d8c);
                  box-shadow:0 0 24px #7ac8f5aa, 0 0 48px #3a8fd655;
                  animation:tipSpin 1.4s ease-in-out infinite;"></div>
                <div style="font-size:14px; color:#94a3b8;">${esc(AI_NAME)} is thinking of a tip…</div>
              </div>
              <style>@keyframes tipSpin{0%,100%{transform:scale(1);opacity:.85}50%{transform:scale(1.12);opacity:1}}</style>`,
            showConfirmButton: false,
            allowOutsideClick: true,
        });

        let data = null;
        try {
            const r = await fetch('api/kali_coach.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ recent: [], model: CUR_MODEL, source: CUR_SOURCE }),
            });
            data = await r.json();
        } catch (e) { data = null; }

        busy = false;
        badge.classList.remove('is-busy');

        const tip = (data && data.tip) ? data.tip
            : `I couldn't reach my brain just now, but here's a freebie: I can build widgets, remember our chats, scan your network, and learn your style. Poke around — and if you don't like how I respond, tell me. I adapt to you.`;
        const online = !!(data && data.online);

        const statusBadge = online
            ? `<span style="font-size:10.5px; color:#6ee7b7; border:1px solid rgba(110,231,183,.3); background:rgba(110,231,183,.08); padding:2px 7px; border-radius:999px;">● live from ${esc(AI_NAME)}</span>`
            : `<span style="font-size:10.5px; color:#fbbf24; border:1px solid rgba(251,191,36,.3); background:rgba(251,191,36,.08); padding:2px 7px; border-radius:999px;" title="No model reachable — showing a built-in tip">○ offline tip</span>`;

        Swal.fire({
            ...SW,
            width: 440,
            html: `
              <div style="text-align:left;">
                <div style="display:flex; align-items:center; gap:10px; margin-bottom:12px;">
                  <div style="width:38px;height:38px;border-radius:50%;flex-shrink:0;
                    background:radial-gradient(circle at 38% 35%, #d0eeff, #7ac8f5 40%, #3a8fd6 75%, #1a4d8c);
                    box-shadow:0 0 16px #7ac8f5aa;"></div>
                  <div style="flex:1;">
                    <div style="font-size:14.5px; font-weight:700; color:#e6edf7; letter-spacing:.2px;">${esc(AI_NAME)}'s tip</div>
                    <div style="margin-top:2px;">${statusBadge}</div>
                  </div>
                </div>
                <div style="font-size:14px; line-height:1.62; color:#dbe4f0;">${esc(tip)}</div>
              </div>`,
            showCancelButton: true,
            confirmButtonText: '💬 Open chat',
            cancelButtonText: 'Got it',
            reverseButtons: true,
            focusConfirm: false,
        }).then((res) => {
            if (res.isConfirmed) window.location.href = 'chat_window.php';
        });
    }

    badge.addEventListener('click', showTip);
})();
</script>

<script>
// ── Dashboard search — searches pages, settings tabs, and key features ──
(function() {
    const input = document.getElementById('dashSearchInput');
    if (!input) return;

    // Build a search index. Each entry: { title, desc, url, icon, category, keywords }
    const INDEX = [
        // ── Top-level pages ──
        { title: 'Home',         desc: 'Dashboard overview',                   url: 'kali_home.php',      icon: '🏠', category: 'Pages',    keywords: 'home dashboard overview status' },
        { title: 'Kali',         desc: 'Mirror — what Kali is doing right now', url: 'kali_mirror.php',  icon: '🪞', category: 'Pages',    keywords: 'mirror status realtime' },
        { title: 'Mind',         desc: "Kali's thoughts, dreams, journal",      url: 'kali_mind.php',    icon: '🧠', category: 'Pages',    keywords: 'mind thoughts dreams journal self-model' },
        { title: 'Chat',         desc: 'Talk to Kali',                          url: 'chat_window.php',  icon: '💬', category: 'Pages',    keywords: 'chat talk conversation message' },
        { title: 'Calendar',     desc: 'Events and schedule',                   url: 'calendar.php',     icon: '📅', category: 'Pages',    keywords: 'calendar events schedule appointments' },
        { title: 'Cron Jobs',    desc: 'Scheduled tasks',                       url: 'cron.php',         icon: '🕐', category: 'Pages',    keywords: 'cron schedule jobs tasks recurring' },
        { title: 'Contacts',     desc: 'People and connections',                url: 'contacts.php',     icon: '👥', category: 'Pages',    keywords: 'contacts people address book' },
        { title: 'Knowledge',    desc: 'Documents and notes',                   url: 'knowledge.php',    icon: '📚', category: 'Pages',    keywords: 'knowledge docs notes papers files' },
        { title: 'Gallery',      desc: 'Generated images',                      url: 'gallery.php',      icon: '🖼️', category: 'Pages',    keywords: 'gallery images comfyui generated art' },
        { title: 'Email',        desc: 'Inbox and outbound',                    url: 'email.php',        icon: '📧', category: 'Pages',    keywords: 'email inbox imap smtp mail' },
        { title: 'Dev',          desc: 'Live transparency window',              url: 'kali_dev.php',     icon: '🖥️', category: 'Pages',    keywords: 'dev developer transparency debug logs' },
        { title: 'Coder',        desc: 'IDE inside the dashboard',              url: 'coding.php',       icon: '💻', category: 'Pages',    keywords: 'coder code ide editor monaco vscode programming' },
        { title: 'Widgets',      desc: 'Floating tools and apps',               url: 'widgets.php',      icon: '🪟', category: 'Pages',    keywords: 'widgets floating apps tools calculator' },
        { title: 'Settings',     desc: 'All configuration',                     url: 'settings.php',     icon: '⚙️', category: 'Pages',    keywords: 'settings config preferences' },
        { title: 'Health',       desc: 'System status and probes',              url: 'health.php',       icon: '🩺', category: 'Pages',    keywords: 'health status probes diagnostics' },

        // ── Settings tabs (deep links into specific configs) ──
        { title: 'Models',                desc: 'Default AI model and context window',   url: 'settings.php#models',          icon: '🧠', category: 'Settings', keywords: 'models default llm ollama context window' },
        { title: 'Personality',           desc: 'Tone, warmth, autonomy sliders',        url: 'settings.php#personality',     icon: '🎭', category: 'Settings', keywords: 'personality tone warmth style sliders character' },
        { title: 'Memory & Recall',       desc: 'Memory depth, FTS5, semantic search',   url: 'settings.php#memory',          icon: '🧬', category: 'Settings', keywords: 'memory recall fts5 semantic embeddings depth' },
        { title: 'Voice',                 desc: 'TTS, ASR, Piper, XTTS, Whisper',        url: 'settings.php#voice',           icon: '🎤', category: 'Settings', keywords: 'voice tts asr piper xtts whisper speech' },
        { title: 'Autonomy',              desc: 'Self-mod scope, plan approval',         url: 'settings.php#autonomy',        icon: '⚖️', category: 'Settings', keywords: 'autonomy autonomous self-mod scope approvals' },
        { title: 'Nervous System',        desc: 'Silence, threads, momentum, triage',    url: 'settings.php#nervous',         icon: '🧬', category: 'Settings', keywords: 'nervous silence triage threads momentum proactive' },
        { title: 'Image Generation',      desc: 'ComfyUI host and parameters',           url: 'settings.php#image',           icon: '🎨', category: 'Settings', keywords: 'image generation comfyui sdxl flux stable diffusion' },
        { title: 'Tools',                 desc: '@-mention tools and intents',           url: 'settings.php#tools',           icon: '🛠️', category: 'Settings', keywords: 'tools intent at mention osint trading news' },
        { title: 'Email Settings',        desc: 'IMAP, SMTP, monitoring',                url: 'settings.php#email',           icon: '📧', category: 'Settings', keywords: 'email imap smtp monitoring credentials' },
        { title: 'Storage',               desc: 'Backups, shared folders',               url: 'settings.php#storage',         icon: '💾', category: 'Settings', keywords: 'storage backup shared folders smb cifs' },
        { title: 'Face ID',               desc: 'Visual recognition',                    url: 'settings.php#face_id',         icon: '👤', category: 'Settings', keywords: 'face id visual recognition vision' },
        { title: 'Feature Flags',         desc: 'Master toggles for major features',     url: 'settings.php#feature_flags',   icon: '🚩', category: 'Settings', keywords: 'flags toggles features kill switch enable disable' },
        { title: 'Evolution',             desc: 'Self-improvement, dreams, goals',       url: 'settings.php#evolution',       icon: '🧪', category: 'Settings', keywords: 'evolution self-improvement metacognition dreams goals practice' },
        { title: 'Search & Web',          desc: 'SearXNG and search providers',          url: 'settings.php#search_web',      icon: '🔎', category: 'Settings', keywords: 'search web searxng brave google ddg' },
        { title: 'AI Providers',          desc: 'Ollama IPs, OpenAI, Claude, OpenRouter', url: 'settings.php#ai_providers',   icon: '🤖', category: 'Settings', keywords: 'ai providers ollama ip url openai anthropic claude openrouter api key' },
        { title: 'Messaging',             desc: 'Telegram, WhatsApp, Signal',            url: 'settings.php#messaging',       icon: '💬', category: 'Settings', keywords: 'messaging telegram whatsapp signal bot token' },
        { title: 'Services',              desc: 'SearXNG, ComfyUI, Whisper, embeddings', url: 'settings.php#services',        icon: '⚙️', category: 'Settings', keywords: 'services searxng comfyui whisper piper embeddings' },
        { title: 'Security',              desc: 'Firewall, lockdown, SSRF guard',        url: 'settings.php#security',        icon: '🛡️', category: 'Settings', keywords: 'security firewall lockdown ssrf shield guardian' },
        { title: 'Users',                 desc: 'Admin accounts, passwords',             url: 'settings.php#users',           icon: '👤', category: 'Settings', keywords: 'users accounts admin password' },

        // ── Quick actions ──
        { title: 'Change Ollama IP',      desc: 'Edit Base URL in AI Providers',         url: 'settings.php#ai_providers',    icon: '🌐', category: 'Quick',    keywords: 'change ollama ip url base address host machine' },
        { title: 'View Logs',             desc: 'Health page → recent probes',           url: 'health.php',                   icon: '📋', category: 'Quick',    keywords: 'logs probes errors diagnostics' },
        { title: 'Run Setup Wizard',      desc: 'Re-run onboarding (preview)',           url: 'welcome.php?force=1',          icon: '🧙', category: 'Quick',    keywords: 'setup wizard onboarding welcome restart reconfigure' },
        { title: 'New Chat Session',      desc: 'Start fresh conversation',              url: 'chat_window.php?new=1',        icon: '➕', category: 'Quick',    keywords: 'new chat session conversation start fresh' },
    ];

    const results = document.createElement('div');
    results.className = 'dash-search-results';
    input.parentElement.appendChild(results);

    let activeIndex = -1;
    let lastQuery = '';

    function escapeHtml(s) { return String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
    function highlight(text, q) {
        if (!q) return escapeHtml(text);
        const safe = escapeHtml(text);
        const re = new RegExp('(' + q.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'gi');
        return safe.replace(re, '<mark>$1</mark>');
    }

    function score(item, q) {
        const tl = item.title.toLowerCase();
        const ds = (item.desc || '').toLowerCase();
        const kw = (item.keywords || '').toLowerCase();
        if (tl === q) return 100;
        if (tl.startsWith(q)) return 80;
        if (tl.includes(q)) return 60;
        if (kw.includes(q)) return 40;
        if (ds.includes(q)) return 30;
        return 0;
    }

    function render(q) {
        if (!q.trim()) {
            results.classList.remove('show');
            results.innerHTML = '';
            return;
        }
        q = q.trim().toLowerCase();
        const matches = INDEX
            .map(item => ({ item, s: score(item, q) }))
            .filter(x => x.s > 0)
            .sort((a, b) => b.s - a.s)
            .slice(0, 18);

        if (matches.length === 0) {
            results.innerHTML = `<div class="dsr-empty"><span class="icon">🔍</span>No matches for "<strong>${escapeHtml(q)}</strong>"</div>`;
            results.classList.add('show');
            activeIndex = -1;
            return;
        }

        // Group by category in display order
        const grouped = {};
        matches.forEach(m => {
            (grouped[m.item.category] = grouped[m.item.category] || []).push(m.item);
        });

        let html = '';
        let idx = 0;
        for (const cat of Object.keys(grouped)) {
            html += `<div class="dsr-section">${escapeHtml(cat)}</div>`;
            for (const it of grouped[cat]) {
                html += `
                    <a href="${escapeHtml(it.url)}" class="dsr-item" data-idx="${idx++}">
                        <span class="dsr-icon">${it.icon}</span>
                        <span class="dsr-body">
                            <span class="dsr-title">${highlight(it.title, q)}</span>
                            <span class="dsr-desc">${escapeHtml(it.desc || '')}</span>
                        </span>
                        <span class="dsr-arrow">↵</span>
                    </a>
                `;
            }
        }
        results.innerHTML = html;
        results.classList.add('show');
        activeIndex = 0;
        updateActive();
    }

    function updateActive() {
        results.querySelectorAll('.dsr-item').forEach((el, i) => {
            el.classList.toggle('active', i === activeIndex);
            if (i === activeIndex) el.scrollIntoView({ block: 'nearest' });
        });
    }

    input.addEventListener('input', e => {
        if (e.target.value === lastQuery) return;
        lastQuery = e.target.value;
        render(e.target.value);
    });

    input.addEventListener('keydown', e => {
        const items = results.querySelectorAll('.dsr-item');
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            if (items.length === 0) return;
            activeIndex = (activeIndex + 1) % items.length;
            updateActive();
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            if (items.length === 0) return;
            activeIndex = (activeIndex - 1 + items.length) % items.length;
            updateActive();
        } else if (e.key === 'Enter') {
            e.preventDefault();
            if (activeIndex >= 0 && items[activeIndex]) {
                window.location.href = items[activeIndex].href;
            }
        } else if (e.key === 'Escape') {
            input.value = '';
            results.classList.remove('show');
            input.blur();
        }
    });

    // Close when clicking outside
    document.addEventListener('click', e => {
        if (!input.parentElement.contains(e.target)) {
            results.classList.remove('show');
        }
    });

    input.addEventListener('focus', () => {
        if (input.value.trim()) render(input.value);
    });

    // Global shortcut: "/" focuses the search bar from anywhere
    document.addEventListener('keydown', e => {
        if (e.key === '/' && !['INPUT','TEXTAREA'].includes(document.activeElement.tagName) && !document.activeElement.isContentEditable) {
            e.preventDefault();
            input.focus();
            input.select();
        }
        // Cmd/Ctrl+K — common command palette shortcut
        if ((e.metaKey || e.ctrlKey) && e.key === 'k') {
            e.preventDefault();
            input.focus();
            input.select();
        }
    });
})();
</script>

<script>
(function() {
    // Don't poll on the chat page itself — it handles its own updates
    const isChat = window.location.pathname.includes('chat_window.php');
    if (isChat) {
        // On chat page: mark messages as seen
        localStorage.setItem('kali_chat_last_seen', Math.floor(Date.now() / 1000).toString());
        return;
    }

    // First time ever? Initialize lastSeen to now so we don't show old messages as unread
    if (!localStorage.getItem('kali_chat_last_seen')) {
        localStorage.setItem('kali_chat_last_seen', Math.floor(Date.now() / 1000).toString());
    }

    function checkUnread() {
        const lastSeen = localStorage.getItem('kali_chat_last_seen') || '0';
        fetch('api/unread_messages.php?lastSeen=' + lastSeen)
            .then(r => r.json())
            .then(data => {
                const badge = document.getElementById('chatUnreadBadge');
                const navChat = document.getElementById('navChat');
                if (!badge) return;

                if (data.unread > 0) {
                    badge.textContent = data.unread;
                    badge.style.display = '';
                    // Update the chat link to go directly to the session with unread messages
                    if (data.session) {
                        navChat.href = 'chat_window.php';
                    }
                    // Update page title
                    if (!document.title.startsWith('(')) {
                        document.title = '(' + data.unread + ') ' + document.title;
                    }
                } else {
                    badge.style.display = 'none';
                    // Restore title
                    document.title = document.title.replace(/^\(\d+\)\s*/, '');
                }
            })
            .catch(() => {});
    }

    // Poll every 3 seconds
    checkUnread();
    setInterval(checkUnread, 3000);
})();
</script>

<script>
// Live datetime clock with seconds — updates every second
(function() {
    const el = document.getElementById('topbarDatetime');
    if (!el) return;
    const days = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
    const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    function tz(d) {
        try {
            return new Intl.DateTimeFormat('en-US', { timeZoneName: 'short' })
                .formatToParts(d).find(p => p.type === 'timeZoneName')?.value || '';
        } catch(e) { return ''; }
    }
    function pad(n) { return String(n).padStart(2, '0'); }
    function render() {
        const d = new Date();
        let h = d.getHours(), m = d.getMinutes(), s = d.getSeconds();
        const ap = h >= 12 ? 'PM' : 'AM';
        h = h % 12; if (h === 0) h = 12;
        const z = tz(d);
        el.textContent = `${days[d.getDay()]}, ${months[d.getMonth()]} ${d.getDate()}, ${d.getFullYear()} - ${pad(h)}:${pad(m)}:${pad(s)} ${ap}${z ? ' ' + z : ''}`;
    }
    render();
    setInterval(render, 1000);
})();
</script>

<?php include __DIR__ . '/whats_new_modal.php'; ?>
