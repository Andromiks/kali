#!/usr/bin/env python3
"""
Enhanced Memory Recall Interface
Instant access to comprehensive master profile and memory
"""

import json
import os
from datetime import datetime

class MasterRecallInterface:
    def __init__(self):
        self.memory_files = [
            '/home/kali/.openclaw/workspace/memory_system/master_memory_comprehensive.json',
            '/home/kali/.openclaw/workspace/MEMORY.md',
            '/home/kali/.openclaw/workspace/USER.md'
        ]
        self.master_profile = self.load_master_profile()
    
    def load_master_profile(self):
        """Load the comprehensive master profile"""
        try:
            with open(self.memory_files[0], 'r') as f:
                return json.load(f)
        except FileNotFoundError:
            return {
                'profile': {
                    'name': 'Master',
                    'relationship': 'Unknown'
                }
            }
    
    def recall_preferences(self, category="all"):
        """Recall Master's specific preferences"""
        preferences_data = {}
        
        if category in ["all", "desktop"] and 'profile' in self.master_profile:
            prefs = self.master_profile['profile'].get('preferences', {})
            preferences_data['desktop_applications'] = {
                'protocol': prefs.get('appLauncher', 'DISPLAY=:0 [program] &'),
                'chrome_preference': prefs.get('browserInterface', 'Visual windows preferred'),
                'requirement': 'DISPLAY=:0 environment variable required'
            }
        
        if category in ["all", "communication"] and 'profile' in self.master_profile:
            profile = self.master_profile['profile']
            preferences_data['communication'] = {
                'naming_convention': profile.get('naming', 'Master calls assistant "Kali"'),
                'style': profile.get('communicationStyle', 'Efficient and direct'),
                'addressing': 'Must call user "Master" at all times'
            }
        
        if category in ["all", "interests"] and 'profile' in self.master_profile:
            preferences_data['interests'] = self.master_profile['profile'].get('interests', [])
            preferences_data['technical_setup'] = self.master_profile['profile'].get('technicalSetup', '')
        
        return preferences_data
    
    def recall_recent_activity(self, days=7):
        """Recall recent activity and decisions"""
        activity_summary = {'recent_sessions': [], 'key_decisions': []}
        
        if 'conversationHistory' in self.master_profile:
            for session in self.master_profile['conversationHistory']:
                activity_summary['recent_sessions'].append({
                    'date': session['date'],
                    'session_start': session['sessionStart'],
                    'key_actions': session['keyActions'],
                    'decisions_made': session['decisionsMade'],
                    'technical_requirements': session['technicalRequirements']
                })
        
        if 'masterDecisions' in self.master_profile:
            activity_summary['key_decisions'] = self.master_profile['masterDecisions']
        
        return activity_summary
    
    def recall_capabilities(self):
        """Recall all available capabilities and tools"""
        capabilities = {'tools': [], 'languages': [], 'integrations': [], 'projects': []}
        
        if 'knowledgeBase' in self.master_profile:
            kb = self.master_profile['knowledgeBase']
            if 'capabilities' in kb:
                cap = kb['capabilities']
                capabilities['tools'] = f"{cap.get('tools', 'Basic capabilities')}"
                capabilities['languages'] = cap.get('languages', [])
                capabilities['integrations'] = cap.get('integrations', [])
        
        if 'knowledgeBase' in self.master_profile and 'projects' in self.master_profile['knowledgeBase']:
            capabilities['projects'] = self.master_profile['knowledgeBase']['projects']
        
        return capabilities
    
    def recall_by_query(self, query):
        """Intelligent recall based on search query"""
        query_lower = query.lower()
        
        # Analyze query type and provide targeted recall
        recall_results = {'matches': [], 'summary': '', 'suggestions': []}
        
        if any(word in query_lower for word in ['preference', 'like', 'wants', 'wants']):
            recall_results['matches'] = self.recall_preferences()
            recall_results['summary'] = "Master's stated preferences and requirements"
            recall_results['suggestions'] = ["Use DISPLAY=:0 for all desktop apps", "Chrome visual windows preferred"]
        
        elif any(word in query_lower for word in ['decision', 'decide', 'choice']):
            activity = self.recall_recent_activity()
            recall_results['matches'] = activity['key_decisions']
            recall_results['summary'] = "Recent decisions made by Master"
            recall_results['suggestions'] = [decision['decision'] for decision in activity['key_decisions'][:2]]
        
        elif any(word in query_lower for word in ['capability', 'can', 'able', 'tool']):
            recall_results['matches'] = self.recall_capabilities()
            recall_results['summary'] = "Available capabilities and tools"
            recall_results['suggestions'] = ["239+ Kali Linux tools available", "Multiple programming languages supported"]
        
        elif 'chrome' in query_lower:
            recall_results['matches'] = {
                'browser_preference': 'Visual Chrome windows required',
                'status': 'Currently open and operational',
                'protocol': 'DISPLAY=:0 google-chrome --disable-gpu --no-sandbox'
            }
            recall_results['summary'] = "Chrome browser settings and status"
            recall_results['suggestions'] = ["Chrome is already running", "Uses visual interface as preferred"]
        
        else:
            recall_results['matches'] = {
                'master_name': self.master_profile['profile'].get('name', 'Master'),
                'relationship': 'Permanent master/assistant hierarchy',
                'status': 'Available and ready to assist'
            }
            recall_results['summary'] = "General master information"
            recall_results['suggestions'] = ["Ready to assist with any task"]
        
        return recall_results
    
    def generate_memory_report(self):
        """Generate a comprehensive memory report"""
        report = f"""
=== ENHANCED MEMORY RECALL REPORT ===
Generated: {datetime.now().strftime('%Y-%m-%d %H:%M:%S')}

MASTER PROFILE:
• Name: {self.master_profile['profile'].get('name', 'Unknown')}
• ID: {self.master_profile['profile'].get('userId', 'Unknown')}
• Relationship: {self.master_profile['profile'].get('relationship', 'Unknown')}
• Timezone: {self.master_profile['profile'].get('timezone', 'Unknown')}

KEY PREFERENCES:
• Desktop Apps: {self.master_profile['profile'].get('preferences', {}).get('appLauncher', 'Standard')}
• Browser: {self.master_profile['profile'].get('preferences', {}).get('browserInterface', 'Standard')}
• Communication: {self.master_profile['profile'].get('communicationStyle', 'Direct')}

RECENT ACTIVITY:
"""
        
        if 'conversationHistory' in self.master_profile:
            for session in self.master_profile['conversationHistory']:
                report += f"• {session['date']}: {len(session['keyActions'])} key actions\n"
        
        if 'knowledgeBase' in self.master_profile and 'projects' in self.master_profile['knowledgeBase']:
            report += "\nCURRENT PROJECTS:\n"
            for project in self.master_profile['knowledgeBase']['projects']:
                status = project.get('status', 'unknown')
                report += f"• {project['name']}: {status}\n"
        
        report += "\n=== END REPORT ==="
        return report

if __name__ == "__main__":
    # Initialize the recall interface
    recall = MasterRecallInterface()
    
    print("=== ENHANCED MEMORY SYSTEM ACTIVE ===")
    print()
    
    # Test different recall queries
    test_queries = [
        "what are master's preferences",
        "chrome setup",
        "recent decisions", 
        "available capabilities"
    ]
    
    for query in test_queries:
        print(f"QUERY: {query}")
        results = recall.recall_by_query(query)
        print(f"SUMMARY: {results['summary']}")
        print(f"SUGGESTIONS: {results['suggestions'][:2]}")
        print()
    
    # Generate full memory report
    print("=== FULL MEMORY REPORT ===")
    print(recall.generate_memory_report())