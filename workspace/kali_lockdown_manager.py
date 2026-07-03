import json, os, datetime, sys, time, subprocess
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

STATE_FILE = "/home/kali/Desktop/KNOWLEDGE/Security/state/current_mode.json"
LOG_FILE = "/home/kali/Desktop/KNOWLEDGE/Security/logs/lockdown_history.jsonl"
COOLDOWN_FILE = "/home/kali/Desktop/KNOWLEDGE/Security/state/last_transition.timestamp"
EMAIL_TOOL = "/home/kali/.openclaw/workspace/kali_email_sender.py"
OPENCLAW_BIN = "/home/kali/.npm-global/bin/openclaw"

MODES = {
    "NORMAL": {"color": "green", "level": 0, "emoji": "🟢"},
    "VIGILANT": {"color": "yellow", "level": 1, "emoji": "🟡"},
    "RESTRICTED": {"color": "orange", "level": 2, "emoji": "🟠"},
    "BLACKOUT": {"color": "red", "level": 3, "emoji": "🔴"}
}

def send_alerts(old_mode, new_mode, reason):
    timestamp = datetime.datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    emoji = MODES[new_mode]["emoji"]
    
    msg = (f"🚨 *SECURITY ALERT: Lockdown Mode Changed*\n\n"
           f"Current Mode: {emoji} *{new_mode}*\n"
           f"Previous Mode: {old_mode}\n"
           f"Reason: {reason}\n"
           f"Timestamp: {timestamp}")

    # 1. Send Telegram Message (native kali CLI — no openclaw)
    try:
        subprocess.run(["/home/kali/.kali/bin/kali", "message", "send", "--channel", "telegram", "--target", _kali_master_telegram_id(), "-m", msg], check=True)
    except Exception as e:
        print(f"Telegram alert failed: {e}")

    # 2. Send Email
    try:
        subject = f"🚨 LOCKDOWN ALERT: {new_mode}"
        subprocess.run(["python3", EMAIL_TOOL, "--subject", subject, "--body", msg], check=True)
    except Exception as e:
        print(f"Email alert failed: {e}")

def log_event(old_mode, new_mode, reason="Manual"):
    entry = {
        "timestamp": datetime.datetime.now().isoformat(),
        "old_mode": old_mode,
        "new_mode": new_mode,
        "reason": reason,
        "pid": os.getpid()
    }
    with open(LOG_FILE, "a") as f:
        f.write(json.dumps(entry) + "\n")

def update_state(mode):
    with open(STATE_FILE, "w") as f:
        json.dump({"mode": mode, "color": MODES[mode]["color"]}, f)
    with open(COOLDOWN_FILE, "w") as f:
        f.write(str(time.time()))

def get_current_mode():
    if not os.path.exists(STATE_FILE): return "NORMAL"
    try:
        with open(STATE_FILE, "r") as f:
            return json.load(f).get("mode", "NORMAL")
    except:
        return "VIGILANT"

def main():
    if len(sys.argv) < 2: return
    action = sys.argv[1].upper()
    current = get_current_mode()

    if action == "STATUS":
        print(f"Current Security Mode: {current} ({MODES[current]['color']})")
        return

    if action == "REVERT":
        if os.path.exists(LOG_FILE):
            with open(LOG_FILE, "r") as f:
                lines = f.readlines()
                if lines:
                    last = json.loads(lines[-1])
                    prev = last["old_mode"]
                    update_state(prev)
                    log_event(current, prev, "Revert")
                    send_alerts(current, prev, "Revert command executed")
                    print(f"Reverted to: {prev}")
                else: print("No history.")
        return

    if action in MODES:
        if os.path.exists(COOLDOWN_FILE):
            with open(COOLDOWN_FILE, "r") as f:
                last_time = float(f.read())
                if time.time() - last_time < 1.0:
                    print("ERROR: Transition too rapid. Potential flutter detected.")
                    return

        reason = "Manual transition by Master" # Default reason
        # If the script is called with a second argument, use it as the reason
        if len(sys.argv) > 2:
            reason = sys.argv[2]

        log_event(current, action, reason)
        update_state(action)
        send_alerts(current, action, reason)
        print(f"System transition: {current} -> {action}")

if __name__ == "__main__":
    main()
