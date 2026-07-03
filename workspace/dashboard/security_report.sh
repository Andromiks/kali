#!/bin/bash
# ============================================================
# KALI WEEKLY SECURITY REPORT
# Generates a comprehensive security status report
# Run manually or via cron: 0 9 * * 1 /path/to/security_report.sh
# ============================================================

REPORT_DIR="/home/kali/Desktop/KNOWLEDGE/Security/reports"
mkdir -p "$REPORT_DIR"

DATE=$(date '+%Y-%m-%d')
REPORT_FILE="$REPORT_DIR/security_report_${DATE}.md"

echo "# 🛡️ Weekly Security Report — $DATE" > "$REPORT_FILE"
echo "" >> "$REPORT_FILE"
echo "**Generated**: $(date '+%Y-%m-%d %H:%M:%S')" >> "$REPORT_FILE"
echo "**Host**: $(hostname)" >> "$REPORT_FILE"
echo "" >> "$REPORT_FILE"
echo "---" >> "$REPORT_FILE"
echo "" >> "$REPORT_FILE"

# === FIREWALL STATUS ===
echo "## 🔥 Firewall Status" >> "$REPORT_FILE"
echo '```' >> "$REPORT_FILE"
sudo ufw status verbose 2>&1 >> "$REPORT_FILE"
echo '```' >> "$REPORT_FILE"
echo "" >> "$REPORT_FILE"

# === SSH CONFIG ===
echo "## 🔑 SSH Configuration" >> "$REPORT_FILE"
echo '```' >> "$REPORT_FILE"
sudo sshd -T 2>/dev/null | grep -E "^(permitrootlogin|passwordauthentication|pubkeyauthentication|maxauthtries|maxsessions|x11forwarding|allowagentforwarding)" >> "$REPORT_FILE"
echo '```' >> "$REPORT_FILE"
echo "" >> "$REPORT_FILE"

# === LISTENING PORTS ===
echo "## 🔌 Listening Ports" >> "$REPORT_FILE"
echo "" >> "$REPORT_FILE"
echo "| Port | Address | Process |" >> "$REPORT_FILE"
echo "|------|---------|---------|" >> "$REPORT_FILE"
sudo ss -tlnp 2>/dev/null | grep LISTEN | while read -r line; do
    addr_port=$(echo "$line" | awk '{print $4}')
    addr=$(echo "$addr_port" | rev | cut -d: -f2- | rev)
    port=$(echo "$addr_port" | rev | cut -d: -f1 | rev)
    proc=$(echo "$line" | grep -oP 'users:\(\("\K[^"]+' || echo "unknown")
    exposed=""
    if [[ "$addr" == "0.0.0.0" || "$addr" == "*" || "$addr" == "::" ]]; then
        exposed=" ⚠️"
    fi
    echo "| $port | $addr$exposed | $proc |" >> "$REPORT_FILE"
done
echo "" >> "$REPORT_FILE"

# === FAIL2BAN STATUS ===
echo "## 🚫 Fail2Ban Status" >> "$REPORT_FILE"
if command -v fail2ban-client &>/dev/null; then
    echo '```' >> "$REPORT_FILE"
    sudo fail2ban-client status 2>&1 >> "$REPORT_FILE"
    echo "" >> "$REPORT_FILE"
    # Get banned IPs per jail
    for jail in $(sudo fail2ban-client status 2>/dev/null | grep "Jail list" | sed 's/.*://;s/,/ /g'); do
        echo "--- Jail: $jail ---" >> "$REPORT_FILE"
        sudo fail2ban-client status "$jail" 2>&1 >> "$REPORT_FILE"
        echo "" >> "$REPORT_FILE"
    done
    echo '```' >> "$REPORT_FILE"
else
    echo "❌ Fail2Ban is not installed" >> "$REPORT_FILE"
fi
echo "" >> "$REPORT_FILE"

# === SECURITY MODE ===
echo "## ⚔️ Lockdown Mode" >> "$REPORT_FILE"
STATE_FILE="/home/kali/Desktop/KNOWLEDGE/Security/state/current_mode.json"
if [ -f "$STATE_FILE" ]; then
    MODE=$(python3 -c "import json; d=json.load(open('$STATE_FILE')); print(d.get('mode','UNKNOWN'))" 2>/dev/null)
    SINCE=$(python3 -c "import json; d=json.load(open('$STATE_FILE')); print(d.get('since','unknown'))" 2>/dev/null)
    echo "- **Current Mode**: $MODE" >> "$REPORT_FILE"
    echo "- **Since**: $SINCE" >> "$REPORT_FILE"
else
    echo "- State file not found" >> "$REPORT_FILE"
fi
echo "" >> "$REPORT_FILE"

# === PENDING UPDATES ===
echo "## 📦 Pending Updates" >> "$REPORT_FILE"
UPDATES=$(apt list --upgradable 2>/dev/null | grep -c upgradable)
echo "- **Pending packages**: $UPDATES" >> "$REPORT_FILE"
echo "" >> "$REPORT_FILE"

# === RECENT AUTH FAILURES ===
echo "## 🔐 Recent Auth Failures (last 7 days)" >> "$REPORT_FILE"
if [ -f /var/log/auth.log ]; then
    FAILED=$(grep -c "Failed password" /var/log/auth.log 2>/dev/null || echo "0")
    INVALID=$(grep -c "Invalid user" /var/log/auth.log 2>/dev/null || echo "0")
    echo "- **Failed password attempts**: $FAILED" >> "$REPORT_FILE"
    echo "- **Invalid user attempts**: $INVALID" >> "$REPORT_FILE"
    echo "" >> "$REPORT_FILE"
    # Top offending IPs
    echo "**Top offending IPs:**" >> "$REPORT_FILE"
    echo '```' >> "$REPORT_FILE"
    grep "Failed password" /var/log/auth.log 2>/dev/null | grep -oP 'from \K[\d.]+' | sort | uniq -c | sort -rn | head -10 >> "$REPORT_FILE"
    echo '```' >> "$REPORT_FILE"
else
    echo "- Auth log not accessible" >> "$REPORT_FILE"
fi
echo "" >> "$REPORT_FILE"

# === DISK USAGE ===
echo "## 💾 Disk Usage" >> "$REPORT_FILE"
echo '```' >> "$REPORT_FILE"
df -h / /home 2>/dev/null | head -5 >> "$REPORT_FILE"
echo '```' >> "$REPORT_FILE"
echo "" >> "$REPORT_FILE"

# === LAST LOGINS ===
echo "## 👤 Recent Logins" >> "$REPORT_FILE"
echo '```' >> "$REPORT_FILE"
last -n 10 2>/dev/null >> "$REPORT_FILE"
echo '```' >> "$REPORT_FILE"
echo "" >> "$REPORT_FILE"

echo "---" >> "$REPORT_FILE"
echo "*Report generated automatically by security_report.sh*" >> "$REPORT_FILE"

echo "✅ Report saved: $REPORT_FILE"
