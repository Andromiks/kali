#!/usr/bin/env python3
"""Kali Trading Monitor - Price tracking and alerts"""
import json
import time
from datetime import datetime
import subprocess

TRADEABLE_COINS = ['DASHUSDT', 'XLMUSDT', 'SHIBUSDT', 'ADAUSDT']
OFF_LIMITS = ['LTC', 'TRX']

def get_price(symbol):
    """Get current price from YourExchange"""
    try:
        result = subprocess.run(
            ['python3', '/home/kali/.openclaw/workspace/kali_crypto.py', 'ticker', symbol],
            capture_output=True, text=True, timeout=30
        )
        lines = result.stdout.strip().split('\n')
        for line in lines:
            if 'Last:' in line:
                return float(line.split(':')[1].strip())
    except:
        pass
    return None

def main():
    prices = {}
    print(f"\n{'='*50}")
    print(f"📊 TRADING MONITOR - {datetime.now().strftime('%Y-%m-%d %H:%M:%S')}")
    print(f"{'='*50}")
    
    for symbol in TRADEABLE_COINS:
        price = get_price(symbol)
        if price:
            prices[symbol] = price
            print(f"  {symbol}: ${price:.8f}".rstrip('0').rstrip('.'))
    
    print(f"\n🚫 OFF-LIMITS: LTC, TRX")
    print(f"{'='*50}\n")
    
    # Save to file for tracking
    with open('/home/kali/.openclaw/workspace/price_history.json', 'a') as f:
        data = {'timestamp': datetime.now().isoformat(), 'prices': prices}
        f.write(json.dumps(data) + '\n')

if __name__ == '__main__':
    main()
