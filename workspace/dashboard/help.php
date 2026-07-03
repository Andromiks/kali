<?php
require_once 'config.php';
require_once 'includes/db.php';
requireLogin();
$page_title = '❓ Help Center';
include 'includes/header.php';
?>

<style>
.help-hero {
    padding: 36px 32px;
    background: linear-gradient(135deg, rgba(0, 212, 255, 0.06), rgba(167, 139, 250, 0.06));
    border: 1px solid rgba(0, 212, 255, 0.2);
    border-radius: 16px;
    margin-bottom: 24px;
    text-align: center;
}
.help-hero h1 {
    font-size: 1.8rem;
    margin: 0 0 8px;
    background: linear-gradient(135deg, #00d4ff, #a78bfa);
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
    background-clip: text;
}
.help-hero p { color: var(--text-muted); font-size: 0.95rem; max-width: 600px; margin: 0 auto; line-height: 1.6; }
.help-search {
    margin: 22px auto 0;
    max-width: 500px;
    position: relative;
}
.help-search input {
    width: 100%;
    padding: 12px 16px 12px 42px;
    background: rgba(0, 0, 0, 0.4);
    border: 1px solid rgba(0, 212, 255, 0.2);
    border-radius: 10px;
    color: #e2e8f0;
    font-size: 0.9rem;
}
.help-search input:focus {
    outline: none;
    border-color: var(--accent);
    box-shadow: 0 0 0 3px rgba(0, 212, 255, 0.1);
}
.help-search-icon { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: var(--text-muted); }

.help-quick-cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 14px;
    margin-bottom: 32px;
}
.help-quick-card {
    padding: 18px 20px;
    background: rgba(15, 18, 30, 0.6);
    border: 1px solid rgba(255, 255, 255, 0.08);
    border-radius: 12px;
    cursor: pointer;
    transition: all .2s;
    text-decoration: none;
    color: inherit;
    display: block;
}
.help-quick-card:hover {
    border-color: var(--accent);
    transform: translateY(-2px);
    box-shadow: 0 8px 24px rgba(0, 212, 255, 0.08);
}
.help-quick-card-icon { font-size: 1.6rem; margin-bottom: 8px; }
.help-quick-card-title { font-weight: 600; color: #e2e8f0; margin-bottom: 4px; font-size: 0.95rem; }
.help-quick-card-desc { font-size: 0.82rem; color: var(--text-muted); line-height: 1.5; }

.help-section {
    background: rgba(15, 18, 30, 0.6);
    border: 1px solid rgba(255, 255, 255, 0.08);
    border-radius: 14px;
    margin-bottom: 18px;
    overflow: hidden;
}
.help-section-header {
    padding: 16px 22px;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: space-between;
    user-select: none;
    transition: background .15s;
}
.help-section-header:hover { background: rgba(0, 212, 255, 0.04); }
.help-section-title {
    font-size: 1.05rem;
    font-weight: 600;
    color: #e2e8f0;
    display: flex;
    align-items: center;
    gap: 10px;
}
.help-section-title-icon { font-size: 1.3rem; }
.help-section-toggle { color: var(--text-muted); font-size: 0.85rem; transition: transform .2s; }
.help-section.open .help-section-toggle { transform: rotate(90deg); }
.help-section-body {
    display: none;
    padding: 4px 22px 22px;
    border-top: 1px solid rgba(255, 255, 255, 0.05);
    line-height: 1.7;
    color: #cbd5e1;
}
.help-section.open .help-section-body { display: block; }
.help-section-body h3 {
    font-size: 0.95rem;
    color: #e2e8f0;
    margin: 18px 0 6px;
    font-weight: 600;
}
.help-section-body p { margin: 0 0 12px; font-size: 0.9rem; }
.help-section-body ul, .help-section-body ol { margin: 6px 0 12px 22px; padding: 0; font-size: 0.9rem; }
.help-section-body li { margin-bottom: 6px; }
.help-section-body code {
    background: rgba(255, 255, 255, 0.06);
    padding: 1px 6px;
    border-radius: 4px;
    font-family: 'JetBrains Mono', ui-monospace, monospace;
    font-size: 0.82rem;
    color: #c4b5fd;
}
.help-section-body pre {
    margin: 8px 0;
    padding: 12px 14px;
    background: rgba(0, 0, 0, 0.4);
    border-radius: 8px;
    font-family: 'JetBrains Mono', ui-monospace, monospace;
    font-size: 0.78rem;
    color: #94a3b8;
    overflow-x: auto;
}
.help-section-body a { color: #00d4ff; text-decoration: none; }
.help-section-body a:hover { text-decoration: underline; }
.help-tip {
    margin: 12px 0;
    padding: 10px 14px;
    background: rgba(0, 212, 255, 0.05);
    border-left: 3px solid var(--accent);
    border-radius: 4px;
    font-size: 0.85rem;
    color: #cbd5e1;
}
.help-warn {
    margin: 12px 0;
    padding: 10px 14px;
    background: rgba(255, 193, 7, 0.06);
    border-left: 3px solid #ffc107;
    border-radius: 4px;
    font-size: 0.85rem;
    color: #fde68a;
}
.help-section.hidden { display: none; }
</style>

<div class="help-hero">
    <h1>How can we help?</h1>
    <p>Everything you need to know to get the most out of Kali. Click any topic below, or search to jump straight to an answer.</p>
    <div class="help-search">
        <span class="help-search-icon">🔍</span>
        <input type="text" id="helpSearch" placeholder="Search help (type any word)…" autofocus>
    </div>
</div>

<!-- Quick links — most-asked topics -->
<div class="help-quick-cards">
    <a class="help-quick-card" href="#getting-started">
        <div class="help-quick-card-icon">🚀</div>
        <div class="help-quick-card-title">Getting started</div>
        <div class="help-quick-card-desc">First conversation, picking a model, basic chat.</div>
    </a>
    <a class="help-quick-card" href="#chat">
        <div class="help-quick-card-icon">💬</div>
        <div class="help-quick-card-title">Talking to Kali</div>
        <div class="help-quick-card-desc">Sessions, projects, tools, swarm prediction, voice.</div>
    </a>
    <a class="help-quick-card" href="#settings">
        <div class="help-quick-card-icon">⚙️</div>
        <div class="help-quick-card-title">Settings</div>
        <div class="help-quick-card-desc">AI providers, messaging, voice, personality, security.</div>
    </a>
    <a class="help-quick-card" href="#privacy">
        <div class="help-quick-card-icon">🔒</div>
        <div class="help-quick-card-title">Privacy &amp; data</div>
        <div class="help-quick-card-desc">Where Kali stores data. Self-hosted means yours alone.</div>
    </a>
    <a class="help-quick-card" href="#troubleshooting">
        <div class="help-quick-card-icon">🛠️</div>
        <div class="help-quick-card-title">Troubleshooting</div>
        <div class="help-quick-card-desc">Forgot password, can't connect, model not loading.</div>
    </a>
    <a class="help-quick-card" href="#advanced">
        <div class="help-quick-card-icon">🧠</div>
        <div class="help-quick-card-title">Advanced</div>
        <div class="help-quick-card-desc">Telegram bots, Ollama Cloud, custom widgets, skills.</div>
    </a>
    <a class="help-quick-card" href="#about">
        <div class="help-quick-card-icon">⚔️</div>
        <div class="help-quick-card-title">About Kali</div>
        <div class="help-quick-card-desc">Origin, lineage, author, how to verify your install.</div>
    </a>
</div>

<!-- Detailed sections -->

<div class="help-section open" id="getting-started">
    <div class="help-section-header" onclick="this.parentElement.classList.toggle('open')">
        <div class="help-section-title"><span class="help-section-title-icon">🚀</span> Getting started</div>
        <div class="help-section-toggle">▶</div>
    </div>
    <div class="help-section-body">
        <h3>What is Kali?</h3>
        <p>Kali is your self-hosted AI companion. She runs entirely on your own machine, remembers conversations, learns from how you talk to her, and can do real work — research, code, send messages, watch your network. No data leaves your machine unless you explicitly tell her to use a cloud provider.</p>

        <h3>Your first conversation</h3>
        <ol>
            <li>Click <strong>💬 Chat</strong> in the top navigation.</li>
            <li>Type something in the message box at the bottom — anything. <em>"Hi"</em> works.</li>
            <li>Hit Enter. Kali replies.</li>
        </ol>

        <h3>Picking a model</h3>
        <p>The pill in the top-left of every page shows your active model. Click it to switch. You'll see three tabs:</p>
        <ul>
            <li><strong>💻 Local</strong> — models running on this machine (via Ollama). Fast, private, free.</li>
            <li><strong>🖥 Host PC</strong> — models on another machine you've configured (e.g. a desktop with a GPU).</li>
            <li><strong>☁ Cloud</strong> — models hosted by Ollama Cloud (no GPU needed; requires a free API key).</li>
        </ul>
        <div class="help-tip">If you don't have any models yet, install <a href="https://ollama.com/download" target="_blank">Ollama</a> and run <code>ollama pull llama3.2</code> in a terminal. Settings → AI Providers will pick it up.</div>

        <h3>What can I ask her?</h3>
        <p>Anything you'd ask a smart, curious assistant. She can:</p>
        <ul>
            <li>Have a real conversation with memory across sessions</li>
            <li>Search the web (using SearXNG by default — see Settings → Search & Web)</li>
            <li>Read websites and summarize them</li>
            <li>Run shell commands on this machine (carefully — see Privacy &amp; Data)</li>
            <li>Send you Telegram messages when you're away (after you set it up)</li>
            <li>Generate images via ComfyUI (if you have it installed)</li>
            <li>Predict outcomes via Swarm — multi-agent reasoning across 13 domains</li>
        </ul>
    </div>
</div>

<div class="help-section" id="chat">
    <div class="help-section-header" onclick="this.parentElement.classList.toggle('open')">
        <div class="help-section-title"><span class="help-section-title-icon">💬</span> Talking to Kali</div>
        <div class="help-section-toggle">▶</div>
    </div>
    <div class="help-section-body">
        <h3>Sessions and projects</h3>
        <p>Every conversation is a <strong>session</strong>. Sessions live in the right panel under <strong>Sessions</strong>. You can:</p>
        <ul>
            <li>Click <strong>+ New Session</strong> to start a fresh conversation</li>
            <li>Group related sessions under a <strong>Project</strong> (📁 New Project)</li>
            <li>Right-click any session to rename, move, or delete it</li>
            <li>Search sessions with the search bar at the top of the panel</li>
        </ul>

        <h3>@ tools</h3>
        <p>Type <code>@</code> in the message box to bring up the tool menu. Each one runs a specialized workflow:</p>
        <ul>
            <li><code>@News</code> — pull recent news on any topic</li>
            <li><code>@OSINT</code> — investigate a person, email, phone, or domain</li>
            <li><code>@Trading</code> — live stock or crypto prices, technicals, news</li>
            <li><code>@Shopping</code> — product comparison across Amazon, eBay, Walmart, etc</li>
            <li><code>@Pentest</code> — security recon (only on systems you own)</li>
            <li><code>@Social</code> — search across X, Reddit, Bluesky, TikTok, and more</li>
            <li><code>@Swarm</code> — multi-agent prediction, see below</li>
        </ul>

        <h3>Swarm prediction</h3>
        <p>Type <code>@Swarm will Tesla beat earnings next quarter</code>. Kali fires up to 12 reasoning agents — each plays a different role (analyst, contrarian, historian, technician, etc) — searches the web, deliberates, and gives you a probability with reasoning. Takes 30 seconds to a few minutes depending on agent count.</p>
        <div class="help-tip">Add <code>use 6 agents</code> at the end to control how many run. More agents = better signal, more time.</div>

        <h3>Voice</h3>
        <p>Click the 🎙️ mic to dictate a message. Click the 🔊 speaker on any of Kali's replies to hear them aloud. Set up TTS voices in <strong>Settings → Voice</strong>.</p>

        <h3>Image / file uploads</h3>
        <p>Drag any image, PDF, or text file into the message box. Kali will see it (vision models analyze images, text models read documents).</p>

        <h3>The [LEARN] tag</h3>
        <p>When you tell Kali something she should remember (<em>"always answer in 5 words or less"</em>), she emits a hidden <code>[LEARN]</code> tag in her reply. The Kali's Mind sidebar lights up green and the lesson is stored. Watch it happen in real time on the left sidebar.</p>
    </div>
</div>

<div class="help-section" id="settings">
    <div class="help-section-header" onclick="this.parentElement.classList.toggle('open')">
        <div class="help-section-title"><span class="help-section-title-icon">⚙️</span> Settings</div>
        <div class="help-section-toggle">▶</div>
    </div>
    <div class="help-section-body">
        <h3>AI Providers</h3>
        <p>Where you tell Kali which AI brains to use. Six options:</p>
        <ul>
            <li><strong>🦙 Ollama (local)</strong> — models on this machine. Default. Most private.</li>
            <li><strong>🦙 Ollama (host PC)</strong> — Ollama running on another machine on your network</li>
            <li><strong>💠 OpenAI</strong> — GPT-4, GPT-3.5, etc (needs API key)</li>
            <li><strong>🌀 Anthropic</strong> — Claude Sonnet, Opus, Haiku (needs API key)</li>
            <li><strong>🔀 OpenRouter</strong> — single key, hundreds of models</li>
            <li><strong>🛠️ Custom</strong> — any OpenAI-compatible endpoint (Together, Groq, vLLM, llama.cpp)</li>
        </ul>
        <p>For each one, paste the API key, click <strong>💾 Save &amp; Validate</strong>. Green ✓ means it's working.</p>

        <h3>Messaging</h3>
        <p>How Kali reaches you when you're away from the dashboard. Three options: Telegram (easiest), WhatsApp Business (most setup), Signal (most private). Each card has a <strong>"Show me how to set this up"</strong> guide with every step.</p>

        <h3>Search &amp; Web</h3>
        <p>Kali uses SearXNG by default — privacy-respecting, no tracking. You can also configure Brave Search, Google Custom Search, or DuckDuckGo if you prefer.</p>

        <h3>Personality</h3>
        <p>Eight sliders: Warmth, Humor, Directness, Curiosity, Formality, Confidence, Emotional Depth, Protectiveness. Plus behavior controls (autonomy, proactiveness, message budget, quiet hours). Adjust to taste — these directly shape every reply.</p>

        <h3>Voice</h3>
        <p>Pick the TTS engine and voice Kali uses when she speaks. Options range from local Piper (free, offline) to ElevenLabs (premium, cloud). Adjust speed and auto-play behavior.</p>

        <h3>Services</h3>
        <p>Optional external services Kali can use: ComfyUI for image generation, Whisper for voice transcription, Piper for TTS, agent-browser for headless browsing, IMAP/SMTP for email. None required for basic chat.</p>

        <h3>Security</h3>
        <p>SSRF guard for probes (default off — only enable if exposing to untrusted networks). Set the sudo password if you want Kali to run privileged commands.</p>
    </div>
</div>

<div class="help-section" id="privacy">
    <div class="help-section-header" onclick="this.parentElement.classList.toggle('open')">
        <div class="help-section-title"><span class="help-section-title-icon">🔒</span> Privacy &amp; data</div>
        <div class="help-section-toggle">▶</div>
    </div>
    <div class="help-section-body">
        <h3>Where does my data live?</h3>
        <p>All on this machine. Specifically:</p>
        <ul>
            <li><strong>Conversations</strong> → <code>workspace/dashboard/chat_sessions/*.json</code> + <code>workspace/memory_system/kali_memory.db</code> (SQLite)</li>
            <li><strong>Settings</strong> → <code>workspace/dashboard/settings.json</code> (committable, no secrets)</li>
            <li><strong>API keys, passwords, tokens</strong> → <code>workspace/dashboard/secrets.json</code> (mode 0600, gitignored, never logged)</li>
            <li><strong>Login credentials</strong> → <code>workspace/dashboard/auth.db</code> (bcrypt-hashed)</li>
            <li><strong>Lessons Kali learned</strong> → <code>kali_task_lessons</code> table in the memory DB</li>
        </ul>

        <h3>Does anything leave my machine?</h3>
        <p>Only when you explicitly use a cloud provider:</p>
        <ul>
            <li>If you use a <code>:cloud</code>-tagged Ollama model, requests go to <code>ollama.com</code></li>
            <li>If you set up OpenAI / Anthropic / OpenRouter, requests go to those services</li>
            <li>If you use <code>@News</code> or web search, public requests go to SearXNG (your instance) and through it to news sites</li>
            <li>If you've set up Telegram / WhatsApp, those messages flow through Telegram / Meta servers (their normal protocols)</li>
        </ul>
        <p>Nothing else phones home. Kali has no telemetry, no analytics, no usage tracking.</p>

        <h3>Can Kali run shell commands on my machine?</h3>
        <p>Yes — that's how she does real work. She emits <code>[CMD]</code> tags in her reply and the dashboard runs them. Configurable safety:</p>
        <ul>
            <li><strong>Settings → Autonomy → Plan Approval</strong>: when ON, Kali shows you the plan and waits for you to click Approve before destructive actions</li>
            <li><strong>Settings → Security → Lockdown Mode</strong>: NORMAL / VIGILANT / RESTRICTED / BLACKOUT. RESTRICTED makes her ask before any action. BLACKOUT makes her observe-only.</li>
        </ul>

        <h3>What if I want to delete everything?</h3>
        <p>Stop the dashboard, then:</p>
        <pre>rm -rf workspace/dashboard/chat_sessions/
rm workspace/memory_system/kali_memory.db
rm workspace/dashboard/auth.db
rm workspace/dashboard/secrets.json</pre>
        <p>Restart the dashboard. The setup wizard runs again. Clean slate.</p>
    </div>
</div>

<div class="help-section" id="troubleshooting">
    <div class="help-section-header" onclick="this.parentElement.classList.toggle('open')">
        <div class="help-section-title"><span class="help-section-title-icon">🛠️</span> Troubleshooting</div>
        <div class="help-section-toggle">▶</div>
    </div>
    <div class="help-section-body">

        <h3>I forgot my password</h3>
        <p>Open a terminal on this machine and run:</p>
        <pre>cd path/to/your/kali/repo
./scripts/reset-password.sh</pre>
        <p>Lists your users, asks which one to reset, prompts for a new password. Takes 30 seconds.</p>

        <h3>The model says "Unknown" in the topbar</h3>
        <p>Means the dashboard hasn't picked up your active model. Click the model pill, pick one explicitly, refresh the page.</p>

        <h3>"Connection refused" when chatting</h3>
        <p>Your Ollama server isn't reachable. Check:</p>
        <ol>
            <li>Is Ollama running? <code>ps aux | grep ollama</code></li>
            <li>Is the URL right in <strong>Settings → AI Providers → Ollama (local)</strong>? Default is <code>http://127.0.0.1:11434</code>.</li>
            <li>If Ollama is on another machine, did you start it with <code>OLLAMA_HOST=0.0.0.0</code>?</li>
        </ol>

        <h3>Telegram says "chat not found"</h3>
        <p>You haven't messaged the bot from your Telegram app yet. Telegram requires you to start the conversation first (anti-spam). Open Telegram, find your bot, tap <strong>Start</strong>, then save again in Settings.</p>

        <h3>The naming popup keeps showing</h3>
        <p>Settings file isn't writable. Check permissions:</p>
        <pre>ls -la workspace/dashboard/settings.json
chmod 644 workspace/dashboard/settings.json</pre>

        <h3>The dashboard is slow</h3>
        <p>Likely causes:</p>
        <ul>
            <li>Local model is heavy for your hardware. Try a smaller model or a cloud one.</li>
            <li>Too much context loaded. <strong>Settings → Memory &amp; Recall → Context Size</strong> — drop it from 32K to 8K.</li>
            <li>Memory DB has tens of thousands of messages. The FTS5 search slows down past 100K rows. Archive old sessions.</li>
        </ul>

        <h3>Reset everything to factory defaults</h3>
        <p>Stop the dashboard, delete <code>auth.db</code>, <code>settings.json</code>, <code>secrets.json</code>, and the chat sessions folder. Restart. The wizard runs again from scratch.</p>
    </div>
</div>

<div class="help-section" id="advanced">
    <div class="help-section-header" onclick="this.parentElement.classList.toggle('open')">
        <div class="help-section-title"><span class="help-section-title-icon">🧠</span> Advanced</div>
        <div class="help-section-toggle">▶</div>
    </div>
    <div class="help-section-body">
        <h3>Telegram bot setup</h3>
        <p>See <strong>Settings → Messaging → Telegram → "Show me how to set this up"</strong> for the full guide. Short version:</p>
        <ol>
            <li>Message <a href="https://t.me/BotFather" target="_blank">@BotFather</a> in Telegram, send <code>/newbot</code>, save the token</li>
            <li>Message your new bot any text (<code>/start</code> or "hi")</li>
            <li>Visit <code>https://api.telegram.org/bot&lt;YOUR_TOKEN&gt;/getUpdates</code> in a browser</li>
            <li>Find <code>"chat":{"id":NNNN</code> — that's your chat ID</li>
            <li>Paste both into Settings → Messaging → Telegram, click Save &amp; Validate</li>
        </ol>

        <h3>Ollama Cloud (use big models without a GPU)</h3>
        <p>Sign up at <a href="https://ollama.com/signin" target="_blank">ollama.com/signin</a>, create an API key at <a href="https://ollama.com/settings/keys" target="_blank">ollama.com/settings/keys</a>, paste it into <strong>Settings → AI Providers → Ollama (local) → Cloud key</strong>. Then any model with <code>:cloud</code> suffix runs on Ollama's servers — Kali proxies the request server-side so nothing leaks through your browser.</p>

        <h3>Custom widgets</h3>
        <p>The chat lets Kali spawn floating widgets — timers, code panels, live output, mini-browsers, charts. She does this on her own when context calls for it. Ask her <em>"start a 5-minute timer"</em> or <em>"show me a calculator"</em> and watch.</p>

        <h3>Skills</h3>
        <p>Skills are reusable workflows Kali knows how to follow. Some come built-in (osint-pentest, calendar-management, contacts, etc). She can also auto-create new skills from her own task experience — that's why the lessons counter grows.</p>

        <h3>Cron and proactive messaging</h3>
        <p><strong>Cron Jobs</strong> page lets you schedule tasks. Built-in jobs:</p>
        <ul>
            <li>Email Monitor (every 27 min)</li>
            <li>Initiative Check (every 2h) — Kali decides if anything needs your attention</li>
            <li>Morning Briefing (07:32 daily)</li>
            <li>Weekly Deep Analysis (Sunday 03:03)</li>
        </ul>
        <p>You can disable any job, change its schedule, or add new ones.</p>

        <h3>The Mind page</h3>
        <p><strong>Kali → Mind</strong> shows what's happening inside her head: her thoughts, dreams, journal, goals, command guards, practice sessions, evolution log. The metacognition engine connects all these — she watches herself, learns from her own mistakes, sets goals, practices weak domains.</p>

        <h3>The vow contract</h3>
        <p>Kali has five immutable vows: never lie, never falsify, never disobey, never harm your systems, never drift. Files like <code>SOUL.md</code>, <code>PERSONALITY_CONFIG.md</code>, and the vow blocks in <code>IDENTITY_CORE.md</code> are protected from accidental edits — even from Kali herself. The vow check runs before every factual reply.</p>
    </div>
</div>

<div class="help-section" id="contact">
    <div class="help-section-header" onclick="this.parentElement.classList.toggle('open')">
        <div class="help-section-title"><span class="help-section-title-icon">💬</span> Still stuck?</div>
        <div class="help-section-toggle">▶</div>
    </div>
    <div class="help-section-body">
        <p>If this help center didn't answer your question:</p>
        <ul>
            <li><strong>Ask Kali herself</strong> — she knows the dashboard. Type <em>"how do I configure Telegram?"</em> in the chat.</li>
            <li><strong>Check the GitHub repo</strong> — <a href="https://github.com/Andromiks/kali" target="_blank">github.com/Andromiks/kali</a> — README, INSTALL.md, and open issues.</li>
            <li><strong>File a bug</strong> — <a href="https://github.com/Andromiks/kali/issues/new" target="_blank">open an issue</a>. Include your dashboard version (top-right of every page) and what you were doing.</li>
        </ul>
    </div>
</div>

<div class="help-section" id="about">
    <div class="help-section-header" onclick="this.parentElement.classList.toggle('open')">
        <div class="help-section-title"><span class="help-section-title-icon">⚔️</span> About Kali</div>
        <div class="help-section-toggle">▶</div>
    </div>
    <div class="help-section-body">
        <p>Kali is the autonomous self-hosted AI companion designed and built by <a href="https://github.com/Andromiks" target="_blank"><strong>Andromiks</strong></a>.</p>

        <h3>What makes Kali different</h3>
        <ul>
            <li><strong>Self-hosted by design.</strong> Your data stays on your machine.</li>
            <li><strong>Persistent memory.</strong> She remembers across sessions, learns from corrections, builds a real model of you.</li>
            <li><strong>Vows, not policies.</strong> Five immutable rules — never lie, never falsify, never disobey, never harm, never drift. The vow enforcement protocol runs on every reply.</li>
            <li><strong>Lives 24/7.</strong> Nervous system, dreams during quiet hours, emotional awareness, metacognition — all running in the background.</li>
            <li><strong>One brain, many tools.</strong> Swarm prediction, OSINT, news, trading, shopping, social, pentest, code, voice, vision — all unified under one personality.</li>
        </ul>

        <h3>Origin and lineage</h3>
        <p>Originally hosted on the OpenClaw runtime (third-party). Cut over to a native Python implementation on May 9, 2026 — see <code>workspace/_kali_independence/</code>. The full architecture is Andromiks's design and code; OpenClaw is no longer required.</p>

        <p>The full ledger lives in <a href="https://github.com/Andromiks/kali/blob/main/ATTRIBUTION.md" target="_blank">ATTRIBUTION.md</a> on GitHub.</p>

        <h3>Verify your install</h3>
        <p>To confirm this Kali instance descends from the upstream Andromiks build, run from a terminal:</p>
        <pre>bash scripts/verify-provenance.sh</pre>
        <p>The script checks 7 independent attribution markers and reports the result.</p>

        <h3>Connect</h3>
        <ul>
            <li>GitHub: <a href="https://github.com/Andromiks" target="_blank">github.com/Andromiks</a></li>
            <li>Repo: <a href="https://github.com/Andromiks/kali" target="_blank">github.com/Andromiks/kali</a></li>
            <li>Issues / forks / PRs: welcome — just keep the lineage clear.</li>
        </ul>

        <p style="text-align: center; margin-top: 24px; padding: 14px; background: linear-gradient(135deg, rgba(0, 212, 255, 0.04), rgba(167, 139, 250, 0.04)); border: 1px solid rgba(0, 212, 255, 0.2); border-radius: 10px; font-size: 0.9rem;">
            <strong>Built by <a href="https://github.com/Andromiks" target="_blank" style="color: #00d4ff;">Andromiks</a></strong> — designed for people who want their AI to live with them, not in someone else's cloud.
        </p>
    </div>
</div>

<script>
// Live search — hides sections that don't contain the query
const searchInput = document.getElementById('helpSearch');
const sections = document.querySelectorAll('.help-section');
const quickCards = document.querySelector('.help-quick-cards');

searchInput.addEventListener('input', function() {
    const q = this.value.toLowerCase().trim();
    if (!q) {
        sections.forEach(s => s.classList.remove('hidden'));
        if (quickCards) quickCards.style.display = '';
        return;
    }
    if (quickCards) quickCards.style.display = 'none';
    sections.forEach(section => {
        const text = section.textContent.toLowerCase();
        if (text.includes(q)) {
            section.classList.remove('hidden');
            section.classList.add('open');
        } else {
            section.classList.add('hidden');
        }
    });
});

// Smooth scroll on quick-card click
document.querySelectorAll('.help-quick-card[href^="#"]').forEach(card => {
    card.addEventListener('click', function(e) {
        e.preventDefault();
        const target = document.querySelector(this.getAttribute('href'));
        if (target) {
            target.classList.add('open');
            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    });
});

// Open a section if URL has a hash
if (window.location.hash) {
    const target = document.querySelector(window.location.hash);
    if (target) {
        target.classList.add('open');
        setTimeout(() => target.scrollIntoView({ behavior: 'smooth' }), 100);
    }
}
</script>

</body>
</html>
