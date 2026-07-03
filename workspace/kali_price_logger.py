#!/usr/bin/env python3
"""
KALI PRICE LOGGER
Logs prices every check to build trend history for learning
"""

import sqlite3
import requests
import json
from datetime import datetime
from pathlib import Path

DB_PATH = Path.home() / '.openclaw' / 'workspace' / 'memory_system' / 'kali_memory.db'
COINS = ['dash', 'stellar', 'shiba-inu', 'cardano', 'bitcoin', 'ethereum', 'litecoin', 'tron']
SYMBOL_MAP = {
    'dash': 'DASH', 'stellar': 'XLM', 'shiba-inu': 'SHIB', 
    'cardano': 'ADA', 'bitcoin': 'BTC', 'ethereum': 'ETH',
    'litecoin': 'LTC', 'tron': 'TRX'
}

def log_prices():
    """Fetch and log current prices to database"""
    try:
        url = f"https://api.coingecko.com/api/v3/simple/price?ids={','.join(COINS)}&vs_currencies=usd&include_24hr_change=true&include_24hr_vol=true"
        r = requests.get(url, timeout=15)
        data = r.json()
        
        conn = sqlite3.connect(DB_PATH)
        c = conn.cursor()
        
        logged = []
        for coin_id in COINS:
            if coin_id in data:
                symbol = SYMBOL_MAP[coin_id]
                price = data[coin_id].get('usd', 0)
                change = data[coin_id].get('usd_24h_change', 0)
                volume = data[coin_id].get('usd_24h_vol', 0)
                
                c.execute('''
                    INSERT INTO crypto_price_history (timestamp, symbol, price_usd, change_24h, volume)
                    VALUES (?, ?, ?, ?, ?)
                ''', (datetime.now().isoformat(), symbol, price, change, volume))
                logged.append(f"{symbol}: ${price:.4f}")
        
        conn.commit()
        conn.close()
        
        # Also save latest to JSON for quick access
        latest = {SYMBOL_MAP[k]: {'price': v.get('usd'), 'change_24h': v.get('usd_24h_change'), 'volume': v.get('usd_24h_vol')} 
                  for k, v in data.items() if k in SYMBOL_MAP}
        with open(Path.home() / '.openclaw' / 'workspace' / 'latest_prices.json', 'w') as f:
            json.dump({'timestamp': datetime.now().isoformat(), 'prices': latest}, f, indent=2)
        
        print(f"✅ Logged {len(logged)} prices: {', '.join(logged)}")
        return True
    except Exception as e:
        print(f"❌ Error: {e}")
        return False

def show_history(symbol=None, hours=24):
    """Show price history for analysis"""
    conn = sqlite3.connect(DB_PATH)
    c = conn.cursor()
    
    if symbol:
        c.execute('''
            SELECT timestamp, symbol, price_usd, change_24h 
            FROM crypto_price_history 
            WHERE symbol = ? 
            ORDER BY timestamp DESC 
            LIMIT ?
        ''', (symbol.upper(), hours * 2))  # 2 readings per hour
    else:
        c.execute('''
            SELECT timestamp, symbol, price_usd, change_24h 
            FROM crypto_price_history 
            ORDER BY timestamp DESC 
            LIMIT ?
        ''', (hours * 2,))
    
    rows = c.fetchall()
    conn.close()
    
    if not rows:
        print("No history yet")
        return
    
    print(f"\n📊 PRICE HISTORY ({len(rows)} records):\n")
    print(f"{'Time':<20} {'Coin':<6} {'Price':<12} {'24h Change':<10}")
    print("-" * 50)
    for ts, sym, price, change in rows:
        time_str = ts[11:16] if len(ts) > 16 else ts
        print(f"{time_str:<20} {sym:<6} ${price:<10.4f} {change:+.2f}%")

def analyze_trend(symbol):
    """Analyze price trend for a coin"""
    conn = sqlite3.connect(DB_PATH)
    c = conn.cursor()
    
    c.execute('''
        SELECT timestamp, price_usd, change_24h 
        FROM crypto_price_history 
        WHERE symbol = ? 
        ORDER BY timestamp ASC
    ''', (symbol.upper(),))
    
    rows = c.fetchall()
    conn.close()
    
    if len(rows) < 2:
        print(f"Not enough data for {symbol} (need at least 2 readings)")
        return None
    
    prices = [r[1] for r in rows]
    first_price = prices[0]
    last_price = prices[-1]
    high = max(prices)
    low = min(prices)
    avg = sum(prices) / len(prices)
    
    trend = "📈 UP" if last_price > first_price else "📉 DOWN" if last_price < first_price else "➡️ FLAT"
    volatility = ((high - low) / low) * 100 if low > 0 else 0
    
    print(f"\n📊 {symbol} TREND ANALYSIS:")
    print(f"   Records: {len(rows)}")
    print(f"   Start: ${first_price:.4f}")
    print(f"   Current: ${last_price:.4f}")
    print(f"   High: ${high:.4f}")
    print(f"   Low: ${low:.4f}")
    print(f"   Average: ${avg:.4f}")
    print(f"   Change: {((last_price - first_price) / first_price * 100):+.2f}%")
    print(f"   Trend: {trend}")
    print(f"   Volatility: {volatility:.2f}%")
    
    return {'symbol': symbol, 'trend': trend, 'volatility': volatility, 'records': len(rows)}

if __name__ == '__main__':
    import argparse
    parser = argparse.ArgumentParser()
    parser.add_argument('--log', action='store_true', help='Log current prices')
    parser.add_argument('--history', type=str, help='Show history for coin (e.g., DASH)')
    parser.add_argument('--trend', type=str, help='Analyze trend for coin')
    parser.add_argument('--hours', type=int, default=24, help='Hours of history')
    args = parser.parse_args()
    
    if args.log:
        log_prices()
    elif args.history:
        show_history(args.history, args.hours)
    elif args.trend:
        analyze_trend(args.trend)
    else:
        parser.print_help()
