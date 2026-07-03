#!/usr/bin/env python3
"""Kali Autonomous Trading Scanner — Runs 2x daily"""
import subprocess, sys, json, os
from datetime import datetime

LOG_FILE = "/home/kali/.openclaw/workspace/trading_log.jsonl"

def log(action, details):
    entry = {"timestamp": datetime.now().isoformat(), "action": action, "details": details}
    with open(LOG_FILE, "a") as f:
        f.write(json.dumps(entry) + "\n")

def run_cmd(cmd):
    result = subprocess.run(cmd, shell=True, capture_output=True, text=True, timeout=120)
    return result.stdout + result.stderr

# Step 1: Check portfolio
balance = run_cmd("python3 /home/kali/.openclaw/workspace/kali_crypto.py balance")
log("balance_check", {"output": balance[:500]})

# Step 2: Get XRP and DASH prices
xrp_price = run_cmd("python3 /home/kali/.openclaw/workspace/kali_crypto.py ticker XRPUSDT")
dash_price = run_cmd("python3 /home/kali/.openclaw/workspace/kali_crypto.py ticker DASHUSDT")
log("price_check", {"xrp": xrp_price[:300], "dash": dash_price[:300]})

# Step 3: Quick social sentiment scan
sentiment = run_cmd('python3 /home/kali/.openclaw/workspace/kali_social.py twitter search "XRP crypto pump whale" --limit 5')
log("sentiment_scan", {"output": sentiment[:500]})

# Step 4: Check for pump/dump alerts
news = run_cmd('python3 /home/kali/.openclaw/workspace/kali_rich_search.py --news "XRP DASH crypto pump dump today"')
log("news_scan", {"output": news[:500]})

print("Trading scan complete. Log written to trading_log.jsonl")
