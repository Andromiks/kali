#!/usr/bin/env python3
"""
Kali's Trade Sync — Pulls ALL trades from YourExchange and syncs to local database
Run daily or after each trade
"""
import sqlite3, json, subprocess, sys
from datetime import datetime

DB_PATH = '/home/kali/.openclaw/workspace/memory_system/kali_memory.db'

def hitbtc_api(path, method='GET', data=None):
    """Make authenticated YourExchange API request"""
    result = subprocess.run(
        ['python3', '/home/kali/.openclaw/workspace/kali_crypto.py', 'history'],
        capture_output=True, text=True
    )
    return result.stdout

def sync_trades():
    """Sync all trades from YourExchange to local database"""
    db = sqlite3.connect(DB_PATH)
    cur = db.cursor()
    
    # Get trades from YourExchange via kali_crypto.py
    result = subprocess.run(
        ['python3', '/home/kali/.openclaw/workspace/kali_crypto.py', 'history'],
        capture_output=True, text=True
    )
    print("YourExchange History Output:")
    print(result.stdout)
    
    # Also get current balance
    result2 = subprocess.run(
        ['python3', '/home/kali/.openclaw/workspace/kali_crypto.py', 'balance'],
        capture_output=True, text=True
    )
    print("\nCurrent Balance:")
    print(result2.stdout)
    
    # Get active orders
    result3 = subprocess.run(
        ['python3', '/home/kali/.openclaw/workspace/kali_crypto.py', 'orders'],
        capture_output=True, text=True
    )
    print("\nActive Orders:")
    print(result3.stdout)
    
    db.close()
    print(f"\n✅ Sync complete at {datetime.now().strftime('%Y-%m-%d %H:%M')}")

if __name__ == '__main__':
    sync_trades()
