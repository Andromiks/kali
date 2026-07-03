<?php
session_start();
require_once 'config.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$page_title = '💬 Chat with Kali';

// Handle message sending
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    
    $message = $_POST['message'] ?? '';
    $message = trim($message);
    
    if (empty($message)) {
        echo json_encode(['success' => false, 'error' => 'Message cannot be empty']);
        exit;
    }
    
    $history_file = '/home/kali/.openclaw/workspace/dashboard_chat_history.json';
    $history = [];
    
    if (file_exists($history_file)) {
        $history = json_decode(file_get_contents($history_file), true) ?: [];
    }
    
    // Add user message
    $user_msg = [
        'id' => 'user-' . uniqid(),
        'sender' => 'Master',
        'text' => $message,
        'timestamp' => date('c'),
        'status' => 'sent'
    ];
    
    $history[] = $user_msg;
    $history = array_slice($history, -100);
    
    file_put_contents($history_file, json_encode($history, JSON_PRETTY_PRINT));
    
    // Send to OpenClaw
    $msg_escaped = escapeshellarg($message);
    $bridge_script = __DIR__ . '/openclaw_bridge_simple.sh';
    $cmd = "nohup {$bridge_script} {$msg_escaped} > /dev/null 2>&1 &";
    shell_exec($cmd);
    
    echo json_encode(['success' => true, 'id' => $user_msg['id']]);
    exit;
}

// Handle polling for new messages
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['poll'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache');
    
    $history_file = '/home/kali/.openclaw/workspace/dashboard_chat_history.json';
    $messages = [];
    
    if (file_exists($history_file)) {
        $messages = json_decode(file_get_contents($history_file), true) ?: [];
    }
    
    $since = $_GET['since'] ?? '';
    if ($since) {
        $messages = array_filter($messages, function($msg) use ($since) {
            return $msg['timestamp'] > $since;
        });
    }
    
    echo json_encode(['messages' => array_values($messages)]);
    exit;
}

require_once 'includes/header.php';
?>

<style>
* {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
}

body {
    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
    background: #f7f7f8;
    width: 100vw;
    overflow-x: hidden;
}

.container {
    width: 100vw;
    max-width: none;
    margin: 0;
    padding: 0;
    min-height: 100vh;
    display: flex;
    flex-direction: column;
}

.navbar {
    width: 100vw;
    margin: 0;
    padding: 12px 0;
    background: rgba(0,0,0,0.4);
}

.header {
    width: 100vw;
    margin: 0;
    padding: 20px 0;
    background: linear-gradient(135deg, #0a0a1a 0%, #1a1a2e 100%);
}

/* Claude-style chat layout */
.claude-chat-container {
    flex: 1;
    display: flex;
    flex-direction: column;
    max-width: 768px;
    margin: 0 auto;
    padding: 0 24px;
    background: white;
    min-height: calc(100vh - 200px);
}

.claude-messages {
    flex: 1;
    padding: 24px 0;
    overflow-y: auto;
}

/* Claude-style message bubbles */
.claude-message {
    margin-bottom: 24px;
    max-width: 100%;
}

.claude-message.user {
    display: flex;
    justify-content: flex-end;
}

.claude-message.assistant {
    display: flex;
    justify-content: flex-start;
}

/* Enhanced text formatting for chat messages */
.claude-message-content {
    max-width: 85%;
    padding: 16px 20px;
    border-radius: 18px;
    font-size: 15px;
    line-height: 1.6;
    word-wrap: break-word;
}

.claude-message-content strong {
    font-weight: 600;
    color: inherit;
}

.claude-message-content em {
    font-style: italic;
    opacity: 0.9;
}

.claude-message-content code {
    background: rgba(0,0,0,0.1);
    padding: 2px 6px;
    border-radius: 4px;
    font-family: 'SF Mono', Monaco, 'Cascadia Code', monospace;
    font-size: 13px;
}

.claude-message-content pre {
    background: rgba(0,0,0,0.05);
    padding: 12px;
    border-radius: 8px;
    overflow-x: auto;
    margin: 8px 0;
}

.claude-message-content pre code {
    background: none;
    padding: 0;
    font-size: 13px;
    line-height: 1.4;
}

.claude-message-content ul {
    margin: 8px 0;
    padding-left: 0;
    list-style: none;
}

.claude-message-content li {
    margin: 4px 0;
    padding-left: 16px;
    position: relative;
}

.claude-message-content li:before {
    content: "•";
    position: absolute;
    left: 0;
    color: #2563eb;
    font-weight: bold;
}

.claude-message-content .arrow {
    color: #2563eb;
    font-weight: bold;
    margin: 0 4px;
}

.claude-message-content .check {
    color: #10b981;
}

.claude-message-content .cross {
    color: #ef4444;
}

.claude-message-content .fire {
    color: #f59e0b;
}

.claude-message.user .claude-message-content {
    background: #2563eb;
    color: white;
    border-bottom-right-radius: 4px;
}

.claude-message.assistant .claude-message-content {
    background: #f1f5f9;
    color: #1e293b;
    border-bottom-left-radius: 4px;
}

/* Claude-style thinking display */
.claude-thinking {
    background: #fef3c7;
    border: 1px solid #f59e0b;
    border-radius: 12px;
    margin-bottom: 16px;
    overflow: hidden;
}

.claude-thinking-header {
    background: #fbbf24;
    color: #92400e;
    padding: 12px 16px;
    font-weight: 600;
    font-size: 14px;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: space-between;
    user-select: none;
}

/* Enhanced thinking content formatting */
.claude-thinking-content {
    padding: 16px;
    font-size: 14px;
    line-height: 1.6;
    color: #92400e;
    font-family: 'SF Mono', Monaco, 'Cascadia Code', monospace;
    max-height: 400px;
    overflow-y: auto;
}

.claude-thinking-content .thinking-step {
    background: rgba(0,0,0,0.1);
    padding: 8px 12px;
    border-radius: 6px;
    font-weight: 600;
    margin: 12px 0 8px 0;
    border-left: 3px solid currentColor;
}

.claude-thinking-content strong {
    font-weight: 700;
    color: inherit;
    display: inline;
}

.claude-thinking-content em {
    font-style: italic;
    color: inherit;
    opacity: 0.9;
}

.claude-thinking-content code {
    background: rgba(0,0,0,0.15);
    padding: 2px 4px;
    border-radius: 3px;
    font-size: 12px;
}

.claude-thinking-content .thinking-arrow {
    color: inherit;
    font-weight: bold;
    margin: 0 4px;
}

.claude-thinking-content .thinking-bullet {
    color: inherit;
    font-weight: bold;
    margin-right: 6px;
}

/* Enhanced thinking colors with better contrast */
.claude-thinking.color-1 .claude-thinking-content {
    color: #1e40af;
    background: #dbeafe;
}

.claude-thinking.color-2 .claude-thinking-content {
    color: #15803d;
    background: #dcfce7;
}

.claude-thinking.color-3 .claude-thinking-content {
    color: #be185d;
    background: #fce7f3;
}

.claude-thinking.color-4 .claude-thinking-content {
    color: #7c3aed;
    background: #f3e8ff;
}

.claude-thinking-content::-webkit-scrollbar {
    width: 6px;
}

.claude-thinking-content::-webkit-scrollbar-track {
    background: #fef3c7;
}

.claude-thinking-content::-webkit-scrollbar-thumb {
    background: #f59e0b;
    border-radius: 3px;
}

/* Alternating thinking colors */
.claude-thinking.color-1 {
    background: #dbeafe;
    border-color: #3b82f6;
}

.claude-thinking.color-1 .claude-thinking-header {
    background: #3b82f6;
    color: white;
}

.claude-thinking.color-1 .claude-thinking-content {
    color: #1e40af;
}

.claude-thinking.color-2 {
    background: #dcfce7;
    border-color: #22c55e;
}

.claude-thinking.color-2 .claude-thinking-header {
    background: #22c55e;
    color: white;
}

.claude-thinking.color-2 .claude-thinking-content {
    color: #15803d;
}

.claude-thinking.color-3 {
    background: #fce7f3;
    border-color: #ec4899;
}

.claude-thinking.color-3 .claude-thinking-header {
    background: #ec4899;
    color: white;
}

.claude-thinking.color-3 .claude-thinking-content {
    color: #be185d;
}

.claude-thinking.color-4 {
    background: #f3e8ff;
    border-color: #a855f7;
}

.claude-thinking.color-4 .claude-thinking-header {
    background: #a855f7;
    color: white;
}

.claude-thinking.color-4 .claude-thinking-content {
    color: #7c3aed;
}

/* Claude-style typing indicator */
.claude-typing {
    display: flex;
    align-items: center;
    padding: 16px 20px;
    background: #f1f5f9;
    border-radius: 18px;
    border-bottom-left-radius: 4px;
    max-width: 85%;
    margin-bottom: 24px;
    animation: fadeIn 0.3s ease;
}

.claude-typing-dots {
    display: flex;
    gap: 4px;
    margin-right: 12px;
}

.claude-typing-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #64748b;
    animation: claudeTyping 1.4s infinite ease-in-out;
}

.claude-typing-dot:nth-child(1) { animation-delay: 0s; }
.claude-typing-dot:nth-child(2) { animation-delay: 0.2s; }
.claude-typing-dot:nth-child(3) { animation-delay: 0.4s; }

.claude-typing-text {
    color: #64748b;
    font-size: 14px;
    font-style: italic;
}

@keyframes claudeTyping {
    0%, 60%, 100% {
        transform: scale(1);
        opacity: 0.5;
    }
    30% {
        transform: scale(1.2);
        opacity: 1;
    }
}

/* Claude-style input area */
.claude-input-container {
    padding: 24px;
    border-top: 1px solid #e2e8f0;
    background: white;
}

.claude-input-wrapper {
    position: relative;
    max-width: 768px;
    margin: 0 auto;
}

.claude-input {
    width: 100%;
    min-height: 44px;
    max-height: 200px;
    padding: 12px 50px 12px 16px;
    border: 2px solid #e2e8f0;
    border-radius: 22px;
    font-size: 15px;
    font-family: inherit;
    resize: none;
    outline: none;
    transition: border-color 0.2s ease;
}

.claude-input:focus {
    border-color: #2563eb;
}

.claude-thinking-indicator {
    position: absolute;
    left: 16px;
    top: 50%;
    transform: translateY(-50%);
    display: none;
    align-items: center;
    gap: 8px;
    font-size: 13px;
    color: #64748b;
    pointer-events: none;
}

.claude-thinking-indicator.active {
    display: flex;
}

.thinking-dots {
    display: flex;
    gap: 3px;
}

.thinking-dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: #64748b;
    animation: thinkingPulse 1.4s infinite ease-in-out;
}

.thinking-dot:nth-child(1) { animation-delay: 0s; }
.thinking-dot:nth-child(2) { animation-delay: 0.2s; }
.thinking-dot:nth-child(3) { animation-delay: 0.4s; }

@keyframes thinkingPulse {
    0%, 60%, 100% {
        transform: scale(1);
        opacity: 0.5;
    }
    30% {
        transform: scale(1.2);
        opacity: 1;
    }
}

.claude-send-button {
    position: absolute;
    right: 8px;
    top: 50%;
    transform: translateY(-50%);
    width: 32px;
    height: 32px;
    border: none;
    border-radius: 50%;
    background: #2563eb;
    color: white;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 16px;
    transition: background-color 0.2s ease;
}

.claude-send-button:hover {
    background: #1d4ed8;
}

.claude-send-button:disabled {
    background: #94a3b8;
    cursor: not-allowed;
}

/* Status bar */
.claude-status {
    position: fixed;
    bottom: 0;
    left: 0;
    right: 0;
    background: #1e293b;
    color: white;
    padding: 8px 24px;
    font-size: 12px;
    font-family: 'SF Mono', Monaco, monospace;
    display: flex;
    justify-content: space-between;
    align-items: center;
    z-index: 1000;
}

.claude-status-left {
    display: flex;
    align-items: center;
    gap: 16px;
}

.claude-status-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #10b981;
}

@keyframes fadeIn {
    from { opacity: 0; transform: translateY(10px); }
    to { opacity: 1; transform: translateY(0); }
}

/* Mobile responsive */
@media (max-width: 768px) {
    .claude-chat-container {
        padding: 0 16px;
    }
    
    .claude-message-content {
        max-width: 90%;
    }
    
    .claude-input-container {
        padding: 16px;
    }
    
    .claude-status {
        padding: 8px 16px;
        font-size: 11px;
    }
}
</style>

<div class="claude-chat-container">
    <div class="claude-messages" id="claudeMessages">
        <!-- Messages will be loaded here -->
    </div>
    
    <div class="claude-input-container">
        <div class="claude-input-wrapper">
            <textarea 
                id="claudeInput" 
                class="claude-input" 
                placeholder="Message Kali..."
                rows="1"
            ></textarea>
            <div id="claudeThinkingIndicator" class="claude-thinking-indicator">
                <div class="thinking-dots">
                    <div class="thinking-dot"></div>
                    <div class="thinking-dot"></div>
                    <div class="thinking-dot"></div>
                </div>
                <span>Kali is thinking...</span>
            </div>
            <button id="claudeSendButton" class="claude-send-button">
                <span>→</span>
            </button>
        </div>
    </div>
</div>

<div class="claude-status">
    <div class="claude-status-left">
        <div class="claude-status-dot"></div>
        <span id="claudeConnectionStatus">gateway connected | idle</span>
        <span>|</span>
        <span id="claudeTokenUsage">agent main | session main | ollama/kimi-k2.5:cloud | tokens 0/131k (0%)</span>
    </div>
    <div class="claude-status-right">
        <span>Kali Dashboard v2.2.0</span>
    </div>
</div>

<script>
// Polyfill for crypto.randomUUID to prevent Grammarly errors
if (!window.crypto || !window.crypto.randomUUID) {
    if (!window.crypto) window.crypto = {};
    window.crypto.randomUUID = function() {
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function(c) {
            const r = Math.random() * 16 | 0;
            const v = c == 'x' ? r : (r & 0x3 | 0x8);
            return v.toString(16);
        });
    };
}

let lastMessageTime = '';
let pollInterval;
let thinkingColorIndex = 1;

// Auto-resize textarea
document.getElementById('claudeInput').addEventListener('input', function() {
    this.style.height = 'auto';
    this.style.height = Math.min(this.scrollHeight, 200) + 'px';
});

// Send message on Enter (but allow Shift+Enter for new lines)
document.getElementById('claudeInput').addEventListener('keydown', function(e) {
    if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        sendClaudeMessage();
    }
});

// Send button click
document.getElementById('claudeSendButton').addEventListener('click', sendClaudeMessage);

function sendClaudeMessage() {
    const input = document.getElementById('claudeInput');
    const message = input.value.trim();
    
    if (!message) return;
    
    const sendButton = document.getElementById('claudeSendButton');
    const thinkingIndicator = document.getElementById('claudeThinkingIndicator');
    
    sendButton.disabled = true;
    sendButton.innerHTML = '<span>⏳</span>';
    
    // Show thinking indicator next to input
    thinkingIndicator.classList.add('active');
    input.placeholder = '';
    
    // Update status to show processing
    document.getElementById('claudeConnectionStatus').textContent = 'processing message...';
    
    const formData = new FormData();
    formData.append('message', message);
    
    fetch('chat_claude.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            input.value = '';
            input.style.height = 'auto';
            
            // Start enhanced polling for faster updates
            startEnhancedPolling();
        } else {
            alert('Error: ' + (data.error || 'Failed to send message'));
            hideClaudeThinkingIndicator();
        }
    })
    .catch(error => {
        console.error('Error:', error);
        alert('Network error occurred');
        hideClaudeThinkingIndicator();
    })
    .finally(() => {
        sendButton.disabled = false;
        sendButton.innerHTML = '<span>→</span>';
    });
}

function hideClaudeThinkingIndicator() {
    const thinkingIndicator = document.getElementById('claudeThinkingIndicator');
    const input = document.getElementById('claudeInput');
    
    thinkingIndicator.classList.remove('active');
    input.placeholder = 'Message Kali...';
    document.getElementById('claudeConnectionStatus').textContent = 'gateway connected | idle';
}

function startEnhancedPolling() {
    // Clear existing interval
    if (pollInterval) clearInterval(pollInterval);
    
    // Poll every 500ms for faster response during active conversation
    let pollCount = 0;
    const maxFastPolls = 60; // 30 seconds of fast polling
    
    const fastPoll = () => {
        loadClaudeMessages();
        pollCount++;
        
        if (pollCount >= maxFastPolls) {
            // Switch back to normal polling
            clearInterval(pollInterval);
            pollInterval = setInterval(loadClaudeMessages, 2000);
            document.getElementById('claudeConnectionStatus').textContent = 'gateway connected | idle';
        }
    };
    
    pollInterval = setInterval(fastPoll, 500);
}

function showClaudeTyping() {
    const container = document.getElementById('claudeMessages');
    
    // Remove existing typing indicator
    const existing = document.getElementById('claude-typing-indicator');
    if (existing) existing.remove();
    
    // Create Claude-style typing indicator
    const typingDiv = document.createElement('div');
    typingDiv.id = 'claude-typing-indicator';
    typingDiv.className = 'claude-typing';
    typingDiv.innerHTML = `
        <div class="claude-typing-dots">
            <div class="claude-typing-dot"></div>
            <div class="claude-typing-dot"></div>
            <div class="claude-typing-dot"></div>
        </div>
        <span class="claude-typing-text">Kali is thinking...</span>
    `;
    
    container.appendChild(typingDiv);
    container.scrollTop = container.scrollHeight;
    
    console.log('Typing indicator shown');
}

function hideClaudeTyping() {
    const indicator = document.getElementById('claude-typing-indicator');
    if (indicator) {
        console.log('Hiding typing indicator');
        indicator.remove();
    }
}

function loadClaudeMessages() {
    fetch('chat_claude.php?poll=1&since=' + encodeURIComponent(lastMessageTime))
        .then(response => response.json())
        .then(data => {
            displayClaudeMessages(data.messages || []);
            
            // Update status with latest info
            updateClaudeStatus(data.messages || []);
        })
        .catch(error => {
            console.error('Error loading messages:', error);
        });
}

function updateClaudeStatus(messages) {
    // Find latest message with token info
    const latestWithTokens = [...messages].reverse().find(msg => msg.tokens);
    if (latestWithTokens && latestWithTokens.tokens) {
        try {
            const tokenData = typeof latestWithTokens.tokens === 'string' 
                ? JSON.parse(latestWithTokens.tokens) 
                : latestWithTokens.tokens;
            
            const total = tokenData.total || 0;
            const limit = tokenData.limit || 131000;
            const model = tokenData.model || 'ollama/kimi-k2.5:cloud';
            const percentage = Math.round((total / limit) * 100);
            
            document.getElementById('claudeTokenUsage').textContent = 
                `agent main | session main | ${model} | tokens ${total.toLocaleString()}/${(limit/1000).toFixed(0)}k (${percentage}%)`;
        } catch (e) {
            console.error('Error parsing token data:', e);
        }
    } else {
        // Default status when no token data available
        document.getElementById('claudeTokenUsage').textContent = 
            'agent main | session main | ollama/kimi-k2.5:cloud | tokens estimating...';
    }
}

function displayClaudeMessages(messages) {
    const container = document.getElementById('claudeMessages');
    
    // Hide thinking indicator when new messages arrive
    if (messages.length > 0) {
        hideClaudeThinkingIndicator();
    }
    
    messages.forEach(message => {
        if (document.getElementById(message.id)) return; // Skip if already displayed
        
        console.log('Processing message:', message.id, 'type:', message.type);
        
        // Handle thinking messages ONLY if type is explicitly 'thinking'
        if (message.type === 'thinking') {
            const colorClass = `color-${thinkingColorIndex}`;
            thinkingColorIndex = (thinkingColorIndex % 4) + 1;
            
            const thinkingDiv = document.createElement('div');
            thinkingDiv.className = `claude-thinking ${colorClass}`;
            thinkingDiv.id = message.id;
            
            // Enhanced formatting for thinking text
            let formattedText = message.text;
            
            // Better structure for thinking process
            formattedText = formattedText
                // Step headers
                .replace(/\*\*(STEP \d+:.*?)\*\*/g, '\n\n<div class="thinking-step">$1</div>\n')
                .replace(/\*\*(Step \d+:.*?)\*\*/g, '\n\n<div class="thinking-step">$1</div>\n')
                // Sub-sections
                .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
                .replace(/\*([^*]+)\*/g, '<em>$1</em>')
                // Arrows and bullets
                .replace(/→/g, '<span class="thinking-arrow">→</span>')
                .replace(/^(\s*)- (.+)$/gm, '$1<span class="thinking-bullet">•</span> $2')
                // Code snippets
                .replace(/`([^`]+)`/g, '<code>$1</code>')
                // Line breaks
                .replace(/\n\n/g, '<br><br>')
                .replace(/\n/g, '<br>')
                .trim();
            
            thinkingDiv.innerHTML = `
                <div class="claude-thinking-header" onclick="toggleClaudeThinking('${message.id}')">
                    <span>🧠 Kali's Thinking Process</span>
                    <span class="collapse-icon">▼</span>
                </div>
                <div class="claude-thinking-content" id="content-${message.id}">
                    ${formattedText}
                </div>
            `;
            
            container.appendChild(thinkingDiv);
            lastMessageTime = message.timestamp;
            container.scrollTop = container.scrollHeight;
            console.log('Added thinking message:', message.id);
            return;
        }
        
        // Handle ALL other messages as regular chat messages (user or assistant)
        const messageDiv = document.createElement('div');
        messageDiv.className = `claude-message ${message.sender === 'Master' ? 'user' : 'assistant'}`;
        messageDiv.id = message.id;
        
        // Enhanced formatting for response text
        let formattedResponse = message.text;
        
        // Format headers and sections
        formattedResponse = formattedResponse
            // Main headers with emojis
            .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
            .replace(/\*([^*]+)\*/g, '<em>$1</em>')
            // Code blocks
            .replace(/```(\w+)?\n([\s\S]*?)```/g, '<pre><code class="language-$1">$2</code></pre>')
            .replace(/`([^`]+)`/g, '<code>$1</code>')
            // Lists
            .replace(/^- (.+)$/gm, '<li>$1</li>')
            .replace(/^(\d+)\. (.+)$/gm, '<li>$2</li>')
            // Arrows and bullets
            .replace(/→/g, '<span class="arrow">→</span>')
            .replace(/✅/g, '<span class="check">✅</span>')
            .replace(/❌/g, '<span class="cross">❌</span>')
            .replace(/🔥/g, '<span class="fire">🔥</span>')
            // Line breaks
            .replace(/\n\n/g, '<br><br>')
            .replace(/\n/g, '<br>');
        
        // Wrap lists in ul tags
        formattedResponse = formattedResponse.replace(/(<li>.*<\/li>)/gs, '<ul>$1</ul>');
        
        messageDiv.innerHTML = `
            <div class="claude-message-content">
                ${formattedResponse}
            </div>
        `;
        
        container.appendChild(messageDiv);
        lastMessageTime = message.timestamp;
        console.log('Added regular message:', message.id, 'sender:', message.sender);
    });
    
    container.scrollTop = container.scrollHeight;
    
    // Update token status after adding messages
    updateTokenStatus();
}

function toggleClaudeThinking(id) {
    const content = document.getElementById('content-' + id);
    const header = content.previousElementSibling;
    const icon = header.querySelector('.collapse-icon');
    
    if (content.style.display === 'none') {
        content.style.display = 'block';
        icon.textContent = '▼';
    } else {
        content.style.display = 'none';
        icon.textContent = '▶';
    }
}

function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

// Start polling for messages
function startPolling() {
    loadClaudeMessages();
    pollInterval = setInterval(loadClaudeMessages, 2000);
}

// Initialize
document.addEventListener('DOMContentLoaded', function() {
    console.log('Claude chat interface loaded');
    startPolling();
    
    // Set initial token status
    updateTokenStatus();
    
    // Debug: Check if messages exist
    setTimeout(() => {
        fetch('chat_claude.php?poll=1')
            .then(response => response.json())
            .then(data => {
                console.log('Initial messages loaded:', data.messages?.length || 0);
                if (data.messages && data.messages.length > 0) {
                    console.log('Sample message:', data.messages[0]);
                    const thinkingMessages = data.messages.filter(m => m.type === 'thinking');
                    console.log('Thinking messages found:', thinkingMessages.length);
                }
            });
    }, 1000);
});

function updateTokenStatus() {
    // Get current session token estimate
    const messages = document.querySelectorAll('.claude-message, .claude-thinking').length;
    const estimatedTokens = messages * 150; // Rough estimate
    const limit = 131000;
    const percentage = Math.round((estimatedTokens / limit) * 100);
    
    document.getElementById('claudeTokenUsage').textContent = 
        `agent main | session main | ollama/kimi-k2.5:cloud | tokens ${estimatedTokens.toLocaleString()}/${(limit/1000).toFixed(0)}k (${percentage}%)`;
}

// Cleanup on page unload
window.addEventListener('beforeunload', function() {
    if (pollInterval) {
        clearInterval(pollInterval);
    }
});
</script>

<?php require_once 'includes/footer.php'; ?>
