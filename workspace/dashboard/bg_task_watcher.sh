#!/bin/bash
# Background Task Watcher — picks up .request files and runs them
# Runs as a background daemon, checks every 2 seconds
# Started by systemd or the alive daemon

TASK_DIR="/home/kali/.openclaw/workspace/dashboard/bg_tasks"
BG_RUNNER="/home/kali/.openclaw/workspace/dashboard/bg_run.sh"
LOG="/tmp/bg_task_watcher.log"

mkdir -p "$TASK_DIR"

log() {
    echo "[$(date '+%H:%M:%S')] $1" >> "$LOG"
}

log "Background task watcher started"

while true; do
    # Look for .request files
    for req in "$TASK_DIR"/*.request; do
        [ -f "$req" ] || continue

        # Parse the request
        TASK_ID=$(python3 -c "import json; d=json.load(open('$req')); print(d['task_id'])" 2>/dev/null)
        COMMAND=$(python3 -c "import json; d=json.load(open('$req')); print(d['command'])" 2>/dev/null)

        if [ -z "$TASK_ID" ] || [ -z "$COMMAND" ]; then
            log "Invalid request file: $req"
            rm -f "$req"
            continue
        fi

        log "Starting task $TASK_ID: $COMMAND"

        # Remove request file immediately (so we don't pick it up again)
        rm -f "$req"

        # Run the task in background
        bash "$BG_RUNNER" "$TASK_ID" "$TASK_DIR" "$COMMAND" &

        log "Task $TASK_ID launched (PID $!)"
    done

    sleep 2
done
