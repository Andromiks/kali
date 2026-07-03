#!/bin/bash
# KALI LOGIN MONITOR - HIGH PRIORITY SECURITY
# Tracks all logins and sends alerts for suspicious activity

LOG_FILE="/home/kali/.openclaw/workspace/security/logins/login_log_$(date +%Y%m%d).txt"
ALERT_LOG="/home/kali/.openclaw/workspace/security/logins/alerts.txt"
KNOWN_IPS_FILE="/home/kali/.openclaw/workspace/security/known_ips.txt"

# Create directories if missing
mkdir -p /home/kali/.openclaw/workspace/security/logins

# Function to send Telegram alert
send_alert() {
    local message="$1"
    local priority="$2"
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] $priority: $message" >> "$ALERT_LOG"
    # OpenClaw will handle the actual Telegram send
    echo "$message" > /tmp/kali_security_alert.txt
}

# Monitor auth.log for new entries
sudo tail -n 0 -f /var/log/auth.log 2>/dev/null | while read line; do
    # Check for SSH activity
    if echo "$line" | grep -q "sshd"; then
        timestamp=$(date '+%Y-%m-%d %H:%M:%S')
        
        # Successful SSH login
        if echo "$line" | grep -q "Accepted"; then
            user=$(echo "$line" | grep -oP '(?<=for )\w+')
            ip=$(echo "$line" | grep -oP '(?<=from )[\d.]+')
            echo "$timestamp - SSH LOGIN: user=$user from=$ip" >> "$LOG_FILE"
            
            # Alert if not kali or not known IP
            if [ "$user" != "kali" ]; then
                send_alert "🚨 UNAUTHORIZED SSH LOGIN: user=$user from=$ip" "CRITICAL"
            elif ! grep -q "$ip" "$KNOWN_IPS_FILE" 2>/dev/null; then
                send_alert "⚠️ SSH from NEW IP: user=$user from=$ip" "WARNING"
            fi
        fi
        
        # Failed SSH attempts
        if echo "$line" | grep -q "Failed"; then
            user=$(echo "$line" | grep -oP '(?<=for )\w+' || echo "unknown")
            ip=$(echo "$line" | grep -oP '(?<=from )[\d.]+' || echo "unknown")
            echo "$timestamp - SSH FAILED: user=$user from=$ip" >> "$LOG_FILE"
            
            # Count recent failures from this IP
            recent_failures=$(grep -c "from $ip" "$LOG_FILE" 2>/dev/null || echo "0")
            if [ "$recent_failures" -gt 3 ]; then
                send_alert "🔥 BRUTE FORCE DETECTED: $recent_failures failed attempts from $ip" "CRITICAL"
            fi
        fi
    fi
    
    # Check for sudo usage
    if echo "$line" | grep -q "sudo:"; then
        timestamp=$(date '+%Y-%m-%d %H:%M:%S')
        user=$(echo "$line" | grep -oP '(?<=USER=)\w+' || echo "root")
        command=$(echo "$line" | grep -oP '(?<=COMMAND=).*' || echo "unknown")
        echo "$timestamp - SUDO: user=$kali ran '$command'" >> "$LOG_FILE"
    fi
done
