#!/usr/bin/env python3
"""
Kali Auto-Trade — HITBTC ONLY
"""

import requests
import json
import time
import hmac
import hashlib
import os
import sys
from datetime import datetime
from pathlib import Path

HITBTC_API_KEY = os.getenv('HITBTC_API_KEY', '')
HITBTC_SECRET = os.getenv('HITBTC_SECRET', '')
BASE_URL = "https://api.hitbtc.com/api/3"

PROTECTED = ['LTC', 'TRX']
TRADABLE = ['DASH', 'XLM', 'SHIB', 'ADA']

RULES = {
    'buy': {'dip_percent': 5, 'min_balance_usd': 20},
    'sell': {'profit_percent': 10, 'min_amount_usd': 5}
}

LOG_FILE = '/tmp/kali_auto_trade.log'
STATUS_FILE = '/home/kali/.openclaw/workspace/auto_trade_status.json'

class YourExchange:
    def __init__(self):
        self.base_url = BASE_URL
        self.api_key = HITBTC_API_KEY
        self.secret = HITBTC_SECRET
        
    def _sign(self, method, endpoint, params=None):
        timestamp = str(int(time.time() * 1000))
        params = params or {}
        query = '&'.join(f"{k}={v}" for k, v in sorted(params.items()))
        msg = f"{method}{endpoint}{query}{timestamp}"
        signature = hmac.new(self.secret.encode(), msg.encode(), hashlib.sha256).hexdigest()
        return {'X-HitBtc-API-Key': self.api_key, 'X-HitBtc-Signature': signature, 'X-HitBtc-Timestamp': timestamp}
    
    def _get(self, endpoint, params=None, auth=False):
        url = f"{self.base_url}{endpoint}"
        headers = {}
        if auth:
            headers = self._sign('GET', endpoint, params)
        try:
            response = requests.get(url, params=params, headers=headers, timeout=10)
            return response.json() if response.status_code == 200 else None
        except:
            return None
    
    def get_price(self, symbol):
        ticker = self._get(f"/public/ticker/{symbol}USDT")
        if ticker and 'last' in ticker:
            return float(ticker['last'])
        return None
    
    def get_prices(self):
        prices = {}
        for coin in TRADABLE:
            price = self.get_price(coin)
            if price:
                prices[coin] = price
        return prices
    
    def get_24h_change(self, symbol):
        ticker = self._get(f"/public/ticker/{symbol}USDT")
        if ticker:
            open_price = float(ticker.get('open', 0))
            last = float(ticker.get('last', 0))
            if open_price > 0:
                return ((last - open_price) / open_price) * 100
        return 0
    
    def get_balance(self):
        balances = self._get("/account/balance", auth=True)
        if balances:
            return {b['currency']: float(b['available']) for b in balances if float(b.get('available', 0)) > 0}
        return {}
    
    def place_order(self, symbol, side, amount, price=None):
        endpoint = "/order"
        params = {'symbol': f"{symbol}USDT", 'side': side, 'quantity': amount, 'type': 'market'}
        if price:
            params['type'] = 'limit'
            params['price'] = price
        return self._get(endpoint, params, auth=True)

def log(msg):
    timestamp = datetime.now().strftime('%Y-%m-%d %H:%M:%S')
    line = f"[{timestamp}] {msg}"
    print(line)
    with open(LOG_FILE, 'a') as f:
        f.write(line + '\n')

def send_telegram(msg):
    import subprocess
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
    cmd = ['/home/kali/.npm-global/bin/openclaw', 'message', 'send', '--channel', 'telegram', '--target', _kali_master_telegram_id(), '-m', msg]
    try:
        subprocess.run(cmd, capture_output=True, timeout=15)
    except:
        pass

def check_buy_signals(api):
    signals = []
    balances = api.get_balance()
    usdt = balances.get('USDT', 0)
    
    for coin in TRADABLE:
        if coin in PROTECTED:
            continue
        price = api.get_price(coin)
        change_24h = api.get_24h_change(coin)
        holding = balances.get(coin, 0)
        
        if change_24h < -RULES['buy']['dip_percent']:
            if usdt >= RULES['buy']['min_balance_usd'] and holding < 1:
                signals.append({'coin': coin, 'action': 'BUY', 'price': price, 'reason': f"24h drop {change_24h:.1f}%"})
    
    return signals

def check_sell_signals(api):
    signals = []
    balances = api.get_balance()
    
    for coin in TRADABLE:
        if coin in PROTECTED:
            continue
        holding = balances.get(coin, 0)
        if holding < RULES['sell']['min_amount_usd']:
            continue
        
        price = api.get_price(coin)
        change_24h = api.get_24h_change(coin)
        
        if change_24h > RULES['sell']['profit_percent']:
            signals.append({'coin': coin, 'action': 'SELL', 'price': price, 'reason': f"24h gain {change_24h:.1f}%"})
    
    return signals

def run_cycle():
    api = YourExchange()
    log("=" * 40)
    
    prices = api.get_prices()
    balances = api.get_balance()
    
    for coin, price in prices.items():
        change = api.get_24h_change(coin)
        log(f"{coin}: ${price:.6f} ({change:+.2f}%)")
    
    buy_signals = check_buy_signals(api)
    sell_signals = check_sell_signals(api)
    
    for sig in buy_signals:
        log(f"BUY: {sig['coin']} - {sig['reason']}")
        send_telegram(f"🟢 BUY SIGNAL: {sig['coin']} @ ${sig['price']:.6f}\n{sig['reason']}")
    
    for sig in sell_signals:
        log(f"SELL: {sig['coin']} - {sig['reason']}")
        send_telegram(f"🔴 SELL SIGNAL: {sig['coin']} @ ${sig['price']:.6f}\n{sig['reason']}")
    
    if not buy_signals and not sell_signals:
        log("No signals - HOLD")
    
    status = {'last_run': datetime.now().isoformat(), 'prices': prices, 'balances': balances}
    with open(STATUS_FILE, 'w') as f:
        json.dump(status, f, indent=2)
    
    return status

def run_analyze():
    """For cron --analyze flag"""
    log("ANALYZE MODE - YourExchange only")
    run_cycle()

if __name__ == '__main__':
    if '--analyze' in sys.argv:
        run_analyze()
    else:
        run_cycle()
