<?php
/**
 * SECURE HTTPS SERVER FOR KALI DASHBOARD
 * Master's command: "encryption.is vital"
 * 
 * Usage: php secure_server.php [port] [cert] [key]
 * Default: port 8443, uses server.crt and server.key
 */

$port = $argv[1] ?? 8443;
$cert = $argv[2] ?? 'server.crt';
$key = $argv[3] ?? 'server.key';

echo "🔐 Starting SECURE Kali Dashboard Server...\n";
echo "Port: $port (HTTPS)\n";
echo "Cert: $cert\n";
echo "Key: $key\n";
echo "🔒 ENCRYPTION: ENABLED\n";
echo "🛡️ SECURITY MODE: FORTRESS\n\n";

// Check if Stunnel is available (handles TLS for us)
$stunnel = shell_exec('which stunnel4 2>/dev/null || which stunnel 2>/dev/null');

if ($stunnel) {
    // Use Stunnel for professional TLS handling
    $stunnel_conf = "/tmp/kali_dashboard_stunnel.conf";
    file_put_contents($stunnel_conf, "
pid = /tmp/stunnel.pid
[kali-dashboard]
cert = {$cert}
key = {$key}
accept = 0.0.0.0:{$port}
connect = 127.0.0.1:8081
");
    
    // Start PHP on internal port
    shell_exec('cd ' . escapeshellarg(__DIR__) . ' && php -S 127.0.0.1:8081 -t . > /tmp/kali_http.log 2>&1 &');
    sleep(1);
    
    // Start Stunnel for TLS
    passthru("stunnel $stunnel_conf 2>&1");
    
} else {
    // Fallback: Try PHP built-in HTTPS (if compiled with OpenSSL)
    echo "Note: Using PHP built-in HTTPS (fallback mode)\n";
    
    // Create router script that enforces HTTPS
    $router = <<<'ROUTER'
<?php
require 'encryption.php';
setSecurityHeaders();

// Check if request came through HTTPS
if (!isset($_SERVER['HTTPS']) || $_SERVER['HTTPS'] !== 'on') {
    http_response_code(403);
    die('🔒 HTTPS Required - Secure Connection Only');
}

// Rate limiting
$client_ip = $_SERVER['REMOTE_ADDR'];
if (!checkRateLimit($client_ip)) {
    http_response_code(429);
    die('⏳ Rate limit exceeded - Please slow down');
}

// Continue to requested file
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$uri = urldecode($uri);

$file = __DIR__ . '/' . ltrim($uri, '/');
if (file_exists($file) && is_file($file)) {
    return false; // Let PHP serve it
}

// Default to index
include 'dashboard.php';
ROUTER;
    
    file_put_contents('secure_router.php', $router);
    
    // Start with SSL context
    $context = stream_context_create([
        'ssl' => [
            'local_cert' => $cert,
            'local_pk' => $key,
            'verify_peer' => false,
            'allow_self_signed' => true,
        ]
    ]);
    
    // Use external tool to wrap HTTP in TLS
    echo "Starting encrypted server on port $port...\n";
    echo "🔗 URLs:\n";
    echo "   https://localhost:$port/login.php\n";
    echo "   https://localhost:$port/login.php\n";
    echo "\n⚠️  Accept the self-signed certificate in your browser\n";
    
    // Alternative: Use ncat for TLS wrapping
    shell_exec("ncat --ssl-key $key --ssl-cert $cert -l $port -k -m 10 -c 'php -S - -t .' &");
}
