#!/usr/bin/env python3
"""Kali's Trade Watcher — Monitors for entry/exit opportunities"""

import json
import requests
from datetime import datetime
from requests.auth import HTTPBasicAuth

SETTINGS = '/home/kali/.openclaw/workspace/dashboard/settings.json'
LOG = '/home/kali/.openclaw/workspace/trade_watcher.log'
BASE = "https://api.hitbtc.com/api/2"

def get_settings():
    with open(SETTINGS) as f:
        s = json.load(f)
    return s.get('crypto', {}).get('api_key', ''), s.get('crypto', {}).get('api_secret', '')

def get_price():
    r = requests.get(f"{BASE}/public/ticker/SHIBUSD")
    d = r.json()
    return {
        'last': float(d['last']),
        'bid': float(d['bid']),
        'ask': float(d['ask']),
        'low': float(d['low']),
        'high': float(d['high'])
    }

def get_balance():
    api_key, secret = get_settings()
    r = requests.get(f"{BASE}/trading/balance", auth=HTTPBasicAuth(api_key, secret))
    balance = r.json()
    result = {'USD': 0, 'SHIB': 0}
    for b in balance:
        if b.get('currency') == 'USD':
            result['USD'] = float(b.get('available', 0))
        if b.get('currency') == 'SHIB':
            result['SHIB'] = float(b.get('available', 0))
    return result

def log(msg):
    ts = datetime.now().strftime('%Y-%m-%d %H:%M:%S')
    with open(LOG, 'a') as f:
        f.write(f"[{ts}] {msg}\n")
    print(msg)

def analyze():
    price = get_price()
    balance = get_balance()
    
    log(f"SHIB: ${price['last']:.8f} | Bid: ${price['bid']:.8f} | Ask: ${price['ask']:.8f}")
    log(f"24h Range: ${price['low']:.8f} - ${price['high']:.8f}")
    log(f"Balance: ${balance['USD']:.2f} USD | {balance['SHIB']} SHIB")
    
    # BUY signal: if we have USD and price near 24h low
    if balance['USD'] > 5:
        if price['last'] <= price['low'] * 1.02:  # Within 2% of 24h low
            log("🔥 BUY SIGNAL — Price near 24h low!")
            return 'BUY'
    
    # SELL signal: if we have SHIB and price near 24h high
    if balance['SHIB'] > 1000000:
        if price['last'] >= price['high'] * 0.98:  # Within 2% of 24h high
            log("🔥 SELL SIGNAL — Price near 24h high!")
            return 'SELL'
    
    return 'HOLD'

if __name__ == "__main__":
    log("=== KALI TRADE WATCHER ===")
    signal = analyze()
    log(f"Signal: {signal}")
