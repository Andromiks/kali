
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
#!/usr/bin/env python3
"""Kali Price Alert Monitor - watches LTC & TRX, alerts via Telegram"""
import time, json, subprocess
from datetime import datetime

CHECK_INTERVAL = 300  # 5 minutes
ALERT_COOLDOWN = 3600  # 1 hour between repeat alerts
TELEGRAM_TARGET = _kali_master_telegram_id()

# State
last_alerts = {"LTC": 0, "TRX": 0}
trx_baseline = None

def get_price(symbol):
    try:
        result = subprocess.run(
            ["curl", "-s", "--max-time", "10", f"https://api.hitbtc.com/api/2/public/ticker/{symbol}"],
            capture_output=True, text=True, timeout=15
        )
        data = json.loads(result.stdout)
        if "last" in data and data["last"]:
            return float(data["last"])
        print(f"[{datetime.now()}] ⚠️ No price for {symbol}: {data.get('error',{}).get('message','unknown')}")
        return None
    except Exception as e:
        print(f"[{datetime.now()}] ❌ Error fetching {symbol}: {e}")
        return None

def send_telegram(msg):
    try:
        subprocess.run(
            ["/home/kali/.npm-global/bin/openclaw", "message", "send",
             "--channel", "telegram", "--target", TELEGRAM_TARGET, "-m", msg],
            timeout=30
        )
        print(f"[{datetime.now()}] ✅ Sent: {msg[:80]}...")
    except Exception as e:
        print(f"[{datetime.now()}] ❌ Telegram failed: {e}")

def check():
    global trx_baseline
    now = time.time()
    
    # LTC - alert when above $100
    ltc = get_price("LTCUSD")
    if ltc is not None:
        print(f"[{datetime.now()}] LTC: ${ltc:.2f}")
        if ltc >= 100.0 and (now - last_alerts["LTC"]) > ALERT_COOLDOWN:
            send_telegram(f"🚨 LTC ALERT! ${ltc:.2f} — BROKE ABOVE $100! 🔥")
            last_alerts["LTC"] = now
    
    # TRX - alert on 10%+ upward move
    trx = get_price("TRXUSD")
    if trx is not None:
        print(f"[{datetime.now()}] TRX: ${trx:.4f}")
        if trx_baseline is not None and trx_baseline > 0:
            pct = ((trx - trx_baseline) / trx_baseline) * 100
            if pct >= 10.0 and (now - last_alerts["TRX"]) > ALERT_COOLDOWN:
                send_telegram(f"🚨 TRX MOVING! ${trx:.4f} — up {pct:.1f}% from ${trx_baseline:.4f}! 🔥")
                last_alerts["TRX"] = now
        trx_baseline = trx

def main():
    print(f"[{datetime.now()}] 🛡️ Kali Price Alert Monitor Started")
    print(f"[{datetime.now()}] 📋 Watching: LTC > $100 | TRX 10%+ upward move")
    
    ltc = get_price("LTCUSD")
    trx = get_price("TRXUSD")
    trx_baseline = trx
    
    if ltc: print(f"[{datetime.now()}] 📊 LTC starting: ${ltc:.2f}")
    if trx: print(f"[{datetime.now()}] 📊 TRX starting: ${trx:.4f}")
    
    while True:
        try:
            check()
            time.sleep(CHECK_INTERVAL)
        except KeyboardInterrupt:
            print(f"\n[{datetime.now()}] 🛑 Stopped")
            break
        except Exception as e:
            print(f"[{datetime.now()}] ❌ Error: {e}")
            time.sleep(60)

if __name__ == "__main__":
    main()
