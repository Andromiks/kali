#!/usr/bin/env python3
"""Kali's Trade Monitor - Watches SHIB/PEPE for entry signals"""
import requests
import time
import json
from datetime import datetime

# Price targets
SHIB_ENTRY = 0.0000059
SHIB_STOP = 0.0000057
PEPE_ENTRY = 0.00000365

def get_prices():
    """Fetch live prices from CoinGecko"""
    try:
        url = "https://api.coingecko.com/api/v3/simple/price"
        params = {
            "ids": "shiba-inu,pepe",
            "vs_currencies": "usd",
            "include_24hr_vol": "true"
        }
        r = requests.get(url, params=params, timeout=10)
        data = r.json()
        return {
            "shib": data.get("shiba-inu", {}).get("usd", 0),
            "shib_vol": data.get("shiba-inu", {}).get("usd_24h_vol", 0),
            "pepe": data.get("pepe", {}).get("usd", 0),
            "pepe_vol": data.get("pepe", {}).get("usd_24h_vol", 0),
            "time": datetime.now().strftime("%H:%M:%S")
        }
    except Exception as e:
        return {"error": str(e)}

def check_signals(prices):
    """Check if entry conditions are met"""
    signals = []
    
    # SHIB check
    if prices["shib"] >= SHIB_ENTRY:
        signals.append(f"🟢 SHIB ENTRY SIGNAL: ${prices['shib']:.10f} >= ${SHIB_ENTRY:.10f}")
    elif prices["shib"] <= SHIB_STOP:
        signals.append(f"🔴 SHIB STOP ZONE: ${prices['shib']:.10f}")
    
    # PEPE check  
    if prices["pepe"] >= PEPE_ENTRY:
        signals.append(f"🟢 PEPE ENTRY SIGNAL: ${prices['pepe']:.10f} >= ${PEPE_ENTRY:.10f}")
    
    return signals

if __name__ == "__main__":
    print("🔍 KALI TRADE MONITOR - Checking now...")
    prices = get_prices()
    
    if "error" in prices:
        print(f"❌ Error: {prices['error']}")
    else:
        print(f"\n📊 LIVE PRICES ({prices['time']}):")
        print(f"   SHIB: ${prices['shib']:.10f} | Vol: ${prices['shib_vol']:,.0f}")
        print(f"   PEPE: ${prices['pepe']:.10f} | Vol: ${prices['pepe_vol']:,.0f}")
        
        signals = check_signals(prices)
        if signals:
            print(f"\n⚡ SIGNALS:")
            for s in signals:
                print(f"   {s}")
        else:
            print(f"\n⏳ No entry signals yet. Watching...")
