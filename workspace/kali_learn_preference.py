#!/usr/bin/env python3
"""
Kali Preference Learning - Learn Master's preferences
Usage: python3 kali_learn_preference.py <category> <preference> [context]
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path.home() / '.openclaw' / 'workspace'))
from kali_learning import KaliLearning

def main():
    if len(sys.argv) < 3:
        print("Usage: kali_learn_preference.py <category> <preference> [context]")
        print("\nExamples:")
        print("  kali_learn_preference.py communication telegram")
        print("  kali_learn_preference.py communication email 'for important alerts'")
        print("  kali_learn_preference.py timing morning 'contact me in the morning'")
        print("  kali_learn_preference.py urgency_method phone 'for critical issues'")
        return
    
    category = sys.argv[1]
    preference = sys.argv[2]
    context = sys.argv[3] if len(sys.argv) > 3 else ""
    
    learning = KaliLearning()
    learning.learn_preference(category, preference, context)
    
    print(f"✅ Learned: {category} → {preference}")
    if context:
        print(f"   Context: {context}")
    
    # Show all preferences for this category
    pref = learning.get_preference(category)
    if pref:
        print(f"\n📝 Current preference for '{category}':")
        print(f"   {pref['preference']}")
        if pref['context']:
            print(f"   ({pref['context']})")

if __name__ == '__main__':
    main()
