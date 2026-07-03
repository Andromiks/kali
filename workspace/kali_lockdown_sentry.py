import json, os, datetime
from collections import Counter

LOG_FILE = "/home/kali/Desktop/KNOWLEDGE/Security/logs/lockdown_history.jsonl"
STATE_FILE = "/home/kali/Desktop/KNOWLEDGE/Security/state/current_mode.json"

def check_for_anomalies():
    if not os.path.exists(LOG_FILE): return
    with open(LOG_FILE, "r") as f:
        logs = [json.loads(line) for line in f.readlines()]
    
    if len(logs) < 5: return

    # Check for rapid transitions (5 changes in last 10 seconds)
    recent = [l for l in logs if (datetime.datetime.now() - datetime.datetime.fromisoformat(l['timestamp'])).total_seconds() < 10]
    
    if len(recent) >= 5:
        return "CRITICAL: Rapid mode-flipping detected in the last 10 seconds! Possible system instability or unauthorized access."
    
    return None

if __name__ == "__main__":
    res = check_for_anomalies()
    if res: print(res)
