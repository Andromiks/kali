#!/bin/bash
# KALI 24/7 GUARDIAN v2.0 - WITH COUNTER-STRIKE CAPABILITY
# Watches ALL login vectors and ACTS on threats

WORKSPACE="/home/kali/.openclaw/workspace"
LOG_DIR="$WORKSPACE/security/logins"
ALERT_FILE="$LOG_DIR/active_alerts.log"
SESSION_LOG="$LOG_DIR/sessions.log"
BASELINE_SESSIONS="$LOG_DIR/baseline_sessions.txt"

# Source counter-strike functions
source "$WORKSPACE/security/kali_counter_strike.sh"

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

# COUNTER-STRIKE trigger
trigger_counter_strike() {
    local intruder="$1"
    local method="$2"
    local ip="${3:-unknown}"
    
    echo "[$(date '+%H:%M:%S')] 🚨 COUNTER-STRIKE TRIGGERED for $intruder" >> "$SESSION_LOG"
    
    # Execute full counter-strike protocol
    execute_strike "$intruder" "$method" "$ip"
}

# Check for new sessions - WITH STRIKE CAPABILITY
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
                # 🚨 UNAUTHORIZED USER - COUNTER-STRIKE!
                echo "[$(date '+%H:%M:%S')] 🚨 INTRUDER DETECTED: $user on $tty" >> "$SESSION_LOG"
                alert_master "🚨 INTRUDER LOGIN: '$user' on $tty - STRIKING NOW" "CRITICAL"
                trigger_counter_strike "$user" "SESSION" "unknown"
            fi
        fi
    fi
    
    cp "$current" "$last" 2>/dev/null
}

# Monitor auth.log for all authentication events - WITH STRIKE CAPABILITY
monitor_auth() {
    sudo tail -n 0 -f /var/log/auth.log 2>/dev/null | while read line; do
        timestamp=$(date '+%Y-%m-%d %H:%M:%S')
        
        # LightDM / GUI logins
        if echo "$line" | grep -q "lightdm"; then
            if echo "$line" | grep -qi "session opened"; then
                user=$(echo "$line" | grep -oP 'user \K\w+' || echo "unknown")
                echo "$timestamp - GUI LOGIN: $user via LightDM" >> "$SESSION_LOG"
                if [ "$user" != "kali" ] && [ "$user" != "lightdm" ]; then
                    alert_master "🚨 GUI LOGIN BY '$user' - STRIKING NOW" "CRITICAL"
                    trigger_counter_strike "$user" "GUI/LightDM" "local"
                fi
            fi
        fi
        
        # SSH activity
        if echo "$line" | grep -q "sshd"; then
            if echo "$line" | grep -q "Accepted"; then
                user=$(echo "$line" | grep -oP '(?<=for )\w+')
                ip=$(echo "$line" | grep -oP '(?<=from )[\d.]+')
                echo "$timestamp - SSH: $user from $ip" >> "$SESSION_LOG"
                
                if [ "$user" != "kali" ]; then
                    alert_master "🚨 SSH LOGIN: unauthorized user '$user' from $ip - STRIKING" "CRITICAL"
                    trigger_counter_strike "$user" "SSH" "$ip"
                else
                    # Even kali SSH should trigger warning with IP
                    alert_master "⚠️ SSH login for kali from $ip" "WARNING"
                fi
            fi
            
            if echo "$line" | grep -q "Failed"; then
                ip=$(echo "$line" | grep -oP '(?<=from )[\d.]+')
                user=$(echo "$line" | grep -oP '(?<=for )\w+' || echo "unknown")
                echo "$timestamp - SSH FAILED: $user from $ip" >> "$SESSION_LOG"
                
                # Count recent failures from this IP
                recent_failures=$(grep -c "from $ip" "$SESSION_LOG" 2>/dev/null || echo "0")
                if [ "$recent_failures" -gt 2 ]; then
                    alert_master "🔥 BRUTE FORCE from $ip ($recent_failures attempts) - BLOCKING NOW" "CRITICAL"
                    # Block the IP immediately
                    source "$WORKSPACE/security/kali_counter_strike.sh"
                    block_ip "$ip"
                fi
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
            if [ ! -z "$user" ] && [ "$user" != "kali" ] && [ "$user" != "lightdm" ]; then
                alert_master "🚨 PAM SESSION: '$user' - STRIKING NOW" "CRITICAL"
                trigger_counter_strike "$user" "PAM" "unknown"
            fi
        fi
        
        # Failed authentication attempts
        if echo "$line" | grep -q "authentication failure"; then
            user=$(echo "$line" | grep -oP '(?<=user=)\w+' || echo "unknown")
            echo "$timestamp - AUTH FAILURE: $user" >> "$SESSION_LOG"
        fi
    done
}

# Monitor TTY/console logins
monitor_tty() {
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
        session_count=$(who | wc -l)
        echo "[$(date '+%Y-%m-%d %H:%M:%S')] Guardian heartbeat - watching $session_count sessions" >> "$SESSION_LOG"
        
        # Check for alert queue and process
        if [ -f /tmp/kali_alert_queue.txt ]; then
            while read alert_line; do
                if [ ! -z "$alert_line" ]; then
                    echo "$alert_line" >> "$ALERT_FILE"
                fi
            done < /tmp/kali_alert_queue.txt
            > /tmp/kali_alert_queue.txt
        fi
        
        sleep 300
    done
}

# Main execution
echo "=== KALI 24/7 GUARDIAN v2.0 (ARMED) STARTED $(date) ===" >> "$SESSION_LOG"
echo "COUNTER-STRIKE PROTOCOL: ACTIVE" >> "$SESSION_LOG"
alert_master "🛡️⚔️ Armed Guardian activated - MONITORING & STRIKING" "INFO"

# Start all monitors in background
monitor_auth &
AUTH_PID=$!
monitor_tty &
TTY_PID=$!
heartbeat &
HB_PID=$!

# Session check every 5 seconds (faster for quicker response)
while true; do
    monitor_sessions
    sleep 5
done &
SESSION_PID=$!

# Save PIDs for management
echo "$AUTH_PID $TTY_PID $HB_PID $SESSION_PID" > "$LOG_DIR/guardian_pids.txt"
echo "Armed Guardian running with PIDs: $AUTH_PID $TTY_PID $HB_PID $SESSION_PID"

# Wait for all background processes
wait
