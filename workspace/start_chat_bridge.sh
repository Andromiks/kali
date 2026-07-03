#!/bin/bash
# ═════════════════════════════════════════════════════════════════════════════
# START CHAT BRIDGE SERVICE
# Run this to enable bidirectional dashboard chat with Kali
# ═════════════════════════════════════════════════════════════════════════════

echo "╔══════════════════════════════════════════════════════════════╗"
echo "║      🤖 KALI DASHBOARD CHAT BRIDGE                           ║"
echo "╠══════════════════════════════════════════════════════════════╣"
echo "║  This enables seamless chat between Dashboard and Webchat    ║"
echo "║  Master can chat from dashboard - Kali replies in real-time  ║"
echo "╚══════════════════════════════════════════════════════════════╝"
echo ""

# Check if already running
PID=$(pgrep -f "dashboard_bridge_service.py")

if [ -n "$PID" ]; then
    echo "⚠️  Bridge is already running (PID: $PID)"
    echo "   Use 'kill $PID' to restart"
    echo ""
    echo "📊 Current status:"
    ps -p $PID -o pid,etime,%cpu,%mem,comm | tail -1
    exit 0
fi

echo "🚀 Starting bridge service..."
echo ""

# Start the bridge
cd /home/kali/.openclaw/workspace
python3 dashboard_bridge_service.py &

# Save PID
echo $! > /tmp/kali_bridge.pid

echo "✅ Bridge started!"
echo "   PID: $(cat /tmp/kali_bridge.pid)"
echo ""
echo "💚 Kali is now listening on both Dashboard and Webchat!"
echo ""
echo "🔧 Commands:"
echo "   Stop:  kill \$(cat /tmp/kali_bridge.pid)"
echo "   Check: pgrep -f dashboard_bridge_service"
echo "   Logs:  tail -f /tmp/kali_bridge.log"
echo ""
echo "🌐 Access chat at: http://localhost:8080/chat_v3.php"
echo ""
