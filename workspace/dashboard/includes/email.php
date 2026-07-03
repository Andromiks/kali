<?php
/**
 * Kali Email Helper — Full-Featured
 * Reusable SMTP email with attachments, inline images, and rich HTML.
 *
 * Usage:
 *   require_once __DIR__ . '/email.php';
 *
 *   // Simple text
 *   sendEmail(null, 'Hello', 'Just checking in.');
 *
 *   // HTML
 *   sendEmail(null, 'Report', '<h1>Daily Report</h1>', ['html' => true]);
 *
 *   // Attachments
 *   sendEmail(null, 'Files', 'See attached.', ['attachments' => ['/path/to/file.pdf']]);
 *
 *   // Inline images (embedded in HTML body)
 *   sendEmail(null, 'Screenshot', '<p>Look:</p><img src="cid:shot1">', [
 *       'html' => true,
 *       'inline' => ['shot1' => '/path/to/screenshot.png']
 *   ]);
 *
 *   // Rich report with inline images AND attachments
 *   sendEmail(null, 'Full Report', buildReport([...]), [
 *       'html' => true,
 *       'inline' => ['chart1' => '/tmp/chart.png', 'logo' => '/tmp/logo.png'],
 *       'attachments' => ['/tmp/full_report.pdf', '/tmp/data.csv']
 *   ]);
 *
 *   // YouTube link in HTML body
 *   sendEmail(null, 'Video', '<p>Watch this:</p><a href="https://youtube.com/watch?v=xxx">Video</a>', ['html' => true]);
 */

// ============================================================
// CONFIG
// ============================================================

function getEmailSettings(): array {
    $settings_file = __DIR__ . '/../settings.json';
    if (!file_exists($settings_file)) return [];
    $settings = json_decode(file_get_contents($settings_file), true);
    return $settings['email'] ?? [];
}

// ============================================================
// MIME HELPERS
// ============================================================

function guessMimeType(string $path): string {
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $map = [
        'pdf'  => 'application/pdf',
        'doc'  => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls'  => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'csv'  => 'text/csv',
        'txt'  => 'text/plain',
        'json' => 'application/json',
        'xml'  => 'application/xml',
        'zip'  => 'application/zip',
        'tar'  => 'application/x-tar',
        'gz'   => 'application/gzip',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'svg'  => 'image/svg+xml',
        'ico'  => 'image/x-icon',
        'bmp'  => 'image/bmp',
        'mp4'  => 'video/mp4',
        'webm' => 'video/webm',
        'avi'  => 'video/x-msvideo',
        'mkv'  => 'video/x-matroska',
        'mov'  => 'video/quicktime',
        'mp3'  => 'audio/mpeg',
        'wav'  => 'audio/wav',
        'ogg'  => 'audio/ogg',
        'flac' => 'audio/flac',
        'html' => 'text/html',
        'md'   => 'text/markdown',
        'sh'   => 'text/x-shellscript',
        'py'   => 'text/x-python',
        'php'  => 'text/x-php',
        'log'  => 'text/plain',
    ];
    return $map[$ext] ?? 'application/octet-stream';
}

// ============================================================
// MESSAGE BUILDER
// ============================================================

/**
 * Build the full MIME message.
 *
 * Structure depends on what's included:
 *   text only          → simple text/plain
 *   html only          → simple text/html
 *   html + inline      → multipart/related (html + cid images)
 *   anything + attach  → multipart/mixed wrapping everything
 */
function buildEmailMessage(string $subject, string $body, string $from_name, string $from_email, array $opts = []): string {
    $is_html     = !empty($opts['html']);
    $attachments = $opts['attachments'] ?? [];
    $inline      = $opts['inline'] ?? [];  // ['cid' => '/path/to/image']
    $has_attach  = !empty($attachments);
    $has_inline  = !empty($inline);

    // Common headers
    $msg  = "Subject: {$subject}\r\n";
    $msg .= "From: {$from_name} <{$from_email}>\r\n";
    $msg .= "Reply-To: {$from_email}\r\n";
    $msg .= "MIME-Version: 1.0\r\n";
    $msg .= "Date: " . date('r') . "\r\n";
    $msg .= "X-Mailer: Kali Dashboard\r\n";

    // === CASE 1: Simple message, no attachments, no inline ===
    if (!$has_attach && !$has_inline) {
        $ct = $is_html ? 'text/html' : 'text/plain';
        $msg .= "Content-Type: {$ct}; charset=UTF-8\r\n";
        $msg .= "Content-Transfer-Encoding: 8bit\r\n";
        $msg .= "\r\n";
        $msg .= $body;
        return $msg;
    }

    $mixed_boundary   = 'KaliMixed_' . bin2hex(random_bytes(12));
    $related_boundary = 'KaliRelated_' . bin2hex(random_bytes(12));

    // === CASE 2: Inline images only (no file attachments) ===
    if ($has_inline && !$has_attach) {
        $msg .= "Content-Type: multipart/related; boundary=\"{$related_boundary}\"\r\n";
        $msg .= "\r\n";
        $msg .= _buildRelatedParts($body, $inline, $related_boundary, $is_html);
        return $msg;
    }

    // === CASE 3: Attachments (with or without inline) ===
    $msg .= "Content-Type: multipart/mixed; boundary=\"{$mixed_boundary}\"\r\n";
    $msg .= "\r\n";

    // Body part (possibly wrapped in multipart/related if inline images)
    if ($has_inline) {
        $msg .= "--{$mixed_boundary}\r\n";
        $msg .= "Content-Type: multipart/related; boundary=\"{$related_boundary}\"\r\n";
        $msg .= "\r\n";
        $msg .= _buildRelatedParts($body, $inline, $related_boundary, $is_html);
        $msg .= "\r\n";
    } else {
        $ct = $is_html ? 'text/html' : 'text/plain';
        $msg .= "--{$mixed_boundary}\r\n";
        $msg .= "Content-Type: {$ct}; charset=UTF-8\r\n";
        $msg .= "Content-Transfer-Encoding: 8bit\r\n";
        $msg .= "\r\n";
        $msg .= $body . "\r\n\r\n";
    }

    // File attachments
    foreach ($attachments as $filepath) {
        if (!file_exists($filepath) || !is_readable($filepath)) continue;
        $msg .= _buildAttachmentPart($filepath, $mixed_boundary);
    }

    $msg .= "--{$mixed_boundary}--\r\n";
    return $msg;
}

/**
 * Build multipart/related section: HTML body + inline images.
 */
function _buildRelatedParts(string $body, array $inline, string $boundary, bool $is_html): string {
    $ct = $is_html ? 'text/html' : 'text/plain';
    $out  = "--{$boundary}\r\n";
    $out .= "Content-Type: {$ct}; charset=UTF-8\r\n";
    $out .= "Content-Transfer-Encoding: 8bit\r\n";
    $out .= "\r\n";
    $out .= $body . "\r\n\r\n";

    foreach ($inline as $cid => $filepath) {
        if (!file_exists($filepath) || !is_readable($filepath)) continue;
        $filename = basename($filepath);
        $mime     = guessMimeType($filepath);
        $data     = chunk_split(base64_encode(file_get_contents($filepath)), 76, "\r\n");

        $out .= "--{$boundary}\r\n";
        $out .= "Content-Type: {$mime}; name=\"{$filename}\"\r\n";
        $out .= "Content-Transfer-Encoding: base64\r\n";
        $out .= "Content-ID: <{$cid}>\r\n";
        $out .= "Content-Disposition: inline; filename=\"{$filename}\"\r\n";
        $out .= "\r\n";
        $out .= $data;
    }

    $out .= "--{$boundary}--\r\n";
    return $out;
}

/**
 * Build a single attachment MIME part.
 */
function _buildAttachmentPart(string $filepath, string $boundary): string {
    $filename = basename($filepath);
    $mime     = guessMimeType($filepath);
    $data     = chunk_split(base64_encode(file_get_contents($filepath)), 76, "\r\n");

    $out  = "--{$boundary}\r\n";
    $out .= "Content-Type: {$mime}; name=\"{$filename}\"\r\n";
    $out .= "Content-Disposition: attachment; filename=\"{$filename}\"\r\n";
    $out .= "Content-Transfer-Encoding: base64\r\n";
    $out .= "\r\n";
    $out .= $data;
    return $out;
}

// ============================================================
// SEND EMAIL
// ============================================================

/**
 * Send email via SMTP.
 *
 * @param string|null $to        Recipient email (null = use default from settings)
 * @param string      $subject   Email subject
 * @param string      $body      Email body (text or HTML)
 * @param array       $opts      Options: 'html' => bool, 'attachments' => string[], 'inline' => ['cid' => 'path']
 * @return array                ['success' => bool, 'error' => string|null]
 */
function sendEmail(?string $to, string $subject, string $body, array $opts = []): array {
    $settings = getEmailSettings();
    if (empty($settings)) {
        return ['success' => false, 'error' => 'Email settings not configured'];
    }

    $to = $to ?? ($settings['to_email'] ?? $settings['from_email']);
    $from_name = $settings['from_name'] ?? 'Kali';
    $from_email = $settings['from_email'];
    $smtp_host = $settings['smtp_host'];
    $smtp_port = (int)($settings['smtp_port'] ?? 587);
    $smtp_user = $settings['smtp_user'] ?? $from_email;
    $smtp_pass = $settings['smtp_pass'] ?? '';
    $smtp_encryption = $settings['smtp_encryption'] ?? 'starttls';

    // Build the message
    $message = buildEmailMessage($subject, $body, $from_name, $from_email, $opts);

    // Send via SMTP
    $errno = $errstr = null;
    $timeout = 30;

    $crypto = $smtp_encryption === 'ssl' ? 'ssl://' : '';
    if ($smtp_encryption === 'starttls') {
        $crypto = '';
    }

    $socket = @fsockopen($crypto . $smtp_host, $smtp_port, $errno, $errstr, $timeout);
    if (!$socket) {
        return ['success' => false, 'error' => "Could not connect to SMTP: {$errstr} ({$errno})"];
    }

    stream_set_timeout($socket, $timeout);

    $log = [];

    // Helper to read full multi-line SMTP response (reads until line has space at pos 3)
    $getResponse = function() use ($socket, &$log) {
        $response = '';
        while ($line = fgets($socket, 515)) {
            $response .= $line;
            if (substr($line, 3, 1) === ' ' || substr($line, 3, 1) === false) break;
        }
        $log[] = 'S: ' . trim($response);
        return $response;
    };

    // Helper to send command and read full response
    $sendCmd = function($cmd) use ($socket, &$log, &$getResponse) {
        $log[] = 'C: ' . $cmd;
        fwrite($socket, $cmd . "\r\n");
        return $getResponse();
    };

    $getResponse(); // Welcome banner

    $sendCmd("EHLO " . gethostname());

    if ($smtp_encryption === 'starttls') {
        $r = $sendCmd("STARTTLS");
        if (strpos($r, '220') === false) {
            fclose($socket);
            return ['success' => false, 'error' => 'STARTTLS failed: ' . trim($r), 'log' => $log];
        }
        stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        $sendCmd("EHLO " . gethostname());
    }

    // Auth
    $sendCmd("AUTH LOGIN");
    $sendCmd(base64_encode($smtp_user));
    $r = $sendCmd(base64_encode($smtp_pass));
    if (strpos($r, '235') === false && strpos($r, '2.7.0') === false) {
        fclose($socket);
        return ['success' => false, 'error' => 'SMTP authentication failed: ' . trim($r), 'log' => $log];
    }

    // From/To
    $r = $sendCmd("MAIL FROM:<{$from_email}>");
    if (strpos($r, '250') === false) {
        fclose($socket);
        return ['success' => false, 'error' => 'MAIL FROM rejected: ' . trim($r), 'log' => $log];
    }

    $r = $sendCmd("RCPT TO:<{$to}>");
    if (strpos($r, '250') === false) {
        fclose($socket);
        return ['success' => false, 'error' => 'RCPT TO rejected: ' . trim($r), 'log' => $log];
    }

    // Data
    $sendCmd("DATA");

    // Send the message (must end with .\r\n on its own line)
    $msg = str_replace("\n.", "\n..", $message); // Dot-stuffing
    $log[] = 'C: [message data]';
    fwrite($socket, $msg . "\r\n.\r\n");
    $r = $getResponse();

    $sendCmd("QUIT");
    fclose($socket);

    if (strpos($r, '250') !== false) {
        // Log sent email to unified memory
        require_once __DIR__ . '/email_memory.php';
        logEmailToMemory('sent', $subject, $body, $from_email, $to);
        return ['success' => true, 'error' => null, 'log' => $log];
    }
    return ['success' => false, 'error' => 'SMTP DATA failed: ' . trim($r), 'log' => $log];
}

// ============================================================
// RICH HTML REPORT BUILDER
// ============================================================

/**
 * Build a styled HTML email body. Kali can use this to compose nice reports.
 *
 * @param array $sections Array of sections, each: ['title' => '...', 'content' => '...']
 *                        Content can be plain text (auto-wrapped in <p>) or raw HTML.
 * @param array $opts     'title' => report title, 'footer' => footer text,
 *                        'images' => ['cid' => 'caption'] to embed inline images
 * @return string          Full HTML document string
 */
function buildReport(array $sections, array $opts = []): string {
    $title  = $opts['title'] ?? 'Kali Report';
    $footer = $opts['footer'] ?? '— Kali 💜';

    $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head>';
    $html .= '<body style="margin:0;padding:0;background:#1a1a2e;color:#e0e0e0;font-family:Arial,Helvetica,sans-serif;">';
    $html .= '<div style="max-width:640px;margin:0 auto;padding:24px;">';

    // Header
    $html .= '<div style="text-align:center;padding:20px 0;border-bottom:1px solid #333;">';
    $html .= '<h1 style="margin:0;color:#00ff88;font-size:22px;">🪞 ' . htmlspecialchars($title) . '</h1>';
    $html .= '<p style="margin:6px 0 0;color:#888;font-size:12px;">' . date('l, F j, Y \a\t g:i A T') . '</p>';
    $html .= '</div>';

    // Sections
    foreach ($sections as $sec) {
        $html .= '<div style="margin:20px 0;padding:16px;background:#16213e;border-radius:8px;border:1px solid #333;">';
        if (!empty($sec['title'])) {
            $html .= '<h2 style="margin:0 0 10px;color:#00d4ff;font-size:16px;">' . htmlspecialchars($sec['title']) . '</h2>';
        }
        $content = $sec['content'] ?? '';
        // If content doesn't start with <, wrap in <p>
        if (!empty($content) && $content[0] !== '<') {
            $content = '<p style="margin:0;line-height:1.6;color:#ccc;">' . nl2br(htmlspecialchars($content)) . '</p>';
        }
        $html .= $content;
        $html .= '</div>';
    }

    // Inline images section
    if (!empty($opts['images'])) {
        $html .= '<div style="margin:20px 0;padding:16px;background:#16213e;border-radius:8px;border:1px solid #333;">';
        $html .= '<h2 style="margin:0 0 10px;color:#00d4ff;font-size:16px;">📸 Images</h2>';
        foreach ($opts['images'] as $cid => $caption) {
            $html .= '<div style="margin:10px 0;text-align:center;">';
            $html .= '<img src="cid:' . htmlspecialchars($cid) . '" style="max-width:100%;border-radius:6px;border:1px solid #444;" alt="' . htmlspecialchars($caption) . '">';
            if (!empty($caption)) {
                $html .= '<p style="margin:6px 0 0;color:#888;font-size:12px;">' . htmlspecialchars($caption) . '</p>';
            }
            $html .= '</div>';
        }
        $html .= '</div>';
    }

    // YouTube links section
    if (!empty($opts['youtube'])) {
        $html .= '<div style="margin:20px 0;padding:16px;background:#16213e;border-radius:8px;border:1px solid #333;">';
        $html .= '<h2 style="margin:0 0 10px;color:#ff4444;font-size:16px;">🎬 Videos</h2>';
        foreach ($opts['youtube'] as $url => $label) {
            $vid_id = '';
            if (preg_match('/(?:v=|youtu\.be\/)([a-zA-Z0-9_-]{11})/', $url, $m)) {
                $vid_id = $m[1];
            }
            $thumb = $vid_id ? "https://img.youtube.com/vi/{$vid_id}/hqdefault.jpg" : '';
            $html .= '<div style="margin:10px 0;">';
            if ($thumb) {
                $html .= '<a href="' . htmlspecialchars($url) . '" style="display:block;text-decoration:none;">';
                $html .= '<img src="' . $thumb . '" style="max-width:100%;border-radius:6px;border:1px solid #444;" alt="' . htmlspecialchars($label) . '">';
                $html .= '</a>';
            }
            $html .= '<p style="margin:6px 0 0;"><a href="' . htmlspecialchars($url) . '" style="color:#00d4ff;text-decoration:none;">▶ ' . htmlspecialchars($label) . '</a></p>';
            $html .= '</div>';
        }
        $html .= '</div>';
    }

    // Footer
    $html .= '<div style="text-align:center;padding:16px 0;border-top:1px solid #333;margin-top:20px;">';
    $html .= '<p style="margin:0;color:#666;font-size:12px;">' . htmlspecialchars($footer) . '</p>';
    $html .= '</div>';

    $html .= '</div></body></html>';
    return $html;
}
