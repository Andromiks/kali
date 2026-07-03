#!/usr/bin/env python3
"""
View Kali's learning progress and statistics
"""

import sys
import json
from pathlib import Path

sys.path.insert(0, str(Path.home() / '.openclaw' / 'workspace'))
from kali_learning import KaliLearning

def main():
    learning = KaliLearning()
    
    if len(sys.argv) > 1:
        cmd = sys.argv[1]
        
        if cmd == 'stats':
            stats = learning.get_learning_stats()
            print("\n🧠 KALI LEARNING STATISTICS\n")
            print(f"Total Actions Tracked: {stats['total_actions']}")
            print(f"Patterns Learned: {stats['patterns_learned']}")
            print(f"Success Rate (24h): {stats['success_rate_24h']}%")
            print(f"Improvements Suggested: {stats['improvements_suggested']}")
            
        elif cmd == 'failures':
            improvements = learning.analyze_failures()
            print("\n⚠️ RECENT FAILURES & IMPROVEMENTS\n")
            if improvements:
                for imp in improvements:
                    print(f"Area: {imp['area']}")
                    print(f"Problem: {imp['problem']}")
                    print(f"Suggestion: {imp['suggestion']}")
                    print()
            else:
                print("No failure patterns detected. System running smoothly! ✅")
        
        elif cmd == 'rate':
            if len(sys.argv) > 2:
                action_type = sys.argv[2]
                rate = learning.get_success_rate(action_type)
                if rate is not None:
                    print(f"\n{action_type}: {rate:.1f}% success rate (last 24h)")
                else:
                    print(f"\nNo data for {action_type}")
            else:
                print("Usage: kali_learning_view.py rate <action_type>")
        
        else:
            print("Unknown command. Use: stats, failures, rate")
    else:
        # Default: show overview
        stats = learning.get_learning_stats()
        print("\n🧠 KALI LEARNING OVERVIEW\n")
        print(f"📊 Total Actions: {stats['total_actions']}")
        print(f"🎯 Patterns Learned: {stats['patterns_learned']}")
        print(f"✅ Success Rate: {stats['success_rate_24h']}%")
        print(f"💡 Improvements: {stats['improvements_suggested']}")
        print("\nCommands: stats, failures, rate <action_type>")

if __name__ == '__main__':
    main()
