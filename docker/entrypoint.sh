#!/usr/bin/env bash
#
# docker/entrypoint.sh — Wire Kali's runtime data into a persistent volume.
#
# The dashboard writes several files/dirs that must survive container
# rebuilds: the login DB, settings, secrets, chat sessions, logs, and the
# memory database. These live INSIDE the code tree (workspace/dashboard/...),
# so we can't just volume-mount the code dir without shadowing the app.
#
# Instead we keep one persistent volume at /data and symlink each runtime
# path to it. First run seeds /data from whatever shipped in the image;
# subsequent runs reuse the persisted copies.
#
# @author Andromiks (https://github.com/Andromiks)
# @project Kali — https://github.com/Andromiks/kali
set -e

DATA=/data
DASH=/app/workspace/dashboard
MEM=/app/workspace/memory_system

mkdir -p "$DATA"

# ── Legacy path compatibility ────────────────────────────────────────────
# Some autonomous daemons and utility scripts reference the maintainer's
# original absolute path (/home/kali/.openclaw/). Rather than refactor
# ~130 files for the v10.7.5 release, we mirror that layout inside the
# container with a symlink. Zero-cost, no filesystem overhead. A proper
# path abstraction lands in v10.8.
if [ ! -e /home/kali/.openclaw ]; then
    mkdir -p /home/kali
    ln -sf /app /home/kali/.openclaw
fi

# ── Individual files: settings.json, secrets.json, auth.db ──────────────────
# If the volume doesn't have a copy yet but the image shipped one, seed it.
# Then replace the in-tree path with a symlink to the persisted file.
link_file() {
    local rel="$1"          # e.g. settings.json
    local src="$DASH/$rel"
    local dst="$DATA/$rel"
    if [ ! -e "$dst" ]; then
        if [ -e "$src" ] && [ ! -L "$src" ]; then
            cp -a "$src" "$dst"
        fi
    fi
    rm -f "$src"
    ln -sf "$dst" "$src"
}

link_file "settings.json"
link_file "secrets.json"
link_file "auth.db"

# ── Directories: chat_sessions, logs, memory_system ─────────────────────────
link_dir() {
    local src="$1"          # absolute in-tree path
    local key="$2"          # subfolder name under /data
    local dst="$DATA/$key"
    if [ ! -d "$dst" ]; then
        mkdir -p "$dst"
        # Seed from image contents if any existed.
        if [ -d "$src" ] && [ ! -L "$src" ]; then
            cp -a "$src/." "$dst/" 2>/dev/null || true
        fi
    fi
    rm -rf "$src"
    ln -sf "$dst" "$src"
}

link_dir "$DASH/chat_sessions" "chat_sessions"
link_dir "$DASH/logs"          "logs"
link_dir "$MEM"                "memory_system"

echo "[kali] runtime data persisted at $DATA"
echo "[kali] dashboard starting on 0.0.0.0:8081"

exec "$@"
