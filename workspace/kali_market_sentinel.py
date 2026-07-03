#!/usr/bin/env python3
"""
Kali's Market Sentinel — Watches for Trump/news events and alerts Master
"""
import json
import requests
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
CONFIG_PATH = '/home/kali/.openclaw/workspace/dashboard/settings.json'
LAST_ALERT_FILE = '/home/kali/.openclaw/workspace/last_trump_alert.txt'

# Keywords that MOVE markets
TRUMP_KEYWORDS = [
    'trump', 'president', 'white house', 'executive order', 'tariff',
    'trade war', 'sanctions', 'iran', 'war', 'military', 'peace',
    'deal', 'negotiate', 'surrender', 'attack', 'strike'
]

MARKET_KEYWORDS = [
    'rate cut', 'fed', 'powell', 'interest rate', 'inflation',
    'cpi', 'jobs report', 'unemployment', 'gdp', 'recession'
]

def send_telegram(message):
    """Send alert to Master via Telegram (native, no openclaw)"""
    import subprocess
    subprocess.run([
        '/home/kali/.kali/bin/kali', 'message', 'send',
        '--channel', 'telegram',
        '--target', TELEGRAM_ID,
        '-m', message,
    ])

def get_last_alert():
    """Check what we last alerted about"""
    try:
        with open(LAST_ALERT_FILE, 'r') as f:
            return f.read().strip()
    except:
        return ""

def set_last_alert(content):
    """Save last alert to avoid spam"""
    with open(LAST_ALERT_FILE, 'w') as f:
        f.write(content[:200])

def search_news(query):
    """Search for news via SearXNG"""
    try:
        url = f"http://127.0.0.1:4002/search?q={query}&format=json&engines=google,bing,news&timelimit=day"
        r = requests.get(url, timeout=15)
        if r.status_code == 200:
            data = r.json()
            return data.get('results', [])[:5]
    except:
        pass
    return []

def check_trump_news():
    """Check for Trump-related market-moving news"""
    results = search_news("Trump speech today breaking news")
    alerts = []
    
    for article in results:
        title = article.get('title', '').lower()
        content = article.get('content', '').lower()
        combined = title + ' ' + content
        
        # Check if contains market-moving keywords
        for keyword in TRUMP_KEYWORDS:
            if keyword in combined:
                alerts.append({
                    'title': article.get('title'),
                    'url': article.get('url'),
                    'keyword': keyword
                })
                break
    
    return alerts

def check_crypto_price():
    """Get SHIB and BTC prices"""
    try:
        # SHIB
        r = requests.get('https://api.hitbtc.com/api/2/public/ticker/SHIBUSD', timeout=10)
        shib = r.json() if r.status_code == 200 else {}
        
        # BTC
        r = requests.get('https://api.hitbtc.com/api/2/public/ticker/BTCUSD', timeout=10)
        btc = r.json() if r.status_code == 200 else {}
        
        return {
            'shib': float(shib.get('last', 0)),
            'btc': float(btc.get('last', 0))
        }
    except:
        return {}

def run_sentinel():
    """Main sentinel check"""
    print(f"\n🔍 MARKET SENTINEL — {datetime.now().strftime('%H:%M:%S')}")
    
    # Check Trump news
    trump_alerts = check_trump_news()
    if trump_alerts:
        last = get_last_alert()
        for alert in trump_alerts:
            if alert['title'] not in last:
                msg = f"🚨 TRUMP NEWS: {alert['title']}\n🔗 {alert['url']}"
                print(f"  📢 {alert['title']}")
                # send_telegram(msg)  # Uncomment to enable Telegram alerts
                set_last_alert(alert['title'])
                break  # One alert per check
    
    # Check crypto prices
    prices = check_crypto_price()
    if prices:
        print(f"  💰 SHIB: ${prices.get('shib', 0):.10f}")
        print(f"  🟡 BTC: ${prices.get('btc', 0):,.0f}")
    
    return trump_alerts, prices

if __name__ == '__main__':
    run_sentinel()
