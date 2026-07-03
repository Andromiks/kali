<div align="center">

# How to Install Kali

**Self-hosted autonomous AI companion. Two supported paths, both Linux.**

| | Best for | Setup |
|---|---|---|
| **🐳 Docker** | Anyone — Mac, Linux, Windows-via-Docker | One command |
| **🐧 Linux native** | Kali Linux / Debian / Ubuntu users running on bare metal | A few apt installs |

</div>

> **Why no Windows native?** Kali is built on Linux. Its `[CMD]` execution, security tooling, and autonomous daemons all expect a Linux shell. **Windows users — use Docker Desktop.** It runs Kali Linux inside a container; the experience is identical to native Linux.

---

# 🐳 Option 1 — Docker (recommended for everyone)

Docker packages Kali Linux + the dashboard + every dependency into one image. Identical experience on every host OS.

### Step 1 — Install Docker

| OS | Get it from |
|---|---|
| **Windows** | [Docker Desktop](https://www.docker.com/products/docker-desktop/) (auto-installs WSL2) |
| **macOS** | [Docker Desktop](https://www.docker.com/products/docker-desktop/) (Intel or Apple Silicon) |
| **Linux** | [Docker Engine + Compose](https://docs.docker.com/engine/install/) — `sudo apt install docker.io docker-compose-plugin` on Debian/Ubuntu/Kali |

Make sure Docker is running (whale icon in tray, or `sudo systemctl start docker` on Linux).

### Step 2 — Get the Kali files

```bash
git clone https://github.com/Andromiks/kali.git
cd kali
```

Or download the release tarball, extract, and `cd` into the folder.

### Step 3 — Start Kali

```bash
docker compose up -d
```

First run pulls the Kali Linux base image and builds — about 2-3 minutes. After that it starts in seconds.

### Step 4 — Open it

Go to **http://localhost:8081** in your browser. The setup wizard walks you through admin account, AI provider, optional services.

---

### Everyday commands

```bash
docker compose up -d        # start (in the background)
docker compose stop         # stop (data preserved)
docker compose restart      # restart
docker compose logs -f      # tail logs
docker compose down         # stop + remove container (data SAFE)
docker compose down -v      # stop + WIPE all data (full reset)
docker compose pull && docker compose up -d --build   # update
```

### Your data is safe

Everything you create — admin login, settings, secrets, chat sessions, memories — lives in a Docker volume called `kali_data`. It survives container rebuilds and `docker compose down`. Only `down -v` wipes it.

### Connecting to host Ollama

If you're running **Ollama on the host machine** (not inside Docker), the container reaches it at:

```
http://host.docker.internal:11434
```

Use that URL in the setup wizard's AI Provider step. Works on Linux, Mac, and Windows (the compose file is configured for it).

If you want Ollama in Docker too, that's a separate container — say the word and we'll add it to the compose file.

### Adding Kali Linux security tools

The image ships lean. Pull tools as you need them:

```bash
docker exec -it kali bash
apt update
apt install -y nmap masscan sqlmap hydra john hashcat maigret
exit
```

Or bake them into the image by editing the `Dockerfile`:

```dockerfile
RUN apt-get update && apt-get install -y \
    nmap masscan sqlmap hydra john hashcat \
    && rm -rf /var/lib/apt/lists/*
```

Then `docker compose up -d --build` to rebuild.

The full [Kali Linux tools list](https://www.kali.org/tools/) is one `apt install` away.

---

# 🐧 Option 2 — Linux native

Run the dashboard directly on your Kali / Debian / Ubuntu / Fedora / Arch box.

### Step 1 — Install dependencies

**Kali / Debian / Ubuntu:**
```bash
sudo apt update
sudo apt install -y php-cli php-sqlite3 php-curl php-mbstring \
                    python3 python3-pip python3-requests git
```

**Fedora / RHEL:**
```bash
sudo dnf install -y php-cli php-sqlite3 php-curl php-mbstring \
                    python3 python3-pip git
pip3 install --user requests
```

**Arch / Manjaro:**
```bash
sudo pacman -S --needed php sqlite python python-pip git
pip install requests
```

### Step 2 — Clone and start

```bash
git clone https://github.com/Andromiks/kali.git
cd kali
./start.sh
```

The launcher detects your LAN IP, prints the URL, and auto-opens your browser.

### Step 3 — Open it

**http://localhost:8081**. Setup wizard walks you through the rest.

### (Optional) Make it always-on

```bash
mkdir -p ~/.config/systemd/user
cat > ~/.config/systemd/user/kali-dashboard.service <<EOF
[Unit]
Description=Kali Dashboard

[Service]
WorkingDirectory=$HOME/kali
ExecStart=$HOME/kali/start.sh
Restart=on-failure

[Install]
WantedBy=default.target
EOF
systemctl --user daemon-reload
systemctl --user enable --now kali-dashboard
```

---

# After install — first steps

1. **Setup wizard** creates your admin login (bcrypt-hashed), wires an AI provider, optionally connects Telegram.
2. **Log in** with the credentials you just created.
3. **Click 💬 Chat** and say hi. The welcome orb is clickable — tap it for a tip.
4. **Click 💡 Tip** in the topbar on any page for guidance about what Kali can do.

---

# Picking an AI provider

The wizard validates your choice in real time.

| Provider | Cost | Privacy | Setup |
|---|---|---|---|
| **Ollama (local)** | Free | Private — everything stays on your machine | Install [Ollama](https://ollama.com), `ollama pull gemma3:4b`, paste `http://127.0.0.1:11434` (or `http://host.docker.internal:11434` from Docker) |
| **Ollama Cloud** | Free with account | Sent to Ollama | Get a free key from Ollama, paste it in the wizard |
| **Anthropic Claude** | Pay per token | Sent to Anthropic | Key from console.anthropic.com |
| **OpenAI** | Pay per token | Sent to OpenAI | Key from platform.openai.com |
| **OpenRouter** | One key, many models | Sent to OpenRouter | Key from openrouter.ai |

**First time?** Use Ollama local — free, private, fast on any modern machine.

---

# Updating

**Docker:**
```bash
git pull
docker compose up -d --build
```
Your `kali_data` volume is untouched.

**Linux native:**
```bash
cd kali
git pull
```
Your `settings.json`, `secrets.json`, `auth.db`, and memory DB are gitignored — they survive.

---

# Uninstalling

**Docker:**
```bash
docker compose down -v          # removes container + all data
docker image rm kali:latest     # removes the image
```

**Linux native:** stop the server (Ctrl+C), delete the `kali` folder. Nothing is installed outside it.

---

# Troubleshooting

| Symptom | Fix |
|---|---|
| `docker: command not found` | Install Docker Desktop (Mac/Win) or `apt install docker.io docker-compose-plugin` (Linux). |
| `Cannot connect to the Docker daemon` | Docker isn't running. Start Docker Desktop or `sudo systemctl start docker`. |
| Build fails on `apt-get update` | Network issue inside the container. Try `docker compose build --no-cache`. |
| Port 8081 in use | Edit `docker-compose.yml` — change `"8081:8081"` to `"9090:8081"` and use `http://localhost:9090`. |
| `unable to get local issuer certificate` (cloud chat fails) | Container ships with `ca-certificates`, so this shouldn't happen on Docker. If it does, rebuild: `docker compose up -d --build`. |
| Chat says "shell execution failed" | You're running Windows native, not Docker. Switch to Docker. |
| Setup wizard loops | Wipe and redo: `docker compose down -v && docker compose up -d` |
| Forgot password | `docker exec -it kali bash scripts/reset-password.sh` |
| Autonomous daemons not finding files (`FileNotFoundError` in cron logs) | Some daemons still use the maintainer's original `/home/kali/.openclaw` path. Docker handles this automatically. On native installs the launcher does too if you're user `kali`. If you're a different user, run: `sudo mkdir -p /home/kali && sudo ln -sf "$PWD" /home/kali/.openclaw` (from your kali/ checkout). Being cleaned up in v10.8. |
| **Windows: container restarts with `env: 'bash\r': No such file or directory`** | Line-ending mismatch. Git-for-Windows converted shell scripts to CRLF on clone. **Fix (v10.7.6+):** the repo now ships a `.gitattributes` that prevents this. If you already cloned before v10.7.6, run: `docker compose down -v` then `git pull && git rm --cached -r . && git reset --hard HEAD && docker compose up -d --build`. Or simpler: delete the folder, re-clone, `docker compose up -d`. |

---

# Verification (optional)

Confirm your install is the upstream Andromiks distribution and not a tampered fork:

```bash
docker exec -it kali bash scripts/verify-provenance.sh
```

Should report 7/7 markers verified ✓.

---

<div align="center">

Built by [Andromiks](https://github.com/Andromiks) · [github.com/Andromiks/kali](https://github.com/Andromiks/kali)

</div>
