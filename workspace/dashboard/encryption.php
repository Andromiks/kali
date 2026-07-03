<?php
/**
 * KALI ENCRYPTION MODULE
 * AES-256 encryption for sensitive data
 * Master's requirement: "encryption.is vital"
 */

class KaliEncryption {
    private $key;
    private $salt;
    
    public function __construct() {
        // Derive key from secure passphrase
        // In production, this should use a password manager or secure key storage
        $passphrase = "KaliMaster2026SecureForever";
        $this->salt = "KaliMasterSalt";
        
        // Derive key using PBKDF2 (similar to Python implementation)
        $this->key = hash_pbkdf2('sha256', $passphrase, $this->salt, 100000, 32, true);
    }
    
    /**
     * Encrypt data using AES-256-CBC
     */
    public function encrypt($data) {
        $iv = random_bytes(16);
        $encrypted = openssl_encrypt($data, 'AES-256-CBC', $this->key, OPENSSL_RAW_DATA, $iv);
        return base64_encode($iv . $encrypted);
    }
    
    /**
     * Decrypt data
     */
    public function decrypt($encrypted_data) {
        $data = base64_decode($encrypted_data);
        $iv = substr($data, 0, 16);
        $encrypted = substr($data, 16);
        return openssl_decrypt($encrypted, 'AES-256-CBC', $this->key, OPENSSL_RAW_DATA, $iv);
    }
    
    /**
     * Securely hash sensitive data (one-way)
     */
    public function hash($data) {
        return hash_hmac('sha256', $data, $this->key);
    }
}

// Global encryption instance
$kali_crypto = new KaliEncryption();

/**
 * Encrypt chat message before storage
 */
function encryptMessage($message) {
    global $kali_crypto;
    $message['encrypted'] = true;
    $message['text_encrypted'] = $kali_crypto->encrypt($message['text']);
    // Store hash for integrity verification
    $message['integrity_hash'] = $kali_crypto->hash($message['text']);
    // Remove plaintext
    unset($message['text']);
    return $message;
}

/**
 * Decrypt chat message for display
 */
function decryptMessage($message) {
    global $kali_crypto;
    if (isset($message['encrypted']) && $message['encrypted']) {
        $decrypted = $kali_crypto->decrypt($message['text_encrypted']);
        // Verify integrity
        if ($kali_crypto->hash($decrypted) !== $message['integrity_hash']) {
            return ['error' => 'Message integrity check failed - possible tampering!'];
        }
        $message['text'] = $decrypted;
        unset($message['text_encrypted']);
    }
    return $message;
}

/**
 * Secure API token storage
 */
function secureTokenStorage($token) {
    global $kali_crypto;
    return [
        'encrypted_token' => $kali_crypto->encrypt($token),
        'timestamp' => time(),
        'expires' => time() + 3600 // 1 hour rotation
    ];
}

/**
 * Security headers for all responses
 */
function setSecurityHeaders() {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('X-XSS-Protection: 1; mode=block');
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    header('Content-Security-Policy: default-src \'self\'');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

/**
 * Rate limiting helper
 */
function checkRateLimit($identifier, $max_requests = 10, $window = 60) {
    $key = 'rate_limit_' . md5($identifier);
    $now = time();
    
    // Simple file-based rate limiting
    $rate_file = sys_get_temp_dir() . '/' . $key . '.json';
    $requests = [];
    
    if (file_exists($rate_file)) {
        $requests = json_decode(file_get_contents($rate_file), true) ?: [];
        // Remove old requests outside window
        $requests = array_filter($requests, function($time) use ($now, $window) {
            return ($now - $time) < $window;
        });
    }
    
    if (count($requests) >= $max_requests) {
        return false; // Rate limit exceeded
    }
    
    $requests[] = $now;
    file_put_contents($rate_file, json_encode($requests));
    
    return true;
}
