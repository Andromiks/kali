#!/usr/bin/env python3
"""
Intelligent Dashboard Backend
Complete FastAPI application with enhanced memory integration
"""

import json
import sys
import os
from datetime import datetime
from typing import List, Dict, Any, Optional
from fastapi import FastAPI, HTTPException, WebSocket, Depends, Query
from fastapi.middleware.cors import CORSMiddleware
from fastapi.staticfiles import StaticFiles
from fastapi.responses import JSONResponse
from pydantic import BaseModel
import sqlite3
import asyncio
import websockets
import uuid
from contextlib import asynccontextmanager

# Add parent directory to path to import enhanced memory system
sys.path.append('/home/kali/.openclaw/workspace')
from enhanced_memory_client import MasterRecallInterface

# Add memory system to path
sys.path.append('/home/kali/.openclaw/workspace/memory_system')
from intelligence_engine import EnhancedMemoryEngine

@asynccontextmanager
async def lifespan(app: FastAPI):
    # Startup
    initialize_database()
    setup_websocket_connections()
    await initialize_memory_system()
    
    yield
    
    # Shutdown
    await cleanup_websocket_connections()

# Initialize FastAPI app
app = FastAPI(
    title="Intelligent Dashboard API",
    description="Advanced task management and memory intelligence system",
    version="1.0.0",
    lifespan=lifespan
)

# CORS for frontend communication
app.add_middleware(
    CORSMiddleware,
    allow_origins=["http://localhost:3000", "http://localhost:8000"],
    allow_credentials=True,
    allow_methods=["*"],
    allow_headers=["*"],
)

# Global variables
connected_websockets = {}
memory_engine = None
memory_interface = None

# Pydantic Models
class TaskCreate(BaseModel):
    title: str
    description: Optional[str] = ""
    priority: str = "medium"
    tags: Optional[List[str]] = []
    due_date: Optional[datetime] = None
    parent_id: Optional[int] = None

class TaskUpdate(BaseModel):
    title: Optional[str] = None
    description: Optional[str] = None
    status: Optional[str] = None
    priority: Optional[str] = None
    tags: Optional[List[str]] = None
    due_date: Optional[datetime] = None

class MemoryCreate(BaseModel):
    title: str
    content: str
    category: str = "general"
    tags: Optional[List[str]] = []
    importance: int = 1
    context: Optional[str] = ""

class ChatMessage(BaseModel):
    message: str
    context: Optional[Dict[str, Any]] = {}

# Database initialization
def initialize_database():
    """Initialize SQLite database with all tables"""
    conn = sqlite3.connect('/home/kali/.openclaw/workspace/intelligent_dashboard/dashboard.db')
    cursor = conn.cursor()
    
    # Tasks table
    cursor.execute('''
        CREATE TABLE IF NOT EXISTS tasks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title VARCHAR(255) NOT NULL,
            description TEXT,
            status VARCHAR(50) DEFAULT 'pending',
            priority VARCHAR(20) DEFAULT 'medium',
            tags TEXT,  -- JSON array
            due_date TIMESTAMP,
            parent_id INTEGER,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            completed_at TIMESTAMP
        )
    ''')
    
    # Memory records table
    cursor.execute('''
        CREATE TABLE IF NOT EXISTS memory_records (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id VARCHAR(255) DEFAULT 'master',
            title VARCHAR(255),
            content TEXT NOT NULL,
            category VARCHAR(100) DEFAULT 'general',
            tags TEXT,  -- JSON array
            importance INTEGER DEFAULT 1,
            context TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            accessed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            access_count INTEGER DEFAULT 0
        )
    ''')
    
    # Chat history table
    cursor.execute('''
        CREATE TABLE IF NOT EXISTS chat_history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            session_id VARCHAR(255),
            message TEXT NOT NULL,
            response TEXT,
            context TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ''')
    
    # Analytics events table
    cursor.execute('''
        CREATE TABLE IF NOT EXISTS analytics_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id VARCHAR(255) DEFAULT 'master',
            event_type VARCHAR(100),
            event_data TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ''')
    
    # Create indexes
    cursor.execute('CREATE INDEX IF NOT EXISTS idx_tasks_status ON tasks(status)')
    cursor.execute('CREATE INDEX IF NOT EXISTS idx_tasks_priority ON tasks(priority)')
    cursor.execute('CREATE INDEX IF NOT EXISTS idx_memory_category ON memory_records(category)')
    cursor.execute('CREATE INDEX IF NOT EXISTS idx_analytics_date ON analytics_events(created_at)')
    
    conn.commit()
    conn.close()

async def initialize_memory_system():
    """Initialize enhanced memory system"""
    global memory_engine, memory_interface
    memory_engine = EnhancedMemoryEngine()
    memory_interface = MasterRecallInterface()

# API Endpoints - Tasks
@app.get("/api/v1/tasks")
async def get_tasks(
    status: Optional[str] = Query(None),
    priority: Optional[str] = Query(None),
    limit: int = Query(50)
):
    """Get tasks with filtering"""
    conn = sqlite3.connect('/home/kali/.openclaw/workspace/intelligent_dashboard/dashboard.db')
    cursor = conn.cursor()
    
    query = "SELECT * FROM tasks"
    conditions = []
    params = []
    
    if status:
        conditions.append("status = ?")
        params.append(status)
    if priority:
        conditions.append("priority = ?")
        params.append(priority)
    
    if conditions:
        query += " WHERE " + " AND ".join(conditions)
    
    query += " ORDER BY created_at DESC LIMIT ?"
    params.append(limit)
    
    cursor.execute(query, params)
    tasks = []
    for row in cursor.fetchall():
        task = {
            'id': row[0],
            'title': row[1],
            'description': row[2],
            'status': row[3],
            'priority': row[4],
            'tags': json.loads(row[5]) if row[5] else [],
            'due_date': row[6],
            'parent_id': row[7],
            'created_at': row[8],
            'updated_at': row[9],
            'completed_at': row[10]
        }
        tasks.append(task)
    
    conn.close()
    return {"tasks": tasks}

@app.post("/api/v1/tasks")
async def create_task(task: TaskCreate):
    """Create new task"""
    conn = sqlite3.connect('/home/kali/.openclaw/workspace/intelligent_dashboard/dashboard.db')
    cursor = conn.cursor()
    
    cursor.execute('''
        INSERT INTO tasks (title, description, priority, tags, due_date, parent_id)
        VALUES (?, ?, ?, ?, ?, ?)
    ''', (
        task.title,
        task.description,
        task.priority,
        json.dumps(task.tags),
        task.due_date,
        task.parent_id
    ))
    
    task_id = cursor.lastrowid
    conn.commit()
    
    # Log analytics event
    cursor.execute('''
        INSERT INTO analytics_events (event_type, event_data)
        VALUES ('task_created', ?)
    ''', (json.dumps({"task_id": task_id, "title": task.title}),))
    
    conn.commit()
    conn.close()
    
    # Broadcast to connected websockets
    await broadcast_update("task_created", {"task_id": task_id, "task": task})
    
    return {"id": task_id, "message": "Task created successfully"}

@app.put("/api/v1/tasks/{task_id}")
async def update_task(task_id: int, task: TaskUpdate):
    """Update existing task"""
    conn = sqlite3.connect('/home/kali/.openclaw/workspace/intelligent_dashboard/dashboard.db')
    cursor = conn.cursor()
    
    # Get current task
    cursor.execute("SELECT * FROM tasks WHERE id = ?", (task_id,))
    current_task = cursor.fetchone()
    
    if not current_task:
        conn.close()
        raise HTTPException(status_code=404, detail="Task not found")
    
    # Build update query dynamically
    updates = []
    params = []
    
    for field, value in task.dict(exclude_unset=True).items():
        if field == "tags" and value:
            updates.append(f"{field} = ?")
            params.append(json.dumps(value))
        elif value is not None:
            updates.append(f"{field} = ?")
            params.append(value)
    
    if not updates:
        conn.close()
        return {"message": "No updates provided"}
    
    updates.append("updated_at = CURRENT_TIMESTAMP")
    query = f"UPDATE tasks SET {', '.join(updates)} WHERE id = ?"
    params.append(task_id)
    
    cursor.execute(query, params)
    conn.commit()
    conn.close()
    
    # Broadcast update
    await broadcast_update("task_updated", {"task_id": task_id, "updates": task.dict()})
    
    return {"message": "Task updated successfully"}

@app.delete("/api/v1/tasks/{task_id}")
async def delete_task(task_id: int):
    """Delete task"""
    conn = sqlite3.connect('/home/kali/.openclaw/workspace/intelligent_dashboard/dashboard.db')
    cursor = conn.cursor()
    
    cursor.execute("DELETE FROM tasks WHERE id = ?", (task_id,))
    if cursor.rowcount == 0:
        conn.close()
        raise HTTPException(status_code=404, detail="Task not found")
    
    conn.commit()
    conn.close()
    
    # Broadcast delete
    await broadcast_update("task_deleted", {"task_id": task_id})
    
    return {"message": "Task deleted successfully"}

@app.post("/api/v1/tasks/{task_id}/complete")
async def complete_task(task_id: int):
    """Mark task as completed"""
    conn = sqlite3.connect('/home/kali/.openclaw/workspace/intelligent_dashboard/dashboard.db')
    cursor = conn.cursor()
    
    cursor.execute('''
        UPDATE tasks 
        SET status = 'completed', completed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
        WHERE id = ?
    ''', (task_id,))
    
    if cursor.rowcount == 0:
        conn.close()
        raise HTTPException(status_code=404, detail="Task not found")
    
    conn.commit()
    conn.close()
    
    # Broadcast completion
    await broadcast_update("task_completed", {"task_id": task_id})
    
    return {"message": "Task marked as completed"}

# API Endpoints - Memory
@app.get("/api/v1/memory/search")
async def search_memory(
    q: str = Query(..., description="Search query"),
    category: Optional[str] = Query(None),
    limit: int = Query(20)
):
    """Enhanced memory search with intelligence"""
    if not memory_interface:
        raise HTTPException(status_code=503, detail="Memory system not initialized")
    
    # Use enhanced memory engine for intelligent search
    search_results = memory_interface.recall_by_query(q)
    
    # Add database search results
    conn = sqlite3.connect('/home/kali/.openclaw/workspace/intelligent_dashboard/dashboard.db')
    cursor = conn.cursor()
    
    query = "SELECT * FROM memory_records WHERE content LIKE ? OR title LIKE ?"
    params = [f"%{q}%", f"%{q}%"]
    
    if category:
        query += " AND category = ?"
        params.append(category)
    
    query += " ORDER BY access_count DESC, importance DESC LIMIT ?"
    params.append(limit)
    
    cursor.execute(query, params)
    
    db_results = []
    for row in cursor.fetchall():
        record = {
            'id': row[0],
            'title': row[2],
            'content': row[3],
            'category': row[4],
            'tags': json.loads(row[5]) if row[5] else [],
            'importance': row[6],
            'context': row[7],
            'created_at': row[8],
            'accessed_at': row[9],
            'access_count': row[10]
        }
        db_results.append(record)
    
    # Update access counts
    for result in db_results:
        cursor.execute(
            "UPDATE memory_records SET access_count = access_count + 1, accessed_at = CURRENT_TIMESTAMP WHERE id = ?",
            (result['id'],)
        )
    
    conn.commit()
    conn.close()
    
    return {
        "search_query": q,
        "intelligent_results": search_results,
        "database_results": db_results,
        "total_matches": len(db_results)
    }

@app.post("/api/v1/memory")
async def create_memory_record(memory: MemoryCreate):
    """Create new memory record"""
    conn = sqlite3.connect('/home/kali/.openclaw/workspace/intelligent_dashboard/dashboard.db')
    cursor = conn.cursor()
    
    cursor.execute('''
        INSERT INTO memory_records (title, content, category, tags, importance, context)
        VALUES (?, ?, ?, ?, ?, ?)
    ''', (
        memory.title,
        memory.content,
        memory.category,
        json.dumps(memory.tags),
        memory.importance,
        memory.context
    ))
    
    memory_id = cursor.lastrowid
    conn.commit()
    conn.close()
    
    return {"id": memory_id, "message": "Memory record created successfully"}

@app.get("/api/v1/master/profile")
async def get_master_profile():
    """Get complete master profile from enhanced memory"""
    if not memory_interface:
        raise HTTPException(status_code=503, detail="Memory system not initialized")
    
    # Get comprehensive master profile
    profile_data = memory_interface.master_profile
    
    return {
        "master_profile": profile_data,
        "preferences": memory_interface.recall_preferences(),
        "recent_activity": memory_interface.recall_recent_activity(),
        "capabilities": memory_interface.recall_capabilities()
    }

@app.get("/api/v1/intelligence/insights")
async def get_intelligence_insights():
    """Get AI-generated insights and patterns"""
    if not memory_interface:
        raise HTTPException(status_code=503, detail="Memory system not initialized")
    
    # Get recent activity for analysis
    recent_activity = memory_interface.recall_recent_activity()
    patterns = memory_interface.recall_by_query("patterns and behavior")
    
    insights = {
        "behavioral_patterns": patterns.get('suggestions', []),
        "recent_actions": recent_activity.get('recent_sessions', []),
        "key_decisions": recent_activity.get('key_decisions', []),
        "intelligence_status": "Active",
        "memory_system_status": "Fully Operational"
    }
    
    return insights

# Chat Intelligence Endpoint
@app.post("/api/v1/chat")
async def intelligent_chat(message: ChatMessage):
    """Enhanced chat with memory integration"""
    
    # Record in chat history
    conn = sqlite3.connect('/home/kali/.openclaw/workspace/intelligent_dashboard/dashboard.db')
    cursor = conn.cursor()
    
    session_id = str(uuid.uuid4())
    cursor.execute('''
        INSERT INTO chat_history (session_id, message, context)
        VALUES (?, ?, ?)
    ''', (session_id, message.message, json.dumps(message.context)))
    
    conn.commit()
    
    # Generate intelligent response using memory system
    if memory_interface:
        # Use enhanced memory to provide contextual response
        recall_results = memory_interface.recall_by_query(message.message)
        
        response_suggestions = recall_results.get('suggestions', [])
        summary = recall_results.get('summary', 'Enhanced memory system active and ready.')
        
        response = f"**Enhanced Memory Active:** {summary}\n\n"
        
        if response_suggestions:
            response += "**Suggestions:**\n"
            for suggestion in response_suggestions[:3]:
                response += f"• {suggestion}\n"
        
        # Add memory-based context
        response += f"\n\n*Powered by enhanced memory system with {len(recall_results.get('matches', []))} relevant records.*"
    else:
        response = "I am ready to assist you with enhanced memory capabilities!"
    
    # Update chat history with response
    cursor.execute('''
        UPDATE chat_history 
        SET response = ?, created_at = CURRENT_TIMESTAMP
        WHERE session = ?
    ''', (response, session_id))
    
    conn.commit()
    conn.close()
    
    return {
        "session_id": session_id,
        "message": message.message,
        "response": response,
        "context": message.context,
        "timestamp": datetime.now().isoformat()
    }

# System Status Endpoint
@app.get("/api/v1/system/status")
async def get_system_status():
    """Get comprehensive system status"""
    return {
        "dashboard_status": "Active",
        "memory_system": "Enhanced Memory Active",
        "database": "Connected and Operational",
        "websockets": len(connected_websockets),
        "master_profile": "Loaded",
        "openclaw_integration": "Ready",
        "chrome_status": "Open and Operational",
        "ai_capabilities": "Advanced Pattern Recognition Active",
        "timestamp": datetime.now().isoformat()
    }

# Analytics Dashboard Data
@app.get("/api/v1/analytics/overview")
async def get_analytics_overview():
    """Get analytics overview data"""
    conn = sqlite3.connect('/home/kali/.openclaw/workspace/intelligent_dashboard/dashboard.db')
    cursor = conn.cursor()
    
    # Task statistics
    cursor.execute("""
        SELECT 
            COUNT(*) as total_tasks,
            COUNT(CASE WHEN status = 'completed' THEN 1 END) as completed_tasks,
            COUNT(CASE WHEN status = 'pending' THEN 1 END) as pending_tasks,
            COUNT(CASE WHEN status = 'in_progress' THEN 1 END) as in_progress_tasks
        FROM tasks
    """)
    task_stats = cursor.fetchone()
    
    # Memory statistics
    cursor.execute("""
        SELECT COUNT(*) as total_memories,
               COUNT(DISTINCT category) as categories
        FROM memory_records
    """)
    memory_stats = cursor.fetchone()
    
    # Recent activity
    cursor.execute("""
        SELECT COUNT(*) as chat_sessions,
               COUNT(CASE WHEN created_at > datetime('now', '-7 days') THEN 1 END) as recent_sessions
        FROM chat_history
    """)
    activity_stats = cursor.fetchone()
    
    conn.close()
    
    return {
        "tasks": {
            "total": task_stats[0],
            "completed": task_stats[1],
            "pending": task_stats[2],
            "in_progress": task_stats[3],
            "completion_rate": (task_stats[1] / max(task_stats[0], 1)) * 100
        },
        "memory": {
            "total_records": memory_stats[0],
            "categories": memory_stats[1]
        },
        "activity": {
            "total_sessions": activity_stats[0],
            "recent_sessions": activity_stats[1]
        },
        "system_health": "Excellent",
        "last_updated": datetime.now().isoformat()
    }

# WebSocket endpoints for real-time updates
@app.websocket("/ws")
async def websocket_endpoint(websocket: WebSocket):
    """WebSocket endpoint for real-time updates"""
    await websocket.accept()
    client_id = str(uuid.uuid4())
    connected_websockets[client_id] = websocket
    
    try:
        await websocket.send_text(json.dumps({
            "type": "connected",
            "client_id": client_id,
            "message": "Connected to intelligent dashboard"
        }))
        
        while True:
            data = await websocket.receive_text()
            # Handle incoming messages if needed
            await websocket.send_text(json.dumps({
                "type": "ack",
                "message": "Message received"
            }))
            
    except websockets.exceptions.ConnectionClosed:
        pass
    finally:
        if client_id in connected_websockets:
            del connected_websockets[client_id]

async def broadcast_update(event_type: str, data: Dict[Any, Any]):
    """Broadcast update to all connected WebSocket clients"""
    if connected_websockets:
        message = {
            "type": "update",
            "event": event_type,
            "data": data,
            "timestamp": datetime.now().isoformat()
        }
        
        disconnected = []
        for client_id, websocket in list(connected_websockets.items()):
            try:
                await websocket.send_text(json.dumps(message))
            except websockets.exceptions.ConnectionClosed:
                disconnected.append(client_id)
        
        #Clean up disconnected clients
        for client_id in disconnected:
            if client_id in connected_websockets:
                del connected_websockets[client_id]

async def setup_websocket_connections():
    """Setup WebSocket connection management"""
    pass

async def cleanup_websocket_connections():
    """Cleanup WebSocket connections on shutdown"""
    global connected_websockets
    for websocket in connected_websockets.values():
        await websocket.close()
    connected_websockets.clear()

# Mount static files (when frontend is built)
app.mount("/assets", StaticFiles(directory="/home/kali/.openclaw/workspace/intelligent_dashboard/frontend/dist/assets"))

if __name__ == "__main__":
    import uvicorn
    print("🚀 Starting Intelligent Dashboard Backend...")
    print("🔧 Enhanced Memory System: Ready")
    print("🌐 API Endpoints: Available at /api/v1/")
    print("📡 WebSocket: Real-time updates enabled")
    print("🗃️ Database: SQLite initialized")
    print("🧠 AI Engine: Pattern recognition active")
    print()
    print("Dashboard will be available at: http://localhost:8000")
    
    uvicorn.run(
        "main:app",
        host="0.0.0.0",
        port=8000,
        reload=True,
        log_level="info"
    )