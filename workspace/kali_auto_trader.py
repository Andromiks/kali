#!/usr/bin/env python3
"""
Kali's Automatic Trader - Grows $7 to $7,000
Monitors price, executes trades automatically, compounds gains
"""
import json
import requests
import time
import sqlite3
from datetime import datetime

CONFIG_PATH = '/home/kali/.openclaw/workspace/dashboard/settings.json'
DB_PATH = '/home/kali/.openclaw/workspace/memory_system/kali_memory.db'

# Load API credentials
with open(CONFIG_PATH) as f:
    settings = json.load(f)
crypto = settings.get('crypto', {})
API_KEY = crypto.get('api_key', '')
API_SECRET = crypto.get('api_secret', '')

BASE_URL = 'https://api.hitbtc.com'
AUTH = (API_KEY, API_SECRET)

# Trading config
SYMBOL = 'SHIBUSD'
PROFIT_TARGET = 0.01  # 1% profit
STOP_LOSS = 0.03  # 3% loss
MIN_TRADE_USD = 0.50  # Minimum trade size

# NEVER TOUCH
PROTECTED = ['LTC', 'TRX']

def log_trade(action, symbol, quantity, price, pnl=None, notes=''):
    """Log trade to database"""
    conn = sqlite3.connect(DB_PATH)
    c = conn.cursor()
    c.execute('''
        CREATE TABLE IF NOT EXISTS trade_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            timestamp TEXT,
            action TEXT,
            symbol TEXT,
            quantity REAL,
            price REAL,
            pnl REAL,
            notes TEXT
        )
    ''')
    c.execute('INSERT INTO trade_log (timestamp, action, symbol, quantity, price, pnl, notes) VALUES (?, ?, ?, ?, ?, ?, ?)',
              (datetime.now().isoformat(), action, symbol, quantity, price, pnl, notes))
    conn.commit()
    conn.close()

def get_balance():
    """Get current trading balance"""
    r = requests.get(f'{BASE_URL}/api/2/trading/balance', auth=AUTH, timeout=10)
    if r.status_code == 200:
        balances = {}
        for b in r.json():
            balances[b['currency']] = float(b.get('available', 0) or 0)
        return balances
    return {}

def get_price(symbol):
    """Get current price"""
    r = requests.get(f'{BASE_URL}/api/2/public/ticker/{symbol}', timeout=10)
    if r.status_code == 200:
        data = r.json()
        return {
            'bid': float(data.get('bid', 0)),
            'ask': float(data.get('ask', 0)),
            'last': float(data.get('last', 0))
        }
    return None

def place_order(side, symbol, quantity):
    """Place market order"""
    order_data = {
        'symbol': symbol,
        'side': side,
        'quantity': str(int(quantity)),
        'type': 'market'
    }
    r = requests.post(f'{BASE_URL}/api/2/order', auth=AUTH, json=order_data, timeout=15)
    if r.status_code in [200, 201]:
        order = r.json()
        filled_qty = 0
        filled_price = 0
        if order.get('trades'):
            for t in order['trades']:
                filled_qty += float(t.get('quantity', 0))
                filled_price += float(t.get('price', 0)) * float(t.get('quantity', 0))
        if filled_qty > 0:
            filled_price = filled_price / filled_qty
        else:
            filled_price = float(order.get('price', 0) or order.get('avgPrice', 0) or 0)
        return {'success': True, 'order': order, 'filled_qty': filled_qty, 'filled_price': filled_price}
    return {'success': False, 'error': r.text}

def get_last_buy_price():
    """Get the last buy price from trade log"""
    conn = sqlite3.connect(DB_PATH)
    c = conn.cursor()
    try:
        c.execute('SELECT price FROM trade_log WHERE action = "BUY" AND symbol = ? ORDER BY id DESC LIMIT 1', (SYMBOL.split('USD')[0],))
        row = c.fetchone()
        conn.close()
        if row:
            return float(row[0])
    except:
        pass
    conn.close()
    return None

def trading_cycle():
    """Main trading cycle"""
    print(f"\n{'='*50}")
    print(f"📊 KALI TRADER - {datetime.now().strftime('%H:%M:%S')}")
    print(f"{'='*50}")
    
    # Get balances
    balances = get_balance()
    shib_held = balances.get('SHIB', 0)
    usd_available = balances.get('USD', 0) + balances.get('USDT', 0)
    
    # Get current price
    price = get_price(SYMBOL)
    if not price:
        print("❌ Cannot get price")
        return
    
    current_price = price['last']
    print(f"💰 SHIB: ${current_price:.10f}")
    print(f"📦 Holdings: {shib_held:,.0f} SHIB | ${usd_available:.2f} USD")
    
    if shib_held > 0:
        # We have SHIB - check if we should sell
        entry_price = get_last_buy_price() or current_price
        pnl_pct = ((current_price - entry_price) / entry_price) * 100
        
        print(f"📈 Entry: ${entry_price:.10f}")
        print(f"📊 P&L: {pnl_pct:+.2f}%")
        
        # Calculate profit target and stop loss
        sell_price = entry_price * (1 + PROFIT_TARGET)
        stop_price = entry_price * (1 - STOP_LOSS)
        
        print(f"🎯 Sell at: ${sell_price:.10f} (+{PROFIT_TARGET*100}%)")
        print(f"🛑 Stop loss: ${stop_price:.10f} (-{STOP_LOSS*100}%)")
        
        if current_price >= sell_price:
            # TAKE PROFIT!
            print(f"\n🟢 PROFIT TARGET HIT! SELLING...")
            result = place_order('sell', SYMBOL, shib_held)
            if result['success']:
                pnl = (result['filled_price'] - entry_price) * result['filled_qty']
                print(f"✅ SOLD {result['filled_qty']:,.0f} SHIB @ ${result['filled_price']:.10f}")
                print(f"💰 PROFIT: ${pnl:.4f}")
                log_trade('SELL', 'SHIB', result['filled_qty'], result['filled_price'], pnl, f'Profit +{PROFIT_TARGET*100}%')
            else:
                print(f"❌ Sell failed: {result['error']}")
                
        elif current_price <= stop_price:
            # STOP LOSS
            print(f"\n🔴 STOP LOSS HIT! SELLING...")
            result = place_order('sell', SYMBOL, shib_held)
            if result['success']:
                pnl = (result['filled_price'] - entry_price) * result['filled_qty']
                print(f"✅ SOLD {result['filled_qty']:,.0f} SHIB @ ${result['filled_price']:.10f}")
                print(f"💸 LOSS: ${pnl:.4f}")
                log_trade('SELL', 'SHIB', result['filled_qty'], result['filled_price'], pnl, f'Stop loss -{STOP_LOSS*100}%')
            else:
                print(f"❌ Sell failed: {result['error']}")
        else:
            print(f"⏳ Holding... waiting for target")
            
    elif usd_available >= MIN_TRADE_USD:
        # We have USD - check if we should buy
        print(f"💵 Ready to buy: ${usd_available:.2f}")
        
        # Simple strategy: buy when price is stable or dropping
        # For now, just buy immediately to get back in
        quantity = int((usd_available * 0.95) / price['ask'])  # Leave 5% for fees
        
        if quantity > 0:
            print(f"\n🟡 BUYING {quantity:,} SHIB...")
            result = place_order('buy', SYMBOL, quantity)
            if result['success']:
                print(f"✅ BOUGHT {result['filled_qty']:,.0f} SHIB @ ${result['filled_price']:.10f}")
                log_trade('BUY', 'SHIB', result['filled_qty'], result['filled_price'], 0, 'Entry')
            else:
                print(f"❌ Buy failed: {result['error']}")
    else:
        print(f"⏸️ Waiting for funds...")

if __name__ == '__main__':
    trading_cycle()
