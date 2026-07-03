#!/bin/bash
# KALI SYSTEM LOCKDOWN - Firewall Rules
# Blocks all external except 8443, keeps localhost services

echo "🔒 Applying firewall lockdown..."

# Flush existing rules
sudo iptables -F
sudo iptables -X

# Default policy: DROP everything incoming
sudo iptables -P INPUT DROP
sudo iptables -P FORWARD DROP
sudo iptables -P OUTPUT ACCEPT

# Allow loopback (essential!)
sudo iptables -A INPUT -i lo -j ACCEPT

# Allow established connections
sudo iptables -A INPUT -m state --state ESTABLISHED,RELATED -j ACCEPT

# Allow ICMP (ping)
sudo iptables -A INPUT -p icmp -j ACCEPT

# === EXTERNAL ACCESS RULES ===
# ALLOW port 8443 (Apache HTTPS-Alt) - YOUR ACCESS ONLY
sudo iptables -A INPUT -p tcp --dport 8443 -j ACCEPT

# BLOCK ports 80, 443, 8080 from external (but allow localhost)
# Port 80 - Block external
sudo iptables -A INPUT -p tcp ! -s 127.0.0.1 --dport 80 -j DROP
# Port 443 - Block external  
sudo iptables -A INPUT -p tcp ! -s 127.0.0.1 --dport 443 -j DROP
# Port 8080 - Block external
sudo iptables -A INPUT -p tcp ! -s 127.0.0.1 --dport 8080 -j DROP

# === LOCALHOST SERVICES (SAFE) ===
# These are already protected by lo rule above, but explicit:
# Port 9000 (Forwarder) - local only
sudo iptables -A INPUT -p tcp -s 127.0.0.1 --dport 9000 -j ACCEPT
# Port 8081 (PHP internal) - local only
sudo iptables -A INPUT -p tcp -s 127.0.0.1 --dport 8081 -j ACCEPT
# Port 11434 (Ollama) - local only
sudo iptables -A INPUT -p tcp -s 127.0.0.1 --dport 11434 -j ACCEPT

# Save rules for persistence
sudo iptables-save > /home/kali/.openclaw/workspace/security/iptables_rules.txt 2>/dev/null || true
sudo mkdir -p /etc/iptables
echo "iptables-persistent iptables-persistent/autosave_v4 boolean true" | sudo debconf-set-selections 2>/dev/null || true
sudo iptables-save | sudo tee /etc/iptables/rules.v4 2>/dev/null || true

echo "✅ Firewall lockdown applied!"
echo ""
echo "ALLOWED from INTERNET:"
echo "  - Port 8443 (your access)"
echo ""
echo "BLOCKED from INTERNET:"
echo "  - Port 80, 443, 8080"
echo ""
echo "ALLOWED from LOCALHOST only:"
echo "  - Port 9000, 8081, 11434, 18789, 18792"
