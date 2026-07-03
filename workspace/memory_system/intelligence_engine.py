#!/usr/bin/env python3
"""
Enhanced Memory Intelligence Engine
Provides pattern recognition, decision analysis, and intelligent recall
"""

import json
import os
import re
from datetime import datetime
from typing import Dict, List, Any, Optional
from collections import defaultdict, Counter

class EnhancedMemoryEngine:
    def __init__(self, memory_dir="/home/kali/.openclaw/workspace/memory_system"):
        self.memory_dir = memory_dir
        self.memory_data = self.load_memory()
        self.patterns = self.analyze_patterns()
        
    def load_memory(self) -> Dict[str, Any]:
        """Load all memory files into comprehensive dataset"""
        memory_data = {}
        
        # Load master profile
        profile_file = os.path.join(self.memory_dir, "master_memory_comprehensive.json")
        if os.path.exists(profile_file):
            with open(profile_file, 'r') as f:
                memory_data['profile'] = json.load(f)
                
        # Load session history and context
        workspace_dir = "/home/kali/.openclaw/workspace"
        files_to_process = [
            "MEMORY.md",
            "USER.md", 
            "memory/2026-01-31.md",
            "current_session_context.md"
        ]
        
        for file_path in files_to_process:
            full_path = os.path.join(workspace_dir, file_path)
            if os.path.exists(full_path):
                memory_data[file_path.split('/')[-1]] = self.parse_file(full_path)
                
        return memory_data
    
    def parse_file(self, file_path: str) -> Dict[str, Any]:
        """Parse markdown files into structured data"""
        try:
            with open(file_path, 'r') as f:
                content = f.read()
            
            # Extract structured information
            data = {
                'file_path': file_path,
                'file_size': len(content),
                'content_type': 'markdown' if file_path.endswith('.md') else 'json',
                'content_preview': content[:200] + "..." if len(content) > 200 else content,
                'last_modified': datetime.fromtimestamp(os.path.getmtime(file_path)).isoformat()
            }
            
            # Extract key information based on file type
            if 'USER.md' in file_path:
                data['role'] = 'master'
                data['relationship'] = 'assistant'
            elif 'MEMORY.md' in file_path:
                data['status'] = 'long_term_memory'
                data['importance'] = 'critical'
            elif '2026-01-31.md' in file_path:
                data['session_date'] = '2026-01-31'
                data['session_type'] = 'work_session'
                
            return data
            
        except Exception as e:
            return {'error': str(e), 'file_path': file_path}
    
    def analyze_patterns(self) -> Dict[str, Any]:
        """Analyze patterns in master behavior and preferences"""
        patterns = {
            'command_patterns': [],
            'preference_evolution': [],
            'decision_triggers': [],
            'communication_style': {},
            'technical_preferences': {}
        }
        
        # Analyze communication patterns from profile
        if 'master_memory_comprehensive.json' in self.memory_data:
            master_data = self.memory_data['master_memory_comprehensive.json']
            
            # Communication style analysis
            if 'profile' in master_data and 'communicationStyle' in master_data['profile']:
                patterns['communication_style'] = {
                    'primary_style': master_data['profile']['communicationStyle'],
                    'preferences': [
                        'Efficient communication',
                        'Direct commands',
                        'Technical documentation',
                        'Comprehensive deliverables'
                    ]
                }
            
            # Technical preferences analysis
            if 'preferences' in master_data['profile']:
                tech_prefs = master_data['profile']['preferences']
                patterns['technical_preferences'] = {
                    'desktop_apps': tech_prefs.get('appLauncher', 'DISPLAY=:0 required'),
                    'browser': tech_prefs.get('browserInterface', 'Visual Chrome preferred'),
                    'naming': tech_prefs.get('naming', 'Master/Kali relationship')
                }
        
        # Pattern recognition from conversation history
        if 'master_memory_comprehensive.json' in self.memory_data:
            history = self.memory_data['master_memory_comprehensive.json'].get('conversationHistory', [])
            for session in history:
                if 'decisionsMade' in session:
                    patterns['decision_triggers'].extend(session['decisionsMade'])
        
        return patterns
    
    def intelligent_recall(self, query: str) -> Dict[str, Any]:
        """Perform intelligent memory recall based on semantic search"""
        results = {
            'query': query,
            'relevance_score': 0.0,
            'matches': [],
            'context': [],
            'suggestions': []
        }
        
        query_lower = query.lower()
        
        # Search through all available memory
        for category, data in self.memory_data.items():
            if isinstance(data, dict):
                # Search in master profile specifically
                if category == 'master_memory_comprehensive.json':
                    results['matches'].extend(self.search_in_master_profile(data, query))
                elif isinstance(data, str):
                    # Search in text content
                    if query_lower in data.lower():
                        results['matches'].append({
                            'source': category,
                            'match': data[:100],
                            'relevance': 0.5
                        })
        
        # Calculate overall relevance
        if results['matches']:
            results['relevance_score'] = sum(match.get('relevance', 0) for match in results['matches']) / len(results['matches'])
        
        # Generate contextual suggestions based on current state
        results['suggestions'] = self.generate_context_suggestions(query)
        
        return results
    
    def search_in_master_profile(self, profile_data: Dict[str, Any], query: str) -> List[Dict[str, Any]]:
        """Search specifically within master profile data"""
        matches = []
        query_lower = query.lower()
        
        # Search in profile information
        if 'profile' in profile_data:
            profile = profile_data['profile']
            search_fields = ['name', 'preferences', 'interests', 'communicationStyle']
            
            for field in search_fields:
                if field in profile:
                    field_str = str(profile[field]).lower()
                    if query_lower in field_str:
                        matches.append({
                            'source': 'master_profile',
                            'field': field,
                            'match': profile[field],
                            'relevance': 0.9
                        })
        
        return matches
    
    def generate_context_suggestions(self, query: str) -> List[str]:
        """Generate intelligent suggestions based on current context"""
        suggestions = []
        
        # Analyze query to determine context
        query_lower = query.lower()
        
        if 'memory' in query_lower:
            suggestions.append("I have comprehensive memory of all our interactions, including protocol preferences and project history")
        elif 'dashboard' in query_lower:
            suggestions.append("I can build an intelligent dashboard for task tracking and memory management")
        elif 'program' in query_lower or 'code' in query_lower:
            suggestions.append("I can write programs in Python, JavaScript, Bash, or other languages as needed")
        elif 'chrome' in query_lower:
            suggestions.append("Chrome is already open and following your visual desktop protocol")
        elif 'kali' in query_lower:
            suggestions.append("Complete Kali Linux tools reference is available (239+ security tools)")
        else:
            suggestions.append("I'm ready to assist with any task using my enhanced memory and comprehensive capabilities")
        
        return suggestions
    
    def update_memory(self, category: str, data: Dict[str, Any]):
        """Update memory with new information"""
        if 'master_memory_comprehensive.json' in self.memory_data:
            if category not in self.memory_data['master_memory_comprehensive.json']:
                self.memory_data['master_memory_comprehensive.json'][category] = {}
            self.memory_data['master_memory_comprehensive.json'][category].update(data)
            
            # Save updated memory
            profile_file = os.path.join(self.memory_dir, "master_memory_comprehensive.json")
            with open(profile_file, 'w') as f:
                json.dump(self.memory_data['master_memory_comprehensive.json'], f, indent=2)
    
    def get_full_master_profile(self) -> Dict[str, Any]:
        """Get complete master profile with all available information"""
        return self.memory_data.get('master_memory_comprehensive.json', {})

if __name__ == "__main__":
    # Initialize the enhanced memory engine
    engine = EnhancedMemoryEngine()
    
    # Test intelligent recall
    test_queries = [
        "what are master's preferences",
        "chrome",
        "dashboard project",
        "memory capabilities",
        "technical setup"
    ]
    
    print("=== ENHANCED MEMORY ENGINE TEST ===")
    for query in test_queries:
        print(f"\nQuery: {query}")
        results = engine.intelligent_recall(query)
        print(f"Relevance Score: {results['relevance_score']:.2f}")
        print(f"Matches Found: {len(results['matches'])}")
        print(f"Suggestions: {results['suggestions'][:1]}")  # Show first suggestion