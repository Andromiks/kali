#!/usr/bin/env python3
"""
KALI CONVERSATION LEARNING - Learn from every interaction with Master
Automatically extracts: preferences, missions, important facts, patterns
"""

import re
import sqlite3
from pathlib import Path
from datetime import datetime

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
LEARNING_DB = WORKSPACE / 'kali_learning.db'
MEMORY_DB = WORKSPACE / 'memory_system' / 'kali_memory.db'

class ConversationLearning:
    def __init__(self):
        self._init_tables()
    
    def _init_tables(self):
        """Create tables for conversation learning"""
        conn = sqlite3.connect(LEARNING_DB)
        conn.executescript('''
            CREATE TABLE IF NOT EXISTS missions (
                id INTEGER PRIMARY KEY,
                mission TEXT,
                status TEXT DEFAULT 'active',
                priority INTEGER DEFAULT 5,
                learned_from TEXT,
                timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
                completed_at DATETIME
            );
            
            CREATE TABLE IF NOT EXISTS important_facts (
                id INTEGER PRIMARY KEY,
                category TEXT,
                fact TEXT,
                context TEXT,
                confidence REAL DEFAULT 1.0,
                learned_from TEXT,
                timestamp DATETIME DEFAULT CURRENT_TIMESTAMP
            );
            
            CREATE TABLE IF NOT EXISTS interaction_patterns (
                id INTEGER PRIMARY KEY,
                pattern_type TEXT,
                description TEXT,
                example TEXT,
                frequency INTEGER DEFAULT 1,
                last_seen DATETIME DEFAULT CURRENT_TIMESTAMP
            );
            
            CREATE INDEX IF NOT EXISTS idx_missions_status ON missions(status);
            CREATE INDEX IF NOT EXISTS idx_facts_category ON important_facts(category);
        ''')
        conn.close()
    
    def learn_from_message(self, user_message, assistant_response=""):
        """Automatically learn from a conversation message"""
        learnings = []
        
        # 1. Detect missions/tasks
        missions = self._extract_missions(user_message)
        for mission in missions:
            self.add_mission(mission, f"Extracted from: {user_message[:50]}...")
            learnings.append(f"Mission: {mission}")
        
        # 2. Detect preferences
        prefs = self._extract_preferences(user_message)
        for category, preference, context in prefs:
            self.add_preference(category, preference, context)
            learnings.append(f"Preference: {category} → {preference}")
        
        # 3. Detect important facts
        facts = self._extract_facts(user_message)
        for category, fact, context in facts:
            self.add_fact(category, fact, context, f"From conversation: {user_message[:30]}...")
            learnings.append(f"Fact: {fact}")
        
        # 4. Detect patterns
        patterns = self._extract_patterns(user_message)
        for pattern_type, description in patterns:
            self.record_pattern(pattern_type, description, user_message[:100])
            learnings.append(f"Pattern: {pattern_type}")
        
        return learnings
    
    def _extract_missions(self, text):
        """Extract missions/tasks from text"""
        missions = []
        text_lower = text.lower()
        
        # Mission keywords
        mission_patterns = [
            r"(?:we need to|we must|we should|let's|i want you to|make sure to|your mission is to)\s+(.+?)(?:\.|$)",
            r"(?:build|create|develop|implement|setup|configure|monitor|protect|scan|check)\s+(.+?)(?:\.|$)",
            r"(?:always|never|remember to)\s+(.+?)(?:\.|$)"
        ]
        
        for pattern in mission_patterns:
            matches = re.finditer(pattern, text_lower, re.IGNORECASE)
            for match in matches:
                mission = match.group(1).strip()
                if len(mission) > 10 and len(mission) < 200:
                    missions.append(mission)
        
        return missions
    
    def _extract_preferences(self, text):
        """Extract preferences from text"""
        prefs = []
        text_lower = text.lower()
        
        # Communication preferences
        if re.search(r'contact.*(?:via|through|using|by)\s+(telegram|email|phone)', text_lower):
            match = re.search(r'(telegram|email|phone)', text_lower)
            if match:
                method = match.group(1)
                context = "extracted from conversation"
                if 'important' in text_lower or 'alert' in text_lower:
                    prefs.append(('alert_method', method, 'for important alerts'))
                elif 'emergency' in text_lower or 'critical' in text_lower:
                    prefs.append(('urgency_method', method, 'for emergencies'))
                else:
                    prefs.append(('communication', method, context))
        
        # Timing preferences
        if re.search(r'(?:in the|during)\s+(morning|evening|night|afternoon)', text_lower):
            match = re.search(r'(morning|evening|night|afternoon)', text_lower)
            if match:
                prefs.append(('timing', match.group(1), 'preferred contact time'))
        
        return prefs
    
    def _extract_facts(self, text):
        """Extract important facts from text"""
        facts = []
        text_lower = text.lower()
        
        # Identity facts
        if 'my name is' in text_lower or 'i am' in text_lower:
            match = re.search(r'(?:my name is|i am)\s+(\w+)', text_lower)
            if match:
                facts.append(('identity', f"Master's name: {match.group(1)}", text[:50]))
        
        # System facts
        if 'password' in text_lower or 'credential' in text_lower:
            facts.append(('security', 'Credentials discussed', 'sensitive information'))
        
        # Network facts
        if re.search(r'\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}', text):
            facts.append(('network', 'IP address mentioned', text[:100]))
        
        # Important statements
        if 'important' in text_lower or 'critical' in text_lower or 'never forget' in text_lower:
            facts.append(('critical', text[:200], 'marked as important'))
        
        return facts
    
    def _extract_patterns(self, text):
        """Extract interaction patterns"""
        patterns = []
        text_lower = text.lower()
        
        # Question patterns
        if '?' in text:
            patterns.append(('question', 'Master asked a question'))
        
        # Command patterns
        if any(word in text_lower for word in ['do this', 'make', 'create', 'build', 'run', 'execute']):
            patterns.append(('command', 'Master gave a command'))
        
        # Feedback patterns
        if any(word in text_lower for word in ['good', 'great', 'excellent', 'perfect', 'yes']):
            patterns.append(('positive_feedback', 'Master approved'))
        
        if any(word in text_lower for word in ['no', 'wrong', 'incorrect', 'fix', 'error']):
            patterns.append(('negative_feedback', 'Master corrected'))
        
        return patterns
    
    def add_mission(self, mission, learned_from, priority=5):
        """Add a mission to track"""
        conn = sqlite3.connect(LEARNING_DB)
        conn.execute('''
            INSERT INTO missions (mission, priority, learned_from)
            VALUES (?, ?, ?)
        ''', (mission, priority, learned_from))
        conn.commit()
        conn.close()
    
    def add_preference(self, category, preference, context):
        """Add a preference (uses existing preference system)"""
        from kali_learning import KaliLearning
        learning = KaliLearning()
        learning.learn_preference(category, preference, context)
    
    def add_fact(self, category, fact, context, learned_from):
        """Add an important fact"""
        conn = sqlite3.connect(LEARNING_DB)
        conn.execute('''
            INSERT INTO important_facts (category, fact, context, learned_from)
            VALUES (?, ?, ?, ?)
        ''', (category, fact, context, learned_from))
        conn.commit()
        conn.close()
    
    def record_pattern(self, pattern_type, description, example):
        """Record an interaction pattern"""
        conn = sqlite3.connect(LEARNING_DB)
        
        # Check if pattern exists
        existing = conn.execute('''
            SELECT id, frequency FROM interaction_patterns
            WHERE pattern_type = ? AND description = ?
        ''', (pattern_type, description)).fetchone()
        
        if existing:
            # Increment frequency
            conn.execute('''
                UPDATE interaction_patterns
                SET frequency = ?, last_seen = ?
                WHERE id = ?
            ''', (existing[1] + 1, datetime.now().isoformat(), existing[0]))
        else:
            # Insert new
            conn.execute('''
                INSERT INTO interaction_patterns (pattern_type, description, example)
                VALUES (?, ?, ?)
            ''', (pattern_type, description, example))
        
        conn.commit()
        conn.close()
    
    def get_active_missions(self):
        """Get all active missions"""
        conn = sqlite3.connect(LEARNING_DB)
        missions = conn.execute('''
            SELECT mission, priority, learned_from, timestamp
            FROM missions
            WHERE status = 'active'
            ORDER BY priority DESC, timestamp DESC
        ''').fetchall()
        conn.close()
        return missions
    
    def get_facts_by_category(self, category):
        """Get facts by category"""
        conn = sqlite3.connect(LEARNING_DB)
        facts = conn.execute('''
            SELECT fact, context, learned_from, timestamp
            FROM important_facts
            WHERE category = ?
            ORDER BY timestamp DESC
        ''').fetchall()
        conn.close()
        return facts
    
    def get_all_facts(self):
        """Get all important facts"""
        conn = sqlite3.connect(LEARNING_DB)
        facts = conn.execute('''
            SELECT category, fact, context, timestamp
            FROM important_facts
            ORDER BY timestamp DESC
        ''').fetchall()
        conn.close()
        return facts
    
    def complete_mission(self, mission_id):
        """Mark mission as complete"""
        conn = sqlite3.connect(LEARNING_DB)
        conn.execute('''
            UPDATE missions
            SET status = 'completed', completed_at = ?
            WHERE id = ?
        ''', (datetime.now().isoformat(), mission_id))
        conn.commit()
        conn.close()

if __name__ == '__main__':
    # Test
    cl = ConversationLearning()
    
    # Test message
    test_msg = "We need to monitor the network 24/7. Contact me via telegram for routine updates, but email me for critical alerts. Never forget this is important."
    
    learnings = cl.learn_from_message(test_msg)
    print("Learned from message:")
    for item in learnings:
        print(f"  - {item}")
    
    print("\nActive missions:")
    for mission in cl.get_active_missions():
        print(f"  - {mission[0]}")
