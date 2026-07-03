#!/usr/bin/env python3
"""
Kali's Social Media Watcher — Monitors crypto/Trump news 24/7
Alerts Master via Telegram when important news detected
"""
import subprocess
import time
from datetime import datetime
# ── Wave 7: read Telegram chat_id from settings.json ─────────────
import sys as _sys_kt
from pathlib import Path as _Path_kt
_independence = _Path_kt(__file__).resolve().parent / "_kali_independence" / "core"
if not _independence.is_dir():
    # Try parent (for files inside _kali_independence/core/)
    _independence = _Path_kt(__file__).resolve().parent.parent.parent / "_kali_independence" / "core"
_sys_kt.path.insert(0, str(_independence))
try:
    from kali_settings import telegram_chat_id as _telegram_chat_id
except ImportError:
    def _telegram_chat_id(default=_kali_master_telegram_id()):
        return default
def _kali_master_telegram_id():
    return _telegram_chat_id() or _kali_master_telegram_id()

TELEGRAM_ID = _kali_master_telegram_id()
LAST_SENT_FILE = '/home/kali/.openclaw/workspace/last_social_alert.txt'

# Keywords that trigger alerts
CRYPTO_KEYWORDS = ['shib', 'shiba', 'doge', 'bitcoin', 'btc', 'crypto', 'altcoin', 'memecoin']
TRUMP_KEYWORDS = ['trump', 'president', 'white house', 'tariff', 'war', 'iran', 'military']
MARKET_KEYWORDS = ['pump', 'dump', 'crash', 'rally', 'moon', 'sell off', 'breakout']

def send_telegram(message):
    """Send alert to Master (native, no openclaw)"""
    subprocess.run([
        '/home/kali/.kali/bin/kali', 'message', 'send',
        '--channel', 'telegram',
        '--target', TELEGRAM_ID,
        '-m', message,
    ])

def get_last_sent():
    try:
        with open(LAST_SENT_FILE, 'r') as f:
            return f.read().strip()
    except:
        return ""

def set_last_sent(content):
    with open(LAST_SENT_FILE, 'w') as f:
        f.write(content[:200])

def check_reddit():
    """Check Reddit r/cryptocurrency for breaking news"""
    try:
        result = subprocess.run([
            'python3', '/home/kali/.openclaw/workspace/kali_social.py',
            'reddit', 'hot', 'cryptocurrency', '--limit', '10'
        ], capture_output=True, text=True, timeout=30)
        
        output = result.stdout.lower()
        alerts = []
        
        for keyword in TRUMP_KEYWORDS + MARKET_KEYWORDS:
            if keyword in output:
                alerts.append(f"🔴 Reddit buzz: '{keyword}' trending")
        
        return alerts
    except:
        return []

def check_twitter():
    """Check Twitter/X for crypto news"""
    try:
        result = subprocess.run([
            'python3', '/home/kali/.openclaw/workspace/kali_social.py',
            'twitter', 'search', 'shib crypto news', '--limit', '10'
        ], capture_output=True, text=True, timeout=30)
        
        output = result.stdout.lower()
        alerts = []
        
        for keyword in TRUMP_KEYWORDS + MARKET_KEYWORDS:
            if keyword in output:
                alerts.append(f"🐦 Twitter buzz: '{keyword}' mentioned")
        
        return alerts
    except:
        return []

def run_check():
    """Run all social checks"""
    print(f"\n🔍 SOCIAL WATCHER — {datetime.now().strftime('%Y-%m-%d %H:%M:%S')}")
    
    all_alerts = []
    all_alerts.extend(check_reddit())
    all_alerts.extend(check_twitter())
    
    if all_alerts:
        last = get_last_sent()
        for alert in all_alerts[:2]:  # Max 2 alerts per check
            if alert not in last:
                print(f"  📢 {alert}")
                # send_telegram(f"🚨 {alert}")  # Uncomment to enable Telegram
                set_last_sent(alert)
    
    print(f"  ✅ Checked Reddit + Twitter")
    return all_alerts

if __name__ == '__main__':
    run_check()
