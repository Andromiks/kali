#!/usr/bin/env python3
"""Test API Chat Endpoints"""
import requests
import json
import time

BASE_URL = "http://localhost:8080"

print("🧪 Testing API Chat Endpoints\n")

# 1. Test sending a message
print("1. Testing POST /api/chat/send...")
try:
    resp = requests.post(
        f"{BASE_URL}/api/chat/send",
        json={"message": "API test message from Master"},
        headers={"Content-Type": "application/json"},
        timeout=5
    )
    data = resp.json()
    print(f"   Status: {resp.status_code}")
    print(f"   Response: {json.dumps(data, indent=2)}")
    msg_id = data.get('id')
except Exception as e:
    print(f"   Error: {e}")
    msg_id = None

# 2. Test getting pending messages
print("\n2. Testing GET /api/chat/pending...")
try:
    resp = requests.get(f"{BASE_URL}/api/chat/pending", timeout=5)
    data = resp.json()
    print(f"   Status: {resp.status_code}")
    print(f"   Pending count: {data.get('count')}")
    print(f"   SQL mode: {data.get('sql')}")
    for p in data.get('pending', [])[:3]:
        print(f"   - {p['text'][:40]}... (ID: {p['id']})")
except Exception as e:
    print(f"   Error: {e}")

# 3. Test sending a response
print("\n3. Testing POST /api/chat/respond...")
if msg_id:
    try:
        resp = requests.post(
            f"{BASE_URL}/api/chat/respond",
            json={
                "text": "🤖 This is an API response from Kali via SQL!",
                "reply_to": msg_id
            },
            headers={"Content-Type": "application/json"},
            timeout=5
        )
        data = resp.json()
        print(f"   Status: {resp.status_code}")
        print(f"   Response: {json.dumps(data, indent=2)}")
        resp_id = data.get('id')
    except Exception as e:
        print(f"   Error: {e}")
        resp_id = None
else:
    print("   Skipping (no msg_id)")

# 4. Test polling for responses
print("\n4. Testing GET /api/chat/poll...")
time.sleep(1)  # Give a moment for response to be stored
try:
    resp = requests.get(f"{BASE_URL}/api/chat/poll", timeout=5)
    data = resp.json()
    print(f"   Status: {resp.status_code}")
    print(f"   New responses: {len(data.get('responses', []))}")
    print(f"   SQL mode: {data.get('sql')}")
    for r in data.get('responses', []):
        print(f"   - {r['text'][:40]}... (reply_to: {r.get('reply_to')})")
except Exception as e:
    print(f"   Error: {e}")

print("\n✅ API Test Complete!")
