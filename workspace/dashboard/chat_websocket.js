// WebSocket Chat Client for OpenClaw Gateway
class OpenClawChat {
    constructor(sessionId) {
        this.sessionId = sessionId;
        this.ws = null;
        this.reconnectAttempts = 0;
        this.maxReconnectAttempts = 5;
        this.messageQueue = [];
        this.isConnected = false;
        this.currentStreamingMessage = null;
    }
    
    connect() {
        const wsUrl = `ws://localhost:18789/ws`;
        console.log('Connecting to OpenClaw Gateway:', wsUrl);
        
        this.ws = new WebSocket(wsUrl);
        
        this.ws.onopen = () => {
            console.log('WebSocket connected');
            this.isConnected = true;
            this.reconnectAttempts = 0;
            this.updateConnectionStatus('connected');
            
            // Send session init
            this.send({
                type: 'session',
                session: this.sessionId,
                agent: 'main'
            });
            
            // Process queued messages
            while (this.messageQueue.length > 0) {
                const msg = this.messageQueue.shift();
                this.send(msg);
            }
        };
        
        this.ws.onmessage = (event) => {
            try {
                const data = JSON.parse(event.data);
                this.handleMessage(data);
            } catch (e) {
                console.error('Failed to parse message:', e);
            }
        };
        
        this.ws.onerror = (error) => {
            console.error('WebSocket error:', error);
            this.updateConnectionStatus('error');
        };
        
        this.ws.onclose = () => {
            console.log('WebSocket closed');
            this.isConnected = false;
            this.updateConnectionStatus('disconnected');
            
            // Attempt reconnect
            if (this.reconnectAttempts < this.maxReconnectAttempts) {
                this.reconnectAttempts++;
                console.log(`Reconnecting... attempt ${this.reconnectAttempts}`);
                setTimeout(() => this.connect(), 2000 * this.reconnectAttempts);
            }
        };
    }
    
    send(data) {
        if (this.isConnected && this.ws.readyState === WebSocket.OPEN) {
            this.ws.send(JSON.stringify(data));
        } else {
            console.log('Queueing message (not connected)');
            this.messageQueue.push(data);
        }
    }
    
    sendMessage(text) {
        const messageId = 'user-' + Date.now();
        
        // Display user message immediately
        this.displayUserMessage(messageId, text);
        
        // Send to Gateway
        this.send({
            type: 'message',
            message: text,
            session: this.sessionId,
            thinking: 'medium'
        });
        
        // Start streaming response
        this.startStreamingResponse();
    }
    
    handleMessage(data) {
        console.log('Received:', data);
        
        switch (data.type) {
            case 'thinking':
                this.handleThinking(data);
                break;
                
            case 'token':
            case 'chunk':
                this.handleStreamChunk(data);
                break;
                
            case 'response':
            case 'complete':
                this.handleComplete(data);
                break;
                
            case 'error':
                this.handleError(data);
                break;
                
            case 'session':
                console.log('Session initialized:', data);
                break;
        }
    }
    
    startStreamingResponse() {
        const messageId = 'kali-' + Date.now();
        this.currentStreamingMessage = {
            id: messageId,
            text: '',
            thinking: []
        };
        
        // Create streaming message container
        this.createStreamingMessage(messageId);
        
        // Show thinking indicator
        showThinkingIndicator();
    }
    
    handleThinking(data) {
        if (this.currentStreamingMessage && data.text) {
            this.currentStreamingMessage.thinking.push(data.text);
            this.updateThinkingPanel(data.text);
        }
    }
    
    handleStreamChunk(data) {
        if (this.currentStreamingMessage && data.text) {
            this.currentStreamingMessage.text += data.text;
            this.updateStreamingMessage(this.currentStreamingMessage.id, this.currentStreamingMessage.text);
        }
    }
    
    handleComplete(data) {
        hideThinkingIndicator();
        
        if (this.currentStreamingMessage) {
            // Finalize the message
            this.finalizeMessage(this.currentStreamingMessage.id, data.text || this.currentStreamingMessage.text);
            
            // Save to session
            this.saveMessage({
                id: this.currentStreamingMessage.id,
                sender: 'Kali',
                type: 'response',
                text: data.text || this.currentStreamingMessage.text,
                timestamp: new Date().toISOString(),
                status: 'delivered'
            });
            
            this.currentStreamingMessage = null;
        }
    }
    
    handleError(data) {
        console.error('Gateway error:', data);
        hideThinkingIndicator();
        alert('Error: ' + (data.message || 'Unknown error'));
    }
    
    displayUserMessage(id, text) {
        // Use existing displayMessages function
        displayMessages([{
            id: id,
            sender: 'Master',
            text: text,
            timestamp: new Date().toISOString(),
            status: 'sent'
        }]);
    }
    
    createStreamingMessage(id) {
        const container = document.getElementById('chatMessages');
        const messageGroup = document.createElement('div');
        messageGroup.className = 'message-group assistant';
        messageGroup.dataset.sender = 'assistant';
        
        const messageDiv = document.createElement('div');
        messageDiv.className = 'message streaming';
        messageDiv.id = id;
        
        messageDiv.innerHTML = `
            <div class="message-content">
                <span class="streaming-text"></span>
                <span class="streaming-cursor">▊</span>
            </div>
        `;
        
        messageGroup.appendChild(messageDiv);
        container.appendChild(messageGroup);
        container.scrollTop = container.scrollHeight;
    }
    
    updateStreamingMessage(id, text) {
        const messageDiv = document.getElementById(id);
        if (messageDiv) {
            const textSpan = messageDiv.querySelector('.streaming-text');
            if (textSpan) {
                textSpan.innerHTML = formatMessage(text);
            }
            
            // Auto-scroll
            const container = document.getElementById('chatMessages');
            container.scrollTop = container.scrollHeight;
        }
    }
    
    finalizeMessage(id, text) {
        const messageDiv = document.getElementById(id);
        if (messageDiv) {
            messageDiv.classList.remove('streaming');
            const cursor = messageDiv.querySelector('.streaming-cursor');
            if (cursor) cursor.remove();
            
            const time = new Date().toLocaleTimeString([], {hour: '2-digit', minute:'2-digit'});
            
            messageDiv.innerHTML = `
                <div class="message-content">
                    ${formatMessage(text)}
                </div>
                <div class="message-meta">
                    <span class="message-time">${time}</span>
                    <button class="replay-voice-btn" onclick="replayMessage('${id}')" title="Replay voice">🔊</button>
                </div>
            `;
        }
    }
    
    saveMessage(message) {
        // Save to backend
        fetch('chat.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({
                action: 'save_message',
                session_id: this.sessionId,
                message: message
            })
        }).catch(err => console.error('Failed to save message:', err));
    }
    
    updateConnectionStatus(status) {
        const statusEl = document.getElementById('connectionStatus');
        if (statusEl) {
            switch (status) {
                case 'connected':
                    statusEl.textContent = 'gateway connected | streaming';
                    statusEl.style.color = '#10b981';
                    break;
                case 'disconnected':
                    statusEl.textContent = 'gateway disconnected';
                    statusEl.style.color = '#ef4444';
                    break;
                case 'error':
                    statusEl.textContent = 'gateway error';
                    statusEl.style.color = '#f59e0b';
                    break;
            }
        }
    }
    
    updateThinkingPanel(text) {
        const panel = document.getElementById('thinkingPanelContent');
        if (panel) {
            const timestamp = new Date().toLocaleTimeString();
            panel.innerHTML += `<div style="border-bottom: 1px solid #e5e7eb; padding-bottom: 8px; margin-bottom: 8px;">
                <div style="font-size: 0.7rem; color: #6b7280; margin-bottom: 4px;">${timestamp}</div>
                <div style="font-size: 0.85rem;">${escapeHtml(text)}</div>
            </div>`;
            panel.scrollTop = panel.scrollHeight;
        }
    }
    
    disconnect() {
        if (this.ws) {
            this.ws.close();
        }
    }
}

// Global instance
let openClawChat = null;

// Initialize on page load
function initWebSocketChat(sessionId) {
    openClawChat = new OpenClawChat(sessionId);
    openClawChat.connect();
}

// Override sendMessage function
function sendMessageWebSocket() {
    const input = document.getElementById('messageInput');
    const message = input.value.trim();
    
    if (!message) return;
    
    if (openClawChat && openClawChat.isConnected) {
        openClawChat.sendMessage(message);
        input.value = '';
        input.style.height = 'auto';
    } else {
        alert('Not connected to Gateway. Please refresh the page.');
    }
}
