#!/usr/bin/env python3
"""
Kali's Market Scanner - Quick scan for movers
Run every 30 minutes during trading hours
"""
import json, subprocess, sys
from datetime import datetime

def scan():
    r = subprocess.run(['curl','-s','https://api.hitbtc.com/api/2/public/ticker'], capture_output=True, text=True)
    data = json.loads(r.stdout)
    
    usdt = [t for t in data if t.get('symbol','').endswith('USDT')]
    active = []
    for t in usdt:
        try:
            vq = float(t.get('volumeQuote','0') or '0')
            last = float(t.get('last','0') or '0')
            open_p = float(t.get('open','0') or '0')
            high = float(t.get('high','0') or '0')
            low = float(t.get('low','0') or '0')
            bid = float(t.get('bid','0') or '0')
            ask = float(t.get('ask','0') or '0')
            if vq > 0:
                change = ((last - open_p) / open_p * 100) if open_p > 0 else 0
                day_range = ((high - low) / low * 100) if low > 0 else 0
                spread = ((ask - bid) / ask * 100) if ask > 0 else 0
                active.append({
                    'symbol': t['symbol'], 'price': last, 'volume': vq,
                    'change': change, 'range': day_range, 'spread': spread
                })
        except: continue
    
    active.sort(key=lambda x: x['volume'], reverse=True)
    
    now = datetime.now().strftime('%Y-%m-%d %H:%M')
    print(f"Market Scan | {now}")
    print(f"{'='*70}")
    
    # Hot movers
    movers = sorted(active, key=lambda x: abs(x['change']), reverse=True)
    print(f"\n🔥 TOP MOVERS:")
    for m in movers[:10]:
        emoji = "🟢" if m['change'] > 0 else "🔴"
        print(f"  {emoji} {m['symbol']:<18} {m['price']:>10.6f} {m['change']:>+6.2f}% Vol:{m['volume']:>10.0f}")
    
    # Best tradeable
    tradeable = [a for a in active if a['volume'] > 10000 and a['spread'] < 1]
    tradeable.sort(key=lambda x: x['volume'], reverse=True)
    print(f"\n✅ TRADEABLE (Vol>$10k, Spread<1%):")
    for t in tradeable[:10]:
        print(f"  {t['symbol']:<18} {t['price']:>10.6f} {t['change']:>+6.2f}% Vol:{t['volume']:>10.0f} Spd:{t['spread']:.3f}%")
    
    # Save to file
    with open('/home/kali/Desktop/KNOWLEDGE/trading/market_scan_latest.md', 'w') as f:
        f.write(f"# Market Scan | {now}\n\n")
        f.write("## Hot Movers\n")
        for m in movers[:10]:
            f.write(f"- {'🟢' if m['change']>0 else '🔴'} {m['symbol']}: {m['price']:.6f} ({m['change']:+.2f}%)\n")
        f.write("\n## Tradeable\n")
        for t in tradeable[:10]:
            f.write(f"- {t['symbol']}: {t['price']:.6f} ({t['change']:+.2f}%) Vol:${t['volume']:,.0f}\n")
    
    print(f"\nSaved to market_scan_latest.md")
    return active

if __name__ == '__main__':
    scan()
