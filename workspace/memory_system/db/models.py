"""
Data Models for Memory Database
==============================

Pydantic-style models for type safety and validation.
"""

from datetime import datetime
from typing import Optional, List, Dict, Any
from dataclasses import dataclass, field

@dataclass
class Session:
    """Represents a conversation session."""
    id: int
    session_key: str
    label: Optional[str] = None
    agent_id: Optional[str] = None
    channel: Optional[str] = None
    created_at: datetime = field(default_factory=datetime.now)
    updated_at: datetime = field(default_factory=datetime.now)
    message_count: int = 0
    metadata: Optional[Dict[str, Any]] = None
    
    @classmethod
    def from_row(cls, row: Dict) -> 'Session':
        """Create Session from database row."""
        return cls(
            id=row['id'],
            session_key=row['session_key'],
            label=row.get('label'),
            agent_id=row.get('agent_id'),
            channel=row.get('channel'),
            created_at=row.get('created_at'),
            updated_at=row.get('updated_at'),
            message_count=row.get('message_count', 0),
            metadata=row.get('metadata')
        )

@dataclass
class Message:
    """Represents a single message in a conversation."""
    id: int
    session_id: int
    role: str  # 'user', 'assistant', 'system', 'tool'
    content: str
    message_id: Optional[str] = None
    parent_id: Optional[int] = None
    timestamp: datetime = field(default_factory=datetime.now)
    model: Optional[str] = None
    thinking: Optional[str] = None
    tools_used: Optional[List[str]] = None
    execution_time_ms: Optional[int] = None
    tokens_used: Optional[int] = None
    has_attachments: bool = False
    metadata: Optional[Dict[str, Any]] = None
    
    # Joined fields (from queries)
    session_key: Optional[str] = None
    session_label: Optional[str] = None
    relevance_score: Optional[float] = None
    
    @classmethod
    def from_row(cls, row: Dict) -> 'Message':
        """Create Message from database row."""
        return cls(
            id=row['id'],
            session_id=row['session_id'],
            role=row['role'],
            content=row['content'],
            message_id=row.get('message_id'),
            parent_id=row.get('parent_id'),
            timestamp=row.get('timestamp'),
            model=row.get('model'),
            thinking=row.get('thinking'),
            tools_used=row.get('tools_used'),
            execution_time_ms=row.get('execution_time_ms'),
            tokens_used=row.get('tokens_used'),
            has_attachments=row.get('has_attachments', False),
            metadata=row.get('metadata'),
            session_key=row.get('session_key'),
            session_label=row.get('session_label'),
            relevance_score=row.get('relevance_score')
        )
    
    def is_from_user(self) -> bool:
        return self.role == 'user'
    
    def is_from_assistant(self) -> bool:
        return self.role == 'assistant'
    
    def is_system(self) -> bool:
        return self.role == 'system'
    
    def is_tool_call(self) -> bool:
        return self.role == 'tool'

@dataclass
class Topic:
    """Represents a topic extracted from conversations."""
    id: int
    name: str
    description: Optional[str] = None
    category: Optional[str] = None
    first_seen: datetime = field(default_factory=datetime.now)
    last_seen: datetime = field(default_factory=datetime.now)
    occurrence_count: int = 1
    importance_score: float = 0.0
    
    @classmethod
    def from_row(cls, row: Dict) -> 'Topic':
        return cls(
            id=row['id'],
            name=row['name'],
            description=row.get('description'),
            category=row.get('category'),
            first_seen=row.get('first_seen'),
            last_seen=row.get('last_seen'),
            occurrence_count=row.get('occurrence_count', 1),
            importance_score=row.get('importance_score', 0.0)
        )

@dataclass
class Decision:
    """Represents an important decision recorded from conversations."""
    id: int
    session_id: int
    title: str
    description: Optional[str] = None
    decision_type: str = 'other'  # 'technical', 'preference', 'policy', 'strategy', 'other'
    made_at: datetime = field(default_factory=datetime.now)
    status: str = 'active'  # 'active', 'superseded', 'reversed'
    message_id: Optional[int] = None
    superseded_by: Optional[int] = None
    context_summary: Optional[str] = None
    
    # Joined fields
    session_key: Optional[str] = None
    session_label: Optional[str] = None
    
    @classmethod
    def from_row(cls, row: Dict) -> 'Decision':
        return cls(
            id=row['id'],
            session_id=row['session_id'],
            title=row['title'],
            description=row.get('description'),
            decision_type=row.get('decision_type', 'other'),
            made_at=row.get('made_at'),
            status=row.get('status', 'active'),
            message_id=row.get('message_id'),
            superseded_by=row.get('superseded_by'),
            context_summary=row.get('context_summary'),
            session_key=row.get('session_key'),
            session_label=row.get('session_label')
        )
    
    def is_active(self) -> bool:
        return self.status == 'active'

@dataclass
class Tag:
    """Represents a tag for categorizing messages."""
    id: int
    name: str
    color: str = '#666666'
    created_at: datetime = field(default_factory=datetime.now)
    message_count: Optional[int] = None
    
    @classmethod
    def from_row(cls, row: Dict) -> 'Tag':
        return cls(
            id=row['id'],
            name=row['name'],
            color=row.get('color', '#666666'),
            created_at=row.get('created_at'),
            message_count=row.get('message_count')
        )

@dataclass
class SearchResult:
    """Represents a search result with relevance information."""
    message: Message
    relevance_score: float
    highlighted_content: Optional[str] = None
    
    @classmethod
    def from_row(cls, row: Dict) -> 'SearchResult':
        message = Message.from_row(row)
        return cls(
            message=message,
            relevance_score=row.get('relevance_score', 0.0),
            highlighted_content=row.get('highlighted_content')
        )

@dataclass
class MemoryStats:
    """Database statistics summary."""
    total_sessions: int = 0
    total_messages: int = 0
    total_topics: int = 0
    total_decisions: int = 0
    total_tags: int = 0
    first_session: Optional[datetime] = None
    last_activity: Optional[datetime] = None
    messages_by_role: Dict[str, int] = field(default_factory=dict)
    
    @classmethod
    def from_dict(cls, data: Dict) -> 'MemoryStats':
        return cls(
            total_sessions=data.get('total_sessions', 0),
            total_messages=data.get('total_messages', 0),
            total_topics=data.get('total_topics', 0),
            total_decisions=data.get('total_decisions', 0),
            total_tags=data.get('total_tags', 0),
            first_session=data.get('first_session'),
            last_activity=data.get('last_activity'),
            messages_by_role=data.get('messages_by_role', {})
        )
