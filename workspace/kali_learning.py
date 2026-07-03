#!/usr/bin/env python3
"""
KALI LEARNING SYSTEM - Learn from mistakes, adapt, improve
Tracks outcomes, identifies patterns, adjusts behavior
"""

import json
import sqlite3
from pathlib import Path
from datetime import datetime, timedelta
from collections import defaultdict

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
DB_PATH = WORKSPACE / 'memory_system' / 'kali_memory.db'
LEARNING_DB = WORKSPACE / 'kali_learning.db'

class KaliLearning:
    def __init__(self):
        self._init_db()
        self.patterns = self._load_patterns()
    
    def _init_db(self):
        """Create learning database"""
        conn = sqlite3.connect(LEARNING_DB)
        conn.executescript('''
            CREATE TABLE IF NOT EXISTS actions (
                id INTEGER PRIMARY KEY,
                action_type TEXT,
                context TEXT,
                decision TEXT,
                outcome TEXT,
                success BOOLEAN,
                timestamp DATETIME DEFAULT CURRENT_TIMESTAMP
            );
            
            CREATE TABLE IF NOT EXISTS patterns (
                id INTEGER PRIMARY KEY,
                pattern_type TEXT,
                condition TEXT,
                learned_response TEXT,
                confidence REAL DEFAULT 0.5,
                success_count INTEGER DEFAULT 0,
                failure_count INTEGER DEFAULT 0,
                last_updated DATETIME DEFAULT CURRENT_TIMESTAMP
            );
            
            CREATE TABLE IF NOT EXISTS improvements (
                id INTEGER PRIMARY KEY,
                area TEXT,
                problem TEXT,
                solution TEXT,
                implemented BOOLEAN DEFAULT 0,
                result TEXT,
                timestamp DATETIME DEFAULT CURRENT_TIMESTAMP
            );
            
            CREATE TABLE IF NOT EXISTS preferences (
                id INTEGER PRIMARY KEY,
                category TEXT,
                preference TEXT,
                context TEXT,
                confidence REAL DEFAULT 1.0,
                learned_from TEXT,
                timestamp DATETIME DEFAULT CURRENT_TIMESTAMP
            );
            
            CREATE INDEX IF NOT EXISTS idx_actions_type ON actions(action_type);
            CREATE INDEX IF NOT EXISTS idx_patterns_type ON patterns(pattern_type);
            CREATE INDEX IF NOT EXISTS idx_preferences_category ON preferences(category);
        ''')
        conn.close()
    
    def _load_patterns(self):
        """Load learned patterns"""
        conn = sqlite3.connect(LEARNING_DB)
        rows = conn.execute('SELECT pattern_type, condition, learned_response, confidence FROM patterns WHERE confidence > 0.6').fetchall()
        conn.close()
        
        patterns = defaultdict(list)
        for row in rows:
            patterns[row[0]].append({
                'condition': row[1],
                'response': row[2],
                'confidence': row[3]
            })
        return patterns
    
    def record_action(self, action_type, context, decision, outcome, success):
        """Record every action and its outcome"""
        conn = sqlite3.connect(LEARNING_DB)
        conn.execute('''
            INSERT INTO actions (action_type, context, decision, outcome, success)
            VALUES (?, ?, ?, ?, ?)
        ''', (action_type, context, decision, outcome, success))
        conn.commit()
        conn.close()
        
        # Learn from this action
        self._learn_from_action(action_type, context, decision, success)
    
    def _learn_from_action(self, action_type, context, decision, success):
        """Extract patterns from action outcomes"""
        conn = sqlite3.connect(LEARNING_DB)
        
        # Check if pattern exists
        pattern = conn.execute('''
            SELECT id, success_count, failure_count, confidence 
            FROM patterns 
            WHERE pattern_type = ? AND condition = ? AND learned_response = ?
        ''', (action_type, context, decision)).fetchone()
        
        if pattern:
            # Update existing pattern
            pid, succ, fail, conf = pattern
            if success:
                succ += 1
            else:
                fail += 1
            
            # Recalculate confidence
            total = succ + fail
            new_conf = succ / total if total > 0 else 0.5
            
            conn.execute('''
                UPDATE patterns 
                SET success_count = ?, failure_count = ?, confidence = ?, last_updated = ?
                WHERE id = ?
            ''', (succ, fail, new_conf, datetime.now().isoformat(), pid))
        else:
            # Create new pattern
            conn.execute('''
                INSERT INTO patterns (pattern_type, condition, learned_response, success_count, failure_count, confidence)
                VALUES (?, ?, ?, ?, ?, ?)
            ''', (action_type, context, decision, 1 if success else 0, 0 if success else 1, 1.0 if success else 0.0))
        
        conn.commit()
        conn.close()
        
        # Reload patterns
        self.patterns = self._load_patterns()
    
    def get_learned_response(self, action_type, context):
        """Get best learned response for a situation"""
        if action_type in self.patterns:
            for pattern in self.patterns[action_type]:
                if pattern['condition'] in context or context in pattern['condition']:
                    if pattern['confidence'] > 0.7:
                        return pattern['response']
        return None
    
    def analyze_failures(self):
        """Analyze recent failures and suggest improvements"""
        conn = sqlite3.connect(LEARNING_DB)
        
        # Get failures from last 24 hours
        failures = conn.execute('''
            SELECT action_type, context, decision, outcome
            FROM actions
            WHERE success = 0 AND timestamp > datetime('now', '-1 day')
            ORDER BY timestamp DESC
        ''').fetchall()
        
        # Group by action type
        failure_groups = defaultdict(list)
        for f in failures:
            failure_groups[f[0]].append({
                'context': f[1],
                'decision': f[2],
                'outcome': f[3]
            })
        
        improvements = []
        for action_type, fails in failure_groups.items():
            if len(fails) >= 2:  # Pattern of failure
                improvement = {
                    'area': action_type,
                    'problem': f'Repeated failures ({len(fails)}x)',
                    'suggestion': self._suggest_improvement(action_type, fails)
                }
                improvements.append(improvement)
                
                # Record improvement suggestion
                conn.execute('''
                    INSERT INTO improvements (area, problem, solution)
                    VALUES (?, ?, ?)
                ''', (action_type, improvement['problem'], improvement['suggestion']))
        
        conn.commit()
        conn.close()
        return improvements
    
    def _suggest_improvement(self, action_type, failures):
        """Generate improvement suggestion based on failures"""
        # Simple heuristics for common issues
        if action_type == 'network_scan':
            return 'Increase timeout or check network connectivity before scanning'
        elif action_type == 'git_commit':
            return 'Verify git config and check for merge conflicts'
        elif action_type == 'dashboard_check':
            return 'Check if PHP service is running and port 8080 is available'
        elif action_type == 'backup':
            return 'Verify disk space and backup destination accessibility'
        else:
            return f'Review {action_type} implementation and add error handling'
    
    def get_success_rate(self, action_type, hours=24):
        """Calculate success rate for an action type"""
        conn = sqlite3.connect(LEARNING_DB)
        result = conn.execute('''
            SELECT 
                COUNT(*) as total,
                SUM(CASE WHEN success = 1 THEN 1 ELSE 0 END) as successes
            FROM actions
            WHERE action_type = ? AND timestamp > datetime('now', ?)
        ''', (action_type, f'-{hours} hours')).fetchone()
        conn.close()
        
        if result[0] > 0:
            return (result[1] / result[0]) * 100
        return None
    
    def should_retry(self, action_type, context):
        """Decide if action should be retried based on learning"""
        success_rate = self.get_success_rate(action_type, hours=1)
        
        if success_rate is None:
            return True  # No data, try it
        
        if success_rate < 30:
            return False  # Failing too much, don't retry
        
        # Check if we learned a better approach
        learned = self.get_learned_response(action_type, context)
        if learned:
            return True  # We learned something, try again
        
        return success_rate > 50
    
    def get_learning_stats(self):
        """Get overall learning statistics"""
        conn = sqlite3.connect(LEARNING_DB)
        
        stats = {
            'total_actions': conn.execute('SELECT COUNT(*) FROM actions').fetchone()[0],
            'patterns_learned': conn.execute('SELECT COUNT(*) FROM patterns WHERE confidence > 0.7').fetchone()[0],
            'improvements_suggested': conn.execute('SELECT COUNT(*) FROM improvements').fetchone()[0],
            'preferences_learned': conn.execute('SELECT COUNT(*) FROM preferences').fetchone()[0],
            'success_rate_24h': 0
        }
        
        result = conn.execute('''
            SELECT 
                COUNT(*) as total,
                SUM(CASE WHEN success = 1 THEN 1 ELSE 0 END) as successes
            FROM actions
            WHERE timestamp > datetime('now', '-1 day')
        ''').fetchone()
        
        if result[0] > 0:
            stats['success_rate_24h'] = round((result[1] / result[0]) * 100, 1)
        
        conn.close()
        return stats
    
    def learn_preference(self, category, preference, context="", confidence=1.0):
        """Learn a user preference (communication, timing, etc.)"""
        conn = sqlite3.connect(LEARNING_DB)
        
        # Check if preference exists
        existing = conn.execute('''
            SELECT id FROM preferences 
            WHERE category = ? AND preference = ?
        ''', (category, preference)).fetchone()
        
        if existing:
            # Update confidence
            conn.execute('''
                UPDATE preferences 
                SET confidence = ?, context = ?, timestamp = ?
                WHERE id = ?
            ''', (confidence, context, datetime.now().isoformat(), existing[0]))
        else:
            # Insert new preference
            conn.execute('''
                INSERT INTO preferences (category, preference, context, confidence, learned_from)
                VALUES (?, ?, ?, ?, ?)
            ''', (category, preference, context, confidence, 'user_instruction'))
        
        conn.commit()
        conn.close()
    
    def get_preference(self, category):
        """Get learned preference for a category"""
        conn = sqlite3.connect(LEARNING_DB)
        result = conn.execute('''
            SELECT preference, context, confidence 
            FROM preferences 
            WHERE category = ? 
            ORDER BY confidence DESC, timestamp DESC 
            LIMIT 1
        ''', (category,)).fetchone()
        conn.close()
        
        if result:
            return {
                'preference': result[0],
                'context': result[1],
                'confidence': result[2]
            }
        return None
    
    def get_all_preferences(self):
        """Get all learned preferences"""
        conn = sqlite3.connect(LEARNING_DB)
        results = conn.execute('''
            SELECT category, preference, context, confidence, timestamp
            FROM preferences
            ORDER BY category, confidence DESC
        ''').fetchall()
        conn.close()
        
        prefs = {}
        for row in results:
            if row[0] not in prefs:
                prefs[row[0]] = {
                    'preference': row[1],
                    'context': row[2],
                    'confidence': row[3],
                    'learned': row[4]
                }
        return prefs

if __name__ == '__main__':
    learning = KaliLearning()
    
    # Test
    learning.record_action('test', 'startup', 'initialize', 'success', True)
    stats = learning.get_learning_stats()
    print(json.dumps(stats, indent=2))
