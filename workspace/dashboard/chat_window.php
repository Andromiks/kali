<?php
/**
 * chat_window.php — Basic Mode dashboard
 *
 * Phase 2A. Reuses chat2.php backend endpoints for send/context/session
 * so we inherit memory, buildContext(), streaming, and persistence.
 *
 * URL: https://localhost:8443/chat_window.php
 *
 * @author Andromiks (https://github.com/Andromiks)
 * @project Kali — https://github.com/Andromiks/kali
 */
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
require_once 'config.php';
requireLogin();

// Shared presence data for the site-wide header strip
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/version.php';
$presence = getKaliPresenceData();
$current_datetime = getCurrentDateTime();
$current_model_hdr = getCurrentModel();

// Load settings so we can pre-render the right model + context
$settings_file = __DIR__ . '/settings.json';
$settings = file_exists($settings_file) ? (json_decode(file_get_contents($settings_file), true) ?: []) : [];
$default_model   = $settings['default_model']   ?? 'gemma3:27b';
// Sanitize: drop accidental JSON wrapping or "provider/" prefixes that break the header pill
if (is_string($default_model)) {
    $default_model = trim($default_model);
    if ((strpos($default_model, '{') === 0) || (strpos($default_model, '[') === 0)) {
        $tmp = json_decode($default_model, true);
        if (is_array($tmp)) {
            $default_model = $tmp['model'] ?? $tmp['name'] ?? $default_model;
        }
    }
    $default_model = trim($default_model, "\"' \t\r\n");
    $default_model = preg_replace('#^[a-z][a-z0-9_-]*/#i', '', $default_model);
}
$default_source  = $settings['default_source']  ?? 'host';
$context_size    = (int)($settings['context_size'] ?? 8192);
$performance     = $settings['performance_preset'] ?? ['max_tokens' => 2000, 'thinking' => 'off', 'label' => 'Quick'];
$thinking_default = ($performance['thinking'] ?? 'off') === 'on';

// Boot config for JS
$bootConfig = [
    'default_model'   => $default_model,
    'default_source'  => $default_source,
    'context_size'    => $context_size,
    'performance'     => $performance,
    'thinking'        => $thinking_default,
    'api_endpoint'    => 'chat2.php',
    'csrf'            => bin2hex(random_bytes(8)),
    // AI name: configurable per install, defaults to "Kali". The rename
    // modal pops once after the first successful chat exchange; after that
    // setup.named_ai is set true and we never ask again.
    'ai_name'         => trim((string)($settings['ai_name'] ?? 'Kali')) ?: 'Kali',
    'named_ai'        => !empty($settings['setup']['named_ai']),
];

// User greeting — prefer the logged-in user's display name (auth.db),
// fall back to settings.json user.display_name, then "Master" as last resort.
$_cw_user_greeting = '';
if (function_exists('getCurrentUser')) {
    $_cu = getCurrentUser();
    if ($_cu && !empty($_cu['display_name'])) {
        $_cw_user_greeting = $_cu['display_name'];
    } elseif ($_cu && !empty($_cu['username'])) {
        $_cw_user_greeting = $_cu['username'];
    }
}
if ($_cw_user_greeting === '') {
    $_cw_user_greeting = trim((string)($settings['user']['display_name'] ?? '')) ?: 'Master';
}

// Pre-load voice settings so we know if auto-TTS should be on
$voiceSettings = $settings['voice'] ?? ['engine' => 'piper', 'voice' => 'en_US-amy-medium', 'speed' => 1.0, 'auto_play' => false];
$bootConfig['voice'] = $voiceSettings;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Kali — Chat</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</head>
<body>

<style>
  /* ============================================================
     KALI — BASIC MODE THEME
     Anchor: calm, futuristic, glassmorphism, single accent
     ============================================================ */

  :root {
    /* Base palette */
    --bg-0:        #05080f;            /* page background (near-black navy) */
    --bg-1:        #0a0f1a;            /* panel base */
    --bg-2:        #0f1522;            /* elevated */
    --bg-3:        #141b2b;            /* input fields */
    --glass:       rgba(20, 28, 45, 0.55);
    --glass-bd:    rgba(0, 212, 255, 0.08);
    --glass-hi:    rgba(0, 212, 255, 0.16);

    /* Text */
    --fg-0:        #e6edf7;
    --fg-1:        #aab4c5;
    --fg-2:        #6b7588;
    --fg-3:        #4a5264;

    /* Accent — the Kali cyan */
    --accent:      #00d4ff;
    --accent-2:    #00a8cc;
    --accent-soft: rgba(0, 212, 255, 0.12);
    --accent-glow: rgba(0, 212, 255, 0.35);

    /* Semantic */
    --ok:          #3dd88e;
    --warn:        #f5b544;
    --bad:         #ff5e6c;
    --info:        #7aa2ff;

    /* Shape */
    --r-sm: 8px;
    --r-md: 12px;
    --r-lg: 16px;
    --r-xl: 20px;

    /* Shadow */
    --shadow-1: 0 1px 2px rgba(0,0,0,.4), 0 8px 24px rgba(0,0,0,.25);
    --shadow-glow: 0 0 0 1px rgba(0, 212, 255, 0.25), 0 0 24px rgba(0, 212, 255, 0.15);

    /* Motion */
    --ease: cubic-bezier(.4,.0,.2,1);
  }

  * { box-sizing: border-box; }
  html, body { height: 100%; margin: 0; }
  body {
    background:
      radial-gradient(1200px 800px at 12% -10%, rgba(0, 212, 255, 0.06), transparent 60%),
      radial-gradient(900px 600px at 110% 110%, rgba(122, 162, 255, 0.05), transparent 60%),
      var(--bg-0);
    color: var(--fg-0);
    font-family: 'Inter', ui-sans-serif, system-ui, -apple-system, sans-serif;
    font-size: 14px;
    line-height: 1.55;
    -webkit-font-smoothing: antialiased;
    letter-spacing: -0.005em;
    overflow: hidden;
  }

  /* ============================================================
     SITE HEADER STRIP (global — ALIVE / memories / datetime / user)
     ============================================================ */
  .sitebar {
    height: 40px;
    display: flex; align-items: center;
    padding: 0 18px;
    gap: 10px;
    background: rgba(5, 8, 15, 0.96);
    border-bottom: 1px solid var(--glass-bd);
    font-size: 12px;
    color: var(--fg-1);
    backdrop-filter: blur(18px);
    -webkit-backdrop-filter: blur(18px);
    z-index: 150;
    position: relative;
  }
  .sitebar-badge {
    display: inline-flex; align-items: center; gap: 7px;
    padding: 4px 11px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 600;
    letter-spacing: .02em;
  }
  .sitebar-badge.clickable {
    cursor: pointer;
    transition: filter .15s var(--ease), transform .1s var(--ease);
  }
  .sitebar-badge.clickable:hover { filter: brightness(1.2); transform: translateY(-1px); }
  .sitebar-badge.clickable:active { transform: translateY(0); }

  /* Header model badge — beats with token flow while Kali is generating */
  #modelBadge { transition: box-shadow .25s var(--ease), border-color .25s var(--ease), filter .2s var(--ease); }
  /* Soft ambient glow: connection open, generating tokens.
     This is intentionally subtle — no flashing. The svg spin alongside is
     the visible "in progress" cue. */
  #modelBadge.is-thinking {
    border-color: rgba(167, 139, 250, 0.55) !important;
    color: #c4b5fd !important;
    background: rgba(167, 139, 250, 0.10) !important;
    box-shadow:
      0 0 0 1px rgba(167, 139, 250, 0.22),
      0 0 8px 0 rgba(167, 139, 250, 0.30);
  }
  #modelBadge.is-thinking svg { animation: modelBadgeSpin 4.5s linear infinite; }
  /* Per-token brightness pulse intentionally disabled — was visually noisy
     during long streams. The ambient glow + spinning icon convey "active"
     without strobing. The .is-pulsing class is still set by JS for any
     future tooling that wants to observe stream activity. */
  @keyframes modelBadgeSpin {
    from { transform: rotate(0deg); }
    to   { transform: rotate(360deg); }
  }
  @media (prefers-reduced-motion: reduce) {
    #modelBadge.is-thinking svg { animation: none; }
  }
  .sitebar-datetime {
    color: var(--fg-2);
    font-family: 'JetBrains Mono', monospace;
    font-size: 11.5px;
    margin-left: 4px;
  }
  .sitebar-right {
    margin-left: auto;
    display: flex; align-items: center; gap: 12px;
  }
  .sitebar-user { color: var(--fg-1); font-size: 12px; }
  .sitebar-user strong { color: var(--accent); }
  .sitebar-logout {
    color: #ff8a94;
    text-decoration: none;
    font-size: 12px;
    padding: 3px 10px;
    border-radius: 6px;
    transition: all .15s var(--ease);
  }
  .sitebar-logout:hover {
    background: rgba(255,94,108,.12);
    color: #ffb2b8;
  }
  .sitebar-version {
    font-size: 10px; color: var(--fg-3); opacity: .6;
    font-family: 'JetBrains Mono', monospace;
  }
  .sitebar-home {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 4px 12px;
    border-radius: 999px;
    background: var(--accent-soft);
    border: 1px solid rgba(0, 212, 255, 0.25);
    color: var(--accent);
    font-size: 11.5px;
    font-weight: 600;
    text-decoration: none;
    transition: all .15s var(--ease);
  }
  .sitebar-home:hover {
    background: rgba(0, 212, 255, 0.18);
    transform: translateY(-1px);
    box-shadow: 0 0 12px rgba(0, 212, 255, 0.25);
  }

  /* Scrollbar */
  *::-webkit-scrollbar { width: 8px; height: 8px; }
  *::-webkit-scrollbar-track { background: transparent; }
  *::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.18); border-radius: 4px; }
  *::-webkit-scrollbar-thumb:hover { background: rgba(255,255,255,0.30); }

  /* ============================================================
     APP GRID
     ============================================================ */
  .app {
    display: grid;
    grid-template-columns: 248px 1fr var(--right-w, 320px);
    grid-template-rows: 1fr 34px;
    height: calc(100vh - 40px);
    gap: 0;
  }
  .app.right-collapsed {
    --right-w: 48px;
  }

  /* ============================================================
     SIDEBAR (left)
     ============================================================ */
  .sidebar {
    grid-row: 1 / 2;
    background: linear-gradient(180deg, rgba(10,15,26,0.9), rgba(10,15,26,0.75));
    border-right: 1px solid var(--glass-bd);
    display: flex;
    flex-direction: column;
    padding: 18px 14px 14px;
    overflow: hidden;
  }
  .brand {
    display: flex; align-items: center; gap: 12px;
    padding: 6px 8px 18px;
  }
  .brand-logo {
    width: 40px; height: 40px;
    border-radius: var(--r-md);
    background: linear-gradient(135deg, #00d4ff 0%, #0078a3 100%);
    display: grid; place-items: center;
    font-weight: 700; font-size: 20px; color: #04141a;
    box-shadow: 0 0 0 1px rgba(0,212,255,.2), 0 6px 18px rgba(0,212,255,.18);
    position: relative;
  }
  .brand-logo::after {
    content: '';
    position: absolute; inset: -2px;
    border-radius: var(--r-md);
    background: conic-gradient(from 0deg, transparent, rgba(0,212,255,.5), transparent 40%);
    animation: rotate 8s linear infinite;
    z-index: -1; opacity: .4;
  }
  @keyframes rotate { to { transform: rotate(360deg); } }
  .brand-name {
    font-weight: 700; font-size: 20px; letter-spacing: .08em;
    color: var(--fg-0);
  }
  .brand-sub {
    font-size: 10.5px; color: var(--fg-2);
    letter-spacing: .12em; text-transform: uppercase;
    margin-top: 2px;
  }

  .nav {
    display: flex; flex-direction: column; gap: 2px;
    margin-bottom: auto;
  }
  .nav-item {
    display: flex; align-items: center; gap: 12px;
    padding: 9px 12px;
    border-radius: var(--r-sm);
    color: var(--fg-1);
    cursor: pointer;
    font-size: 13.5px;
    font-weight: 500;
    transition: all .18s var(--ease);
    user-select: none;
  }
  .nav-item:hover {
    background: rgba(255,255,255,0.03);
    color: var(--fg-0);
  }
  .nav-item.active {
    background: var(--accent-soft);
    color: var(--accent);
    box-shadow: inset 0 0 0 1px rgba(0, 212, 255, 0.2);
  }
  .nav-item .ico { width: 16px; height: 16px; stroke-width: 1.8; flex-shrink: 0; }

  .side-section {
    margin-top: 16px;
    padding-top: 14px;
    border-top: 1px solid var(--glass-bd);
  }
  .side-label {
    font-size: 10px; font-weight: 600;
    letter-spacing: .14em; text-transform: uppercase;
    color: var(--fg-2);
    padding: 0 8px 8px;
  }

  .session-card {
    background: var(--glass);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-md);
    padding: 10px 12px;
    display: flex; align-items: center; justify-content: space-between;
    gap: 8px;
    cursor: pointer;
    transition: all .18s var(--ease);
  }
  .session-card:hover { border-color: var(--glass-hi); }
  .session-card .dot { width: 6px; height: 6px; border-radius: 50%; background: var(--accent); box-shadow: 0 0 8px var(--accent-glow); }
  .session-card .nm { font-size: 13px; color: var(--fg-0); font-weight: 500; }
  .session-card .ca { color: var(--fg-2); font-size: 11px; }

  .sys-row {
    display: flex; align-items: center; gap: 10px;
    padding: 8px 8px;
    border-radius: var(--r-sm);
  }
  .sys-row .ico {
    width: 18px; height: 18px;
    color: var(--accent);
    flex-shrink: 0;
  }
  .sys-row .meta { flex: 1; min-width: 0; }
  .sys-row .ttl { font-size: 12.5px; color: var(--fg-0); font-weight: 500; line-height: 1.3; }
  .sys-row .sub { font-size: 10.5px; color: var(--fg-2); font-family: 'JetBrains Mono', monospace; }
  .sys-row .led {
    width: 8px; height: 8px; border-radius: 50%;
    background: var(--ok);
    box-shadow: 0 0 6px rgba(61,216,142,.5);
    flex-shrink: 0;
  }
  .sys-row.warn .led { background: var(--warn); box-shadow: 0 0 6px rgba(245,181,68,.5); }

  .ops-line {
    margin-top: auto;
    padding: 10px 12px;
    border-radius: var(--r-md);
    background: rgba(61, 216, 142, 0.06);
    border: 1px solid rgba(61, 216, 142, 0.15);
    display: flex; align-items: center; gap: 10px;
    font-size: 12px;
    color: var(--ok);
  }
  .ops-line .led { width: 8px; height: 8px; border-radius: 50%; background: var(--ok); box-shadow: 0 0 8px rgba(61,216,142,.6); animation: pulse 2.4s var(--ease) infinite; }
  @keyframes pulse { 0%,100% { opacity: 1; } 50% { opacity: .4; } }

  /* ============================================================
     MAIN (center)
     ============================================================ */
  .main {
    grid-row: 1 / 2;
    display: flex;
    flex-direction: column;
    min-width: 0;
    min-height: 0;
    overflow: hidden;
    background: transparent;
    position: relative;
  }
  .main > .topbar       { flex: 0 0 56px; }
  .main > .search-strip { flex: 0 0 auto; }
  .main > .stream       { flex: 1 1 auto; min-height: 0; }
  .main > .composer-wrap{ flex: 0 0 auto; }

  /* Session search strip (hidden by default) */
  .search-strip {
    display: none;
    align-items: center;
    gap: 8px;
    padding: 8px 16px;
    background: rgba(0, 212, 255, 0.04);
    border-bottom: 1px solid var(--glass-bd);
  }
  .search-strip.open { display: flex; animation: slideDown .15s var(--ease); }
  @keyframes slideDown { from { opacity:0; transform:translateY(-4px); } to { opacity:1; transform:translateY(0); } }
  .search-strip input {
    flex: 1;
    background: var(--bg-3);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-sm);
    color: var(--fg-0);
    font-family: inherit;
    font-size: 13px;
    padding: 6px 10px;
    outline: none;
  }
  .search-strip input:focus { border-color: rgba(0,212,255,.3); }
  .search-count {
    font-family: 'JetBrains Mono', monospace;
    font-size: 11px;
    color: var(--fg-2);
    min-width: 48px;
    text-align: right;
  }

  /* Highlighted search hits */
  .search-hit {
    background: rgba(245, 181, 68, 0.25);
    color: var(--fg-0);
    border-radius: 2px;
    padding: 0 1px;
  }
  .search-hit.current {
    background: rgba(0, 212, 255, 0.4);
    box-shadow: 0 0 0 1px var(--accent);
  }

  /* top bar */
  .topbar {
    display: flex; align-items: center; gap: 10px;
    padding: 0 22px;
    border-bottom: 1px solid var(--glass-bd);
    background: rgba(10,15,26,0.5);
    backdrop-filter: blur(14px);
    -webkit-backdrop-filter: blur(14px);
  }
  .pill {
    display: inline-flex; align-items: center; gap: 8px;
    padding: 7px 12px;
    border-radius: 999px;
    background: var(--glass);
    border: 1px solid var(--glass-bd);
    color: var(--fg-0);
    font-size: 12.5px;
    font-weight: 500;
    cursor: pointer;
    transition: all .18s var(--ease);
    user-select: none;
  }
  .pill:hover { border-color: var(--glass-hi); background: rgba(20,28,45,0.8); }
  .pill .ico { width: 14px; height: 14px; opacity: .8; }
  .pill .carat { width: 12px; height: 12px; opacity: .6; }
  /* Message count badge inside the session pill */
  .pill-badge {
    display: inline-grid; place-items: center;
    min-width: 20px; height: 18px; padding: 0 6px;
    border-radius: 999px;
    background: var(--accent-soft);
    color: var(--accent);
    border: 1px solid rgba(0, 212, 255, 0.28);
    font-size: 10.5px;
    font-weight: 700;
    font-family: 'JetBrains Mono', monospace;
    line-height: 1;
    letter-spacing: 0;
    transition: transform .18s var(--ease), background .18s var(--ease);
  }
  .pill-badge.flash {
    background: rgba(61, 216, 142, 0.18);
    color: var(--ok);
    border-color: rgba(61, 216, 142, 0.35);
    transform: scale(1.12);
  }
  /* Token total badge — purple tint, distinct from message count */
  .pill-badge.pill-tok-badge {
    background: rgba(167, 139, 250, 0.10);
    color: #c4b5fd;
    border-color: rgba(167, 139, 250, 0.32);
  }
  .pill-badge.pill-tok-badge.flash {
    background: rgba(167, 139, 250, 0.28);
    color: #ddd6fe;
    border-color: rgba(167, 139, 250, 0.55);
    transform: scale(1.12);
  }
  .topbar .spacer { flex: 1; }
  .icon-btn {
    width: 34px; height: 34px;
    display: grid; place-items: center;
    border-radius: var(--r-sm);
    color: var(--fg-1);
    cursor: pointer;
    transition: all .15s var(--ease);
    background: transparent; border: none;
  }
  .icon-btn:hover { background: rgba(255,255,255,.05); color: var(--fg-0); }
  .btn-primary {
    display: inline-flex; align-items: center; gap: 7px;
    padding: 7px 14px;
    border-radius: var(--r-sm);
    background: var(--accent-soft);
    color: var(--accent);
    border: 1px solid rgba(0, 212, 255, 0.22);
    font-size: 12.5px; font-weight: 600;
    cursor: pointer;
    transition: all .18s var(--ease);
  }
  .btn-primary:hover { background: rgba(0, 212, 255, 0.18); box-shadow: 0 0 18px rgba(0,212,255,.12); }
  .btn-primary .ico { width: 14px; height: 14px; }

  /* chat stream */
  .stream {
    /* Containment: isolate layout/paint so typing in the composer doesn't
       force the browser to reflow hundreds of message bubbles. This is the
       #1 typing-latency fix on long sessions — without it, every keystroke
       triggered a full-page reflow that could cost 200+ms per stroke on
       large DOMs, measured as a 27-second INP on 100+ message sessions. */
    contain: content;
    min-height: 0;
    overflow-y: auto;
    padding: 28px 32px 20px;
    scroll-behavior: auto;
    position: relative;
  }

  /* Floating "scroll to bottom" button — centered horizontally in the chat column */
  .scroll-bottom-btn {
    position: absolute;
    bottom: 96px;
    left: 50%;
    transform: translateX(-50%) translateY(8px) scale(.9);
    width: 36px; height: 36px;
    display: grid; place-items: center;
    border-radius: 50%;
    background: rgba(10, 15, 26, 0.94);
    border: 1px solid rgba(0, 212, 255, 0.3);
    color: var(--accent);
    cursor: pointer;
    box-shadow: 0 6px 18px rgba(0,0,0,.4), 0 0 0 1px rgba(0,212,255,.1);
    backdrop-filter: blur(18px);
    opacity: 0;
    pointer-events: none;
    transition: opacity .2s var(--ease), transform .2s var(--ease), background .15s var(--ease);
    z-index: 60;
  }
  .scroll-bottom-btn.visible {
    opacity: 1;
    transform: translateX(-50%) translateY(0) scale(1);
    pointer-events: auto;
  }
  .scroll-bottom-btn:hover {
    background: var(--accent-soft);
    border-color: rgba(0, 212, 255, 0.5);
    transform: translateX(-50%) translateY(-1px) scale(1.05);
    box-shadow: 0 8px 24px rgba(0, 212, 255, 0.3);
  }
  .msg {
    /* Browser-native virtualization: off-screen bubbles skip layout + paint
       entirely until they scroll into view. contain-intrinsic-size gives the
       browser a placeholder size so scrollbar math stays stable. Together
       with the .stream `contain: content` rule above, this keeps typing
       snappy even with hundreds of messages. */
    content-visibility: auto;
    contain-intrinsic-size: 0 120px;
    display: grid;
    grid-template-columns: 34px 1fr;
    gap: 14px;
    margin-bottom: 26px;
    max-width: 880px;
  }
  .avatar {
    width: 34px; height: 34px;
    border-radius: var(--r-md);
    display: grid; place-items: center;
    font-weight: 700; font-size: 14px;
    flex-shrink: 0;
  }
  .avatar.user {
    background: rgba(122, 162, 255, 0.12);
    color: var(--info);
    border: 1px solid rgba(122,162,255,.2);
  }
  .avatar.kali {
    background: linear-gradient(135deg, rgba(0,212,255,.18), rgba(0,120,163,.22));
    color: var(--accent);
    border: 1px solid rgba(0,212,255,.3);
    box-shadow: 0 0 0 1px rgba(0,212,255,.08), 0 0 12px rgba(0,212,255,.15);
  }
  .bubble { min-width: 0; }

  /* User bubbles — subtle blue wash + left accent so Master's text
     is instantly distinguishable from Kali's cyan replies. */
  .msg[data-role="user"] .bubble {
    background: linear-gradient(180deg, rgba(122, 162, 255, 0.06), rgba(122, 162, 255, 0.025));
    border: 1px solid rgba(122, 162, 255, 0.12);
    border-left: 3px solid rgba(122, 162, 255, 0.45);
    border-radius: var(--r-md);
    padding: 10px 14px 8px;
  }
  .msg[data-role="user"] .bubble-head .name { color: var(--info); }
  .msg[data-role="user"] .bubble-body,
  .msg[data-role="user"] .bubble-body p {
    color: #dbe5fb;
  }
  .bubble-head {
    display: flex; align-items: center; gap: 8px;
    margin-bottom: 6px;
    font-size: 12px;
    color: var(--fg-2);
  }
  .bubble-head .name { color: var(--fg-0); font-weight: 600; font-size: 13px; }
  .bubble-head .sep { color: var(--fg-3); }
  .tag {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 2px 8px;
    border-radius: 999px;
    background: rgba(255,255,255,.03);
    border: 1px solid rgba(255,255,255,.06);
    font-size: 10.5px; color: var(--fg-1);
    font-family: 'JetBrains Mono', monospace;
  }
  .tag.accent {
    background: var(--accent-soft);
    border-color: rgba(0,212,255,.2);
    color: var(--accent);
  }
  .tag .led { width: 6px; height: 6px; border-radius: 50%; background: var(--accent); box-shadow: 0 0 6px var(--accent-glow); }

  .bubble-body {
    color: var(--fg-0);
    font-size: 14px;
    line-height: 1.6;
  }
  .bubble-body p { margin: 0 0 10px; }

  .bubble-card {
    margin-top: 12px;
    background: var(--glass);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-md);
    padding: 16px 18px;
    backdrop-filter: blur(10px);
    -webkit-backdrop-filter: blur(10px);
  }
  .tbl { width: 100%; border-collapse: collapse; font-size: 12.5px; }
  .tbl thead th {
    text-align: left;
    font-weight: 600;
    color: var(--fg-2);
    font-size: 10.5px;
    letter-spacing: .12em;
    text-transform: uppercase;
    padding: 8px 12px;
    border-bottom: 1px solid var(--glass-bd);
  }
  .tbl tbody td {
    padding: 10px 12px;
    border-bottom: 1px solid rgba(255,255,255,.03);
    color: var(--fg-0);
  }
  .tbl tbody tr:last-child td { border-bottom: none; }
  .tbl td.muted { color: var(--fg-1); }

  .why-card {
    margin-top: 14px;
    padding: 14px 16px;
    background: linear-gradient(135deg, rgba(0, 212, 255, 0.08), rgba(0, 212, 255, 0.02));
    border: 1px solid rgba(0,212,255,.15);
    border-radius: var(--r-md);
    display: grid; grid-template-columns: 28px 1fr; gap: 12px;
  }
  .why-card .spark {
    width: 28px; height: 28px;
    border-radius: var(--r-sm);
    background: var(--accent-soft);
    color: var(--accent);
    display: grid; place-items: center;
  }
  .why-card h4 { margin: 0 0 4px; font-size: 13px; color: var(--accent); font-weight: 600; }
  .why-card p { margin: 0; font-size: 13px; color: var(--fg-1); line-height: 1.55; }

  .followup { margin-top: 14px; color: var(--fg-1); font-size: 13.5px; }

  .msg-footer {
    display: flex; align-items: center; gap: 6px;
    margin-top: 10px;
    color: var(--fg-3);
  }

  /* Per-message action row (copy / speak / delete) */
  .msg-actions {
    display: flex; gap: 4px;
    margin-top: 8px;
    opacity: 0;
    transition: opacity .15s var(--ease);
  }
  .msg:hover .msg-actions { opacity: 1; }
  .msg-act {
    width: 26px; height: 26px;
    display: grid; place-items: center;
    border-radius: 6px;
    background: transparent;
    border: none;
    color: var(--fg-3);
    cursor: pointer;
    transition: all .12s var(--ease);
  }
  .msg-act:hover { color: var(--fg-0); background: rgba(255,255,255,.05); }
  .msg-act[data-act="delete"]:hover { color: #ff7a87; background: rgba(255,94,108,.08); }
  .msg-act[data-act="copy"].copied { color: var(--ok); }
  .msg-act[data-act="speak"].speaking {
    color: var(--accent);
    background: var(--accent-soft);
    box-shadow: 0 0 0 1px rgba(0,212,255,.3), 0 0 12px rgba(0,212,255,.25);
    animation: sendingPulse 1.8s var(--ease) infinite;
  }

  /* Follow-up quick-reply chips under Kali's bubble */
  .followup-chips {
    display: flex; flex-wrap: wrap; gap: 8px;
    margin-top: 14px;
    padding-top: 12px;
    border-top: 1px dashed rgba(0, 212, 255, 0.12);
  }
  .followup-chip {
    padding: 7px 14px;
    border-radius: 999px;
    background: var(--glass);
    border: 1px solid var(--glass-bd);
    color: var(--fg-0);
    font-family: inherit;
    font-size: 12.5px;
    cursor: pointer;
    transition: all .15s var(--ease);
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
  .followup-chip:hover {
    border-color: rgba(0, 212, 255, 0.35);
    background: rgba(0, 212, 255, 0.08);
    color: var(--accent);
    transform: translateY(-1px);
    box-shadow: 0 4px 12px rgba(0, 212, 255, 0.15);
  }
  .followup-chip:active { transform: translateY(0); }
  .mini-btn {
    width: 28px; height: 28px;
    display: grid; place-items: center;
    border-radius: var(--r-sm);
    background: transparent; border: none;
    color: var(--fg-3); cursor: pointer;
    transition: all .15s var(--ease);
  }
  .mini-btn:hover { color: var(--fg-0); background: rgba(255,255,255,.04); }
  .viewed {
    margin-left: auto;
    font-size: 11.5px; color: var(--fg-3);
    display: inline-flex; align-items: center; gap: 5px;
  }

  /* composer */
  .composer-wrap {
    padding: 14px 22px 16px;
    border-top: 1px solid var(--glass-bd);
    background: rgba(10,15,26,0.5);
    backdrop-filter: blur(14px);
    -webkit-backdrop-filter: blur(14px);
  }
  .composer {
    background: var(--bg-3);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-lg);
    padding: 12px 12px 8px;
    transition: border-color .18s var(--ease), box-shadow .18s var(--ease);
  }
  .composer:focus-within {
    border-color: rgba(0,212,255,.3);
    box-shadow: 0 0 0 3px rgba(0,212,255,.08);
  }
  .composer textarea {
    width: 100%;
    background: transparent;
    border: none;
    outline: none;
    resize: none;
    min-height: 22px; max-height: 180px;
    color: var(--fg-0);
    font-family: inherit;
    font-size: 14px;
    line-height: 1.5;
    padding: 4px 4px 8px;
  }
  .composer textarea::placeholder { color: var(--fg-2); }
  .composer-actions {
    display: flex; align-items: center; gap: 6px;
    padding-top: 6px;
  }
  .cb {
    width: 32px; height: 32px;
    display: grid; place-items: center;
    border-radius: var(--r-sm);
    color: var(--fg-1);
    background: transparent; border: none;
    cursor: pointer;
    transition: all .15s var(--ease);
  }
  .cb:hover { background: rgba(255,255,255,.05); color: var(--fg-0); }
  .cb .ico { width: 16px; height: 16px; }
  .tool-sel {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 6px 10px;
    border-radius: var(--r-sm);
    background: transparent;
    color: var(--fg-1);
    border: none;
    font-size: 12.5px;
    cursor: pointer;
    transition: all .15s var(--ease);
  }
  .tool-sel:hover { background: rgba(255,255,255,.04); color: var(--fg-0); }
  .send-hint {
    margin-left: auto;
    font-size: 11.5px; color: var(--fg-3);
    font-family: 'JetBrains Mono', monospace;
  }
  .send-btn {
    width: 34px; height: 34px;
    border-radius: var(--r-sm);
    background: linear-gradient(135deg, var(--accent), var(--accent-2));
    color: #04141a;
    border: none;
    display: grid; place-items: center;
    cursor: pointer;
    transition: all .18s var(--ease);
    box-shadow: 0 4px 14px rgba(0,212,255,.22);
  }
  .send-btn:hover { transform: translateY(-1px); box-shadow: 0 6px 20px rgba(0,212,255,.35); }
  .send-btn .ico { width: 16px; height: 16px; stroke-width: 2.2; }
  .send-btn.sending {
    background: linear-gradient(135deg, #ff5e6c, #cc3847);
    color: #fff;
    box-shadow: 0 4px 14px rgba(255, 94, 108, 0.4);
    animation: sendingPulse 1.6s var(--ease) infinite;
  }
  .send-btn.sending:hover {
    background: linear-gradient(135deg, #ff7a87, #e04a5a);
    box-shadow: 0 6px 22px rgba(255, 94, 108, 0.55);
  }
  @keyframes sendingPulse {
    0%, 100% { box-shadow: 0 4px 14px rgba(255, 94, 108, 0.4); }
    50%      { box-shadow: 0 4px 14px rgba(255, 94, 108, 0.7), 0 0 0 4px rgba(255, 94, 108, 0.15); }
  }

  /* ============================================================
     RIGHT PANEL
     ============================================================ */
  .right {
    grid-row: 1 / 2;
    background: linear-gradient(180deg, rgba(10,15,26,0.85), rgba(10,15,26,0.7));
    border-left: 1px solid var(--glass-bd);
    overflow-y: auto;
    padding: 14px 14px 22px;
    display: flex; flex-direction: column; gap: 14px;
  }

  .panel {
    background: var(--glass);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-md);
    padding: 12px 14px;
    backdrop-filter: blur(10px);
    -webkit-backdrop-filter: blur(10px);
  }
  .panel-head {
    display: flex; align-items: center; justify-content: space-between;
    margin-bottom: 10px;
  }
  .panel-title {
    display: inline-flex; align-items: center; gap: 8px;
    font-size: 13px; font-weight: 600; color: var(--fg-0);
  }
  .panel-title .led { width: 7px; height: 7px; border-radius: 50%; background: var(--accent); box-shadow: 0 0 8px var(--accent-glow); animation: pulse 2.4s var(--ease) infinite; }
  .panel-link { font-size: 11px; color: var(--accent); text-decoration: none; }

  .step-label {
    font-size: 10.5px; color: var(--fg-2);
    letter-spacing: .12em; text-transform: uppercase;
    margin: 4px 0 8px;
  }
  .steps { display: flex; flex-direction: column; gap: 6px; }
  .step {
    display: flex; align-items: center; gap: 10px;
    padding: 7px 8px;
    border-radius: var(--r-sm);
    font-size: 12.5px;
    color: var(--fg-1);
  }
  .step.done { color: var(--fg-1); }
  .step.active {
    background: var(--accent-soft);
    color: var(--accent);
  }
  .step .dot {
    width: 14px; height: 14px;
    border-radius: 50%;
    background: transparent;
    border: 1.5px solid var(--fg-3);
    display: grid; place-items: center;
    flex-shrink: 0;
  }
  .step.done .dot {
    background: var(--ok);
    border-color: var(--ok);
  }
  .step.done .dot::after {
    content: '';
    width: 6px; height: 3px;
    border-left: 1.5px solid #04141a;
    border-bottom: 1.5px solid #04141a;
    transform: rotate(-45deg) translate(1px, -1px);
  }
  .step.active .dot {
    border-color: var(--accent);
    box-shadow: 0 0 0 2px rgba(0,212,255,.12);
  }
  .step.active .dot::after {
    content: '';
    width: 6px; height: 6px;
    border-radius: 50%;
    background: var(--accent);
    box-shadow: 0 0 6px var(--accent-glow);
    animation: pulse 1.6s var(--ease) infinite;
  }

  .ctx-row {
    display: flex; align-items: center; gap: 10px;
    padding: 9px 6px;
    border-bottom: 1px solid rgba(255,255,255,.04);
  }
  .ctx-row:last-child { border-bottom: none; padding-bottom: 0; }
  .ctx-icon {
    width: 28px; height: 28px;
    border-radius: var(--r-sm);
    background: rgba(0,212,255,.08);
    color: var(--accent);
    display: grid; place-items: center;
    flex-shrink: 0;
  }
  .ctx-icon .ico { width: 14px; height: 14px; }
  .ctx-meta { flex: 1; min-width: 0; }
  .ctx-ttl { font-size: 12.5px; color: var(--fg-0); font-weight: 500; }
  .ctx-sub { font-size: 11px; color: var(--fg-2); }

  .mem-row {
    display: flex; align-items: center; gap: 10px;
    padding: 8px 4px;
  }
  .mem-icon {
    width: 26px; height: 26px;
    border-radius: var(--r-sm);
    background: rgba(255,255,255,.03);
    color: var(--fg-1);
    display: grid; place-items: center;
    flex-shrink: 0;
  }
  .mem-icon .ico { width: 13px; height: 13px; }
  .mem-meta { flex: 1; min-width: 0; }
  .mem-ttl { font-size: 12.5px; color: var(--fg-0); font-weight: 500; }
  .mem-sub { font-size: 11px; color: var(--fg-2); }
  .mem-row .led { width: 7px; height: 7px; border-radius: 50%; background: var(--ok); box-shadow: 0 0 6px rgba(61,216,142,.5); flex-shrink: 0; }

  .tool-row {
    display: flex; align-items: center; gap: 10px;
    padding: 10px 6px;
    border-top: 1px solid rgba(255,255,255,.04);
  }
  .tool-row:first-of-type { border-top: none; padding-top: 4px; }
  .tool-icon {
    width: 28px; height: 28px;
    border-radius: var(--r-sm);
    background: rgba(0,212,255,.08);
    color: var(--accent);
    display: grid; place-items: center;
    flex-shrink: 0;
  }
  .tool-icon .ico { width: 14px; height: 14px; }
  .tool-meta { flex: 1; min-width: 0; }
  .tool-ttl { font-size: 12.5px; color: var(--fg-0); font-weight: 500; }
  .tool-sub { font-size: 11px; color: var(--fg-2); }
  .tool-row .led { width: 7px; height: 7px; border-radius: 50%; background: var(--ok); box-shadow: 0 0 6px rgba(61,216,142,.5); flex-shrink: 0; }

  /* ============================================================
     BOTTOM STATUS BAR
     ============================================================ */
  .statusbar {
    grid-column: 1 / 4;
    grid-row: 2 / 3;
    display: flex; align-items: center;
    padding: 0 18px;
    border-top: 1px solid var(--glass-bd);
    background: rgba(5,8,15,0.8);
    backdrop-filter: blur(14px);
    -webkit-backdrop-filter: blur(14px);
    font-size: 11.5px;
    color: var(--fg-2);
    gap: 16px;
  }
  .sb-item { display: inline-flex; align-items: center; gap: 6px; }
  .sb-item .led { width: 6px; height: 6px; border-radius: 50%; background: var(--accent); box-shadow: 0 0 6px var(--accent-glow); }
  .sb-item .led.ok { background: var(--ok); box-shadow: 0 0 6px rgba(61,216,142,.5); }
  /* Help icon in the bottom-right of the status bar */
  .sb-help {
    background: transparent;
    border: 1px solid transparent;
    color: var(--fg-3);
    padding: 3px 6px;
    border-radius: 6px;
    cursor: pointer;
    transition: all .15s var(--ease);
    line-height: 0;
  }
  .sb-help:hover {
    color: var(--accent);
    background: rgba(0, 212, 255, 0.08);
    border-color: rgba(0, 212, 255, 0.25);
  }

  /* ─── Reusable instant tooltip — any element with data-hint="..." ───
     Pure CSS, no JS, appears in 120ms on hover. Default position: above. */
  [data-hint] { position: relative; }
  [data-hint]::before, [data-hint]::after {
    position: absolute;
    pointer-events: none;
    opacity: 0;
    transition: opacity .12s ease, transform .12s ease;
    z-index: 9999;
  }
  [data-hint]::before {
    content: attr(data-hint);
    bottom: calc(100% + 10px);
    left: 50%;
    transform: translateX(-50%) translateY(4px);
    background: rgba(10, 15, 26, 0.97);
    color: #e6edf7;
    border: 1px solid rgba(0, 212, 255, 0.30);
    border-radius: 8px;
    padding: 8px 12px;
    font-size: 12px;
    font-weight: 500;
    line-height: 1.45;
    font-family: 'Inter', -apple-system, sans-serif;
    white-space: pre-line;
    width: max-content;
    max-width: 320px;
    box-shadow: 0 12px 32px rgba(0, 0, 0, 0.6);
    text-align: left;
  }
  [data-hint]::after {
    content: '';
    bottom: calc(100% + 4px);
    left: 50%;
    transform: translateX(-50%) translateY(4px);
    border: 6px solid transparent;
    border-top-color: rgba(0, 212, 255, 0.30);
  }
  [data-hint]:hover::before, [data-hint]:hover::after,
  [data-hint]:focus::before, [data-hint]:focus::after {
    opacity: 1;
    transform: translateX(-50%) translateY(0);
  }
  /* Right-anchored variant — keeps the bubble on-screen for elements
     near the right edge (like footer status indicators). */
  [data-hint][data-hint-pos="top-right"]::before {
    left: auto; right: 0;
    transform: translateX(0) translateY(4px);
  }
  [data-hint][data-hint-pos="top-right"]::after {
    left: auto; right: 12px;
    transform: translateX(0) translateY(4px);
  }
  [data-hint][data-hint-pos="top-right"]:hover::before {
    transform: translateX(0) translateY(0);
  }
  [data-hint][data-hint-pos="top-right"]:hover::after {
    transform: translateX(0) translateY(0);
  }
  .sb-right { margin-left: auto; display: flex; align-items: center; gap: 16px; }

  /* responsive — hide right panel on narrow */
  @media (max-width: 1100px) {
    .app { grid-template-columns: 220px 1fr; }
    .right { display: none; }
    .statusbar { grid-column: 1 / 3; }
  }
  @media (max-width: 720px) {
    .app { grid-template-columns: 1fr; }
    .sidebar { display: none; }
    .statusbar { grid-column: 1 / 2; }
  }

  /* ============================================================
     WELCOME STATE
     ============================================================ */
  .welcome {
    display: flex; flex-direction: column; align-items: center;
    justify-content: flex-start;
    min-height: 100%;
    text-align: center;
    padding: 60px 20px 40px;
    color: var(--fg-1);
    position: relative;
  }

  /* Feature pillars — 4 cards laid out in corners around the welcome center */
  .welcome-pillars {
    width: 100%;
    max-width: 1100px;
    margin: 36px auto 0;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 14px;
    padding: 0 4px;
  }
  .welcome-pillar {
    text-align: left;
    padding: 18px 20px;
    background: linear-gradient(135deg, rgba(15, 18, 30, 0.5), rgba(15, 18, 30, 0.3));
    border: 1px solid rgba(255, 255, 255, 0.06);
    border-radius: 14px;
    transition: all .25s var(--ease);
    cursor: default;
  }
  .welcome-pillar:hover {
    border-color: rgba(0, 212, 255, 0.25);
    background: linear-gradient(135deg, rgba(0, 212, 255, 0.04), rgba(167, 139, 250, 0.03));
    transform: translateY(-2px);
  }
  .welcome-pillar-icon {
    font-size: 1.5rem;
    margin-bottom: 8px;
    line-height: 1;
    display: inline-block;
  }
  .welcome-pillar-title {
    font-size: 0.92rem;
    font-weight: 600;
    color: var(--fg-0);
    margin-bottom: 4px;
    letter-spacing: 0.2px;
  }
  .welcome-pillar-desc {
    font-size: 0.82rem;
    color: var(--fg-1);
    line-height: 1.5;
    opacity: 0.8;
  }
  .welcome-pillar-tag {
    display: inline-block;
    margin-top: 10px;
    padding: 2px 8px;
    background: rgba(0, 212, 255, 0.08);
    border: 1px solid rgba(0, 212, 255, 0.18);
    border-radius: 4px;
    font-size: 0.68rem;
    font-weight: 600;
    letter-spacing: 0.5px;
    text-transform: uppercase;
    color: #00d4ff;
    font-family: 'JetBrains Mono', ui-monospace, monospace;
  }
  .welcome-pillar-tag.purple { color: #a78bfa; background: rgba(167, 139, 250, 0.08); border-color: rgba(167, 139, 250, 0.18); }
  .welcome-pillar-tag.green  { color: #6ee7b7; background: rgba(110, 231, 183, 0.08); border-color: rgba(110, 231, 183, 0.18); }
  .welcome-pillar-tag.amber  { color: #fbbf24; background: rgba(251, 191, 36, 0.08); border-color: rgba(251, 191, 36, 0.18); }
  .welcome h1 {
    margin: 20px 0 8px;
    font-size: 28px;
    font-weight: 600;
    color: var(--fg-0);
    letter-spacing: -0.02em;
  }
  .welcome p {
    margin: 0 0 28px;
    font-size: 14.5px;
    color: var(--fg-1);
    max-width: 420px;
  }
  /* ───────────────────────────────────────────────────────────
     Welcome Core — sci-fi consciousness orb
     Three counter-rotating rings + glowing core + particle burst on hover
     ─────────────────────────────────────────────────────────── */
  .welcome-orb {
    position: relative;
    width: 280px;
    height: 280px;
    margin: 0 auto 16px;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    user-select: none;
    overflow: visible;
  }

  .welcome-orb-ring {
    position: absolute;
    top: 50%; left: 50%;
    border-radius: 50%;
    transform: translate(-50%, -50%);
    box-sizing: border-box;
  }
  .welcome-orb-ring.r-outer {
    width: 260px; height: 260px;
    border: 3px solid transparent;
    border-top-color: #7c5cbf;
    border-left-color: #7c5cbf;
    border-bottom-color: #3d2d6a;
    animation: orb-spin-1 8s linear infinite;
    box-shadow: 0 0 18px #7c5cbf44, inset 0 0 18px #7c5cbf22;
  }
  .welcome-orb-ring.r-mid {
    width: 200px; height: 200px;
    border: 2.5px solid transparent;
    border-top-color: #2aafd4;
    border-right-color: #2aafd4;
    border-left-color: #134a5e;
    animation: orb-spin-2 5s linear infinite;
    box-shadow: 0 0 14px #2aafd455, inset 0 0 14px #2aafd422;
  }
  .welcome-orb-ring.r-inner {
    width: 148px; height: 148px;
    border: 2px solid transparent;
    border-top-color: #4dd6c0;
    border-bottom-color: #4dd6c0;
    border-left-color: #1a5e54;
    animation: orb-spin-3 3.5s linear infinite;
    box-shadow: 0 0 12px #4dd6c055;
  }

  .welcome-orb-core {
    position: absolute;
    top: 50%; left: 50%;
    width: 76px; height: 76px;
    border-radius: 50%;
    transform: translate(-50%, -50%);
    background: radial-gradient(circle at 38% 35%, #d0eeff, #7ac8f5 40%, #3a8fd6 75%, #1a4d8c);
    box-shadow:
      0 0 30px #7ac8f5cc,
      0 0 60px #3a8fd655,
      0 0 100px #1a4d8c33;
    animation: orb-pulse 2.8s ease-in-out infinite;
    transition: box-shadow 0.3s, transform 0.3s;
    z-index: 5;
  }
  .welcome-orb-core-dot {
    position: absolute;
    top: 50%; left: 50%;
    width: 10px; height: 10px;
    border-radius: 50%;
    transform: translate(-50%, -50%);
    background: radial-gradient(circle, #e8ffe0, #90f070);
    box-shadow: 0 0 10px #90f070cc;
    animation: orb-dot-pulse 2.8s ease-in-out infinite;
  }

  .welcome-orb-particles {
    position: absolute;
    inset: 0;
    pointer-events: none;
    z-index: 4;
  }
  .welcome-orb-p {
    position: absolute;
    border-radius: 50%;
    opacity: 0.9;
    animation-timing-function: ease-out;
    animation-iteration-count: infinite;
    will-change: transform, opacity;
  }

  /* Hover — rings spin faster + brighter, core swells, particles burst out */
  .welcome-orb:hover .welcome-orb-ring.r-outer {
    animation-duration: 3s;
    border-top-color: #b48fff;
    border-left-color: #b48fff;
    box-shadow: 0 0 30px #b48fffaa, inset 0 0 25px #b48fff33;
  }
  .welcome-orb:hover .welcome-orb-ring.r-mid {
    animation-duration: 1.8s;
    border-top-color: #5de0ff;
    border-right-color: #5de0ff;
    box-shadow: 0 0 28px #5de0ffaa;
  }
  .welcome-orb:hover .welcome-orb-ring.r-inner {
    animation-duration: 1.2s;
    border-top-color: #7fffd8;
    border-bottom-color: #7fffd8;
    box-shadow: 0 0 22px #7fffd8aa;
  }
  .welcome-orb:hover .welcome-orb-core {
    box-shadow:
      0 0 50px #a0e0ffee,
      0 0 100px #5abcf8aa,
      0 0 160px #2a7acc55;
    transform: translate(-50%, -50%) scale(1.12);
  }

  @keyframes orb-spin-1 { to { transform: translate(-50%,-50%) rotate(360deg);  } }
  @keyframes orb-spin-2 { to { transform: translate(-50%,-50%) rotate(-360deg); } }
  @keyframes orb-spin-3 { to { transform: translate(-50%,-50%) rotate(360deg);  } }
  @keyframes orb-pulse {
    0%, 100% { box-shadow: 0 0 30px #7ac8f5cc, 0 0 60px #3a8fd655, 0 0 100px #1a4d8c33; }
    50%      { box-shadow: 0 0 45px #a0d8ffee, 0 0 80px #5abcf888, 0 0 130px #1a4d8c55; }
  }
  @keyframes orb-dot-pulse {
    0%, 100% { opacity: 0.7; transform: translate(-50%,-50%) scale(1);   }
    50%      { opacity: 1;   transform: translate(-50%,-50%) scale(1.4); }
  }
  @keyframes orb-float-up {
    0%   { transform: translateY(0)      scale(1);   opacity: 0.9; }
    100% { transform: translateY(-120px) scale(0.2); opacity: 0;   }
  }
  @keyframes orb-float-diag {
    0%   { transform: translate(0,0)        scale(1);   opacity: 0.9; }
    100% { transform: translate(80px,-90px) scale(0.1); opacity: 0;   }
  }
  @keyframes orb-float-left {
    0%   { transform: translate(0,0)         scale(1);   opacity: 0.8; }
    100% { transform: translate(-70px,-100px) scale(0.1); opacity: 0;   }
  }
  @media (prefers-reduced-motion: reduce) {
    .welcome-orb-ring,
    .welcome-orb-core,
    .welcome-orb-core-dot,
    .welcome-orb-p {
      animation: none !important;
    }
  }
  /* ─── End welcome orb ───────────────────────────────────── */
  .welcome-orb-hint {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    margin: -6px 0 22px;
    padding: 6px 14px;
    background: rgba(0, 212, 255, 0.06);
    border: 1px solid rgba(0, 212, 255, 0.2);
    border-radius: 999px;
    color: #7fd4ff;
    font-size: 12px;
    font-weight: 500;
    letter-spacing: 0.2px;
    cursor: pointer;
    transition: all .22s var(--ease);
    animation: orbHintBob 3.2s ease-in-out infinite;
  }
  .welcome-orb-hint:hover {
    background: rgba(0, 212, 255, 0.12);
    border-color: rgba(0, 212, 255, 0.4);
    color: #aee8ff;
    transform: translateY(-1px);
  }
  @keyframes orbHintBob {
    0%, 100% { transform: translateY(0); }
    50%      { transform: translateY(-3px); }
  }
  @media (prefers-reduced-motion: reduce) {
    .welcome-orb-hint { animation: none; }
  }
  .welcome-chips {
    display: flex; flex-wrap: wrap; gap: 8px; justify-content: center;
    max-width: 560px;
  }
  .chip {
    padding: 8px 14px;
    border-radius: 999px;
    background: var(--glass);
    border: 1px solid var(--glass-bd);
    color: var(--fg-1);
    font-size: 12.5px;
    cursor: pointer;
    transition: all .18s var(--ease);
    font-family: inherit;
  }
  .chip:hover {
    border-color: var(--glass-hi);
    color: var(--accent);
    background: rgba(0,212,255,.06);
  }

  /* Welcome — Recent Sessions grid */
  .welcome-recent {
    width: 100%;
    margin-top: 36px;
    padding: 0 8px;
  }
  .welcome-recent-label {
    font-size: 10.5px;
    font-weight: 600;
    letter-spacing: .14em;
    text-transform: uppercase;
    color: var(--fg-2);
    margin-bottom: 12px;
    text-align: left;
  }
  .welcome-recent-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 10px;
  }
  .welcome-recent-loading,
  .welcome-recent-empty {
    grid-column: 1 / -1;
    text-align: center;
    color: var(--fg-3);
    font-size: 12.5px;
    padding: 14px;
    font-style: italic;
  }
  .recent-card {
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: 12px 14px;
    background: var(--glass);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-md);
    cursor: pointer;
    transition: all .18s var(--ease);
    text-align: left;
    backdrop-filter: blur(10px);
    -webkit-backdrop-filter: blur(10px);
  }
  .recent-card:hover {
    border-color: rgba(0,212,255,.3);
    background: rgba(0,212,255,.04);
    transform: translateY(-1px);
    box-shadow: 0 6px 18px rgba(0,0,0,.3), 0 0 0 1px rgba(0,212,255,.1);
  }
  .recent-card-head {
    display: flex; align-items: center; gap: 6px;
    font-size: 10px;
    letter-spacing: .08em;
    text-transform: uppercase;
    font-weight: 600;
  }
  .recent-card-emj { font-size: 12px; line-height: 1; }
  .recent-card-proj {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
  .recent-card-ttl {
    font-size: 13px;
    color: var(--fg-0);
    font-weight: 500;
    line-height: 1.3;
    overflow: hidden;
    text-overflow: ellipsis;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
  }
  .recent-card-meta {
    font-size: 10.5px;
    color: var(--fg-2);
    font-family: 'JetBrains Mono', monospace;
  }

  /* Typing indicator for streaming message */
  .typing-dots {
    display: inline-flex; gap: 4px; padding: 6px 0;
  }
  .typing-dots span {
    width: 6px; height: 6px; border-radius: 50%;
    background: var(--accent);
    opacity: .4;
    animation: typing 1.2s var(--ease) infinite;
  }
  .typing-dots span:nth-child(2) { animation-delay: .15s; }
  .typing-dots span:nth-child(3) { animation-delay: .3s; }
  @keyframes typing {
    0%,60%,100% { opacity: .3; transform: translateY(0); }
    30% { opacity: 1; transform: translateY(-3px); }
  }

  /* Message markdown output */
  .bubble-body code {
    font-family: 'JetBrains Mono', monospace;
    font-size: 12.5px;
    background: rgba(0,212,255,.08);
    color: var(--accent);
    padding: 1px 6px;
    border-radius: 4px;
  }
  .bubble-body pre {
    background: var(--bg-2);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-md);
    padding: 12px 14px;
    overflow-x: auto;
    margin: 10px 0;
  }
  .bubble-body pre code {
    background: transparent;
    color: var(--fg-0);
    padding: 0;
  }
  .bubble-body ul, .bubble-body ol { margin: 6px 0 10px; padding-left: 22px; }
  .bubble-body li { margin: 2px 0; }
  .bubble-body strong { color: var(--fg-0); font-weight: 600; }
  .bubble-body em { color: var(--fg-1); }
  .bubble-body a { color: var(--accent); text-decoration: none; }
  .bubble-body a:hover { text-decoration: underline; }

  /* Inline images rendered by the markdown pipeline */
  .md-img {
    margin: 8px 0;
    display: inline-block;
    max-width: 100%;
  }
  .md-img img {
    max-width: 100%;
    max-height: 360px;
    border-radius: var(--r-md);
    border: 1px solid var(--glass-bd);
    cursor: pointer;
    display: block;
    transition: transform .15s var(--ease), box-shadow .15s var(--ease);
  }
  .md-img img:hover {
    transform: translateY(-1px);
    box-shadow: 0 8px 24px rgba(0,0,0,.5), 0 0 0 1px rgba(0,212,255,.2);
  }

  /* Video link Tab / Widget buttons */
  .vid-btns {
    display: inline-flex; gap: 4px; margin-left: 8px;
    vertical-align: middle;
  }
  .vid-btn {
    font-size: 10.5px;
    padding: 2px 8px;
    border-radius: 4px;
    border: 1px solid var(--glass-bd);
    background: rgba(255,255,255,.02);
    color: var(--fg-2);
    cursor: pointer;
    font-family: inherit;
    transition: all .12s var(--ease);
  }
  .vid-btn:hover { color: var(--fg-0); border-color: rgba(0,212,255,.3); }
  .vid-btn.vid-widget {
    border-color: rgba(0,212,255,.25);
    background: var(--accent-soft);
    color: var(--accent);
  }
  .vid-btn.vid-widget:hover { background: rgba(0,212,255,.18); }

  /* Tool execution block (shown when Kali runs commands) */
  .tool-exec {
    margin-top: 10px;
    background: var(--bg-2);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-sm);
    overflow: hidden;
  }
  .tool-exec-head {
    display: flex; align-items: center; gap: 8px;
    padding: 8px 12px;
    font-size: 11.5px;
    cursor: pointer;
    user-select: none;
    font-family: 'JetBrains Mono', monospace;
    transition: background .12s var(--ease);
  }
  .tool-exec-head:hover { background: rgba(255,255,255,.03); }
  .tool-exec-head .cmd-text {
    flex: 1; min-width: 0;
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
    color: var(--fg-0);
  }
  .tool-exec-head .cmd-status {
    font-size: 10.5px;
    color: var(--warn);
    white-space: nowrap;
    flex-shrink: 0;
  }
  .tool-exec-head .cmd-toggle {
    font-size: 10px;
    color: var(--fg-3);
    flex-shrink: 0;
    transition: transform .15s var(--ease);
  }
  .tool-exec.expanded .cmd-toggle { transform: rotate(90deg); }
  .tool-exec-head .led {
    width: 7px; height: 7px; border-radius: 50%;
    background: var(--warn);
    box-shadow: 0 0 6px rgba(245,181,68,.5);
    animation: pulse 1.2s var(--ease) infinite;
    flex-shrink: 0;
  }
  .tool-exec-head .led.done {
    background: var(--ok);
    box-shadow: 0 0 6px rgba(61,216,142,.5);
    animation: none;
  }
  .tool-exec pre {
    margin: 0;
    padding: 10px 14px;
    font-family: 'JetBrains Mono', monospace;
    font-size: 11px;
    line-height: 1.5;
    color: var(--fg-1);
    background: rgba(0,0,0,.2);
    max-height: 200px;
    overflow: auto;
    white-space: pre-wrap;
    word-break: break-all;
    /* Collapsed by default — hidden until .expanded is added */
    display: none;
  }
  .tool-exec.expanded pre { display: block; }
  .err-banner {
    margin: 10px 0;
    padding: 10px 14px;
    background: rgba(255,94,108,.08);
    border: 1px solid rgba(255,94,108,.2);
    border-radius: var(--r-sm);
    color: #ffb2b8;
    font-size: 12.5px;
  }

  /* ============================================================
     POPOVERS (model picker, session picker, tools)
     ============================================================ */
  .pop {
    position: fixed;
    background: rgba(10, 15, 26, 0.98);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-md);
    box-shadow: var(--shadow-1), 0 0 0 1px rgba(0,212,255,.06);
    padding: 6px;
    min-width: 260px;
    max-height: 480px;
    overflow: auto;
    backdrop-filter: blur(24px);
    -webkit-backdrop-filter: blur(24px);
    z-index: 200;
    display: none;
  }
  .pop.open { display: block; animation: popIn .15s var(--ease); }
  @keyframes popIn { from { opacity: 0; transform: translateY(-4px); } to { opacity: 1; transform: translateY(0); } }
  .pop-head {
    display: flex; align-items: center; gap: 8px;
    padding: 6px 10px 8px;
    border-bottom: 1px solid var(--glass-bd);
    margin-bottom: 4px;
  }
  .pop-tab {
    padding: 4px 10px;
    border-radius: var(--r-sm);
    font-size: 11.5px;
    color: var(--fg-2);
    cursor: pointer;
    background: transparent; border: none;
    font-family: inherit;
  }
  .pop-tab.active { background: var(--accent-soft); color: var(--accent); }
  .pop-search {
    width: 100%;
    padding: 8px 10px;
    background: var(--bg-3);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-sm);
    color: var(--fg-0);
    font-family: inherit; font-size: 12.5px;
    outline: none;
    margin: 4px 0 6px;
  }
  .pop-search:focus { border-color: rgba(0,212,255,.3); }
  .pop-item {
    display: flex; align-items: center; gap: 10px;
    padding: 8px 10px;
    border-radius: var(--r-sm);
    cursor: pointer;
    font-size: 12.5px;
    color: var(--fg-0);
    transition: background .12s var(--ease);
  }
  .pop-item:hover { background: rgba(0,212,255,.06); }
  .pop-item.active { background: var(--accent-soft); color: var(--accent); }
  .pop-item .sub { font-size: 10.5px; color: var(--fg-2); margin-left: auto; font-family: 'JetBrains Mono', monospace; }
  .pop-item .dot { width: 7px; height: 7px; border-radius: 50%; background: var(--accent); box-shadow: 0 0 6px var(--accent-glow); }
  .pop-empty { padding: 16px; text-align: center; color: var(--fg-2); font-size: 12px; }
  .pop-divider {
    height: 1px; background: var(--glass-bd);
    margin: 4px 0;
  }
  /* Tools popup anchored above the Tools button */
  #pop-tools {
    min-width: 320px;
    max-width: 380px;
  }
  .pop-group-label {
    font-size: 10px; font-weight: 600;
    letter-spacing: .14em; text-transform: uppercase;
    color: var(--fg-2);
    padding: 8px 10px 4px;
  }

  /* ============================================================
     TERMINAL DRAWER (bottom slide-up)
     ============================================================ */
  .drawer {
    position: fixed;
    left: 248px; right: 320px;
    bottom: 34px;
    height: 260px;
    background: rgba(5, 8, 15, 0.96);
    border-top: 1px solid var(--glass-bd);
    border-right: 1px solid var(--glass-bd);
    border-left: 1px solid var(--glass-bd);
    border-radius: var(--r-md) var(--r-md) 0 0;
    box-shadow: 0 -8px 24px rgba(0,0,0,.35);
    z-index: 50;
    transform: translateY(100%);
    transition: transform .25s var(--ease);
    display: grid;
    grid-template-rows: 36px 1fr;
    backdrop-filter: blur(14px);
    -webkit-backdrop-filter: blur(14px);
  }
  .drawer.open { transform: translateY(0); }
  @media (max-width: 1280px) { .drawer { right: 280px; } }
  @media (max-width: 1100px) { .drawer { right: 0; } }
  @media (max-width: 720px)  { .drawer { left: 0; } }

  .drawer-head {
    display: flex; align-items: center; gap: 10px;
    padding: 0 12px;
    border-bottom: 1px solid var(--glass-bd);
    font-size: 11.5px; color: var(--fg-1);
    font-family: 'JetBrains Mono', monospace;
  }
  .drawer-head .led { width: 7px; height: 7px; border-radius: 50%; background: var(--accent); box-shadow: 0 0 6px var(--accent-glow); }
  .drawer-head .title { font-weight: 600; color: var(--fg-0); font-family: 'Inter', sans-serif; }
  .drawer-tabs { display: flex; gap: 2px; margin-left: 14px; }
  .drawer-tab {
    padding: 4px 10px; border-radius: var(--r-sm);
    font-size: 11.5px; color: var(--fg-2);
    cursor: pointer; background: transparent; border: none; font-family: inherit;
  }
  .drawer-tab.active { background: var(--accent-soft); color: var(--accent); }
  .drawer-close {
    margin-left: auto;
    width: 26px; height: 26px; border-radius: var(--r-sm);
    display: grid; place-items: center;
    background: transparent; border: none;
    color: var(--fg-2); cursor: pointer;
  }
  .drawer-close:hover { color: var(--fg-0); background: rgba(255,255,255,.05); }
  .drawer-body {
    overflow: auto;
    font-family: 'JetBrains Mono', monospace;
    font-size: 11.5px;
    padding: 8px 12px;
    color: var(--fg-1);
    line-height: 1.5;
  }
  .drawer-pane { display: none; }
  .drawer-pane.active { display: block; }
  .term-line { white-space: pre-wrap; }
  .term-line.cmd { color: var(--accent); }
  .term-line.info { color: var(--fg-0); }
  .term-line.warn { color: var(--warn); }
  .term-line.err  { color: var(--bad); }
  .term-line.dim  { color: var(--fg-3); }

  /* Tasks pane */
  .task-row {
    display: grid; grid-template-columns: 12px 1fr auto;
    gap: 10px; align-items: center;
    padding: 6px 4px;
    border-bottom: 1px solid rgba(255,255,255,.03);
    font-family: 'Inter', sans-serif;
  }
  .task-row .led { width: 8px; height: 8px; border-radius: 50%; }
  .task-row .led.running { background: var(--warn); box-shadow: 0 0 6px rgba(245,181,68,.5); animation: pulse 1.4s var(--ease) infinite; }
  .task-row .led.done { background: var(--ok); }
  .task-row .led.fail { background: var(--bad); }
  .task-row .ttl { font-size: 12.5px; color: var(--fg-0); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .task-row .meta { font-size: 11px; color: var(--fg-2); font-family: 'JetBrains Mono', monospace; }
  .task-empty { text-align: center; color: var(--fg-2); font-size: 12px; padding: 30px 0; font-family: 'Inter', sans-serif; }

  /* ============================================================
     TOKEN TELEMETRY BADGE
     ============================================================ */
  .tok-badge {
    display: inline-flex; align-items: center; gap: 6px;
    margin-top: 6px;
    padding: 3px 10px;
    border-radius: 999px;
    background: rgba(0,212,255,.06);
    border: 1px solid rgba(0,212,255,.14);
    font-family: 'JetBrains Mono', monospace;
    font-size: 11px;
    color: var(--fg-1);
  }
  .tok-badge .br { color: var(--fg-3); }
  .tok-badge .acc { color: var(--accent); }

  /* ============================================================
     VOICE RECORDING STATE
     ============================================================ */
  .cb.recording {
    background: rgba(255,94,108,.12);
    color: #ff6b7c;
  }
  .cb.recording::after {
    content: '';
    position: absolute;
    width: 10px; height: 10px;
    border-radius: 50%;
    background: #ff5e6c;
    animation: pulse 1.2s var(--ease) infinite;
  }
  .cb { position: relative; }

  .cb.active { color: var(--accent); background: var(--accent-soft); }
  .cb.active .ico { filter: drop-shadow(0 0 4px var(--accent-glow)); }

  /* @-mention menu — pops above the composer */
  .composer-wrap { position: relative; }

  /* Pending-image chip — shows when an image has been pasted or attached
     and is waiting to be sent with the next message */
  .pending-image-chip {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 6px 8px 6px 6px;
    margin-bottom: 8px;
    background: rgba(122,162,255,.08);
    border: 1px solid rgba(122,162,255,.25);
    border-radius: var(--r-sm);
    max-width: 360px;
  }
  .pending-image-chip img {
    width: 38px; height: 38px;
    object-fit: cover;
    border-radius: 4px;
    background: #0a0f1a;
    flex-shrink: 0;
  }
  .pending-image-chip .pic-meta {
    flex: 1; min-width: 0;
    font-size: 11.5px;
    color: var(--fg-1);
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
  }
  .pending-image-chip .pic-remove {
    width: 24px; height: 24px;
    display: grid; place-items: center;
    background: transparent;
    border: none;
    color: var(--fg-3);
    font-size: 13px;
    cursor: pointer;
    border-radius: 50%;
    flex-shrink: 0;
  }
  .pending-image-chip .pic-remove:hover {
    background: rgba(255,255,255,.06);
    color: var(--fg-0);
  }
  .mention-menu {
    display: none;
    position: absolute;
    bottom: calc(100% + 6px);
    left: 22px;
    right: 22px;
    max-width: 360px;
    background: rgba(10, 15, 26, 0.98);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-md);
    box-shadow: var(--shadow-1), 0 0 0 1px rgba(0,212,255,.1);
    padding: 4px;
    z-index: 110;
    max-height: 300px;
    overflow-y: auto;
    backdrop-filter: blur(24px);
    -webkit-backdrop-filter: blur(24px);
  }
  .mention-menu.open { display: block; animation: popIn .12s var(--ease); }
  .mention-item {
    display: flex; align-items: center; gap: 10px;
    padding: 8px 10px;
    border-radius: var(--r-sm);
    cursor: pointer;
    font-size: 12.5px;
    color: var(--fg-0);
  }
  .mention-item:hover,
  .mention-item.active {
    background: var(--accent-soft);
    color: var(--accent);
  }
  .mention-item .em { font-size: 14px; line-height: 1; flex-shrink: 0; }
  .mention-item .nm { flex: 1; min-width: 0; font-weight: 500; }
  .mention-item .sub {
    font-family: 'JetBrains Mono', monospace;
    font-size: 10.5px;
    color: var(--fg-2);
  }
  .mention-item.active .sub { color: var(--accent); opacity: .7; }

  /* ============================================================
     SweetAlert2 theme overrides
     ============================================================ */
  .kali-swal-popup {
    background: rgba(10, 15, 26, 0.97) !important;
    border: 1px solid var(--glass-bd) !important;
    border-radius: var(--r-lg) !important;
    color: var(--fg-0) !important;
    box-shadow: 0 20px 60px rgba(0,0,0,.6), 0 0 0 1px rgba(0,212,255,.1) !important;
    backdrop-filter: blur(24px);
    -webkit-backdrop-filter: blur(24px);
    font-family: 'Inter', sans-serif !important;
  }
  .kali-swal-popup .swal2-title {
    color: var(--fg-0) !important;
    font-weight: 600 !important;
  }
  .kali-swal-popup .swal2-html-container {
    color: var(--fg-1) !important;
    font-size: 14px !important;
  }
  .kali-swal-popup .swal2-input,
  .kali-swal-popup .swal2-textarea,
  .kali-swal-popup .swal2-select {
    background: var(--bg-3) !important;
    border: 1px solid var(--glass-bd) !important;
    color: var(--fg-0) !important;
    box-shadow: none !important;
  }
  .kali-swal-popup .swal2-input:focus,
  .kali-swal-popup .swal2-textarea:focus,
  .kali-swal-popup .swal2-select:focus {
    border-color: rgba(0,212,255,.3) !important;
    box-shadow: 0 0 0 3px rgba(0,212,255,.1) !important;
  }
  .kali-swal-popup .swal2-confirm {
    background: linear-gradient(135deg, var(--accent), var(--accent-2)) !important;
    color: #04141a !important;
    font-weight: 600 !important;
    border-radius: var(--r-sm) !important;
  }
  .kali-swal-popup .swal2-cancel {
    background: rgba(255,255,255,.05) !important;
    color: var(--fg-1) !important;
    border: 1px solid var(--glass-bd) !important;
    border-radius: var(--r-sm) !important;
  }
  .kali-swal-popup .swal2-validation-message {
    background: rgba(255, 94, 108, 0.1) !important;
    color: #ffb2b8 !important;
  }

  /* Swarm dialog (upgraded layout) */
  .sw-dlg {
    display: flex; flex-direction: column; gap: 14px;
    margin-top: 4px;
    text-align: left;
  }
  .sw-label {
    font-size: 11.5px;
    font-weight: 600;
    letter-spacing: .1em;
    text-transform: uppercase;
    color: var(--fg-2);
    margin-bottom: -6px;
  }
  .sw-input-lg {
    width: 100%;
    padding: 12px 14px;
    background: var(--bg-3);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-md);
    color: var(--fg-0);
    font-family: inherit;
    font-size: 14.5px;
    outline: none;
    transition: border-color .15s, box-shadow .15s;
  }
  .sw-input-lg:focus {
    border-color: rgba(0, 212, 255, 0.4);
    box-shadow: 0 0 0 3px rgba(0, 212, 255, 0.12);
  }
  .sw-grid {
    display: grid;
    grid-template-columns: 1fr 2fr;
    gap: 10px;
  }
  .sw-select-wrap {
    display: flex; flex-direction: column; gap: 4px;
    text-align: left;
  }
  .sw-sub {
    font-size: 10.5px;
    font-weight: 600;
    letter-spacing: .1em;
    text-transform: uppercase;
    color: var(--fg-2);
    padding-left: 2px;
  }
  .sw-select {
    padding: 9px 10px;
    border-radius: var(--r-sm);
    border: 1px solid var(--glass-bd);
    background: var(--bg-3);
    color: var(--fg-0);
    font-family: inherit;
    font-size: 13px;
    outline: none;
    appearance: none;
    background-image: url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%236b7588' stroke-width='2.2' stroke-linecap='round' stroke-linejoin='round'><polyline points='6 9 12 15 18 9'/></svg>");
    background-repeat: no-repeat;
    background-position: right 10px center;
    padding-right: 32px;
  }
  .sw-select:focus { border-color: rgba(0, 212, 255, 0.4); }
  .sw-toggles {
    display: flex; gap: 10px;
    justify-content: center;
    padding-top: 2px;
  }
  .sw-chip {
    display: inline-flex; align-items: center; gap: 8px;
    padding: 9px 18px;
    border-radius: 999px;
    background: rgba(255,255,255,.03);
    border: 1px solid var(--glass-bd);
    color: var(--fg-1);
    font-size: 13px;
    font-weight: 500;
    cursor: pointer;
    user-select: none;
    transition: all .15s var(--ease);
  }
  .sw-chip input { accent-color: var(--accent); margin: 0; }
  .sw-chip:has(input:checked) {
    background: var(--accent-soft);
    border-color: rgba(0, 212, 255, 0.35);
    color: var(--accent);
  }

  /* ============================================================
     RIGHT PANEL — chat2-style tabs (Terminal / Sessions / Tasks)
     ============================================================ */
  .right {
    grid-row: 1 / 2;
    background: linear-gradient(180deg, rgba(10,15,26,0.85), rgba(10,15,26,0.7));
    border-left: 1px solid var(--glass-bd);
    overflow: hidden;
    padding: 0;
    display: grid;
    grid-template-rows: 42px 1fr auto;
    min-height: 0;
    position: relative;
  }

  /* Resize handle — 6px strip on the left edge of the right panel */
  .right-resize {
    position: absolute;
    top: 0; bottom: 0; left: -3px;
    width: 6px;
    cursor: col-resize;
    z-index: 40;
    transition: background .15s var(--ease);
  }
  .right-resize:hover,
  .right-resize.dragging {
    background: linear-gradient(90deg, transparent, rgba(0,212,255,.25), transparent);
  }
  .app.right-collapsed .right-resize { display: none; }

  /* Collapse/expand toggle */
  .right-toggle {
    position: absolute;
    top: 10px; left: -14px;
    width: 28px; height: 28px;
    display: grid; place-items: center;
    background: var(--bg-1);
    border: 1px solid var(--glass-bd);
    border-radius: 50%;
    color: var(--fg-1);
    cursor: pointer;
    z-index: 45;
    transition: all .18s var(--ease);
    box-shadow: 0 2px 8px rgba(0,0,0,.3);
  }
  .right-toggle:hover {
    background: var(--accent-soft);
    color: var(--accent);
    border-color: rgba(0,212,255,.3);
  }
  .right-toggle svg {
    transition: transform .2s var(--ease);
  }
  .app.right-collapsed .right-toggle svg {
    transform: rotate(180deg);
  }

  /* Collapsed mode — show only vertical icon rail */
  .app.right-collapsed .right {
    grid-template-rows: 1fr;
    padding: 0;
  }
  .app.right-collapsed .rtabs {
    flex-direction: column;
    align-items: stretch;
    padding: 8px 0;
    gap: 2px;
    border-bottom: none;
    height: 100%;
    overflow: hidden;
  }
  .app.right-collapsed .rtab {
    width: 100%;
    padding: 10px 0;
    gap: 0;
    border-bottom: none;
    border-left: 2px solid transparent;
    border-radius: 0;
    background: transparent;
    flex: 0 0 auto;
    justify-content: center;
  }
  .app.right-collapsed .rtab-lbl { display: none; }
  .app.right-collapsed .rtab.active {
    border-left-color: var(--accent);
    background: rgba(0, 212, 255, 0.06);
  }
  .app.right-collapsed .rtab-ic { font-size: 18px; }
  .app.right-collapsed .rpane,
  .app.right-collapsed .thinking-strip {
    display: none !important;
  }
  .rtabs {
    display: flex;
    align-items: center;
    padding: 6px 8px 0;
    gap: 2px;
    border-bottom: 1px solid var(--glass-bd);
  }
  .rtab {
    flex: 1;
    display: inline-flex; align-items: center; justify-content: center; gap: 7px;
    padding: 8px 6px;
    border-radius: var(--r-sm) var(--r-sm) 0 0;
    background: transparent;
    border: none;
    color: var(--fg-1);
    font-size: 12.5px;
    font-weight: 500;
    cursor: pointer;
    font-family: inherit;
    border-bottom: 2px solid transparent;
    transition: all .15s var(--ease);
  }
  .rtab:hover { color: var(--fg-0); }
  .rtab.active {
    color: var(--fg-0);
    border-bottom-color: var(--accent);
    background: rgba(0, 212, 255, 0.04);
  }
  .rtab-ic { font-size: 13px; line-height: 1; }
  .rpane { display: none; overflow: hidden; flex-direction: column; height: 100%; }
  .rpane.active { display: flex; }
  .rpane-body {
    flex: 1;
    overflow-y: auto;
    padding: 10px 12px;
  }
  .rpane-toolbar {
    display: flex; gap: 6px;
    padding: 8px 10px;
    border-bottom: 1px solid var(--glass-bd);
  }
  .rpane-search {
    flex: 1;
    padding: 6px 10px;
    background: var(--bg-3);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-sm);
    color: var(--fg-0);
    font-family: inherit; font-size: 12.5px;
    outline: none;
  }
  .rpane-search:focus { border-color: rgba(0,212,255,.3); }
  .rpane-btn {
    width: 30px; height: 30px;
    display: grid; place-items: center;
    background: var(--accent-soft);
    border: 1px solid rgba(0,212,255,.2);
    border-radius: var(--r-sm);
    color: var(--accent);
    font-size: 16px; font-weight: 600;
    cursor: pointer;
  }
  .rpane-btn:hover { background: rgba(0,212,255,.18); }
  .rpane-help {
    width: 22px; height: 22px;
    display: grid; place-items: center;
    border-radius: 50%;
    background: rgba(255,255,255,.04);
    border: 1px solid var(--glass-bd);
    color: var(--fg-2);
    font-size: 11.5px;
    font-weight: 700;
    cursor: pointer;
    font-family: inherit;
    transition: all .12s var(--ease);
  }
  .rpane-help:hover {
    background: var(--accent-soft);
    border-color: rgba(0,212,255,.3);
    color: var(--accent);
    transform: translateY(-1px);
  }
  .rpane-empty {
    text-align: center;
    color: var(--fg-2);
    font-size: 12px;
    padding: 40px 12px;
  }

  /* Terminal lines reuse old styles */
  #termBody .term-line { white-space: pre-wrap; font-family: 'JetBrains Mono', monospace; font-size: 11.5px; line-height: 1.55; margin-bottom: 2px; }
  #termBody .term-line.cmd  { color: var(--accent); }
  #termBody .term-line.info { color: var(--fg-0); }
  #termBody .term-line.warn { color: var(--warn); }
  #termBody .term-line.err  { color: var(--bad); }
  #termBody .term-line.dim  { color: var(--fg-3); }

  /* Session row inside Sessions pane */
  .sess-row {
    display: flex; align-items: center; gap: 10px;
    padding: 10px 10px;
    border-radius: var(--r-sm);
    cursor: pointer;
    transition: background .12s var(--ease);
    border: 1px solid transparent;
  }
  .sess-row:hover { background: rgba(0,212,255,.06); }
  .sess-row.active { background: var(--accent-soft); border-color: rgba(0,212,255,.2); }
  .sess-row .dot { width: 7px; height: 7px; border-radius: 50%; background: var(--accent); box-shadow: 0 0 6px var(--accent-glow); flex-shrink: 0; }
  .sess-row .meta { flex: 1; min-width: 0; }
  .sess-row .ttl { font-size: 12.5px; color: var(--fg-0); font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .sess-row .sub { font-size: 10.5px; color: var(--fg-2); font-family: 'JetBrains Mono', monospace; }
  .sess-row .act {
    display: none;
    gap: 4px;
  }
  .sess-row:hover .act { display: flex; }
  .sess-row .act button {
    width: 22px; height: 22px;
    display: grid; place-items: center;
    background: transparent; border: none;
    color: var(--fg-2); cursor: pointer;
    border-radius: 4px;
  }
  .sess-row .act button:hover { color: var(--fg-0); background: rgba(255,255,255,.06); }

  /* Project groups */
  .proj-group {
    margin-bottom: 2px;
  }
  .proj-head {
    display: flex; align-items: center; gap: 8px;
    padding: 8px 10px;
    border-radius: var(--r-sm);
    cursor: pointer;
    user-select: none;
    transition: background .12s var(--ease);
  }
  .proj-head:hover { background: rgba(0,212,255,.04); }
  .proj-head .chev {
    width: 12px; height: 12px;
    transition: transform .18s var(--ease);
    color: var(--fg-2);
    flex-shrink: 0;
  }
  .proj-head.open .chev { transform: rotate(90deg); }
  .proj-head .emj { font-size: 14px; line-height: 1; }
  .proj-head .nm {
    flex: 1; min-width: 0;
    font-size: 12.5px; font-weight: 600;
    color: var(--fg-0);
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
  }
  .proj-head .cnt {
    font-size: 10.5px; color: var(--fg-2);
    font-family: 'JetBrains Mono', monospace;
    padding: 1px 7px;
    background: rgba(255,255,255,.04);
    border-radius: 999px;
  }
  .proj-head .act {
    display: none; gap: 2px;
  }
  .proj-head:hover .act { display: flex; }
  .proj-head .act button {
    width: 22px; height: 22px;
    display: grid; place-items: center;
    background: transparent; border: none;
    color: var(--fg-2); cursor: pointer;
    border-radius: 4px;
    font-size: 11px;
  }
  .proj-head .act button:hover { color: var(--fg-0); background: rgba(255,255,255,.06); }
  .proj-body {
    display: none;
    padding-left: 12px;
    border-left: 1px solid rgba(0,212,255,.1);
    margin-left: 12px;
  }
  .proj-body.open { display: block; }
  .proj-body .sess-row {
    padding: 8px 10px;
    margin: 2px 0;
  }
  .proj-body .sess-row .ttl { font-size: 12px; }
  .proj-body .sess-row .sub { font-size: 10px; }
  .proj-empty {
    padding: 8px 12px;
    font-size: 11px;
    color: var(--fg-3);
    font-style: italic;
  }
  .uncat-label {
    font-size: 10px; font-weight: 600;
    letter-spacing: .14em; text-transform: uppercase;
    color: var(--fg-2);
    padding: 12px 10px 6px;
    margin-top: 4px;
    border-top: 1px solid var(--glass-bd);
  }

  /* Switch toggle (Thinking tab) */
  .switch {
    position: relative;
    display: inline-flex;
    align-items: center;
    gap: 10px;
    cursor: pointer;
    user-select: none;
    padding: 4px 0;
  }
  .switch input { position: absolute; opacity: 0; pointer-events: none; }
  .switch .slider {
    width: 36px; height: 20px;
    background: rgba(255,255,255,.08);
    border: 1px solid var(--glass-bd);
    border-radius: 999px;
    position: relative;
    transition: all .2s var(--ease);
    flex-shrink: 0;
  }
  .switch .slider::after {
    content: '';
    position: absolute; top: 2px; left: 2px;
    width: 14px; height: 14px;
    border-radius: 50%;
    background: var(--fg-1);
    transition: all .2s var(--ease);
  }
  .switch input:checked + .slider {
    background: var(--accent-soft);
    border-color: rgba(0,212,255,.3);
  }
  .switch input:checked + .slider::after {
    left: 18px;
    background: var(--accent);
    box-shadow: 0 0 8px var(--accent-glow);
  }
  .switch-label {
    font-size: 12px;
    color: var(--fg-0);
    font-weight: 500;
  }

  /* Thinking pane content */
  #thinkBody {
    font-family: 'JetBrains Mono', monospace;
    font-size: 11.5px;
    line-height: 1.6;
    color: var(--fg-1);
    padding: 12px 14px;
  }
  #thinkBody .think-chunk {
    padding: 10px 12px;
    margin-bottom: 10px;
    background: rgba(122, 162, 255, 0.04);
    border: 1px solid rgba(122, 162, 255, 0.12);
    border-radius: var(--r-sm);
    white-space: pre-wrap;
  }
  #thinkBody .think-chunk .head {
    display: flex; justify-content: space-between;
    font-family: 'Inter', sans-serif;
    font-size: 10.5px;
    color: var(--info);
    letter-spacing: .08em;
    text-transform: uppercase;
    font-weight: 600;
    margin-bottom: 6px;
  }

  /* Inline thinking steps inside Thinking tab */
  .think-steps-inline {
    display: flex; flex-wrap: wrap; gap: 6px;
    padding: 10px 12px 4px;
    border-bottom: 1px solid rgba(255,255,255,.03);
  }
  .think-steps-inline .step {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 3px 8px;
    font-size: 11px;
    color: var(--fg-2);
    background: rgba(255,255,255,.02);
    border-radius: 999px;
  }
  .think-steps-inline .step.done { color: var(--fg-0); background: rgba(61,216,142,.06); }
  .think-steps-inline .step.active { color: var(--accent); background: var(--accent-soft); }
  .think-steps-inline .step .dot {
    width: 7px; height: 7px; border-radius: 50%;
    background: transparent;
    border: 1px solid var(--fg-3);
    flex-shrink: 0;
  }
  .think-steps-inline .step.done .dot { background: var(--ok); border-color: var(--ok); }
  .think-steps-inline .step.active .dot {
    background: var(--accent); border-color: var(--accent);
    box-shadow: 0 0 6px var(--accent-glow);
    animation: pulse 1.6s var(--ease) infinite;
  }
  .think-label-inline {
    padding: 4px 14px 10px;
    font-size: 10.5px;
    color: var(--fg-2);
    letter-spacing: .1em;
    text-transform: uppercase;
    font-family: 'JetBrains Mono', monospace;
    border-bottom: 1px solid var(--glass-bd);
  }

  /* Autonomy slider row */
  .autonomy-row {
    padding: 10px 12px;
    border-bottom: 1px solid var(--glass-bd);
    background: rgba(0, 212, 255, 0.02);
  }
  .autonomy-label {
    font-size: 11.5px;
    font-weight: 500;
    color: var(--fg-0);
    flex-shrink: 0;
  }
  .autonomy-slider {
    flex: 1;
    -webkit-appearance: none;
    height: 4px;
    border-radius: 4px;
    background: rgba(255,255,255,.08);
    outline: none;
    cursor: pointer;
  }
  .autonomy-slider::-webkit-slider-thumb {
    -webkit-appearance: none;
    width: 14px; height: 14px;
    border-radius: 50%;
    background: var(--accent);
    box-shadow: 0 0 0 2px rgba(0,212,255,.2), 0 0 8px var(--accent-glow);
    cursor: grab;
    border: none;
  }
  .autonomy-slider::-moz-range-thumb {
    width: 14px; height: 14px;
    border-radius: 50%;
    background: var(--accent);
    box-shadow: 0 0 0 2px rgba(0,212,255,.2), 0 0 8px var(--accent-glow);
    cursor: grab;
    border: none;
  }
  .autonomy-val {
    font-family: 'JetBrains Mono', monospace;
    font-weight: 600;
    color: var(--accent);
    font-size: 12.5px;
    min-width: 28px;
    text-align: right;
  }
  .autonomy-hint {
    font-size: 10.5px;
    color: var(--fg-3);
    letter-spacing: .05em;
    cursor: help;
  }

  /* System Status bottom panel */
  .sys-rows { padding: 4px 10px 10px; }
  .sys-row-empty {
    padding: 10px 6px 2px;
    font-size: 11px;
    color: var(--fg-3);
    font-style: italic;
  }

  /* ─── Kali's Mind sidebar panel ─── */
  .mind-panel {
    margin: 0 10px 10px;
    background: linear-gradient(180deg, rgba(122,162,255,.04), rgba(167,139,250,.03));
    border: 1px solid rgba(122,162,255,.15);
    border-radius: var(--r-md);
    overflow: hidden;
  }
  .mind-label-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
  }
  .mind-help-btn {
    width: 16px; height: 16px;
    display: inline-grid; place-items: center;
    font-size: 10px;
    font-weight: 700;
    font-family: inherit;
    background: rgba(122,162,255,.1);
    color: var(--fg-2);
    border: 1px solid rgba(122,162,255,.2);
    border-radius: 50%;
    cursor: pointer;
    padding: 0;
    line-height: 1;
    transition: all .15s var(--ease);
  }
  .mind-help-btn:hover {
    background: rgba(122,162,255,.22);
    color: var(--fg-0);
    border-color: rgba(122,162,255,.4);
    transform: scale(1.1);
  }

  /* Help popover — appears above the panel when ? is clicked */
  .mind-help-popover {
    position: fixed;
    z-index: 9999;
    width: 340px;
    max-width: calc(100vw - 48px);
    background: linear-gradient(180deg, rgba(15,22,38,.98), rgba(10,16,28,.98));
    border: 1px solid rgba(122,162,255,.4);
    border-radius: var(--r-md);
    box-shadow: 0 14px 44px rgba(0,0,0,.7), 0 0 30px rgba(122,162,255,.18);
    backdrop-filter: blur(14px);
    padding: 14px 16px 16px;
    font-size: 12px;
    line-height: 1.55;
    color: var(--fg-1);
    animation: mindHelpIn .2s var(--ease);
  }
  @keyframes mindHelpIn {
    from { opacity: 0; transform: translateY(-4px) scale(.97); }
    to   { opacity: 1; transform: translateY(0) scale(1); }
  }
  .mind-help-popover h4 {
    margin: 0 0 8px;
    font-size: 12.5px;
    color: var(--fg-0);
    font-weight: 700;
    letter-spacing: .02em;
    display: flex; align-items: center; gap: 6px;
  }
  .mind-help-popover h4:not(:first-child) { margin-top: 12px; }
  .mind-help-popover p  { margin: 0 0 6px; color: var(--fg-1); }
  .mind-help-popover code {
    font-family: 'JetBrains Mono', monospace;
    font-size: 11px;
    padding: 1px 5px;
    background: rgba(122,162,255,.1);
    border-radius: 3px;
    color: #7aa2ff;
  }
  .mind-help-popover .mh-close {
    position: absolute; top: 8px; right: 8px;
    width: 22px; height: 22px;
    display: grid; place-items: center;
    background: none; border: none;
    color: var(--fg-3);
    font-size: 16px;
    cursor: pointer;
    border-radius: 50%;
    line-height: 1;
  }
  .mind-help-popover .mh-close:hover { background: rgba(255,255,255,.06); color: var(--fg-0); }
  .mind-help-popover .mh-section-icon {
    font-size: 13px;
  }
  .mind-help-popover ul { margin: 0; padding-left: 18px; color: var(--fg-1); }
  .mind-help-popover li { margin-bottom: 3px; }

  /* Green glow when new learning lands */
  .side-label.mind-glow {
    color: #3dd88e !important;
    text-shadow: 0 0 10px rgba(61,216,142,.6);
    animation: mindLabelGlow 2.8s var(--ease);
  }
  @keyframes mindLabelGlow {
    0%   { color: var(--fg-2); text-shadow: none; }
    15%  { color: #3dd88e; text-shadow: 0 0 14px rgba(61,216,142,.8); }
    100% { color: var(--fg-2); text-shadow: none; }
  }
  .mind-tabs {
    display: flex;
    border-bottom: 1px solid rgba(255,255,255,.05);
    background: rgba(0,0,0,.15);
  }
  .mind-tab {
    flex: 1;
    padding: 8px 4px;
    background: none;
    border: none;
    color: var(--fg-2);
    font-size: 10.5px;
    font-weight: 500;
    letter-spacing: .04em;
    cursor: pointer;
    display: flex; align-items: center; justify-content: center; gap: 5px;
    border-bottom: 2px solid transparent;
    transition: color .15s var(--ease), background .15s var(--ease), border-color .15s var(--ease);
    position: relative;
  }
  .mind-tab:hover { color: var(--fg-0); background: rgba(255,255,255,.02); }
  .mind-tab.active {
    color: var(--fg-0);
    background: rgba(122,162,255,.06);
    border-bottom-color: #7aa2ff;
  }
  .mind-tab .mt-emj { font-size: 12px; line-height: 1; }
  .mind-tab .mt-dot {
    position: absolute; top: 5px; right: 6px;
    width: 5px; height: 5px; border-radius: 50%;
    background: #3dd88e;
    box-shadow: 0 0 6px rgba(61,216,142,.7);
    opacity: 0; transition: opacity .3s var(--ease);
  }
  .mind-tab.has-new .mt-dot { opacity: 1; animation: pulse 1.6s var(--ease) infinite; }

  .mind-body { padding: 10px 12px 12px; cursor: pointer; }
  .mind-body:hover { background: rgba(255,255,255,.015); }
  .mind-headline {
    display: flex; align-items: baseline; justify-content: space-between;
    gap: 8px;
    margin-bottom: 8px;
  }
  .mind-big-num {
    font-family: 'JetBrains Mono', monospace;
    font-size: 24px;
    font-weight: 700;
    color: var(--fg-0);
    letter-spacing: -.01em;
    line-height: 1;
    cursor: help;
  }
  .mind-big-num.flash { animation: mindFlash 2s var(--ease); }
  @keyframes mindFlash {
    0%, 100% { color: var(--fg-0); text-shadow: none; }
    20%      { color: #ffd166; text-shadow: 0 0 12px rgba(255,209,102,.6); }
  }
  .mind-trend {
    font-family: 'JetBrains Mono', monospace;
    font-size: 10.5px;
    font-weight: 600;
    padding: 2px 6px;
    border-radius: 999px;
    cursor: help;
  }
  .mind-trend.up   { color: #3dd88e; background: rgba(61,216,142,.08); }
  .mind-trend.down { color: #ef7a7a; background: rgba(239,122,122,.08); }
  .mind-trend.flat { color: var(--fg-3); background: rgba(255,255,255,.03); }

  .mind-spark {
    display: block;
    width: 100%;
    height: 34px;
    margin-bottom: 10px;
    cursor: help;
  }
  .mind-spark rect { transition: height .4s var(--ease), y .4s var(--ease); }

  /* "This session" row — real-time filter since page loaded */
  .mind-session-row {
    display: flex; align-items: center; gap: 8px;
    padding: 6px 8px;
    margin-bottom: 10px;
    background: rgba(61,216,142,.05);
    border: 1px solid rgba(61,216,142,.15);
    border-radius: var(--r-sm);
    font-size: 11px;
    color: var(--fg-1);
    cursor: help;
  }
  .mind-session-row.zero {
    background: rgba(255,255,255,.02);
    border-color: rgba(255,255,255,.05);
    color: var(--fg-3);
  }
  .mind-session-row .ms-dot {
    width: 7px; height: 7px; border-radius: 50%;
    background: #3dd88e;
    box-shadow: 0 0 6px rgba(61,216,142,.6);
    flex-shrink: 0;
    animation: pulse 1.8s var(--ease) infinite;
  }
  .mind-session-row.zero .ms-dot { background: var(--fg-3); box-shadow: none; animation: none; }
  .mind-session-row .ms-count {
    font-family: 'JetBrains Mono', monospace;
    font-weight: 700;
    color: #3dd88e;
    font-size: 13px;
  }
  .mind-session-row.zero .ms-count { color: var(--fg-3); }
  .mind-session-row .ms-label { color: var(--fg-2); }

  .mind-preview {
    position: relative;
    font-size: 11.5px;
    line-height: 1.5;
    color: var(--fg-1);
    font-style: italic;
    height: 68px;              /* fixed 3-4 line viewport */
    overflow: hidden;
    word-wrap: break-word;
    cursor: pointer;
  }
  .mind-preview-scroll {
    transform: translateY(0);
    transition: transform .6s var(--ease);
  }
  /* Scroll only while hovering — no idle animation that forces constant
     repaints and steals main-thread time while typing. */
  .mind-preview:hover .mind-preview-scroll.scrolling {
    transform: translateY(var(--scroll-to, 0));
  }
  .mind-preview.empty { color: var(--fg-3); font-style: italic; cursor: default; }
  .mind-meta {
    display: flex; align-items: center; gap: 6px;
    margin-top: 8px;
    padding-top: 8px;
    border-top: 1px solid rgba(255,255,255,.04);
    font-size: 10.5px;
    color: var(--fg-2);
    font-family: 'JetBrains Mono', monospace;
  }
  .mind-cat-dot {
    width: 7px; height: 7px; border-radius: 50%;
    background: var(--fg-3);
    flex-shrink: 0;
  }
  /* Thought category color coding */
  .mind-cat-dot[data-cat="feeling"]       { background: #ec4899; }
  .mind-cat-dot[data-cat="idea"]          { background: #7aa2ff; }
  .mind-cat-dot[data-cat="observation"]   { background: #3dd88e; }
  .mind-cat-dot[data-cat="task"]          { background: #f5b544; }
  .mind-cat-dot[data-cat="metacognition"] { background: #a78bfa; }
  .mind-cat-dot[data-cat="tool_choice"]   { background: #7aa2ff; }
  .mind-cat-dot[data-cat="workflow"]      { background: #3dd88e; }
  .mind-cat-dot[data-cat="syntax_fix"]    { background: #ef7a7a; }

  /* Floating "Lesson learned" toast — fires when Kali emits [LEARN] tag */
  .mind-lesson-toast {
    position: fixed;
    bottom: 24px;
    left: 24px;
    width: 340px;
    max-width: calc(100vw - 48px);
    background: linear-gradient(180deg, rgba(15,28,20,.97), rgba(10,20,14,.97));
    border: 1px solid rgba(61,216,142,.55);
    border-radius: var(--r-md);
    box-shadow: 0 14px 40px rgba(0,0,0,.65), 0 0 30px rgba(61,216,142,.28);
    backdrop-filter: blur(12px);
    padding: 12px 14px 13px;
    z-index: 10000;
    cursor: pointer;
    animation: mindToastIn .35s var(--ease);
  }
  .mind-lesson-toast.fading { animation: mindToastOut .5s var(--ease) forwards; }
  @keyframes mindToastIn {
    from { opacity: 0; transform: translateY(12px) scale(.96); }
    to   { opacity: 1; transform: translateY(0) scale(1); }
  }
  @keyframes mindToastOut {
    from { opacity: 1; transform: translateY(0); }
    to   { opacity: 0; transform: translateY(8px); }
  }
  .mind-lesson-toast .mlt-head {
    font-size: 12px;
    font-weight: 700;
    color: #3dd88e;
    text-shadow: 0 0 10px rgba(61,216,142,.5);
    margin-bottom: 4px;
    letter-spacing: .02em;
  }
  .mind-lesson-toast .mlt-cat {
    display: inline-block;
    font-family: 'JetBrains Mono', monospace;
    font-size: 10px;
    color: var(--fg-2);
    padding: 2px 7px;
    background: rgba(255,255,255,.04);
    border: 1px solid rgba(255,255,255,.06);
    border-radius: 999px;
    margin-bottom: 7px;
    letter-spacing: .02em;
  }
  .mind-lesson-toast .mlt-body {
    font-size: 12.5px;
    line-height: 1.5;
    color: var(--fg-1);
    font-style: italic;
  }

  .sys-live {
    display: flex; align-items: center; gap: 8px;
    padding: 6px 8px;
    margin: 2px 0;
    border-radius: var(--r-sm);
    background: rgba(0,212,255,.04);
    border: 1px solid rgba(0,212,255,.08);
    font-size: 11.5px;
    cursor: pointer;
    transition: background .12s var(--ease), border-color .12s var(--ease);
  }
  .sys-live:hover {
    background: rgba(0,212,255,.09);
    border-color: rgba(0,212,255,.2);
  }
  .sys-live .emj { font-size: 13px; line-height: 1; flex-shrink: 0; }
  .sys-live .nm  { color: var(--fg-0); font-weight: 500; flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .sys-live .meta { font-family: 'JetBrains Mono', monospace; color: var(--fg-2); font-size: 10.5px; }
  .sys-live.widget  { border-color: rgba(122,162,255,.15); background: rgba(122,162,255,.04); }
  .sys-live.tool    { border-color: rgba(245,181,68,.18); background: rgba(245,181,68,.05); }
  .sys-live.task    { border-color: rgba(167,139,250,.18); background: rgba(167,139,250,.05); }
  .sys-live.running .pulse {
    width: 6px; height: 6px; border-radius: 50%;
    background: var(--accent);
    box-shadow: 0 0 6px var(--accent-glow);
    animation: pulse 1.4s var(--ease) infinite;
    flex-shrink: 0;
  }
  .sys-stop {
    width: 22px; height: 22px;
    display: grid; place-items: center;
    background: transparent;
    border: 1px solid transparent;
    border-radius: 50%;
    color: var(--fg-3);
    cursor: pointer;
    font-size: 11px;
    line-height: 0;
    transition: all .12s var(--ease);
    flex-shrink: 0;
  }
  .sys-stop:hover {
    color: #ff7a87;
    background: rgba(255, 94, 108, 0.12);
    border-color: rgba(255, 94, 108, 0.25);
  }

  /* ============================================================
     FLOATING WIDGET CANVAS
     ============================================================ */
  #widgetCanvasLayer {
    position: fixed;
    inset: 0;
    pointer-events: none;
    z-index: 120;
  }
  .kali-widget {
    position: absolute;
    pointer-events: auto;
    min-width: 280px;
    max-width: 720px;
    background: rgba(10, 15, 26, 0.94);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-md);
    box-shadow: 0 10px 40px rgba(0,0,0,.6), 0 0 0 1px rgba(0,212,255,.08);
    backdrop-filter: blur(18px);
    -webkit-backdrop-filter: blur(18px);
    overflow: hidden;
    animation: widgetIn .18s var(--ease);
  }
  @keyframes widgetIn {
    from { opacity: 0; transform: translateY(6px) scale(.98); }
    to   { opacity: 1; transform: translateY(0) scale(1); }
  }
  .kali-widget-header {
    display: flex; align-items: center; gap: 8px;
    padding: 8px 10px;
    background: rgba(0,212,255,.04);
    border-bottom: 1px solid var(--glass-bd);
    cursor: move;
    user-select: none;
  }
  .kali-widget-icon { font-size: 14px; line-height: 1; }
  .kali-widget-title {
    flex: 1; min-width: 0;
    font-size: 12.5px; font-weight: 600;
    color: var(--fg-0);
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
  }
  .kali-widget-close {
    width: 22px; height: 22px;
    display: grid; place-items: center;
    background: transparent; border: none;
    color: var(--fg-2); cursor: pointer;
    border-radius: 4px;
    font-size: 12px;
  }
  .kali-widget-close:hover { color: var(--bad); background: rgba(255,94,108,.08); }
  .kali-widget-body { min-height: 40px; }

  /* Timer widget */
  .widget-timer {
    padding: 22px 18px;
    text-align: center;
  }
  .widget-timer-display {
    font-family: 'JetBrains Mono', monospace;
    font-size: 38px;
    font-weight: 700;
    color: var(--accent);
    letter-spacing: .05em;
    text-shadow: 0 0 24px var(--accent-glow);
  }
  .widget-timer-display.done { color: var(--ok); text-shadow: 0 0 24px rgba(61,216,142,.5); }
  .widget-timer-label { color: var(--fg-1); font-size: 13px; margin-top: 6px; }
  .widget-timer-controls { display: flex; gap: 6px; justify-content: center; margin-top: 14px; }
  .widget-timer-btn {
    padding: 5px 12px;
    background: var(--accent-soft);
    color: var(--accent);
    border: 1px solid rgba(0,212,255,.2);
    border-radius: var(--r-sm);
    font-size: 11.5px;
    cursor: pointer;
    font-family: inherit;
  }
  .widget-timer-btn:hover { background: rgba(0,212,255,.18); }

  /* HTML widget */
  .widget-html-frame {
    display: block;
    border: none;
    background: #0a0f1a;
    max-width: 700px;
  }

  /* Code widget */
  .widget-code-body {
    padding: 10px 12px;
    max-width: 700px;
  }
  .widget-code-body pre {
    margin: 0;
    background: var(--bg-2);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-sm);
    padding: 10px 12px;
    max-height: 360px;
    overflow: auto;
    font-family: 'JetBrains Mono', monospace;
    font-size: 11.5px;
    color: var(--fg-0);
    white-space: pre;
  }
  .widget-code-run {
    margin-bottom: 8px;
    padding: 4px 12px;
    background: var(--accent-soft); color: var(--accent);
    border: 1px solid rgba(0,212,255,.2); border-radius: var(--r-sm);
    cursor: pointer; font-family: inherit; font-size: 11.5px;
  }
  .widget-code-output {
    margin-top: 8px; padding: 10px;
    background: var(--bg-2); border-radius: var(--r-sm);
    font-family: 'JetBrains Mono', monospace; font-size: 11px;
    color: var(--fg-1); white-space: pre-wrap; max-height: 200px; overflow: auto;
  }

  /* Live output widget */
  .widget-live-output {
    padding: 10px 12px;
    font-family: 'JetBrains Mono', monospace;
    font-size: 11.5px;
    color: var(--fg-0);
    background: #05080f;
    white-space: pre-wrap;
    max-width: 700px;
    min-width: 420px;
    max-height: 380px;
    overflow-y: auto;
  }
  .widget-live-cursor {
    display: inline-block; width: 8px; height: 12px;
    background: var(--accent);
    margin-left: 2px;
    animation: pulse 1s var(--ease) infinite;
    vertical-align: middle;
  }

  /* ============================================================
     BUILT-IN BROWSER WIDGET
     ============================================================ */
  .bw-widget.bw-min .bw-urlbar,
  .bw-widget.bw-min .bw-ctrlbar,
  .bw-widget.bw-min .bw-viewport,
  .bw-widget.bw-min #bw-fillbar,
  .bw-widget.bw-min .bw-history,
  .bw-widget.bw-min .bw-footer { display: none; }

  .bw-hdr-btn {
    width: 22px; height: 22px;
    display: grid; place-items: center;
    background: transparent; border: none;
    color: var(--fg-2); cursor: pointer;
    border-radius: 4px; font-size: 11px;
    flex-shrink: 0;
  }
  .bw-hdr-btn:hover { color: var(--fg-0); background: rgba(255,255,255,.06); }

  .bw-urlbar {
    display: flex; align-items: center; gap: 4px;
    padding: 6px 8px;
    border-bottom: 1px solid var(--glass-bd);
    background: rgba(0,212,255,.02);
  }
  .bw-urlbar input {
    flex: 1;
    padding: 5px 10px;
    background: var(--bg-3);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-sm);
    color: var(--fg-0);
    font-family: 'JetBrains Mono', monospace;
    font-size: 11.5px;
    outline: none;
  }
  .bw-urlbar input:focus { border-color: rgba(0,212,255,.3); }

  .bw-btn {
    padding: 4px 10px;
    background: rgba(255,255,255,.03);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-sm);
    color: var(--fg-1);
    cursor: pointer;
    font-family: inherit;
    font-size: 12px;
    min-width: 28px;
    text-align: center;
    transition: all .12s var(--ease);
  }
  .bw-btn:hover { color: var(--fg-0); background: rgba(0,212,255,.06); border-color: rgba(0,212,255,.2); }
  .bw-btn.bw-go { background: var(--accent-soft); color: var(--accent); border-color: rgba(0,212,255,.25); padding: 4px 14px; }
  .bw-btn.bw-go:hover { background: rgba(0,212,255,.18); }

  .bw-ctrlbar {
    display: flex; align-items: center; gap: 4px;
    padding: 5px 8px;
    border-bottom: 1px solid var(--glass-bd);
    background: rgba(0,0,0,.15);
    font-size: 11px;
    flex-wrap: wrap;
  }
  .bw-ctrlbar .bw-lbl {
    font-size: 10px; font-weight: 600;
    letter-spacing: .08em; text-transform: uppercase;
    color: var(--fg-2);
    margin-right: 4px;
  }
  .bw-ctrlbar .bw-sep {
    width: 1px; height: 16px;
    background: var(--glass-bd);
    margin: 0 4px;
  }
  .bw-input {
    padding: 4px 8px;
    background: var(--bg-3);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-sm);
    color: var(--fg-0);
    font-family: 'JetBrains Mono', monospace;
    font-size: 11px;
    outline: none;
    width: 110px;
  }
  .bw-input:focus { border-color: rgba(0,212,255,.3); }
  .bw-status {
    flex: 1;
    font-size: 10.5px;
    color: var(--accent);
    font-family: 'JetBrains Mono', monospace;
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
    padding-left: 6px;
  }
  .bw-auto {
    display: inline-flex; align-items: center; gap: 4px;
    font-size: 10.5px;
    color: var(--fg-2);
    cursor: pointer;
    white-space: nowrap;
  }
  .bw-auto input { accent-color: var(--accent); cursor: pointer; }

  .bw-viewport {
    position: relative;
    width: 100%;
    background: #05080f;
    height: 440px;
    overflow: hidden;
    display: flex; align-items: center; justify-content: center;
  }
  .bw-viewport img {
    max-width: 100%;
    max-height: 100%;
    object-fit: contain;
    cursor: crosshair;
    background: #05080f;
  }
  .bw-placeholder {
    color: var(--fg-3);
    font-size: 12.5px;
    font-style: italic;
  }
  .bw-crosshair {
    position: absolute;
    width: 22px; height: 22px;
    border: 2px solid var(--accent);
    border-radius: 50%;
    transform: translate(-50%, -50%);
    pointer-events: none;
    box-shadow: 0 0 0 1px rgba(0,0,0,.6), 0 0 12px var(--accent-glow);
    z-index: 10;
  }
  .bw-crosshair::before,
  .bw-crosshair::after {
    content: '';
    position: absolute;
    background: var(--accent);
    box-shadow: 0 0 6px var(--accent-glow);
  }
  .bw-crosshair::before { left: 50%; top: -8px; width: 1px; height: 36px; transform: translateX(-50%); }
  .bw-crosshair::after  { top: 50%; left: -8px; height: 1px; width: 36px; transform: translateY(-50%); }

  .bw-footer {
    display: flex; align-items: center; gap: 8px;
    padding: 6px 10px;
    border-top: 1px solid var(--glass-bd);
    background: rgba(0,0,0,.2);
    font-size: 10.5px;
  }
  .bw-footurl {
    flex: 1;
    color: var(--accent);
    font-family: 'JetBrains Mono', monospace;
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
    cursor: pointer;
  }
  .bw-footurl:hover { text-decoration: underline; }
  .bw-age { color: var(--fg-3); font-family: 'JetBrains Mono', monospace; }
  .bw-takeover-status { color: #ff7a87; font-weight: 600; }

  /* Navigation history strip */
  .bw-history {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 6px 10px;
    border-top: 1px solid var(--glass-bd);
    background: rgba(0,0,0,.18);
    overflow-x: auto;
    scrollbar-width: thin;
    flex-wrap: nowrap;
  }
  .bw-history::-webkit-scrollbar { height: 4px; }
  .bw-history::-webkit-scrollbar-thumb { background: rgba(255,255,255,.12); border-radius: 4px; }
  .bw-hist-chip {
    flex: 0 0 auto;
    background: rgba(255,255,255,.04);
    border: 1px solid var(--glass-bd);
    color: var(--fg-2);
    border-radius: 999px;
    padding: 3px 10px;
    font-size: 10.5px;
    font-family: 'JetBrains Mono', monospace;
    cursor: pointer;
    white-space: nowrap;
    transition: all .15s var(--ease);
    max-width: 240px;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .bw-hist-chip:hover {
    background: rgba(0,212,255,.10);
    border-color: rgba(0,212,255,.30);
    color: var(--fg-0);
  }
  .bw-hist-chip.bw-hist-active {
    background: rgba(0,212,255,.16);
    border-color: rgba(0,212,255,.45);
    color: var(--accent);
    font-weight: 600;
  }
  .bw-hist-more {
    flex: 0 0 auto;
    color: var(--fg-3);
    font-size: 10.5px;
    padding: 0 4px;
  }

  /* @-Tool progress panel */
  .attool-body {
    padding: 12px 14px;
    min-width: 400px;
    max-height: 520px;
    overflow-y: auto;
  }
  .attool-loading {
    padding: 24px 12px;
    text-align: center;
    font-size: 12px;
    color: var(--fg-3);
    font-style: italic;
  }
  .attool-head {
    display: flex; align-items: center; gap: 10px;
    padding-bottom: 10px;
    border-bottom: 1px solid var(--glass-bd);
    margin-bottom: 10px;
  }
  .attool-target {
    flex: 1; min-width: 0;
    font-size: 13px; font-weight: 500;
    color: var(--fg-0);
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
  }
  .attool-state {
    font-size: 10.5px;
    letter-spacing: .08em;
    text-transform: uppercase;
    padding: 3px 10px;
    border-radius: 999px;
    background: rgba(255,255,255,.04);
    color: var(--fg-2);
    font-weight: 600;
    font-family: 'JetBrains Mono', monospace;
  }
  .attool-state.running {
    background: rgba(245,181,68,.12);
    color: var(--warn);
    animation: pulse 1.6s var(--ease) infinite;
  }
  .attool-state.done { background: rgba(61,216,142,.12); color: var(--ok); }
  .attool-agents { display: flex; flex-direction: column; gap: 6px; }
  .attool-agent {
    display: grid; grid-template-columns: 24px 1fr auto;
    gap: 10px; align-items: center;
    padding: 8px 10px;
    background: rgba(255,255,255,.02);
    border: 1px solid var(--glass-bd);
    border-radius: var(--r-sm);
    transition: background .12s;
  }
  .attool-agent.done { background: rgba(61,216,142,.04); border-color: rgba(61,216,142,.15); }
  .attool-agent.running { background: rgba(245,181,68,.04); border-color: rgba(245,181,68,.15); }
  .attool-agent.failed { background: rgba(255,94,108,.05); border-color: rgba(255,94,108,.2); }
  .attool-agent-emj { font-size: 16px; line-height: 1; }
  .attool-agent-meta { min-width: 0; overflow: hidden; }
  .attool-agent-name { font-size: 12.5px; color: var(--fg-0); font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .attool-agent-sub { font-size: 10.5px; color: var(--fg-2); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .attool-agent-status {
    font-size: 10px; letter-spacing: .08em; text-transform: uppercase;
    padding: 2px 8px; border-radius: 999px;
    background: rgba(255,255,255,.04);
    color: var(--fg-2);
    font-family: 'JetBrains Mono', monospace;
  }
  .attool-agent-status.done { background: rgba(61,216,142,.12); color: var(--ok); }
  .attool-agent-status.running { background: rgba(245,181,68,.12); color: var(--warn); }
  .attool-agent-status.failed { background: rgba(255,94,108,.12); color: var(--bad); }

  /* Widget launcher list */
  .w-item {
    display: grid !important;
    grid-template-columns: 34px 1fr 30px;
    gap: 10px; align-items: center;
    padding: 8px 10px;
    border-radius: var(--r-sm);
    cursor: pointer;
    transition: background .12s var(--ease);
  }
  .w-item:hover { background: rgba(0,212,255,.06); }
  .w-item .ic {
    width: 34px; height: 34px;
    display: grid; place-items: center;
    font-size: 16px;
    background: rgba(0,212,255,.08);
    border-radius: var(--r-sm);
  }
  .w-item .info { min-width: 0; overflow: hidden; }
  .w-item .ttl { font-size: 12.5px; color: var(--fg-0); font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .w-item .sub { font-size: 10.5px; color: var(--fg-2); font-family: 'JetBrains Mono', monospace; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .w-item .go {
    width: 26px; height: 26px;
    display: grid; place-items: center;
    background: var(--accent-soft);
    border: 1px solid rgba(0,212,255,.2);
    border-radius: 50%;
    color: var(--accent);
    font-size: 10px;
    line-height: 0;
    cursor: pointer;
  }
  .w-item .go:hover { background: rgba(0,212,255,.18); }

  /* Task row inside Tasks pane */
  .tk-row {
    display: grid; grid-template-columns: 10px 1fr auto;
    gap: 10px; align-items: center;
    padding: 9px 10px;
    border-bottom: 1px solid rgba(255,255,255,.04);
    cursor: default;
    transition: background .12s var(--ease);
  }
  .tk-row[data-task-kind="swarm"],
  .tk-row[data-task-kind="at_tool"] { cursor: pointer; }
  .tk-row[data-task-kind="swarm"]:hover,
  .tk-row[data-task-kind="at_tool"]:hover { background: rgba(0,212,255,.04); }

  /* Tasks pane header — debug toggle + hidden-count hint */
  .tasks-header {
    display: flex; align-items: center; gap: 10px;
    padding: 10px 12px;
    border-bottom: 1px solid var(--glass-bd);
    background: rgba(122,162,255,.02);
    font-size: 11px;
  }
  .tasks-hint {
    color: var(--fg-2);
    font-weight: 500;
    flex: 1;
    cursor: help;
  }
  .tasks-debug-toggle {
    display: inline-flex; align-items: center; gap: 5px;
    color: var(--fg-3);
    font-family: 'JetBrains Mono', monospace;
    font-size: 10px;
    cursor: pointer;
    user-select: none;
  }
  .tasks-debug-toggle input {
    width: 11px; height: 11px;
    accent-color: var(--accent);
    margin: 0;
  }
  .tasks-hidden-chip {
    font-family: 'JetBrains Mono', monospace;
    font-size: 10px;
    color: var(--fg-3);
    background: rgba(255,255,255,.03);
    border: 1px solid rgba(255,255,255,.06);
    padding: 2px 6px;
    border-radius: 999px;
    cursor: help;
  }
  .tasks-section-label {
    font-size: 10px; font-weight: 600;
    color: var(--fg-2);
    letter-spacing: .14em;
    text-transform: uppercase;
    padding: 14px 10px 6px;
  }
    padding: 9px 8px;
    border-bottom: 1px solid rgba(255,255,255,.04);
  }
  .tk-row:last-child { border-bottom: none; }
  .tk-row .led { width: 8px; height: 8px; border-radius: 50%; }
  .tk-row .led.running { background: var(--warn); box-shadow: 0 0 6px rgba(245,181,68,.5); animation: pulse 1.4s var(--ease) infinite; }
  .tk-row .led.done { background: var(--ok); }
  .tk-row .led.fail { background: var(--bad); }
  .tk-row .ttl { font-size: 12.5px; color: var(--fg-0); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 500; }
  .tk-row .meta { font-size: 10.5px; color: var(--fg-2); font-family: 'JetBrains Mono', monospace; }
  .tk-row .stat { font-size: 10px; color: var(--fg-2); letter-spacing: .1em; text-transform: uppercase; }
  .tk-row .stat.running { color: var(--warn); }
  .tk-row .stat.fail { color: var(--bad); }
  .tk-row .stat.done { color: var(--ok); }

  /* Chain step badge on Kali bubbles during tool chains */
  .chain-badge {
    display: inline-block;
    font-family: 'JetBrains Mono', monospace;
    font-size: 10px;
    font-weight: 600;
    color: var(--warn);
    background: rgba(245,181,68,.08);
    border: 1px solid rgba(245,181,68,.2);
    padding: 1px 7px;
    border-radius: 999px;
    margin-left: 8px;
    letter-spacing: .02em;
  }
  /* Yellow warning banner when chain goes deep */
  .chain-depth-warn {
    display: flex; align-items: center; gap: 10px;
    padding: 8px 14px;
    margin: 6px 0;
    background: rgba(245,181,68,.06);
    border: 1px solid rgba(245,181,68,.25);
    border-radius: var(--r-sm);
    font-size: 12px;
    color: var(--warn);
  }
  .chain-stop-btn {
    padding: 4px 10px;
    background: rgba(245,181,68,.12);
    border: 1px solid rgba(245,181,68,.3);
    border-radius: var(--r-sm);
    color: var(--warn);
    font-size: 11px;
    font-weight: 600;
    cursor: pointer;
    font-family: inherit;
  }
  .chain-stop-btn:hover { background: rgba(245,181,68,.22); }

  /* Thinking strip at bottom of right panel */
  .thinking-strip {
    border-top: 1px solid var(--glass-bd);
    background: rgba(0,212,255,.02);
    padding: 10px 12px;
  }
  .thinking-strip-head {
    display: flex; align-items: center; gap: 8px;
    margin-bottom: 8px;
    font-size: 11.5px;
    color: var(--fg-2);
  }
  .thinking-strip-head .led {
    width: 7px; height: 7px; border-radius: 50%;
    background: var(--accent);
    box-shadow: 0 0 6px var(--accent-glow);
    animation: pulse 2.4s var(--ease) infinite;
  }
  .thinking-strip-head .title {
    color: var(--fg-0); font-weight: 600; font-size: 12px;
  }
  .thinking-strip-head .status {
    margin-left: auto;
    font-family: 'JetBrains Mono', monospace;
    font-size: 10.5px;
    color: var(--fg-2);
  }
  .thinking-strip-body {
    display: flex; flex-direction: column; gap: 3px;
  }
  .thinking-strip-body .step {
    display: flex; align-items: center; gap: 8px;
    padding: 3px 2px;
    font-size: 11.5px;
    color: var(--fg-2);
  }
  .thinking-strip-body .step.done { color: var(--fg-1); }
  .thinking-strip-body .step.active { color: var(--accent); }
  .thinking-strip-body .step .dot {
    width: 10px; height: 10px;
    border-radius: 50%;
    border: 1.5px solid var(--fg-3);
    display: grid; place-items: center;
    flex-shrink: 0;
  }
  .thinking-strip-body .step.done .dot {
    background: var(--ok); border-color: var(--ok);
  }
  .thinking-strip-body .step.done .dot::after {
    content: ''; width: 4px; height: 2px;
    border-left: 1.5px solid #04141a;
    border-bottom: 1.5px solid #04141a;
    transform: rotate(-45deg) translate(0, -1px);
  }
  .thinking-strip-body .step.active .dot {
    border-color: var(--accent);
  }
  .thinking-strip-body .step.active .dot::after {
    content: ''; width: 4px; height: 4px;
    border-radius: 50%; background: var(--accent);
    box-shadow: 0 0 6px var(--accent-glow);
    animation: pulse 1.6s var(--ease) infinite;
  }
</style>


<!-- =======================================================
     MARKUP
     ======================================================= -->
<?php
$pColor = $presence['color']   ?? '#3dd88e';
$pStatus= $presence['status']  ?? 'ALIVE';
$pPulse = $presence['pulse']   ?? '♥';
$pCount = (int)($presence['messages_count'] ?? 0);
$pMood  = $presence['mood']    ?? '';
?>
<div class="sitebar">
  <a href="kali_home.php" class="sitebar-home" title="Back to Home">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
    Home
  </a>
  <span class="sitebar-badge clickable" id="aliveBadge" style="background: <?= htmlspecialchars($pColor) ?>20; color: <?= htmlspecialchars($pColor) ?>; border: 1px solid <?= htmlspecialchars($pColor) ?>40;" title="Open Kali's Mind">
    <span><?= htmlspecialchars($pPulse) ?></span>
    <?= htmlspecialchars($pStatus) ?>
  </span>
  <span class="sitebar-badge clickable" id="modelBadge" style="background: rgba(167,139,250,0.10); color:#a78bfa; border:1px solid rgba(167,139,250,.30); font-family: 'JetBrains Mono', monospace; letter-spacing: 0.2px;" title="Active model. Change in Settings → Models." onclick="window.open('settings.php#models','_blank')">
    <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" style="opacity:0.85"><circle cx="12" cy="12" r="3"/><path d="M12 1v2M12 21v2M4.2 4.2l1.4 1.4M18.4 18.4l1.4 1.4M1 12h2M21 12h2M4.2 19.8l1.4-1.4M18.4 5.6l1.4-1.4"/></svg>
    <span id="hdrModel"><?= htmlspecialchars($default_model) ?></span>
  </span>
  <span class="sitebar-badge clickable" id="memoriesBadge" style="background: rgba(0,212,255,0.1); color:#00d4ff; border:1px solid rgba(0,212,255,.25);" title="Open Kali Mirror">
    <span id="hdrMemories"><?= number_format($pCount) ?></span> memories
  </span>
  <?php if ($pMood): ?>
  <span class="sitebar-badge clickable" id="moodBadge" style="background: rgba(255,193,7,0.1); color:#ffc107; border:1px solid rgba(255,193,7,.25);" title="Open Personality settings">
    <?= htmlspecialchars($pMood) ?>
  </span>
  <?php endif; ?>
  <span class="sitebar-datetime" id="siteDatetime"><?= htmlspecialchars($current_datetime) ?></span>

    <div class="sitebar-right">
    <span class="sitebar-version" id="cwVersion" title="Click for what's new" style="cursor:pointer;">Basic Mode · <?= htmlspecialchars(KALI_VERSION_DISPLAY, ENT_QUOTES) ?></span>
    <a href="help.php" class="sitebar-help" title="Help &amp; getting started" style="font-size: 0.78rem; color: var(--fg-2, #6b7588); text-decoration: none; padding: 3px 8px; border-radius: 6px; margin-right: 6px; transition: all .15s;" onmouseover="this.style.color='#00d4ff';this.style.background='rgba(0,212,255,0.08)'" onmouseout="this.style.color='';this.style.background='transparent'">❓ Help</a>
    <span class="sitebar-user">Welcome, <strong><?= htmlspecialchars($_cw_user_greeting) ?></strong></span>
    <a href="logout.php" class="sitebar-logout">Logout</a>
  </div>
</div>

<div class="app">
  <!-- Floating widget canvas (absolute/fixed widgets float above the app) -->
  <div id="widgetCanvasLayer" aria-hidden="false"></div>


  <!-- ========== SIDEBAR ========== -->
  <aside class="sidebar">
    <div class="brand">
      <div class="brand-logo">K</div>
      <div>
        <div class="brand-name" id="brandName"><?= htmlspecialchars(strtoupper(trim((string)($settings['ai_name'] ?? 'Kali')) ?: 'KALI')) ?></div>
        <div class="brand-sub">Autonomous AI</div>
      </div>
    </div>

    <nav class="nav">
      <div class="nav-item active" data-page="chat_window.php">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
        Chats
      </div>
      <div class="nav-item" data-page="memory.php" data-newtab="1">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2a8 8 0 0 0-8 8c0 4 3 7 3 7l-1 5 4-2 2 1 2-1 4 2-1-5s3-3 3-7a8 8 0 0 0-8-8z"/></svg>
        Memory
      </div>
      <div class="nav-item" data-page="knowledge.php" data-newtab="1">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
        Knowledge
      </div>
      <div class="nav-item" data-page="widgets.php" data-newtab="1">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.8-3.8a6 6 0 0 1-7.9 7.9l-7 7a2.1 2.1 0 0 1-3-3l7-7a6 6 0 0 1 7.9-7.9l-3.8 3.8z"/></svg>
        Widgets
      </div>
      <div class="nav-item" data-page="contacts.php" data-newtab="1">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        Contacts
      </div>
      <div class="nav-item" data-page="calendar.php" data-newtab="1">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
        Calendar
      </div>
      <div class="nav-item" data-page="cron.php" data-newtab="1">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
        Cron Jobs
      </div>
      <div class="nav-item" data-page="email.php" data-newtab="1">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
        Email
      </div>
      <div class="nav-item" data-page="coding.php" data-newtab="1">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>
        Coder
      </div>
      <div class="nav-item" data-page="settings.php#security" data-newtab="1">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
        Security
      </div>
      <div class="nav-item" data-page="settings.php" data-newtab="1">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
        Settings
      </div>
    </nav>

    <div class="side-section">
      <div class="side-label mind-label-row" id="mindLabel">
        <span>Kali's Mind</span>
        <button class="mind-help-btn" id="mindHelpBtn" title="What does this panel show?" aria-label="About Kali's Mind">?</button>
      </div>
      <div class="mind-panel" id="mindPanel">
        <div class="mind-tabs" role="tablist">
          <button class="mind-tab active" data-tab="learned" role="tab" title="Lessons Kali has learned — patterns, tool syntax, workflows she extracted from tasks">
            <span class="mt-emj">📘</span><span>Learned</span><span class="mt-dot"></span>
          </button>
          <button class="mind-tab" data-tab="corrected" role="tab" title="Error→fix pairs Kali has self-corrected — mistakes she knows not to repeat">
            <span class="mt-emj">🔧</span><span>Fixed</span><span class="mt-dot"></span>
          </button>
          <button class="mind-tab" data-tab="thinking" role="tab" title="Kali's conscious thoughts — pushed by reflection, metacognition, and dream engines">
            <span class="mt-emj">💭</span><span>Think</span><span class="mt-dot"></span>
          </button>
        </div>
        <div class="mind-body" id="mindBody" role="tabpanel" title="Click to open the full Kali Mind dashboard">
          <div class="mind-headline">
            <span class="mind-big-num" id="mindNum" title="Total count across all time">—</span>
            <span class="mind-trend flat" id="mindTrend" title="Trend based on today's rate vs the 7-day daily average">→</span>
          </div>
          <svg class="mind-spark" id="mindSpark" viewBox="0 0 140 34" preserveAspectRatio="none" aria-hidden="true"><title>14-day activity — each bar is one day. Rightmost bar is today.</title></svg>
          <div class="mind-session-row zero" id="mindSession" title="New entries since you opened this chat window">
            <span class="ms-dot"></span>
            <span class="ms-count" id="mindSessionCount">0</span>
            <span class="ms-label" id="mindSessionLabel">this session</span>
          </div>
          <div class="mind-preview empty" id="mindPreview" title="Most recent entry — scrolls automatically if long. Click to open in Kali Mind.">Loading…</div>
          <div class="mind-meta">
            <span class="mind-cat-dot" id="mindCatDot" title="Category color"></span>
            <span id="mindCatText" title="Entry category">—</span>
            <span style="margin-left:auto" id="mindWhen" title="How long ago this entry was recorded"></span>
          </div>
        </div>
      </div>
    </div>

    <div class="ops-line">
      <span class="led"></span>
      All systems operational
    </div>
  </aside>

  <!-- ========== MAIN ========== -->
  <main class="main">
    <!-- top bar -->
    <div class="topbar">
      <button class="pill" id="pill-session" title="Switch session">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/></svg>
        <span id="pill-session-name">Active Session</span>
        <span class="pill-badge" id="pill-session-count" title="Messages in this session" style="display:none;">0</span>
        <span class="pill-badge pill-tok-badge" id="pill-session-tokens" title="Total tokens used in this session (in + out)" style="display:none;">0</span>
        <svg class="carat" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
      </button>
      <div class="spacer"></div>
      <button class="btn-primary" id="newChatBtn">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
        New Chat
      </button>
      <button class="icon-btn" title="Search current session" id="searchBtn">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
      </button>
      <button class="icon-btn" title="Widgets" id="widgetsBtn">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
      </button>
    </div>

    <!-- session search strip (hidden by default, toggled by search icon) -->
    <div class="search-strip" id="searchStrip">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" style="color:var(--fg-2)"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
      <input id="searchInput" placeholder="Search current session...">
      <span class="search-count" id="searchCount"></span>
      <button class="icon-btn" id="searchPrev" title="Previous match">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><polyline points="18 15 12 9 6 15"/></svg>
      </button>
      <button class="icon-btn" id="searchNext" title="Next match">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
      </button>
      <button class="icon-btn" id="searchClose" title="Close (Esc)">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>

    <!-- stream -->
    <div class="stream" id="stream">
      <!-- Welcome state rendered by JS on load -->
    </div>
    <!-- Floating "scroll to bottom" button (shown when user scrolls up) -->
    <button class="scroll-bottom-btn" id="scrollBottomBtn" title="Jump to latest">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2"><polyline points="6 9 12 15 18 9"/></svg>
    </button>

    <!-- composer -->
    <div class="composer-wrap">
      <!-- @-mention floating menu -->
      <div class="mention-menu" id="mentionMenu"></div>
      <!-- Pending-image preview chip (shows when image pasted/attached) -->
      <div id="pendingImageChip" class="pending-image-chip" style="display:none">
        <img id="pendingImagePreview" alt="">
        <span class="pic-meta" id="pendingImageMeta">📋 image attached</span>
        <button class="pic-remove" id="pendingImageRemove" title="Remove image">✕</button>
      </div>
      <input type="file" id="attachInput" accept="image/*,.pdf,.docx,.txt,.md,.xlsx" style="display:none">
      <div class="composer">
        <textarea id="input" placeholder="Ask anything, @Kali..." rows="1"></textarea>
        <div class="composer-actions">
          <button class="cb" id="attachBtn" title="Attach file or image">
            <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M21.4 11l-9 9a5.8 5.8 0 0 1-8.2-8.2l9-9a3.9 3.9 0 0 1 5.5 5.5l-9 9a2 2 0 0 1-2.8-2.8l8.5-8.4"/></svg>
          </button>
          <button class="cb" id="micBtn" title="Record voice message">
            <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M19 10a7 7 0 0 1-14 0M12 19v3"/></svg>
          </button>
          <button class="cb" id="voiceBtn" title="Toggle Kali's voice (TTS)">
            <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><line x1="23" y1="9" x2="17" y2="15"/><line x1="17" y1="9" x2="23" y2="15"/></svg>
          </button>
          <button class="cb" id="swarmBtn" title="Launch Swarm Intelligence">
            <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><circle cx="5" cy="6" r="2"/><circle cx="19" cy="6" r="2"/><circle cx="5" cy="18" r="2"/><circle cx="19" cy="18" r="2"/><line x1="7" y1="7" x2="10" y2="10"/><line x1="17" y1="7" x2="14" y2="10"/><line x1="7" y1="17" x2="10" y2="14"/><line x1="17" y1="17" x2="14" y2="14"/></svg>
          </button>
          <button class="tool-sel" id="toolsBtn">
            Tools
            <svg class="carat" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
          </button>
          <span class="send-hint">Press <kbd style="font-family:'JetBrains Mono',monospace">↵</kbd> to send</span>
          <button class="send-btn" title="Send" id="sendBtn">
            <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
          </button>
        </div>
      </div>
    </div>
  </main>

  <!-- ========== RIGHT PANEL (Terminal / Sessions / Tasks) ========== -->
  <aside class="right" id="rightPanel">
    <div class="right-resize" id="rightResize" title="Drag to resize"></div>
    <button class="right-toggle" id="rightToggle" title="Collapse/expand panel">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2"><polyline points="9 18 15 12 9 6"/></svg>
    </button>
    <div class="rtabs">
      <button class="rtab active" data-pane="terminal" title="Terminal">
        <span class="rtab-ic" style="color:#00d4ff">📟</span>
        <span class="rtab-lbl">Terminal</span>
      </button>
      <button class="rtab" data-pane="sessions" title="Sessions">
        <span class="rtab-ic" style="color:#f5b544">📂</span>
        <span class="rtab-lbl">Sessions</span>
      </button>
      <button class="rtab" data-pane="tasks" title="Tasks">
        <span class="rtab-ic" style="color:#a78bfa">⚙️</span>
        <span class="rtab-lbl">Tasks</span>
      </button>
      <button class="rtab" data-pane="thinking" title="Thinking">
        <span class="rtab-ic" style="color:#7aa2ff">🧠</span>
        <span class="rtab-lbl">Thinking</span>
      </button>
    </div>

    <!-- Terminal pane -->
    <div class="rpane active" id="rpane-terminal">
      <div class="rpane-body" id="termBody">
        <div class="term-line info">Kali Basic Mode — Direct Ollama connection</div>
        <div class="term-line dim">Running on native Kali stack.</div>
        <div class="term-line dim">────────────────────────────────</div>
      </div>
    </div>

    <!-- Sessions pane -->
    <div class="rpane" id="rpane-sessions">
      <div class="rpane-toolbar">
        <input class="rpane-search" id="sessSearch" placeholder="Search sessions...">
        <button class="rpane-btn" id="sessNewProj" title="New project">📁</button>
        <button class="rpane-btn" id="sessNew" title="New session">+</button>
      </div>
      <div class="rpane-body" id="sessBody">
        <div class="rpane-empty">Loading sessions...</div>
      </div>
    </div>

    <!-- Tasks pane -->
    <div class="rpane" id="rpane-tasks">
      <div class="rpane-body" id="tasksBody">
        <div class="rpane-empty">Loading tasks...</div>
      </div>
    </div>

    <!-- Thinking pane -->
    <div class="rpane" id="rpane-thinking">
      <div class="rpane-toolbar" style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
        <label class="switch">
          <input type="checkbox" id="thinkToggle" <?= $thinking_default ? 'checked' : '' ?>>
          <span class="slider"></span>
          <span class="switch-label">Thinking</span>
        </label>
        <button class="rpane-help" id="thinkHelp" title="What is thinking mode?">?</button>
        <button class="rpane-btn" id="thinkClear" title="Clear thinking log" style="margin-left:auto">🧹</button>
      </div>
      <div class="rpane-toolbar autonomy-row" style="display:flex; align-items:center; gap:10px;">
        <span class="autonomy-label">🎚 Autonomy</span>
        <input type="range" id="autonomySlider" min="1" max="50" value="25" class="autonomy-slider">
        <span class="autonomy-val" id="autonomyVal">25</span>
        <span class="autonomy-hint" title="Max command chain depth — how many rounds of [CMD] follow-ups Kali can run before stopping">max chain</span>
        <button class="rpane-help" id="autonomyHelp" title="What is autonomy?">?</button>
      </div>
      <div class="think-steps-inline" id="thinking-steps">
        <div class="step" data-step="understand"><span class="dot"></span> Understanding</div>
        <div class="step" data-step="context"><span class="dot"></span> Memory context</div>
        <div class="step" data-step="generate"><span class="dot"></span> Generating</div>
        <div class="step" data-step="done"><span class="dot"></span> Complete</div>
      </div>
      <div class="think-label-inline" id="thinking-label">Idle</div>
      <div class="rpane-body" id="thinkBody">
        <div class="rpane-empty" id="thinkEmpty">Kali's chain-of-thought will stream here when enabled.<br><br>Toggle the switch above to turn it on.</div>
      </div>
    </div>

    <!-- Live System Status (always visible at bottom of right panel) -->
    <div class="thinking-strip" id="sysStatus">
      <div class="thinking-strip-head">
        <span class="led"></span>
        <span class="title">System Status</span>
        <span class="status" id="sysStatusSummary">Idle</span>
      </div>
      <div class="sys-rows" id="sysRows">
        <div class="sys-row-empty">All quiet. Nothing running.</div>
      </div>
    </div>
  </aside>

  <!-- ========== BOTTOM STATUS BAR ========== -->
  <div class="statusbar">
    <span class="sb-item"><span class="led"></span> Kali</span>
    <span class="sb-item" id="sb-source"><span class="led ok"></span> <span id="sb-source-label">Local</span></span>
    <span class="sb-item" id="sb-model"><span class="led"></span> <span id="sb-model-name"><?= htmlspecialchars($default_model) ?></span></span>
    <span class="sb-item"><span class="led ok"></span> Autonomous</span>
    <span class="sb-item" id="sb-tokens" style="display:none;">🧠 <span id="sb-tok-count">0</span> tok · <span id="sb-tok-rate">0</span> tok/s · <span id="sb-tok-time">0</span>s</span>
    <div class="sb-right">
      <span class="sb-item" id="sb-ctx"><?= number_format($context_size) ?> ctx</span>
      <span class="sb-item" id="sb-health" data-hint="Connection to the Ollama backend.&#10;Probes /api/tags every 30s.&#10;&#10;🟢 Healthy — responds in &lt; 800ms&#10;🟡 Slow — responds but laggy (cloud, network, or Ollama under load)&#10;🔴 Offline — backend unreachable" data-hint-pos="top-right">
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.55a11 11 0 0 1 14 0M1.42 9a16 16 0 0 1 21.16 0M8.53 16.11a6 6 0 0 1 6.95 0M12 20h.01"/></svg>
        <span id="sb-health-label">Connecting</span>
      </span>
      <button class="sb-item sb-help" id="sb-help" title="What's new + status bar legend" aria-label="Help">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
      </button>
    </div>
  </div>

  <!-- ========== POPOVERS ========== -->
  <div class="pop" id="pop-recent-sessions" style="min-width:320px;">
    <div class="pop-head">
      <div style="font-size:12.5px; font-weight:600; color:var(--fg-0);">Active Sessions</div>
      <a class="panel-link" id="popRecentAll" style="margin-left:auto; font-size:11px; color:var(--accent); text-decoration:none; cursor:pointer;">View all ↗</a>
    </div>
    <div id="popRecentList"><div class="pop-empty">Loading…</div></div>
  </div>
  <div class="pop" id="pop-widgets" style="min-width:340px;">
    <div class="pop-head">
      <div style="font-size:12.5px; font-weight:600; color:var(--fg-0)">🪟 Widget Library</div>
      <a href="widgets.php" target="_blank" class="panel-link" style="margin-left:auto; font-size:11px; color:var(--accent); text-decoration:none;">Manage ↗</a>
    </div>
    <input class="pop-search" id="widgetSearch" placeholder="Search widgets...">
    <div id="widgetList"><div class="pop-empty">Loading widgets...</div></div>
  </div>

  <div class="pop" id="pop-tools" style="min-width:320px; max-width:380px;">
    <div class="pop-group-label">@-Tools</div>
    <div class="pop-item" data-tool="@OSINT">
      <span style="font-size:16px">🔍</span> OSINT Recon
      <span class="sub">@OSINT &lt;target&gt;</span>
    </div>
    <div class="pop-item" data-tool="@News">
      <span style="font-size:16px">📰</span> News Briefing
      <span class="sub">@News &lt;topic&gt;</span>
    </div>
    <div class="pop-item" data-tool="@Trading">
      <span style="font-size:16px">📈</span> Trading Analysis
      <span class="sub">@Trading &lt;symbol&gt;</span>
    </div>
    <div class="pop-item" data-tool="@Shopping">
      <span style="font-size:16px">🛒</span> Shopping Research
      <span class="sub">@Shopping &lt;product&gt;</span>
    </div>
    <div class="pop-item" data-tool="@Pentest">
      <span style="font-size:16px">🛡️</span> Pentest Scan
      <span class="sub">@Pentest &lt;target&gt;</span>
    </div>
    <div class="pop-item" data-tool="@Social">
      <span style="font-size:16px">🌐</span> Social Intel
      <span class="sub">@Social &lt;query&gt;</span>
    </div>
    <div class="pop-item" data-tool="@Swarm">
      <span style="font-size:16px">🐟</span> Swarm Intelligence
      <span class="sub">@Swarm &lt;question&gt;</span>
    </div>
    <div class="pop-divider"></div>
    <div class="pop-group-label">Actions</div>
    <div class="pop-item" id="toolOpenWidgets">
      <span style="font-size:14px">🗂️</span> Open Widgets
    </div>
  </div>

</div>

<script>
(() => {
  'use strict';

  // ============================================================
  // BOOT
  // ============================================================
  const BOOT = <?= json_encode($bootConfig, JSON_UNESCAPED_SLASHES) ?>;
  const API = BOOT.api_endpoint;

  const state = {
    sessionId: localStorage.getItem('kali_chat_window_session') || null,
    sessionTitle: 'New Session',
    model: BOOT.default_model,
    source: BOOT.default_source,     // 'local' | 'host' | 'cloud'
    history: [],                     // {role, content}
    sending: false,
    abort: null,
    voiceEnabled: !!(BOOT.voice?.auto_play),
    voiceEngine: BOOT.voice?.engine || 'piper',
    voiceName: BOOT.voice?.voice || 'en_US-amy-medium',
    voiceSpeed: BOOT.voice?.speed || 1.0,
    recording: false,
    mediaRecorder: null,
    audioChunks: [],
    modelsCache: {},                 // per-source cache
    tokBudget: BOOT.performance?.max_tokens || 2000,
    sessionTokens: 0,                // running total of tokens used in current session
  };

  // ============================================================
  // DOM
  // ============================================================
  const $ = (id) => document.getElementById(id);
  const $stream   = $('stream');
  const $input    = $('input');
  const $sendBtn  = $('sendBtn');
  const $newChat  = $('newChatBtn');
  const $thSteps  = $('thinking-steps');
  const $thLabel  = $('thinking-label');

  // ============================================================
  // HELPERS
  // ============================================================
  const escapeHtml = (s) => String(s)
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;').replace(/'/g, '&#39;');

  function renderMarkdown(md) {
    if (!md) return '';
    let s = md;

    // Code fences ``` ... ```
    s = s.replace(/```(\w+)?\n?([\s\S]*?)```/g, (_, lang, code) =>
      `<pre><code>${escapeHtml(code.replace(/\n$/, ''))}</code></pre>`);
    s = s.replace(/`([^`]+)`/g, (_, c) => `<code>${escapeHtml(c)}</code>`);

    // Protect already-generated tags so we don't double-escape
    const parts = s.split(/(<pre><code>[\s\S]*?<\/code><\/pre>|<code>[^<]*<\/code>)/);

    s = parts.map((p, i) => {
      if (i % 2 === 1) return p;
      let t = escapeHtml(p);

      // ============================================================
      // RICH MEDIA — inline images + video embed buttons
      // Route all external http/https images through image_proxy.php to
      // avoid mixed-content blocks and broken images over HTTPS.
      // ============================================================
      const prox = (u) => 'image_proxy.php?url=' + encodeURIComponent(u);

      // 1) Markdown image: ![alt](https://...) or ![alt](http://...)
      t = t.replace(/!\[([^\]]*)\]\((https?:\/\/[^)]+)\)/g,
        (m, alt, url) => `<div class="md-img"><img src="${prox(url)}" alt="${alt}" loading="lazy" onclick="window.open(this.src,'_blank')" onerror="this.parentElement.style.display='none'"></div>`);

      // 2) Markdown image: ![alt](/home|/tmp|/mnt/...)
      t = t.replace(/!\[([^\]]*)\]\((\/(?:home\/kali|tmp|mnt)\/[^)]+\.(?:png|jpg|jpeg|gif|webp|bmp|svg))\)/gi,
        (m, alt, path) => `<div class="md-img"><img src="serve_image.php?path=${encodeURIComponent(path)}" alt="${alt}" loading="lazy" onclick="window.open(this.src,'_blank')"></div>`);

      // 3) Markdown image: ![alt](~/path)
      t = t.replace(/!\[([^\]]*)\]\((~\/[^)]+\.(?:png|jpg|jpeg|gif|webp|bmp|svg))\)/gi,
        (m, alt, path) => {
          const abs = path.replace('~', '/home/kali');
          return `<div class="md-img"><img src="serve_image.php?path=${encodeURIComponent(abs)}" alt="${alt}" loading="lazy" onclick="window.open(this.src,'_blank')"></div>`;
        });

      // 4) Bold, italic
      t = t.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
      t = t.replace(/\*([^*\n]+)\*/g, '<em>$1</em>');

      // 5) Markdown links [text](https://...) — AFTER images are consumed
      t = t.replace(/\[([^\]]+)\]\((https?:\/\/[^)]+)\)/g,
        '<a href="$2" target="_blank" rel="noopener">$1</a>');

      // 6) Inline .gif URLs → render as image (via proxy)
      t = t.replace(/(?<!["'>])(https?:\/\/[^\s<]+\.gif)(?=[\s<]|$)/gi,
        (m, url) => `<div class="md-img"><img src="${prox(url)}" alt="gif" loading="lazy"></div>`);

      // 7) Absolute paths to images in plain text → serve_image.php
      t = t.replace(/(?:^|[\s>])(\/(?:home\/kali|tmp|mnt)\/[^\s<"']+\.(?:png|jpg|jpeg|gif|webp|bmp|svg))/gi,
        (m, path) => ` <div class="md-img"><img src="serve_image.php?path=${encodeURIComponent(path.trim())}" loading="lazy" onclick="window.open(this.src,'_blank')"></div>`);

      // 8) Tilde paths ~/path/to/image.png
      t = t.replace(/(?:^|[\s>])(~\/[^\s<"']+\.(?:png|jpg|jpeg|gif|webp|bmp|svg))/gi,
        (m, path) => {
          const abs = path.trim().replace('~', '/home/kali');
          return ` <div class="md-img"><img src="serve_image.php?path=${encodeURIComponent(abs)}" loading="lazy" onclick="window.open(this.src,'_blank')"></div>`;
        });

      // 9) Relative image paths (uploads/ and generated_images/)
      t = t.replace(/(?:^|\s)(uploads\/[^\s<"']+\.(?:png|jpg|jpeg|gif|webp))/gi,
        (m, path) => ` <div class="md-img"><img src="${path}" loading="lazy" onclick="window.open(this.src,'_blank')"></div>`);
      t = t.replace(/(?:^|\s)((?:workspace\/)?generated_images\/[^\s<"'*]+\.(?:png|jpg|jpeg|gif|webp))/gi,
        (m, path) => ` <div class="md-img"><img src="serve_image.php?path=${encodeURIComponent(path)}" loading="lazy" onclick="window.open(this.src,'_blank')"></div>`);

      // 10) Plain bare URLs → clickable links (not already in a tag)
      t = t.replace(/(?<!["=>])(https?:\/\/[^\s<"']+)(?![^<]*>)/g,
        '<a href="$1" target="_blank" rel="noopener">$1</a>');

      // 11) Lists
      t = t.replace(/(^|\n)([-*] .+(?:\n[-*] .+)*)/g, (m, lead, block) => {
        const items = block.split(/\n/).map(l => l.replace(/^[-*] /, '').trim()).map(x => `<li>${x}</li>`).join('');
        return `${lead}<ul>${items}</ul>`;
      });
      t = t.replace(/(^|\n)((?:\d+\. .+)(?:\n\d+\. .+)*)/g, (m, lead, block) => {
        const items = block.split(/\n/).map(l => l.replace(/^\d+\. /, '').trim()).map(x => `<li>${x}</li>`).join('');
        return `${lead}<ol>${items}</ol>`;
      });

      // 12) Paragraphs
      t = t.split(/\n{2,}/).map(para => {
        if (/^<(ul|ol|pre|blockquote|h\d|div)/.test(para.trim())) return para;
        return `<p>${para.replace(/\n/g, '<br>')}</p>`;
      }).join('\n');
      return t;
    }).join('');

    return s;
  }

  // Post-process a bubble's content DOM: find YouTube/Vimeo links and add "Tab" + "Widget" buttons
  function enrichVideoLinks(bubble) {
    const content = bubble.querySelector('.content');
    if (!content) return;
    content.querySelectorAll('a[href]').forEach(link => {
      if (link.dataset.videoDone) return;
      const href = link.getAttribute('href') || '';
      let embedUrl = null, m;
      if ((m = href.match(/(?:youtube\.com\/watch\?v=|youtu\.be\/)([a-zA-Z0-9_-]{11})/))) {
        embedUrl = 'https://www.youtube.com/embed/' + m[1];
      } else if ((m = href.match(/vimeo\.com\/(\d+)/))) {
        embedUrl = 'https://player.vimeo.com/video/' + m[1];
      } else if ((m = href.match(/rumble\.com\/[\w-]+-(\w+)\.html/))) {
        embedUrl = 'https://rumble.com/embed/' + m[1] + '/';
      } else if ((m = href.match(/dailymotion\.com\/video\/([a-zA-Z0-9]+)/))) {
        embedUrl = 'https://www.dailymotion.com/embed/video/' + m[1];
      }
      if (!embedUrl) return;
      link.dataset.videoDone = '1';
      const wrap = document.createElement('span');
      wrap.className = 'vid-btns';
      wrap.innerHTML = `
        <button class="vid-btn vid-tab" title="Open in new tab">↗ Tab</button>
        <button class="vid-btn vid-widget" title="Play in popup player">▶ Widget</button>`;
      wrap.querySelector('.vid-tab').onclick = (e) => { e.preventDefault(); window.open(href, '_blank'); };
      wrap.querySelector('.vid-widget').onclick = (e) => {
        e.preventDefault();
        const w = 640, h = 400;
        const left = window.screenX + (window.innerWidth - w) / 2;
        const top  = window.screenY + (window.innerHeight - h) / 2;
        window.open(embedUrl, 'kali_video_player',
          `width=${w},height=${h},left=${left},top=${top},resizable=yes,scrollbars=no`);
      };
      link.parentNode.insertBefore(wrap, link.nextSibling);
    });
  }

  const nowHM = () => {
    const d = new Date();
    let h = d.getHours(), m = d.getMinutes();
    const ap = h >= 12 ? 'PM' : 'AM';
    h = h % 12; if (h === 0) h = 12;
    return `${h}:${String(m).padStart(2,'0')} ${ap}`;
  };

  /**
   * Date + time for message stamps. Always shows the date so you know
   * exactly when a message was sent, even within the same day.
   * Format: "May 11 · 10:28 AM" (same year) or "May 11, 2025 · 10:28 AM"
   * Accepts a JS Date, a number of millis, or falsy (defaults to now).
   */
  const nowDT = (when) => {
    const d = when instanceof Date ? when : (when ? new Date(when) : new Date());
    if (isNaN(d.getTime())) return nowHM();
    let h = d.getHours(), m = d.getMinutes();
    const ap = h >= 12 ? 'PM' : 'AM';
    h = h % 12; if (h === 0) h = 12;
    const time = `${h}:${String(m).padStart(2,'0')} ${ap}`;

    const now = new Date();
    const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    const datePart = (d.getFullYear() === now.getFullYear())
      ? `${months[d.getMonth()]} ${d.getDate()}`
      : `${months[d.getMonth()]} ${d.getDate()}, ${d.getFullYear()}`;
    return `${datePart} · ${time}`;
  };

  const scrollToBottom = () => {
    if (_userScrolledUp) return; // respect user's scroll position
    requestAnimationFrame(() => { $stream.scrollTop = $stream.scrollHeight; });
  };
  const forceScrollToBottom = () => {
    _userScrolledUp = false;
    requestAnimationFrame(() => { $stream.scrollTop = $stream.scrollHeight; });
    updateScrollToBottomBtn();
  };

  // Track whether user has scrolled up
  let _userScrolledUp = false;
  const SCROLL_THRESHOLD = 120; // px from bottom still counts as "at bottom"
  function updateScrollToBottomBtn() {
    const btn = document.getElementById('scrollBottomBtn');
    if (!btn) return;
    btn.classList.toggle('visible', _userScrolledUp);
  }

  const postJSON = async (action, body = {}) => {
    const r = await fetch(API, {
      method: 'POST',
      headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({ action, ...body }),
    });
    try { return await r.json(); } catch(e) { return { success:false, error:'bad response' }; }
  };

  // Wave 1.2 — Standalone command execution endpoint (independent of chat2.php)
  // Hits api/cmd_exec.php which runs LessonEnforcer guards before exec.
  // Falls back to the old toolcall_run_one path if the new endpoint is missing.
  async function execCommand(cmd) {
    try {
      const r = await fetch('api/cmd_exec.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          command: cmd,
          session_id: state.sessionId || '',  // Wave 1.3: enables session-based skill grouping
        }),
      });
      const d = await r.json();
      if (d && (d.success !== undefined)) return d;
    } catch (e) { /* fall through */ }
    // Fallback (only triggers if api/cmd_exec.php was deleted/broken)
    return await postJSON('toolcall_run_one', { command: cmd });
  }

  // ============================================================
  // SMART AUTO-SCROLL
  // Stick to bottom while streaming UNLESS user scrolls up.
  // Show a "jump to bottom" button when scrolled away.
  // ============================================================
  $stream.addEventListener('scroll', () => {
    const dist = $stream.scrollHeight - $stream.scrollTop - $stream.clientHeight;
    _userScrolledUp = dist > SCROLL_THRESHOLD;
    updateScrollToBottomBtn();
  });
  $('scrollBottomBtn').addEventListener('click', () => forceScrollToBottom());

  // ============================================================
  // TERMINAL LOG (writes to right-panel Terminal tab)
  // ============================================================
  function termLog(text, cls='') {
    const body = $('termBody');
    if (!body) return;
    const line = document.createElement('div');
    line.className = 'term-line' + (cls ? ' ' + cls : '');
    const t = new Date().toTimeString().slice(0,8);
    line.textContent = `[${t}] ${text}`;
    body.appendChild(line);
    if (body.childElementCount > 500) body.firstElementChild.remove();
    body.scrollTop = body.scrollHeight;
  }

  // ============================================================
  // THINKING PANEL ANIMATION
  // ============================================================
  function setThinkingStep(stepName, status='active') {
    $thSteps.querySelectorAll('.step.active').forEach(el => {
      el.classList.remove('active'); el.classList.add('done');
    });
    if (stepName === 'idle') {
      $thSteps.querySelectorAll('.step').forEach(el => el.classList.remove('active','done'));
      $thLabel.textContent = 'Idle'; return;
    }
    if (stepName === 'reset') {
      $thSteps.querySelectorAll('.step').forEach(el => el.classList.remove('active','done'));
      $thLabel.textContent = 'Current Step'; return;
    }
    const row = $thSteps.querySelector(`.step[data-step="${stepName}"]`);
    if (row) {
      if (status === 'done') row.classList.add('done');
      else row.classList.add('active');
    }
    $thLabel.textContent = 'Current Step';
  }

  // ============================================================
  // MESSAGE RENDERING
  // ============================================================
  function hideWelcome() {
    const w = $('welcome');
    if (w) w.remove();
  }

  // ── Message count badge — live-updates the number next to the session
  //    name in the topbar. Source of truth is the DOM (what user sees).
  //    Called on every append, delete, session load, and new-chat reset.
  //    When _suppressCountUpdate is true, skips (used during bulk session load
  //    to avoid N DOM reads on N messages — we do one final update at the end).
  let _suppressCountUpdate = false;
  function updateMessageCount(flash) {
    if (_suppressCountUpdate) return;
    const badge = document.getElementById('pill-session-count');
    if (!badge) return;
    const n = $stream.querySelectorAll('.msg').length;
    badge.textContent = String(n);
    badge.style.display = n > 0 ? '' : 'none';
    badge.title = `${n} message${n === 1 ? '' : 's'} in this session`;
    if (flash && n > 0) {
      badge.classList.remove('flash');
      void badge.offsetWidth;
      badge.classList.add('flash');
      setTimeout(() => badge.classList.remove('flash'), 600);
    }
  }

  // ── Session token total — running sum of input + output tokens per session.
  //    Persisted to localStorage so a page reload preserves the count.
  //    Hydrated from saved messages (assistant: tokens.total; user: char/4 estimate)
  //    when a session is loaded so existing sessions show real totals.
  function _tokKey(sid) { return sid ? `kali_cw_tokens:${sid}` : null; }

  function _formatTok(n) {
    if (n < 1000) return String(n);
    if (n < 10_000) return (n / 1000).toFixed(2) + 'k';
    if (n < 1_000_000) return Math.round(n / 100) / 10 + 'k';
    return (n / 1_000_000).toFixed(2) + 'M';
  }

  function _persistSessionTokens() {
    const k = _tokKey(state.sessionId);
    if (!k) return;
    try { localStorage.setItem(k, String(state.sessionTokens|0)); } catch(e) {}
  }

  function _loadStoredSessionTokens(sid) {
    const k = _tokKey(sid);
    if (!k) return 0;
    try {
      const v = parseInt(localStorage.getItem(k) || '0', 10);
      return Number.isFinite(v) && v >= 0 ? v : 0;
    } catch(e) { return 0; }
  }

  function updateSessionTokenBadge(flash) {
    const badge = document.getElementById('pill-session-tokens');
    if (!badge) return;
    const n = state.sessionTokens|0;
    badge.textContent = _formatTok(n);
    badge.style.display = n > 0 ? '' : 'none';
    badge.title = `${n.toLocaleString()} token${n === 1 ? '' : 's'} used in this session (in + out)`;
    if (flash && n > 0) {
      badge.classList.remove('flash');
      void badge.offsetWidth;
      badge.classList.add('flash');
      setTimeout(() => badge.classList.remove('flash'), 600);
    }
  }

  // Add tokens to the running total. Negative values are clamped to 0.
  function addSessionTokens(n, flash) {
    n = Math.max(0, n|0);
    if (!n) return;
    state.sessionTokens = (state.sessionTokens|0) + n;
    _persistSessionTokens();
    updateSessionTokenBadge(flash);
  }

  function resetSessionTokens() {
    state.sessionTokens = 0;
    const k = _tokKey(state.sessionId);
    if (k) { try { localStorage.removeItem(k); } catch(e) {} }
    updateSessionTokenBadge(false);
  }

  // Rough input-token estimate when no real count is available.
  // Standard heuristic: ~4 chars per token for English. Conservative — better
  // than nothing for user messages and historical loads.
  function estimateTokens(text) {
    if (!text) return 0;
    const s = String(text);
    return Math.max(1, Math.ceil(s.length / 4));
  }

  function appendUserMsg(text, imageUrl, ts) {
    hideWelcome();
    const el = document.createElement('div');
    el.className = 'msg';
    el.dataset.rawtext = text || '';
    el.dataset.role = 'user';
    const imgHtml = imageUrl ? `<img src="${escapeHtml(imageUrl)}" style="max-width:280px; max-height:280px; border-radius:8px; margin-bottom:8px; border:1px solid var(--glass-bd)">` : '';
    el.innerHTML = `
      <div class="avatar user">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
      </div>
      <div class="bubble">
        <div class="bubble-head">
          <span class="name">You</span>
          <span class="sep">·</span>
          <span>${escapeHtml(nowDT(ts))}</span>
        </div>
        <div class="bubble-body">${imgHtml}<p>${escapeHtml(text).replace(/\n/g,'<br>')}</p></div>
        <div class="msg-actions">
          <button class="msg-act" data-act="copy" title="Copy">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
          </button>
          <button class="msg-act" data-act="delete" title="Delete">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-2 14a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2"/></svg>
          </button>
        </div>
      </div>`;
    $stream.appendChild(el);
    if (!_suppressCountUpdate) scrollToBottom();
    updateMessageCount(true);
  }

  function appendKaliMsg(ts) {
    hideWelcome();
    const el = document.createElement('div');
    el.className = 'msg';
    el.dataset.role = 'kali';
    el.dataset.rawtext = '';
    el.innerHTML = `
      <div class="avatar kali">K</div>
      <div class="bubble">
        <div class="bubble-head">
          <span class="name">${escapeHtml(BOOT.ai_name || 'Kali')}</span>
          <span class="sep">·</span>
          <span class="time">${escapeHtml(nowDT(ts))}</span>
          <span class="tag">${escapeHtml(state.model)}</span>
          <span class="tag accent"><span class="led"></span> Native</span>
        </div>
        <div class="bubble-body">
          <div class="typing-dots" data-typing><span></span><span></span><span></span></div>
          <div class="content"></div>
          <div class="tools"></div>
          <div class="tok-badge" style="display:none" data-tok>
            🧠 <span data-tok-count>0</span> tok
            <span class="br">·</span>
            <span data-tok-rate>0</span> tok/s
            <span class="br">·</span>
            <span data-tok-time>0</span>s
          </div>
        </div>
        <div class="msg-actions">
          <button class="msg-act" data-act="copy" title="Copy">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
          </button>
          <button class="msg-act" data-act="speak" title="Speak">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M15.5 8.5a5 5 0 0 1 0 7M19 5a9 9 0 0 1 0 14"/></svg>
          </button>
          <button class="msg-act" data-act="delete" title="Delete">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-2 14a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2"/></svg>
          </button>
        </div>
      </div>`;
    $stream.appendChild(el);
    if (!_suppressCountUpdate) scrollToBottom();
    updateMessageCount(true);
    return el;
  }

  function setKaliContent(bubble, text) {
    const content = bubble.querySelector('.content');
    if (!content) return;
    const dots = bubble.querySelector('[data-typing]');
    if (dots) dots.remove();
    const displayText = (text || '').replace(/\[CMD\]([\s\S]*?)\[\/CMD\]/g, (_, cmd) =>
      '\n```bash\n' + cmd.trim() + '\n```\n'
    );
    content.innerHTML = renderMarkdown(displayText);
    enrichVideoLinks(bubble);
    const msgEl = bubble.closest('.msg');
    if (msgEl) msgEl.dataset.rawtext = text;
  }

  function setKaliTok(bubble, tok, elapsed) {
    const badge = bubble.querySelector('[data-tok]');
    if (!badge) return;
    badge.style.display = 'inline-flex';
    bubble.querySelector('[data-tok-count]').textContent = tok;
    bubble.querySelector('[data-tok-time]').textContent = elapsed.toFixed(1);
    const rate = elapsed > 0.1 ? (tok / elapsed).toFixed(1) : tok.toFixed(1);
    bubble.querySelector('[data-tok-rate]').textContent = rate;
    // Stash on bubble so caller (sendMessage) can read final count for session total
    bubble.dataset.toktotal = String(tok|0);
    // also update status bar
    $('sb-tokens').style.display = 'inline-flex';
    $('sb-tok-count').textContent = tok;
    $('sb-tok-rate').textContent = rate;
    $('sb-tok-time').textContent = elapsed.toFixed(1);
  }

  // ── Chain step badge + depth warning ──────────────────────────────
  // Shows "Step N/25" on the current Kali bubble during tool chains.
  // Warns when chain goes deep (>5 rounds) so Master can intervene.
  function updateChainBadge(bubble, step, max) {
    if (!bubble) return;
    let badge = bubble.querySelector('.chain-badge');
    if (!badge) {
      badge = document.createElement('span');
      badge.className = 'chain-badge';
      const head = bubble.querySelector('.bubble-head');
      if (head) head.appendChild(badge);
    }
    badge.textContent = `Step ${step}/${max}`;
    badge.title = `Tool chain round ${step} of ${max} max`;
  }
  function addChainDepthWarning() {
    const existing = $stream.querySelector('.chain-depth-warn');
    if (existing) return; // only show once per chain
    const el = document.createElement('div');
    el.className = 'chain-depth-warn';
    el.innerHTML = '⚠️ Chain running deep (5+ rounds). <button class="chain-stop-btn">Stop if drifting</button>';
    el.querySelector('.chain-stop-btn').addEventListener('click', () => {
      if (state.abort) state.abort.abort();
      el.remove();
      swToast('Chain stopped', 'info');
    });
    $stream.appendChild(el);
    scrollToBottom();
  }

  function appendThinkChunk(text) {
    if (!text) return;
    const body = $('thinkBody');
    const empty = $('thinkEmpty');
    if (empty) empty.remove();
    let chunk = body.querySelector('.think-chunk[data-live]');
    if (!chunk) {
      chunk = document.createElement('div');
      chunk.className = 'think-chunk';
      chunk.dataset.live = '1';
      chunk.innerHTML = `<div class="head"><span>💭 ${nowHM()}</span><span>streaming</span></div><div class="body"></div>`;
      body.appendChild(chunk);
    }
    chunk.querySelector('.body').textContent += text;
    body.scrollTop = body.scrollHeight;
  }
  function finalizeThinkChunk() {
    const live = $('thinkBody').querySelector('.think-chunk[data-live]');
    if (live) {
      live.removeAttribute('data-live');
      const head = live.querySelector('.head');
      if (head) head.children[1].textContent = 'done';
    }
  }

  function addErrorBanner(msg) {
    const el = document.createElement('div');
    el.className = 'err-banner';
    el.textContent = msg;
    $stream.appendChild(el);
    scrollToBottom();
  }

  // ============================================================
  // QUICK REPLY CHIPS — detect questions/offers in Kali's reply and
  // suggest tappable responses (mirrors chat2.php detectFollowUps)
  // ============================================================
  function detectFollowUps(text) {
    const suggestions = [];
    if (!text) return suggestions;
    const lower = text.toLowerCase();
    const lines = text.split('\n').map(l => l.trim()).filter(l => l.length > 0);
    const lastChunk = lines.slice(-5).join(' ');
    const lastLower = lastChunk.toLowerCase();

    // 1) Kali asks "Want me to ..." / "Should I ..." / "Would you like me to ..."
    const offerPatterns = [
      /(?:want|would\s+you\s+like)\s+me\s+to\s+([^?.!\n]{6,70})\??/i,
      /(?:should|shall)\s+i\s+([^?.!\n]{6,70})\??/i,
      /i\s+can\s+(?:also\s+)?([^?.!\n]{6,70})(?:\s+if\s+you(?:'d)?\s+(?:like|want))/i,
    ];
    for (const pat of offerPatterns) {
      const m = lastChunk.match(pat);
      if (m && suggestions.length < 3) {
        let action = m[1].replace(/[?.!]+$/, '').trim();
        if (action.length > 60) action = action.substring(0, 57) + '...';
        const yes = 'Yes, ' + action.charAt(0).toLowerCase() + action.slice(1);
        if (!suggestions.includes(yes)) suggestions.push(yes);
      }
    }

    // 2) Numbered options (1. ..., 2. ...) — offer each as its own chip
    const numberedOpts = text.match(/^\s*(\d+)[.)]\s+(.{5,70})$/gm);
    if (numberedOpts && numberedOpts.length >= 2 && numberedOpts.length <= 5) {
      for (const opt of numberedOpts.slice(0, 3)) {
        const cleaned = opt.replace(/^\s*\d+[.)]\s+/, '').replace(/[*_`]/g, '').trim();
        if (cleaned.length > 3 && cleaned.length <= 65 && suggestions.length < 3 && !suggestions.includes(cleaned)) {
          suggestions.push(cleaned);
        }
      }
    }

    // 3) "try X" suggestions in her reply
    if (suggestions.length < 2) {
      const tryPats = [
        /(?:try|run|execute|use)\s+`([^`]{3,55})`/i,
        /you\s+(?:could|can|might)\s+(?:try|run)\s+([^.!?\n]{5,55})/i,
      ];
      for (const pat of tryPats) {
        const m = text.match(pat);
        if (m && suggestions.length < 3) {
          const s = m[1].replace(/[*_`]/g, '').trim();
          if (s && !suggestions.includes(s)) suggestions.push(s);
        }
      }
    }

    // 4) Did she end on a direct yes/no question?
    // Add quick Yes/No if her last sentence ends with '?' and we haven't already added Yes-type chips
    if (suggestions.length < 2) {
      const endsWithQuestion = /[?]\s*[🛡⚔🧠✨🔥💡⚡🌟]*\s*$/.test(lastChunk);
      const hasYes = suggestions.some(s => /^yes\b/i.test(s));
      if (endsWithQuestion && !hasYes) {
        suggestions.unshift('Yes, please');
        suggestions.push('No thanks');
      }
    }

    return suggestions.slice(0, 3);
  }

  function attachFollowUpChips(bubble, replyText) {
    if (!bubble || !replyText) return;
    const chips = detectFollowUps(replyText);
    if (!chips.length) return;
    // Remove any existing chip bar on this bubble
    const body = bubble.querySelector('.bubble-body');
    const existing = body?.querySelector('.followup-chips');
    if (existing) existing.remove();
    if (!body) return;
    const wrap = document.createElement('div');
    wrap.className = 'followup-chips';
    wrap.innerHTML = chips.map(c =>
      `<button class="followup-chip" data-fuc="${escapeHtml(c).replace(/"/g, '&quot;')}">${escapeHtml(c)}</button>`
    ).join('');
    body.appendChild(wrap);
    wrap.querySelectorAll('[data-fuc]').forEach(btn => {
      btn.addEventListener('click', () => {
        const answer = btn.dataset.fuc;
        wrap.remove();
        sendMessage(answer);
      });
    });
  }

  // ============================================================
  // SESSION
  // ============================================================
  async function ensureSession() {
    if (state.sessionId) return state.sessionId;
    const d = await postJSON('new_session', { title: 'Chat · ' + new Date().toLocaleString() });
    if (d.success && d.id) {
      state.sessionId = d.id;
      localStorage.setItem('kali_chat_window_session', d.id);
      termLog('Created session: ' + d.id, 'cmd');
      return d.id;
    }
    throw new Error('Could not create session');
  }

  async function saveMessage(msg) {
    try {
      await postJSON('save_message', { session_id: state.sessionId, message: msg });
    } catch(e) { termLog('save_message failed: ' + e.message, 'warn'); }

    // Wave 1.1 — Continuous learning trigger
    // After every assistant message we fire a detached background review.
    // The Python module handles threshold checks itself; calling this on every
    // save is safe and only does work every N turns / M minutes.
    try {
      if (msg && (msg.type === 'kali' || msg.role === 'assistant')) {
        // Don't await — pure fire-and-forget so save flow stays fast
        fetch('api/continuous_learning_trigger.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            session_id: state.sessionId,
            prefix: 'chat_window',
          }),
          keepalive: true,
        }).catch(() => {});  // silent — never blocks UX
      }
    } catch(e) { /* never block save on telemetry */ }
  }

  async function loadSessionList() {
    const [sessData, projData] = await Promise.all([
      postJSON('list_sessions'),
      postJSON('list_projects'),
    ]);
    return {
      sessions: (sessData?.sessions || []).filter(s => s.id && s.id.startsWith('c2_')),
      projects: projData?.projects || [],
    };
  }

  // Track which projects are expanded
  const openProjects = new Set(JSON.parse(localStorage.getItem('kali_cw_open_projects') || '[]'));
  const persistOpenProjects = () => localStorage.setItem('kali_cw_open_projects', JSON.stringify([...openProjects]));

  function sessRowHtml(s) {
    const updated = s.updated_at ? new Date(s.updated_at.replace(' ','T')).toLocaleString('en-US', {month:'short',day:'numeric',hour:'numeric',minute:'2-digit'}) : '';
    return `
      <div class="sess-row${s.id === state.sessionId ? ' active' : ''}" data-id="${escapeHtml(s.id)}" data-title="${escapeHtml(s.title||'')}">
        <span class="dot"></span>
        <div class="meta">
          <div class="ttl">${escapeHtml(s.title || 'Untitled')}</div>
          <div class="sub">${s.message_count || 0} msgs · ${escapeHtml(updated)}</div>
        </div>
        <div class="act">
          <button title="Rename" data-act="rename">✏️</button>
          <button title="Move to project" data-act="move">📁</button>
          <button title="Delete" data-act="delete">🗑</button>
        </div>
      </div>`;
  }

  async function renderSessionList(filter='') {
    const { sessions, projects } = await loadSessionList();
    const body = $('sessBody');

    const filt = filter.toLowerCase();
    const pass = (s) => !filter || (s.title||'').toLowerCase().includes(filt);

    const projMap = {};
    projects.forEach(p => { projMap[p.id] = p; });

    const grouped = {};
    const uncategorized = [];
    sessions.forEach(s => {
      if (!pass(s)) return;
      const pid = s.project_id || null;
      if (pid && projMap[pid]) {
        (grouped[pid] = grouped[pid] || []).push(s);
      } else {
        uncategorized.push(s);
      }
    });

    if (!projects.length && !sessions.length) {
      body.innerHTML = '<div class="rpane-empty">No sessions yet.<br>Start chatting to create one.</div>';
      return;
    }

    let html = '';

    // Render projects
    projects.forEach(p => {
      const list = grouped[p.id] || [];
      if (filter && list.length === 0) return; // hide empty groups while searching
      const isOpen = openProjects.has(p.id) || !!filter;
      const color = p.color || '#00d4ff';
      html += `
        <div class="proj-group">
          <div class="proj-head${isOpen ? ' open' : ''}" data-proj="${escapeHtml(p.id)}">
            <svg class="chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>
            <span class="emj">${escapeHtml(p.emoji || '📁')}</span>
            <span class="nm" style="color:${escapeHtml(color)}">${escapeHtml(p.name)}</span>
            <span class="cnt">${list.length}</span>
            <span class="act">
              <button data-pact="rename" title="Rename">✏️</button>
              <button data-pact="delete" title="Delete">🗑</button>
            </span>
          </div>
          <div class="proj-body${isOpen ? ' open' : ''}">
            ${list.length ? list.map(sessRowHtml).join('') : '<div class="proj-empty">No sessions</div>'}
          </div>
        </div>`;
    });

    // Uncategorized
    if (uncategorized.length) {
      if (projects.length) html += `<div class="uncat-label">Uncategorized</div>`;
      html += uncategorized.map(sessRowHtml).join('');
    }

    body.innerHTML = html || '<div class="rpane-empty">No sessions match.</div>';

    // Wire project toggles
    body.querySelectorAll('.proj-head[data-proj]').forEach(head => {
      head.addEventListener('click', (e) => {
        if (e.target.closest('[data-pact]')) return;
        const id = head.dataset.proj;
        if (openProjects.has(id)) openProjects.delete(id);
        else openProjects.add(id);
        persistOpenProjects();
        renderSessionList($('sessSearch').value);
      });
      head.querySelector('[data-pact="rename"]')?.addEventListener('click', async (e) => {
        e.stopPropagation();
        const p = (await postJSON('list_projects')).projects?.find(x => x.id === head.dataset.proj);
        const name = await swPrompt('Rename project', p?.name || '');
        if (name && name.trim()) {
          await postJSON('rename_project', { id: head.dataset.proj, name: name.trim() });
          renderSessionList($('sessSearch').value);
          swToast('Project renamed');
        }
      });
      head.querySelector('[data-pact="delete"]')?.addEventListener('click', async (e) => {
        e.stopPropagation();
        if (!await swConfirm('Delete this project?', 'Sessions will become uncategorized.', 'Delete')) return;
        await postJSON('delete_project', { id: head.dataset.proj });
        renderSessionList($('sessSearch').value);
        swToast('Project deleted');
      });
    });

    // Wire session rows
    body.querySelectorAll('.sess-row[data-id]').forEach(row => {
      const id = row.dataset.id;
      const title = row.dataset.title;
      row.addEventListener('click', async (e) => {
        if (e.target.closest('[data-act]')) return;
        await switchSession(id, title);
      });
      row.querySelector('[data-act="rename"]')?.addEventListener('click', async (e) => {
        e.stopPropagation();
        const t = await swPrompt('Rename session', title);
        if (t) {
          await postJSON('rename_session', { id, title: t });
          renderSessionList($('sessSearch').value);
          swToast('Session renamed');
        }
      });
      row.querySelector('[data-act="move"]')?.addEventListener('click', async (e) => {
        e.stopPropagation();
        await moveSessionToProject(id);
      });
      row.querySelector('[data-act="delete"]')?.addEventListener('click', async (e) => {
        e.stopPropagation();
        if (!await swConfirm('Delete session?', `"${title}" will be permanently deleted.`, 'Delete')) return;
        await postJSON('delete_session', { id });
        if (id === state.sessionId) {
          state.sessionId = null;
          localStorage.removeItem('kali_chat_window_session');
          $stream.innerHTML = ''; renderWelcome();
          $('pill-session-name').textContent = 'Active Session';
          updateMessageCount(false);
          state.sessionTokens = 0;
          updateSessionTokenBadge(false);
        }
        renderSessionList($('sessSearch').value);
        swToast('Session deleted', 'success');
      });
    });
  }

  async function moveSessionToProject(sessionId) {
    const d = await postJSON('list_projects');
    const projects = d.projects || [];
    if (!projects.length) {
      await swInfo('No projects yet', 'Create one with the 📁 button first.');
      return;
    }
    const options = `<option value="">— Uncategorized —</option>` +
      projects.map(p => `<option value="${p.id}">${p.emoji || '📁'} ${p.name}</option>`).join('');
    const { value: projectId } = await Swal.fire({
      title: 'Move to Project',
      html: `<select id="swMoveProj" class="swal2-input" style="width:100%;">${options}</select>`,
      showCancelButton: true,
      confirmButtonText: 'Move',
      preConfirm: () => document.getElementById('swMoveProj').value,
      ...SW_THEME,
    });
    if (projectId === undefined) return;
    await postJSON('assign_project', { session_id: sessionId, project_id: projectId || null });
    if (projectId) openProjects.add(projectId);
    persistOpenProjects();
    renderSessionList($('sessSearch').value);
    swToast(projectId ? 'Moved to project' : 'Moved to Uncategorized');
  }

  async function switchSession(id, title) {
    state.sessionId = id;
    localStorage.setItem('kali_chat_window_session', id);
    await loadAndRenderSession();
    $('pill-session-name').textContent = title || 'Active Session';
    renderSessionList($('sessSearch')?.value || '');
  }

  async function loadAndRenderSession() {
    $stream.innerHTML = '';
    state.history = [];
    // Reset session token total — we hydrate it below from the loaded messages
    state.sessionTokens = 0;
    updateSessionTokenBadge(false);
    if (!state.sessionId) {
      renderWelcome();
      return;
    }
    const d = await postJSON('load_session', { id: state.sessionId });
    if (!d.success || !d.session) {
      state.sessionId = null;
      localStorage.removeItem('kali_chat_window_session');
      renderWelcome();
      return;
    }
    state.sessionTitle = d.session.title || 'Session';
    $('pill-session-name').textContent = state.sessionTitle;
    const msgs = d.session.messages || [];
    if (!msgs.length) { renderWelcome(); updateMessageCount(false); return; }

    // Suppress per-message count updates during bulk load — one final
    // updateMessageCount at the end. This alone saves ~100ms per message
    // on large sessions (each call was doing querySelectorAll('.msg')).
    _suppressCountUpdate = true;
    let hydratedTok = 0;  // token total rebuilt from saved messages
    for (const m of msgs) {
      const ts = m.ts || m.timestamp || null;
      if (m.type === 'user') {
        // Pass m.image (server path) so previously-pasted images render
        // on session reload. Stored as 'uploads/c2_xxxx.png' relative to dashboard.
        appendUserMsg(m.text || '', m.image || undefined, ts);
        state.history.push({ role: 'user', content: m.text || '' });
        // Estimate input tokens (no exact count was recorded for user msgs)
        hydratedTok += estimateTokens(m.text || '') + (m.image ? 256 : 0);
      } else {
        const b = appendKaliMsg(ts);
        setKaliContent(b, m.text || '');
        state.history.push({ role: 'assistant', content: m.text || '' });
        // Use real total if recorded; else estimate from text
        const t = m.tokens && Number.isFinite(m.tokens.total) ? (m.tokens.total | 0) : 0;
        hydratedTok += t > 0 ? t : estimateTokens(m.text || '');
      }
    }
    _suppressCountUpdate = false;

    // Prefer the stored running total if it's larger (covers cases where
    // older messages didn't record per-message totals). Otherwise use the
    // freshly-computed sum so the badge is always at least the real value.
    const stored = _loadStoredSessionTokens(state.sessionId);
    state.sessionTokens = Math.max(hydratedTok, stored);
    _persistSessionTokens();
    updateSessionTokenBadge(false);

    scrollToBottom();
    updateMessageCount(false);
  }

  function renderWelcome() {
    const welcome = document.createElement('div');
    welcome.className = 'welcome';
    welcome.id = 'welcome';
    welcome.innerHTML = `
      <div class="welcome-orb" id="welcomeOrb" aria-hidden="true">
        <div class="welcome-orb-ring r-outer"></div>
        <div class="welcome-orb-ring r-mid"></div>
        <div class="welcome-orb-ring r-inner"></div>
        <div class="welcome-orb-core">
          <div class="welcome-orb-core-dot"></div>
        </div>
        <div class="welcome-orb-particles" id="welcomeOrbParticles"></div>
      </div>
      <h1>Hi, I'm Kali.</h1>
      <p>Ask me anything — I remember our conversations across every channel.</p>
      <button class="welcome-orb-hint" id="welcomeOrbHint" type="button">💡 Tap the orb for a tip</button>
      <div class="welcome-chips">
        <button class="chip" data-prompt="What's on my plate today?">What's on my plate today?</button>
        <button class="chip" data-prompt="Summarize what we talked about yesterday">Yesterday's recap</button>
        <button class="chip" data-prompt="Show me my active tasks">Active tasks</button>
        <button class="chip" data-prompt="What did you dream about last night?">Last night's dream</button>
      </div>

      <div class="welcome-pillars">
        <div class="welcome-pillar">
          <div class="welcome-pillar-icon">🧠</div>
          <div class="welcome-pillar-title">Long-term memory recall</div>
          <div class="welcome-pillar-desc">Every conversation is indexed in SQL with full-text search. Ask about something from last month and she finds it instantly.</div>
          <div class="welcome-pillar-tag">SQL · FTS5</div>
        </div>

        <div class="welcome-pillar">
          <div class="welcome-pillar-icon">💜</div>
          <div class="welcome-pillar-title">Teach her your way</div>
          <div class="welcome-pillar-desc">Tell her how to act, what tone to use, when to be direct vs gentle. Settings → Personality has 8 sliders. She adapts — and remembers.</div>
          <div class="welcome-pillar-tag purple">Personality</div>
        </div>

        <div class="welcome-pillar">
          <div class="welcome-pillar-icon">🛡️</div>
          <div class="welcome-pillar-title">Diagnose firewall &amp; security</div>
          <div class="welcome-pillar-desc">Network Guardian, intrusion detection, lockdown modes, 239+ Kali Linux tools on tap. Ask her to scan, audit, or harden.</div>
          <div class="welcome-pillar-tag green">Security</div>
        </div>

        <div class="welcome-pillar">
          <div class="welcome-pillar-icon">🧩</div>
          <div class="welcome-pillar-title">Build your own widgets</div>
          <div class="welcome-pillar-desc">Apps, games, tools, dashboards — describe one in plain English and she spawns it as a floating panel right in chat.</div>
          <div class="welcome-pillar-tag amber">Widgets</div>
        </div>
      </div>

      <div class="welcome-recent" id="welcomeRecent">
        <div class="welcome-recent-label">Recent Sessions</div>
        <div class="welcome-recent-grid" id="welcomeRecentGrid">
          <div class="welcome-recent-loading">Loading...</div>
        </div>
      </div>`;
    $stream.appendChild(welcome);
    wireChips();
    renderWelcomeRecent();
    wireWelcomeOrb();
  }

  function wireWelcomeOrb() {
    const orb = document.getElementById('welcomeOrb');
    const pc  = document.getElementById('welcomeOrbParticles');
    if (!orb || !pc) return;

    // ── Drive ring rotation via WAAPI (CSS keyframes were getting stripped) ──
    const ringSpecs = [
      { sel: '.welcome-orb-ring.r-outer', dur: 8000,  dir: 1,  hoverDur: 3000 },
      { sel: '.welcome-orb-ring.r-mid',   dur: 5000,  dir: -1, hoverDur: 1800 },
      { sel: '.welcome-orb-ring.r-inner', dur: 3500,  dir: 1,  hoverDur: 1200 },
    ];
    const ringAnims = [];
    ringSpecs.forEach(spec => {
      const el = orb.querySelector(spec.sel);
      if (!el) return;
      const start = 'translate(-50%, -50%) rotate(0deg)';
      const end   = `translate(-50%, -50%) rotate(${spec.dir * 360}deg)`;
      const anim = el.animate(
        [{ transform: start }, { transform: end }],
        { duration: spec.dur, iterations: Infinity, easing: 'linear' }
      );
      ringAnims.push({ anim, spec });
    });

    // Core pulse — radial-gradient backgrounds can't tween, so we tween the box-shadow
    const core = orb.querySelector('.welcome-orb-core');
    if (core) {
      core.animate(
        [
          { boxShadow: '0 0 30px #7ac8f5cc, 0 0 60px #3a8fd655, 0 0 100px #1a4d8c33' },
          { boxShadow: '0 0 45px #a0d8ffee, 0 0 80px #5abcf888, 0 0 130px #1a4d8c55' },
          { boxShadow: '0 0 30px #7ac8f5cc, 0 0 60px #3a8fd655, 0 0 100px #1a4d8c33' },
        ],
        { duration: 2800, iterations: Infinity, easing: 'ease-in-out' }
      );
    }
    // Inner green dot
    const dot = orb.querySelector('.welcome-orb-core-dot');
    if (dot) {
      dot.animate(
        [
          { transform: 'translate(-50%,-50%) scale(1)',   opacity: 0.7 },
          { transform: 'translate(-50%,-50%) scale(1.4)', opacity: 1   },
          { transform: 'translate(-50%,-50%) scale(1)',   opacity: 0.7 },
        ],
        { duration: 2800, iterations: Infinity, easing: 'ease-in-out' }
      );
    }

    // Speed rings up on hover, return to base on leave
    function setRingsHover(hover) {
      ringAnims.forEach(({ anim, spec }) => {
        // playbackRate trick — base duration stays, rate scales it
        anim.playbackRate = hover ? (spec.dur / spec.hoverDur) : 1;
      });
    }

    // ── Particles ────────────────────────────────────────────────────────────
    const colors = ['#7ac8f5','#b48fff','#4dd6c0','#5de0ff','#7fffd8','#ffdfaa'];
    const cx = 140, cy = 140;
    let activeAnims = [];

    function spawnParticles() {
      activeAnims.forEach(a => { try { a.cancel(); } catch(e){} });
      activeAnims = [];
      pc.innerHTML = '';

      for (let i = 0; i < 18; i++) {
        const angle = Math.random() * Math.PI * 2;
        const r = 50 + Math.random() * 80;
        const x = cx + Math.cos(angle) * r;
        const y = cy + Math.sin(angle) * r;

        const flyAngle = Math.random() * Math.PI * 2;
        const flyDist = 70 + Math.random() * 90;
        const dx = Math.cos(flyAngle) * flyDist;
        const dy = Math.sin(flyAngle) * flyDist;

        const dur = 1200 + Math.random() * 1500;
        const delay = Math.random() * 600;
        const size = 3 + Math.random() * 5;
        const color = colors[Math.floor(Math.random() * colors.length)];

        const p = document.createElement('div');
        p.className = 'welcome-orb-p';
        p.style.cssText =
          `left:${x}px;top:${y}px;width:${size}px;height:${size}px;` +
          `background:${color};box-shadow:0 0 6px ${color};opacity:0;`;
        pc.appendChild(p);

        const anim = p.animate(
          [
            { transform: 'translate(0,0) scale(1)',                          offset: 0,   opacity: 0.9 },
            { transform: `translate(${dx*0.5}px, ${dy*0.5}px) scale(0.7)`,   offset: 0.6, opacity: 0.6 },
            { transform: `translate(${dx}px, ${dy}px) scale(0.1)`,           offset: 1,   opacity: 0   },
          ],
          { duration: dur, delay: delay, iterations: Infinity, easing: 'ease-out' }
        );
        activeAnims.push(anim);
      }
    }
    function clearParticles() {
      activeAnims.forEach(a => { try { a.cancel(); } catch(e){} });
      activeAnims = [];
      pc.innerHTML = '';
    }

    // ── Events ───────────────────────────────────────────────────────────────
    orb.addEventListener('mouseenter', () => { setRingsHover(true);  spawnParticles(); });
    orb.addEventListener('mouseleave', () => { setRingsHover(false); clearParticles(); orb.style.transform = 'scale(1)'; });
    orb.addEventListener('mousedown', () => {
      orb.style.transform = 'scale(0.97)';
      orb.style.transition = 'transform 0.12s';
    });
    orb.addEventListener('mouseup', () => { orb.style.transform = 'scale(1)'; });
    orb.addEventListener('touchstart', () => {
      setRingsHover(true);
      spawnParticles();
      setTimeout(() => { setRingsHover(false); clearParticles(); }, 3000);
    }, { passive: true });

    // Click → Kali offers a context-aware coaching tip
    orb.style.cursor = 'pointer';
    orb.setAttribute('title', 'Tap me — I might have a tip for you');
    orb.addEventListener('click', () => { showKaliCoach(); });

    const hint = document.getElementById('welcomeOrbHint');
    if (hint) hint.addEventListener('click', () => { showKaliCoach(); });
  }

  // ============================================================
  // KALI COACH — click the welcome orb for a context-aware tip.
  // Looks at recent chat, asks the model (if online) for a pointer
  // about something Kali can do; falls back to a curated library
  // when no model is reachable. Written as if Kali is speaking.
  // ============================================================
  let _coachBusy = false;
  async function showKaliCoach() {
    if (typeof Swal === 'undefined') return;
    if (_coachBusy) return;
    _coachBusy = true;

    const aiName = (BOOT.ai_name || 'Kali');

    // Gather the last few turns from the live session history.
    const recent = (state.history || []).slice(-6).map(h => ({
      role: h.role, content: (h.content || '').slice(0, 600)
    }));

    // Loading state — themed, with a little pulsing orb glyph.
    Swal.fire({
      ...SW_THEME,
      html: `
        <div style="text-align:center; padding:6px 4px;">
          <div class="coach-spin" style="
            width:54px;height:54px;margin:0 auto 14px;border-radius:50%;
            background:radial-gradient(circle at 38% 35%, #d0eeff, #7ac8f5 40%, #3a8fd6 75%, #1a4d8c);
            box-shadow:0 0 24px #7ac8f5aa, 0 0 48px #3a8fd655;
            animation:coachPulse 1.4s ease-in-out infinite;"></div>
          <div style="font-size:14px; color:var(--fg-1);">${escapeHtml(aiName)} is thinking of a tip…</div>
        </div>
        <style>@keyframes coachPulse{0%,100%{transform:scale(1);opacity:.85}50%{transform:scale(1.12);opacity:1}}</style>`,
      showConfirmButton: false,
      allowOutsideClick: true,
      didOpen: () => { /* spinner shows while we fetch */ },
    });

    let data = null;
    try {
      const r = await fetch('api/kali_coach.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ recent, model: state.model, source: state.source }),
      });
      data = await r.json();
    } catch (e) {
      data = null;
    }
    _coachBusy = false;

    // Build the result. Offline still gets a real tip from the server fallback;
    // only a hard network/parse failure lands here with no data.
    const tip = (data && data.tip) ? data.tip
      : `I couldn't reach my brain just now, but here's a freebie: I can build widgets, remember our chats, scan your network, and learn your style. Poke around — and if you don't like how I respond, tell me. I adapt to you.`;
    const online = !!(data && data.online);
    const topic = (data && data.topic) || 'general';

    // Map detected topic → an optional one-tap action prompt.
    const actions = {
      widgets:     { label: '🧩 Build a widget', prompt: 'Build me a simple calculator widget' },
      image:       { label: '🎨 Try image gen',  prompt: 'How do I set up image generation?' },
      voice:       { label: '🔊 Set up voice',   prompt: 'How do I enable text-to-speech so you can talk?' },
      security:    { label: '🛡️ Scan my network', prompt: 'Scan my local network and tell me what you find' },
      memory:      { label: '🧠 Test your memory', prompt: 'What do you remember about our recent conversations?' },
      personality: { label: '💜 Tune personality', prompt: 'Open Settings → Personality (how do I change your tone?)' },
      docker:      { label: '🐳 Add an engine',   prompt: 'How do I install Docker and add extra engines to you?' },
      osint:       { label: '🔍 Try OSINT',       prompt: '@OSINT ' },
      trading:     { label: '📈 Market check',    prompt: '@Trading ' },
      news:        { label: '📰 News briefing',   prompt: '@News ' },
      automation:  { label: '⏰ Automate it',     prompt: 'How do I schedule a recurring task or reminder?' },
      general:     null,
    };
    const action = actions[topic] || null;

    const statusBadge = online
      ? `<span style="font-size:10.5px; color:#6ee7b7; border:1px solid rgba(110,231,183,.3); background:rgba(110,231,183,.08); padding:2px 7px; border-radius:999px;">● live from ${escapeHtml(aiName)}</span>`
      : `<span style="font-size:10.5px; color:#fbbf24; border:1px solid rgba(251,191,36,.3); background:rgba(251,191,36,.08); padding:2px 7px; border-radius:999px;" title="No model reachable — showing a built-in tip">○ offline tip</span>`;

    await Swal.fire({
      ...SW_THEME,
      width: 440,
      html: `
        <div style="text-align:left;">
          <div style="display:flex; align-items:center; gap:10px; margin-bottom:12px;">
            <div style="
              width:38px;height:38px;border-radius:50%;flex-shrink:0;
              background:radial-gradient(circle at 38% 35%, #d0eeff, #7ac8f5 40%, #3a8fd6 75%, #1a4d8c);
              box-shadow:0 0 16px #7ac8f5aa;"></div>
            <div style="flex:1;">
              <div style="font-size:14.5px; font-weight:700; color:var(--fg-0); letter-spacing:.2px;">${escapeHtml(aiName)}'s tip</div>
              <div style="margin-top:2px;">${statusBadge}</div>
            </div>
          </div>
          <div style="font-size:14px; line-height:1.62; color:#dbe4f0;">${escapeHtml(tip)}</div>
        </div>`,
      showCancelButton: !!action,
      confirmButtonText: action ? action.label : 'Got it',
      cancelButtonText: 'Close',
      reverseButtons: true,
      focusConfirm: false,
    }).then((res) => {
      if (res.isConfirmed && action) {
        $input.value = action.prompt;
        $input.dispatchEvent(new Event('input'));
        $input.focus();
        // Put the cursor at the end (helpful for the @-tool prompts)
        try { $input.selectionStart = $input.selectionEnd = $input.value.length; } catch(e) {}
      }
    });
  }

  async function renderWelcomeRecent() {
    const grid = document.getElementById('welcomeRecentGrid');
    if (!grid) return;
    try {
      const { sessions, projects } = await loadSessionList();
      const projMap = {};
      projects.forEach(p => projMap[p.id] = p);
      // Sort by updated_at desc, take top 8
      const sorted = [...sessions].sort((a, b) => {
        const ta = new Date((a.updated_at || '').replace(' ', 'T')).getTime() || 0;
        const tb = new Date((b.updated_at || '').replace(' ', 'T')).getTime() || 0;
        return tb - ta;
      }).slice(0, 6);
      if (!sorted.length) {
        grid.innerHTML = '<div class="welcome-recent-empty">No previous sessions yet.</div>';
        return;
      }
      grid.innerHTML = sorted.map(s => {
        const p = s.project_id && projMap[s.project_id] ? projMap[s.project_id] : null;
        const ago = timeAgo(s.updated_at);
        const emoji = p ? (p.emoji || '📁') : '💬';
        const badgeColor = p ? (p.color || '#00d4ff') : 'var(--fg-3)';
        const badgeName = p ? p.name : 'General';
        return `
          <div class="recent-card" data-id="${escapeHtml(s.id)}" data-title="${escapeHtml(s.title || 'Untitled')}">
            <div class="recent-card-head">
              <span class="recent-card-emj">${emoji}</span>
              <span class="recent-card-proj" style="color:${escapeHtml(badgeColor)}">${escapeHtml(badgeName)}</span>
            </div>
            <div class="recent-card-ttl">${escapeHtml(s.title || 'Untitled')}</div>
            <div class="recent-card-meta">${s.message_count || 0} msgs · ${escapeHtml(ago)}</div>
          </div>`;
      }).join('');
      grid.querySelectorAll('.recent-card[data-id]').forEach(card => {
        card.addEventListener('click', () => switchSession(card.dataset.id, card.dataset.title));
      });
    } catch(e) {
      grid.innerHTML = '<div class="welcome-recent-empty">Could not load sessions.</div>';
    }
  }

  function timeAgo(ts) {
    if (!ts) return '';
    const d = new Date(ts.replace(' ', 'T'));
    const diff = Date.now() - d.getTime();
    if (isNaN(diff)) return ts;
    const m = Math.floor(diff / 60000);
    if (m < 1) return 'just now';
    if (m < 60) return m + 'm ago';
    const h = Math.floor(m / 60);
    if (h < 24) return h + 'h ago';
    const days = Math.floor(h / 24);
    if (days < 7) return days + 'd ago';
    return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
  }

  // ============================================================
  // @-TOOL DETECTION
  // ============================================================
  // Tool detection patterns — deliberately loose so @-tags work anywhere in
  // the sentence ("let's run another @Trading on BTC" is valid), not just at
  // the message start. We also accept @Tool at the END of a message
  // ("get me latest news @News"): the query then comes from the words BEFORE
  // the tag. Logic in extractToolQuery() handles that fallback.
  const TOOL_PATTERNS = [
    { tag: 'osint',    icon: '🔍', title: 'OSINT Recon' },
    { tag: 'news',     icon: '📰', title: 'News Briefing' },
    { tag: 'trading',  icon: '📈', title: 'Trading Analysis' },
    { tag: 'shopping', icon: '🛒', title: 'Shopping Research' },
    { tag: 'pentest',  icon: '🛡️', title: 'Pentest Scan' },
    { tag: 'social',   icon: '🌐', title: 'Social Intel' },
  ];

  /**
   * Extract a query for an @-tool from free-form text.
   * Tries: (1) text after @tag, (2) text before @tag with intro fluff stripped.
   * Returns null if no useful query can be derived.
   */
  function extractToolQuery(text, tag) {
    const re = new RegExp(`@${tag}\\b[:,]?\\s*(.*)`, 'i');
    const m = text.match(re);
    if (!m) return null;
    // Words after the tag — usually the right answer
    const after = (m[1] || '').replace(/^["']+|["'.!?]+$/g, '').trim();
    if (after.length >= 2) return after;
    // Fallback: query is the text BEFORE the tag, with intro fluff stripped
    const idx = text.toLowerCase().indexOf('@' + tag.toLowerCase());
    if (idx > 0) {
      let before = text.substring(0, idx).trim();
      // Strip trailing punctuation FIRST so trailing-noun matching works
      before = before.replace(/[?!.,;:\s]+$/g, '').trim();
      before = before
        .replace(/^(?:hey\s+)?kali[,!.]?\s*/i, '')
        .replace(/^(?:can\s+you|could\s+you|please|pls)\s+/i, '')
        .replace(/^(?:get|give|find|fetch|show|search|run|use)\s+(?:me\s+)?(?:the\s+|a\s+|an\s+)?(?:latest\s+)?/i, '')
        .replace(/^(?:about\s+)/i, '')
        .replace(/[?!.,\s]+$/g, '')
        .trim();
      // Drop a final standalone tool-noun if user said "the news @News"
      const trailingNouns = ['news', 'osint', 'pentest', 'trading', 'shopping', 'social', 'info', 'data', 'briefing'];
      const lastWord = (before.split(/\s+/).pop() || '').toLowerCase().replace(/[^a-z]/g, '');
      if (trailingNouns.includes(lastWord)) {
        before = before.split(/\s+/).slice(0, -1).join(' ').trim();
      }
      if (before.length >= 2) return before;
    }
    return null;
  }

  async function detectAndRunAtTool(text) {
    // Swarm: separate endpoint. Accept @swarm anywhere — start, middle, or end.
    if (/@swarm\b/i.test(text)) {
      const q = extractToolQuery(text, 'swarm');
      if (!q) {
        addErrorBanner('@Swarm needs a question. Example: @Swarm will BTC pass 100k by year end');
        return { handled: true, injected: null };
      }
      termLog(`🐟 @Swarm launching: ${q}`, 'cmd');
      markAtToolRunning('swarm', q);
      refreshSysStatus(); // show immediately
      const d = await postJSON('swarm_launch', { question: q });
      if (d.success) {
        const b = appendKaliMsg();
        const swarmStartTs = Date.now();
        const swarmStatusLineId = 'swarm-timer-' + swarmStartTs;
        const swarmDomainLineId = 'swarm-domain-' + swarmStartTs;
        setKaliContent(b,
          `🐟 **Swarm Intelligence launched**\n\n` +
          `Question: *${q}*\n\n` +
          `<span id="${swarmDomainLineId}" style="font-family: var(--mono); color: var(--fg-2);">🎯 domain · detecting…</span>\n\n` +
          `Agents are reasoning in the background. Watch System Status for progress.\n\n` +
          `💡 *You can keep chatting while the swarm runs — it works in the background. When it finishes, a popup will appear with the results and give you the option to have me analyze them. The Swarm widget always has the full per-agent breakdown.*\n\n` +
          `<span id="${swarmStatusLineId}" style="font-family: var(--mono); color: var(--accent);">⏱ running · 0s</span>`
        );
        saveMessage({ type: 'ai', text: `🐟 Swarm launched for: ${q}`, ts: Date.now(), tokens: { model: state.model } });

        // Live timer that ticks every second while the swarm runs.
        // Cleared when pollUntilDone() returns (completion or abort).
        const swarmTimerInterval = setInterval(() => {
          const el = document.getElementById(swarmStatusLineId);
          if (!el) { clearInterval(swarmTimerInterval); return; }
          const elapsed = Math.floor((Date.now() - swarmStartTs) / 1000);
          const mm = Math.floor(elapsed / 60);
          const ss = elapsed % 60;
          el.textContent = '⏱ running · ' + (mm > 0 ? `${mm}m ${ss}s` : `${ss}s`);
        }, 1000);

        // Poll the status file — keep local marker until the server reports not-running
        let domainShown = false;
        const applyDomainIfReady = (statusObj) => {
          if (domainShown) return;
          const dom = statusObj && statusObj.domain;
          if (!dom) return;
          const el = document.getElementById(swarmDomainLineId);
          if (!el) return;
          // Pretty-print the domain with an emoji cue
          const emjMap = {
            crypto: '💰', financial: '💰',
            geopolitics: '🌍', geopolitical: '🌍',
            tech: '💻', technology: '💻',
            health: '🧬',
            energy: '⚡',
            sports: '🏆',
            entertainment: '🎬',
            weather: '🌦',
            business: '💼',
            science: '🔬',
            osint: '🕵',
            political: '🗳', politics: '🗳',
            general: '🎯',
          };
          const emj = emjMap[dom] || '🎯';
          el.textContent = `${emj} domain · ${dom}`;
          el.style.color = 'var(--fg-0)';
          domainShown = true;
        };

        const pollUntilDone = async () => {
          let attempts = 0;
          while (attempts < 300) { // up to ~10 minutes at 2s cadence
            attempts++;
            await new Promise(r => setTimeout(r, 2000));
            try {
              const r = await fetch('api/swarm_status.php?action=status&t=' + Date.now());
              const sd = await r.json();
              if (sd.ok && sd.status) {
                // Surface the chosen domain as soon as the server reports it
                applyDomainIfReady(sd.status);
                // Completed? Stop the local timer and mark the launch bubble as done.
                // The actual "Swarm Complete" notification + analysis offer is handled
                // by refreshSysStatus() via showSwarmCompletePopup() — a single source
                // of truth that works even if this poller misses the transition.
                if (sd.status.completed && !sd.status.running) {
                  clearInterval(swarmTimerInterval);
                  const timerEl = document.getElementById(swarmStatusLineId);
                  if (timerEl) {
                    const finalDur = sd.status.duration
                      ? Math.round(sd.status.duration) + 's'
                      : Math.floor((Date.now() - swarmStartTs) / 1000) + 's';
                    timerEl.textContent = '✅ complete · ' + finalDur;
                    timerEl.style.color = 'var(--ok)';
                  }
                  markAtToolDone('swarm');
                  termLog(`🐟 Swarm done: ${sd.status.final_direction || ''} ${Math.round((sd.status.final_probability||0)*100)}%`, 'info');
                  refreshSysStatus();
                  return;
                }
              }
            } catch(e) {}
          }
          // Hit the 10-minute polling ceiling — stop the timer with a note
          clearInterval(swarmTimerInterval);
          const timerEl = document.getElementById(swarmStatusLineId);
          if (timerEl) {
            timerEl.textContent = '⚠ polling timeout after 10m (swarm may still be running)';
            timerEl.style.color = 'var(--warn)';
          }
          markAtToolDone('swarm');
        };
        pollUntilDone();
        return { handled: true, injected: null };
      } else {
        markAtToolDone('swarm');
        addErrorBanner(`Swarm failed: ${d.error || 'unknown'}`);
        return { handled: true, injected: null };
      }
    }

    for (const p of TOOL_PATTERNS) {
      // Match the @tag anywhere in text. If found, derive a query.
      const tagRegex = new RegExp(`@${p.tag}\\b`, 'i');
      if (!tagRegex.test(text)) continue;
      const q = extractToolQuery(text, p.tag);
      if (!q) {
        addErrorBanner(`@${p.tag.toUpperCase()} needs a query. Example: @${p.tag.toUpperCase()} <topic>`);
        return { handled: true, injected: null };
      }
      termLog(`${p.icon} @${p.tag.toUpperCase()} running: ${q}`, 'cmd');
      markAtToolRunning(p.tag, q);
      refreshSysStatus(); // show immediately
      const b = appendKaliMsg();
      setKaliContent(b, `${p.icon} **${p.title}**\n\nTarget: *${q}*\n\nRunning...`);
      try {
        const d = await postJSON('at_tool_run', { tool: p.tag, query: q });
        markAtToolDone(p.tag);
        if (d.success) {
          termLog(`${p.icon} @${p.tag.toUpperCase()} complete`, 'info');
          // remove the placeholder bubble and feed results back through the LLM
          b.remove();
          return {
            handled: false,
            injected: `@${p.tag.toUpperCase()} results for "${q}" — analyze and summarize these findings:\n\n${d.output}`
          };
        } else {
          setKaliContent(b, `❌ ${p.title} failed: ${d.error || 'unknown'}`);
          return { handled: true, injected: null };
        }
      } catch (e) {
        markAtToolDone(p.tag);
        setKaliContent(b, `❌ ${p.title} error: ${e.message}`);
        return { handled: true, injected: null };
      }
    }
    return { handled: false, injected: null };
  }

  // ============================================================
  // PREEXEC / COMMAND EXECUTION
  // ============================================================
  async function maybeRunCommand(text) {
    try {
      const d = await postJSON('preexec_detect', { message: text });
      if (!d.success || !d.has_command) return null;
      termLog(`🖥 preexec detected: ${d.command}`, 'cmd');
      if (typeof showTaskIndicator === 'function') showTaskIndicator('coding', d.command.slice(0, 30));
      const r = await postJSON('preexec_run', { command: d.command });
      if (!r.success) {
        termLog(`❌ preexec failed: ${r.error || 'unknown'}`, 'err');
        return null;
      }
      termLog(`✅ preexec done in ${r.exec_time}s (${(r.output||'').length} chars)`, 'info');
      return { command: d.command, output: r.output, exec_time: r.exec_time };
    } catch (e) {
      termLog(`preexec error: ${e.message}`, 'warn');
      return null;
    }
  }

  function renderToolBlock(bubble, cmd, output, done=false) {
    const toolsDiv = bubble.querySelector('.tools');
    if (!toolsDiv) return;
    const id = 'exec-' + Math.random().toString(36).slice(2, 8);
    toolsDiv.insertAdjacentHTML('beforeend', `
      <div class="tool-exec" data-id="${id}">
        <div class="tool-exec-head">
          <span class="led${done?' done':''}"></span>
          <span>$ ${escapeHtml(cmd)}</span>
        </div>
        <pre>${escapeHtml(output || '(no output)')}</pre>
      </div>`);
  }

  // ============================================================
  // SEND FLOW
  // ============================================================
  function setSending(on) {
    state.sending = !!on;
    $sendBtn.classList.toggle('sending', state.sending);
    $sendBtn.title = state.sending ? 'Stop generation' : 'Send';
    $sendBtn.innerHTML = state.sending
      ? `<svg class="ico" viewBox="0 0 24 24" fill="currentColor"><rect x="6" y="6" width="12" height="12" rx="2"/></svg>`
      : `<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>`;
  }

  async function stopGeneration() {
    if (!state.sending) return;
    try {
      if (state.abort) state.abort.abort();
    } catch(e) {}
    // Kill any running server-side commands (mirrors chat2.php stop)
    try {
      await postJSON('stop_running_commands');
    } catch(e) {}
    termLog('🛑 Stopped by Master', 'warn');
    swToast('Stopped', 'info');
    setThinkingStep('idle');
    setModelGlow(false);
    setSending(false);
  }

  async function sendMessage(rawText) {
    const text = (rawText || '').trim();
    // Allow send when there's a pending image even if text is empty —
    // matches chat2's behavior. Vision model can analyze the image alone.
    if (!text && !_pendingImage) return;
    if (state.sending) return;
    setSending(true);

    try { await ensureSession(); }
    catch (e) {
      addErrorBanner('Could not start a session.');
      setSending(false);
      return;
    }

    // Snapshot the pending image into the closure of THIS turn so it
    // doesn't leak into the next message if user pastes more after sending.
    const turnImage    = _pendingImage;
    const turnImageB64 = _pendingImageB64;
    let turnImageUrl   = null;
    let turnImagePath  = null;
    if (turnImage) {
      turnImageUrl = _pendingImageObjectUrl;
      // Best-effort upload for persistence (chat2 backend has image_upload action)
      try {
        const ext = (turnImage.type.split('/')[1] || 'png').replace('jpeg', 'jpg');
        const up = await postJSON('image_upload', {
          image_base64: turnImageB64,
          filename: turnImage.name || `paste_${Date.now()}.${ext}`,
        });
        if (up && up.success && up.path) turnImagePath = up.path;
      } catch(e) { /* upload optional — base64 is the source of truth */ }
    }

    appendUserMsg(text || '(image)', turnImageUrl);
    state.history.push({ role: 'user', content: text || '(image attached)' });
    saveMessage({ type: 'user', text: text || '(image)', image: turnImagePath, ts: Date.now() });
    // Estimate input tokens for the running session total (+rough image budget)
    addSessionTokens(estimateTokens(text || '') + (turnImagePath ? 256 : 0), true);
    // Clear the chip immediately so user can paste a new one for the next turn
    if (turnImage) clearPendingImage();
    forceScrollToBottom();

    setThinkingStep('reset');
    setThinkingStep('understand');

    // 1) @-tool detection (OSINT, News, Trading, etc. — these bypass the LLM)
    const atTool = await detectAndRunAtTool(text);
    if (atTool.handled) {
      setThinkingStep('done');
      setTimeout(() => setThinkingStep('idle'), 1500);
      setSending(false);
      return;
    }

    // 2) Retrieve memory context
    let contextExtra = '';
    try {
      setThinkingStep('context');
      const cj = await postJSON('context_retrieve', { message: text });
      if (cj.success) contextExtra = cj.context || '';
    } catch(e) {}

    // Message we send to the LLM — if @-tool injected extra context, prepend it
    let messageForLlm = atTool.injected || text;

    // 2.5) Image task routing — if there's a pending image, ask the vision model
    //      to describe it FIRST, then inject the description into the message.
    //      This lets text-only chat models (like glm-5.2:cloud) see what's in
    //      the picture without sending raw base64 (which they'd reject with 400).
    let imageWasRouted = false;
    if (turnImageB64) {
      try {
        if (typeof showTaskIndicator === 'function') showTaskIndicator('vision', 'analyzing image');
        const routeResp = await postJSON('task_route', {
          message: text || '(image attached)',
          has_image: true,
          image_base64: turnImageB64,
        });
        if (routeResp && routeResp.success && routeResp.routed && routeResp.task_response) {
          imageWasRouted = true;
          termLog(`👁️ Vision: ${routeResp.task_model} · ${routeResp.task_tokens || '?'} tok · ${routeResp.task_duration || '?'}s`, 'info');
          messageForLlm = (text || '') +
            `\n\n[Image Analysis by ${routeResp.task_model}]\n${routeResp.task_response}\n[End Image Analysis]\n\n` +
            `IMPORTANT: The image attached above was analyzed by a vision model. Use that analysis to inform your reply. Don't mention the routing — just respond naturally about what's in the image.`;
        } else if (routeResp && routeResp.reason) {
          termLog(`⚠️ Vision routing skipped: ${routeResp.reason}`, 'warn');
        }
      } catch(e) {
        termLog('Vision route failed: ' + e.message, 'warn');
      }
    }

    // 3) Ask PHP to prepare the payload
    //    Cap outbound history to the last N turns — this matches chat2.php's slice(-20)
    //    behavior and prevents the prompt from blowing past the model's context window
    //    after long sessions (tool outputs + screenshots can balloon history fast).
    const MAX_HISTORY_TURNS = 20;
    const outboundHistory = state.history.slice(-MAX_HISTORY_TURNS - 1, -1);
    let prep;
    try {
      const payload = {
        message: messageForLlm,
        model: state.model,
        source: state.source === 'cloud' ? 'host' : state.source,
        history: outboundHistory,
        context: contextExtra,
        thinking: state.thinking,
      };
      // Attach pasted/uploaded image so the vision model can analyze it.
      // BUT only if task routing didn't already handle it (which converted
      // the image to text). Sending raw base64 to a text-only model returns
      // a 400 from Ollama. Mirrors chat2.php's same guard.
      if (turnImageB64 && !imageWasRouted) {
        const mainLower = (state.model || '').toLowerCase();
        const isMainVision = /\b(vl|vision|minicpm-v|llava|bakllava)\b/.test(mainLower);
        if (isMainVision) {
          payload.has_image = true;
          payload.image_base64 = turnImageB64;
          if (turnImagePath) payload.image_path = turnImagePath;
          if (typeof showTaskIndicator === 'function') {
            showTaskIndicator('vision', 'analyzing image');
          }
        } else {
          // Fallback: tell the model we couldn't analyze
          payload.message += '\n\n[SYSTEM NOTE: An image was attached but could not be analyzed. Tell Master the image analysis model is unavailable and to check Settings → Tools → Image Analysis.]';
        }
      }
      prep = await postJSON('send', payload);
    } catch (e) {
      addErrorBanner('Send failed: ' + e.message);
      setSending(false); return;
    }
    if (!prep.success) {
      addErrorBanner('Send failed: ' + (prep.error || 'unknown'));
      setSending(false); return;
    }

    // 4) Stream the initial reply (may contain [CMD]...[/CMD] tags)
    setThinkingStep('generate');
    const bubble = appendKaliMsg();
    const initialReply = await streamReply(bubble, prep);
    if (!initialReply) {
      setThinkingStep('done');
      setTimeout(() => setThinkingStep('idle'), 1500);
      setSending(false);
      return;
    }

    // 4.5) Scan reply for [LEARN]...[/LEARN] tags and save them as lessons
    await detectAndSaveLessons(initialReply, bubble);

    // 5) Extract [CMD]...[/CMD] commands from the streamed reply
    const cmdMatches = [...initialReply.matchAll(/\[CMD\]([\s\S]*?)\[\/CMD\]/g)];
    const commands = cmdMatches
      .map(m => m[1].trim())
      .filter(c => c.length > 1 && c.length < 50000);

    if (commands.length) {
      termLog(`[cmd] extracted ${commands.length} command(s) from reply`, 'info');

      // === TOOL CHAIN LOOP (mirrors chat2.php — user-configurable via Autonomy slider) ===
      const MAX_TOOL_CHAIN = state.maxToolChain || 25;
      let chainIteration = 0;
      let lastInitialReply = initialReply;
      let currentCommands = commands;
      let lastBubble = bubble; // starts as the very first reply bubble
      let lastFinalReply = '';

      // Pin the ORIGINAL user task — this is what keeps Kali on-topic across
      // long chains. LLMs suffer from "lost in the middle": by round 3-4, the
      // original question has drifted far up the context and tool outputs push
      // it further away. We re-inject it at the START and END of every
      // follow-up prompt, with explicit "do not deviate" framing.
      const ORIGINAL_TASK = text;

      while (chainIteration < MAX_TOOL_CHAIN && currentCommands.length) {
        chainIteration++;
        termLog(`Running chain step ${chainIteration}/${MAX_TOOL_CHAIN} (${currentCommands.length} cmd)`, 'cmd');
        updateChainBadge(lastBubble, chainIteration, MAX_TOOL_CHAIN);
        if (chainIteration === 6) addChainDepthWarning();

        // 6) Execute each command, stream progress into the last Kali bubble
        const toolResults = [];
        for (const cmd of currentCommands) {
          if (!state.sending) break; // aborted by Master
          const execEl = appendToolExec(lastBubble, cmd);
          termLog(`🖥 running: ${cmd.substring(0, 100)}`, 'cmd');
          if (typeof showTaskIndicator === 'function') showTaskIndicator('coding', cmd.substring(0, 30));
          // 🌐 Browser widget auto-open + auto-load if this is an agent-browser navigation.
          // Accepts URLs with or without http/https protocol + optional quotes.
          // bwNavigateTo() reuses the single widget instance — no more multiple
          // browser widgets when Kali visits several sites in one chain.
          const abMatch = cmd.match(/agent-browser\s+(?:open|goto|navigate)\s+["']?((?:https?:\/\/)?[^\s"']+)/i);
          if (abMatch) {
            let url = abMatch[1];
            if (!/^https?:\/\//i.test(url)) url = 'https://' + url;
            termLog(`🌐 Browser → ${url}`, 'info');
            // bwNavigateTo handles open-if-needed AND triggers a real goto
            window.bwNavigateTo(url);
          }
          try {
            const r = await execCommand(cmd);
            if (r.success && r.result) {
              finalizeToolExec(execEl, r.result);
              toolResults.push(r.result);
              if (r.result.guard_blocked) {
                termLog(`🛡️ Guard blocked: ${r.result.guard_reason || 'see output'}`, 'warn');
              } else if (r.result.guard_warnings && r.result.guard_warnings.length) {
                termLog(`🛡️ Guard warned (${r.result.guard_warnings.length})`, 'warn');
              }
              termLog(`✅ [${r.result.status}] exit=${r.result.exit_code} in ${r.result.exec_time}s`,
                r.result.status === 'error' ? 'err' : 'info');
              // After any agent-browser command (not just open/goto/navigate),
              // pull the latest screenshot the server captured. bwNavigateTo
              // already kicked a real load earlier; this just refreshes the
              // viewport for non-navigation commands like scroll/click/screenshot.
              if (/agent-browser\s+(open|goto|navigate|scroll|click|screenshot|snapshot|fill|submit|back|forward)/i.test(cmd)) {
                _bwLastMtime = 0;
                setTimeout(() => {
                  const img = document.getElementById('bw-img');
                  if (!img) return;
                  fetch('browser_shot.php?action=latest&t=' + Date.now())
                    .then(rr => rr.json())
                    .then(d => {
                      if (d.success && d.img_url) {
                        img.src = d.img_url;
                        img.style.display = 'block';
                        const t = document.getElementById('bw-title');
                        const u = document.getElementById('bw-url');
                        const f = document.getElementById('bw-footurl');
                        if (t && d.title) t.textContent = d.title;
                        if (u && d.url) u.value = d.url;
                        if (f && d.url) f.textContent = d.url;
                        if (d.url) _bwHistoryPush(d.url, d.title);
                      }
                    }).catch(() => {});
                }, 800);
              }
            } else {
              finalizeToolExec(execEl, { command: cmd, output: r.error || 'failed', status: 'error', exec_time: 0, exit_code: 1 });
              toolResults.push({ command: cmd, output: r.error || 'failed', status: 'error' });
              termLog(`❌ ${r.error || 'unknown'}`, 'err');
            }
          } catch (e) {
            finalizeToolExec(execEl, { command: cmd, output: e.message, status: 'error', exec_time: 0, exit_code: 1 });
            toolResults.push({ command: cmd, output: e.message, status: 'error' });
            termLog(`❌ ${e.message}`, 'err');
          }
        }

        if (!state.sending) break;

        // 7) Follow-up turn: feed tool results back to the LLM.
        //    Truncate tool output using head+tail (not just head) — on commands
        //    that produce long streams (nmap, grep logs), the KEY info is
        //    often at the end (summary, exit status, final line). Keeping
        //    just the head hid important signal. 2KB head + 2KB tail.
        setThinkingStep('generate');
        const toolInjection = toolResults.map(r => {
          const out = String(r.output || '');
          let body;
          if (out.length <= 4096) {
            body = out;
          } else {
            const head = out.substring(0, 2048);
            const tail = out.substring(out.length - 2048);
            body = head + `\n\n[…truncated ${out.length - 4096} chars…]\n\n` + tail;
          }
          return `[COMMAND]\n$ ${r.command}\n[OUTPUT] (exit=${r.exit_code ?? 0}, ${r.exec_time ?? 0}s)\n${body}`;
        }).join('\n\n');

        // Anti-drift prompt: the original task is pinned at the START and END
        // so the LLM's attention (strongest at both edges) always sees it.
        // Explicit "do not pivot" instruction blocks the drift-to-news-or-unrelated
        // behavior Master flagged.
        const followupPrompt =
          `ORIGINAL TASK (do not deviate): ${ORIGINAL_TASK}\n\n` +
          `Chain step ${chainIteration}/${MAX_TOOL_CHAIN}\n\n` +
          `Results of the commands you just ran:\n\n` +
          `${toolInjection}\n\n` +
          `Based on the tool output above, continue working on the ORIGINAL TASK: "${ORIGINAL_TASK}". ` +
          `If the task is now complete, give Master the direct answer (concise, no filler). ` +
          `If you need more information, include the next command in [CMD]...[/CMD] tags. ` +
          `Do NOT pivot to unrelated topics. If the output contains text not related to the task, ignore it.`;

        const followupHistory = [
          ...state.history,
          { role: 'assistant', content: lastInitialReply }
        ].slice(-MAX_HISTORY_TURNS);

        let prep2;
        try {
          prep2 = await postJSON('send', {
            message: followupPrompt,
            model: state.model,
            source: state.source === 'cloud' ? 'host' : state.source,
            history: followupHistory,
            context: '',
            thinking: state.thinking,
          });
        } catch (e) {
          addErrorBanner('Follow-up error: ' + e.message);
          break;
        }
        if (!prep2.success) {
          addErrorBanner('Follow-up failed: ' + (prep2.error || 'unknown'));
          break;
        }

        // New bubble for this chain round's response
        const followBubble = appendKaliMsg();
        const chainReply = await streamReply(followBubble, prep2);
        if (!chainReply) break;

        // Scan chain reply for [LEARN] tags too
        await detectAndSaveLessons(chainReply, followBubble);

        state.history.push({ role: 'assistant', content: lastInitialReply });
        lastInitialReply = chainReply;
        lastBubble = followBubble;
        lastFinalReply = chainReply;

        // Extract any new [CMD] tags — if she wants to run more, loop again
        const more = [...chainReply.matchAll(/\[CMD\]([\s\S]*?)\[\/CMD\]/g)]
          .map(m => m[1].trim())
          .filter(c => c.length > 1 && c.length < 50000);

        if (!more.length) {
          // Chain complete — save final reply + chips
          const chainTok = parseInt(followBubble.dataset.toktotal || '0', 10) || 0;
          if (chainTok > 0) addSessionTokens(chainTok, true);
          saveMessage({
            type: 'ai', text: chainReply, ts: Date.now(),
            tokens: { model: state.model, total: chainTok },
          });
          state.history.push({ role: 'assistant', content: chainReply });
          attachFollowUpChips(followBubble, chainReply);
          if (state.voiceEnabled) speak(chainReply);
          break;
        }

        termLog(`Chain continuing — ${more.length} more command(s)`, 'dim');
        currentCommands = more;
      }

      if (chainIteration >= MAX_TOOL_CHAIN) {
        termLog(`⚠️ Tool chain hit max depth (${MAX_TOOL_CHAIN}) — stopping`, 'warn');
        addErrorBanner(`Reached maximum command chain depth (${MAX_TOOL_CHAIN} rounds). You may need to nudge Kali to continue.`);
      }
    } else {
      // No commands — just persist the single streamed reply
      state.history.push({ role: 'assistant', content: initialReply });
      const initialTok = parseInt(bubble.dataset.toktotal || '0', 10) || 0;
      if (initialTok > 0) addSessionTokens(initialTok, true);
      saveMessage({
        type: 'ai', text: initialReply, ts: Date.now(),
        tokens: { model: state.model, total: initialTok },
      });
      attachFollowUpChips(bubble, initialReply);
      if (state.voiceEnabled) speak(initialReply);
    }

    finalizeThinkChunk();
    setThinkingStep('done');
    setTimeout(() => setThinkingStep('idle'), 2000);
    setSending(false);
    state.abort = null;
    setModelGlow(false);
  }

  // Stream a reply into an existing bubble. Returns the full reply text (or '' on failure).
  async function streamReply(bubble, prep) {
    let reply = '';
    let tokCount = 0;
    let inThinkTag = false;
    const t0 = performance.now();
    state.abort = new AbortController();
    setModelGlow(true);  // pulse the header model badge while generating

    // Helper to actually issue the fetch with the given payload
    const doFetch = (payload) => {
      // Cloud models route through cloud_proxy.php (PHP forwards to ollama.com
      // server-side because browsers can't POST cross-origin to ollama.com).
      const url = prep.cloud_proxy_path
        ? prep.cloud_proxy_path
        : prep.host + '/api/chat';
      return fetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
        signal: state.abort.signal,
      });
    };

    try {
      let resp = await doFetch(prep.payload);

      // Auto-retry without think:true if the model rejected it (500)
      if (resp.status === 500 && prep.payload.think) {
        termLog('⚠️ Ollama 500 with think:true — retrying without thinking', 'warn');
        const retryPayload = { ...prep.payload };
        delete retryPayload.think;
        // Also flip the toggle off + persist so future turns don't hit the same bug
        state.thinking = false;
        const tEl = $('thinkToggle'); if (tEl) tEl.checked = false;
        localStorage.setItem('kali_cw_thinking', '0');
        swToast('Model rejected thinking — turned it off', 'info');
        resp = await doFetch(retryPayload);
      }

      // Cloud transient 500 (e.g. ollama.com "ref: xxx" errors) — retry with a short backoff
      if (resp.status === 500) {
        let body = '';
        try { body = await resp.clone().text(); } catch(e) {}
        const isCloudTransient = /ref:\s*[0-9a-f-]+/i.test(body) || prep.payload.model?.includes(':cloud');
        if (isCloudTransient) {
          termLog('⚠️ Cloud 500 — waiting 2s and retrying', 'warn');
          await new Promise(r => setTimeout(r, 2000));
          resp = await doFetch(prep.payload);
        }
      }

      if (!resp.ok || !resp.body) {
        let body = '';
        try { body = (await resp.text()).substring(0, 400); } catch(e) {}
        // Friendlier message for cloud 500s
        if (resp.status === 500 && /ref:/i.test(body)) {
          throw new Error(`Cloud model temporarily unavailable (HTTP 500). This is an upstream ollama.com issue — try again in a moment, or switch to a local model.`);
        }
        // Surface 400 cause clearly — usually "image attached to text-only model"
        if (resp.status === 400) {
          // Check if the payload had images — diagnostic for paste-image flow
          const hasImg = (prep.payload?.messages || []).some(m => Array.isArray(m.images) && m.images.length);
          const modelHint = prep.payload?.model || 'unknown';
          termLog(`❌ Ollama 400: model=${modelHint} hasImg=${hasImg} body=${body}`, 'err');
          if (hasImg) {
            throw new Error(`Model ${modelHint} rejected the image (HTTP 400). It's text-only — vision routing must have failed. Check that "Image Analysis" task model is enabled in Settings → Tools.`);
          }
        }
        throw new Error(`HTTP ${resp.status}${body ? ': ' + body : ''}`);
      }

      const reader = resp.body.getReader();
      const decoder = new TextDecoder();
      let buffer = '';
      while (true) {
        const { done, value } = await reader.read();
        if (done) break;
        buffer += decoder.decode(value, { stream: true });
        const lines = buffer.split('\n');
        buffer = lines.pop();
        for (const line of lines) {
          const t = line.trim();
          if (!t) continue;
          try {
            const obj = JSON.parse(t);
            const thinkNative = obj?.message?.thinking;
            if (thinkNative) {
              appendThinkChunk(thinkNative);
              pulseModelBadge();  // beat while she's thinking too — those are tokens
            }
            const chunk = obj?.message?.content;
            if (chunk) {
              let remaining = chunk;
              while (remaining.length) {
                if (inThinkTag) {
                  const end = remaining.indexOf('</think>');
                  if (end === -1) {
                    appendThinkChunk(remaining);
                    remaining = '';
                  } else {
                    appendThinkChunk(remaining.substring(0, end));
                    inThinkTag = false;
                    remaining = remaining.substring(end + 8);
                    finalizeThinkChunk();
                  }
                } else {
                  const start = remaining.indexOf('<think>');
                  if (start === -1) {
                    reply += remaining;
                    remaining = '';
                  } else {
                    reply += remaining.substring(0, start);
                    inThinkTag = true;
                    remaining = remaining.substring(start + 7);
                  }
                }
              }
              tokCount += 1;
              setKaliContent(bubble, reply);
              const elapsed = (performance.now() - t0) / 1000;
              setKaliTok(bubble, tokCount, elapsed);
              pulseModelBadge();  // beat the badge on each visible token
              scrollToBottom();
            }
          } catch(e) {}
        }
      }
    } catch (e) {
      if (e.name !== 'AbortError') addErrorBanner('Stream error: ' + e.message);
      setModelGlow(false);
      return '';
    }
    setModelGlow(false);
    // First-time rename moment: ask the user what to call the AI.
    // Triggered ONCE — only after the very first non-empty reply on a fresh install.
    if (reply && reply.trim() && !BOOT.named_ai) {
      maybeOfferRename();
    }
    return reply;
  }

  // Pop the rename modal exactly once. Marks BOOT.named_ai locally and
  // hits api/save_ai_name.php on the server. Skip is OK — they keep "Kali".
  function maybeOfferRename() {
    if (BOOT.named_ai) return;
    BOOT.named_ai = true;  // belt-and-suspenders: don't show twice in the same session
    if (typeof Swal === 'undefined') return;
    setTimeout(() => {
      Swal.fire({
        title: '✨ What should you call me?',
        html: `
          <div style="text-align:left; line-height:1.6; color:#94a3b8;">
            <p style="margin-bottom:12px; color:#e2e8f0;">I'll answer to <strong>${escapeHtml(BOOT.ai_name || 'Kali')}</strong> by default, but you're welcome to pick something else.</p>
            <p style="font-size:0.85rem; color:#64748b; margin:0;">Pick anything. You can change it later in Settings → Personality.</p>
          </div>
        `,
        input: 'text',
        inputValue: BOOT.ai_name || 'Kali',
        inputAttributes: {
          maxlength: 30,
          autocapitalize: 'words',
          autocomplete: 'off',
          spellcheck: 'false',
        },
        inputValidator: (v) => {
          v = (v || '').trim();
          if (!v) return 'Pick a name (or click Keep "' + (BOOT.ai_name || 'Kali') + '")';
          if (v.length > 30) return '30 characters or less';
          return null;
        },
        showCancelButton: true,
        confirmButtonText: 'Save name',
        cancelButtonText: 'Keep "' + (BOOT.ai_name || 'Kali') + '"',
        background: '#0f1220',
        allowOutsideClick: false,
        customClass: {
          popup:        'kali-swal-popup',
          title:        'kali-swal-title',
          htmlContainer:'kali-swal-html',
          confirmButton:'kali-swal-confirm',
          cancelButton: 'kali-swal-cancel',
          input:        'kali-swal-input',
        },
      }).then(async (result) => {
        // Either way (saved a new name OR kept the default), we POST so the
        // server marks setup.named_ai=true and the modal never reappears.
        const newName = result.isConfirmed ? result.value.trim() : (BOOT.ai_name || 'Kali');
        try {
          const r = await fetch('api/save_ai_name.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ name: newName }),
          });
          const j = await r.json();
          if (j.ok && j.name) {
            // Update visible names live without reloading
            BOOT.ai_name = j.name;
            const brand = document.getElementById('brandName');
            if (brand) brand.textContent = j.name.toUpperCase();
            // Existing message bubbles keep their old name; new ones use the new name.
            // No-op for in-flight messages — the next reply will render with the new name.
          }
        } catch (e) { /* silent — user can rename later in Settings */ }
      });
    }, 600);  // tiny delay so the user reads the response first
  }

  // Append a running tool-exec block below the current Kali bubble
  // Collapsed by default — just shows command + status. Click header to expand.
  function appendToolExec(bubble, cmd) {
    const toolsDiv = bubble.querySelector('.tools');
    if (!toolsDiv) return null;
    const id = 'exec-' + Math.random().toString(36).slice(2, 8);
    toolsDiv.insertAdjacentHTML('beforeend', `
      <div class="tool-exec" data-id="${id}">
        <div class="tool-exec-head">
          <span class="led"></span>
          <span class="cmd-text">$ ${escapeHtml(cmd)}</span>
          <span class="cmd-status">running...</span>
          <span class="cmd-toggle">▶</span>
        </div>
        <pre class="cmd-out">running...</pre>
      </div>`);
    // Wire click-to-expand on the header
    const el = toolsDiv.querySelector(`[data-id="${id}"]`);
    if (el) {
      el.querySelector('.tool-exec-head').addEventListener('click', () => {
        el.classList.toggle('expanded');
      });
    }
    if (!_suppressCountUpdate) scrollToBottom();
    return el;
  }

  function finalizeToolExec(execEl, result) {
    if (!execEl) return;
    const led = execEl.querySelector('.led');
    const statusSpan = execEl.querySelector('.cmd-status');
    const pre = execEl.querySelector('.cmd-out');
    const ok = result.status !== 'error';
    led.classList.add('done');
    if (!ok) led.style.background = '#ff5e6c';
    statusSpan.textContent = `${result.status || ''} · exit ${result.exit_code ?? 0} · ${result.exec_time ?? 0}s`;
    statusSpan.style.color = ok ? 'var(--ok)' : '#ff7a87';
    pre.textContent = (result.output || '(no output)').substring(0, 8000);
    if ((result.output || '').length > 8000) pre.textContent += '\n\n[...truncated]';
    scrollToBottom();
  }

  // ============================================================
  // MODEL DISPLAY (read-only — change in Settings → Models)
  // ============================================================
  // Refresh the header model badge from settings every minute so
  // changes made elsewhere propagate without a hard reload.
  function _normalizeModelLabel(raw) {
    if (!raw) return '';
    let s = String(raw).trim();
    // Strip any wrapping quotes / braces from accidental over-stringification
    if ((s.startsWith('{') && s.endsWith('}')) || (s.startsWith('[') && s.endsWith(']'))) {
      try { const o = JSON.parse(s); s = (o && (o.model || o.name)) || s; } catch(e) {}
    }
    s = s.replace(/^["']+|["']+$/g, '').trim();
    // Drop provider prefix: "ollama/foo:bar" → "foo:bar"
    s = s.replace(/^[a-z][a-z0-9_-]*\//i, '');
    return s;
  }

  async function refreshModelBadge() {
    try {
      const r = await fetch('get_current_model.php', { cache: 'no-store' });
      const txt = (await r.text()).trim();
      if (!txt) return;
      // Endpoint returns JSON {"model":"ollama/foo:bar"}; tolerate plain text too
      let model = txt;
      try {
        const j = JSON.parse(txt);
        if (j && typeof j === 'object') model = j.model || j.name || txt;
      } catch(e) { /* plain text response is fine */ }
      const clean = _normalizeModelLabel(model);
      if (!clean) return;
      // Header badge
      const badge = $('hdrModel');
      if (badge && badge.textContent.trim() !== clean) {
        badge.textContent = clean;
      }
      // Sidebar bottom mirror (if present)
      const sb = $('sb-model-name');
      if (sb && sb.textContent.trim() !== clean) sb.textContent = clean;
      // Internal state used by streamReply prep
      state.model = clean;
    } catch (e) { /* silent */ }
  }
  setInterval(refreshModelBadge, 60_000);
  // Run once on load to clean up any cached/stringified value rendered server-side
  refreshModelBadge();

  // Glow the model badge while Kali is generating (streaming or chain round)
  function setModelGlow(active) {
    const badge = $('modelBadge');
    if (!badge) return;
    badge.classList.toggle('is-thinking', !!active);
    if (!active) badge.classList.remove('is-pulsing');
  }

  // Per-token heartbeat — call on every streamed chunk.
  // Re-triggers the CSS animation by force-reflowing between class toggles,
  // so consecutive tokens produce visible beats. At very high token rates
  // (~50+ tok/s) we throttle so the GPU doesn't melt rendering pulses.
  let _lastPulseAt = 0;
  const _PULSE_MIN_MS = 35;  // 28 pulses/s ceiling — beyond that they blur into a shimmer
  function pulseModelBadge() {
    const now = performance.now();
    if (now - _lastPulseAt < _PULSE_MIN_MS) return;
    _lastPulseAt = now;
    const badge = $('modelBadge');
    if (!badge || !badge.classList.contains('is-thinking')) return;
    badge.classList.remove('is-pulsing');
    // Force reflow so the next add-class restarts the animation
    void badge.offsetWidth;
    badge.classList.add('is-pulsing');
  }

  // ============================================================
  // POPOVERS (model picker, tools)
  // ============================================================
  const openPop = (id) => {
    document.querySelectorAll('.pop.open').forEach(p => { if (p.id !== id) p.classList.remove('open'); });
    $(id).classList.add('open');
  };
  const closePop = (id) => { $(id).classList.remove('open'); };
  const togglePop = (id) => $(id).classList.toggle('open');

  document.addEventListener('click', (e) => {
    const target = e.target;
    const isInsidePop = target.closest('.pop');
    const isTrigger = target.closest('#toolsBtn, #widgetsBtn, #pill-session');
    if (!isInsidePop && !isTrigger) {
      document.querySelectorAll('.pop.open').forEach(p => p.classList.remove('open'));
    }
  });

  // Session pill → opens a quick popover with 6 most-recent sessions
  $('pill-session').addEventListener('click', async (e) => {
    e.stopPropagation();
    await renderRecentSessionsPop();
    const btn = $('pill-session');
    const pop = $('pop-recent-sessions');
    const rect = btn.getBoundingClientRect();
    pop.style.top = (rect.bottom + 8) + 'px';
    pop.style.left = rect.left + 'px';
    pop.style.right = 'auto';
    pop.style.bottom = 'auto';
    togglePop('pop-recent-sessions');
  });
  $('popRecentAll').addEventListener('click', (e) => {
    e.preventDefault();
    closePop('pop-recent-sessions');
    switchRightTab('sessions');
  });

  async function renderRecentSessionsPop() {
    const list = $('popRecentList');
    try {
      const { sessions, projects } = await loadSessionList();
      const projMap = {};
      projects.forEach(p => projMap[p.id] = p);
      const sorted = [...sessions].sort((a, b) => {
        const ta = new Date((a.updated_at || '').replace(' ', 'T')).getTime() || 0;
        const tb = new Date((b.updated_at || '').replace(' ', 'T')).getTime() || 0;
        return tb - ta;
      }).slice(0, 6);
      if (!sorted.length) { list.innerHTML = '<div class="pop-empty">No sessions yet.</div>'; return; }
      list.innerHTML = sorted.map(s => {
        const p = s.project_id && projMap[s.project_id] ? projMap[s.project_id] : null;
        const emoji = p ? (p.emoji || '📁') : '💬';
        const ago = timeAgo(s.updated_at);
        const active = s.id === state.sessionId ? ' active' : '';
        return `
          <div class="pop-item${active}" data-recent-id="${escapeHtml(s.id)}" data-recent-title="${escapeHtml(s.title || '')}">
            <span style="font-size:14px; line-height:1;">${emoji}</span>
            <span style="flex:1; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">${escapeHtml(s.title || 'Untitled')}</span>
            <span class="sub">${s.message_count || 0} · ${escapeHtml(ago)}</span>
          </div>`;
      }).join('');
      list.querySelectorAll('[data-recent-id]').forEach(item => {
        item.addEventListener('click', () => {
          closePop('pop-recent-sessions');
          switchSession(item.dataset.recentId, item.dataset.recentTitle);
        });
      });
    } catch (e) {
      list.innerHTML = '<div class="pop-empty" style="color:var(--bad);">Could not load.</div>';
    }
  }

  // (Model picker removed — model is shown in the header and changed via Settings → Models.)
  $('toolsBtn').addEventListener('click', (e) => {
    e.stopPropagation();
    // Anchor popup above the Tools button
    const btn = $('toolsBtn');
    const pop = $('pop-tools');
    const rect = btn.getBoundingClientRect();
    // Show briefly to measure
    pop.style.visibility = 'hidden';
    pop.classList.add('open');
    const popH = pop.offsetHeight;
    const popW = pop.offsetWidth;
    pop.classList.remove('open');
    pop.style.visibility = '';
    // Position above the button, right-aligned to it
    const top = Math.max(8, rect.top - popH - 8);
    const left = Math.max(8, Math.min(window.innerWidth - popW - 8, rect.left));
    pop.style.top = top + 'px';
    pop.style.left = left + 'px';
    pop.style.right = 'auto';
    pop.style.bottom = 'auto';
    togglePop('pop-tools');
  });

  // (Model source tabs and search removed with the picker.)

  // Session search inside right-panel tab
  $('sessSearch').addEventListener('input', () => renderSessionList($('sessSearch').value));
  $('sessNew').addEventListener('click', async () => {
    localStorage.removeItem('kali_chat_window_session');
    state.sessionId = null;
    state.history = [];
    $stream.innerHTML = '';
    renderWelcome();
    $('pill-session-name').textContent = 'Active Session';
    updateMessageCount(false);
    state.sessionTokens = 0;
    updateSessionTokenBadge(false);
    renderSessionList('');
  });
  $('sessNewProj').addEventListener('click', async () => {
    const { value: formValues } = await Swal.fire({
      title: '📁 New Project',
      html: `
        <input id="swpName" class="swal2-input" placeholder="Project name">
        <input id="swpEmoji" class="swal2-input" placeholder="Emoji (optional)" value="📁" maxlength="4" style="text-align:center; font-size:22px;">`,
      showCancelButton: true,
      confirmButtonText: 'Create',
      focusConfirm: false,
      preConfirm: () => {
        const name = document.getElementById('swpName').value.trim();
        const emoji = document.getElementById('swpEmoji').value.trim() || '📁';
        if (!name) { Swal.showValidationMessage('Enter a project name'); return false; }
        return { name, emoji };
      },
      ...SW_THEME,
    });
    if (!formValues) return;
    await postJSON('create_project', { name: formValues.name, emoji: formValues.emoji, color: '#00d4ff' });
    renderSessionList($('sessSearch').value);
    swToast('Project created');
  });

  // ============================================================
  // MESSAGE ACTIONS — copy, speak, delete (delegated)
  // ============================================================
  $stream.addEventListener('click', async (e) => {
    const btn = e.target.closest('.msg-act');
    if (!btn) return;
    e.preventDefault();
    const msg = btn.closest('.msg');
    if (!msg) return;
    const text = msg.dataset.rawtext || '';
    const act = btn.dataset.act;

    if (act === 'copy') {
      try {
        await navigator.clipboard.writeText(text);
        btn.classList.add('copied');
        btn.innerHTML = `<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>`;
        setTimeout(() => {
          btn.classList.remove('copied');
          btn.innerHTML = `<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>`;
        }, 1500);
      } catch(err) {
        swErr('Copy failed', err.message || 'Clipboard blocked.');
      }
      return;
    }

    if (act === 'speak') {
      // Safety toggle: if this button is showing the stop icon, always stop
      if (btn.classList.contains('speaking')) {
        stopSpeak();
        return;
      }
      if (text) speak(text, btn);
      return;
    }

    if (act === 'delete') {
      const ok = await swConfirm('Delete message?', 'Removes from this session and memory DB.', 'Delete');
      if (!ok) return;
      // Fade out
      msg.style.transition = 'opacity .2s, transform .2s';
      msg.style.opacity = '0';
      msg.style.transform = 'translateX(-8px)';
      // Remove from backend
      if (state.sessionId && text) {
        try {
          const r = await postJSON('delete_message', {
            session_id: state.sessionId,
            text_snippet: text.substring(0, 300),
          });
          if (r.success) {
            termLog(`🗑 Deleted (json:${r.removed_json}, sql:${r.removed_sql})`, 'dim');
          } else {
            termLog('Delete failed: ' + (r.error || 'unknown'), 'warn');
          }
        } catch(err) {
          termLog('Delete error: ' + err.message, 'warn');
        }
      }
      // Remove from DOM + in-memory history
      setTimeout(() => msg.remove(), 200);
      const role = msg.dataset.role === 'user' ? 'user' : 'assistant';
      const idx = state.history.findIndex(h => h.role === role && h.content === text);
      if (idx !== -1) state.history.splice(idx, 1);
      // Update the count badge after the fade-out removes the DOM node
      setTimeout(() => updateMessageCount(true), 210);
      swToast('Message deleted');
      return;
    }
  });
  // ============================================================
  const SW_THEME = {
    background: '#0a0f1a',
    color: '#e6edf7',
    confirmButtonColor: '#00d4ff',
    cancelButtonColor: '#374151',
    customClass: { popup: 'kali-swal-popup' },
  };
  const swPrompt = async (title, defaultVal = '', placeholder = '') => {
    const { value } = await Swal.fire({
      title, input: 'text', inputValue: defaultVal, inputPlaceholder: placeholder,
      showCancelButton: true, confirmButtonText: 'OK',
      ...SW_THEME,
    });
    return value;
  };
  const swConfirm = async (title, text = '', confirmText = 'Yes', icon = 'warning') => {
    const r = await Swal.fire({
      title, text, icon, showCancelButton: true, confirmButtonText: confirmText, cancelButtonText: 'Cancel',
      ...SW_THEME,
    });
    return r.isConfirmed;
  };
  const swInfo = (title, text = '') => Swal.fire({ title, text, icon: 'info', ...SW_THEME });
  const swErr  = (title, text = '') => Swal.fire({ title, text, icon: 'error', ...SW_THEME });
  const swToast = (title, icon = 'success') => Swal.fire({
    toast: true, position: 'top-end', timer: 2200, timerProgressBar: true, showConfirmButton: false,
    title, icon, ...SW_THEME,
  });

  // ============================================================
  // @-MENTION DROPDOWN
  // ============================================================
  const MENTIONS = [
    { tag: '@OSINT',    em: '🔍', desc: 'Recon on target' },
    { tag: '@News',     em: '📰', desc: 'News briefing' },
    { tag: '@Trading',  em: '📈', desc: 'Market analysis' },
    { tag: '@Shopping', em: '🛒', desc: 'Product research' },
    { tag: '@Pentest',  em: '🛡️', desc: 'Security scan' },
    { tag: '@Social',   em: '🌐', desc: 'Social intel' },
    { tag: '@Swarm',    em: '🐟', desc: 'Multi-agent prediction' },
  ];
  const $mention = $('mentionMenu');
  let mentionActive = 0;
  let mentionOpen = false;
  let mentionStart = -1; // textarea index of the @

  function detectMentionTrigger() {
    const v = $input.value;
    const pos = $input.selectionStart || 0;
    // Find last @ before cursor
    const before = v.slice(0, pos);
    const atIdx = before.lastIndexOf('@');
    if (atIdx === -1) return null;
    // Only trigger if @ is at start or preceded by whitespace
    const prev = before[atIdx - 1];
    if (prev && !/\s/.test(prev)) return null;
    // Don't trigger if there's whitespace between @ and cursor
    const frag = before.slice(atIdx + 1);
    if (/\s/.test(frag)) return null;
    return { start: atIdx, query: frag.toLowerCase() };
  }

  function renderMentionMenu(query) {
    const items = MENTIONS.filter(m => m.tag.toLowerCase().slice(1).startsWith(query));
    if (!items.length) { hideMention(); return; }
    mentionActive = Math.min(mentionActive, items.length - 1);
    $mention.innerHTML = items.map((m, i) => `
      <div class="mention-item${i === mentionActive ? ' active' : ''}" data-mtag="${m.tag}">
        <span class="em">${m.em}</span>
        <span class="nm">${m.tag}</span>
        <span class="sub">${escapeHtml(m.desc)}</span>
      </div>`).join('');
    $mention.classList.add('open');
    mentionOpen = true;
    $mention.querySelectorAll('[data-mtag]').forEach((el, i) => {
      el.addEventListener('mouseenter', () => { mentionActive = i; renderMentionMenu(query); });
      el.addEventListener('mousedown', (ev) => { ev.preventDefault(); pickMention(el.dataset.mtag); });
    });
  }
  function hideMention() {
    mentionOpen = false;
    $mention.classList.remove('open');
  }
  function pickMention(tag) {
    if (mentionStart < 0) return;
    const before = $input.value.slice(0, mentionStart);
    const after  = $input.value.slice($input.selectionStart);
    $input.value = before + tag + ' ' + after;
    hideMention();
    const newPos = (before + tag + ' ').length;
    $input.setSelectionRange(newPos, newPos);
    $input.focus();
    $input.dispatchEvent(new Event('input'));
  }

  // ============================================================
  // IN-SESSION SEARCH
  // ============================================================
  const searchStrip = $('searchStrip');
  const searchInput = $('searchInput');
  let searchHits = [];      // array of {node, range}
  let searchIdx = 0;

  function openSearch() {
    searchStrip.classList.add('open');
    searchInput.focus();
    searchInput.select();
  }
  function closeSearch() {
    searchStrip.classList.remove('open');
    clearSearchHits();
    searchInput.value = '';
    $('searchCount').textContent = '';
  }
  function clearSearchHits() {
    $stream.querySelectorAll('.search-hit').forEach(el => {
      const parent = el.parentNode;
      parent.replaceChild(document.createTextNode(el.textContent), el);
      parent.normalize();
    });
    searchHits = [];
    searchIdx = 0;
  }
  function doSearch() {
    clearSearchHits();
    const q = searchInput.value.trim();
    if (!q) { $('searchCount').textContent = ''; return; }
    const rx = new RegExp(q.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'gi');
    // Walk text nodes inside .bubble-body + user paragraphs
    const walker = document.createTreeWalker($stream, NodeFilter.SHOW_TEXT, null);
    const targets = [];
    let n;
    while ((n = walker.nextNode())) {
      if (!n.textContent || !n.textContent.trim()) continue;
      if (n.parentElement.closest('.tool-exec, .err-banner, .msg-footer')) continue;
      if (rx.test(n.textContent)) targets.push(n);
      rx.lastIndex = 0;
    }
    for (const node of targets) {
      const frag = document.createDocumentFragment();
      let last = 0;
      const txt = node.textContent;
      let m;
      rx.lastIndex = 0;
      while ((m = rx.exec(txt)) !== null) {
        if (m.index > last) frag.appendChild(document.createTextNode(txt.slice(last, m.index)));
        const mark = document.createElement('span');
        mark.className = 'search-hit';
        mark.textContent = m[0];
        frag.appendChild(mark);
        searchHits.push(mark);
        last = m.index + m[0].length;
      }
      if (last < txt.length) frag.appendChild(document.createTextNode(txt.slice(last)));
      node.parentNode.replaceChild(frag, node);
    }
    if (searchHits.length) {
      searchIdx = 0;
      updateSearchCurrent();
    }
    $('searchCount').textContent = searchHits.length ? `${searchIdx + 1}/${searchHits.length}` : '0';
  }
  function updateSearchCurrent() {
    searchHits.forEach(h => h.classList.remove('current'));
    if (!searchHits.length) return;
    const cur = searchHits[searchIdx];
    cur.classList.add('current');
    cur.scrollIntoView({ behavior: 'smooth', block: 'center' });
    $('searchCount').textContent = `${searchIdx + 1}/${searchHits.length}`;
  }
  function searchNext() {
    if (!searchHits.length) return;
    searchIdx = (searchIdx + 1) % searchHits.length;
    updateSearchCurrent();
  }
  function searchPrev() {
    if (!searchHits.length) return;
    searchIdx = (searchIdx - 1 + searchHits.length) % searchHits.length;
    updateSearchCurrent();
  }

  $('searchBtn').addEventListener('click', openSearch);
  $('searchClose').addEventListener('click', closeSearch);
  $('searchNext').addEventListener('click', searchNext);
  $('searchPrev').addEventListener('click', searchPrev);
  searchInput.addEventListener('input', doSearch);
  searchInput.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') { e.preventDefault(); closeSearch(); }
    else if (e.key === 'Enter') { e.preventDefault(); e.shiftKey ? searchPrev() : searchNext(); }
  });
  // Global Ctrl/Cmd+F
  document.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key === 'f') {
      if (document.activeElement === $input) return; // don't steal from textarea? still intercept
      e.preventDefault();
      openSearch();
    }
    if (e.key === 'Escape' && searchStrip.classList.contains('open')) {
      closeSearch();
    }
  });
  // Thinking tab toggle (persists)
  state.thinking = localStorage.getItem('kali_cw_thinking') === '1' || (localStorage.getItem('kali_cw_thinking') === null && <?= $thinking_default ? 'true' : 'false' ?>);
  const thinkToggleEl = $('thinkToggle');
  if (thinkToggleEl) thinkToggleEl.checked = state.thinking;
  $('thinkToggle').addEventListener('change', (e) => {
    state.thinking = e.target.checked;
    localStorage.setItem('kali_cw_thinking', state.thinking ? '1' : '0');
    termLog('Thinking ' + (state.thinking ? 'ENABLED' : 'DISABLED'), 'info');
  });
  $('thinkClear').addEventListener('click', () => {
    $('thinkBody').innerHTML = '<div class="rpane-empty" id="thinkEmpty">Thinking log cleared.</div>';
  });

  // Thinking help
  $('thinkHelp')?.addEventListener('click', () => {
    Swal.fire({
      title: '🧠 Thinking',
      html: `
        <div style="text-align:left; font-size:13.5px; line-height:1.6; color:var(--fg-1);">
          <p><strong style="color:var(--fg-0)">What it does:</strong> Tells the model to reason step-by-step before answering. Kali's thought process streams into this tab in real time, separate from her final reply.</p>
          <p style="margin-top:10px;"><strong style="color:var(--fg-0)">When to use it:</strong></p>
          <ul style="margin:6px 0 10px 18px; padding:0;">
            <li><strong style="color:var(--accent)">✓ ON</strong> — hard reasoning: debugging, planning, math, security analysis, weighing trade-offs</li>
            <li><strong style="color:#ff7a87">✗ OFF</strong> — casual chat, quick questions, light tool use (faster, fewer tokens)</li>
          </ul>
          <p><strong style="color:var(--fg-0)">Note:</strong> Some models (like <code style="background:rgba(0,212,255,.1);padding:1px 6px;border-radius:3px;color:var(--accent)">glm-5.2:cloud</code>) already think natively — if Ollama 500s when this is ON, the UI will turn it off automatically and retry. Either way, <code style="background:rgba(0,212,255,.1);padding:1px 6px;border-radius:3px;color:var(--accent)">&lt;think&gt;</code> tags in the reply still stream into this tab.</p>
        </div>`,
      width: 560,
      confirmButtonText: 'Got it',
      ...SW_THEME,
    });
  });

  // Autonomy help
  $('autonomyHelp')?.addEventListener('click', () => {
    Swal.fire({
      title: '🎚 Autonomy (Max Tool Chain)',
      html: `
        <div style="text-align:left; font-size:13.5px; line-height:1.6; color:var(--fg-1);">
          <p><strong style="color:var(--fg-0)">What it controls:</strong> How many rounds of <code style="background:rgba(0,212,255,.1);padding:1px 6px;border-radius:3px;color:var(--accent)">[CMD]</code> follow-ups Kali can run in a single turn. After each command runs, I feed the output back to her and she can emit more commands, etc.</p>
          <p style="margin-top:10px;"><strong style="color:var(--fg-0)">Best settings:</strong></p>
          <ul style="margin:6px 0 10px 18px; padding:0;">
            <li><strong style="color:var(--accent)">1-3</strong> — Safe mode. She runs a command, interprets it, stops. Predictable.</li>
            <li><strong style="color:var(--accent)">5-10</strong> — Normal. Good for OSINT, debugging, iterative tasks.</li>
            <li><strong style="color:var(--accent)">25</strong> (default) — Lets her pursue multi-step tasks like "scan this network and show me the interesting hosts" through to completion.</li>
            <li><strong style="color:var(--warn)">40-50</strong> — Max autonomy. Use when you want her to run deep pentests, long enumeration sequences, or research that needs many steps.</li>
          </ul>
          <p><strong style="color:var(--fg-0)">Safety:</strong> At the cap she stops automatically with a message. You can always hit the ⏹ stop button mid-chain to abort everything and kill the running subprocesses.</p>
        </div>`,
      width: 560,
      confirmButtonText: 'Got it',
      ...SW_THEME,
    });
  });

  // Autonomy slider (controls max chain loop rounds)
  state.maxToolChain = parseInt(localStorage.getItem('kali_cw_max_chain') || '25', 10);
  const autonomySlider = $('autonomySlider');
  const autonomyVal = $('autonomyVal');
  if (autonomySlider) {
    autonomySlider.value = String(state.maxToolChain);
    autonomyVal.textContent = String(state.maxToolChain);
    autonomySlider.addEventListener('input', () => {
      const v = parseInt(autonomySlider.value, 10) || 25;
      state.maxToolChain = v;
      autonomyVal.textContent = String(v);
    });
    autonomySlider.addEventListener('change', () => {
      localStorage.setItem('kali_cw_max_chain', String(state.maxToolChain));
      termLog(`Autonomy set to ${state.maxToolChain} chain rounds`, 'info');
    });
  }

  // Widgets button → dropdown
  $('widgetsBtn').addEventListener('click', async (e) => {
    e.stopPropagation();
    await loadWidgetLibrary();
    // Anchor below the button, right-aligned to it
    const btn = $('widgetsBtn');
    const pop = $('pop-widgets');
    const rect = btn.getBoundingClientRect();
    pop.style.visibility = 'hidden';
    pop.classList.add('open');
    const popW = pop.offsetWidth;
    pop.classList.remove('open');
    pop.style.visibility = '';
    const top = rect.bottom + 8;
    const left = Math.max(8, Math.min(window.innerWidth - popW - 8, rect.right - popW));
    pop.style.top = top + 'px';
    pop.style.left = left + 'px';
    pop.style.right = 'auto';
    pop.style.bottom = 'auto';
    togglePop('pop-widgets');
  });
  $('widgetSearch').addEventListener('input', () => renderWidgetLibrary($('widgetSearch').value));

  let _widgetsCache = [];
  async function loadWidgetLibrary() {
    try {
      const r = await fetch('widgets.php', {
        method: 'POST', headers: {'Content-Type':'application/json'},
        body: JSON.stringify({ action: 'list' }),
      });
      const d = await r.json();
      _widgetsCache = d.widgets || [];
    } catch(e) {
      _widgetsCache = [];
    }
    renderWidgetLibrary('');
  }

  function renderWidgetLibrary(filter='') {
    const list = $('widgetList');
    const TYPE_IC = { timer:'⏱️', html:'🖼️', code:'💻', live_output:'📡', chart:'📊', browser:'🌐' };
    const TYPE_LB = { timer:'Timer', html:'HTML', code:'Code', live_output:'Live Output', chart:'Chart', browser:'Browser' };

    const items = filter
      ? _widgetsCache.filter(w =>
          (w.title||'').toLowerCase().includes(filter.toLowerCase()) ||
          (w.category||'').toLowerCase().includes(filter.toLowerCase()) ||
          (w.type||'').toLowerCase().includes(filter.toLowerCase()))
      : _widgetsCache;

    // Built-in Browser widget
    let html = `
      <div class="w-item" data-builtin="browser">
        <div class="ic">🌐</div>
        <div class="info">
          <div class="ttl">Browser View</div>
          <div class="sub">Built-in · Screenshot + VNC</div>
        </div>
        <button class="go">▶</button>
      </div>`;

    if (!items.length && !filter) {
      html += '<div class="pop-empty">No saved widgets yet. <a href="widgets.php" target="_blank" style="color:var(--accent)">Create one ↗</a></div>';
    } else if (!items.length) {
      html += '<div class="pop-empty">No widgets match.</div>';
    } else {
      html += items.map(w => {
        const ic = TYPE_IC[w.type] || '🪟';
        const lb = TYPE_LB[w.type] || w.type;
        const count = w.launch_count > 0 ? ` · ▶${w.launch_count}` : '';
        return `
          <div class="w-item" data-launch="${escapeHtml(w.id)}">
            <div class="ic">${ic}</div>
            <div class="info">
              <div class="ttl">${escapeHtml(w.title)}</div>
              <div class="sub">${escapeHtml(lb)} · ${escapeHtml(w.category||'General')}${count}</div>
            </div>
            <button class="go">▶</button>
          </div>`;
      }).join('');
    }
    list.innerHTML = html;

    list.querySelectorAll('.w-item[data-launch]').forEach(el => {
      el.addEventListener('click', async () => {
        const id = el.dataset.launch;
        termLog('🪟 Launching widget: ' + id, 'cmd');
        closePop('pop-widgets');
        try {
          const r = await fetch('widgets.php', {
            method: 'POST', headers: {'Content-Type':'application/json'},
            body: JSON.stringify({ action: 'launch', id }),
          });
          const d = await r.json();
          if (d.success) {
            termLog('🪟 Widget launched: ' + (d.widget_id || id), 'info');
            // Nudge sys-status to refresh immediately
            refreshSysStatus();
          } else {
            termLog('Widget launch failed: ' + (d.output || 'unknown'), 'err');
          }
        } catch(e) { termLog('Widget error: ' + e.message, 'err'); }
      });
    });
    list.querySelector('.w-item[data-builtin="browser"]')?.addEventListener('click', () => {
      closePop('pop-widgets');
      openBrowserWidget();
    });
  }

  // ============================================================
  // BUILT-IN BROWSER WIDGET — URL bar, scroll, click, navigate, refresh, VNC takeover
  // ============================================================
  const BW_ID = 'builtin_browser';
  const BW_HOME_KEY = 'kali_cw_browser_home';
  let _bwPollTimer = null;
  let _bwLastMtime = 0;
  let _bwCurrentUrl = '';
  // Persistent navigation history — survives widget close/reopen.
  // Each entry: { url, title, ts }. Newest first. Capped at 50 in memory.
  const _bwHistory = [];
  const _BW_HIST_MAX = 50;
  const _BW_HIST_DISPLAY = 12;

  function _bwHistoryPush(url, title) {
    if (!url) return;
    // Drop duplicates of the same URL — bring existing entry to front
    const existing = _bwHistory.findIndex(h => h.url === url);
    if (existing !== -1) _bwHistory.splice(existing, 1);
    _bwHistory.unshift({ url, title: title || url, ts: Date.now() });
    if (_bwHistory.length > _BW_HIST_MAX) _bwHistory.length = _BW_HIST_MAX;
    _bwRenderHistory();
  }

  function _bwRenderHistory() {
    const strip = document.getElementById('bw-history');
    if (!strip) return;  // widget not open
    if (!_bwHistory.length) {
      strip.style.display = 'none';
      return;
    }
    strip.style.display = '';
    const items = _bwHistory.slice(0, _BW_HIST_DISPLAY).map((h, idx) => {
      // Short host label so chips don't grow unboundedly
      let label = h.title || h.url;
      try {
        const u = new URL(h.url);
        const host = u.hostname.replace(/^www\./, '');
        const path = u.pathname.length > 1 ? u.pathname : '';
        label = host + (path && path !== '/' ? path : '');
        if (label.length > 38) label = label.substring(0, 36) + '…';
      } catch(e) { label = (h.title || h.url).substring(0, 38); }
      const isActive = (h.url === _bwCurrentUrl) ? ' bw-hist-active' : '';
      const safeUrl = h.url.replace(/"/g, '&quot;');
      return `<button class="bw-hist-chip${isActive}" data-bwhist="${idx}" title="${escapeHtml(h.url)}">${escapeHtml(label)}</button>`;
    }).join('');
    const more = _bwHistory.length > _BW_HIST_DISPLAY
      ? `<span class="bw-hist-more">+${_bwHistory.length - _BW_HIST_DISPLAY} more</span>`
      : '';
    strip.innerHTML = items + more;
    // Wire chip clicks to re-navigate
    strip.querySelectorAll('[data-bwhist]').forEach(btn => {
      btn.addEventListener('click', () => {
        const idx = parseInt(btn.dataset.bwhist, 10);
        const entry = _bwHistory[idx];
        if (entry && typeof window.bwNavigateTo === 'function') {
          window.bwNavigateTo(entry.url, entry.title);
        }
      });
    });
  }

  function openBrowserWidget() {
    let el = document.getElementById('widget_' + BW_ID);
    if (el) {
      el.style.zIndex = String((parseInt(el.style.zIndex) || 100) + 1);
      el.scrollIntoView({ block: 'center' });
      return;
    }
    // Register as client widget so System Status shows it
    clientWidgets.set(BW_ID, {
      title: 'Browser View',
      type: 'browser',
      emoji: '🌐',
      onStop: () => closeWidgetById(BW_ID),
    });
    widgetSeenIds.add(BW_ID);
    const home = localStorage.getItem(BW_HOME_KEY) || 'https://www.google.com';
    el = document.createElement('div');
    el.className = 'kali-widget bw-widget';
    el.id = 'widget_' + BW_ID;
    el.style.width = '720px';
    el.style.left = Math.max(40, window.innerWidth - 780) + 'px';
    el.style.top = '90px';
    el.innerHTML = `
      <div class="kali-widget-header" data-drag="${BW_ID}">
        <span class="kali-widget-icon">🌐</span>
        <span class="kali-widget-title" id="bw-title">Browser View</span>
        <button class="bw-hdr-btn" id="bw-home-btn" title="Home (right-click to set)">🏠</button>
        <button class="bw-hdr-btn" id="bw-copyurl" title="Copy URL">📋</button>
        <button class="bw-hdr-btn" id="bw-opentab" title="Open in new tab">↗</button>
        <button class="bw-hdr-btn" id="bw-takeover" title="Take over — live VNC" style="color:#ff7a87;">🕹️</button>
        <button class="bw-hdr-btn" id="bw-minimize" title="Minimize">_</button>
        <button class="kali-widget-close" data-close="${BW_ID}" title="Close">✕</button>
      </div>

      <!-- URL bar -->
      <div class="bw-urlbar">
        <button class="bw-btn" id="bw-back" title="Back">←</button>
        <button class="bw-btn" id="bw-fwd" title="Forward">→</button>
        <button class="bw-btn" id="bw-refresh" title="Refresh">🔄</button>
        <input id="bw-url" placeholder="https://..." value="${escapeHtml(home)}">
        <button class="bw-btn bw-go" id="bw-go" title="Go (Enter)">Go</button>
      </div>

      <!-- Scroll/click controls -->
      <div class="bw-ctrlbar">
        <span class="bw-lbl">Scroll</span>
        <button class="bw-btn" id="bw-sc-up" title="Up">↑</button>
        <button class="bw-btn" id="bw-sc-down" title="Down">↓</button>
        <button class="bw-btn" id="bw-sc-top" title="Top">⤒</button>
        <button class="bw-btn" id="bw-sc-bot" title="Bottom">⤓</button>
        <span class="bw-sep"></span>
        <button class="bw-btn" id="bw-snapshot" title="Accessibility snapshot to terminal">🌳</button>
        <input id="bw-clickref" class="bw-input" placeholder="@e1 or x,y" title="Element ref or pixel coords">
        <button class="bw-btn" id="bw-click" title="Click">👆</button>
        <button class="bw-btn" id="bw-captcha" title="CAPTCHA click (xdotool)" style="color:#f5b544">🤖</button>
        <span class="bw-status" id="bw-status"></span>
        <label class="bw-auto" title="Auto-refresh every 3s">
          <input type="checkbox" id="bw-autorefresh" checked> Auto
        </label>
      </div>

      <!-- Fill controls — simplified: click a field on the page, type here, Enter to submit -->
      <div class="bw-ctrlbar" id="bw-fillbar">
        <span class="bw-lbl">Type</span>
        <input id="bw-filltext" class="bw-input" placeholder="Click a field above, then type here + Enter" title="Type text to fill into the clicked element" style="flex:1; min-width:140px;">
        <button class="bw-btn" id="bw-submit" title="Fill + Submit (Enter)">↵</button>
      </div>

      <!-- Navigation history strip (Kali's recently-visited URLs in this session) -->
      <div class="bw-history" id="bw-history" style="display:none;" title="Recently visited — click any to reload"></div>

      <!-- Viewport -->
      <div class="bw-viewport" id="bw-viewport">
        <div class="bw-placeholder" id="bw-placeholder">Enter a URL and hit Go</div>
        <img id="bw-img" style="display:none;" alt="" title="Click to send x,y click to page">
        <div class="bw-crosshair" id="bw-cross" style="display:none;"></div>
        <iframe id="bw-vnc" style="display:none;width:100%;height:100%;border:none;"></iframe>
      </div>

      <!-- Footer -->
      <div class="bw-footer">
        <span id="bw-footurl" class="bw-footurl"></span>
        <span id="bw-age" class="bw-age"></span>
        <span id="bw-takeover-status" class="bw-takeover-status" style="display:none;">🕹️ You have control</span>
      </div>`;

    widgetLayer.appendChild(el);

    el.querySelector('[data-drag]').addEventListener('mousedown', (e) => startWidgetDrag(e, BW_ID));
    el.querySelector('[data-close]').addEventListener('click', () => closeWidgetById(BW_ID));

    const Q = (sel) => el.querySelector(sel);
    const urlInput = Q('#bw-url');
    const status = Q('#bw-status');
    const setStatus = (msg, color) => {
      status.textContent = msg;
      status.style.color = color || 'var(--accent)';
    };

    const loadUrl = async (targetUrl) => {
      const u = (targetUrl || urlInput.value || '').trim();
      if (!u) return;
      _bwCurrentUrl = u;
      Q('#bw-placeholder').style.display = 'none';
      Q('#bw-img').style.display = 'none';
      setStatus('Loading ' + u + '...');
      try {
        const fd = new FormData();
        fd.append('url', u);
        const r = await fetch('browser_shot.php?action=goto', { method: 'POST', body: fd });
        const d = await r.json();
        if (d.success) {
          const finalUrl = d.url || u;
          const finalTitle = d.title || finalUrl;
          urlInput.value = finalUrl;
          _bwCurrentUrl = finalUrl;
          Q('#bw-title').textContent = finalTitle;
          Q('#bw-footurl').textContent = finalUrl;
          _bwLastMtime = 0; // force image update on next refreshShot
          _bwHistoryPush(finalUrl, finalTitle);
          await refreshShot();
          setStatus('✓ loaded', 'var(--ok)');
        } else {
          setStatus('✗ ' + (d.error || 'failed'), 'var(--bad)');
          Q('#bw-placeholder').style.display = 'block';
          Q('#bw-placeholder').textContent = 'Failed to load: ' + (d.error || 'unknown');
        }
      } catch (e) {
        setStatus('✗ ' + e.message, 'var(--bad)');
      }
    };

    // Expose loadUrl on the widget element so external code (agent-browser
    // detection, history-chip clicks) can navigate the same widget instance
    // instead of spawning new ones.
    el._bwLoadUrl = loadUrl;

    const refreshShot = async () => {
      try {
        const r = await fetch('browser_shot.php?action=latest&t=' + Date.now());
        const d = await r.json();
        if (d.success && d.img_url) {
          const mtime = d.timestamp || 0;
          if (mtime !== _bwLastMtime) {
            _bwLastMtime = mtime;
            const img = Q('#bw-img');
            img.src = d.img_url;
            img.style.display = 'block';
            Q('#bw-placeholder').style.display = 'none';
            if (d.url) {
              Q('#bw-footurl').textContent = d.url;
              _bwCurrentUrl = d.url;
              urlInput.value = d.url;
              if (d.title) Q('#bw-title').textContent = d.title;
            }
            if (d.age_sec !== undefined) Q('#bw-age').textContent = Math.round(d.age_sec) + 's ago';
          }
        }
      } catch (e) {}
    };

    const takeShot = async () => {
      if (!_bwCurrentUrl) { setStatus('No URL loaded yet'); return; }
      setStatus('📸 capturing...');
      try {
        const fd = new FormData();
        fd.append('url', _bwCurrentUrl);
        const r = await fetch('browser_shot.php?action=take', { method: 'POST', body: fd });
        const d = await r.json();
        if (d.success) { _bwLastMtime = 0; await refreshShot(); setStatus('✓ captured', 'var(--ok)'); }
        else setStatus('✗ ' + (d.error || 'failed'), 'var(--bad)');
      } catch(e) { setStatus('✗ ' + e.message, 'var(--bad)'); }
    };

    const runAgent = async (cmd, after = 'shot') => {
      setStatus('→ ' + cmd);
      try {
        const fd = new FormData();
        fd.append('cmd', cmd);
        const r = await fetch('browser_shot.php?action=run', { method: 'POST', body: fd });
        const d = await r.json();
        if (d.success) {
          setStatus('✓ done', 'var(--ok)');
          if (after === 'shot') { _bwLastMtime = 0; await refreshShot(); }
          if (d.output) termLog('🌐 ' + d.output.substring(0, 120), 'dim');
          return d;
        } else {
          setStatus('✗ ' + (d.error || 'failed'), 'var(--bad)');
        }
      } catch(e) { setStatus('✗ ' + e.message, 'var(--bad)'); }
      return null;
    };

    // URL bar actions
    Q('#bw-go').addEventListener('click', () => loadUrl());
    urlInput.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); loadUrl(); } });
    Q('#bw-refresh').addEventListener('click', takeShot);
    Q('#bw-back').addEventListener('click', () => runAgent('agent-browser back'));
    Q('#bw-fwd').addEventListener('click', () => runAgent('agent-browser forward'));

    // Scroll actions — chain a brief wait + screenshot so the scroll animation finishes before capture
    const scrollCmd = (dir) => `agent-browser scroll ${dir} 600 && sleep 0.4 && agent-browser screenshot /tmp/kali_browser/latest.png`;
    // Top/bottom aren't native scroll directions — use eval
    const scrollTopCmd    = `agent-browser eval "window.scrollTo({top:0,behavior:'instant'})" && sleep 0.4 && agent-browser screenshot /tmp/kali_browser/latest.png`;
    const scrollBottomCmd = `agent-browser eval "window.scrollTo({top:document.body.scrollHeight,behavior:'instant'})" && sleep 0.4 && agent-browser screenshot /tmp/kali_browser/latest.png`;

    Q('#bw-sc-up').addEventListener('click', () => runAgent(scrollCmd('up')));
    Q('#bw-sc-down').addEventListener('click', () => runAgent(scrollCmd('down')));
    Q('#bw-sc-top').addEventListener('click', () => runAgent(scrollTopCmd));
    Q('#bw-sc-bot').addEventListener('click', () => runAgent(scrollBottomCmd));

    // Snapshot → dump accessibility tree to Terminal tab
    Q('#bw-snapshot').addEventListener('click', async () => {
      setStatus('🌳 snapshotting...');
      try {
        const fd = new FormData();
        fd.append('cmd', 'agent-browser snapshot');
        const r = await fetch('browser_shot.php?action=run', { method: 'POST', body: fd });
        const d = await r.json();
        if (d.success) {
          const out = (d.output || '').substring(0, 4000);
          out.split('\n').forEach(line => termLog(line, 'dim'));
          termLog('🌳 Snapshot complete', 'info');
          setStatus('✓ to Terminal', 'var(--ok)');
          switchRightTab('terminal');
        } else setStatus('✗ ' + (d.error || 'failed'), 'var(--bad)');
      } catch(e) { setStatus('✗ ' + e.message, 'var(--bad)'); }
    });

    // Click by @ref or x,y
    Q('#bw-click').addEventListener('click', () => {
      const ref = Q('#bw-clickref').value.trim();
      if (!ref) { setStatus('Enter @ref or x,y'); return; }
      if (/^\d+\s*,\s*\d+$/.test(ref)) {
        const [x, y] = ref.split(',').map(s => s.trim());
        runAgent(`agent-browser eval "document.elementFromPoint(${x},${y}).click()"`);
      } else {
        runAgent(`agent-browser click ${ref}`);
      }
    });

    // CAPTCHA click — xdotool real mouse
    Q('#bw-captcha').addEventListener('click', async () => {
      const ref = Q('#bw-clickref').value.trim();
      if (!/^\d+\s*,\s*\d+$/.test(ref)) { setStatus('Need x,y coords for CAPTCHA'); return; }
      const [x, y] = ref.split(',').map(s => s.trim());
      runAgent(`xdotool mousemove ${x} ${y} click 1`);
    });

    // Type into clicked element: click to focus → keyboard type → press Enter
    Q('#bw-submit').addEventListener('click', () => {
      const ref  = Q('#bw-clickref').value.trim();
      const text = Q('#bw-filltext').value;
      if (!ref) { setStatus('Click on a field in the page first'); return; }
      if (!text) { setStatus('Type something first'); return; }
      const escaped = text.replace(/"/g, '\\"');
      // Use coordinates: click to focus the element, then keyboard type, then Enter.
      // "keyboard type" sends real keystrokes to whatever element has focus — no selector needed.
      if (/^\d+\s*,\s*\d+$/.test(ref)) {
        const [x, y] = ref.split(',').map(s => s.trim());
        runAgent(`agent-browser eval "document.elementFromPoint(${x},${y}).click()" && sleep 0.3 && agent-browser keyboard type "${escaped}" && agent-browser press Enter`);
      } else {
        // @ref path — fill directly (fill accepts @refs) then press Enter
        runAgent(`agent-browser fill ${ref} "${escaped}" && agent-browser press Enter`);
      }
      Q('#bw-filltext').value = '';
    });

    // Enter key in the text box = submit
    Q('#bw-filltext').addEventListener('keydown', (e) => {
      if (e.key === 'Enter') { e.preventDefault(); Q('#bw-submit').click(); }
    });

    // Click on screenshot → fill clickref with x,y and show crosshair
    const img = Q('#bw-img');
    const cross = Q('#bw-cross');
    img.addEventListener('click', (e) => {
      const imgRect = img.getBoundingClientRect();
      const vpRect  = img.parentElement.getBoundingClientRect();
      // Scale factor: map displayed pixels → actual page pixels
      const sx = img.naturalWidth / imgRect.width;
      const sy = img.naturalHeight / imgRect.height;
      // Coordinates in the real page (what agent-browser expects)
      const px = Math.round((e.clientX - imgRect.left) * sx);
      const py = Math.round((e.clientY - imgRect.top) * sy);
      const coords = px + ',' + py;
      Q('#bw-clickref').value = coords;
      // Crosshair
      cross.style.display = 'block';
      cross.style.left = (e.clientX - vpRect.left) + 'px';
      cross.style.top  = (e.clientY - vpRect.top) + 'px';
      setStatus('📍 ' + coords + ' — type below + Enter');
    });

    // Header buttons
    Q('#bw-home-btn').addEventListener('click', () => {
      const h = localStorage.getItem(BW_HOME_KEY) || 'https://www.google.com';
      urlInput.value = h;
      loadUrl(h);
    });
    Q('#bw-home-btn').addEventListener('contextmenu', async (e) => {
      e.preventDefault();
      const v = await swPrompt('Set Home Page', localStorage.getItem(BW_HOME_KEY) || 'https://www.google.com', 'https://...');
      if (v) { localStorage.setItem(BW_HOME_KEY, v); swToast('Home page saved'); }
    });
    Q('#bw-copyurl').addEventListener('click', async () => {
      const url = _bwCurrentUrl || urlInput.value;
      if (!url) return;
      try { await navigator.clipboard.writeText(url); swToast('URL copied'); }
      catch(e) { swErr('Copy failed', e.message); }
    });
    Q('#bw-opentab').addEventListener('click', () => {
      const url = _bwCurrentUrl || urlInput.value;
      if (url) window.open(url, '_blank');
    });
    Q('#bw-minimize').addEventListener('click', () => {
      el.classList.toggle('bw-min');
    });

    // Take Over (VNC)
    Q('#bw-takeover').addEventListener('click', async () => {
      const ok = await swConfirm('Take Over browser?', 'Starts VNC + noVNC. You\'ll control the live browser with real mouse/keyboard.', 'Take Over');
      if (!ok) return;
      setStatus('🕹️ starting VNC...');
      try {
        let r = await fetch('browser_vnc.php?action=start', { method: 'POST' });
        let d = await r.json();
        if (!d.success) {
          // Try install
          await fetch('browser_vnc.php?action=install', { method: 'POST' });
          r = await fetch('browser_vnc.php?action=start', { method: 'POST' });
          d = await r.json();
        }
        if (d.success && d.novnc_url) {
          Q('#bw-img').style.display = 'none';
          Q('#bw-placeholder').style.display = 'none';
          const vnc = Q('#bw-vnc');
          vnc.src = d.novnc_url;
          vnc.style.display = 'block';
          Q('#bw-takeover-status').style.display = 'inline';
          stopPoll();
          setStatus('🕹️ you have control', '#ff7a87');
          // Add release button
          if (!Q('#bw-release')) {
            const rel = document.createElement('button');
            rel.id = 'bw-release';
            rel.className = 'bw-btn';
            rel.textContent = '✅ Release';
            rel.style.background = 'rgba(61,216,142,.12)';
            rel.style.color = 'var(--ok)';
            rel.style.borderColor = 'rgba(61,216,142,.3)';
            rel.onclick = async () => {
              await fetch('browser_vnc.php?action=stop', { method: 'POST' });
              Q('#bw-vnc').style.display = 'none';
              Q('#bw-vnc').src = '';
              Q('#bw-img').style.display = 'block';
              Q('#bw-takeover-status').style.display = 'none';
              rel.remove();
              startPoll();
              setStatus('✓ released', 'var(--ok)');
            };
            Q('.bw-urlbar').appendChild(rel);
          }
        } else setStatus('✗ ' + (d.error || 'VNC failed'), 'var(--bad)');
      } catch(e) { setStatus('✗ ' + e.message, 'var(--bad)'); }
    });

    // Auto-refresh polling
    const startPoll = () => {
      stopPoll();
      if (!Q('#bw-autorefresh').checked) return;
      _bwPollTimer = setInterval(() => { refreshShot(); }, 3000);
    };
    const stopPoll = () => {
      if (_bwPollTimer) { clearInterval(_bwPollTimer); _bwPollTimer = null; }
    };
    Q('#bw-autorefresh').addEventListener('change', startPoll);
    startPoll();

    // Initial load
    setStatus('Ready');
    refreshShot();
    _bwRenderHistory();  // restore history strip across widget close/reopen
    termLog('🌐 Browser View opened', 'info');
    refreshSysStatus();
  }

  // Single-instance navigation helper. Used by:
  //   - agent-browser CMD detection (Kali navigates → widget loads automatically)
  //   - history-chip clicks (re-render any past URL into the same widget)
  // Always reuses the existing widget if open. Opens it once if not.
  window.bwNavigateTo = async function(url, title) {
    if (!url) return;
    if (!/^https?:\/\//i.test(url)) url = 'https://' + url;
    let el = document.getElementById('widget_' + BW_ID);
    if (!el) {
      openBrowserWidget();
      el = document.getElementById('widget_' + BW_ID);
    }
    // Bring to front
    if (el) el.style.zIndex = String((parseInt(el.style.zIndex) || 100) + 1);
    // Wait one tick for the widget to mount its DOM
    await new Promise(r => setTimeout(r, 30));
    el = document.getElementById('widget_' + BW_ID);
    if (el && typeof el._bwLoadUrl === 'function') {
      el._bwLoadUrl(url);
    }
  };

  // Clean up polling on close
  const _origClose = closeWidgetById;
  window.closeWidgetById = async function(wid) {
    if (wid === BW_ID) {
      if (_bwPollTimer) { clearInterval(_bwPollTimer); _bwPollTimer = null; }
    }
    return _origClose(wid);
  };

  // ============================================================
  // WIDGET CANVAS — render live widgets from widget_canvas.php
  // ============================================================
  const widgetLayer = document.getElementById('widgetCanvasLayer');
  const widgetSeenIds = new Set();
  // Client-side widgets (builtin_browser etc) — tracked locally, not on server
  const clientWidgets = new Map(); // id -> {title, type, emoji, onStop}
  const _widgetTimers = {};
  const _widgetTimerState = {};
  const _liveOutputTimers = {};

  async function pollWidgets() {
    try {
      const r = await fetch('widget_canvas.php', {
        method: 'POST', headers: {'Content-Type':'application/json'},
        body: JSON.stringify({ action: 'list' }),
      });
      if (!r.ok) return;
      const d = await r.json();
      if (!d.success) return;
      const currentIds = new Set();
      for (const w of (d.widgets || [])) {
        currentIds.add(w.id);
        if (widgetSeenIds.has(w.id)) {
          if (w.type === 'live_output') refreshLiveOutput(w);
          continue;
        }
        widgetSeenIds.add(w.id);
        openWidget(w);
        termLog(`🪟 Widget opened: ${w.title || w.id} [${w.type}]`, 'info');
      }
      // Remove server widgets that server no longer reports — but NOT client-side widgets
      for (const id of [...widgetSeenIds]) {
        if (clientWidgets.has(id)) continue;  // skip builtin/client widgets
        if (!currentIds.has(id)) {
          widgetSeenIds.delete(id);
          const el = document.getElementById('widget_' + id);
          if (el) el.remove();
          if (_widgetTimers[id]) { clearInterval(_widgetTimers[id]); delete _widgetTimers[id]; }
          if (_liveOutputTimers[id]) { clearInterval(_liveOutputTimers[id]); delete _liveOutputTimers[id]; }
        }
      }
    } catch(e) {}
  }

  function openWidget(w) {
    const icons = { timer:'⏱️', html:'🖼️', code:'💻', live_output:'📡', chart:'📊', browser:'🌐' };
    const icon = icons[w.type] || '🪟';

    const el = document.createElement('div');
    el.className = 'kali-widget';
    el.id = 'widget_' + w.id;
    // Hide offscreen for size measurement — prevents flash at (0,0) before centering
    el.style.visibility = 'hidden';
    el.style.left = '-9999px';
    el.style.top  = '0px';

    el.innerHTML = `
      <div class="kali-widget-header" data-drag="${escapeHtml(w.id)}">
        <span class="kali-widget-icon">${icon}</span>
        <span class="kali-widget-title">${escapeHtml(w.title || 'Widget')}</span>
        <button class="kali-widget-close" data-close="${escapeHtml(w.id)}" title="Close">✕</button>
      </div>
      <div class="kali-widget-body" id="wbody_${escapeHtml(w.id)}">
        ${renderWidgetBody(w)}
      </div>`;

    widgetLayer.appendChild(el);

    // Center in viewport using actual rendered size. Cascade each new widget by 30px
    // so stacks don't fully overlap. Honor explicit w.position if server provided one.
    if (w.position && typeof w.position.x === 'number' && typeof w.position.y === 'number') {
      el.style.left = w.position.x + 'px';
      el.style.top  = w.position.y + 'px';
    } else {
      const ww = el.offsetWidth  || 460;
      const wh = el.offsetHeight || 320;
      const cascade = (widgetLayer.children.length - 1) * 30;
      let x = Math.round((window.innerWidth  - ww) / 2) + cascade;
      let y = Math.round((window.innerHeight - wh) / 2) + cascade;
      // Clamp inside viewport with an 20px safety margin
      x = Math.max(20, Math.min(x, window.innerWidth  - ww - 20));
      y = Math.max(20, Math.min(y, window.innerHeight - wh - 20));
      el.style.left = x + 'px';
      el.style.top  = y + 'px';
    }
    el.style.visibility = '';

    el.querySelector('[data-drag]').addEventListener('mousedown', (e) => startWidgetDrag(e, w.id));
    el.querySelector('[data-close]').addEventListener('click', (e) => { e.stopPropagation(); closeWidgetById(w.id); });

    if (w.type === 'timer') startTimerTick(w);
    if (w.type === 'live_output' && w.data?.task_id) startLiveOutputPoll(w);
    refreshSysStatus();
  }

  function renderWidgetBody(w) {
    const d = w.data || {};
    switch (w.type) {
      case 'timer': {
        const secs = d.seconds || 300;
        const label = d.label || '';
        return `<div class="widget-timer">
          <div class="widget-timer-display" id="wtimer_${escapeHtml(w.id)}">${secsToHMS(secs)}</div>
          <div class="widget-timer-label">${escapeHtml(label)}</div>
          <div class="widget-timer-controls">
            <button class="widget-timer-btn" data-timer-toggle="${escapeHtml(w.id)}">⏸ Pause</button>
            <button class="widget-timer-btn" data-timer-reset="${escapeHtml(w.id)}">↺ Reset</button>
          </div>
        </div>`;
      }
      case 'html': {
        const raw = d.html || '<p style="padding:20px;color:#888;">No content</p>';
        const esc = raw.replace(/"/g, '&quot;');
        return `<iframe class="widget-html-frame" srcdoc="${esc}" sandbox="allow-scripts allow-same-origin" style="width:600px;height:500px;"></iframe>`;
      }
      case 'code': {
        const code = escapeHtml(d.code || '');
        const lang = d.lang || 'plaintext';
        const runBtn = d.runnable ? `<button class="widget-code-run" data-code-run="${escapeHtml(w.id)}">▶ Run</button>` : '';
        return `<div class="widget-code-body">
          ${runBtn}
          <pre><code class="language-${escapeHtml(lang)}">${code}</code></pre>
          <div class="widget-code-output" id="wout_${escapeHtml(w.id)}" style="display:none"></div>
        </div>`;
      }
      case 'live_output': {
        const cmd = escapeHtml(d.command || d.task_id || 'Running...');
        return `<div class="widget-live-output" id="wlive_${escapeHtml(w.id)}"><span style="color:var(--info);">$ ${cmd}</span>\n<span class="widget-live-cursor"></span></div>`;
      }
      case 'chart': {
        return `<div style="padding:16px;"><div style="color:var(--fg-2);font-size:12px;">Chart widget (data-driven)</div></div>`;
      }
      default:
        return `<div style="padding:20px;color:var(--fg-2);font-size:12px;">Unknown widget type: ${escapeHtml(w.type)}</div>`;
    }
  }

  function secsToHMS(s) {
    s = Math.max(0, Math.floor(s));
    const h = Math.floor(s / 3600), m = Math.floor((s % 3600)/60), sec = s % 60;
    if (h) return `${h}:${String(m).padStart(2,'0')}:${String(sec).padStart(2,'0')}`;
    return `${m}:${String(sec).padStart(2,'0')}`;
  }

  async function closeWidgetById(wid) {
    const el = document.getElementById('widget_' + wid);
    if (el) el.remove();
    widgetSeenIds.delete(wid);
    if (_widgetTimers[wid]) { clearInterval(_widgetTimers[wid]); delete _widgetTimers[wid]; }
    if (_liveOutputTimers[wid]) { clearInterval(_liveOutputTimers[wid]); delete _liveOutputTimers[wid]; }
    const isClient = clientWidgets.has(wid);
    if (isClient) {
      clientWidgets.delete(wid);
    } else {
      try {
        await fetch('widget_canvas.php', {
          method: 'POST', headers: {'Content-Type':'application/json'},
          body: JSON.stringify({ action:'close', id: wid }),
        });
      } catch(e) {}
    }
    termLog('🪟 Widget closed: ' + wid, 'dim');
    refreshSysStatus();
  }

  function startWidgetDrag(e, wid) {
    if (e.target.closest('[data-close]')) return;
    const el = document.getElementById('widget_' + wid);
    if (!el) return;
    const startX = e.clientX - el.offsetLeft;
    const startY = e.clientY - el.offsetTop;
    function onMove(ev) {
      el.style.left = Math.max(0, ev.clientX - startX) + 'px';
      el.style.top  = Math.max(0, ev.clientY - startY) + 'px';
    }
    function onUp() {
      document.removeEventListener('mousemove', onMove);
      document.removeEventListener('mouseup', onUp);
    }
    document.addEventListener('mousemove', onMove);
    document.addEventListener('mouseup', onUp);
  }

  function startTimerTick(w) {
    const wid = w.id;
    const d = w.data || {};
    _widgetTimerState[wid] = {
      remaining: d.seconds || 300,
      total: d.seconds || 300,
      running: true,
      mode: d.mode || 'countdown',
    };
    _widgetTimers[wid] = setInterval(() => tickTimer(wid), 1000);
  }
  function tickTimer(wid) {
    const st = _widgetTimerState[wid];
    if (!st || !st.running) return;
    const display = document.getElementById('wtimer_' + wid);
    if (!display) { clearInterval(_widgetTimers[wid]); return; }
    if (st.mode === 'countdown') {
      st.remaining = Math.max(0, st.remaining - 1);
      display.textContent = secsToHMS(st.remaining);
      if (st.remaining === 0) {
        display.classList.add('done');
        display.textContent = '✓ Done';
        st.running = false;
        clearInterval(_widgetTimers[wid]);
        termLog('⏱️ Timer finished: ' + wid, 'info');
      }
    } else {
      st.remaining++;
      display.textContent = secsToHMS(st.remaining);
    }
  }

  // Timer controls (delegated)
  document.addEventListener('click', (e) => {
    const tt = e.target.closest('[data-timer-toggle]');
    if (tt) {
      const wid = tt.dataset.timerToggle;
      const st = _widgetTimerState[wid];
      if (st) {
        st.running = !st.running;
        tt.textContent = st.running ? '⏸ Pause' : '▶ Resume';
      }
    }
    const tr = e.target.closest('[data-timer-reset]');
    if (tr) {
      const wid = tr.dataset.timerReset;
      const st = _widgetTimerState[wid];
      if (st) {
        st.remaining = st.total;
        st.running = true;
        const display = document.getElementById('wtimer_' + wid);
        if (display) { display.textContent = secsToHMS(st.remaining); display.classList.remove('done'); }
        const btn = document.querySelector(`[data-timer-toggle="${wid}"]`);
        if (btn) btn.textContent = '⏸ Pause';
      }
    }
  });

  async function refreshLiveOutput(w) {
    const body = document.getElementById('wlive_' + w.id);
    if (!body || !w.data?.task_id) return;
    try {
      const r = await fetch('widget_canvas.php', {
        method: 'POST', headers: {'Content-Type':'application/json'},
        body: JSON.stringify({ action: 'tail', id: w.id }),
      });
      const d = await r.json();
      if (d.success && d.output) {
        const wasAtBottom = body.scrollTop + body.clientHeight >= body.scrollHeight - 10;
        body.innerHTML = `<span style="color:var(--info);">$ ${escapeHtml(w.data.command || w.data.task_id)}</span>\n${escapeHtml(d.output)}<span class="widget-live-cursor"></span>`;
        if (wasAtBottom) body.scrollTop = body.scrollHeight;
      }
    } catch(e) {}
  }
  function startLiveOutputPoll(w) {
    if (_liveOutputTimers[w.id]) return;
    // 2s — matches chat2. 1.5s was noticeably chatty with tail() round-trips.
    _liveOutputTimers[w.id] = setInterval(() => refreshLiveOutput(w), 2000);
  }

  // Start polling every 15s — matches chat2's cadence. Widgets don't change
  // faster than humans can click, and the more aggressive 3s poll was a
  // measurable source of typing latency on long sessions.
  pollWidgets();
  setInterval(pollWidgets, 15000);

  // ============================================================
  // LIVE SYSTEM STATUS (bottom of right panel)
  // Shows: running widgets · running @-tools · task models in use
  // ============================================================
  const TOOL_META = {
    osint:    { emj: '🔍', name: 'OSINT' },
    trading:  { emj: '📈', name: 'Trading' },
    shopping: { emj: '🛒', name: 'Shopping' },
    news:     { emj: '📰', name: 'News' },
    pentest:  { emj: '🔓', name: 'Pentest' },
    social:   { emj: '💬', name: 'Social' },
    swarm:    { emj: '🐟', name: 'Swarm' },
  };
  const TASK_STYLES = {
    vision:   { emj: '👁️', label: 'Vision' },
    coding:   { emj: '💻', label: 'Coding' },
    imagegen: { emj: '🎨', label: 'ComfyUI' },
    whisper:  { emj: '🎤', label: 'Whisper' },
    voice:    { emj: '🔊', label: 'TTS' },
    // @-tool completion badges — keep visible for 8s after the tool finishes
    // so Master sees a footprint of what was used (rich UX)
    osint:    { emj: '🔍', label: 'OSINT' },
    news:     { emj: '📰', label: 'News' },
    trading:  { emj: '📈', label: 'Trading' },
    shopping: { emj: '🛒', label: 'Shopping' },
    pentest:  { emj: '🔓', label: 'Pentest' },
    social:   { emj: '💬', label: 'Social' },
    swarm:    { emj: '🐟', label: 'Swarm' },
  };

  // Keep a small transient log of active task models (set by showTaskIndicator)
  const _activeTasks = {}; // type -> {detail, until}
  window.showTaskIndicator = function(type, detail) {
    _activeTasks[type] = { detail: detail || '', until: Date.now() + 8000 };
    refreshSysStatus();
  };

  // Locally tracked @-tools that we just kicked off (before the server status JSON exists)
  // Keyed by tool name. Values: {target, startedAt, promise}
  const _atToolsRunning = new Map();

  // Recently-completed @-tools — kept for 5 min so Master can see "Yes, she ran @News"
  // confirmation in the Tasks panel even after the run finished.
  // Keyed by tool name (latest completion wins). Values: {target, finishedAt, status, durationMs}
  const _atToolsRecent = new Map();
  function _purgeOldAtToolsRecent() {
    const cutoff = Date.now() - 5 * 60 * 1000; // 5 minutes
    for (const [tool, rec] of _atToolsRecent.entries()) {
      if (rec.finishedAt < cutoff) _atToolsRecent.delete(tool);
    }
  }

  // Swarm predictions we've already surfaced a "complete" popup for.
  // Persisted in localStorage so a page reload doesn't re-trigger the popup
  // for the same completed swarm that's still sitting in the status file.
  const _seenSwarmPredictionIds = new Set(
    JSON.parse(localStorage.getItem('kali_seen_swarm_ids') || '[]')
  );
  function _persistSeenSwarmIds() {
    // Keep only the last 20 IDs to avoid unbounded growth
    const arr = [..._seenSwarmPredictionIds].slice(-20);
    localStorage.setItem('kali_seen_swarm_ids', JSON.stringify(arr));
  }

  /**
   * Show a SweetAlert popup when a swarm completes. Two buttons:
   *   Dismiss → close, do nothing
   *   Get Kali's Analysis → types a prompt into the chat for Kali to
   *   read the results and give her take.
   * Called once per unique prediction_id from refreshSysStatus().
   */
  function showSwarmCompletePopup(s) {
    if (!window.Swal) { termLog('🐟 Swarm complete: ' + (s.final_direction || ''), 'info'); return; }
    const prob = Math.round((s.final_probability || 0.5) * 100);
    const dir  = (s.final_direction || 'uncertain').toLowerCase();
    const dur  = s.duration ? Math.round(s.duration) + 's' : '—';
    const mins = s.duration ? (s.duration / 60).toFixed(1) + 'm' : '';
    const domain = s.domain || 'auto';
    const ok   = s.completed_agents || 0;
    const fail = s.failed_agents || 0;

    // Color direction for a little emotional weight — matches how trading/prediction
    // interfaces usually signal outcomes.
    const dirClass = (dir === 'bullish' || dir === 'likely' || dir === 'yes')
      ? 'color:#3dd88e' :
      (dir === 'bearish' || dir === 'unlikely' || dir === 'no')
      ? 'color:#ef7a7a' : 'color:#f5b544';

    const questionEsc = escapeHtml(s.question || '');

    Swal.fire({
      title: '🐟 Swarm Complete',
      html: `
        <div style="text-align:left; font-size:13.5px; line-height:1.55;">
          <div style="padding:8px 10px; background:rgba(122,162,255,.06); border-radius:6px; margin-bottom:10px; font-style:italic; color:#cdd9f0;">
            "${questionEsc}"
          </div>
          <div style="display:grid; grid-template-columns:auto 1fr; gap:4px 14px; font-family:'JetBrains Mono', monospace; font-size:12.5px;">
            <div style="color:#8aa2c7;">Prediction</div>
            <div><b style="${dirClass}">${prob}% ${dir}</b></div>
            <div style="color:#8aa2c7;">Domain</div>
            <div>${escapeHtml(domain)}</div>
            <div style="color:#8aa2c7;">Agents</div>
            <div>${ok} done${fail ? ` · <span style="color:#ef7a7a">${fail} failed</span>` : ''}</div>
            <div style="color:#8aa2c7;">Duration</div>
            <div>${dur}${mins && s.duration >= 60 ? ` (${mins})` : ''}</div>
          </div>
        </div>
      `,
      showCancelButton: true,
      cancelButtonText: 'Dismiss',
      confirmButtonText: '📊 Get Kali\'s Analysis',
      background: '#0a0f1a',
      color: '#e6edf7',
      confirmButtonColor: '#3dd88e',
      cancelButtonColor: '#334155',
      width: 480,
    }).then(r => {
      if (!r.isConfirmed) return;
      const prompt =
        `The swarm just finished predicting: "${s.question}". ` +
        `Final result: ${prob}% ${dir} (${ok} agents done${fail ? ', ' + fail + ' failed' : ''}, domain: ${domain}, took ${dur}). ` +
        `Read the Swarm widget for the per-agent breakdown if you need detail, then give me your analysis and take on what this means.`;
      sendMessage(prompt);
    });
  }

  function markAtToolRunning(tool, target) {
    _atToolsRunning.set(tool, { target, startedAt: Date.now() });
    refreshSysStatus();
  }
  function markAtToolDone(tool) {
    const rec = _atToolsRunning.get(tool);
    _atToolsRunning.delete(tool);
    // Leave a "just used" badge in the System Status strip for 8 seconds
    // so Master sees which @-tool just ran, even if it completed quickly.
    // Same mechanism as Coding/Vision/Whisper indicators — visual footprint.
    if (typeof showTaskIndicator === 'function') {
      const detail = rec && rec.target ? String(rec.target).substring(0, 40) : '';
      showTaskIndicator(tool, detail);
    }
    refreshSysStatus();
  }

  async function refreshSysStatus() {
    const rows = $('sysRows');
    const summary = $('sysStatusSummary');
    const now = Date.now();

    // 1) Running widgets: server widgets + client widgets
    let widgets = [];
    try {
      const r = await fetch('widget_canvas.php', {
        method: 'POST', headers: {'Content-Type':'application/json'},
        body: JSON.stringify({ action: 'list' }),
      });
      const d = await r.json();
      if (d.success) widgets = d.widgets || [];
    } catch(e) {}

    // Append client widgets (builtin_browser etc)
    for (const [id, cw] of clientWidgets.entries()) {
      widgets.push({ id, title: cw.title, type: cw.type, _client: true });
    }

    // 2) Running @-tools (merge local tracking + server status JSONs)
    const tools = [];
    const seenTools = new Set();
    const toolPromises = Object.entries(TOOL_META).map(async ([tool, meta]) => {
      try {
        const r = await fetch(`api/at_tool_status.php?tool=${tool}&action=status&t=${now}`);
        const d = await r.json();
        if (d.ok && d.status && d.status.running) {
          const ts = d.status.timestamp ? new Date(d.status.timestamp).getTime() : 0;
          if (now - ts < 60000) {
            const done = (d.status.agents || []).filter(a => a.status === 'done').length;
            const total = d.status.total_agents || (d.status.agents || []).length;
            tools.push({ ...meta, tool, done, total });
            seenTools.add(tool);
          }
        }
      } catch(e) {}
    });
    // Also poll Swarm separately (different status file)
    toolPromises.push((async () => {
      try {
        const r = await fetch('api/swarm_status.php?action=status&t=' + now);
        const d = await r.json();
        if (!d.ok || !d.status) return;
        const s = d.status;

        // Still running? Surface progress in the sys-status strip
        if (s.running) {
          const done = (s.agents || []).filter(a => (a.status || '').toLowerCase() === 'done').length;
          const total = s.total_agents || (s.agents || []).length || 0;
          tools.push({ ...TOOL_META.swarm, tool: 'swarm', done, total });
          seenTools.add('swarm');
          return;
        }

        // Completed? Show a SweetAlert popup ONCE per prediction_id.
        // This replaces the fragile in-send auto-post — reliable because
        // sys-status polls independently every 8s and doesn't race with
        // chat streaming or follow-up replies.
        if (s.completed && s.prediction_id && !_seenSwarmPredictionIds.has(s.prediction_id)) {
          _seenSwarmPredictionIds.add(s.prediction_id);
          _persistSeenSwarmIds();
          showSwarmCompletePopup(s);
          // Leave a "just used" badge in System Status for 8 seconds
          if (typeof showTaskIndicator === 'function') {
            const dir = s.final_direction || '';
            const prob = Math.round((s.final_probability || 0.5) * 100);
            showTaskIndicator('swarm', `${prob}% ${dir}`);
          }
        }
      } catch(e) {}
    })());
    await Promise.all(toolPromises);
    // Add any locally-known running @-tools that didn't surface in server status yet
    for (const [tool, rec] of _atToolsRunning.entries()) {
      if (seenTools.has(tool)) continue;
      const meta = TOOL_META[tool] || { emj: '🔧', name: tool.toUpperCase() };
      tools.push({ ...meta, tool, done: 0, total: 0, target: rec.target });
    }

    // 3) Active task models (from transient _activeTasks map)
    const taskModels = [];
    for (const [type, rec] of Object.entries(_activeTasks)) {
      if (rec.until > now) {
        const s = TASK_STYLES[type] || { emj: '🔧', label: type };
        taskModels.push({ ...s, detail: rec.detail });
      } else {
        delete _activeTasks[type];
      }
    }

    // Render
    let html = '';
    const parts = [];
    if (widgets.length) parts.push(`${widgets.length} widget${widgets.length>1?'s':''}`);
    if (tools.length)   parts.push(`${tools.length} tool${tools.length>1?'s':''}`);
    if (taskModels.length) parts.push(`${taskModels.length} model${taskModels.length>1?'s':''}`);
    summary.textContent = parts.length ? parts.join(' · ') : 'Idle';

    const TYPE_IC = { timer:'⏱️', html:'🖼️', code:'💻', live_output:'📡', chart:'📊', browser:'🌐' };

    for (const w of widgets) {
      const emj = (w._client && clientWidgets.get(w.id)?.emoji) || TYPE_IC[w.type] || '🪟';
      html += `
        <div class="sys-live widget running" data-wid="${escapeHtml(w.id)}">
          <span class="pulse"></span>
          <span class="emj">${emj}</span>
          <span class="nm">${escapeHtml(w.title || 'Widget')}</span>
          <span class="meta">${escapeHtml(w.type || '')}</span>
          <button class="sys-stop" data-stop-widget="${escapeHtml(w.id)}" title="Stop widget">✕</button>
        </div>`;
    }
    for (const t of tools) {
      const prog = t.total ? `${t.done}/${t.total}` : '';
      html += `
        <div class="sys-live tool running" data-tool="${escapeHtml(t.tool)}">
          <span class="pulse"></span>
          <span class="emj">${t.emj}</span>
          <span class="nm">@${escapeHtml(t.name)}</span>
          <span class="meta">${escapeHtml(prog)}</span>
          <button class="sys-stop" data-stop-tool="${escapeHtml(t.tool)}" title="Force stop @${escapeHtml(t.name)}">✕</button>
        </div>`;
    }
    for (const m of taskModels) {
      html += `
        <div class="sys-live task running">
          <span class="pulse"></span>
          <span class="emj">${m.emj}</span>
          <span class="nm">${escapeHtml(m.label)}</span>
          <span class="meta">${escapeHtml(m.detail || '')}</span>
        </div>`;
    }

    if (!html) html = '<div class="sys-row-empty">All quiet. Nothing running.</div>';
    rows.innerHTML = html;

    // Wire stop buttons
    rows.querySelectorAll('[data-stop-widget]').forEach(btn => {
      btn.addEventListener('click', async (e) => {
        e.stopPropagation();
        const wid = btn.dataset.stopWidget;
        await closeWidgetById(wid);
      });
    });
    rows.querySelectorAll('[data-stop-tool]').forEach(btn => {
      btn.addEventListener('click', async (e) => {
        e.stopPropagation();
        const tool = btn.dataset.stopTool;
        if (!await swConfirm('Stop @' + tool.toUpperCase() + '?', 'Forcibly terminate the running tool.', 'Stop')) return;
        try {
          if (tool === 'swarm') {
            await fetch(`api/swarm_status.php?action=stop&t=${Date.now()}`).catch(() => {});
          } else {
            const r = await fetch(`api/at_tool_status.php?tool=${tool}&action=stop&t=${Date.now()}`);
            await r.json();
          }
          _atToolsRunning.delete(tool);
          termLog(`🛑 Stopped @${tool}`, 'warn');
          swToast('@' + tool + ' stopped');
          refreshSysStatus();
        } catch(err) { swErr('Stop failed', err.message); }
      });
    });

    // Wire row click → open the matching widget/panel
    rows.querySelectorAll('.sys-live[data-wid]').forEach(row => {
      row.addEventListener('click', (e) => {
        if (e.target.closest('[data-stop-widget]')) return;
        const wid = row.dataset.wid;
        // Built-in widgets focus/re-open; server widgets scroll into view
        if (wid === BW_ID) { openBrowserWidget(); return; }
        const el = document.getElementById('widget_' + wid);
        if (el) {
          el.style.zIndex = String((parseInt(el.style.zIndex) || 100) + 1);
          el.scrollIntoView({ block: 'center', behavior: 'smooth' });
          el.animate([{ boxShadow: '0 0 0 0 rgba(0,212,255,.5)' }, { boxShadow: '0 0 0 14px rgba(0,212,255,0)' }], { duration: 700 });
        }
      });
    });
    rows.querySelectorAll('.sys-live[data-tool]').forEach(row => {
      row.addEventListener('click', (e) => {
        if (e.target.closest('[data-stop-tool]')) return;
        const tool = row.dataset.tool;
        if (tool === 'swarm') openSwarmPanel();
        else openAtToolPanel(tool);
      });
    });
  }

  // ============================================================
  // SWARM PANEL — floating widget that embeds swarm_widget.html
  // ============================================================
  const SWARM_PANEL_ID = 'builtin_swarm';
  function openSwarmPanel() {
    let el = document.getElementById('widget_' + SWARM_PANEL_ID);
    if (el) {
      el.style.zIndex = String((parseInt(el.style.zIndex) || 100) + 1);
      el.scrollIntoView({ block: 'center' });
      return;
    }
    clientWidgets.set(SWARM_PANEL_ID, { title: 'Swarm Progress', type: 'swarm', emoji: '🐟', onStop: () => closeWidgetById(SWARM_PANEL_ID) });
    widgetSeenIds.add(SWARM_PANEL_ID);
    el = document.createElement('div');
    el.className = 'kali-widget';
    el.id = 'widget_' + SWARM_PANEL_ID;
    el.style.width = '560px';
    el.style.left = Math.max(40, window.innerWidth - 620) + 'px';
    el.style.top = '110px';
    el.innerHTML = `
      <div class="kali-widget-header" data-drag="${SWARM_PANEL_ID}">
        <span class="kali-widget-icon">🐟</span>
        <span class="kali-widget-title">Swarm Progress</span>
        <button class="kali-widget-close" data-close="${SWARM_PANEL_ID}" title="Close">✕</button>
      </div>
      <div class="kali-widget-body" style="padding:0; min-width:520px;">
        <iframe src="swarm_view.php" style="width:100%;height:520px;border:none;background:#0d1117;"></iframe>
      </div>`;
    widgetLayer.appendChild(el);
    el.querySelector('[data-drag]').addEventListener('mousedown', (e) => startWidgetDrag(e, SWARM_PANEL_ID));
    el.querySelector('[data-close]').addEventListener('click', () => closeWidgetById(SWARM_PANEL_ID));
    termLog('🐟 Swarm Progress opened', 'info');
    refreshSysStatus();
  }

  // ============================================================
  // AT-TOOL PANEL — compact progress for @OSINT, @News, etc.
  // ============================================================
  function openAtToolPanel(tool) {
    const meta = TOOL_META[tool] || { emj: '🔧', name: tool.toUpperCase() };
    const widgetId = 'attool_' + tool;
    let el = document.getElementById('widget_' + widgetId);
    if (el) {
      el.style.zIndex = String((parseInt(el.style.zIndex) || 100) + 1);
      el.scrollIntoView({ block: 'center' });
      return;
    }
    clientWidgets.set(widgetId, { title: `@${meta.name}`, type: tool, emoji: meta.emj, onStop: () => closeWidgetById(widgetId) });
    widgetSeenIds.add(widgetId);
    el = document.createElement('div');
    el.className = 'kali-widget';
    el.id = 'widget_' + widgetId;
    el.style.width = '440px';
    el.style.left = Math.max(40, window.innerWidth - 500) + 'px';
    el.style.top = '140px';
    el.innerHTML = `
      <div class="kali-widget-header" data-drag="${widgetId}">
        <span class="kali-widget-icon">${meta.emj}</span>
        <span class="kali-widget-title">@${escapeHtml(meta.name)} Progress</span>
        <button class="kali-widget-close" data-close="${widgetId}" title="Close">✕</button>
      </div>
      <div class="kali-widget-body attool-body" id="attool-body-${tool}">
        <div class="attool-loading">Loading status…</div>
      </div>`;
    widgetLayer.appendChild(el);
    el.querySelector('[data-drag]').addEventListener('mousedown', (e) => startWidgetDrag(e, widgetId));
    el.querySelector('[data-close]').addEventListener('click', () => closeWidgetById(widgetId));

    const render = async () => {
      const body = el.querySelector('.attool-body');
      if (!body) return;
      try {
        const r = await fetch(`api/at_tool_status.php?tool=${tool}&action=status&t=${Date.now()}`);
        const d = await r.json();
        if (!d.ok || !d.status) {
          body.innerHTML = '<div class="attool-loading">No status available.</div>';
          return;
        }
        const s = d.status;
        const agents = s.agents || [];
        const target = s.target || s.topic || s.symbol || s.product || s.query || '';
        const stateTxt = s.running ? 'Running' : (s.completed ? 'Completed' : 'Idle');
        const stateClass = s.running ? 'running' : (s.completed ? 'done' : '');
        body.innerHTML = `
          <div class="attool-head">
            <div class="attool-target">${escapeHtml(target)}</div>
            <div class="attool-state ${stateClass}">${stateTxt}${s.duration ? ' · ' + Math.round(s.duration) + 's' : ''}</div>
          </div>
          <div class="attool-agents">
            ${agents.map(a => `
              <div class="attool-agent ${a.status || ''}">
                <span class="attool-agent-emj">${escapeHtml(a.emoji || '🔎')}</span>
                <div class="attool-agent-meta">
                  <div class="attool-agent-name">${escapeHtml(a.name || a.id || '—')}</div>
                  <div class="attool-agent-sub">${escapeHtml(a.protocol || a.desc || '')} ${a.results !== undefined ? ' · ' + a.results + ' results' : ''}</div>
                </div>
                <span class="attool-agent-status ${a.status || ''}">${escapeHtml(a.status || 'idle')}</span>
              </div>`).join('') || '<div class="attool-loading">No agent data yet.</div>'}
          </div>`;
      } catch(e) {
        body.innerHTML = `<div class="attool-loading" style="color:var(--bad)">Error: ${escapeHtml(e.message)}</div>`;
      }
    };
    render();
    const poller = setInterval(() => {
      if (!document.getElementById('widget_' + widgetId)) { clearInterval(poller); return; }
      render();
    }, 2000);

    termLog(`${meta.emj} @${meta.name} Progress opened`, 'info');
    refreshSysStatus();
  }
  refreshSysStatus();
  // 8s matches a relaxed polling cadence — fast enough to feel live,
  // slow enough not to compete with typing on the main thread.
  setInterval(refreshSysStatus, 8000);

  // ============================================================
  // KALI'S MIND — sidebar panel with live lessons/fixes/thoughts
  // Polls api/ai_system_status.php every 30s. Real data only.
  // "This session" counts are filtered server-side using the page-load
  // timestamp so they reflect the current chat window's lifetime.
  // ============================================================
  const MIND_SESSION_START = new Date().toISOString();
  const MIND_META = {
    learned: {
      emoji: '📘', label: 'lessons learned', noun: 'lesson',
      href: 'kali_mind.php#lessons',
      tipNum: 'Total lessons Kali has extracted from her task history — patterns, tool syntax, and workflows she now remembers.',
      tipSession: 'Lessons Kali has learned since you opened this chat window.',
      tipSpark: 'New lessons per day over the last 14 days. Rightmost bar is today.',
      tipTrend: 'Today\'s learning rate vs the 7-day daily average.',
    },
    corrected: {
      emoji: '🔧', label: 'self-corrections', noun: 'fix',
      href: 'kali_mind.php#errorfixes',
      tipNum: 'Total error→fix pairs Kali has recorded. Each one is a mistake she knows not to repeat.',
      tipSession: 'Errors Kali has caught and logged since you opened this chat window.',
      tipSpark: 'New self-corrections per day over the last 14 days. Rightmost bar is today.',
      tipTrend: 'Today\'s correction rate vs the 7-day daily average.',
    },
    thinking: {
      emoji: '💭', label: 'thoughts', noun: 'thought',
      href: 'kali_mind.php#thoughts',
      tipNum: 'Total conscious thoughts Kali has had — pushed by her reflection, metacognition, and dream engines.',
      tipSession: 'Thoughts Kali has had since you opened this chat window.',
      tipSpark: 'Thoughts per day over the last 14 days. Rightmost bar is today.',
      tipTrend: 'Today\'s thinking rate vs the 7-day daily average.',
    },
  };
  let _mindData = null;
  let _mindActiveTab = 'learned';
  // Track latest timestamp per category so we can detect "new since last poll"
  const _mindLastTs = { learned: null, corrected: null, thinking: null };

  function renderSparkline(histogram) {
    // histogram: int[14], oldest first. Render as 14 vertical bars in a 140x34 SVG.
    const svg = document.getElementById('mindSpark');
    if (!svg) return;
    const maxVal = Math.max(1, ...histogram);
    const barW = 8;
    const gap  = 2;
    const h    = 34;
    let parts = [`<title>${MIND_META[_mindActiveTab].tipSpark}</title>`];
    histogram.forEach((v, i) => {
      const barH = Math.max(1, Math.round((v / maxVal) * (h - 2)));
      const x = i * (barW + gap) + 1;
      const y = h - barH;
      const isToday = i === histogram.length - 1;
      const fill = isToday ? '#7aa2ff' : 'rgba(122,162,255,.35)';
      const daysAgo = histogram.length - 1 - i;
      const dayLabel = isToday ? 'today' : (daysAgo + 'd ago');
      parts.push(`<rect x="${x}" y="${y}" width="${barW}" height="${barH}" rx="1.2" fill="${fill}"><title>${v} ${MIND_META[_mindActiveTab].noun}${v === 1 ? '' : 's'} · ${dayLabel}</title></rect>`);
    });
    svg.innerHTML = parts.join('');
  }

  function flashMindLabel() {
    // Green glow flash on the "Kali's Mind" section label
    const lbl = document.getElementById('mindLabel');
    if (!lbl) return;
    lbl.classList.remove('mind-glow');
    void lbl.offsetWidth; // force reflow to restart animation
    lbl.classList.add('mind-glow');
    setTimeout(() => lbl.classList.remove('mind-glow'), 3000);
  }

  function renderMindTab(tab) {
    if (!_mindData) return;
    const data = _mindData[tab];
    if (!data) return;
    const meta = MIND_META[tab];

    // Big number + trend
    const numEl = document.getElementById('mindNum');
    if (numEl) {
      numEl.textContent = (data.total || 0).toLocaleString();
      numEl.title = meta.tipNum;
    }

    const trendEl = document.getElementById('mindTrend');
    if (trendEl) {
      const today = data.today || 0;
      const week  = data.week  || 0;
      const dailyAvg = week / 7;
      let cls = 'flat', text = '→ steady';
      if (today > 0 && (dailyAvg === 0 || today > dailyAvg * 1.3)) {
        cls = 'up'; text = `↑${today} today`;
      } else if (today === 0 && dailyAvg > 1) {
        cls = 'down'; text = '↓ quiet';
      } else if (today > 0) {
        cls = 'up'; text = `↑${today} today`;
      } else if (week > 0) {
        cls = 'flat'; text = `${week}/wk`;
      } else {
        cls = 'flat'; text = '—';
      }
      trendEl.className = 'mind-trend ' + cls;
      trendEl.textContent = text;
      trendEl.title = meta.tipTrend;
    }

    // Sparkline
    renderSparkline(data.histogram || new Array(14).fill(0));

    // "This session" row
    const sessRow = document.getElementById('mindSession');
    const sessCount = document.getElementById('mindSessionCount');
    const sessLabel = document.getElementById('mindSessionLabel');
    const n = data.session || 0;
    if (sessCount) sessCount.textContent = n;
    if (sessLabel) sessLabel.textContent = n === 0
      ? 'none this session yet'
      : `${meta.noun}${n === 1 ? '' : 's'} this session`;
    if (sessRow) {
      sessRow.classList.toggle('zero', n === 0);
      sessRow.title = meta.tipSession;
    }

    // Preview — auto-scroll slowly if the text overflows the 68px viewport
    const prev = document.getElementById('mindPreview');
    const catDot = document.getElementById('mindCatDot');
    const catTxt = document.getElementById('mindCatText');
    const whenEl = document.getElementById('mindWhen');
    if (data.latest && data.latest.text) {
      if (prev) {
        prev.classList.remove('empty');
        // Wrap text in an inner scroller so we can animate translateY
        prev.innerHTML = '<div class="mind-preview-scroll">"' + escapeHtml(data.latest.text) + '"</div>';
        // After layout, check for overflow and set up the scroll
        requestAnimationFrame(() => {
          const inner = prev.querySelector('.mind-preview-scroll');
          if (!inner) return;
          const overflow = inner.scrollHeight - prev.clientHeight;
          if (overflow > 4) {
            // Scroll by full overflow + 6px so the last line clears the fade mask
            const scrollPx = overflow + 6;
            // Speed: about 40 pixels per second, clamped to 10-24s round trip
            const duration = Math.max(10, Math.min(24, Math.round(scrollPx / 40) * 2));
            inner.style.setProperty('--scroll-to', `-${scrollPx}px`);
            inner.style.setProperty('--scroll-duration', `${duration}s`);
            inner.classList.add('scrolling');
          } else {
            inner.classList.remove('scrolling');
          }
        });
      }
      const cat = (data.latest.category || '').toLowerCase();
      if (catDot) catDot.setAttribute('data-cat', cat || 'none');
      if (catTxt) catTxt.textContent = cat || meta.label;
      if (whenEl) whenEl.textContent = data.latest.when || '';
    } else {
      if (prev) { prev.textContent = 'No entries yet.'; prev.classList.add('empty'); }
      if (catDot) catDot.setAttribute('data-cat', 'none');
      if (catTxt) catTxt.textContent = '—';
      if (whenEl) whenEl.textContent = '';
    }

    // Update click destination
    const body = document.getElementById('mindBody');
    if (body) body.dataset.href = meta.href;
  }

  function switchMindTab(tab) {
    _mindActiveTab = tab;
    document.querySelectorAll('.mind-tab').forEach(t => {
      const on = t.dataset.tab === tab;
      t.classList.toggle('active', on);
      if (on) t.classList.remove('has-new'); // clear new-indicator on view
    });
    renderMindTab(tab);
  }

  async function refreshMind() {
    try {
      const url = 'api/ai_system_status.php?since=' + encodeURIComponent(MIND_SESSION_START);
      const r = await fetch(url, { credentials: 'same-origin' });
      if (!r.ok) return;
      const d = await r.json();
      if (!d.success) return;

      // Detect new entries per category and flash accordingly
      let anyNew = false;
      ['learned','corrected','thinking'].forEach(tab => {
        const latestTs = d[tab]?.latest?.ts || null;
        const prevTs = _mindLastTs[tab];
        if (prevTs && latestTs && latestTs !== prevTs) {
          anyNew = true;
          // Flash big number if the changed tab is currently visible
          if (_mindActiveTab === tab) {
            const n = document.getElementById('mindNum');
            if (n) { n.classList.remove('flash'); void n.offsetWidth; n.classList.add('flash'); }
          } else {
            const t = document.querySelector(`.mind-tab[data-tab="${tab}"]`);
            if (t) t.classList.add('has-new');
          }
        }
        _mindLastTs[tab] = latestTs;
      });
      // Global green glow on the "Kali's Mind" label for any new learning
      if (anyNew) flashMindLabel();

      _mindData = d;
      renderMindTab(_mindActiveTab);
    } catch (e) { /* silent — honest empty state stays */ }
  }

  // ============================================================
  // [LEARN] TAG HANDLER — Kali's explicit "I learned something" marker
  //
  // When Kali emits [LEARN category | lesson text][/LEARN] in her reply,
  // this extracts each one, POSTs it to api/learn_lesson.php, strips the
  // tag from the displayed text, and triggers an immediate glow + toast
  // on the Kali's Mind panel.
  // ============================================================
  async function detectAndSaveLessons(replyText, bubble) {
    if (!replyText) return replyText;
    // Match [LEARN optional_category | lesson text][/LEARN] or [LEARN lesson text][/LEARN]
    const re = /\[LEARN(?:\s+([a-zA-Z0-9_]{2,40})\s*\|)?\s*([\s\S]+?)\s*\[\/LEARN\]/g;
    const matches = [...replyText.matchAll(re)];
    if (!matches.length) return replyText;

    let stripped = replyText;
    for (const m of matches) {
      const category = (m[1] || 'conversation').toLowerCase();
      const lesson   = (m[2] || '').trim();
      if (lesson.length < 10) continue;

      try {
        const r = await fetch('api/learn_lesson.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            category, lesson,
            session: state.sessionId || '',
            source: 'chat_window',
          }),
        });
        const d = await r.json();
        if (d && d.success) {
          termLog(`📘 Lesson saved (${category}): ${lesson.substring(0, 70)}…`, 'info');
          triggerMindLessonGlow(category, lesson, d.dedup);
          // Nudge panel to refresh right away instead of waiting for next poll
          refreshMind();
        } else {
          termLog('⚠️ Lesson save failed: ' + (d?.error || 'unknown'), 'warn');
        }
      } catch (e) {
        termLog('⚠️ Lesson save error: ' + e.message, 'warn');
      }

      // Strip the tag from displayed text
      stripped = stripped.replace(m[0], '').replace(/\n{3,}/g, '\n\n').trim();
    }

    // Replace bubble content with the cleaned text
    if (bubble && stripped !== replyText) {
      setKaliContent(bubble, stripped);
    }
    return stripped;
  }

  function triggerMindLessonGlow(category, lesson, dedup) {
    // 1) Immediately flash the "Kali's Mind" label green
    flashMindLabel();

    // 2) Mark the Learned tab as having new content
    const tab = document.querySelector('.mind-tab[data-tab="learned"]');
    if (tab && _mindActiveTab !== 'learned') tab.classList.add('has-new');

    // 3) Flash the big number if Learned is the active tab
    if (_mindActiveTab === 'learned') {
      const n = document.getElementById('mindNum');
      if (n) { n.classList.remove('flash'); void n.offsetWidth; n.classList.add('flash'); }
    }

    // 4) Show a toast near the panel: "📘 Lesson learned"
    showLessonToast(category, lesson, dedup);
  }

  function showLessonToast(category, lesson, dedup) {
    // Remove any existing toast first
    document.querySelectorAll('.mind-lesson-toast').forEach(t => t.remove());

    const toast = document.createElement('div');
    toast.className = 'mind-lesson-toast';
    const title = dedup ? '📘 Lesson reinforced' : '📘 Lesson learned';
    toast.innerHTML = `
      <div class="mlt-head">${title}</div>
      <div class="mlt-cat">${escapeHtml(category)}</div>
      <div class="mlt-body">"${escapeHtml(lesson.length > 160 ? lesson.substring(0, 159) + '…' : lesson)}"</div>
    `;
    document.body.appendChild(toast);

    // Auto-dismiss after 5s (click to dismiss early)
    toast.addEventListener('click', () => toast.remove());
    setTimeout(() => { toast.classList.add('fading'); }, 4500);
    setTimeout(() => { toast.remove(); }, 5200);
  }

  // Wire tab clicks
  document.querySelectorAll('.mind-tab').forEach(t => {
    t.addEventListener('click', () => switchMindTab(t.dataset.tab));
  });

  // ─── Help (?) button: explain what the panel shows and how it behaves ───
  function openMindHelp(anchorBtn) {
    // Toggle off if already open
    const existing = document.getElementById('mindHelpPopover');
    if (existing) { existing.remove(); return; }

    const pop = document.createElement('div');
    pop.id = 'mindHelpPopover';
    pop.className = 'mind-help-popover';
    pop.innerHTML = `
      <button class="mh-close" aria-label="Close">&times;</button>

      <h4><span class="mh-section-icon">🧠</span> Kali's Mind</h4>
      <p>A live window into Kali's learning. Every number and preview comes from her actual memory database — nothing is hardcoded or faked.</p>

      <h4><span class="mh-section-icon">📊</span> What the tabs show</h4>
      <ul>
        <li><b>📘 Learned</b> — lessons Kali extracted from tasks (patterns, tool syntax, workflows).</li>
        <li><b>🔧 Fixed</b> — error → fix pairs she recorded. Mistakes she won't repeat.</li>
        <li><b>💭 Think</b> — her conscious thoughts from the reflection, metacognition, and dream engines.</li>
      </ul>

      <h4><span class="mh-section-icon">🔢</span> The numbers</h4>
      <ul>
        <li><b>Big number</b> — all-time total across her full history.</li>
        <li><b>Trend pill</b> — today's rate vs the 7-day daily average.</li>
        <li><b>Sparkline</b> — new entries per day, last 14 days. Rightmost bar is today. Hover for exact count.</li>
        <li><b>"This session"</b> — count since you opened this chat window.</li>
      </ul>

      <h4><span class="mh-section-icon">⏱</span> About "this session"</h4>
      <p>It resets if you <b>reload or close</b> the browser — the clock starts when the page loads, not when the chat session was created. So reopening the browser shows 0 again, even if it's the same conversation. The totals never reset.</p>

      <h4><span class="mh-section-icon">🔁</span> Teaching the same thing twice</h4>
      <p>If you teach Kali the exact same lesson again <b>within an hour</b>, she doesn't save a duplicate — she bumps its <code>times_confirmed</code> count and the toast says "Lesson reinforced" instead of "Lesson learned". Beyond an hour, it's recorded as a separate entry (legitimate re-emphasis).</p>

      <h4><span class="mh-section-icon">✨</span> The live glow</h4>
      <p>When Kali emits a <code>[LEARN]</code> tag during a reply, the label flashes green, a toast appears bottom-left, and the tab gets a pulsing dot. That's Master watching her learn in real time.</p>
    `;
    document.body.appendChild(pop);

    // Position near the anchor button, clamped to viewport
    const rect = anchorBtn.getBoundingClientRect();
    const popW = 340;
    const popH = pop.offsetHeight;
    let left = rect.left - 8;
    let top  = rect.bottom + 8;
    // If no room below, flip above
    if (top + popH > window.innerHeight - 12) top = Math.max(12, rect.top - popH - 8);
    // Clamp horizontally
    if (left + popW > window.innerWidth - 12) left = window.innerWidth - popW - 12;
    if (left < 12) left = 12;
    pop.style.left = left + 'px';
    pop.style.top  = top + 'px';

    // Close interactions
    pop.querySelector('.mh-close').addEventListener('click', () => pop.remove());
    // Click-outside close (next tick to avoid catching the same click that opened it)
    setTimeout(() => {
      const outside = (e) => {
        if (!pop.contains(e.target) && e.target !== anchorBtn) {
          pop.remove();
          document.removeEventListener('click', outside);
        }
      };
      document.addEventListener('click', outside);
    }, 0);
    // ESC to close
    const esc = (e) => {
      if (e.key === 'Escape') {
        pop.remove();
        document.removeEventListener('keydown', esc);
      }
    };
    document.addEventListener('keydown', esc);
  }

  (function(){
    const btn = document.getElementById('mindHelpBtn');
    if (!btn) return;
    btn.addEventListener('click', (e) => {
      e.stopPropagation(); // don't trigger outside-click on the popover we're about to open
      openMindHelp(btn);
    });
  })();

  // Wire body click → open the full Kali Mind page for the active tab
  (function(){
    const body = document.getElementById('mindBody');
    if (body) body.addEventListener('click', (e) => {
      // Don't hijack clicks on the explicit hover-help numbers
      const href = body.dataset.href || MIND_META[_mindActiveTab].href;
      window.open(href, '_blank');
    });
  })();

  // Initial load + 30s poll (these signals don't change fast)
  refreshMind();
  setInterval(refreshMind, 30000);

  // Tools popover items
  document.querySelectorAll('#pop-tools .pop-item[data-tool]').forEach(it => {
    it.addEventListener('click', () => {
      const tag = it.dataset.tool;
      $input.value = tag + ' ';
      $input.dispatchEvent(new Event('input'));
      $input.focus();
      closePop('pop-tools');
    });
  });
  $('toolOpenWidgets').onclick = () => { window.open('widgets.php','_blank'); closePop('pop-tools'); };

  // ============================================================
  // SIDEBAR NAVIGATION
  // ============================================================
  document.querySelectorAll('.nav-item[data-page]').forEach(item => {
    item.addEventListener('click', () => {
      const page = item.dataset.page;
      const newtab = item.dataset.newtab === '1';
      if (newtab) {
        window.open(page, '_blank');
      } else {
        // Update active state for in-page items
        document.querySelectorAll('.nav-item').forEach(n => n.classList.remove('active'));
        item.classList.add('active');
      }
    });
  });

  // ============================================================
  // RIGHT PANEL TABS (Terminal / Sessions / Tasks)
  // ============================================================
  function switchRightTab(name) {
    // If collapsed, expand first
    if (document.querySelector('.app').classList.contains('right-collapsed')) {
      setRightCollapsed(false);
    }
    document.querySelectorAll('.rtab').forEach(t => t.classList.toggle('active', t.dataset.pane === name));
    document.querySelectorAll('.rpane').forEach(p => p.classList.toggle('active', p.id === 'rpane-' + name));
    if (name === 'sessions') renderSessionList($('sessSearch')?.value || '');
    if (name === 'tasks') loadTasks();
  }
  document.querySelectorAll('.rtab').forEach(t => t.addEventListener('click', () => switchRightTab(t.dataset.pane)));

  // ============================================================
  // RIGHT PANEL — Resize & Collapse
  // ============================================================
  const RIGHT_MIN = 240;
  const RIGHT_MAX = 680;
  const RIGHT_DEFAULT = 320;
  const app = document.querySelector('.app');

  // Restore saved width
  const savedW = parseInt(localStorage.getItem('kali_cw_right_w') || '', 10);
  const restoreWidth = () => {
    const w = parseInt(localStorage.getItem('kali_cw_right_w') || '', 10);
    if (w && w >= RIGHT_MIN && w <= RIGHT_MAX) {
      app.style.setProperty('--right-w', w + 'px');
    } else {
      app.style.removeProperty('--right-w');
    }
  };
  // Restore collapsed state first — if collapsed, don't inline-set --right-w
  const wasCollapsed = localStorage.getItem('kali_cw_right_collapsed') === '1';
  if (wasCollapsed) {
    app.classList.add('right-collapsed');
  } else {
    restoreWidth();
  }

  function setRightCollapsed(collapsed) {
    if (collapsed) {
      // Remove inline override so the .right-collapsed CSS rule (48px) can win
      app.style.removeProperty('--right-w');
      app.classList.add('right-collapsed');
    } else {
      app.classList.remove('right-collapsed');
      restoreWidth();
    }
    localStorage.setItem('kali_cw_right_collapsed', collapsed ? '1' : '0');
  }

  $('rightToggle').addEventListener('click', () => {
    setRightCollapsed(!app.classList.contains('right-collapsed'));
  });

  // Drag to resize
  const handle = $('rightResize');
  let dragging = false, startX = 0, startW = 0;

  handle.addEventListener('mousedown', (e) => {
    if (app.classList.contains('right-collapsed')) return;
    dragging = true;
    startX = e.clientX;
    startW = app.querySelector('.right').getBoundingClientRect().width;
    handle.classList.add('dragging');
    document.body.style.userSelect = 'none';
    document.body.style.cursor = 'col-resize';
    e.preventDefault();
  });

  document.addEventListener('mousemove', (e) => {
    if (!dragging) return;
    const dx = e.clientX - startX;
    let newW = Math.max(RIGHT_MIN, Math.min(RIGHT_MAX, startW - dx));
    app.style.setProperty('--right-w', newW + 'px');
  });

  document.addEventListener('mouseup', () => {
    if (!dragging) return;
    dragging = false;
    handle.classList.remove('dragging');
    document.body.style.userSelect = '';
    document.body.style.cursor = '';
    const w = app.querySelector('.right').getBoundingClientRect().width;
    if (w) localStorage.setItem('kali_cw_right_w', String(Math.round(w)));
  });

  // Double-click the handle to reset to default
  handle.addEventListener('dblclick', () => {
    app.style.setProperty('--right-w', RIGHT_DEFAULT + 'px');
    localStorage.setItem('kali_cw_right_w', String(RIGHT_DEFAULT));
  });

  // ============================================================
  // TASKS PANE — "Things Kali is doing for you right now"
  // Aggregates real work (swarms, @-tools, meaningful background commands)
  // from api/activity_feed.php. Noise filter on by default; ?debug=1 toggle
  // surfaces the parser-extraction junk for troubleshooting.
  // ============================================================
  let _tasksDebug = false;
  let _tasksRefreshTimer = null;

  async function loadTasks() {
    try {
      const url = 'api/activity_feed.php' + (_tasksDebug ? '?debug=1' : '');
      const r = await fetch(url, { credentials: 'same-origin' });
      const d = await r.json();
      const body = $('tasksBody');
      if (!d || !d.success) {
        body.innerHTML = '<div class="rpane-empty">Could not load activity feed.</div>';
        return;
      }
      const active = d.active || [];
      const recent = d.recent || [];

      // Header controls (debug toggle + hidden count)
      let html = `
        <div class="tasks-header">
          <span class="tasks-hint" title="This feed shows real work Kali is doing. Noise from mis-extracted commands is hidden by default.">What Kali is doing</span>
          <label class="tasks-debug-toggle" title="Show noise/mis-extracted commands (useful for debugging the command extractor)">
            <input type="checkbox" id="tasksDebugCb" ${_tasksDebug ? 'checked' : ''}>
            <span>debug</span>
          </label>
          ${d.hidden_count > 0 && !_tasksDebug ? `<span class="tasks-hidden-chip" title="${d.hidden_count} noise entries hidden">+${d.hidden_count} hidden</span>` : ''}
        </div>
      `;

      if (!active.length && !recent.length) {
        html += '<div class="rpane-empty">Kali is idle. No active work.</div>';
        body.innerHTML = html;
        wireTasksControls();
        return;
      }

      if (active.length) {
        html += '<div class="tasks-section-label">Active</div>';
        for (const t of active) {
          html += renderTaskRow(t, true);
        }
      }
      if (recent.length) {
        html += '<div class="tasks-section-label">Recent</div>';
        for (const t of recent) {
          html += renderTaskRow(t, false);
        }
      }

      body.innerHTML = html;
      wireTasksControls();
    } catch(e) {
      termLog('Activity feed error: ' + e.message, 'warn');
    }
  }

  function renderTaskRow(t, isActive) {
    const status = (t.status || '').toLowerCase();
    const ledCls = isActive ? 'running' : (status === 'failed' ? 'fail' : 'done');
    const statTxt = isActive ? 'RUNNING' : (status || '').toUpperCase();
    const statCls = isActive ? 'running' : (status === 'failed' ? 'fail' : 'done');
    const when = isActive ? (t.started || '') : (t.completed || '');
    const whenShort = when ? when.substring(0, 16).replace('T', ' ') : '';
    const kind = t.kind || 'task';
    return `
      <div class="tk-row" data-task-kind="${escapeHtml(kind)}" data-task-id="${escapeHtml(t.id || '')}" title="${escapeHtml(t.title || '')}">
        <span class="led ${ledCls}"></span>
        <div>
          <div class="ttl">${escapeHtml(t.emoji || '⚙️')} ${escapeHtml(t.title || 'Task')}</div>
          <div class="meta">${escapeHtml(t.subtitle || '')}${whenShort ? ' · ' + escapeHtml(whenShort) : ''}</div>
        </div>
        <span class="stat ${statCls}">${escapeHtml(statTxt)}</span>
      </div>`;
  }

  function wireTasksControls() {
    const cb = document.getElementById('tasksDebugCb');
    if (cb) cb.addEventListener('change', () => {
      _tasksDebug = cb.checked;
      loadTasks();
    });
    // Row-click dispatchers — route to the right widget/tool panel
    document.querySelectorAll('#tasksBody .tk-row').forEach(row => {
      row.addEventListener('click', () => {
        const kind = row.dataset.taskKind;
        const id = row.dataset.taskId;
        if (kind === 'swarm') {
          openSwarmPanel();
        } else if (kind === 'at_tool' && id) {
          openAtToolPanel(id);
        }
        // task_queue rows are informational — no panel to open, just hover title
      });
    });
  }

  // Refresh the Tasks pane every 5s while it's the visible right-panel tab
  function startTasksAutoRefresh() {
    if (_tasksRefreshTimer) return;
    _tasksRefreshTimer = setInterval(() => {
      const pane = document.getElementById('rpane-tasks');
      if (!pane || !pane.classList.contains('active')) return;
      loadTasks();
    }, 5000);
  }
  startTasksAutoRefresh();

  // (Old auto-refresh for Tasks pane removed — Widgets tab now opens widgets.php in a new tab)

  // ============================================================
  // VOICE — TTS playback (single audio at a time, toggle to stop)
  // ============================================================
  let _currentAudio = null;
  let _currentSpeakBtn = null;

  function stopSpeak() {
    if (_currentAudio) {
      try { _currentAudio.pause(); _currentAudio.src = ''; } catch(e) {}
      _currentAudio = null;
    }
    if (_currentSpeakBtn) {
      _currentSpeakBtn.classList.remove('speaking');
      _currentSpeakBtn.innerHTML = `<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M15.5 8.5a5 5 0 0 1 0 7M19 5a9 9 0 0 1 0 14"/></svg>`;
      _currentSpeakBtn = null;
    }
  }

  async function speak(text, triggerBtn) {
    // If same button is the currently-speaking one → toggle stop
    if (triggerBtn && triggerBtn === _currentSpeakBtn) { stopSpeak(); return; }
    // Stop whatever is currently playing before starting a new one
    stopSpeak();
    try {
      // Strip markdown and emojis for clean speech
      const clean = text
        .replace(/```[\s\S]*?```/g, '')
        .replace(/`([^`]+)`/g, '$1')
        .replace(/\*\*([^*]+)\*\*/g, '$1')
        .replace(/\*([^*]+)\*/g, '$1')
        .replace(/\[([^\]]+)\]\([^)]+\)/g, '$1')
        .replace(/[\u{1F300}-\u{1FAFF}\u{2600}-\u{27BF}]/gu, '')
        .trim();
      if (!clean) return;
      if (typeof showTaskIndicator === 'function') showTaskIndicator('voice', state.voiceEngine);

      // Flip the triggering button to stop icon
      if (triggerBtn) {
        _currentSpeakBtn = triggerBtn;
        triggerBtn.classList.add('speaking');
        triggerBtn.innerHTML = `<svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><rect x="6" y="6" width="12" height="12" rx="2"/></svg>`;
      }

      const r = await fetch('tts_api.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ text: clean.substring(0, 1500), engine: state.voiceEngine, voice: state.voiceName, speed: state.voiceSpeed }),
      });
      if (!r.ok) throw new Error('TTS ' + r.status);
      const blob = await r.blob();
      const url = URL.createObjectURL(blob);
      const audio = new Audio(url);
      _currentAudio = audio;
      audio.onended = () => { if (_currentAudio === audio) stopSpeak(); };
      audio.onerror = () => { if (_currentAudio === audio) stopSpeak(); };
      audio.play().catch(e => { termLog('TTS play error: ' + e.message, 'warn'); stopSpeak(); });
    } catch (e) {
      termLog('TTS error: ' + e.message, 'warn');
      stopSpeak();
    }
  }

  $('voiceBtn').addEventListener('click', () => {
    // If currently speaking, clicking the global mute stops current speech
    if (_currentAudio) {
      stopSpeak();
      return;
    }
    state.voiceEnabled = !state.voiceEnabled;
    $('voiceBtn').classList.toggle('active', state.voiceEnabled);
    termLog('Voice ' + (state.voiceEnabled ? 'ON' : 'OFF'), 'info');
  });
  if (state.voiceEnabled) $('voiceBtn').classList.add('active');

  // ============================================================
  // VOICE — Record + Transcribe
  // ============================================================
  $('micBtn').addEventListener('click', async () => {
    if (state.recording) {
      stopRecording();
    } else {
      await startRecording();
    }
  });

  async function startRecording() {
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      state.mediaRecorder = new MediaRecorder(stream);
      state.audioChunks = [];
      state.mediaRecorder.ondataavailable = (e) => { if (e.data.size > 0) state.audioChunks.push(e.data); };
      state.mediaRecorder.onstop = async () => {
        const blob = new Blob(state.audioChunks, { type: 'audio/webm' });
        state.mediaRecorder.stream.getTracks().forEach(t => t.stop());
        if (blob.size < 500) { termLog('Recording too short', 'warn'); return; }
        termLog(`🎤 Transcribing ${(blob.size/1024).toFixed(1)} KB...`, 'cmd');
        if (typeof showTaskIndicator === 'function') showTaskIndicator('whisper', `${(blob.size/1024).toFixed(1)} KB`);
        const fd = new FormData();
        fd.append('audio', blob, 'recording.webm');
        try {
          const r = await fetch('transcribe_api.php', { method:'POST', body: fd });
          const d = await r.json();
          if (d.success && d.text) {
            termLog(`🎤 Transcribed: "${d.text}"`, 'info');
            $input.value = d.text;
            $input.dispatchEvent(new Event('input'));
            $input.focus();
          } else {
            const err = d.error || 'empty';
            termLog('Transcription failed: ' + err, 'err');
            if (err.includes('Connection timed out') || err.includes('Could not resolve') || err.includes('Failed to connect')) {
              swErr('Whisper unreachable',
                'The Whisper ASR service at 127.0.0.1:6000 is not responding.\n\n' +
                'Make sure the Host PC is on and the whisper Docker container is running:\n' +
                'docker ps | grep whisper');
            } else {
              swErr('Transcription failed', err);
            }
          }
        } catch(e) { termLog('Transcribe error: ' + e.message, 'err'); swErr('Transcribe error', e.message); }
      };
      state.mediaRecorder.start();
      state.recording = true;
      $('micBtn').classList.add('recording');
      termLog('🎤 Recording...', 'cmd');
    } catch(e) {
      termLog('Mic access denied: ' + e.message, 'err');
      swErr('Microphone unavailable', 'Access denied or no mic detected.');
    }
  }

  function stopRecording() {
    if (state.mediaRecorder && state.mediaRecorder.state === 'recording') {
      state.mediaRecorder.stop();
    }
    state.recording = false;
    $('micBtn').classList.remove('recording');
  }

  // ============================================================
  // ATTACHMENTS — paste from clipboard, attach via 📎 button
  // Mirrors chat2.php: sets a pending image that ships with the next send.
  // ============================================================
  let _pendingImage = null;        // File or Blob ready to send
  let _pendingImageB64 = null;     // base64 (without data: prefix)
  let _pendingImageObjectUrl = null; // URL.createObjectURL handle (revoked on clear)

  function setPendingImage(file) {
    clearPendingImage();
    if (!file || !file.type || !file.type.startsWith('image/')) return;
    _pendingImage = file;
    _pendingImageObjectUrl = URL.createObjectURL(file);
    const chip = document.getElementById('pendingImageChip');
    const img  = document.getElementById('pendingImagePreview');
    const meta = document.getElementById('pendingImageMeta');
    if (img) img.src = _pendingImageObjectUrl;
    if (meta) {
      const sizeKB = Math.round(file.size / 1024);
      const name = file.name && !file.name.startsWith('image.') ? file.name : 'pasted image';
      meta.textContent = `📋 ${name} · ${sizeKB} KB`;
    }
    if (chip) chip.style.display = '';
    // Pre-encode in the background so send is instant
    const reader = new FileReader();
    reader.onload = () => { _pendingImageB64 = String(reader.result || '').split(',')[1] || null; };
    reader.readAsDataURL(file);
    termLog(`📎 Image ready: ${Math.round(file.size/1024)} KB`, 'info');
  }

  function clearPendingImage() {
    _pendingImage = null;
    _pendingImageB64 = null;
    if (_pendingImageObjectUrl) { try { URL.revokeObjectURL(_pendingImageObjectUrl); } catch(e){} }
    _pendingImageObjectUrl = null;
    const chip = document.getElementById('pendingImageChip');
    const img  = document.getElementById('pendingImagePreview');
    if (chip) chip.style.display = 'none';
    if (img) img.src = '';
  }

  // Clipboard paste — anywhere on the page (matches chat2's behavior)
  document.addEventListener('paste', (e) => {
    const items = e.clipboardData?.items;
    if (!items) return;
    for (const item of items) {
      if (item.type && item.type.startsWith('image/')) {
        e.preventDefault();
        const blob = item.getAsFile();
        if (!blob) return;
        const ext = (blob.type.split('/')[1] || 'png').replace('jpeg', 'jpg');
        const named = new File([blob], `clipboard_${Date.now()}.${ext}`, { type: blob.type });
        setPendingImage(named);
        if ($input) $input.focus();
        return;
      }
    }
  });

  // Remove button
  document.getElementById('pendingImageRemove')?.addEventListener('click', () => {
    clearPendingImage();
    swToast('Image removed', 'info');
  });

  $('attachBtn').addEventListener('click', () => $('attachInput').click());
  $('attachInput').addEventListener('change', async (e) => {
    const file = e.target.files?.[0];
    if (!file) return;
    termLog(`📎 Attached: ${file.name} (${(file.size/1024).toFixed(1)} KB)`, 'info');
    if (file.type.startsWith('image/')) {
      // Same path as paste — queue, don't send immediately
      setPendingImage(file);
    } else {
      // Document — upload + extract immediately into the input box
      const reader = new FileReader();
      reader.onload = async () => {
        const b64 = reader.result.split(',')[1];
        const up = await postJSON('doc_upload', { file_base64: b64, filename: file.name });
        if (!up.success) { termLog('Upload failed: ' + up.error, 'err'); return; }
        const ex = await postJSON('doc_extract', { filepath: up.path });
        if (ex.success && ex.text) {
          termLog(`Document extracted: ${ex.chars} chars`, 'info');
          $input.value = `I attached ${file.name}. Here's its content:\n\n${ex.text.substring(0, 5000)}\n\n(Please analyze this.)`;
          $input.dispatchEvent(new Event('input'));
        } else {
          termLog('Doc extract failed: ' + (ex.error || ''), 'err');
        }
      };
      reader.readAsDataURL(file);
    }
    e.target.value = '';
  });

  // ============================================================
  // SWARM BUTTON
  // ============================================================
  $('swarmBtn').addEventListener('click', async () => {
    // Try to load saved prefs
    let prefs = { agents: 6, domain: 'auto', deliberate: false, search: true };
    try {
      const r = await fetch('api/swarm_status.php?action=get_prefs&t=' + Date.now());
      const d = await r.json();
      if (d.ok && d.prefs) prefs = Object.assign(prefs, d.prefs);
    } catch(e) {}

    const { value } = await Swal.fire({
      title: '🐟 Swarm Intelligence',
      html: `
        <div class="sw-dlg">
          <label class="sw-label">What do you want to predict?</label>
          <input id="sw-q" class="sw-input-lg" placeholder="e.g. Will Bitcoin hit $200k in 2026?">
          <div class="sw-grid">
            <label class="sw-select-wrap">
              <span class="sw-sub">Agents</span>
              <select id="sw-agents" class="sw-select">
                ${[3,4,5,6,7,8,9,10,11,12].map(n => `<option value="${n}" ${prefs.agents==n?'selected':''}>${n}</option>`).join('')}
              </select>
            </label>
            <label class="sw-select-wrap">
              <span class="sw-sub">Domain</span>
              <select id="sw-domain" class="sw-select">
                <option value="auto" ${prefs.domain=='auto'?'selected':''}>Auto-Detect</option>
                <option value="financial" ${prefs.domain=='financial'?'selected':''}>Financial</option>
                <option value="geopolitical" ${prefs.domain=='geopolitical'?'selected':''}>Geopolitics</option>
                <option value="osint" ${prefs.domain=='osint'?'selected':''}>OSINT</option>
                <option value="political" ${prefs.domain=='political'?'selected':''}>Political</option>
                <option value="technology" ${prefs.domain=='technology'?'selected':''}>Technology</option>
                <option value="health" ${prefs.domain=='health'?'selected':''}>Health/Science</option>
                <option value="energy" ${prefs.domain=='energy'?'selected':''}>Energy</option>
                <option value="general" ${prefs.domain=='general'?'selected':''}>General</option>
              </select>
            </label>
          </div>
          <div class="sw-toggles">
            <label class="sw-chip">
              <input type="checkbox" id="sw-search" ${prefs.search?'checked':''}>
              <span>🌐 Live Search</span>
            </label>
            <label class="sw-chip">
              <input type="checkbox" id="sw-delib" ${prefs.deliberate?'checked':''}>
              <span>🧠 Deliberate</span>
            </label>
          </div>
        </div>`,
      confirmButtonText: '🐟 Launch Swarm',
      showCancelButton: true,
      focusConfirm: false,
      width: 560,
      customClass: { popup: 'kali-swal-popup sw-popup' },
      preConfirm: () => {
        const q = document.getElementById('sw-q').value.trim();
        if (!q) { Swal.showValidationMessage('Enter a question or topic'); return false; }
        return {
          question: q,
          agents: parseInt(document.getElementById('sw-agents').value, 10),
          domain: document.getElementById('sw-domain').value,
          search: document.getElementById('sw-search').checked,
          deliberate: document.getElementById('sw-delib').checked,
        };
      },
      background: SW_THEME.background,
      color: SW_THEME.color,
      confirmButtonColor: SW_THEME.confirmButtonColor,
      cancelButtonColor: SW_THEME.cancelButtonColor,
    });
    if (!value) return;

    // Save prefs for next time
    fetch('api/swarm_status.php?action=save_prefs', {
      method: 'POST',
      headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({ agents: value.agents, domain: value.domain, search: value.search, deliberate: value.deliberate }),
    }).catch(() => {});

    sendMessage('@Swarm ' + value.question);
  });

  // ============================================================
  // COMPOSER
  // ============================================================
  // Auto-resize textarea without thrashing layout on every keystroke.
  // The old `height:'auto'; height: scrollHeight + 'px'` pair forces a full
  // layout recalc every keystroke. On long sessions with large DOM (many
  // message bubbles + widgets) this is the single biggest typing-latency
  // source. We throttle via requestAnimationFrame so multiple rapid
  // keystrokes collapse into one measure-per-frame (~60 Hz max).
  let _composerResizeRaf = 0;
  function scheduleComposerResize() {
    if (_composerResizeRaf) return;
    _composerResizeRaf = requestAnimationFrame(() => {
      _composerResizeRaf = 0;
      // Only rewrite height if it actually changes — avoids needless style writes
      $input.style.height = 'auto';
      const target = Math.min(180, $input.scrollHeight) + 'px';
      if ($input.style.height !== target) $input.style.height = target;
    });
  }

  $input.addEventListener('input', () => {
    scheduleComposerResize();
    const trig = detectMentionTrigger();
    if (trig) {
      mentionStart = trig.start;
      renderMentionMenu(trig.query);
    } else {
      hideMention();
    }
  });
  $input.addEventListener('blur', () => setTimeout(hideMention, 200));
  $input.addEventListener('keydown', (e) => {
    // Mention menu navigation
    if (mentionOpen) {
      const items = $mention.querySelectorAll('[data-mtag]');
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        mentionActive = (mentionActive + 1) % items.length;
        const q = detectMentionTrigger(); if (q) renderMentionMenu(q.query);
        return;
      }
      if (e.key === 'ArrowUp') {
        e.preventDefault();
        mentionActive = (mentionActive - 1 + items.length) % items.length;
        const q = detectMentionTrigger(); if (q) renderMentionMenu(q.query);
        return;
      }
      if (e.key === 'Enter' || e.key === 'Tab') {
        e.preventDefault();
        const tag = items[mentionActive]?.dataset.mtag;
        if (tag) pickMention(tag);
        return;
      }
      if (e.key === 'Escape') {
        e.preventDefault();
        hideMention();
        return;
      }
    }
    // Normal send
    if (e.key === 'Enter' && !e.shiftKey) {
      e.preventDefault();
      if (state.sending) { stopGeneration(); return; }
      const v = $input.value.trim();
      if (!v) return;
      $input.value = ''; $input.style.height = 'auto';
      hideMention();
      sendMessage(v);
    }
  });
  $sendBtn.addEventListener('click', () => {
    if (state.sending) {
      stopGeneration();
      return;
    }
    const v = $input.value.trim();
    if (!v) return;
    $input.value = ''; $input.style.height = 'auto';
    sendMessage(v);
  });

  $newChat.addEventListener('click', async () => {
    if (state.sending && state.abort) state.abort.abort();
    localStorage.removeItem('kali_chat_window_session');
    state.sessionId = null;
    state.history = [];
    $stream.innerHTML = '';
    renderWelcome();
    $('pill-session-name').textContent = 'Active Session';
    updateMessageCount(false);
    state.sessionTokens = 0;
    updateSessionTokenBadge(false);
    setThinkingStep('idle');
    $input.focus();
  });

  function wireChips() {
    document.querySelectorAll('.chip[data-prompt]').forEach(b => {
      b.addEventListener('click', () => {
        $input.value = b.dataset.prompt;
        $input.dispatchEvent(new Event('input'));
        $input.focus();
      });
    });
  }
  wireChips();

  // ============================================================
  // HEALTH CHECK — probe Ollama every 30s
  // ============================================================
  // Three states for the bottom-right indicator:
  //   Healthy   — endpoint responded within timeout (latency < 800ms)
  //   Slow      — endpoint responded but latency > 800ms (cloud or network drag)
  //   Offline   — endpoint did not respond / threw / non-2xx
  async function healthCheck() {
    const endpoint = state.source === 'local' ? '/ollama-local/api/tags' : '/ollama-host/api/tags';
    const sourceLabel = state.source === 'local' ? 'Local VM' : 'Host PC';
    const t0 = performance.now();
    const baseHint = `Connection to ${sourceLabel} Ollama backend.\nProbes /api/tags every 30s.\n\n` +
                     `🟢 Healthy — responds in < 800ms\n` +
                     `🟡 Slow — responds but laggy\n` +
                     `🔴 Offline — backend unreachable`;
    try {
      const r = await fetch(endpoint, { method: 'GET', cache: 'no-store' });
      const latency = Math.round(performance.now() - t0);
      if (!r.ok) {
        $('sb-health-label').textContent = 'Offline';
        $('sb-health').style.color = 'var(--bad)';
        $('sb-health').setAttribute('data-hint',
          `Backend HTTP ${r.status} on ${sourceLabel}\n` +
          `Ollama may be down or unreachable.\n\n${baseHint}`);
        return;
      }
      const slow = latency > 800;
      $('sb-health-label').textContent = slow ? `Slow · ${latency}ms` : 'Healthy';
      $('sb-health').style.color = slow ? 'var(--warn)' : 'var(--ok)';
      $('sb-health').setAttribute('data-hint',
        slow
          ? `🟡 SLOW — ${latency}ms last probe\nBackend reachable but laggy.\nCheck network or Ollama load.\n\n${baseHint}`
          : `🟢 HEALTHY — ${latency}ms last probe\n${sourceLabel} Ollama is responsive.\n\n${baseHint}`);
    } catch(e) {
      $('sb-health-label').textContent = 'Offline';
      $('sb-health').style.color = 'var(--bad)';
      $('sb-health').setAttribute('data-hint',
        `🔴 OFFLINE\n${sourceLabel} Ollama is unreachable.\n${e.message || 'Network error'}\n\n${baseHint}`);
    }
  }
  healthCheck();
  setInterval(healthCheck, 30000);

  // ============================================================
  // SITE HEADER — clickable badges + live clock
  // ============================================================
  $('aliveBadge')?.addEventListener('click', () => window.open('kali_mind.php', '_blank'));
  $('memoriesBadge')?.addEventListener('click', () => window.open('kali_mirror.php', '_blank'));
  $('moodBadge')?.addEventListener('click', () => window.open('settings.php#personality', '_blank'));

  // Footer Help button → opens the What's New / status bar legend modal.
  // Version pill in the top-right header opens the same.
  // The actual modal is defined in includes/whats_new_modal.php (shared
  // with every other dashboard page) so we have a single source of truth
  // for version + changelog. chat_window includes that file at the bottom
  // of the body — no duplicate copy to keep in sync.
  $('sb-help')?.addEventListener('click', () => {
    if (typeof window.showWhatsNewModal === 'function') window.showWhatsNewModal();
  });
  $('cwVersion')?.addEventListener('click', () => {
    if (typeof window.showWhatsNewModal === 'function') window.showWhatsNewModal();
  });

  // Live clock in the site bar — refreshes every second with seconds included
  (function startClock() {
    const el = $('siteDatetime');
    if (!el) return;
    const fmt = () => {
      const d = new Date();
      const days = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
      const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
      const dayName = days[d.getDay()];
      const mon = months[d.getMonth()];
      const date = d.getDate();
      const yr = d.getFullYear();
      let h = d.getHours(), m = d.getMinutes(), s = d.getSeconds();
      const ap = h >= 12 ? 'PM' : 'AM';
      h = h % 12; if (h === 0) h = 12;
      const pad = n => String(n).padStart(2, '0');
      // Get a best-effort TZ abbreviation (falls back to browser default)
      let tz = '';
      try {
        tz = new Intl.DateTimeFormat('en-US', { timeZoneName: 'short' })
          .formatToParts(d).find(p => p.type === 'timeZoneName')?.value || '';
      } catch (e) {}
      el.textContent = `${dayName}, ${mon} ${date}, ${yr} · ${pad(h)}:${pad(m)}:${pad(s)} ${ap}${tz ? ' ' + tz : ''}`;
    };
    fmt();
    setInterval(fmt, 1000);
  })();

  // ============================================================
  // INIT
  // ============================================================
  $('sb-source-label').textContent = state.source === 'local' ? 'Local' : state.source === 'host' ? 'Host PC' : 'Cloud';
  (async () => {
    await loadAndRenderSession();
    $input.focus();
    setThinkingStep('idle');
    termLog(`Kali Basic Mode ready — ${state.model} via ${state.source}`, 'info');
  })();
})();
</script>

<?php include __DIR__ . '/includes/whats_new_modal.php'; ?>

</body>
</html>
