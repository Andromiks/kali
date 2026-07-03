<div align="center">

# 🛠️ Installation Guide

### **Get Kali running in under 10 minutes — even if you've never installed self-hosted software before.**

[Quick Install](#-quick-install) · [Linux](#-linux) · [macOS](#-macos) · [Windows](#-windows-via-wsl2) · [Setup Wizard](#-the-setup-wizard) · [Troubleshooting](#-troubleshooting)

</div>

<br>

---

## ⚡ Quick Install

If you already have **PHP 8.0+**, **Python 3.10+**, and **Git** — you're ready.

```bash
git clone https://github.com/YOURUSERNAME/kali.git
cd kali/workspace/dashboard
php -S 127.0.0.1:8081
```

Open **http://127.0.0.1:8081** in your browser. Done.

> Need to install dependencies? Pick your platform below 👇

<br>

---

## 🐧 Linux

**Tested on:** Ubuntu, Debian, Kali, Fedora, Arch, Pop!_OS, Mint

### 1️⃣ Check what you have

```bash
php --version       # need 8.0+
python3 --version   # need 3.10+
git --version       # any recent version
```

### 2️⃣ Install what's missing

<details>
<summary><b>📦 Debian / Ubuntu / Kali / Mint</b></summary>

```bash
sudo apt update
sudo apt install -y php php-sqlite3 php-curl php-mbstring \
                    python3 python3-pip git
```

</details>

<details>
<summary><b>📦 Fedora / RHEL / Rocky</b></summary>

```bash
sudo dnf install -y php php-sqlite3 php-curl php-mbstring \
                    python3 python3-pip git
```

</details>

<details>
<summary><b>📦 Arch / Manjaro</b></summary>

```bash
sudo pacman -S --needed php sqlite python python-pip git
```

</details>

### 3️⃣ Install Python dependencies

```bash
pip3 install requests
```

### 4️⃣ Clone and start

```bash
git clone https://github.com/YOURUSERNAME/kali.git
cd kali/workspace/dashboard
php -S 127.0.0.1:8081
```

You'll see:
```
PHP Development Server (http://127.0.0.1:8081) started
```

✅ **Leave that terminal open.** Open your browser to **http://127.0.0.1:8081**.

### 5️⃣ (Optional) Make it always-on

If you want Kali to keep running after you close the terminal:

<details>
<summary><b>⚙️ systemd user service</b></summary>

```bash
mkdir -p ~/.config/systemd/user

cat > ~/.config/systemd/user/kali-dashboard.service << EOF
[Unit]
Description=Kali Dashboard

[Service]
WorkingDirectory=$HOME/kali/workspace/dashboard
ExecStart=$(which php) -S 127.0.0.1:8081
Restart=on-failure

[Install]
WantedBy=default.target
EOF

systemctl --user daemon-reload
systemctl --user enable --now kali-dashboard.service
```

To check it's running: `systemctl --user status kali-dashboard`

</details>

<br>

---

## 🍎 macOS

**Tested on:** macOS 12+ (Intel & Apple Silicon)

### 1️⃣ Install Homebrew (if you don't have it)

```bash
/bin/bash -c "$(curl -fsSL https://raw.githubusercontent.com/Homebrew/install/HEAD/install.sh)"
```

Or visit [brew.sh](https://brew.sh) for the official installer.

### 2️⃣ Install dependencies

```bash
brew install php python3 git
pip3 install requests
```

### 3️⃣ Clone and start

```bash
git clone https://github.com/YOURUSERNAME/kali.git
cd kali/workspace/dashboard
php -S 127.0.0.1:8081
```

✅ Leave terminal open. Open **http://127.0.0.1:8081** in Safari, Chrome, Firefox — anything works.

### 4️⃣ (Optional) Make it always-on

<details>
<summary><b>⚙️ launchd service</b></summary>

```bash
PHP_PATH=$(which php)
KALI_PATH="$HOME/kali/workspace/dashboard"

cat > ~/Library/LaunchAgents/com.kali.dashboard.plist << EOF
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>Label</key>
    <string>com.kali.dashboard</string>
    <key>WorkingDirectory</key>
    <string>$KALI_PATH</string>
    <key>ProgramArguments</key>
    <array>
        <string>$PHP_PATH</string>
        <string>-S</string>
        <string>127.0.0.1:8081</string>
    </array>
    <key>RunAtLoad</key><true/>
    <key>KeepAlive</key><true/>
</dict>
</plist>
EOF

launchctl load ~/Library/LaunchAgents/com.kali.dashboard.plist
```

To stop later: `launchctl unload ~/Library/LaunchAgents/com.kali.dashboard.plist`

</details>

<br>

---

## 🪟 Windows (via WSL2)

> **Why WSL?** Kali was built for Linux. WSL2 gives you a real Linux environment inside Windows. It's the same install Linux users get, with no compromises. Microsoft officially recommends it for development.

### 1️⃣ Install WSL2 (one-time, ~5 minutes)

Open **PowerShell as Administrator** (right-click → Run as Administrator):

```powershell
wsl --install
```

⏳ Wait for the install to finish, then **restart your computer** when prompted.

### 2️⃣ Set up your Linux account

After restart, an Ubuntu terminal opens. Pick a username and password — these are for your Linux account inside WSL.

### 3️⃣ Install dependencies (inside WSL)

```bash
sudo apt update
sudo apt install -y php php-sqlite3 php-curl php-mbstring \
                    python3 python3-pip git
pip3 install requests
```

### 4️⃣ Clone and start

```bash
git clone https://github.com/YOURUSERNAME/kali.git
cd kali/workspace/dashboard
php -S 127.0.0.1:8081
```

### 5️⃣ Open in your Windows browser

In **Windows** (not the WSL terminal) open Edge, Chrome, or Firefox and go to:

🌐 **http://127.0.0.1:8081**

Windows can talk to WSL services on localhost. No extra config needed.

> 💡 **Tip:** Pin the Ubuntu terminal to your taskbar for quick access. To run Kali later, just open Ubuntu and run the `php -S` command again.

<br>

---

## 🧙 The Setup Wizard

After `php -S` is running, your browser will be redirected to **http://127.0.0.1:8081/setup.php**. Five steps. Most are optional.

<table>
<tr>
<th>Step</th>
<th>What it does</th>
<th>Time</th>
<th>Required?</th>
</tr>
<tr>
<td><b>1. Admin Account</b></td>
<td>Creates your dashboard login (bcrypt-hashed password, stored in <code>auth.db</code>)</td>
<td>30s</td>
<td>✅ Yes</td>
</tr>
<tr>
<td><b>2. AI Provider</b></td>
<td>Connect Kali to an AI model. Pick one of the four below.</td>
<td>2 min</td>
<td>✅ Yes (or skip + add later)</td>
</tr>
<tr>
<td><b>3. Messaging</b></td>
<td>Telegram / WhatsApp / Signal for proactive messages</td>
<td>2 min</td>
<td>⏭️ Skippable</td>
</tr>
<tr>
<td><b>4. Optional Services</b></td>
<td>Search engine, image gen, voice — opt in to whatever you have</td>
<td>1 min</td>
<td>⏭️ Skippable</td>
</tr>
<tr>
<td><b>5. Review & Finish</b></td>
<td>Masked summary. Click finish. Redirects to login.</td>
<td>30s</td>
<td>✅ Yes</td>
</tr>
</table>

### 🤖 Step 2 detail: picking an AI provider

The wizard will validate your credentials in real-time and show ✅ or ❌ inline.

<table>
<tr>
<th>Provider</th>
<th>Cost</th>
<th>Speed</th>
<th>Privacy</th>
<th>Setup</th>
</tr>
<tr>
<td><b>🦙 Ollama (local)</b></td>
<td>🆓 Free</td>
<td>⚡ Depends on hardware</td>
<td>🔒 Fully private</td>
<td>
1. Install <a href="https://ollama.ai">Ollama</a><br>
2. <code>ollama pull llama3.2</code><br>
3. In wizard: pick "Ollama (local)", URL <code>http://127.0.0.1:11434</code>, no key
</td>
</tr>
<tr>
<td><b>🌀 Anthropic Claude</b></td>
<td>💰 ~$0.001/msg</td>
<td>⚡⚡ Fast</td>
<td>⚠️ Sent to Anthropic</td>
<td>
1. Sign up at <a href="https://console.anthropic.com">console.anthropic.com</a><br>
2. Create API key<br>
3. Paste in wizard
</td>
</tr>
<tr>
<td><b>💠 OpenAI</b></td>
<td>💰 Pay per use</td>
<td>⚡⚡ Fast</td>
<td>⚠️ Sent to OpenAI</td>
<td>
1. Sign up at <a href="https://platform.openai.com">platform.openai.com</a><br>
2. Create API key<br>
3. Paste in wizard
</td>
</tr>
<tr>
<td><b>🔀 OpenRouter</b></td>
<td>💰 One key, many models</td>
<td>⚡ Varies</td>
<td>⚠️ Sent to OpenRouter</td>
<td>
1. Sign up at <a href="https://openrouter.ai">openrouter.ai</a><br>
2. Create API key<br>
3. Paste in wizard. Pick any model later.
</td>
</tr>
</table>

> 💡 **Recommended for first install:** Ollama. It's free, runs locally, and you'll have a chat going in 5 minutes flat. You can always add cloud providers later from Settings.

### 📨 Step 3 detail: setting up Telegram (most popular)

If you want Kali to reach out to you proactively (notifications, alerts, check-ins), Telegram is the easiest channel:

```
1. Open Telegram, search for @BotFather
2. Send: /newbot
3. Pick a name and username for your bot
4. BotFather replies with a token like 123456:ABC-XXXXX...
   ↑ Copy this. Paste in the wizard.

5. Open a chat with your new bot, send any message
6. Visit: https://api.telegram.org/bot{YOUR_TOKEN}/getUpdates
7. Find your "chat" → "id" number in the JSON response
   ↑ Copy this number. Paste in the wizard.
```

✅ Click Validate. The wizard pings Telegram's `getMe` endpoint to confirm. Done.

### ⚙️ Step 4 detail: optional services

All optional. Check whatever you already have running. Leave the rest unchecked.

| Service | What it does | Where to get it |
|---------|--------------|-----------------|
| 🔍 **SearXNG** | Privacy-respecting web search | [searxng.org](https://searxng.org) |
| 🎨 **ComfyUI** | Local Stable Diffusion image generation | [github.com/comfyanonymous/ComfyUI](https://github.com/comfyanonymous/ComfyUI) |
| 🎤 **Whisper ASR** | Speech-to-text (talk to Kali) | [Whisper](https://github.com/ahmetoner/whisper-asr-webservice) |
| 🔊 **Piper TTS** | Text-to-speech (Kali talks back) | [Piper](https://github.com/rhasspy/piper) |
| 🧠 **Embeddings** | Semantic memory recall | Any Ollama embedding model |
| 🌐 **agent-browser** | Headless web automation | `npm i -g @anthropic-ai/agent-browser` |

You can come back any time via **Settings → Services**.

<br>

---

## 🎉 After Install — What to Do First

<table>
<tr>
<td width="50%" valign="top">

### 1. Log in
With the username/password you just created.

### 2. Click 💬 Chat
Say hello to Kali. She'll respond using whatever AI provider you picked.

### 3. Click 🧠 Mind
See her current self-model. Mostly empty since you just installed.

</td>
<td width="50%" valign="top">

### 4. Click 🩺 Health
Real-time status of every service. Should be mostly green.

### 5. Click ⚙️ Settings
Tweak personality, behaviors, model preferences.

### 6. Talk to her
Real conversations. The more you talk, the more she remembers.

</td>
</tr>
</table>

<br>

---

## 🔧 Troubleshooting

<table>
<tr>
<th>Symptom</th>
<th>Likely cause</th>
<th>Fix</th>
</tr>
<tr>
<td><code>php: command not found</code></td>
<td>PHP isn't installed</td>
<td>Run the install command for your platform above</td>
</tr>
<tr>
<td>Browser shows "site can't be reached"</td>
<td>PHP server not running</td>
<td>Check the terminal — is <code>php -S</code> still running?</td>
</tr>
<tr>
<td>Wizard redirects in a loop</td>
<td><code>setup.completed</code> can't be saved</td>
<td>Make <code>workspace/dashboard/</code> writable: <code>chmod -R u+w workspace/dashboard</code></td>
</tr>
<tr>
<td>AI provider validate shows red</td>
<td>Wrong base URL or invalid key</td>
<td>Recheck URL/key, click Validate again. The error detail tells you what failed.</td>
</tr>
<tr>
<td>All probes red on Health page</td>
<td><code>security.allow_local_targets=false</code> + your services on local IPs</td>
<td>Toggle on under Settings → Services → Security</td>
</tr>
<tr>
<td>Login form rejects valid password</td>
<td>Account lockout (5 failed attempts → 15 min lock)</td>
<td>Wait 15 minutes</td>
</tr>
<tr>
<td>Page is blank, no error</td>
<td>PHP error went to log, not browser</td>
<td>Check your terminal — PHP errors print there</td>
</tr>
<tr>
<td>WSL: <code>http://127.0.0.1:8081</code> doesn't load in Windows browser</td>
<td>Old WSL versions sometimes need port forwarding</td>
<td>Try <code>http://localhost:8081</code> instead, or upgrade WSL: <code>wsl --update</code></td>
</tr>
</table>

<br>

---

## 🔄 Updating

```bash
cd kali
git pull
```

Your data is safe. `settings.json`, `secrets.json`, `auth.db`, and the memory database are all gitignored. New schema keys auto-fill from `settings.example.json` on next dashboard load.

<br>

---

## 🗑️ Uninstalling

Kali leaves nothing behind outside its own folder.

```bash
# 1. Stop services (if you set them up)
systemctl --user stop kali-dashboard 2>/dev/null     # Linux
launchctl unload ~/Library/LaunchAgents/com.kali.dashboard.plist 2>/dev/null  # Mac

# 2. Delete the directory
rm -rf ~/kali
```

Done. No registry entries, no dotfiles in your home, no traces.

<br>

---

## ✅ Verification (optional but recommended)

After install:

```bash
cd kali
scripts/verify-vow-untouched.sh           # confirms vow files intact
scripts/verify-no-hardcoded-literals.sh   # confirms migration complete
```

Both should return ✅. If either fails, your install was modified — see script output.

<br>

---

## 🆘 Need help?

Open an issue at **https://github.com/YOURUSERNAME/kali/issues**. Include:

- 🖥️ **Platform** (Linux distro / macOS version / WSL Ubuntu version)
- 🐘 **PHP version** (`php --version`)
- 🐍 **Python version** (`python3 --version`)
- 💥 **Exact command that failed**
- 📋 **Error message** from the PHP terminal

<br>

<div align="center">

### Welcome aboard. ⚔️

</div>
