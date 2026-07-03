#!/bin/bash
# Kali's Trade Watcher - Runs continuously
while true; do
    python3 /home/kali/.openclaw/workspace/kali_auto_trader.py
    sleep 60  # Check every minute
done
