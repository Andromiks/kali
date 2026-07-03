<?php
/**
 * welcome.php — First-run welcome screen.
 *
 * Shown ONCE before the setup wizard, so a brand-new user understands
 * what Kali is, how she grows, and what she can do — before they're
 * asked to configure providers and channels.
 *
 * Flow: index.php → welcome.php (this) → setup.php → login.php
 *
 * Marks setup.welcome_seen = true on entry, so refreshes / back button
 * during the wizard don't reshow it. The "Begin Setup" button just
 * links to setup.php; the flag is what prevents re-show on next boot.
 *
 * @author Andromiks (https://github.com/Andromiks)
 * @project Kali — https://github.com/Andromiks/kali
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/settings_manager.php';

$cfg = sm_load_settings();

// If setup is already complete, send to login.
if (!empty($cfg['setup']['completed'])) {
    header('Location: login.php');
    exit;
}

// If user has already seen welcome AND has clicked through, jump straight to setup.
// We allow a manual ?force=1 to re-show for preview/testing.
if (empty($_GET['force']) && !empty($cfg['setup']['welcome_seen'])) {
    header('Location: setup.php');
    exit;
}

// Mark welcome seen on first view (so refresh / setup.php back-button won't re-show).
sm_save_settings(['setup' => ['welcome_seen' => true]]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Welcome to Kali</title>
<link rel="icon" type="image/png" href="static/kali-logo.png">
<style>
:root {
    --accent: #00d4ff;
    --accent-2: #a78bfa;
    --bg-0: #060910;
    --bg-card: rgba(15, 18, 30, 0.85);
    --border: rgba(255,255,255,0.08);
    --border-glow: rgba(0,212,255,0.18);
    --text-1: #e6edf7;
    --text-2: #94a3b8;
    --text-3: #64748b;
    --green: #3dd88e;
    --font: -apple-system, BlinkMacSystemFont, 'Segoe UI', Inter, system-ui, sans-serif;
    --mono: 'JetBrains Mono', 'Fira Code', Menlo, Consolas, monospace;
}
* { margin: 0; padding: 0; box-sizing: border-box; }
html { scroll-behavior: smooth; }
body { font-family: var(--font); background: var(--bg-0); color: var(--text-1); line-height: 1.6; overflow-x: hidden; }
a { color: var(--accent); text-decoration: none; }

/* Animated background */
.bg { position: fixed; inset: 0; z-index: 0; background: var(--bg-0); overflow: hidden; pointer-events: none; }
.orb { position: absolute; border-radius: 50%; filter: blur(80px); opacity: 0.18; animation: drift 25s ease-in-out infinite; }
.orb-1 { width: 480px; height: 480px; background: radial-gradient(circle, var(--accent-2), transparent 70%); top: -120px; right: -120px; }
.orb-2 { width: 420px; height: 420px; background: radial-gradient(circle, var(--accent), transparent 70%); bottom: -100px; left: -100px; animation-duration: 28s; animation-delay: -8s; }
.orb-3 { width: 320px; height: 320px; background: radial-gradient(circle, var(--accent-2), transparent 70%); top: 40%; left: 30%; animation-duration: 22s; animation-delay: -4s; opacity: 0.10; }
@keyframes drift { 0%,100% { transform: translate(0,0) scale(1); } 33% { transform: translate(30px,-20px) scale(1.04); } 66% { transform: translate(-25px,15px) scale(0.96); } }

.grid-overlay { position: absolute; inset: 0; background-image:
    linear-gradient(rgba(0,212,255,0.04) 1px, transparent 1px),
    linear-gradient(90deg, rgba(0,212,255,0.04) 1px, transparent 1px);
    background-size: 60px 60px; mask-image: radial-gradient(ellipse at center, black 30%, transparent 75%); }

.scan-line { position: absolute; left: 0; right: 0; height: 1px; background: linear-gradient(90deg, transparent, var(--accent), transparent); opacity: 0.4; animation: scan 9s linear infinite; }
@keyframes scan { 0% { top: -1px; } 100% { top: 100%; } }

/* Layout */
.wrap { position: relative; z-index: 1; max-width: 1180px; margin: 0 auto; padding: 0 24px; }

/* Top bar */
.top { display: flex; align-items: center; justify-content: space-between; padding: 22px 0; }
.brand { display: flex; align-items: center; gap: 12px; font-weight: 700; letter-spacing: 2px; font-size: 1.05rem; }
.brand img { width: 32px; height: 32px; border-radius: 8px; filter: drop-shadow(0 0 12px rgba(0,212,255,0.45)); }
.skip { color: var(--text-3); font-size: 0.85rem; transition: color 0.2s; }
.skip:hover { color: var(--text-2); }

/* Hero */
.hero { padding: 70px 0 30px; text-align: center; position: relative; }
.hero-eyebrow {
    display: inline-block;
    font-family: var(--mono); font-size: 0.72rem; letter-spacing: 4px;
    color: var(--accent); padding: 5px 14px;
    background: rgba(0,212,255,0.05);
    border: 1px solid rgba(0,212,255,0.2);
    border-radius: 999px; margin-bottom: 22px;
    text-transform: uppercase;
}
.hero-logo { display: block; margin: 0 auto 22px; width: 96px; height: 96px; border-radius: 22px; filter: drop-shadow(0 0 35px rgba(0,212,255,0.4)); animation: breathe 4s ease-in-out infinite; }
@keyframes breathe { 0%,100% { transform: scale(1); filter: drop-shadow(0 0 35px rgba(0,212,255,0.4)); } 50% { transform: scale(1.04); filter: drop-shadow(0 0 50px rgba(167,139,250,0.5)); } }
.hero h1 {
    font-size: clamp(2.8rem, 6vw, 4.6rem);
    font-weight: 800; line-height: 1; margin-bottom: 18px;
    background: linear-gradient(135deg, #fff 20%, var(--accent) 60%, var(--accent-2) 100%);
    -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text;
    letter-spacing: -1.5px;
}
.hero h2 {
    font-size: clamp(1.1rem, 2.2vw, 1.55rem);
    color: var(--text-2); font-weight: 400;
    margin-bottom: 26px; max-width: 720px; margin-left: auto; margin-right: auto;
    line-height: 1.45;
}
.hero h2 strong { color: var(--text-1); font-weight: 600; }
.hero h2 em { font-style: normal; background: linear-gradient(135deg, var(--accent), var(--accent-2)); -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text; font-weight: 700; }
.tagline { font-family: var(--mono); font-size: 0.78rem; color: var(--text-3); letter-spacing: 2px; }

/* Hero feature strip — four big claims */
.hero-strip {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 14px;
    max-width: 980px;
    margin: 36px auto 0;
}
.hero-pill {
    background: var(--bg-card); backdrop-filter: blur(12px);
    border: 1px solid var(--border); border-radius: 14px;
    padding: 18px 14px;
    text-align: center;
    transition: all 0.3s;
    position: relative; overflow: hidden;
}
.hero-pill::before {
    content: ''; position: absolute; top: 0; left: 0; right: 0;
    height: 2px; background: linear-gradient(90deg, var(--accent), var(--accent-2));
    transform: scaleX(0); transform-origin: left;
    transition: transform 0.4s;
}
.hero-pill:hover { border-color: var(--border-glow); transform: translateY(-3px); box-shadow: 0 12px 28px rgba(0,212,255,0.10); }
.hero-pill:hover::before { transform: scaleX(1); }
.hero-pill .icon { font-size: 1.5rem; margin-bottom: 8px; line-height: 1; }
.hero-pill .pill-label { font-family: var(--mono); font-size: 0.62rem; color: var(--accent); letter-spacing: 2px; margin-bottom: 4px; }
.hero-pill .pill-title { font-size: 0.95rem; font-weight: 700; color: var(--text-1); margin-bottom: 4px; line-height: 1.25; }
.hero-pill .pill-desc { font-size: 0.78rem; color: var(--text-2); line-height: 1.45; }
@media (max-width: 720px) {
    .hero-strip { grid-template-columns: repeat(2, 1fr); }
}

/* Slides */
.slide { padding: 70px 0 50px; position: relative; }
.slide-tag { display: inline-block; font-family: var(--mono); font-size: 0.72rem; color: var(--accent); letter-spacing: 3px; padding: 6px 14px; border: 1px solid rgba(0,212,255,0.25); border-radius: 999px; margin-bottom: 14px; background: rgba(0,212,255,0.04); }
.slide h3 { font-size: clamp(1.6rem, 3.5vw, 2.4rem); font-weight: 700; margin-bottom: 12px; line-height: 1.15; letter-spacing: -0.5px; }
.slide-sub { color: var(--text-2); font-size: 1.02rem; margin-bottom: 36px; max-width: 680px; }

/* Reveal animation */
.reveal { opacity: 0; transform: translateY(20px); transition: opacity 0.7s, transform 0.7s; }
.reveal.show { opacity: 1; transform: none; }

/* Identity slide */
.identity-quote {
    text-align: center;
    font-size: clamp(1.3rem, 2.4vw, 1.85rem);
    line-height: 1.4; font-weight: 300;
    padding: 32px 24px;
    border-left: 2px solid var(--accent-2);
    border-right: 2px solid var(--accent);
    background: linear-gradient(135deg, rgba(167,139,250,0.04), rgba(0,212,255,0.04));
    border-radius: 16px;
    max-width: 780px;
    margin: 0 auto 28px;
}
.identity-quote em { font-style: normal; background: linear-gradient(135deg, var(--accent), var(--accent-2)); -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text; font-weight: 600; }

.pillars { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 16px; }
.pillar {
    background: var(--bg-card); backdrop-filter: blur(12px);
    border: 1px solid var(--border); border-radius: 14px;
    padding: 22px 20px; transition: all 0.3s;
}
.pillar:hover { border-color: var(--border-glow); transform: translateY(-3px); }
.pillar .num { font-family: var(--mono); font-size: 0.7rem; color: var(--accent-2); letter-spacing: 2px; margin-bottom: 10px; }
.pillar h4 { font-size: 1.03rem; color: var(--text-1); margin-bottom: 8px; }
.pillar p { color: var(--text-2); font-size: 0.88rem; line-height: 1.55; }

/* Growth slide */
.growth { max-width: 880px; margin: 0 auto; }
.gstep {
    display: grid; grid-template-columns: 96px 1fr; gap: 22px;
    align-items: start;
    padding: 22px 24px;
    background: var(--bg-card); backdrop-filter: blur(12px);
    border: 1px solid var(--border); border-radius: 16px;
    margin-bottom: 14px;
    transition: all 0.3s;
}
.gstep:hover { border-color: var(--border-glow); transform: translateX(4px); }
.gstep .gm { font-family: var(--mono); font-size: 1.5rem; font-weight: 700; line-height: 1; letter-spacing: -1px; background: linear-gradient(135deg, var(--accent), var(--accent-2)); -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text; }
.gstep .gm small { display: block; font-size: 0.55rem; color: var(--text-3); letter-spacing: 2px; margin-top: 4px; -webkit-text-fill-color: var(--text-3); }
.gstep h4 { font-size: 1.05rem; color: var(--text-1); margin-bottom: 6px; }
.gstep p { color: var(--text-2); font-size: 0.9rem; line-height: 1.55; }
.gstep .gtag { display: inline-block; margin-top: 10px; font-family: var(--mono); font-size: 0.7rem; color: var(--accent); padding: 4px 10px; background: rgba(0,212,255,0.08); border: 1px solid rgba(0,212,255,0.18); border-radius: 999px; }

/* Capabilities */
.caps { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 16px; }
.cap {
    background: var(--bg-card); backdrop-filter: blur(12px);
    border: 1px solid var(--border); border-radius: 16px;
    padding: 22px 20px;
    position: relative; overflow: hidden;
    transition: all 0.3s;
}
.cap::after { content: ''; position: absolute; bottom: 0; left: 0; right: 0; height: 1px; background: linear-gradient(90deg, transparent, var(--accent-2), transparent); opacity: 0; transition: opacity 0.3s; }
.cap:hover { border-color: var(--border-glow); transform: translateY(-3px); }
.cap:hover::after { opacity: 1; }
.cap-icon { font-size: 1.6rem; margin-bottom: 12px; }
.cap h4 { font-size: 1.02rem; color: var(--text-1); margin-bottom: 8px; }
.cap p { color: var(--text-2); font-size: 0.86rem; line-height: 1.55; margin-bottom: 12px; }
.cap ul { list-style: none; padding: 0; }
.cap ul li { color: var(--text-2); font-size: 0.8rem; padding: 4px 0 4px 18px; position: relative; }
.cap ul li::before { content: '▸'; position: absolute; left: 0; color: var(--accent); font-weight: 700; }

/* ─── Live Widgets slide ───────────────────────────────────────── */
.widgets-intro { max-width: 780px; margin: 0 auto 28px; text-align: center; color: var(--text-2); font-size: 0.95rem; line-height: 1.6; }
.widgets-intro code { background: rgba(0,212,255,0.08); border: 1px solid rgba(0,212,255,0.18); padding: 2px 8px; border-radius: 6px; color: var(--accent); font-family: var(--mono); font-size: 0.85rem; }
.widget-grid {
    display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
    gap: 18px;
}
.widget-shot {
    background: var(--bg-card); backdrop-filter: blur(12px);
    border: 1px solid var(--border); border-radius: 16px;
    overflow: hidden; transition: all 0.3s;
    position: relative;
}
.widget-shot:hover { border-color: var(--border-glow); transform: translateY(-4px); box-shadow: 0 14px 40px rgba(0,212,255,0.10); }
.widget-shot::before {
    content: ''; position: absolute; top: 0; left: 0; right: 0;
    height: 2px; background: linear-gradient(90deg, var(--accent), var(--accent-2));
    transform: scaleX(0); transform-origin: left;
    transition: transform 0.4s; z-index: 2;
}
.widget-shot:hover::before { transform: scaleX(1); }
.widget-shot .ws-frame {
    aspect-ratio: 16 / 10;
    background: #0a0d14;
    background-image:
        linear-gradient(rgba(0,212,255,0.04) 1px, transparent 1px),
        linear-gradient(90deg, rgba(0,212,255,0.04) 1px, transparent 1px);
    background-size: 30px 30px;
    display: flex; align-items: center; justify-content: center;
    overflow: hidden; position: relative;
}
.widget-shot .ws-frame img {
    width: 100%; height: 100%; object-fit: cover; display: block;
}
.widget-shot .ws-placeholder {
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    color: var(--text-3); text-align: center; padding: 20px;
}
.widget-shot .ws-placeholder .icon { font-size: 2.4rem; margin-bottom: 10px; opacity: 0.5; }
.widget-shot .ws-placeholder .label { font-family: var(--mono); font-size: 0.72rem; color: var(--text-3); letter-spacing: 1px; }
.widget-shot .ws-caption {
    padding: 16px 18px;
    border-top: 1px solid var(--border);
}
.widget-shot .ws-caption .ws-prompt {
    display: inline-block; font-family: var(--mono); font-size: 0.72rem;
    color: var(--accent); padding: 3px 10px;
    background: rgba(0,212,255,0.06); border: 1px solid rgba(0,212,255,0.18);
    border-radius: 999px; margin-bottom: 8px;
}
.widget-shot .ws-caption h5 { font-size: 0.98rem; color: var(--text-1); margin-bottom: 4px; }
.widget-shot .ws-caption p { color: var(--text-2); font-size: 0.82rem; line-height: 1.5; margin: 0; }

/* ─── Hero feature slide (big screenshot + side copy) ──────────── */
.feature-row {
    display: grid;
    grid-template-columns: 1.1fr 1fr;
    gap: 32px;
    align-items: center;
}
.feature-row.reverse { grid-template-columns: 1fr 1.1fr; }
.feature-shot {
    background: var(--bg-card); backdrop-filter: blur(12px);
    border: 1px solid var(--border-glow); border-radius: 18px;
    overflow: hidden; position: relative;
    box-shadow: 0 20px 60px rgba(0,0,0,0.4);
    transition: transform 0.4s, box-shadow 0.4s;
}
.feature-shot::before {
    content: ''; position: absolute; top: 0; left: 0; right: 0;
    height: 2px; background: linear-gradient(90deg, var(--accent), var(--accent-2));
}
.feature-shot:hover { transform: translateY(-4px); box-shadow: 0 30px 80px rgba(0,212,255,0.18); }
.feature-shot img { width: 100%; height: auto; display: block; }
.feature-shot .ws-placeholder {
    aspect-ratio: 16/10;
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    color: var(--text-3); text-align: center;
}
.feature-shot .ws-placeholder .icon { font-size: 3rem; margin-bottom: 12px; opacity: 0.5; }

.feature-copy h3 { margin-bottom: 14px; }
.feature-copy .feature-lede { color: var(--text-2); font-size: 1rem; line-height: 1.65; margin-bottom: 18px; }
.feature-bullets { list-style: none; padding: 0; }
.feature-bullets li {
    color: var(--text-2); font-size: 0.92rem; line-height: 1.55;
    padding: 8px 0 8px 26px; position: relative;
    border-bottom: 1px dashed rgba(255,255,255,0.04);
}
.feature-bullets li:last-child { border-bottom: 0; }
.feature-bullets li::before {
    content: '✓'; position: absolute; left: 0; top: 8px;
    width: 18px; height: 18px;
    display: flex; align-items: center; justify-content: center;
    background: linear-gradient(135deg, var(--accent), var(--accent-2));
    color: #060910; border-radius: 50%;
    font-size: 0.7rem; font-weight: 900;
}
.feature-bullets li strong { color: var(--text-1); }

@media (max-width: 820px) {
    .feature-row, .feature-row.reverse { grid-template-columns: 1fr; gap: 22px; }
    .feature-row.reverse .feature-shot { order: -1; }
}

/* ─── Showcase Gallery slide ───────────────────────────────────── */
.gallery-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
    gap: 14px;
}

/* ─── More Inside — feature showcase cards ────────────────────── */
.showcase-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
    gap: 22px;
}
.showcase-card {
    background: var(--bg-card); backdrop-filter: blur(12px);
    border: 1px solid var(--border); border-radius: 18px;
    overflow: hidden;
    transition: all 0.35s;
    display: flex; flex-direction: column;
    cursor: pointer;
    position: relative;
}
.showcase-card::before {
    content: ''; position: absolute; top: 0; left: 0; right: 0;
    height: 2px; background: linear-gradient(90deg, var(--accent), var(--accent-2));
    transform: scaleX(0); transform-origin: left;
    transition: transform 0.4s; z-index: 2;
}
.showcase-card:hover { border-color: var(--border-glow); transform: translateY(-5px); box-shadow: 0 18px 50px rgba(0,212,255,0.14); }
.showcase-card:hover::before { transform: scaleX(1); }
.showcase-card .sc-frame {
    aspect-ratio: 16 / 10;
    background: #0a0d14;
    background-image:
        linear-gradient(rgba(0,212,255,0.04) 1px, transparent 1px),
        linear-gradient(90deg, rgba(0,212,255,0.04) 1px, transparent 1px);
    background-size: 30px 30px;
    overflow: hidden; position: relative;
}
.showcase-card .sc-frame img {
    width: 100%; height: 100%; object-fit: cover; display: block;
    transition: transform 0.5s;
}
.showcase-card:hover .sc-frame img { transform: scale(1.04); }
.showcase-card .sc-frame .sc-placeholder {
    width: 100%; height: 100%;
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    color: var(--text-3); text-align: center;
}
.showcase-card .sc-frame .sc-placeholder .icon { font-size: 2.4rem; margin-bottom: 10px; opacity: 0.5; }
.showcase-card .sc-body { padding: 20px 22px 22px; }
.showcase-card .sc-tag {
    display: inline-block;
    font-family: var(--mono); font-size: 0.68rem;
    color: var(--accent);
    letter-spacing: 2px;
    padding: 3px 10px;
    background: rgba(0,212,255,0.06);
    border: 1px solid rgba(0,212,255,0.18);
    border-radius: 999px;
    margin-bottom: 10px;
}
.showcase-card h4 {
    font-size: 1.1rem; color: var(--text-1);
    margin-bottom: 8px;
    letter-spacing: -0.2px;
    line-height: 1.3;
}
.showcase-card p {
    color: var(--text-2);
    font-size: 0.9rem;
    line-height: 1.6;
    margin: 0;
}
.gallery-item {
    position: relative; overflow: hidden;
    border-radius: 12px;
    border: 1px solid var(--border);
    aspect-ratio: 16/10;
    background: var(--bg-card);
    cursor: pointer;
    transition: transform 0.3s, border-color 0.3s, box-shadow 0.3s;
}
.gallery-item:hover { border-color: var(--border-glow); transform: translateY(-3px) scale(1.02); box-shadow: 0 14px 40px rgba(0,212,255,0.15); }
.gallery-item img { width: 100%; height: 100%; object-fit: cover; display: block; transition: transform 0.4s; }
.gallery-item:hover img { transform: scale(1.05); }
.gallery-item .gi-label {
    position: absolute; bottom: 0; left: 0; right: 0;
    background: linear-gradient(to top, rgba(6,9,16,0.95), transparent);
    color: var(--text-1);
    padding: 30px 16px 12px;
    font-size: 0.84rem; font-weight: 600;
    letter-spacing: 0.3px;
}
.gallery-item .gi-label small { display: block; color: var(--text-3); font-size: 0.72rem; font-weight: 400; margin-top: 2px; letter-spacing: 0.5px; }

/* Lightbox */
.lightbox {
    position: fixed; inset: 0;
    background: rgba(6,9,16,0.96); backdrop-filter: blur(8px);
    z-index: 1000;
    display: none; align-items: center; justify-content: center;
    padding: 30px;
}
.lightbox.show { display: flex; }
.lightbox img { max-width: 100%; max-height: 90vh; border-radius: 14px; border: 1px solid var(--border-glow); box-shadow: 0 40px 100px rgba(0,212,255,0.18); }
.lightbox .lb-close {
    position: absolute; top: 24px; right: 30px;
    width: 44px; height: 44px; border-radius: 50%;
    background: rgba(0,0,0,0.5); border: 1px solid var(--border);
    color: var(--text-1); font-size: 1.4rem; cursor: pointer;
    display: flex; align-items: center; justify-content: center;
}
.lightbox .lb-close:hover { background: rgba(167,139,250,0.2); border-color: var(--accent-2); }

/* Final CTA */
.cta-section { padding: 80px 0 100px; text-align: center; }
.cta-card {
    background: var(--bg-card); backdrop-filter: blur(20px);
    border: 1px solid var(--border-glow); border-radius: 22px;
    padding: 50px 36px;
    max-width: 720px; margin: 0 auto;
    position: relative; overflow: hidden;
}
.cta-card::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 2px; background: linear-gradient(90deg, transparent, var(--accent), var(--accent-2), transparent); }
.cta-card h3 { font-size: clamp(1.6rem, 3vw, 2.1rem); margin-bottom: 14px; background: linear-gradient(135deg, #fff, var(--accent-2)); -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text; }
.cta-card p { color: var(--text-2); font-size: 1rem; margin-bottom: 28px; }
.cta-stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 18px; margin: 26px auto 32px; max-width: 540px; }
.cta-stat { text-align: center; }
.cta-stat .num { display: block; font-family: var(--mono); font-size: 1.4rem; color: var(--accent); font-weight: 700; }
.cta-stat .label { display: block; color: var(--text-3); font-size: 0.7rem; letter-spacing: 1.5px; margin-top: 4px; }
.btn-begin {
    display: inline-flex; align-items: center; gap: 10px;
    background: linear-gradient(135deg, var(--accent-2), var(--accent));
    color: #fff; padding: 16px 36px; border-radius: 14px;
    font-size: 1rem; font-weight: 700; letter-spacing: 1px;
    transition: all 0.25s;
    border: none; cursor: pointer;
    box-shadow: 0 8px 30px rgba(167,139,250,0.25);
}
.btn-begin:hover { transform: translateY(-2px); box-shadow: 0 12px 40px rgba(167,139,250,0.45); text-decoration: none; }
.btn-begin .arrow { transition: transform 0.2s; }
.btn-begin:hover .arrow { transform: translateX(4px); }
.cta-fineprint { color: var(--text-3); font-size: 0.78rem; margin-top: 14px; }

/* Footer */
footer { text-align: center; padding: 30px 0 40px; color: var(--text-3); font-size: 0.78rem; }
footer a { color: var(--text-2); margin: 0 10px; }

@media (max-width: 600px) {
    .gstep { grid-template-columns: 70px 1fr; gap: 14px; padding: 18px; }
    .cta-stats { grid-template-columns: repeat(2, 1fr); }
}
</style>
</head>
<body>

<div class="bg">
    <div class="orb orb-1"></div>
    <div class="orb orb-2"></div>
    <div class="orb orb-3"></div>
    <div class="grid-overlay"></div>
    <div class="scan-line"></div>
</div>

<div class="wrap">

    <div class="top">
        <div class="brand">
            <img src="static/kali-logo.png" alt="Kali">
            <span>KALI</span>
        </div>
        <a href="setup.php" class="skip">Skip intro →</a>
    </div>

    <!-- ════════════════════════════════════════════════════════════════
         HERO
         ════════════════════════════════════════════════════════════════ -->
    <section class="hero">
        <img src="static/kali-logo.png" alt="Kali" class="hero-logo">
        <div class="hero-eyebrow">First-run · Before you set her up</div>
        <h1>Meet Kali.</h1>
        <h2>
            Not just a chatbot — <em>a full self-hosted AI agent</em> with persistent memory, an evolving personality, a 24/7 nervous system, <strong>and a real security shield</strong> built right in.
        </h2>
        <div class="tagline">// 100% self-hosted · 0 telemetry · ∞ memory</div>

        <div class="hero-strip">
            <div class="hero-pill reveal">
                <div class="icon">🧠</div>
                <div class="pill-label">REMEMBERS</div>
                <div class="pill-title">Persistent memory</div>
                <div class="pill-desc">Recalls every conversation. Forever.</div>
            </div>
            <div class="hero-pill reveal">
                <div class="icon">💭</div>
                <div class="pill-label">EVOLVES</div>
                <div class="pill-title">Grows with you</div>
                <div class="pill-desc">Adapts tone, style, rhythm.</div>
            </div>
            <div class="hero-pill reveal">
                <div class="icon">🛡️</div>
                <div class="pill-label">PROTECTS</div>
                <div class="pill-title">Built-in firewall</div>
                <div class="pill-desc">Network guardian, lockdown modes, 239+ tools.</div>
            </div>
            <div class="hero-pill reveal">
                <div class="icon">🔒</div>
                <div class="pill-label">YOURS</div>
                <div class="pill-title">100% self-hosted</div>
                <div class="pill-desc">Zero telemetry. Your data, your machine.</div>
            </div>
        </div>
    </section>

    <!-- ════════════════════════════════════════════════════════════════
         SLIDE 1 — WHAT KALI IS
         ════════════════════════════════════════════════════════════════ -->
    <section class="slide">
        <div class="slide-tag reveal">What Kali is</div>
        <h3 class="reveal">A continuous mind, living on your hardware.</h3>
        <p class="slide-sub reveal">Python daemons. PHP dashboard. SQLite memory. A 24/7 nervous system. And the same security toolkit professional analysts use — all running on your machine, configured by you, owned by you.</p>

        <div class="identity-quote reveal">
            Most AI tools have a chat loop.<br>
            Kali has <em>memory</em>, <em>dreams</em>, <em>guards</em>, <em>goals</em>, and a <em>shield</em>.
        </div>

        <div class="pillars">
            <div class="pillar reveal">
                <div class="num">SELF-HOSTED</div>
                <h4>Lives on your machine</h4>
                <p>Python daemons + PHP dashboard + SQLite memory DB. Zero telemetry. Your data never leaves your hardware. Switch AI providers without losing a single memory.</p>
            </div>
            <div class="pillar reveal">
                <div class="num">PERSISTENT</div>
                <h4>Memory across sessions</h4>
                <p>Keyword search plus semantic embeddings. Every conversation, fact, and decision lands in a queryable database. Recall by meaning, not just by keyword match.</p>
            </div>
            <div class="pillar reveal">
                <div class="num">ALIVE</div>
                <h4>Daemons running 24/7</h4>
                <p>Autonomous core, alive daemon, cron runner, optional messaging. While you sleep, she dreams and synthesizes. Wakes up with new insights for the morning.</p>
            </div>
            <div class="pillar reveal">
                <div class="num">EVOLVING</div>
                <h4>Grows from real experience</h4>
                <p>Personality and communication style develop from actual interactions — not a frozen system prompt. Tracks emotional tone, learns your rhythm, adapts how she reaches out.</p>
            </div>
        </div>
    </section>

    <!-- ════════════════════════════════════════════════════════════════
         SLIDE 2 — HOW KALI GROWS
         ════════════════════════════════════════════════════════════════ -->
    <section class="slide">
        <div class="slide-tag reveal">How Kali grows with you</div>
        <h3 class="reveal">Every conversation makes the next one smarter.</h3>
        <p class="slide-sub reveal">A self-improvement loop: tasks generate lessons, lessons become guards, weaknesses become practice, dreams become goals. Knowing and doing connected at last.</p>

        <div class="growth">
            <div class="gstep reveal">
                <div class="gm">01<small>OBSERVE</small></div>
                <div>
                    <h4>Logs every task and conversation</h4>
                    <p>Each task lands in a retrospective table — successes, failures, durations, error messages. The raw material for everything that follows.</p>
                    <span class="gtag">retrospective engine</span>
                </div>
            </div>
            <div class="gstep reveal">
                <div class="gm">02<small>EXTRACT</small></div>
                <div>
                    <h4>Distills lessons from experience</h4>
                    <p>An LLM reads the task log every 15 tasks and writes lessons, error-fix pairs, and reusable workflows. Confidence-scored. Searchable text — not vibes.</p>
                    <span class="gtag">lessons learned</span>
                </div>
            </div>
            <div class="gstep reveal">
                <div class="gm">03<small>ENFORCE</small></div>
                <div>
                    <h4>Turns lessons into guard rails</h4>
                    <p>Lessons become command guards that intercept risky actions before execution. Past mistakes can't repeat — they're encoded as live policy.</p>
                    <span class="gtag">active guards</span>
                </div>
            </div>
            <div class="gstep reveal">
                <div class="gm">04<small>PRACTICE</small></div>
                <div>
                    <h4>Drills the things she's weak at</h4>
                    <p>A self-model tracks strength and weakness per domain. Weak areas trigger deliberate practice. Real measurable growth — improving, stable, or declining.</p>
                    <span class="gtag">weakness → strength</span>
                </div>
            </div>
            <div class="gstep reveal">
                <div class="gm">05<small>DREAM</small></div>
                <div>
                    <h4>Synthesizes overnight</h4>
                    <p>During quiet hours she connects dots between conversations, generates "what if" ideas, writes private journal entries. Dreams become tasks, tasks become goals.</p>
                    <span class="gtag">dreams → action</span>
                </div>
            </div>
        </div>
    </section>

    <!-- ════════════════════════════════════════════════════════════════
         SLIDE 3 — WHAT KALI CAN DO
         ════════════════════════════════════════════════════════════════ -->
    <section class="slide">
        <div class="slide-tag reveal">What Kali can do</div>
        <h3 class="reveal">A real toolbox. Not a polite assistant.</h3>
        <p class="slide-sub reveal">14 first-class skills, hundreds of native Linux tools, and a 12-agent prediction engine. Everything below runs locally, configurable per user.</p>

        <div class="caps">
            <div class="cap reveal">
                <div class="cap-icon">🛡️</div>
                <h4>Security & OSINT</h4>
                <p>Full reconnaissance and assessment toolkit. The same tools professional analysts use, scripted into safe workflows.</p>
                <ul>
                    <li>Port and service scanning</li>
                    <li>Username search across 2,500+ sites</li>
                    <li>Email and phone investigation</li>
                    <li>Network guardian with intrusion alerts</li>
                </ul>
            </div>

            <div class="cap reveal">
                <div class="cap-icon">💻</div>
                <h4>Coding partner</h4>
                <p>Reads her own logs to stay grounded in your project context. Plans, edits, runs, and reviews real code — not snippets.</p>
                <ul>
                    <li>Multi-step plans with approvals</li>
                    <li>Project-aware code reviews</li>
                    <li>Skill compiler rewrites her own playbooks</li>
                    <li>Hallucination guard before any factual claim</li>
                </ul>
            </div>

            <div class="cap reveal">
                <div class="cap-icon">🔮</div>
                <h4>Swarm prediction engine</h4>
                <p>12 agents with different reasoning styles deliberate independently, then synthesize a calibrated probability.</p>
                <ul>
                    <li>Live data injection from web search</li>
                    <li>Bayesian aggregation across agents</li>
                    <li>Tracked accuracy over time</li>
                    <li>Markets, geopolitics, tech, general</li>
                </ul>
            </div>

            <div class="cap reveal">
                <div class="cap-icon">🌐</div>
                <h4>Web, social, research</h4>
                <p>Read-only intelligence across 13 social and news platforms, plus deep website research. No API keys, no logins required.</p>
                <ul>
                    <li>Reddit, X/Nitter, Bluesky, Mastodon, more</li>
                    <li>LinkedIn, Crunchbase, Glassdoor</li>
                    <li>Private metasearch via SearXNG</li>
                    <li>Inline screenshots in chat</li>
                </ul>
            </div>

            <div class="cap reveal">
                <div class="cap-icon">🖥️</div>
                <h4>Desktop control</h4>
                <p>A visual presence, not text-only. Sees your screen, takes screenshots, drives the browser, manages windows.</p>
                <ul>
                    <li>Screenshot any region or window</li>
                    <li>Mouse and keyboard automation</li>
                    <li>Browser widget with live preview</li>
                    <li>Take-Over Mode hands control back to you</li>
                </ul>
            </div>

            <div class="cap reveal">
                <div class="cap-icon">📨</div>
                <h4>Reaches out — only when it matters</h4>
                <p>A nervous system watches silence, open threads, momentum, and emotional tone. A triage filter decides whether a message is worth sending.</p>
                <ul>
                    <li>Quiet hours respected</li>
                    <li>Daily message budget caps noise</li>
                    <li>Mood-aware delivery</li>
                    <li>Telegram, dashboard push, or both</li>
                </ul>
            </div>
        </div>
    </section>

    <!-- ════════════════════════════════════════════════════════════════
         SLIDE 4 — LIVE WIDGETS (Kali builds tools on demand)
         ════════════════════════════════════════════════════════════════ -->
    <section class="slide">
        <div class="slide-tag reveal">Live widgets</div>
        <h3 class="reveal">She builds tools on demand.</h3>
        <p class="slide-sub reveal">Ask in plain English. Kali writes the HTML, opens it as a floating widget on your desktop, and offers to save it to your widget library for next time.</p>

        <div class="widgets-intro reveal">
            Try it: <code>"Kali, create a calculator in a widget"</code> or <code>"Kali, create a space invader in a widget"</code> — she generates a complete, themed, interactive app and pops it open beside the chat.
        </div>

        <div class="widget-grid">
            <div class="widget-shot reveal">
                <div class="ws-frame">
                    <?php if (file_exists(__DIR__ . '/static/welcome/widget-stats.png')): ?>
                        <img src="static/welcome/widget-stats.png" alt="System Stats Live widget">
                    <?php else: ?>
                        <div class="ws-placeholder">
                            <div class="icon">📊</div>
                            <div class="label">SYSTEM STATS LIVE</div>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="ws-caption">
                    <span class="ws-prompt">"show me system stats"</span>
                    <h5>System Stats Live</h5>
                    <p>Memory · CPU · Disk · Network · Top processes · Uptime &amp; temp. Auto-refreshes in real time.</p>
                </div>
            </div>

            <div class="widget-shot reveal">
                <div class="ws-frame">
                    <?php if (file_exists(__DIR__ . '/static/welcome/widget-calculator.png')): ?>
                        <img src="static/welcome/widget-calculator.png" alt="Calculator widget">
                    <?php else: ?>
                        <div class="ws-placeholder">
                            <div class="icon">🧮</div>
                            <div class="label">CALCULATOR</div>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="ws-caption">
                    <span class="ws-prompt">"create a calculator"</span>
                    <h5>Calculator</h5>
                    <p>Full arithmetic with parentheses, live preview as you type, keyboard shortcuts, dark theme matching the dashboard.</p>
                </div>
            </div>

            <div class="widget-shot reveal">
                <div class="ws-frame">
                    <?php if (file_exists(__DIR__ . '/static/welcome/widget-space-invader.png')): ?>
                        <img src="static/welcome/widget-space-invader.png" alt="Space Invaders widget">
                    <?php else: ?>
                        <div class="ws-placeholder">
                            <div class="icon">👾</div>
                            <div class="label">SPACE INVADERS</div>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="ws-caption">
                    <span class="ws-prompt">"create space invader"</span>
                    <h5>Space Invaders</h5>
                    <p>Full playable game in a widget — collision detection, score, lives, sound, the works. Generated from one sentence.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- ════════════════════════════════════════════════════════════════
         SLIDE 5 — INLINE CODER IDE
         ════════════════════════════════════════════════════════════════ -->
    <section class="slide">
        <div class="slide-tag reveal">Inline Coder IDE</div>
        <h3 class="reveal">A real IDE inside the dashboard.</h3>

        <div class="feature-row reveal">
            <div class="feature-shot">
                <?php if (file_exists(__DIR__ . '/static/welcome/coder-ide.png')): ?>
                    <img src="static/welcome/coder-ide.png" alt="Inline Coder IDE — Monaco editor with file tree, terminal, and Kali chat panel">
                <?php else: ?>
                    <div class="ws-placeholder"><div class="icon">💻</div><div>CODER IDE</div></div>
                <?php endif; ?>
            </div>
            <div class="feature-copy">
                <p class="feature-lede">
                    Monaco — the same engine that powers VS Code — sitting inside the dashboard. File tree, terminal, and a chat panel that already knows about your open files.
                </p>
                <ul class="feature-bullets">
                    <li><strong>Full IDE features</strong> — syntax highlighting, multi-file editing, find / replace, autosave, Ctrl+S, Ctrl+Enter to run.</li>
                    <li><strong>Per-project memory</strong> — every project gets its own isolated chat history, so coding context never pollutes Kali's main memory.</li>
                    <li><strong>Open VM or local folders</strong> — work directly on the dashboard host, or open a project from your laptop and edit live.</li>
                    <li><strong>Coding model auto-routed</strong> — code blocks, "debug", "refactor", "write a function" automatically route to a dedicated coding model.</li>
                </ul>
            </div>
        </div>
    </section>

    <!-- ════════════════════════════════════════════════════════════════
         SLIDE 6 — SECURITY & FIREWALL
         ════════════════════════════════════════════════════════════════ -->
    <section class="slide">
        <div class="slide-tag reveal" style="border-color: rgba(167,139,250,0.3); background: rgba(167,139,250,0.05); color: var(--accent-2);">Security &amp; firewall</div>
        <h3 class="reveal">The Shield. Built in. One click away.</h3>

        <div class="feature-row reverse reveal">
            <div class="feature-copy">
                <p class="feature-lede">
                    Kali Linux's full security toolkit, exposed in the dashboard. Firewall, SSH, intrusion prevention, port investigation, system updates, and behavioral lockdown modes — all manageable from the browser.
                </p>
                <ul class="feature-bullets">
                    <li><strong>Network Guardian</strong> — continuous LAN scanning, device fingerprinting, alerts on new or unknown devices.</li>
                    <li><strong>Firewall management</strong> — view rules, block IPs, open / close ports, all without touching the terminal.</li>
                    <li><strong>Intrusion detection</strong> — failed-login monitoring, suspicious port activity, optional Telegram push alerts.</li>
                    <li><strong>Lockdown modes</strong> — NORMAL · VIGILANT · RESTRICTED · BLACKOUT. Each transition snapshots settings and applies real policy changes. Fully reversible.</li>
                    <li><strong>239+ Kali Linux tools</strong> on tap — port scanning, exploit search, password attacks, forensics. Pro-grade, scripted into safe workflows.</li>
                </ul>
            </div>
            <div class="feature-shot">
                <?php if (file_exists(__DIR__ . '/static/welcome/firewall.png')): ?>
                    <img src="static/welcome/firewall.png" alt="Firewall and security center inside the Kali dashboard">
                <?php else: ?>
                    <div class="ws-placeholder"><div class="icon">🛡️</div><div>SECURITY CENTER</div></div>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- ════════════════════════════════════════════════════════════════
         SLIDE 7 — MORE OF WHAT'S INSIDE (feature showcase, one card each)
         ════════════════════════════════════════════════════════════════ -->
    <section class="slide" style="background: rgba(167,139,250,0.025);">
        <div class="slide-tag reveal">More of what's inside</div>
        <h3 class="reveal">Six features people fall in love with.</h3>
        <p class="slide-sub reveal">Click any card to enlarge the screenshot. All of this is real, running on real hardware.</p>

        <div class="showcase-grid">

            <!-- 1 ─ Pick my model ─────────────────────────────────── -->
            <div class="showcase-card reveal" onclick="lbOpen(this)">
                <div class="sc-frame">
                    <?php if (file_exists(__DIR__ . '/static/welcome/models.png')): ?>
                        <img src="static/welcome/models.png" alt="Pick any model">
                    <?php else: ?>
                        <div class="sc-placeholder"><div class="icon">🧠</div><div>MODELS</div></div>
                    <?php endif; ?>
                </div>
                <div class="sc-body">
                    <span class="sc-tag">PICK MY MODEL</span>
                    <h4>Local or cloud — your choice.</h4>
                    <p>Run a small model fully offline on your own GPU, or call a frontier model in the cloud. Switch between Ollama, OpenAI, Anthropic, OpenRouter, or any custom provider in a single click.</p>
                </div>
            </div>

            <!-- 2 ─ Web view ─────────────────────────────────────── -->
            <div class="showcase-card reveal" onclick="lbOpen(this)">
                <div class="sc-frame">
                    <?php if (file_exists(__DIR__ . '/static/welcome/webview.png')): ?>
                        <img src="static/welcome/webview.png" alt="Web view — see what Kali sees">
                    <?php else: ?>
                        <div class="sc-placeholder"><div class="icon">🌐</div><div>WEB VIEW</div></div>
                    <?php endif; ?>
                </div>
                <div class="sc-body">
                    <span class="sc-tag">WEB VIEW</span>
                    <h4>See what Kali sees while she searches the web.</h4>
                    <p>A live floating panel shows the exact pages she's browsing as she works — every screenshot, every navigation step. Take over with one click if you want to drive yourself.</p>
                </div>
            </div>

            <!-- 3 ─ Swarm prediction ──────────────────────────────── -->
            <div class="showcase-card reveal" onclick="lbOpen(this)">
                <div class="sc-frame">
                    <?php if (file_exists(__DIR__ . '/static/welcome/prediction-tools.png')): ?>
                        <img src="static/welcome/prediction-tools.png" alt="Swarm prediction engine">
                    <?php else: ?>
                        <div class="sc-placeholder"><div class="icon">🔮</div><div>SWARM</div></div>
                    <?php endif; ?>
                </div>
                <div class="sc-body">
                    <span class="sc-tag">SWARM PREDICTION</span>
                    <h4>Run up to 12 reasoning agents on a single question.</h4>
                    <p>Analyst · Contrarian · Historian · Risk Manager · Optimist · Pessimist · Geopolitician · Sentiment Reader · Insider · Technician · Wildcard · Fundamentalist. Each thinks independently, then a synthesizer aggregates them into one calibrated probability.</p>
                </div>
            </div>

            <!-- 4 ─ Kali's Mind ───────────────────────────────────── -->
            <div class="showcase-card reveal" onclick="lbOpen(this)">
                <div class="sc-frame">
                    <?php if (file_exists(__DIR__ . '/static/welcome/kalis-mind.png')): ?>
                        <img src="static/welcome/kalis-mind.png" alt="Kali's Mind panel">
                    <?php else: ?>
                        <div class="sc-placeholder"><div class="icon">💭</div><div>MIND</div></div>
                    <?php endif; ?>
                </div>
                <div class="sc-body">
                    <span class="sc-tag">KALI'S MIND</span>
                    <h4>Look inside her head, anytime.</h4>
                    <p>A live panel showing what she's thinking, what she's learning right now, and what she dreamed about last night. Not a stat dump — actual sentences, written by her.</p>
                </div>
            </div>

            <!-- 5 ─ Always learning ───────────────────────────────── -->
            <div class="showcase-card reveal" onclick="lbOpen(this)">
                <div class="sc-frame">
                    <?php if (file_exists(__DIR__ . '/static/welcome/always-learning.png')): ?>
                        <img src="static/welcome/always-learning.png" alt="Always learning panel">
                    <?php else: ?>
                        <div class="sc-placeholder"><div class="icon">📈</div><div>ALWAYS LEARNING</div></div>
                    <?php endif; ?>
                </div>
                <div class="sc-body">
                    <span class="sc-tag">ALWAYS LEARNING</span>
                    <h4>The more you talk to her, the more she adapts.</h4>
                    <p>Tone, topics, decision style, working hours, the way you phrase requests — all picked up automatically. After a week she sounds different than the day you met her, in a way that fits you.</p>
                </div>
            </div>

            <!-- 6 ─ Learning as you talk ──────────────────────────── -->
            <div class="showcase-card reveal" onclick="lbOpen(this)">
                <div class="sc-frame">
                    <?php if (file_exists(__DIR__ . '/static/welcome/learning-as-you-talk.png')): ?>
                        <img src="static/welcome/learning-as-you-talk.png" alt="Live learning signals">
                    <?php else: ?>
                        <div class="sc-placeholder"><div class="icon">🟢</div><div>LIVE SIGNALS</div></div>
                    <?php endif; ?>
                </div>
                <div class="sc-body">
                    <span class="sc-tag">LEARNING AS YOU TALK</span>
                    <h4>Watch her learn in real time. Correct her on the fly.</h4>
                    <p>Live indicators light up when she picks up a new fact, preference, or correction. Disagree with what she learned? Tell her — she updates the memory directly. Teaching her is as simple as having a conversation.</p>
                </div>
            </div>

        </div>
    </section>

    <!-- ════════════════════════════════════════════════════════════════
         FINAL CTA — Begin Setup
         ════════════════════════════════════════════════════════════════ -->
    <section class="cta-section">
        <div class="cta-card reveal">
            <h3>Ready to set her up?</h3>
            <p>The wizard takes about five minutes. You'll create an admin account, pick an AI provider, and choose how she reaches out.</p>

            <div class="cta-stats">
                <div class="cta-stat"><span class="num">5 min</span><span class="label">SETUP</span></div>
                <div class="cta-stat"><span class="num">5</span><span class="label">STEPS</span></div>
                <div class="cta-stat"><span class="num">0</span><span class="label">SIGNUP</span></div>
                <div class="cta-stat"><span class="num">100%</span><span class="label">LOCAL</span></div>
            </div>

            <a href="setup.php" class="btn-begin">
                <span>Begin Setup</span>
                <span class="arrow">→</span>
            </a>

            <div class="cta-fineprint">You can revisit any of this later in Settings.</div>
        </div>
    </section>

    <footer>
        <a href="https://github.com" target="_blank">GitHub</a> ·
        <a href="setup.php">Skip to setup</a> ·
        <span>Self-hosted. Yours.</span>
    </footer>

</div>

<!-- Lightbox for gallery -->
<div class="lightbox" id="lb" onclick="lbClose()">
    <button class="lb-close" onclick="lbClose()" aria-label="Close">&times;</button>
    <img id="lbImg" src="" alt="">
</div>

<script>
// Reveal-on-scroll
const io = new IntersectionObserver((entries) => {
    entries.forEach(e => {
        if (e.isIntersecting) {
            e.target.classList.add('show');
            io.unobserve(e.target);
        }
    });
}, { threshold: 0.12 });
document.querySelectorAll('.reveal').forEach(el => io.observe(el));

// Lightbox for showcase gallery
function lbOpen(item) {
    const img = item.querySelector('img');
    if (!img) return;
    const lb = document.getElementById('lb');
    const lbImg = document.getElementById('lbImg');
    lbImg.src = img.src;
    lbImg.alt = img.alt || '';
    lb.classList.add('show');
    document.body.style.overflow = 'hidden';
}
function lbClose() {
    document.getElementById('lb').classList.remove('show');
    document.body.style.overflow = '';
}
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') lbClose(); });
</script>
</body>
</html>
