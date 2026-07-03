#!/usr/bin/env python3
"""
KALI LIVE MONITOR - Real-time Dashboard of Kali's Activities
Shows: Current tasks, agents running, cron jobs, thoughts, progress
"""

from flask import Flask, jsonify, render_template_string
from flask_socketio import SocketIO, emit
import json
import os
import subprocess
import threading
import time
from datetime import datetime

app = Flask(__name__)
app.config['SECRET_KEY'] = 'kali-monitor-secret'
socketio = SocketIO(app, cors_allowed_origins="*", async_mode='threading')

# Kali's current state
kali_state = {
    "status": "Active",
    "current_activity": "Building monitoring dashboard",
    "thought": "Master wants to see my processes - creating visibility",
    "last_update": datetime.now().isoformat(),
    "uptime": 0,
    "tasks_completed_today": 0,
    "active_agents": [],
    "cron_status": "Unknown",
    "recent_actions": []
}

def get_cron_status():
    """Get cron job status"""
    try:
        result = subprocess.run(
            ['/home/kali/.kali/bin/kali', 'cron', 'list', '--json'],
            capture_output=True,
            text=True,
            timeout=10
        )
        if result.returncode == 0:
            data = json.loads(result.stdout)
            # Native CLI returns {"jobs": [...], "total": N}
            return data.get('jobs', data) if isinstance(data, dict) else data
    except:
        pass
    return {"jobs": [], "status": "unavailable"}

def get_active_agents():
    """Get running agents"""
    try:
        result = subprocess.run(
            ['/home/kali/.kali/bin/kali', 'sessions', 'list'],
            capture_output=True,
            text=True,
            timeout=10
        )
        if result.returncode == 0:
            return json.loads(result.stdout)
    except:
        pass
    return {"sessions": []}

def get_git_status():
    """Get git repository status"""
    try:
        result = subprocess.run(
            ['git', '-C', '/home/kali/.openclaw/workspace', 'status', '--short'],
            capture_output=True,
            text=True,
            timeout=5
        )
        changes = result.stdout.strip().split('\n') if result.stdout else []
        return {
            "changes": len([c for c in changes if c]),
            "files": changes
        }
    except:
        return {"changes": 0, "files": []}

def update_kali_state():
    """Continuously update Kali's state"""
    while True:
        try:
            # Update timestamp
            kali_state["last_update"] = datetime.now().isoformat()
            kali_state["uptime"] += 30
            
            # Get cron jobs
            cron = get_cron_status()
            kali_state["cron_status"] = f"{len(cron.get('jobs', []))} jobs active"
            
            # Get agents
            agents = get_active_agents()
            active = agents.get('sessions', [])
            kali_state["active_agents"] = [
                {"id": s.get('sessionKey', 'unknown'), 
                 "type": s.get('kind', 'unknown'),
                 "active": s.get('lastActiveMinutes', 0)}
                for s in active[-5:]  # Last 5
            ]
            
            # Get git status
            git = get_git_status()
            if git["changes"] > 0:
                kali_state["recent_actions"].append({
                    "time": datetime.now().isoformat(),
                    "action": f"Git: {git['changes']} uncommitted changes",
                    "type": "git"
                })
            
            # Trim recent actions
            kali_state["recent_actions"] = kali_state["recent_actions"][-20:]
            
            # Broadcast update
            socketio.emit('kali_update', kali_state)
            
        except Exception as e:
            kali_state["thought"] = f"Monitor error: {str(e)}"
        
        time.sleep(30)  # Update every 30 seconds

@app.route('/')
def monitor_dashboard():
    """Live monitoring dashboard"""
    return render_template_string('''
    <!DOCTYPE html>
    <html>
    <head>
        <title>🔴 Kali Live Monitor</title>
        <meta charset="UTF-8">
        <script src="https://cdn.socket.io/4.5.4/socket.io.min.js"></script>
        <style>
            * { margin: 0; padding: 0; box-sizing: border-box; }
            body { 
                font-family: 'Segoe UI', sans-serif; 
                background: #0a0a0a;
                color: #00ff00;
                min-height: 100vh;
                padding: 20px;
            }
            .header { 
                background: linear-gradient(90deg, #1a1a1a, #2a2a2a);
                padding: 20px;
                border-radius: 10px;
                border-left: 5px solid #00ff00;
                margin-bottom: 20px;
            }
            .header h1 { color: #00ff00; font-size: 2em; }
            .header h1::before { content: "🔴 "; animation: pulse 2s infinite; }
            @keyframes pulse { 0%, 100% { opacity: 1; } 50% { opacity: 0.5; } }
            
            .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(350px, 1fr)); gap: 20px; }
            
            .panel {
                background: #1a1a1a;
                border-radius: 10px;
                padding: 20px;
                border: 1px solid #333;
            }
            .panel h2 {
                color: #00ff00;
                border-bottom: 2px solid #00ff00;
                padding-bottom: 10px;
                margin-bottom: 15px;
            }
            
            .status-badge {
                display: inline-block;
                padding: 5px 15px;
                border-radius: 20px;
                font-weight: bold;
                background: #00ff00;
                color: #000;
            }
            
            .thought-box {
                background: #0d1f0d;
                border-left: 3px solid #00ff00;
                padding: 15px;
                margin: 10px 0;
                font-style: italic;
                border-radius: 0 5px 5px 0;
            }
            
            .activity-item {
                background: #222;
                padding: 10px;
                margin: 5px 0;
                border-radius: 5px;
                border-left: 3px solid #444;
            }
            .activity-item.agent { border-left-color: #00ff00; }
            .activity-item.cron { border-left-color: #ffaa00; }
            .activity-item.git { border-left-color: #00aaff; }
            
            .timestamp {
                color: #666;
                font-size: 0.8em;
            }
            
            .metric {
                display: inline-block;
                margin: 10px 15px 10px 0;
                padding: 10px 20px;
                background: #222;
                border-radius: 5px;
            }
            .metric-value {
                color: #00ff00;
                font-size: 1.5em;
                font-weight: bold;
            }
            
            .progress-bar {
                width: 100%;
                height: 20px;
                background: #333;
                border-radius: 10px;
                overflow: hidden;
                margin: 10px 0;
            }
            .progress-fill {
                height: 100%;
                background: linear-gradient(90deg, #00ff00, #00aa00);
                border-radius: 10px;
                transition: width 0.3s;
            }
        </style>
    </head>
    <body>
        <div class="header">
            <h1>KALI LIVE MONITOR</h1>
            <p>Real-time visibility into Kali's activities, thoughts, and processes</p>
            <div class="timestamp" id="lastUpdate"></div>
        </div>
        
        <div class="grid">
            <div class="panel">
                <h2>🤖 Current Status</h2>
                <div class="status-badge" id="status">Active</div>
                <div class="metric">
                    <div class="metric-value" id="uptime">0</div>
                    <div>Uptime (sec)</div>
                </div>
                <div class="metric">
                    <div class="metric-value" id="tasksCompleted">0</div>
                    <div>Tasks Today</div>
                </div>
                <h3 style="margin-top: 20px; color: #ffaa00;">Current Activity:</h3>
                <div id="currentActivity">Initializing...</div>
            </div>
            
            <div class="panel">
                <h2>💭 Live Thought</h2>
                <div class="thought-box" id="thought">
                    Monitoring systems initialized. Waiting for data...
                </div>
            </div>
            
            <div class="panel">
                <h2>👥 Active Agents</h2>
                <div id="agents">
                    <div class="activity-item">Checking...</div>
                </div>
            </div>
            
            <div class="panel">
                <h2>⏰ Cron Jobs</h2>
                <div id="cronStatus">Checking...</div>
                <div style="margin-top: 15px;">
                    <small>Next runs will appear here</small>
                </div>
            </div>
            
            <div class="panel" style="grid-column: 1 / -1;">
                <h2>📋 Recent Actions</h2>
                <div id="recentActions">
                    <div class="activity-item">Waiting for activity...</div>
                </div>
            </div>
        </div>
        
        <script>
            const socket = io();
            
            socket.on('kali_update', function(data) {
                document.getElementById('status').textContent = data.status;
                document.getElementById('uptime').textContent = data.uptime;
                document.getElementById('tasksCompleted').textContent = data.tasks_completed_today;
                document.getElementById('currentActivity').textContent = data.current_activity;
                document.getElementById('thought').textContent = data.thought;
                document.getElementById('lastUpdate').textContent = 'Last Update: ' + new Date(data.last_update).toLocaleString();
                document.getElementById('cronStatus').textContent = data.cron_status;
                
                // Update agents
                const agentsDiv = document.getElementById('agents');
                if (data.active_agents.length === 0) {
                    agentsDiv.innerHTML = '<div class="activity-item">No active agents</div>';
                } else {
                    agentsDiv.innerHTML = data.active_agents.map(a => 
                        `<div class="activity-item agent">
                            <strong>${a.id}</strong> (${a.type})<br>
                            <small>Active ${a.active} minutes ago</small>
                        </div>`
                    ).join('');
                }
                
                // Update recent actions
                const actionsDiv = document.getElementById('recentActions');
                if (data.recent_actions.length === 0) {
                    actionsDiv.innerHTML = '<div class="activity-item">No recent actions</div>';
                } else {
                    actionsDiv.innerHTML = data.recent_actions.slice().reverse().map(a => 
                        `<div class="activity-item ${a.type}">
                            <div class="timestamp">${new Date(a.time).toLocaleTimeString()}</div>
                            ${a.action}
                        </div>`
                    ).join('');
                }
            });
            
            socket.on('connect', function() {
                console.log('Connected to Kali monitor');
            });
        </script>
    </body>
    </html>
    ''')

@app.route('/api/status')
def api_status():
    return jsonify(kali_state)

if __name__ == '__main__':
    # Start state updater in background
    updater = threading.Thread(target=update_kali_state, daemon=True)
    updater.start()
    
    print("🔴 KALI LIVE MONITOR")
    print("URL: http://localhost:8081")
    socketio.run(app, host='0.0.0.0', port=8081, debug=False, allow_unsafe_werkzeug=True)
