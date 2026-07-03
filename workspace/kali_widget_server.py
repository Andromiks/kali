#!/usr/bin/env python3
"""Tiny server that spawns video widgets on click."""
from http.server import HTTPServer, BaseHTTPRequestHandler
import subprocess, urllib.parse, os, json

class WidgetHandler(BaseHTTPRequestHandler):
    def do_GET(self):
        parsed = urllib.parse.urlparse(self.path)
        params = urllib.parse.parse_qs(parsed.query)
        
        if '/play' in parsed.path and 'v' in params:
            vid = params['v'][0]
            title = params.get('t', ['Video'])[0]
            
            # Create widget HTML
            html = f'''<!DOCTYPE html><html><body style="margin:0;background:#000;height:100vh;">
<iframe src="https://www.youtube.com/embed/{vid}?autoplay=1" width="100%" height="100%" frameborder="0" allow="autoplay;encrypted-media;picture-in-picture" allowfullscreen style="position:absolute;top:0;left:0;width:100%;height:100%;"></iframe>
</body></html>'''
            tmp = f'/tmp/yt_widget_{vid}.html'
            with open(tmp, 'w') as f:
                f.write(html)
            
            # Spawn widget
            subprocess.Popen(['python3', '/home/kali/.openclaw/workspace/kali_widget_manager.py',
                            '--spawn', 'html', '--title', f'🎬 {title}', '--file', tmp],
                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            
            # Return JSON (the JS interceptor expects this)
            self.send_response(200)
            self.send_header('Content-Type', 'application/json')
            self.send_header('Access-Control-Allow-Origin', '*')
            self.end_headers()
            self.wfile.write(json.dumps({"ok": True, "title": title, "vid": vid}).encode())
            return
        
        # Health check
        if parsed.path == '/health' or parsed.path == '/':
            self.send_response(200)
            self.send_header('Content-Type', 'application/json')
            self.end_headers()
            self.wfile.write(json.dumps({"status": "ok"}).encode())
            return
        
        self.send_response(404)
        self.send_header('Content-Type', 'application/json')
        self.end_headers()
        self.wfile.write(json.dumps({"error": "not found"}).encode())

if __name__ == '__main__':
    server = HTTPServer(('127.0.0.1', 8099), WidgetHandler)
    print('Widget server on :8099')
    server.serve_forever()
