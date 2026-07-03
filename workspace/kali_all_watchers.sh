#!/bin/bash
# Kali's 24/7 Monitoring Suite

echo "🚀 Starting all watchers..."

# Trade watcher — every 60 seconds
while true; do
    python3 /home/kali/.openclaw/workspace/kali_auto_trader.py
    sleep 60
done &

# Market sentinel — every 30 minutes
while true; do
    python3 /home/kali/.openclaw/workspace/kali_market_sentinel.py
    sleep 1800
done &

# Social watcher — every 15 minutes
while true; do
    python3 /home/kali/.openclaw/workspace/kali_social_watcher.py
    sleep 900
done &

wait
