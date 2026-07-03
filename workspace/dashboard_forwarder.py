#!/usr/bin/env python3
"""
Dashboard Forwarder - Receives messages from dashboard chat and forwards to Kali's webchat
This runs on port 9000 and receives webhook POSTs from chat_v2.php
"""

from http.server import HTTPServer, BaseHTTPRequestHandler
import json
import subprocess
import threading
from pathlib import Path

DASHBOARD_CHAT_FILE = Path("/home/kali/.openclaw/workspace/dashboard_chat_history.json")
OPENCLAW_BIN = "/home/kali/.npm-global/bin/openclaw"
SESSION_KEY = "agent:main:main"

class ForwarderHandler(BaseHTTPRequestHandler):
    def log_message(self, format, *args):
        # Suppress default logging
        pass
    
    def do_POST(self):
        if self.path != '/forward':
            self.send_error(404)
            return
        
        try:
            content_len = int(self.headers.get('Content-Length', 0))
            post_data = self.rfile.read(content_len)
            data = json.loads(post_data)
            
            message = data.get('message', '').strip()
            sender = data.get('from', 'dashboard')
            
            if message and sender == 'dashboard':
                print(f"[Forwarder] Received from dashboard: {message[:50]}...")
                
                # Add to chat history file
                history = []
                if DASHBOARD_CHAT_FILE.exists():
                    try:
                        history = json.loads(DASHBOARD_CHAT_FILE.read_text())
                    except:
                        history = []
                
                history.append({
                    'id': f"msg-{threading.current_thread().ident}-{len(history)}",
                    'sender': 'Master',
                    'text': message,
                    'timestamp': datetime.now().isoformat()
                })
                
                # Keep only last 100
                history = history[-100:]
                DASHBOARD_CHAT_FILE.write_text(json.dumps(history))
                
                # Forward to OpenClaw using CLI
                try:
                    subprocess.Popen(
                        [OPENCLAW_BIN, "sessions", "send", SESSION_KEY, message],
                        stdout=subprocess.DEVNULL,
                        stderr=subprocess.DEVNULL,
                        env={**subprocess.os.environ, 'HOME': '/home/kali'}
                    )
                    print(f"[Forwarder] Forwarded to OpenClaw session: {SESSION_KEY}")
                except Exception as e:
                    print(f"[Forwarder] Error forwarding: {e}")
            
            self.send_response(200)
            self.send_header('Content-Type', 'application/json')
            self.end_headers()
            self.wfile.write(json.dumps({'success': True}).encode())
            
        except Exception as e:
            self.send_response(500)
            self.send_header('Content-Type', 'application/json')
            self.end_headers()
            self.wfile.write(json.dumps({'success': False, 'error': str(e)}).encode())
    
    def do_GET(self):
        self.send_response(200)
        self.send_header('Content-Type', 'text/plain')
        self.end_headers()
        self.wfile.write(b"Dashboard forwarder is running")

def run_forwarder(port=9000):
    server = HTTPServer(('127.0.0.1', port), ForwarderHandler)
    print(f"[*] Dashboard forwarder running on http://127.0.0.1:{port}")
    print(f"[*] Will forward messages to session: {SESSION_KEY}")
    server.serve_forever()

if __name__ == '__main__':
    from datetime import datetime
    run_forwarder()
