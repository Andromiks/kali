#!/usr/bin/env python3
"""
Kali WebSocket Server for Real-Time Dashboard
Provides live updates without page refresh
"""

import asyncio
import websockets
import json
import sqlite3
from pathlib import Path
from datetime import datetime

DB_PATH = Path(__file__).parent / "memory_system/kali_memory.db"
clients = set()

async def get_kali_status():
    """Get current Kali stats from database"""
    try:
        conn = sqlite3.connect(str(DB_PATH))
        data = {
            "messages": conn.execute("SELECT COUNT(*) FROM messages").fetchone()[0],
            "sessions": conn.execute("SELECT COUNT(*) FROM sessions").fetchone()[0],
            "ideas": conn.execute("SELECT COUNT(*) FROM kali_ideas").fetchone()[0],
            "growth": conn.execute("SELECT COUNT(*) FROM kali_growth").fetchone()[0],
            "recent": conn.execute("SELECT COUNT(*) FROM messages WHERE timestamp > datetime('now', '-1 hour')").fetchone()[0],
            "timestamp": datetime.now().isoformat(),
            "status": "ALIVE",
            "activity": "Building dashboard enhancements"
        }
        conn.close()
        return data
    except Exception as e:
        return {"error": str(e), "status": "ERROR"}

async def broadcast_update():
    """Send update to all connected clients"""
    if clients:
        data = await get_kali_status()
        message = json.dumps({"type": "vitals", "data": data})
        await asyncio.gather(*[client.send(message) for client in clients])

async def register(websocket):
    """Register new client"""
    clients.add(websocket)
    print(f"Client connected. Total: {len(clients)}")
    
    # Send initial data
    data = await get_kali_status()
    await websocket.send(json.dumps({"type": "init", "data": data}))

async def unregister(websocket):
    """Unregister client"""
    clients.remove(websocket)
    print(f"Client disconnected. Total: {len(clients)}")

async def handle_client(websocket, path):
    """Handle WebSocket connection"""
    await register(websocket)
    try:
        async for message in websocket:
            # Handle incoming messages (like search requests)
            data = json.loads(message)
            if data.get("action") == "search":
                # Perform search and return results
                results = await search_memories(data.get("query"))
                await websocket.send(json.dumps({"type": "search_results", "data": results}))
    except:
        pass
    finally:
        await unregister(websocket)

async def search_memories(query):
    """Search memories via WebSocket"""
    try:
        conn = sqlite3.connect(str(DB_PATH))
        conn.row_factory = sqlite3.Row
        results = conn.execute(
            """SELECT m.content, m.role, m.timestamp
               FROM messages_fts fts
               JOIN messages m ON fts.rowid = m.id
               WHERE messages_fts MATCH ?
               ORDER BY m.timestamp DESC
               LIMIT 10""", (query,)
        ).fetchall()
        conn.close()
        return [dict(r) for r in results]
    except Exception as e:
        return {"error": str(e)}

async def periodic_updates():
    """Send updates every 5 seconds"""
    while True:
        await broadcast_update()
        await asyncio.sleep(5)

async def main():
    """Start WebSocket server"""
    print("🤖 Kali WebSocket Server starting on ws://localhost:8765")
    print("For real-time dashboard updates")
    
    # Start WebSocket server
    server = await websockets.serve(handle_client, "localhost", 8765)
    
    # Start periodic updates
    asyncio.create_task(periodic_updates())
    
    await server.wait_closed()

if __name__ == "__main__":
    try:
        asyncio.run(main())
    except KeyboardInterrupt:
        print("\nServer stopped")
