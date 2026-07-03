#!/usr/bin/env python3
"""
Kali News Monitor — TradingView, CoinDesk, Truth Social
"""

import requests
import xml.etree.ElementTree as ET
import json
import subprocess
from datetime import datetime
from pathlib import Path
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

LOG_FILE = '/tmp/kali_news_monitor.log'
STATUS_FILE = '/home/kali/.openclaw/workspace/news_status.json'
KEYWORDS = ['bitcoin', 'btc', 'ethereum', 'eth', 'xrp', 'dash', 'stellar', 'xlm', 'crypto', 'crash', 'pump', 'dump', 'bull', 'bear', 'trump', 'tariff', 'sec', 'etf', 'fed', 'interest rate']

def log(msg):
    timestamp = datetime.now().strftime('%Y-%m-%d %H:%M:%S')
    line = f"[{timestamp}] {msg}"
    print(line)
    with open(LOG_FILE, 'a') as f:
        f.write(line + '\n')

def send_telegram(msg):
    cmd = ['/home/kali/.npm-global/bin/openclaw', 'message', 'send', '--channel', 'telegram', '--target', _kali_master_telegram_id(), '-m', msg]
    try:
        subprocess.run(cmd, capture_output=True, timeout=15)
    except:
        pass

def fetch_tradingview():
    """TradingView Ideas RSS"""
    items = []
    try:
        resp = requests.get('https://www.tradingview.com/feed/', timeout=10)
        root = ET.fromstring(resp.content)
        for item in root.findall('.//item')[:10]:
            title = item.find('title').text if item.find('title') is not None else ''
            link = item.find('link').text if item.find('link') is not None else ''
            desc = item.find('description').text if item.find('description') is not None else ''
            items.append({'source': 'TradingView', 'title': title, 'link': link, 'desc': desc[:200]})
    except Exception as e:
        log(f"TradingView error: {e}")
    return items

def fetch_coindesk():
    """CoinDesk RSS"""
    items = []
    try:
        resp = requests.get('https://www.coindesk.com/arc/outboundfeeds/rss/', timeout=10)
        root = ET.fromstring(resp.content)
        for item in root.findall('.//item')[:10]:
            title = item.find('title').text if item.find('title') is not None else ''
            if title.startswith('<![CDATA['):
                title = title.replace('<![CDATA[', '').replace(']]>', '')
            link = item.find('link').text if item.find('link') is not None else ''
            items.append({'source': 'CoinDesk', 'title': title, 'link': link})
    except Exception as e:
        log(f"CoinDesk error: {e}")
    return items

def fetch_truth_social():
    """Truth Social — Trump's posts"""
    items = []
    try:
        result = subprocess.run([
            'python3', '/home/kali/.openclaw/workspace/kali_social.py',
            'truth', 'user', 'realDonaldTrump', '--limit', '5'
        ], capture_output=True, text=True, timeout=30)
        if result.returncode == 0:
            import re
            posts = result.stdout
            lines = posts.split('\n')
            for line in lines:
                if '•' in line or 'Trump' in line or 'president' in line.lower():
                    items.append({'source': 'TruthSocial', 'title': line.strip()[:150]})
    except Exception as e:
        log(f"Truth Social error: {e}")
    return items

def check_keywords(items):
    """Flag items with keywords"""
    alerts = []
    for item in items:
        text = (item.get('title', '') + ' ' + item.get('desc', '')).lower()
        for kw in KEYWORDS:
            if kw in text:
                alerts.append({**item, 'keyword': kw})
                break
    return alerts

def run_monitor():
    log("=" * 50)
    log("NEWS MONITOR - Checking all sources")
    
    all_items = []
    
    # TradingView
    tv_items = fetch_tradingview()
    log(f"TradingView: {len(tv_items)} items")
    all_items.extend(tv_items)
    
    # CoinDesk
    cd_items = fetch_coindesk()
    log(f"CoinDesk: {len(cd_items)} items")
    all_items.extend(cd_items)
    
    # Truth Social
    ts_items = fetch_truth_social()
    log(f"TruthSocial: {len(ts_items)} items")
    all_items.extend(ts_items)
    
    # Check for keyword alerts
    alerts = check_keywords(all_items)
    
    if alerts:
        log(f"KEYWORD ALERTS: {len(alerts)}")
        for a in alerts[:3]:
            log(f"  [{a['source']}] {a['title'][:60]}...")
            send_telegram(f"📰 {a['source']}: {a['title'][:100]}\n🔑 Keyword: {a['keyword']}")
    
    # Save status
    status = {
        'last_run': datetime.now().isoformat(),
        'total_items': len(all_items),
        'alerts': len(alerts),
        'sources': {
            'tradingview': len(tv_items),
            'coindesk': len(cd_items),
            'truthsocial': len(ts_items)
        }
    }
    with open(STATUS_FILE, 'w') as f:
        json.dump(status, f, indent=2)
    
    log(f"Done — {len(all_items)} items, {len(alerts)} alerts")
    return status

if __name__ == '__main__':
    run_monitor()
