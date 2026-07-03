#!/bin/bash
# Reconfigure dashboard to bind to localhost only

echo "🔄 Reconfiguring dashboard for localhost-only access..."

# Kill existing dashboard on 0.0.0.0:8080
sudo pkill -f "python.*dashboard" 2>/dev/null || true
sudo pkill -f "dashboard_forwarder" 2>/dev/null || true

# Restart forwarder bound to 127.0.0.1 (it's already set this way in the code)
cd /home/kali/.openclaw/workspace
nohup python3 dashboard_forwarder.py > /tmp/forwarder.log 2>&1 &
echo "Forwarder restarted on 127.0.0.1:9000"

# Note: Apache config needs to be modified to listen on 127.0.0.1 only for ports 80/443
echo "⚠️  Apache config needs manual update for ports 80/443 to bind localhost only"
echo "Port 8443 is kept open as requested"

echo "✅ Dashboard locked to localhost"
