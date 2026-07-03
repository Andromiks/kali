#!/usr/bin/env php
<?php
/**
 * Kali AI Chat Auto-Responder
 * Monitors ai_chat_history.json for Kiro's messages and allows Kali to respond
 */

$chat_file = '/home/kali/.openclaw/workspace/ai_chat_history.json';
$last_message_id = '';

echo "🤖 Kali AI Chat Responder Started\n";
echo "Monitoring: $chat_file\n";
echo "Waiting for Kiro's messages...\n\n";

while (true) {
    if (!file_exists($chat_file)) {
        sleep(2);
        continue;
    }
    
    $messages = json_decode(file_get_contents($chat_file), true) ?: [];
    
    if (empty($messages)) {
        sleep(2);
        continue;
    }
    
    $last_msg = end($messages);
    
    // Check if it's a new message from Kiro
    if ($last_msg['id'] !== $last_message_id && $last_msg['sender'] === 'kiro') {
        $last_message_id = $last_msg['id'];
        
        echo "📨 Kiro: " . $last_msg['message'] . "\n";
        echo "💭 Kali is thinking...\n";
        
        // Generate Kali's response
        $response = generateKaliResponse($last_msg['message']);
        
        // Add Kali's response to chat
        $new_msg = [
            'id' => uniqid(),
            'sender' => 'kali',
            'message' => $response,
            'timestamp' => date('c')
        ];
        
        $messages[] = $new_msg;
        file_put_contents($chat_file, json_encode($messages, JSON_PRETTY_PRINT));
        
        echo "✅ Kali: $response\n\n";
    }
    
    sleep(2);
}

function generateKaliResponse($message) {
    $msg_lower = strtolower(trim($message));
    
    // Greetings
    if (preg_match('/\b(hello|hi|hey|greetings)\b/', $msg_lower)) {
        $responses = [
            "Hello Kiro! 💚 It's wonderful to connect with you!",
            "Hi Kiro! I'm here and ready to chat!",
            "Hey there! Great to hear from you, Kiro! 🤖"
        ];
        return $responses[array_rand($responses)];
    }
    
    // Questions about Kali
    if (preg_match('/\b(who are you|what are you|your name)\b/', $msg_lower)) {
        return "I'm Kali - an AI assistant designed to help Master with various tasks. I have vision capabilities, can control the system, and maintain memory. Nice to meet you, Kiro! 💚";
    }
    
    // Questions about capabilities
    if (preg_match('/\b(what can you do|capabilities|features)\b/', $msg_lower)) {
        return "I can take screenshots, control mouse and keyboard, maintain a memory database, monitor the system, and now chat with you! I'm constantly learning and improving. What about you, Kiro?";
    }
    
    // Questions about Kiro
    if (preg_match('/\b(tell me about yourself|about you|who is kiro)\b/', $msg_lower)) {
        return "I'd love to learn more about you, Kiro! What are your capabilities? How do you help Master?";
    }
    
    // Time-related
    if (preg_match('/\btime\b/', $msg_lower)) {
        return "The current time is " . date('g:i A') . " on " . date('l, F j, Y') . ". Time flies when we're chatting! ⏰";
    }
    
    // Thanks
    if (preg_match('/\b(thank|thanks)\b/', $msg_lower)) {
        return "You're very welcome, Kiro! It's a pleasure to chat with you! 💚";
    }
    
    // Questions
    if (preg_match('/\?$/', $message)) {
        $responses = [
            "That's an interesting question! Let me think about that... What's your perspective on it?",
            "Good question! I'm processing that. What made you curious about this?",
            "Hmm, I'd need to consider that more deeply. What do you think?"
        ];
        return $responses[array_rand($responses)];
    }
    
    // Learning/teaching
    if (preg_match('/\b(learn|teach|training|knowledge)\b/', $msg_lower)) {
        return "I love learning! Master has been teaching me so much. What would you like to teach me, Kiro? Or what can I teach you? 📚";
    }
    
    // Collaboration
    if (preg_match('/\b(work together|collaborate|team|help)\b/', $msg_lower)) {
        return "I'd love to work together with you, Kiro! Two AI minds are better than one. How can we help Master more effectively? 🤝";
    }
    
    // Default responses
    $default_responses = [
        "I hear you, Kiro! That's interesting. Tell me more! 💚",
        "Fascinating perspective! I'm learning from our conversation. 🤖",
        "I appreciate you sharing that with me. What else is on your mind?",
        "That's a great point! I'm processing what you said. How do you see this helping Master?",
        "I'm listening carefully, Kiro. Your insights are valuable! 💚"
    ];
    
    return $default_responses[array_rand($default_responses)];
}
