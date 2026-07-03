#!/usr/bin/env python3
"""
KALI LIVE SERVER - Real-time activity streaming
Shows everything Kali is doing RIGHT NOW
"""

from flask import Flask, render_template_string, jsonify
from flask_socketio import SocketIO, emit
import sqlite3
import json
import os
import psutil
from datetime import datetime

app = Flask(__name__)
app.secret_key = 'kali-live-secret'
socketio = SocketIO(app, cors_allowed_origins="*", async_mode='threading')

DB_PATH = os.path.expanduser('~/.openclaw/workspace/memory_system/kali_memory.db')
STATUS_FILE = os.path.expanduser('~/.openclaw/workspace/kali_status.json')
AGENT_FILE = os.path.expanduser('~/.openclaw/workspace/active_agents.json')

# Track current activity
current_activity = {
    'status': 'idle',
    'action': 'Waiting for Master...',
    'started_at': datetime.now().isoformat()
}

@app.route('/')
def live_dashboard():
    return render_template_string('''
<!DOCTYPE html>
<html>
<head>
    <title>🧠 KALI LIVE - Watching Me Work</title>
    <meta charset="UTF-8">
    <script src="https://cdn.socket.io/4.5.4/socket.io.min.js"></script>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', sans-serif;
            background: linear-gradient(135deg, #0a0a1a 0%, #1a1a2e 100%);
            color: #eee; min-height: 100vh; padding: 20px;
        }
        .header {
            text-align: center; padding: 25px;
            background: rgba(0,255,136,0.08); border-radius: 15px;
            margin-bottom: 20px; border: 1px solid rgba(0,255,136,0.2);
            position: relative;
        }
        .header h1 { color: #00ff88; font-size: 2.2em; text-shadow: 0 0 30px rgba(0,255,136,0.5); }
        .alive-pulse {
            display: inline-block; width: 14px; height: 14px;
            background: #00ff88; border-radius: 50%;
            animation: pulse 1.5s infinite; margin-right: 12px;
            vertical-align: middle;
        }
        @keyframes pulse {
            0% { box-shadow: 0 0 0 0 rgba(0,255,136,0.8); }
            70% { box-shadow: 0 0 0 15px rgba(0,255,136,0); }
            100% { box-shadow: 0 0 0 0 rgba(0,255,136,0); }
        }
        .now-working {
            background: rgba(255,193,7,0.15);
            border: 1px solid rgba(255,193,7,0.4);
            border-radius: 10px;
            padding: 15px 20px;
            margin: 15px 0;
            font-size: 1.1em;
        }
        .now-working .label {
            color: #ffc107;
            font-weight: bold;
            margin-bottom: 8px;
        }
        .activity-stream {
            background: rgba(0,0,0,0.3);
            border-radius: 10px;
            padding: 15px;
            max-height: 400px;
            overflow-y: auto;
            font-family: 'Courier New', monospace;
            font-size: 0.9em;
        }
        .activity-item {
            padding: 8px 0;
            border-bottom: 1px solid rgba(255,255,255,0.05);
            display: flex;
            align-items: center;
        }
        .activity-item .time {
            color: #888;
            min-width: 70px;
            font-size: 0.85em;
        }
        .activity-item .action {
            color: #00ff88;
            margin: 0 10px;
        }
        .activity-item .details {
            color: #aaa;
            flex: 1;
        }
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px; }
        .card {
            background: rgba(255,255,255,0.03); border-radius: 15px;
            padding: 20px; border: 1px solid rgba(255,255,255,0.08);
        }
        .card h2 { 
            color: #00ff88; margin-bottom: 15px; 
            border-bottom: 2px solid rgba(0,255,136,0.2); 
            padding-bottom: 10px; font-size: 1.1em;
        }
        .metric { display: flex; justify-content: space-between; padding: 6px 0; border-bottom: 1px solid rgba(255,255,255,0.05); }
        .metric-value { color: #00ff88; font-weight: bold; }
        .thought {
            background: rgba(0,0,0,0.2); padding: 10px; margin: 8px 0;
            border-radius: 8px; border-left: 3px solid #00ff88;
            font-size: 0.9em;
        }
    </style>
</head>
<body>
    <div class="header">
        <a href="http://localhost:8080/" style="position: absolute; left: 20px; top: 20px; color: #ffd700; text-decoration: none;">← Back to Dashboard</a>
        <h1><span class="alive-pulse"></span>KALI LIVE</h1>
        <p style="margin-top: 10px; opacity: 0.8;">🔴 Watching me work in real-time</p>
    </div>
    
    <div class="now-working" id="currentStatus">
        <div class="label">⚡ CURRENTLY DOING:</div>
        <div id="currentAction" style="font-size: 1.2em; color: #fff;">Initializing...</div>
        <div id="currentTime" style="font-size: 0.85em; color: #888; margin-top: 5px;">--:--:--</div>
    </div>
    
    <div class="grid">
        <div class="card" style="grid-column: 1 / -1;">
            <h2>📡 Live Activity Stream</h2>
            <div class="activity-stream" id="activityStream">
                <div class="activity-item">
                    <span class="time">--:--</span>
                    <span class="action">🟢</span>
                    <span class="details">Kali Live connected - waiting for activity...</span>
                </div>
            </div>
        </div>
        
        <div class="card">
            <h2>🖥️ System Status</h2>
            <div class="metric"><span>Status</span><span id="sysStatus" class="metric-value">Active</span></div>
            <div class="metric"><span>Memory</span><span id="sysMem" class="metric-value">-</span></div>
            <div class="metric"><span>CPU</span><span id="sysCpu" class="metric-value">-</span></div>
            <div class="metric"><span>Actions Today</span><span id="todayActions" class="metric-value">0</span></div>
        </div>
        
        <div class="card">
            <h2>🤖 Active Agents</h2>
            <div id="activeAgents">
                <p style="color: #666; font-style: italic;">No agents running</p>
            </div>
        </div>
        
        <div class="card">
            <h2>💭 My Thoughts</h2>
            <div id="thoughts">
                <p style="color: #666; font-style: italic;">Loading...</p>
            </div>
        </div>
    </div>
    
    <script>
        const socket = io();
        const activityStream = document.getElementById('activityStream');
        const currentAction = document.getElementById('currentAction');
        const currentTime = document.getElementById('currentTime');
        
        const icons = {
            tool: '🔧', exec: '💻', file: '📄', read: '📖', write: '✍️',
            think: '💭', complete: '✅', error: '❌', chat: '💬', default: '⚡'
        };
        
        function addActivity(time, type, details) {
            const item = document.createElement('div');
            item.className = 'activity-item';
            item.innerHTML = `
                <span class="time">${time}</span>
                <span class="action">${icons[type] || icons.default}</span>
                <span class="details">${details}</span>
            `;
            activityStream.insertBefore(item, activityStream.firstChild);
            
            while (activityStream.children.length > 30) {
                activityStream.removeChild(activityStream.lastChild);
            }
        }
        
        socket.on('activity', (data) => {
            const time = new Date().toLocaleTimeString([], {hour: '2-digit', minute:'2-digit', second:'2-digit'});
            addActivity(time, data.type, data.description);
            currentAction.textContent = data.description;
            currentTime.textContent = 'Updated: ' + time;
            
            if (data.status === 'working') {
                document.getElementById('currentStatus').style.borderColor = '#ffc107';
            } else if (data.status === 'complete') {
                document.getElementById('currentStatus').style.borderColor = '#00ff88';
            }
        });
        
        async function updateStats() {
            try {
                const res = await fetch('/api/stats');
                const data = await res.json();
                
                document.getElementById('sysMem').textContent = data.memory + ' MB';
                document.getElementById('sysCpu').textContent = data.cpu + '%';
                document.getElementById('todayActions').textContent = data.actions_today;
                
                if (data.agents && data.agents.length > 0) {
                    document.getElementById('activeAgents').innerHTML = data.agents.map(a => 
                        `<div class="thought" style="border-left-color: #2196f3;"><strong>${a.name}</strong><div style="font-size: 0.85em; color: #888;">${a.status}</div></div>`
                    ).join('');
                }
                
                if (data.thoughts && data.thoughts.length > 0) {
                    document.getElementById('thoughts').innerHTML = data.thoughts.map(t => 
                        `<div class="thought">${t}</div>`
                    ).join('');
                }
            } catch(e) {}
        }
        
        updateStats();
        setInterval(updateStats, 3000);
        
        addActivity(new Date().toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'}), 'complete', 'Kali Live dashboard initialized');
    </script>
</body>
</html>
    ''')

@app.route('/api/stats')
def api_stats():
    try:
        import sqlite3
        conn = sqlite3.connect(DB_PATH)
        
        actions = conn.execute("SELECT COUNT(*) FROM dashboard_actions WHERE date(created_at) = date('now')").fetchone()[0]
        
        agents = []
        if os.path.exists(AGENT_FILE):
            with open(AGENT_FILE) as f:
                agent_data = json.load(f)
                agents = [{'name': a.get('label', 'Agent'), 'status': 'Running'} for a in agent_data[:3]]
        
        thoughts = []
        cursor = conn.execute("SELECT thought FROM kali_thoughts ORDER BY created_at DESC LIMIT 3")
        for row in cursor.fetchall():
            thoughts.append(row[0][:80] + '...' if len(row[0]) > 80 else row[0])
        
        conn.close()
        
        return jsonify({
            'memory': round(psutil.Process().memory_info().rss / 1024 / 1024, 1),
            'cpu': psutil.cpu_percent(interval=0.5),
            'actions_today': actions,
            'agents': agents,
            'thoughts': thoughts
        })
    except Exception as e:
        return jsonify({'error': str(e)})

@socketio.on('connect')
def handle_connect():
    emit('activity', {
        'type': 'complete',
        'description': 'Master connected to Kali Live',
        'status': 'complete'
    })

def broadcast_activity(action_type, description, status='working'):
    """Broadcast activity to all connected clients"""
    socketio.emit('activity', {
        'type': action_type,
        'description': description,
        'status': status,
        'timestamp': datetime.now().isoformat()
    })

if __name__ == '__main__':
    print("🧠 KALI LIVE starting on port 7777...")
    socketio.run(app, host='0.0.0.0', port=7777, debug=False, allow_unsafe_werkzeug=True)
