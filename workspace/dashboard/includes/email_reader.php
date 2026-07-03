<?php
/**
 * Kali Email Reader — IMAP via raw sockets
 * No php-imap extension needed. Uses stream_socket_client directly.
 *
 * Usage:
 *   require_once __DIR__ . '/email_reader.php';
 *
 *   // List folders
 *   $folders = imapListFolders();
 *
 *   // Read inbox (latest 10)
 *   $emails = imapFetchEmails('INBOX', 10);
 *
 *   // Read sent
 *   $emails = imapFetchEmails('Sent', 10);
 *
 *   // Read spam
 *   $emails = imapFetchEmails('Spam', 10);  // or 'Junk' depending on provider
 *
 *   // Search inbox
 *   $emails = imapSearchEmails('INBOX', 'FROM "someone@example.com"');
 *   $emails = imapSearchEmails('INBOX', 'SUBJECT "alert"');
 *   $emails = imapSearchEmails('INBOX', 'UNSEEN');  // unread only
 *
 *   // Get full email with body
 *   $email = imapFetchFull('INBOX', 5);  // message number 5
 */

// ============================================================
// IMAP CONNECTION
// ============================================================

/**
 * Get IMAP settings.
 * Reads from the Wave 9 services schema first (services.imap + secrets.json),
 * then falls back to the legacy email block for installs that haven't migrated.
 */
function getImapSettings(): array {
    $settings_file = __DIR__ . '/../settings.json';
    if (!file_exists($settings_file)) return [];
    $settings = json_decode(file_get_contents($settings_file), true) ?: [];

    // Try the Wave 9 services schema first (settings.services.imap + secrets.services.imap.password)
    $svcImap  = $settings['services']['imap'] ?? [];
    $svcSmtp  = $settings['services']['smtp'] ?? [];
    if (!empty($svcImap['host']) || !empty($svcImap['user'])) {
        $secrets_file = __DIR__ . '/../secrets.json';
        $secrets = file_exists($secrets_file) ? (json_decode(file_get_contents($secrets_file), true) ?: []) : [];
        return [
            'host' => $svcImap['host'] ?? '',
            'port' => (int)($svcImap['port'] ?? 993),
            'encryption' => $svcImap['encryption'] ?? 'ssl',
            'user' => $svcImap['user'] ?? '',
            'pass' => $secrets['services']['imap']['password'] ?? '',
        ];
    }

    // Legacy fallback (pre-Wave-9 installs)
    $email = $settings['email'] ?? [];
    return [
        'host' => $email['imap_host'] ?? $email['smtp_host'] ?? '',
        'port' => (int)($email['imap_port'] ?? 993),
        'encryption' => $email['imap_encryption'] ?? 'ssl',
        'user' => $email['smtp_user'] ?? '',
        'pass' => $email['smtp_pass'] ?? '',
    ];
}

/**
 * Open an IMAP connection. Returns socket resource or null.
 */
function imapConnect(): ?array {
    $cfg = getImapSettings();
    if (empty($cfg['host']) || empty($cfg['user']) || empty($cfg['pass'])) {
        return null;
    }

    $host = $cfg['host'];
    $port = $cfg['port'];
    $timeout = 15;
    $tag_counter = 1;

    // Connect
    if ($cfg['encryption'] === 'ssl') {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $socket = @stream_socket_client("ssl://{$host}:{$port}", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
    } else {
        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, $timeout);
    }

    if (!$socket) return null;
    stream_set_timeout($socket, $timeout);

    // Read greeting
    $greeting = _imapReadLine($socket);
    if (strpos($greeting, '* OK') === false) {
        fclose($socket);
        return null;
    }

    // STARTTLS if needed
    if ($cfg['encryption'] === 'starttls') {
        $resp = _imapCommand($socket, $tag_counter, "STARTTLS");
        if (strpos($resp, 'OK') === false) { fclose($socket); return null; }
        stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
    }

    // Login
    $user = str_replace('"', '\\"', $cfg['user']);
    $pass = str_replace('"', '\\"', $cfg['pass']);
    $resp = _imapCommand($socket, $tag_counter, "LOGIN \"{$user}\" \"{$pass}\"");
    if (strpos($resp, 'OK') === false) {
        fclose($socket);
        return null;
    }

    return ['socket' => $socket, 'tag' => $tag_counter];
}

function imapDisconnect(array &$conn): void {
    if (isset($conn['socket'])) {
        _imapCommand($conn['socket'], $conn['tag'], "LOGOUT");
        @fclose($conn['socket']);
    }
}

// ============================================================
// IMAP PROTOCOL HELPERS
// ============================================================

function _imapReadLine($socket): string {
    $line = '';
    while (!feof($socket)) {
        $chunk = fgets($socket, 4096);
        if ($chunk === false) break;
        $line .= $chunk;
        if (substr(trim($chunk), -1) !== '}') break; // not a literal continuation
    }
    return $line;
}

/**
 * Read full response until we see our tagged response line.
 */
/**
 * Read full response until we see our tagged response line.
 * Handles IMAP literals: {SIZE}\r\n followed by SIZE bytes of data.
 */
function _imapReadResponse($socket, string $tag): string {
    $response = '';
    while (!feof($socket)) {
        $line = fgets($socket, 8192);
        if ($line === false) break;
        $response .= $line;

        // Check for IMAP literal: line ends with {NUMBER}\r\n
        // We need to read exactly that many bytes of raw data
        if (preg_match('/\{(\d+)\}\r?\n$/', $line, $m)) {
            $bytes_to_read = (int)$m[1];
            $literal_data = '';
            while ($bytes_to_read > 0 && !feof($socket)) {
                $chunk = fread($socket, min($bytes_to_read, 65536));
                if ($chunk === false) break;
                $literal_data .= $chunk;
                $bytes_to_read -= strlen($chunk);
            }
            $response .= $literal_data;
            continue; // Keep reading for the closing tagged line
        }

        // Tagged response line starts with our tag
        if (strpos($line, $tag . ' ') === 0) break;
    }
    return $response;
}

function _imapCommand($socket, int &$tag_counter, string $command): string {
    $tag = 'A' . str_pad($tag_counter++, 4, '0', STR_PAD_LEFT);
    fwrite($socket, "{$tag} {$command}\r\n");
    return _imapReadResponse($socket, $tag);
}

// ============================================================
// PUBLIC API
// ============================================================

/**
 * List all mailbox folders.
 * @return array ['success' => bool, 'folders' => string[], 'error' => string|null]
 */
function imapListFolders(): array {
    $conn = imapConnect();
    if (!$conn) return ['success' => false, 'folders' => [], 'error' => 'IMAP connection failed'];

    $resp = _imapCommand($conn['socket'], $conn['tag'], 'LIST "" "*"');
    imapDisconnect($conn);

    $folders = [];
    foreach (explode("\n", $resp) as $line) {
        if (preg_match('/\* LIST \([^)]*\) "[^"]*" "?([^"\r\n]+)"?/', $line, $m)) {
            $folders[] = trim($m[1], '"');
        }
    }

    return ['success' => true, 'folders' => $folders];
}

/**
 * Fetch email headers from a folder.
 * @param string $folder  Folder name: INBOX, Sent, Spam, Junk, Drafts, Trash, etc.
 * @param int    $limit   How many to fetch (newest first)
 * @return array ['success' => bool, 'emails' => array[], 'total' => int, 'error' => string|null]
 */
function imapFetchEmails(string $folder = 'INBOX', int $limit = 10): array {
    $conn = imapConnect();
    if (!$conn) return ['success' => false, 'emails' => [], 'total' => 0, 'error' => 'IMAP connection failed'];

    $sock = $conn['socket'];
    $tag = &$conn['tag'];

    // Select folder
    $resp = _imapCommand($sock, $tag, "SELECT \"{$folder}\"");
    if (strpos($resp, 'OK') === false) {
        imapDisconnect($conn);
        return ['success' => false, 'emails' => [], 'total' => 0, 'error' => "Cannot open folder: {$folder}"];
    }

    // Get total count
    $total = 0;
    if (preg_match('/\* (\d+) EXISTS/', $resp, $m)) {
        $total = (int)$m[1];
    }

    if ($total === 0) {
        imapDisconnect($conn);
        return ['success' => true, 'emails' => [], 'total' => 0];
    }

    // Fetch newest N messages (highest sequence numbers)
    $start = max(1, $total - $limit + 1);
    $range = "{$start}:{$total}";

    $resp = _imapCommand($sock, $tag, "FETCH {$range} (FLAGS BODY.PEEK[HEADER.FIELDS (FROM TO SUBJECT DATE)])");
    imapDisconnect($conn);

    // Parse responses — extract sequence numbers from "* N FETCH" lines
    $emails = [];
    $blocks = preg_split('/\* (\d+) FETCH/', $resp, -1, PREG_SPLIT_DELIM_CAPTURE);

    // $blocks alternates: [preamble, seqnum1, data1, seqnum2, data2, ...]
    for ($i = 1; $i + 1 < count($blocks); $i += 2) {
        $seq_num = (int)$blocks[$i];
        $block = $blocks[$i + 1];
        if (empty(trim($block))) continue;

        $email = ['seq' => $seq_num, 'from' => '', 'to' => '', 'subject' => '', 'date' => '', 'flags' => ''];

        // Flags
        if (preg_match('/FLAGS \(([^)]*)\)/', $block, $m)) {
            $email['flags'] = $m[1];
            $email['unread'] = (strpos($m[1], '\\Seen') === false);
        }

        // Headers
        if (preg_match('/From:\s*(.+)/i', $block, $m)) $email['from'] = trim($m[1]);
        if (preg_match('/To:\s*(.+)/i', $block, $m)) $email['to'] = trim($m[1]);
        if (preg_match('/Subject:\s*(.+)/i', $block, $m)) $email['subject'] = trim($m[1]);
        if (preg_match('/Date:\s*(.+)/i', $block, $m)) $email['date'] = trim($m[1]);

        // Decode MIME encoded subjects
        $email['subject'] = _imapDecodeMime($email['subject']);
        $email['from'] = _imapDecodeMime($email['from']);

        if (!empty($email['from']) || !empty($email['subject'])) {
            $emails[] = $email;
        }
    }

    // Newest first
    $emails = array_reverse($emails);

    return ['success' => true, 'emails' => $emails, 'total' => $total];
}

/**
 * Search emails in a folder.
 * @param string $folder  Folder name
 * @param string $query   IMAP search query:
 *                         'UNSEEN' — unread
 *                         'FROM "someone@example.com"'
 *                         'SUBJECT "alert"'
 *                         'SINCE "01-Feb-2026"'
 *                         'TEXT "keyword"' — search body
 *                         'ALL' — everything
 * @param int    $limit   Max results
 * @return array
 */
function imapSearchEmails(string $folder, string $query, int $limit = 20): array {
    $conn = imapConnect();
    if (!$conn) return ['success' => false, 'emails' => [], 'error' => 'IMAP connection failed'];

    $sock = $conn['socket'];
    $tag = &$conn['tag'];

    $resp = _imapCommand($sock, $tag, "SELECT \"{$folder}\"");
    if (strpos($resp, 'OK') === false) {
        imapDisconnect($conn);
        return ['success' => false, 'emails' => [], 'error' => "Cannot open folder: {$folder}"];
    }

    // Search
    $resp = _imapCommand($sock, $tag, "SEARCH {$query}");

    $ids = [];
    if (preg_match('/\* SEARCH (.+)/i', $resp, $m)) {
        $ids = array_filter(array_map('intval', explode(' ', trim($m[1]))));
    }

    if (empty($ids)) {
        imapDisconnect($conn);
        return ['success' => true, 'emails' => [], 'total' => 0];
    }

    // Take newest N
    $ids = array_slice(array_reverse($ids), 0, $limit);
    $id_list = implode(',', $ids);

    $resp = _imapCommand($sock, $tag, "FETCH {$id_list} (FLAGS BODY.PEEK[HEADER.FIELDS (FROM TO SUBJECT DATE)])");
    imapDisconnect($conn);

    $emails = [];
    $blocks = preg_split('/\* \d+ FETCH/', $resp);

    foreach ($blocks as $block) {
        if (empty(trim($block))) continue;
        $email = ['from' => '', 'to' => '', 'subject' => '', 'date' => '', 'flags' => '', 'unread' => true];

        if (preg_match('/FLAGS \(([^)]*)\)/', $block, $m)) {
            $email['flags'] = $m[1];
            $email['unread'] = (strpos($m[1], '\\Seen') === false);
        }
        if (preg_match('/From:\s*(.+)/i', $block, $m)) $email['from'] = _imapDecodeMime(trim($m[1]));
        if (preg_match('/To:\s*(.+)/i', $block, $m)) $email['to'] = trim($m[1]);
        if (preg_match('/Subject:\s*(.+)/i', $block, $m)) $email['subject'] = _imapDecodeMime(trim($m[1]));
        if (preg_match('/Date:\s*(.+)/i', $block, $m)) $email['date'] = trim($m[1]);

        if (!empty($email['from']) || !empty($email['subject'])) {
            $emails[] = $email;
        }
    }

    return ['success' => true, 'emails' => $emails, 'total' => count($ids)];
}

/**
 * Fetch a full email (headers + body) by sequence number.
 * @param string $folder  Folder name
 * @param int    $msgNum  Message sequence number
 * @return array ['success' => bool, 'email' => [...], 'error' => string|null]
 */
function imapFetchFull(string $folder, int $msgNum): array {
    $conn = imapConnect();
    if (!$conn) return ['success' => false, 'email' => null, 'error' => 'IMAP connection failed'];

    $sock = $conn['socket'];
    $tag = &$conn['tag'];

    $resp = _imapCommand($sock, $tag, "SELECT \"{$folder}\"");
    if (strpos($resp, 'OK') === false) {
        imapDisconnect($conn);
        return ['success' => false, 'email' => null, 'error' => "Cannot open folder: {$folder}"];
    }

    // Fetch full RFC822 message
    $resp = _imapCommand($sock, $tag, "FETCH {$msgNum} (FLAGS BODY[])");
    imapDisconnect($conn);

    $email = [
        'from' => '', 'to' => '', 'cc' => '', 'subject' => '', 'date' => '',
        'reply_to' => '', 'return_path' => '', 'message_id' => '',
        'body' => '', 'flags' => '', 'headers' => [], 'raw_headers' => '',
    ];

    if (preg_match('/FLAGS \(([^)]*)\)/', $resp, $m)) {
        $email['flags'] = $m[1];
        $email['unread'] = (strpos($m[1], '\\Seen') === false);
    }

    // Extract the raw RFC822 message from the IMAP response.
    // The IMAP response looks like: * N FETCH (FLAGS (\Seen) BODY[] {SIZE}\r\n<raw message>\r\n)\r\nTAG OK ...
    // We need to isolate the raw message between the literal marker and the closing.
    $raw_message = '';
    if (preg_match('/BODY\[\]\s*\{(\d+)\}\r?\n/s', $resp, $lm, PREG_OFFSET_CAPTURE)) {
        $literal_size = (int)$lm[1][0];
        $start_offset = $lm[0][1] + strlen($lm[0][0]);
        $raw_message = substr($resp, $start_offset, $literal_size);
    } else {
        // Fallback: try to find the message after the FETCH line
        // Some servers don't use literals for small messages
        if (preg_match('/BODY\[\]\s*\r?\n/s', $resp, $lm, PREG_OFFSET_CAPTURE)) {
            $start_offset = $lm[0][1] + strlen($lm[0][0]);
            $raw_message = substr($resp, $start_offset);
            // Strip trailing IMAP closing
            $raw_message = preg_replace('/\)\r?\nA\d{4} OK.*$/s', '', $raw_message);
        }
    }

    if (empty($raw_message)) {
        return ['success' => true, 'email' => $email, 'error' => 'Could not extract message from IMAP response'];
    }

    // Split raw message into headers and body at the first blank line
    $header_body = preg_split('/\r?\n\r?\n/', $raw_message, 2);
    $raw_headers_section = $header_body[0] ?? '';
    $raw_body = $header_body[1] ?? '';

    // Unfold multi-line headers (lines starting with whitespace are continuations)
    $raw_headers_section = preg_replace('/\r?\n[ \t]+/', ' ', $raw_headers_section);

    // Parse ALL headers
    $header_names = [
        'From', 'To', 'Cc', 'Bcc', 'Subject', 'Date', 'Reply-To', 'Return-Path',
        'Message-ID', 'Message-Id', 'In-Reply-To', 'References',
        'MIME-Version', 'Content-Type', 'Content-Transfer-Encoding',
        'X-Mailer', 'X-Originating-IP', 'X-Spam-Status', 'X-Spam-Score',
        'Received', 'Received-SPF', 'Authentication-Results',
        'DKIM-Signature', 'ARC-Authentication-Results',
        'Delivered-To', 'List-Unsubscribe', 'Precedence', 'Sender',
        'X-Priority', 'Importance',
    ];

    $all_headers = [];
    foreach ($header_names as $hname) {
        if (preg_match_all('/^' . preg_quote($hname, '/') . ':\s*(.+)$/mi', $raw_headers_section, $matches)) {
            foreach ($matches[1] as $val) {
                $all_headers[$hname][] = _imapDecodeMime(trim($val));
            }
        }
    }
    $email['headers'] = $all_headers;

    // Build raw headers string for display
    $raw_lines = [];
    foreach ($all_headers as $name => $values) {
        foreach ($values as $v) {
            $raw_lines[] = "{$name}: {$v}";
        }
    }
    $email['raw_headers'] = implode("\n", $raw_lines);

    // Convenience fields
    $email['from'] = $all_headers['From'][0] ?? '';
    $email['to'] = $all_headers['To'][0] ?? '';
    $email['cc'] = $all_headers['Cc'][0] ?? '';
    $email['subject'] = $all_headers['Subject'][0] ?? '';
    $email['date'] = $all_headers['Date'][0] ?? '';
    $email['reply_to'] = $all_headers['Reply-To'][0] ?? '';
    $email['message_id'] = $all_headers['Message-ID'][0] ?? ($all_headers['Message-Id'][0] ?? '');
    $email['return_path'] = $all_headers['Return-Path'][0] ?? '';

    // Get top-level Content-Type and Content-Transfer-Encoding from headers
    $top_content_type = $all_headers['Content-Type'][0] ?? 'text/plain';
    $top_encoding = $all_headers['Content-Transfer-Encoding'][0] ?? '7bit';

    // Check if multipart
    if (preg_match('/boundary="?([^"\s;]+)"?/i', $top_content_type, $bm)) {
        $boundary = $bm[1];
        $text_body = _imapExtractTextPart($raw_body, $boundary);
        if ($text_body !== null) {
            $email['body'] = trim($text_body);
        } else {
            // Try HTML part as fallback
            $html_body = _imapExtractHtmlPart($raw_body, $boundary);
            if ($html_body !== null) {
                $email['body'] = trim(strip_tags($html_body));
            } else {
                $email['body'] = trim($raw_body);
            }
        }
    } else {
        // Single-part message — decode the body directly
        $body = $raw_body;
        $enc = strtolower(trim($top_encoding));
        if ($enc === 'quoted-printable') {
            $body = quoted_printable_decode($body);
        } elseif ($enc === 'base64') {
            $body = base64_decode($body);
        }

        // If it's HTML, strip tags for plain text
        if (stripos($top_content_type, 'text/html') !== false) {
            $body = strip_tags($body);
        }

        $email['body'] = trim($body);
    }

    // Log viewed email to unified memory
    require_once __DIR__ . '/email_memory.php';
    logEmailToMemory('received', $email['subject'], $email['body'], $email['from'], $email['to'], $email['date']);
    
    return ['success' => true, 'email' => $email];
}
/**
 * Fetch the latest (newest) email from a folder with full body.
 * Convenience wrapper — no need to know the sequence number.
 * @param string $folder  Folder name (default: INBOX)
 * @return array ['success' => bool, 'email' => [...], 'error' => string|null]
 */
function imapFetchLatest(string $folder = 'INBOX'): array {
    $conn = imapConnect();
    if (!$conn) return ['success' => false, 'email' => null, 'error' => 'IMAP connection failed'];

    $sock = $conn['socket'];
    $tag = &$conn['tag'];

    $resp = _imapCommand($sock, $tag, "SELECT \"{$folder}\"");
    if (strpos($resp, 'OK') === false) {
        imapDisconnect($conn);
        return ['success' => false, 'email' => null, 'error' => "Cannot open folder: {$folder}"];
    }

    $total = 0;
    if (preg_match('/\* (\d+) EXISTS/', $resp, $m)) {
        $total = (int)$m[1];
    }

    if ($total === 0) {
        imapDisconnect($conn);
        return ['success' => true, 'email' => null, 'error' => 'Folder is empty'];
    }

    imapDisconnect($conn);

    // Fetch the highest sequence number (newest message)
    return imapFetchFull($folder, $total);
}

// ============================================================
// INTERNAL HELPERS
// ============================================================

/**
 * Decode MIME encoded words (=?UTF-8?B?...?= and =?UTF-8?Q?...?=)
 */
function _imapDecodeMime(string $str): string {
    return preg_replace_callback('/=\?([^?]+)\?([BQ])\?([^?]+)\?=/i', function($m) {
        $charset = $m[1];
        $encoding = strtoupper($m[2]);
        $data = $m[3];
        if ($encoding === 'B') {
            $decoded = base64_decode($data);
        } else {
            $decoded = quoted_printable_decode(str_replace('_', ' ', $data));
        }
        if (strtoupper($charset) !== 'UTF-8') {
            $decoded = @mb_convert_encoding($decoded, 'UTF-8', $charset) ?: $decoded;
        }
        return $decoded;
    }, $str);
}

/**
 * Extract text/plain part from a multipart MIME message.
 */
/**
 * Extract text/plain part from a multipart MIME message body.
 * Handles nested multipart/alternative inside multipart/mixed.
 */
function _imapExtractTextPart(string $body, string $boundary): ?string {
    $parts = explode("--{$boundary}", $body);
    foreach ($parts as $part) {
        // Skip the preamble and closing delimiter
        if (trim($part) === '' || trim($part) === '--') continue;

        // Check for nested multipart (e.g., multipart/alternative inside multipart/mixed)
        if (preg_match('/Content-Type:\s*multipart\/[^;]+;\s*boundary="?([^"\s;]+)"?/i', $part, $nested)) {
            $nested_boundary = $nested[1];
            $result = _imapExtractTextPart($part, $nested_boundary);
            if ($result !== null) return $result;
        }

        if (preg_match('/Content-Type:\s*text\/plain/i', $part)) {
            // Get content after the part's headers (separated by blank line)
            $sections = preg_split('/\r?\n\r?\n/', $part, 2);
            if (count($sections) >= 2) {
                $part_headers = $sections[0];
                $part_body = $sections[1];

                // Remove trailing boundary markers
                $part_body = preg_replace('/\r?\n--.*$/s', '', $part_body);

                if (preg_match('/Content-Transfer-Encoding:\s*quoted-printable/i', $part_headers)) {
                    $part_body = quoted_printable_decode($part_body);
                }
                if (preg_match('/Content-Transfer-Encoding:\s*base64/i', $part_headers)) {
                    $part_body = base64_decode($part_body);
                }

                // Handle charset conversion
                if (preg_match('/charset="?([^"\s;]+)"?/i', $part_headers, $cs)) {
                    $charset = strtoupper(trim($cs[1]));
                    if ($charset !== 'UTF-8' && $charset !== 'US-ASCII') {
                        $part_body = @mb_convert_encoding($part_body, 'UTF-8', $charset) ?: $part_body;
                    }
                }

                return trim($part_body);
            }
        }
    }
    return null;
}
/**
 * Extract text/html part from a multipart MIME message body.
 * Used as fallback when no text/plain part exists.
 */
function _imapExtractHtmlPart(string $body, string $boundary): ?string {
    $parts = explode("--{$boundary}", $body);
    foreach ($parts as $part) {
        if (trim($part) === '' || trim($part) === '--') continue;

        // Check nested multipart
        if (preg_match('/Content-Type:\s*multipart\/[^;]+;\s*boundary="?([^"\s;]+)"?/i', $part, $nested)) {
            $result = _imapExtractHtmlPart($part, $nested[1]);
            if ($result !== null) return $result;
        }

        if (preg_match('/Content-Type:\s*text\/html/i', $part)) {
            $sections = preg_split('/\r?\n\r?\n/', $part, 2);
            if (count($sections) >= 2) {
                $part_headers = $sections[0];
                $part_body = $sections[1];
                $part_body = preg_replace('/\r?\n--.*$/s', '', $part_body);

                if (preg_match('/Content-Transfer-Encoding:\s*quoted-printable/i', $part_headers)) {
                    $part_body = quoted_printable_decode($part_body);
                }
                if (preg_match('/Content-Transfer-Encoding:\s*base64/i', $part_headers)) {
                    $part_body = base64_decode($part_body);
                }

                if (preg_match('/charset="?([^"\s;]+)"?/i', $part_headers, $cs)) {
                    $charset = strtoupper(trim($cs[1]));
                    if ($charset !== 'UTF-8' && $charset !== 'US-ASCII') {
                        $part_body = @mb_convert_encoding($part_body, 'UTF-8', $charset) ?: $part_body;
                    }
                }

                return trim($part_body);
            }
        }
    }
    return null;
}
