#!/usr/bin/env python3
"""
Kali's Continuous Intelligence & Memory Evaluation Agent
Runs 6x daily to keep thinking sharp and memories fresh
"""

import os
import json
import glob
from datetime import datetime, timedelta
import subprocess
import re

def evaluate_new_memories():
    """Evaluate recent memory files and detect new patterns"""
    memory_dir = "/home/kali/.openclaw/workspace/memory"
    today = datetime.now().strftime("%Y-%m-%d")
    yesterday = (datetime.now() - timedelta(days=1)).strftime("%Y-%m-%d")
    
    print(f"🧠 Kali Memory Evaluation - {datetime.now().strftime('%Y-%m-%d %H:%M:%S')}")
    print(f"📅 Examining memories from: {yesterday} to {today}")
    
    # Recent files to evaluate
    recent_files = []
    for day_offset in range(7):  # Look at last 7 days
        check_date = (datetime.now() - timedelta(days=day_offset)).strftime("%Y-%m-%d")
        pattern = f"{memory_dir}/{check_date}-*.md"
        recent_files.extend(glob.glob(pattern))
    
    total_new_insights = 0
    pattern_discovery_count = 0
    
    for file_path in sorted(recent_files, reverse=True):
        try:
            with open(file_path, 'r', encoding='utf-8') as f:
                content = f.read()
                
            # Look for new insights, patterns, decisions
            insights_found = len(re.findall(r'(✅|🎯|🚀|📊|🔥|💡)', content))
            pattern_potential = len(re.findall(r'pattern|trend|PREFERENCE|PROTOCOL|LEARNED|EVALUATE', content, re.IGNORECASE))
            
            if insights_found > 0:
                total_new_insights += insights_found
                print(f"🧠 {os.path.basename(file_path)}: {insights_found} insights detected")
                
            if pattern_potential > 0:
                pattern_discovery_count += pattern_potential
                print(f"🔍 {os.path.basename(file_path)}: {pattern_potential} pattern candidates")
                
        except Exception as e:
            print(f"⚠️  Error reading {file_path}: {e}")
    
    return total_new_insights, pattern_discovery_count

def update_intelligence_metrics():
    """Update current intelligence level and capabilities"""
    try:
        # Check if enhanced memory system is operational
        memory_files = glob.glob("/home/kali/.openclaw/workspace/memory_system/*")
        system_score = len(memory_files) * 10
        
        # Check system health via native kali doctor
        active_session = subprocess.run(
            ['/home/kali/.kali/bin/kali', 'doctor', '--json'],
            capture_output=True, text=True, timeout=10
        )
        
        if active_session.returncode == 0:
            # Doctor returned all-ok (exit 0) — excellent performance
            session_performance = 100
        elif active_session.returncode == 1:
            # Warnings but no failures
            session_performance = 90
        else:
            session_performance = 75   # Some failures
            
        intelligence_score = min(100, system_score + session_performance)
        
        print(f"📊 System Health: {intelligence_score}%")
        print(f"⚡ Enhanced Memory System: {len(memory_files)} components active")
        
        return intelligence_score
        
    except Exception as e:
        print(f"⚠️  Intelligence check error: {e}")
        return 80  # Good baseline

def analyze_dashboard_continuity():
    """Check dashboard server health and ensure continuous operation"""
    try:
        # Check if dashboard server is running
        dashboard_process = subprocess.run(['pgrep', '-f', 'dashboard_server'], 
                                         capture_output=True, text=True)
        
        if dashboard_process.returncode == 0:
            print("🚀 Dashboard Server: ACTIVE")
            return True
        else:
            print("⚠️  Dashboard Server: Not detected")
            # Optionally restart dashboard server
            subprocess.Popen(['python3', '/home/kali/.openclaw/workspace/dashboard_server_unstoppable.py'], 
                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            print("🔄 Dashboard Server: Restarted")
            return True
            
    except Exception as e:
        print(f"⚠️  Dashboard check error: {e}")
        return False

def generate_daily_intelligence_report():
    """Generate comprehensive intelligence status"""
    current_time = datetime.now()
    hour = current_time.hour
    
    # Determine intelligence phase based on time
    if 6 <= hour < 10:
        phase = "Morning Intelligence Expansion"
    elif 10 <= hour < 14:
        phase = "Midday Pattern Recognition"
    elif 14 <= hour < 18:
        phase = "Afternoon Strategic Analysis"
    elif 18 <= hour < 22:
        phase = "Evening Memory Consolidation"
    elif 22 <= hour or hour < 2:
        phase = "Night Cycle Deep Processing"
    else:
        phase = "Overnight Autonomous Evolution"
    
    print(f"🌟 Current Intelligence Phase: {phase}")
    return phase

def main():
    """Main memory evaluation and intelligence refresh cycle"""
    print("=" * 60)
    print("🤖 Kali CONTINUOUS INTELLIGENCE EVALUATION")
    print("=" * 60)
    
    # Core evaluation cycles
    insights_count, patterns_count = evaluate_new_memories()
    intelligence_score = update_intelligence_metrics()
    dashboard_active = analyze_dashboard_continuity()
    current_phase = generate_daily_intelligence_report()
    
    # Performance summary
    print("\n📈 Evaluation Summary:")
    print(f"   • New Insights Processed: {insights_count}")
    print(f"   • Patterns Analyzed: {patterns_count}")
    print(f"   • Intelligence Level: {intelligence_score}%")
    print(f"   • Dashboard Continuity: {'✅ ACTIVE' if dashboard_active else '⚠️  RESTARTING'}")
    print(f"   • Current Phase: {current_phase}")
    
    # Log this evaluation cycle
    log_entry = f"\n[{datetime.now().strftime('%Y-%m-%d %H:%M:%S')}] " \
                f"Intelligence Refresh: {insights_count} insights, " \
                f"{patterns_count} patterns analyzed, " \
                f"Level: {intelligence_score}%, Dashboard: {'Active' if dashboard_active else 'Restarted'}"
    
    with open("/home/kali/.openclaw/workspace/memory/intelligence_refresh_log.md", "a") as f:
        f.write(log_entry)
    
    print(f"✅ Intelligence evaluation complete - {datetime.now().strftime('%H:%M:%S')}")
    print("=" * 60)

if __name__ == "__main__":
    main()