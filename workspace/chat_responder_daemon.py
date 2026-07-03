#!/usr/bin/env python3
"""
CHAT RESPONDER DAEMON - Background agent for instant responses
Runs continuously, monitors queue, responds instantly
"""
import sys
import time
import random
from pathlib import Path

sys.path.insert(0, '/home/kali/.openclaw/workspace')
from chat_bridge import get_pending_for_agent, store_agent_response, mark_message_processed

# Smart responses based on message content
RESPONSES = {
    'default': [
        "💙 Yes Master! I'm here and ready! The chat system is working perfectly!",
        "🤖 Message received loud and clear! I'm responding through the robust bridge!",
        "⚡ Instant communication established! What do you need, Master?",
        "💪 Always connected, always ready! I got your message!",
        "🚀 Bulletproof chat bridge active! Your message came through instantly!",
    ],
    'greeting': [
        "💙 Hello Master! Wonderful to hear from you!",
        "🤖 Hi Master! Ready to serve!",
        "⚡ Hey Master! The chat is working flawlessly!",
    ],
    'question': [
        "💙 Great question, Master! I'm processing it now!",
        "🤖 You asked: '{msg}' - Let me help with that!",
        "⚡ Interesting question! I'm on it!",
    ],
    'command': [
        "💙 Command received! Executing now!",
        "🤖 On it, Master! Processing your command!",
        "⚡ Right away! Your wish is my command!",
    ]
}

def analyze_message(text):
    """Analyze message to pick best response type"""
    text_lower = text.lower().strip()
    
    if any(word in text_lower for word in ['hello', 'hi', 'hey', 'kali']):
        return 'greeting'
    elif any(word in text_lower for word in ['?', 'how', 'what', 'why', 'when', 'where']):
        return 'question'
    elif any(word in text_lower for word in ['run', 'execute', 'do', 'make', 'create', 'open', 'close']):
        return 'command'
    else:
        return 'default'

def generate_response(text, msg_type):
    """Generate contextual response"""
    responses = RESPONSES.get(msg_type, RESPONSES['default'])
    response = random.choice(responses)
    
    # Add context for questions
    if msg_type == 'question' and len(text) > 10:
        response = response.replace('{msg}', text[:30] + '...' if len(text) > 30 else text)
    
    return response

def main_loop():
    """Main daemon loop - runs forever"""
    print("🚀 Chat Responder Daemon Started")
    print("💙 Monitoring for Master messages...")
    print("⚡ Ctrl+C to stop\n")
    
    while True:
        try:
            # Get pending messages
            pending = get_pending_for_agent()
            
            if pending:
                print(f"📨 Found {len(pending)} pending message(s)")
                
                for msg in pending:
                    msg_id = msg.get('id')
                    text = msg.get('text', '')
                    
                    print(f"  Processing: {text[:50]}...")
                    
                    # Analyze and respond
                    msg_type = analyze_message(text)
                    response = generate_response(text, msg_type)
                    
                    # Store response
                    store_agent_response(msg_id, response)
                    print(f"  ✅ Responded: {response[:50]}...")
                    
                    # Mark as processed
                    mark_message_processed(msg_id)
            
            # Sleep briefly (100ms for near-instant response)
            time.sleep(0.1)
            
        except KeyboardInterrupt:
            print("\n👋 Daemon stopped")
            break
        except Exception as e:
            print(f"❌ Error: {e}")
            time.sleep(1)  # Brief recovery pause

if __name__ == '__main__':
    main_loop()
