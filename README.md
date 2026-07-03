<div align="center">

<img src="docs/screenshots/kali-logo.png" alt="Kali" width="150" />

# Kali

**An AI that lives on your machine and actually remembers you.**

[![MIT License](https://img.shields.io/badge/license-MIT-FFC107?style=flat-square)](LICENSE)
[![Self-Hosted](https://img.shields.io/badge/100%25-self--hosted-00D4FF?style=flat-square)]()
[![Zero Telemetry](https://img.shields.io/badge/zero-telemetry-A78BFA?style=flat-square)]()
[![Beta](https://img.shields.io/badge/status-beta-FF7A87?style=flat-square)]()

</div>

## What is this?

Kali runs on your laptop. You talk to her in a browser. Under the hood she's a PHP dashboard, a SQLite database, and a small army of Python scripts that keep working while you're not looking.

She's different from ChatGPT and Claude in three ways.

**She remembers.** Everything you tell her sticks around. Not "here's your last few messages" remembers. Real, searchable memory that spans months. Mention on Tuesday that you're learning Rust and on Friday she'll ask how it's going.

**She thinks about you when you're not there.** Cron-scheduled Python daemons run in the background. They pull news, check your calendar, dream up ideas overnight, and reach out through Telegram when she has something worth saying. She has a message budget so it never gets spammy.

**She's yours.** No cloud subscription. No usage caps. No terms-of-service update where the company suddenly owns your conversations. Just files on your disk that you own.

## What it looks like

<br>

<img src="docs/screenshots/chat.jpg" alt="Chat" width="100%" />

_The main interface. Sidebar for every part of her mind. Terminal, sessions, tasks, and thinking on the right, so you always know what she's up to. Streaming replies, image paste, click-to-copy code blocks. Memory that goes back forever._

<br>

<img src="docs/screenshots/dev.jpg" alt="Kali Dev — live transparency window" width="100%" />

_Kali Dev — the live transparency window. Every command she runs, every file she reads or writes, streamed as it happens. She never works behind your back._

<br>

<img src="docs/screenshots/mind.jpg" alt="Kali's Mind" width="100%" />

_Her mind. Improvement goals, guardrails caught in the wild, practice sessions, synthesized lessons, dreams, journal entries. On a fresh install these are all zero. Give it a week._

<br>

<img src="docs/screenshots/security.jpg" alt="Security Center" width="100%" />

_Security Center. UFW firewall, SSH hardening, Fail2Ban, system updates — one page, live status. Plus Kali's Lockdown Mode (Normal → Vigilant → Restricted → Blackout) which actually enforces behavioral limits on her autonomy, not just a badge._

<br>

<details>
<summary><b>More of the dashboard</b> — Coder · Calendar · Voice · Widgets · Email · Services</summary>

<br>

<img src="docs/screenshots/coder.jpg" alt="Coder IDE" width="100%" />

_Coder — a full Monaco editor (same engine as VS Code) with a Kali chat panel that knows your open files. Ctrl+Enter to send. Each project keeps its own isolated coding history so it doesn't pollute her main memory._

<br>

<img src="docs/screenshots/models.jpg" alt="Models settings" width="100%" />

_Models — configure which AI she uses per task. Local VM models run on this machine (127.0.0.1:11434). Host models run on another machine on your network with a bigger GPU. Pick context window (up to 64K), keep-alive, and switch defaults with a click._

<br>

<img src="docs/screenshots/calendar.jpg" alt="Calendar" width="100%" />

_Calendar — reminders, tasks, cron jobs, events, and high-priority items all in one month/week/day view. Kali reads it, honors it, and reaches out about it._

<br>

<img src="docs/screenshots/voice.jpg" alt="Voice settings" width="100%" />

_Voice — pick an engine (XTTS v2 on GPU, Piper Neural on CPU, or the browser's built-in voices). Speed and pause tuning. Test the voice before saving._

<br>

<img src="docs/screenshots/widgets.jpg" alt="Widgets" width="100%" />

_Widgets — Kali can build her own widgets. Some ship built-in (like Browser View for headless-web screenshots); the rest you ask her to make and they get saved to your dashboard._

<br>

<img src="docs/screenshots/email.jpg" alt="Email settings" width="100%" />

_Email — direct SMTP + IMAP. No API middleware. She reads your inbox on a schedule, writes replies you approve, drafts newsletters, whatever you set up._

<br>

<img src="docs/screenshots/services.jpg" alt="Services" width="100%" />

_External services — one screen to point Kali at your SearXNG, ComfyUI, Whisper, and Piper endpoints. Save & Test on each row confirms reachability before saving._

</details>

<br>

## Install

Two ways. Pick the one that matches how you already work.

### Docker (easiest, works everywhere)

```bash
git clone https://github.com/Andromiks/kali.git
cd kali
docker compose up -d
```

Open **http://localhost:8081** in a browser. That's it.

First run pulls the base image, so give it two or three minutes. After that, `docker compose up -d` boots in seconds. Works identically on Linux, macOS, and Windows-with-Docker-Desktop.

### Native Linux (bare metal)

Best if you already run Debian, Ubuntu, Kali, or similar and don't want the container overhead.

```bash
sudo apt install -y php-cli php-sqlite3 php-curl php-mbstring \
                    python3 python3-pip python3-requests git
git clone https://github.com/Andromiks/kali.git
cd kali
./start.sh
```

Open **http://localhost:8081**. Done.

**On Fedora / Arch / macOS?** The commands are almost identical, just swap the package manager. Full walkthrough in [HowToInstall.md](HowToInstall.md).

**On Windows?** Use Docker Desktop. There's no native Windows install and there won't be one — Kali's autonomy layer expects a Linux shell to actually do things on your system. The Docker path runs a real Kali Linux container, so the experience is identical to bare-metal Linux, just wrapped.

## First-run checklist

The setup wizard walks you through this, but here's what you're being asked:

1. **Admin account.** Username + password. Stored bcrypt-hashed in a local SQLite auth database.

2. **AI provider.** Pick one. The cheapest option is [Ollama](https://ollama.com) running on your machine, free forever. If you want a bigger model without the GPU cost, use the cloud path (see below). Or plug in an OpenAI, Anthropic, or OpenRouter key.

3. **Telegram (optional).** So Kali can reach out to you when you're away from your desk. Two-minute setup via [@BotFather](https://t.me/BotFather). Skippable — she works fine without it.

4. **Optional services.** SearXNG for web search, ComfyUI for image generation, Whisper for voice input, Piper for voice output. All optional. Turn on what you have.

5. **Review and finish.** You're in.

## Which AI model should I use?

If you're brand new, here's what I'd pick:

- **Zero budget, average laptop:** Ollama locally with `gemma3:4b`. Free, private, decent quality. `ollama pull gemma3:4b`, and point Kali at `http://127.0.0.1:11434`.

- **Zero budget, want top-tier:** Ollama Cloud with `glm-5.2:cloud`. It's Z.ai's flagship — 1 million token context, runs on their servers, no GPU needed. Create a free account at [ollama.com/signup](https://ollama.com/signup), run `ollama signin` in your terminal, then `ollama pull glm-5.2:cloud`. Kali still points at the local `127.0.0.1:11434` — Ollama proxies it for you.

- **Want to pay per use:** OpenAI (`gpt-4o` and friends) or Anthropic (`claude-3.5-sonnet`) both work. Grab a key from their console, paste it in the wizard. A few dollars usually lasts a while unless you're chatting nonstop.

- **Power user, want to route by task:** Wire up multiple providers. Set the coding model to a coder specialist, the vision model to a VL model, the general chat to a generalist. Settings → Task Router.

## Under the hood

```
     ┌──────────────────────────────────┐
     │      Your Browser                │
     │      Chat · Mind · Health · ...  │
     └──────────────┬───────────────────┘
                    │
                    ▼
     ┌──────────────────────────────────┐
     │      PHP Dashboard               │
     │      Routes · Streaming ·        │
     │      Setup wizard · Probes       │
     └───┬───────────────────────┬──────┘
         │                       │
     reads/writes             invokes
         │                       │
         ▼                       ▼
   ┌──────────┐        ┌──────────────────┐
   │settings  │        │ Python daemons   │
   │secrets   │        │ (cron scheduled) │
   │auth.db   │◄───────┤                  │
   │memory.db │        │ • news           │
   │          │        │ • dreams         │
   └──────────┘        │ • goals          │
                       │ • memory sweep   │
                       │ • proactive      │
                       │ • skills         │
                       └──────────────────┘
```

PHP because it's dead simple to serve. SQLite because it's a file and files are easy to back up. Python because that's what the ML ecosystem speaks. No microservices, no Kubernetes, no message queues. It runs on a five-year-old laptop.

## Privacy and safety

Nothing leaves your machine unless you configure it to.

- API keys live in `secrets.json` with mode `0600`. That file is gitignored. Never logged, never sent anywhere.
- Zero analytics, zero telemetry, zero phone-home. The dashboard doesn't even know I exist after you install it.
- `settings.json` is safe to commit to a public repo — it has your service URLs but no credentials.
- Server-side request forgery guard blocks probes from hitting internal addresses when you flip it off.
- Vow-protected files (`SOUL.md`, `PERSONALITY_CONFIG.md`, `VOW_ENFORCEMENT.md`, and the vow blocks in `IDENTITY_CORE.md`) are structurally protected from silent modification. Verified by a script that's part of the CI story.

**One thing to know:** everything is in a local SQLite database. Encrypt your disk (FileVault on Mac, LUKS on Linux, BitLocker on Windows). If your laptop gets stolen and your disk isn't encrypted, that database is readable. That's on you.

## Updates

The dashboard checks GitHub for a new version every 24 hours. When one lands, you'll see a small red dot on the version number in the topbar. Click it. You'll see release notes and the exact command to upgrade your install — Docker, git, or tarball, whichever way you set things up.

No auto-update, no forced upgrades. You choose when.

## Troubleshooting

**Setup wizard keeps redirecting to itself?** The dashboard can't write to its own folder. `chmod -R u+w workspace/dashboard/` and reload.

**Port 8081 already in use?** Something else on your machine is using it. Edit `docker-compose.yml`, change `"8081:8081"` to `"9090:8081"`, and use `http://localhost:9090`. Or for the native install, edit `start.sh`.

**AI provider validate button is red?** The error message tells you exactly what went wrong. Most common: pasted an API key with a trailing space or newline. Delete the key, retype it clean.

**All Health page probes are red?** You have local services running (Ollama on 127.0.0.1, etc.) but the SSRF guard is blocking them. Toggle **Allow local-network probes** on under Settings → Services → Security.

**Forgot the admin password?**

```bash
# Docker:
docker exec -it kali bash scripts/reset-password.sh
# Native:
bash scripts/reset-password.sh
```

**Something worse?** [Open an issue](https://github.com/Andromiks/kali/issues) with the platform you're on, the version you're running (visible in the top-right corner of the dashboard), and what you tried.

## Contributing

Pull requests welcome. Two checks must pass:

```bash
bash scripts/verify-vow-untouched.sh
bash scripts/verify-no-hardcoded-literals.sh
```

The **vow contract** is non-negotiable. Any PR that modifies `SOUL.md`, `PERSONALITY_CONFIG.md`, `VOW_ENFORCEMENT.md`, or the vow blocks in `IDENTITY_CORE.md` and `kali_personality_engine.py` will be rejected. Kali's identity is protected on purpose — there are things she will not do, no matter what. That's the whole point.

Everything else is fair game.

## License

[MIT](LICENSE). Use it, fork it, sell it, build a business on top of it. Just keep the copyright line intact — that's the deal.

Kali was originally built on the OpenClaw runtime (third-party, retired May 9, 2026) and rebuilt as a native Python + PHP application after. Full lineage in [CREDITS.md](CREDITS.md) and [ATTRIBUTION.md](ATTRIBUTION.md).

---

<div align="center">

**Made by [Andromiks](https://github.com/Andromiks)**

If Kali saves you time, [star the repo](https://github.com/Andromiks/kali) and [tell me what you built](https://github.com/Andromiks/kali/discussions).

</div>
