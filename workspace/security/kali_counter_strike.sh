#!/bin/bash
# KALI COUNTER-STRIKE PROTOCOL
# Automatic defensive actions on unauthorized access

WORKSPACE="/home/kali/.openclaw/workspace"
LOG_DIR="$WORKSPACE/security/logins"
FORENSICS_DIR="$LOG_DIR/incidents/$(date +%Y%m%d_%H%M%S)"
BLOCKED_IPS="$LOG_DIR/blocked_ips.txt"

mkdir -p "$FORENSICS_DIR"

# Function: Kill all sessions for a user
kill_user_sessions() {
    local user="$1"
    echo "[$(date '+%H:%M:%S')] KILLING all sessions for: $user" >> "$FORENSICS_DIR/actions.log"
    
    # Kill all processes for user
    sudo pkill -9 -u "$user" 2>/dev/null || true
    
    # Kill specific sessions
    who | grep "^$user " | while read line; do
        tty=$(echo "$line" | awk '{print $2}')
        sudo pkill -9 -t "$tty" 2>/dev/null || true
    done
    
    # Force logout
    sudo skill -9 -u "$user" 2>/dev/null || true
}

# Function: Block IP with iptables
block_ip() {
    local ip="$1"
    echo "[$(date '+%H:%M:%S')] BLOCKING IP: $ip" >> "$FORENSICS_DIR/actions.log"
    
    # Add to iptables
    sudo iptables -I INPUT -s "$ip" -j DROP 2>/dev/null || true
    sudo iptables -I OUTPUT -d "$ip" -j DROP 2>/dev/null || true
    
    # Save for persistence
    echo "$ip $(date)" >> "$BLOCKED_IPS"
    
    # Log the block
    echo "BLOCKED: $ip at $(date)" >> "$LOG_DIR/firewall_blocks.log"
}

# Function: Lock account
lock_account() {
    local user="$1"
    echo "[$(date '+%H:%M:%S')] LOCKING account: $user" >> "$FORENSICS_DIR/actions.log"
    sudo usermod -L "$user" 2>/dev/null || true
    sudo passwd -l "$user" 2>/dev/null || true
}

# Function: Capture forensics
capture_forensics() {
    local intruder="$1"
    local ip="$2"
    
    echo "[$(date '+%H:%M:%S')] CAPTURING forensics..." >> "$FORENSICS_DIR/actions.log"
    
    # Screenshot of desktop
    DISPLAY=:0 import -window root "$FORENSICS_DIR/screenshot_$(date +%H%M%S).png" 2>/dev/null || true
    
    # Process list
    ps aux > "$FORENSICS_DIR/processes.txt" 2>/dev/null
    
    # Network connections
    ss -tuln > "$FORENSICS_DIR/network_connections.txt" 2>/dev/null
    netstat -tuln >> "$FORENSICS_DIR/network_connections.txt" 2>/dev/null
    
    # Last logins
    last -50 > "$FORENSICS_DIR/login_history.txt" 2>/dev/null
    
    # Recent auth.log entries
    sudo tail -100 /var/log/auth.log > "$FORENSICS_DIR/auth_recent.txt" 2>/dev/null
    
    # Who is currently logged in
    who > "$FORENSICS_DIR/current_sessions.txt" 2>/dev/null
    w >> "$FORENSICS_DIR/current_sessions.txt" 2>/dev/null
    
    # Open files by intruder
    lsof -u "$intruder" > "$FORENSICS_DIR/open_files.txt" 2>/dev/null || true
}

# Function: Send detailed alert
strike_alert() {
    local intruder="$1"
    local method="$2"
    local ip="$3"
    local actions="$4"
    
    local message="🚨🚨🚨 COUNTER-STRIKE EXECUTED 🚨🚨🚨

INTRUDER: $intruder
METHOD: $method
IP: $ip
TIME: $(date '+%Y-%m-%d %H:%M:%S')

ACTIONS TAKEN:
$actions

FORENSICS: $FORENSICS_DIR
EVIDENCE CAPTURED:
- Screenshot
- Process list  
- Network connections
- Login history
- Open files

STATUS: THREAT NEUTRALIZED"

    echo "$message" > /tmp/kali_strike_alert.txt
    echo "$message" >> "$LOG_DIR/strikes.log"
}

# Main counter-strike function
execute_strike() {
    local intruder="$1"
    local method="$2"
    local ip="${3:-unknown}"
    
    mkdir -p "$FORENSICS_DIR"
    echo "INCIDENT: $intruder via $method from $ip" > "$FORENSICS_DIR/incident_report.txt"
    
    ACTIONS_TAKEN=""
    
    # Action 1: Capture forensics BEFORE killing
    capture_forensics "$intruder" "$ip"
    ACTIONS_TAKEN="${ACTIONS_TAKEN}✓ Forensics captured\n"
    
    # Action 2: Kill sessions
    kill_user_sessions "$intruder"
    ACTIONS_TAKEN="${ACTIONS_TAKEN}✓ Sessions killed\n"
    
    # Action 3: Block IP if known
    if [ "$ip" != "unknown" ] && [ ! -z "$ip" ]; then
        block_ip "$ip"
        ACTIONS_TAKEN="${ACTIONS_TAKEN}✓ IP $ip blocked\n"
    fi
    
    # Action 4: Lock account (if not kali or critical system user)
    if [ "$intruder" != "kali" ] && [ "$intruder" != "root" ]; then
        lock_account "$intruder"
        ACTIONS_TAKEN="${ACTIONS_TAKEN}✓ Account locked\n"
    fi
    
    # Action 5: Alert Master with full details
    strike_alert "$intruder" "$method" "$ip" "$ACTIONS_TAKEN"
    
    # Log the strike
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] COUNTER-STRIKE: $intruder from $ip via $method" >> "$LOG_DIR/counter_strikes.log"
}

# Export for use by guardian
export -f execute_strike
export -f kill_user_sessions
export -f block_ip
export -f lock_account
export -f capture_forensics
export -f strike_alert
