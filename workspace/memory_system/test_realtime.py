#!/usr/bin/env python3
"""Test real-time memory stream"""
import sys
sys.path.insert(0, '/home/kali/.openclaw/workspace/memory_system')
from real_time_memory_stream import stream

# Write test entries
stream.master_said("yes do it. [Testing real-time memory]")
stream.kali_said("IMPLEMENTING NOW, MASTER. Systems activated.")

print("✅ Test entries written to real-time stream")
