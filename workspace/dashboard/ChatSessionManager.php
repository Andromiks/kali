<?php
// Chat Session Management System
date_default_timezone_set('America/Toronto');

class ChatSessionManager {
    private $sessions_dir;
    private $current_session;
    
    public function __construct() {
        $this->sessions_dir = '/home/kali/.openclaw/workspace/dashboard/chat_sessions/';
        if (!is_dir($this->sessions_dir)) {
            mkdir($this->sessions_dir, 0755, true);
        }
    }
    
    public function createSession($title = null) {
        $session_id = 'c2_' . uniqid();
        $timestamp = date('Y-m-d H:i:s');
        $title = $title ?: "Session " . date('M j, g:iA');
        
        $session_data = [
            'id' => $session_id,
            'title' => $title,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
            'message_count' => 0,
            'messages' => []
        ];
        
        $this->saveSession($session_id, $session_data);
        return $session_id;
    }
    
    public function getSession($session_id) {
        $file_path = $this->sessions_dir . $session_id . '.json';
        if (file_exists($file_path)) {
            return json_decode(file_get_contents($file_path), true);
        }
        return null;
    }
    
    public function saveSession($session_id, $data) {
        $data['updated_at'] = date('Y-m-d H:i:s');
        $file_path = $this->sessions_dir . $session_id . '.json';
        file_put_contents($file_path, json_encode($data, JSON_PRETTY_PRINT));
    }
    
    public function addMessage($session_id, $message) {
        $session = $this->getSession($session_id);
        if ($session) {
            $session['messages'][] = $message;
            $session['message_count'] = count($session['messages']);
            $this->saveSession($session_id, $session);
            return true;
        }
        return false;
    }
    
    public function getAllSessions() {
        $sessions = [];
        $files = glob($this->sessions_dir . 'c2_*.json');
        
        foreach ($files as $file) {
            $session_data = json_decode(file_get_contents($file), true);
            if ($session_data) {
                // Only include metadata, not full messages
                $sessions[] = [
                    'id' => $session_data['id'],
                    'title' => $session_data['title'],
                    'created_at' => $session_data['created_at'],
                    'updated_at' => $session_data['updated_at'],
                    'message_count' => $session_data['message_count'],
                    'project_id' => $session_data['project_id'] ?? null,
                ];
            }
        }
        
        // Sort by updated_at descending
        usort($sessions, function($a, $b) {
            return strtotime($b['updated_at']) - strtotime($a['updated_at']);
        });
        
        return $sessions;
    }
    
    public function deleteSession($session_id) {
        $file_path = $this->sessions_dir . $session_id . '.json';
        if (file_exists($file_path)) {
            unlink($file_path);
            return true;
        }
        return false;
    }
    
    public function renameSession($session_id, $new_title) {
        $session = $this->getSession($session_id);
        if ($session) {
            $session['title'] = $new_title;
            $this->saveSession($session_id, $session);
            return true;
        }
        return false;
    }
    
    public function getSessionMessages($session_id, $since = null) {
        $session = $this->getSession($session_id);
        if (!$session) return [];
        
        $messages = $session['messages'];
        
        if ($since) {
            $since_ts = strtotime($since);
            $messages = array_filter($messages, function($msg) use ($since_ts) {
                return strtotime($msg['timestamp']) > $since_ts;
            });
        }
        
        return array_values($messages);
    }
    
    public function updateMessage($session_id, $message_id, $updated_message) {
        $session = $this->getSession($session_id);
        if (!$session) return false;
        
        foreach ($session['messages'] as $index => $message) {
            if ($message['id'] === $message_id) {
                $session['messages'][$index] = $updated_message;
                $this->saveSession($session_id, $session);
                return true;
            }
        }
        
        return false;
    }
}
?>
