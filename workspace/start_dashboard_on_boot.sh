#!/bin/bash
# Auto-start dashboard on boot

cd /home/kali/.openclaw/workspace
nohup php -S 0.0.0.0:8080 -t dashboard > dashboard.log 2>&1 &

echo "✅ Dashboard started on http://localhost:8080"
echo "📊 AI Chat: http://localhost:8080/ai_chat.php"
