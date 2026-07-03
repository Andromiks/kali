#!/bin/bash
# Kali Exec Approvals — Boot Sync
# Restores exec-approvals.json from SQLite on every boot.
# Protects against OpenClaw updates wiping the allowlist.
# Add to cron @reboot or systemd.

SCRIPT_DIR="/home/kali/.openclaw/workspace"

echo "[$(date)] Syncing exec approvals from SQLite to JSON..."
python3 "$SCRIPT_DIR/kali_exec_approvals.py" --sync
echo "[$(date)] Done."
