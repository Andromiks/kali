#!/bin/bash
# Kali's Market Sentinel — Runs every 30 minutes
while true; do
    python3 /home/kali/.openclaw/workspace/kali_market_sentinel.py
    sleep 1800  # 30 minutes
done
