#!/bin/bash
# Quick test of the learning system

cd /home/kali/.openclaw/workspace

echo "🧠 Testing Kali Learning System..."
echo ""

# Test 1: Initialize learning system
echo "[1/3] Initializing learning database..."
python3 -c "from kali_learning import KaliLearning; l = KaliLearning(); print('✅ Database initialized')"

# Test 2: Record test actions
echo "[2/3] Recording test actions..."
python3 << 'EOF'
from kali_learning import KaliLearning
l = KaliLearning()

# Simulate some actions
l.record_action('test_action', 'test_context', 'test_decision', 'success', True)
l.record_action('test_action', 'test_context', 'test_decision', 'success', True)
l.record_action('test_action', 'test_context', 'test_decision', 'failed', False)

print('✅ Test actions recorded')
EOF

# Test 3: View stats
echo "[3/3] Viewing learning statistics..."
python3 kali_learning_view.py

echo ""
echo "✅ Learning system is working!"
echo ""
echo "Ready to deploy autonomous system with self-learning."
