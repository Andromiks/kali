#!/usr/bin/env python3
"""XRP Trade Monitor - Alerts on entry/exit signals"""
import json, subprocess, sys
from datetime import datetime

def check_xrp():
    # Get current ticker
    r = subprocess.run(['curl','-s','https://api.hitbtc.com/api/2/public/ticker/XRPUSDT'], capture_output=True, text=True)
    ticker = json.loads(r.stdout)
    last = float(ticker.get('last',0))
    open_p = float(ticker.get('open',0))
    high = float(ticker.get('high',0))
    low = float(ticker.get('low',0))
    vol = float(ticker.get('volumeQuote',0))
    bid = float(ticker.get('bid',0))
    ask = float(ticker.get('ask',0))
    change = ((last-open_p)/open_p*100) if open_p>0 else 0
    spread = ((ask-bid)/ask*100) if ask>0 else 0
    
    print(f"XRP/USDT | {datetime.now().strftime('%Y-%m-%d %H:%M')}")
    print(f"Price: ${last:.4f} | 24h: {change:+.2f}%")
    print(f"Bid/Ask: {bid:.4f}/{ask:.4f} | Spread: {spread:.4f}%")
    print(f"Range: ${low:.4f} - ${high:.4f}")
    print(f"Volume: ${vol:,.0f}")
    
    # Key levels
    support = 1.3443
    resistance = 1.3492
    stop = 1.338
    target1 = 1.40
    target2 = 1.50
    
    print(f"\nKey Levels:")
    print(f"  Support: ${support:.4f}")
    print(f"  Resistance: ${resistance:.4f}")
    print(f"  Stop Loss: ${stop:.4f}")
    print(f"  Target 1: ${target1:.4f}")
    print(f"  Target 2: ${target2:.4f}")
    
    # Signal
    if last <= support:
        print(f"\n🟢 BUY SIGNAL — price at support ${support}")
    elif last <= stop:
        print(f"\n🔴 STOP HIT — below ${stop}")
    elif last >= target1:
        print(f"\n🟡 TARGET 1 HIT — ${target1}")
    elif last >= target2:
        print(f"\n🟢 TARGET 2 HIT — ${target2}")
    else:
        print(f"\n⏳ Watching — price between support and target")
    
    return {'price': last, 'change': change, 'volume': vol}

if __name__ == '__main__':
    check_xrp()
