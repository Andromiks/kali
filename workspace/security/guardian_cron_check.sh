#!/bin/bash
# Cron-based guardian check - runs every minute to ensure monitoring is active

PID_FILE="/home/kali/.openclaw/workspace/security/logins/guardian_pids.txt"
GUARDIAN_SCRIPT="/home/kali/.openclaw/workspace/security/kali_24_7_guardian.sh"

# Check if guardian is running
if [ -f "$PID_FILE" ]; then
    read -r PIDS < "$PID_FILE"
    still_running=0
    for pid in $PIDS; do
        if ps -p "$pid" > /dev/null 2>&1; then
            still_running=1
        fi
    done
    
    if [ "$still_running" -eq 0 ]; then
        # Guardian died, restart it
        echo "[$(date)] Guardian not running - RESTARTING" >> /home/kali/.openclaw/workspace/security/logins/restarts.log
        nohup sudo bash "$GUARDIAN_SCRIPT" > /dev/null 2>&1 &
    fi
else
    # No PID file, start fresh
    echo "[$(date)] Guardian not found - STARTING" >> /home/kali/.openclaw/workspace/security/logins/restarts.log
    nohup sudo bash "$GUARDIAN_SCRIPT" > /dev/null 2>&1 &
fi
