#!/usr/bin/env python3
"""
Process conversation and learn from it
Usage: python3 process_conversation.py "user message" ["assistant response"]
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path.home() / '.openclaw' / 'workspace'))
from kali_conversation_learning import ConversationLearning

def main():
    if len(sys.argv) < 2:
        print("Usage: process_conversation.py \"user message\" [\"assistant response\"]")
        return
    
    user_msg = sys.argv[1]
    assistant_msg = sys.argv[2] if len(sys.argv) > 2 else ""
    
    cl = ConversationLearning()
    learnings = cl.learn_from_message(user_msg, assistant_msg)
    
    if learnings:
        print(f"\n🧠 Learned {len(learnings)} things from conversation:\n")
        for item in learnings:
            print(f"  ✅ {item}")
    else:
        print("\n📝 No specific learnings extracted (conversation recorded)")
    
    # Show active missions
    missions = cl.get_active_missions()
    if missions:
        print(f"\n🎯 Active Missions ({len(missions)}):")
        for i, m in enumerate(missions[:5], 1):
            print(f"  {i}. {m[0]}")
    
    # Show recent facts
    facts = cl.get_all_facts()
    if facts:
        print(f"\n📚 Important Facts ({len(facts)}):")
        for i, f in enumerate(facts[:5], 1):
            print(f"  {i}. [{f[0]}] {f[1]}")

if __name__ == '__main__':
    main()
