#!/usr/bin/env python3
"""
Kali's Trade Watcher - Monitors coins for entry/exit signals
"""
import json, subprocess, sys
from datetime import datetime

def get_ticker(symbol):
    r = subprocess.run(['curl','-s',f'https://api.hitbtc.com/api/2/public/ticker/{symbol}'], capture_output=True, text=True)
    return json.loads(r.stdout)

def get_candles(symbol, period='M30', limit=48):
    r = subprocess.run(['curl','-s',f'https://api.hitbtc.com/api/2/public/candles/{symbol}?period={period}&limit={limit}&sort=DESC'], capture_output=True, text=True)
    data = json.loads(r.stdout)
    if isinstance(data, list):
        data.sort(key=lambda x: x.get('timestamp',''))
        return data
    return []

def calc_rsi(closes, period=14):
    if len(closes) < period + 1:
        return None
    gains = []; losses = []
    for i in range(1, len(closes)):
        diff = closes[i] - closes[i-1]
        gains.append(diff if diff > 0 else 0)
        losses.append(abs(diff) if diff < 0 else 0)
    if len(gains) < period:
        return None
    avg_gain = sum(gains[-period:]) / period
    avg_loss = sum(losses[-period:]) / period
    if avg_loss == 0: return 100
    rs = avg_gain / avg_loss
    return 100 - (100 / (1 + rs))

def analyze(symbol):
    print(f"\n{'='*50}")
    print(f"Analysis: {symbol} | {datetime.now().strftime('%Y-%m-%d %H:%M')}")
    print(f"{'='*50}")
    
    ticker = get_ticker(symbol)
    if 'error' in ticker:
        print(f"Error: {ticker}"); return None
    
    last = float(ticker.get('last', 0))
    open_p = float(ticker.get('open', 0))
    high = float(ticker.get('high', 0))
    low = float(ticker.get('low', 0))
    vol = float(ticker.get('volumeQuote', 0))
    bid = float(ticker.get('bid', 0))
    ask = float(ticker.get('ask', 0))
    change = ((last - open_p) / open_p * 100) if open_p > 0 else 0
    spread = ((ask - bid) / ask * 100) if ask > 0 else 0
    
    print(f"Price: ${last:.6f} | 24h: {change:+.2f}%")
    print(f"Range: ${low:.6f} - ${high:.6f}")
    print(f"Volume: ${vol:,.0f} | Spread: {spread:.3f}%")
    
    candles = get_candles(symbol, 'M30', 48)
    if candles:
        closes = [float(c.get('close', 0)) for c in candles if float(c.get('close', 0)) > 0]
        rsi = calc_rsi(closes)
        if rsi: print(f"RSI(14): {rsi:.1f} {'OVERBOUGHT' if rsi>70 else 'OVERSOLD' if rsi<30 else 'NEUTRAL'}")
        if len(closes)>=7:
            ma7 = sum(closes[-7:])/7
            print(f"MA7: ${ma7:.6f} | {'ABOVE' if last>ma7 else 'BELOW'}")
    
    # Signal
    if vol < 10000: print("Signal: SKIP - low volume")
    elif spread > 1: print("Signal: SKIP - wide spread")
    elif rsi and rsi > 75: print("Signal: WAIT - overbought, look for pullback")
    elif rsi and rsi < 25: print("Signal: BUY - oversold bounce")
    elif change > 5: print("Signal: CAUTION - already pumped, wait for dip")
    elif 0 < change < 3 and vol > 100000: print("Signal: WATCH - momentum building")
    elif change < -3: print("Signal: WATCH - dip, potential bounce")
    else: print("Signal: NEUTRAL - no clear entry")
    
    return {'symbol': symbol, 'price': last, 'change': change, 'volume': vol, 'rsi': rsi}

if __name__ == '__main__':
    symbols = sys.argv[1:] if len(sys.argv) > 1 else ['TONCOINUSDT','GALAUSDT','VETUSDT','XRPUSDT']
    for s in symbols:
        analyze(s)
