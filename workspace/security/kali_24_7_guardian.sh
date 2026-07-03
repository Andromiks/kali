#!/bin/bash
# KALI 24/7 LOGIN GUARDIAN - Continuous Monitoring
# Watches ALL login vectors: GUI, TTY, SSH, Sudo, Terminals

WORKSPACE="/home/kali/.openclaw/workspace"
LOG_DIR="$WORKSPACE/security/logins"
ALERT_FILE="$LOG_DIR/active_alerts.log"
SESSION_LOG="$LOG_DIR/sessions.log"
BASELINE_SESSIONS="$LOG_DIR/baseline_sessions.txt"

mkdir -p "$LOG_DIR"

# Telegram alert function
alert_master() {
    local msg="$1"
    local priority="$2"
    local timestamp=$(date '+%Y-%m-%d %H:%M:%S')
    echo "[$timestamp] $priority: $msg" >> "$ALERT_FILE"
    
    # Write to temp file for OpenClaw to pick up and send
    echo "$msg" > /tmp/kali_guardian_alert.txt
    echo "$timestamp|$priority|$msg" >> /tmp/kali_alert_queue.txt
}

# Log current sessions for comparison
log_sessions() {
    who > "$BASELINE_SESSIONS" 2>/dev/null
    w >> "$BASELINE_SESSIONS" 2>/dev/null
}

# Check for new sessions
monitor_sessions() {
    local current="$LOG_DIR/current_sessions.tmp"
    local last="$LOG_DIR/last_sessions.tmp"
    
    who > "$current" 2>/dev/null
    
    if [ -f "$last" ]; then
        # Compare to find new entries
        new_sessions=$(diff "$last" "$current" 2>/dev/null | grep "^>" || true)
        if [ ! -z "$new_sessions" ]; then
            user=$(echo "$new_sessions" | head -1 | awk '{print $1}')
            tty=$(echo "$new_sessions" | head -1 | awk '{print $2}')
            time=$(echo "$new_sessions" | head -1 | awk '{print $3, $4}')
            
            if [ "$user" == "kali" ]; then
                echo "[$(date '+%Y-%m-%d %H:%M:%S')] Session opened: $user on $tty at $time" >> "$SESSION_LOG"
            else
                alert_master "🚨 NEW SESSION FROM USER '$user' on $tty at $time" "CRITICAL"
            fi
        fi
    fi
    
    cp "$current" "$last" 2>/dev/null
}

# Monitor auth.log for all authentication events
monitor_auth() {
    sudo tail -n 0 -f /var/log/auth.log 2>/dev/null | while read line; do
        timestamp=$(date '+%Y-%m-%d %H:%M:%S')
        
        # LightDM / GUI logins
        if echo "$line" | grep -q "lightdm"; then
            if echo "$line" | grep -qi "session opened"; then
                user=$(echo "$line" | grep -oP 'user \K\w+' || echo "unknown")
                echo "$timestamp - GUI LOGIN: $user via LightDM" >> "$SESSION_LOG"
                if [ "$user" != "kali" ] && [ "$user" != "lightdm" ]; then
                    alert_master "🚨 GUI LOGIN BY '$user' - NOT KALI" "CRITICAL"
                fi
            fi
        fi
        
        # SSH activity (even if disabled now, monitor if enabled later)
        if echo "$line" | grep -q "sshd"; then
            if echo "$line" | grep -q "Accepted"; then
                user=$(echo "$line" | grep -oP '(?<=for )\w+')
                ip=$(echo "$line" | grep -oP '(?<=from )[\d.]+')
                echo "$timestamp - SSH: $user from $ip" >> "$SESSION_LOG"
                alert_master "⚠️ SSH LOGIN: $user from $ip" "WARNING"
            fi
            if echo "$line" | grep -q "Failed"; then
                ip=$(echo "$line" | grep -oP '(?<=from )[\d.]+')
                echo "$timestamp - SSH FAILED from $ip" >> "$SESSION_LOG"
                alert_master "🔥 SSH ATTEMPT from $ip" "WARNING"
            fi
        fi
        
        # Sudo commands
        if echo "$line" | grep -q "COMMAND="; then
            cmd=$(echo "$line" | grep -oP '(?<=COMMAND=).*')
            echo "$timestamp - SUDO CMD: $cmd" >> "$SESSION_LOG"
        fi
        
        # New user sessions (pam)
        if echo "$line" | grep -q "pam_unix.*session opened"; then
            user=$(echo "$line" | grep -oP 'for user \K\w+' | head -1)
            if [ ! -z "$user" ] && [ "$user" != "kali" ]; then
                alert_master "🚨 NEW USER SESSION: '$user'" "CRITICAL"
            fi
        fi
    done
}

# Monitor TTY/console logins via audit if available
monitor_tty() {
    # Check for new getty/login processes
    while true; do
        new_ttys=$(ps aux 2>/dev/null | grep -E "(getty|login)" | grep -v grep || true)
        if [ ! -z "$new_ttys" ]; then
            echo "[$(date '+%Y-%m-%d %H:%M:%S')] TTY activity detected" >> "$SESSION_LOG"
        fi
        sleep 5
    done
}

# Heartbeat - log that guardian is alive every 5 minutes
heartbeat() {
    while true; do
        echo "[$(date '+%Y-%m-%d %H:%M:%S')] Guardian heartbeat - watching $(who | wc -l) active sessions" >> "$SESSION_LOG"
        sleep 300
    done
}

# Main execution
echo "=== KALI 24/7 GUARDIAN STARTED $(date) ===" >> "$SESSION_LOG"
alert_master "🛡️ 24/7 Guardian activated - monitoring all logins" "INFO"

# Start all monitors in background
monitor_auth &
AUTH_PID=$!
monitor_tty &
TTY_PID=$!
heartbeat &
HB_PID=$!

# Session check every 10 seconds
while true; do
    monitor_sessions
    sleep 10
done &
SESSION_PID=$!

# Save PIDs for management
echo "$AUTH_PID $TTY_PID $HB_PID $SESSION_PID" > "$LOG_DIR/guardian_pids.txt"
echo "Guardian running with PIDs: $AUTH_PID $TTY_PID $HB_PID $SESSION_PID"

# Wait for all background processes
wait
