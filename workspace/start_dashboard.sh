#!/bin/bash
cd /home/kali/.openclaw/workspace
python3 dashboard_server.py > /tmp/dashboard.log 2>&1 &
echo $! > /tmp/dashboard.pid
echo "Dashboard started on PID $(cat /tmp/dashboard.pid)"
sleep 2
echo "Status:"
curl -s http://localhost:8000/api/status | head -c 100
echo ""
