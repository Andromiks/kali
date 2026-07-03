#!/usr/bin/env python3
"""
Persistent transcription server — keeps faster-whisper model in memory.
Listens on localhost:5111, accepts audio file via POST /transcribe
"""

import os
import sys
import json
from http.server import HTTPServer, BaseHTTPRequestHandler
from socketserver import ThreadingMixIn
import tempfile
from faster_whisper import WhisperModel

print("Loading faster-whisper model (base)...", flush=True)
model = WhisperModel("base", device="cpu", compute_type="int8")
print("Model loaded and ready!", flush=True)


class TranscribeHandler(BaseHTTPRequestHandler):
    def do_POST(self):
        if self.path != '/transcribe':
            self.send_response(404)
            self.end_headers()
            return

        content_length = int(self.headers.get('Content-Length', 0))
        if content_length == 0:
            self._json_response(400, {"success": False, "error": "No data"})
            return

        # Read audio data and save to temp file
        audio_data = self.rfile.read(content_length)
        with tempfile.NamedTemporaryFile(suffix='.wav', delete=False) as f:
            f.write(audio_data)
            temp_path = f.name

        try:
            segments, info = model.transcribe(temp_path, beam_size=5)
            text = " ".join([seg.text for seg in segments]).strip()
            self._json_response(200, {
                "success": True,
                "text": text,
                "language": info.language,
                "duration": round(info.duration, 1)
            })
        except Exception as e:
            self._json_response(500, {"success": False, "error": str(e)})
        finally:
            os.unlink(temp_path)

    def _json_response(self, code, data):
        body = json.dumps(data).encode()
        self.send_response(code)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', len(body))
        self.end_headers()
        self.wfile.write(body)

    # Suppress request logs
    def log_message(self, format, *args):
        pass

    def do_GET(self):
        if self.path == '/health':
            self._json_response(200, {"status": "ok"})
        else:
            self.send_response(404)
            self.end_headers()


class ThreadingHTTPServer(ThreadingMixIn, HTTPServer):
    daemon_threads = True


if __name__ == '__main__':
    port = 5111
    server = ThreadingHTTPServer(('127.0.0.1', port), TranscribeHandler)
    print(f"Transcription server running on http://127.0.0.1:{port}", flush=True)
    server.serve_forever()
