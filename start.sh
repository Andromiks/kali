#!/usr/bin/env bash
#
# start.sh — Launch the Kali dashboard with a friendly welcome banner.
#
# Usage:
#   ./start.sh              # binds to 0.0.0.0:8081 (LAN-accessible)
#   ./start.sh 127.0.0.1    # localhost only
#   ./start.sh 0.0.0.0 8443 # custom port
#
# Run from the repo root (the directory containing this script).

set -euo pipefail

HOST="${1:-0.0.0.0}"
PORT="${2:-8081}"

# Resolve the dashboard directory regardless of where we're run from
SCRIPT_DIR="$( cd "$( dirname "${BASH_SOURCE[0]}" )" &> /dev/null && pwd )"
DASHBOARD_DIR="$SCRIPT_DIR/workspace/dashboard"

if [[ ! -d "$DASHBOARD_DIR" ]]; then
    echo "❌ Cannot find $DASHBOARD_DIR"
    echo "   Make sure you're running start.sh from the Kali repo root."
    exit 1
fi

# ── Legacy path compatibility ───────────────────────────────────────────
# Some autonomous daemons reference the maintainer's original absolute
# path (/home/kali/.openclaw/). We handle this transparently so the user
# never has to think about it:
#
#  1. If the user IS `kali` and $HOME/.openclaw doesn't exist, symlink
#     it to this checkout. (No sudo needed — it's in their own home.)
#  2. If the user is someone else, we print the one-line sudo command
#     that would enable the compat path — and note that the dashboard
#     works fine either way.
#
# A proper path abstraction lands in v10.8; this bridges v10.7.5.
if [[ "${USER:-$(id -un)}" == "kali" ]]; then
    LEGACY="$HOME/.openclaw"
    if [[ ! -e "$LEGACY" && "$SCRIPT_DIR" != "$LEGACY" ]]; then
        ln -sf "$SCRIPT_DIR" "$LEGACY" 2>/dev/null && \
            echo "  ↪ Created compatibility symlink: $LEGACY → $SCRIPT_DIR"
    fi
else
    LEGACY_TARGET="/home/kali/.openclaw"
    if [[ ! -e "$LEGACY_TARGET" ]]; then
        cat <<EOF
${C_YELLOW:-}  ℹ  Heads up: you're running as user '$(id -un)', not 'kali'.
     The dashboard will work fine, but some autonomous daemons
     hardcode $LEGACY_TARGET as an absolute path.
     If you want those to work too, run once:
${C_RESET:-}
       sudo mkdir -p /home/kali && sudo ln -sf "$SCRIPT_DIR" "$LEGACY_TARGET"

EOF
    fi
fi

# ── Make the bundled `kali` CLI executable ──────────────────────────────
# tar preserves the bit, but extracting from a non-Unix system or some
# package managers strip it. Cheap to set every launch; idempotent.
KALI_BIN="$SCRIPT_DIR/workspace/_kali_independence/bin/kali"
if [[ -f "$KALI_BIN" ]]; then
    chmod +x "$KALI_BIN" 2>/dev/null || true
fi

# ── Detect the LAN IP so we can show the user a working link ────────────
# ip -4 -o addr handles most Linux setups; falls back gracefully.
LAN_IP=""
if command -v ip >/dev/null 2>&1; then
    LAN_IP=$(ip -4 -o addr show scope global 2>/dev/null \
             | awk '{print $4}' | cut -d/ -f1 | head -n1)
fi
[[ -z "$LAN_IP" ]] && LAN_IP=$(hostname -I 2>/dev/null | awk '{print $1}')
[[ -z "$LAN_IP" ]] && LAN_IP="<your-vm-ip>"

# ── Pretty banner (ANSI colors) ─────────────────────────────────────────
C_CYAN=$'\033[1;36m'
C_PURPLE=$'\033[1;35m'
C_GREEN=$'\033[1;32m'
C_DIM=$'\033[0;90m'
C_BOLD=$'\033[1m'
C_RESET=$'\033[0m'

clear 2>/dev/null || true
cat <<EOF

${C_PURPLE}╭─────────────────────────────────────────────────────────╮
│                                                         │
│   ${C_BOLD}${C_CYAN}██╗  ██╗ █████╗ ██╗     ██╗${C_RESET}${C_PURPLE}                            │
│   ${C_BOLD}${C_CYAN}██║ ██╔╝██╔══██╗██║     ██║${C_RESET}${C_PURPLE}                            │
│   ${C_BOLD}${C_CYAN}█████╔╝ ███████║██║     ██║${C_RESET}${C_PURPLE}                            │
│   ${C_BOLD}${C_CYAN}██╔═██╗ ██╔══██║██║     ██║${C_RESET}${C_PURPLE}                            │
│   ${C_BOLD}${C_CYAN}██║  ██╗██║  ██║███████╗██║${C_RESET}${C_PURPLE}                            │
│   ${C_BOLD}${C_CYAN}╚═╝  ╚═╝╚═╝  ╚═╝╚══════╝╚═╝${C_RESET}${C_PURPLE}                            │
│                                                         │
│        ${C_RESET}${C_DIM}Your AI. On your machine.${C_PURPLE}                       │
│                                                         │
╰─────────────────────────────────────────────────────────╯${C_RESET}

  ${C_GREEN}✓${C_RESET} Dashboard is starting…
  ${C_GREEN}✓${C_RESET} Listening on ${C_BOLD}${HOST}:${PORT}${C_RESET}

  ${C_BOLD}${C_CYAN}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${C_RESET}
  ${C_BOLD}  Open Kali in your browser:${C_RESET}

      ${C_CYAN}➜${C_RESET}  ${C_BOLD}http://localhost:${PORT}${C_RESET}     ${C_DIM}(if browsing on this machine)${C_RESET}
      ${C_CYAN}➜${C_RESET}  ${C_BOLD}http://${LAN_IP}:${PORT}${C_RESET}     ${C_DIM}(from any device on this network)${C_RESET}

  ${C_BOLD}${C_CYAN}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${C_RESET}

  ${C_DIM}First time? Kali will walk you through setup.${C_RESET}
  ${C_DIM}Press Ctrl+C here to stop the server.${C_RESET}

EOF

# ── Auto-open the browser if we're on a desktop ─────────────────────────
# Try a few openers in order (xdg-open works on most Linux desktops, but
# we also handle macOS and a typical headless server). Silent failure: if
# no GUI is available, the printed URL above is plenty.
open_url() {
    local url="$1"
    if command -v xdg-open >/dev/null 2>&1 && [[ -n "${DISPLAY:-${WAYLAND_DISPLAY:-}}" ]]; then
        (sleep 1.5 && xdg-open "$url" >/dev/null 2>&1) &
        return
    fi
    if command -v open >/dev/null 2>&1 && [[ "$(uname)" == "Darwin" ]]; then
        (sleep 1.5 && open "$url" >/dev/null 2>&1) &
        return
    fi
}

# Skip auto-open if user passes --no-open or sets KALI_NO_OPEN=1
if [[ "${KALI_NO_OPEN:-0}" != "1" ]] && [[ "${3:-}" != "--no-open" ]]; then
    open_url "http://localhost:${PORT}"
fi

# ── Hand off to PHP ─────────────────────────────────────────────────────
exec php -S "${HOST}:${PORT}" -t "$DASHBOARD_DIR"
