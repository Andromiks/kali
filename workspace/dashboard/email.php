<?php
/**
 * EMAIL — Kali's Mailbox
 * View inbox, sent, spam, drafts, trash, and any IMAP folder.
 * Read full emails, compose new ones.
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';
require_once 'includes/email_reader.php';

$page_title = '📧 Kali\'s Email';

// Handle compose POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = json_decode(file_get_contents('php://input'), true);

    if (($input['action'] ?? '') === 'send') {
        require_once 'includes/email.php';
        $result = sendEmail(
            $input['to'] ?? null,
            $input['subject'] ?? '(no subject)',
            $input['body'] ?? ''
        );
        echo json_encode($result);
        exit;
    }

    echo json_encode(['success' => false, 'error' => 'Unknown action']);
    exit;
}

// Current folder from URL
$folder = $_GET['folder'] ?? 'INBOX';
$view_msg = isset($_GET['msg']) ? (int)$_GET['msg'] : null;
$page_num = max(1, (int)($_GET['page'] ?? 1));
$per_page = 20;

// Fetch folder list
$folder_result = imapListFolders();
$folders = $folder_result['success'] ? $folder_result['folders'] : [];

// Folder icons
$folder_icons = [
    'INBOX' => '📥', 'Sent' => '📤', 'Drafts' => '📝', 'Trash' => '🗑️',
    'Spam' => '⚠️', 'Junk' => '⚠️', 'Archive' => '📦',
    'INBOX.Sent' => '📤', 'INBOX.Drafts' => '📝', 'INBOX.Trash' => '🗑️',
    'INBOX.Spam' => '⚠️', 'INBOX.Junk' => '⚠️',
];

// Fetch emails or single message
$emails = [];
$total = 0;
$full_email = null;
$error = null;

if (!$folder_result['success']) {
    $error = $folder_result['error'] ?? 'Cannot connect to IMAP. Configure email in Settings → Email tab.';
} elseif ($view_msg !== null) {
    $result = imapFetchFull($folder, $view_msg);
    if ($result['success']) {
        $full_email = $result['email'];
    } else {
        $error = $result['error'] ?? 'Cannot fetch message';
    }
} else {
    $result = imapFetchEmails($folder, $per_page * $page_num);
    if ($result['success']) {
        $total = $result['total'];
        // Slice for current page
        $all = $result['emails'];
        $offset = ($page_num - 1) * $per_page;
        $emails = array_slice($all, $offset, $per_page);
    } else {
        $error = $result['error'] ?? 'Cannot fetch emails';
    }
}

$total_pages = max(1, ceil($total / $per_page));

require_once 'includes/header.php';
?>

<style>
.email-layout {
    display: grid;
    grid-template-columns: 200px 1fr;
    gap: 14px;
    min-height: 500px;
}

/* Sidebar */
.email-sidebar {
    background: rgba(255,255,255,0.02);
    border: 1px solid rgba(255,255,255,0.06);
    border-radius: var(--radius-lg);
    padding: 10px;
}
</style>
<style>
.email-compose-btn {
    display: block; width: 100%; padding: 10px; margin-bottom: 10px;
    background: var(--accent); color: #111; border: none; border-radius: 8px;
    font-weight: 700; font-size: 0.85rem; cursor: pointer; text-align: center;
}
.email-compose-btn:hover { opacity: 0.9; }

.email-folder {
    display: flex; align-items: center; gap: 8px;
    padding: 8px 10px; border-radius: 6px; margin-bottom: 2px;
    color: var(--text-secondary); font-size: 0.82rem;
    text-decoration: none; transition: all 0.15s;
    cursor: pointer;
}
.email-folder:hover { background: rgba(255,255,255,0.05); color: var(--text-primary); }
.email-folder.active { background: var(--accent-dim); color: var(--accent); font-weight: 600; }
.email-folder-icon { font-size: 1rem; width: 20px; text-align: center; }
.email-folder-name { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.email-folder-badge {
    font-size: 0.65rem; padding: 1px 6px; border-radius: 8px;
    background: rgba(255,255,255,0.08); color: var(--text-muted);
}

/* Main content */
.email-main {
    background: rgba(255,255,255,0.02);
    border: 1px solid rgba(255,255,255,0.06);
    border-radius: var(--radius-lg);
    overflow: hidden;
}

.email-toolbar {
    display: flex; align-items: center; justify-content: space-between;
    padding: 10px 14px;
    border-bottom: 1px solid rgba(255,255,255,0.06);
    background: rgba(255,255,255,0.01);
}
.email-toolbar-title { font-size: 0.95rem; font-weight: 600; color: var(--text-primary); }
.email-toolbar-info { font-size: 0.75rem; color: var(--text-muted); }

/* Email list */
.email-row {
    display: grid;
    grid-template-columns: 24px 180px 1fr 120px;
    gap: 10px;
    align-items: center;
    padding: 10px 14px;
    border-bottom: 1px solid rgba(255,255,255,0.03);
    cursor: pointer;
    transition: background 0.1s;
    text-decoration: none;
    color: inherit;
}
.email-row:hover { background: rgba(255,255,255,0.04); }
.email-row.unread { font-weight: 600; }
.email-row.unread .email-subject { color: var(--text-primary); }

.email-dot { width: 8px; height: 8px; border-radius: 50%; }
.email-dot.unread { background: var(--blue); }
.email-dot.read { background: transparent; }

.email-from {
    font-size: 0.82rem; color: var(--text-secondary);
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
}
.email-subject-line {
    display: flex; gap: 6px; align-items: baseline;
    overflow: hidden;
}
.email-subject {
    font-size: 0.82rem; color: var(--text-muted);
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
}
.email-date {
    font-size: 0.72rem; color: var(--text-muted); text-align: right;
    white-space: nowrap;
}

/* Full email view */
.email-view { padding: 20px; }
.email-view-header {
    padding-bottom: 14px; margin-bottom: 14px;
    border-bottom: 1px solid rgba(255,255,255,0.06);
}
.email-view-subject { font-size: 1.2rem; font-weight: 700; color: var(--text-primary); margin-bottom: 8px; }
.email-view-meta { font-size: 0.78rem; color: var(--text-muted); line-height: 1.8; }
.email-view-meta strong { color: var(--text-secondary); }
.email-view-body {
    font-size: 0.88rem; color: var(--text-secondary); line-height: 1.7;
    white-space: pre-wrap; word-wrap: break-word;
    max-height: 600px; overflow-y: auto;
    padding: 14px; background: rgba(0,0,0,0.15); border-radius: 8px;
}
.email-view-back {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 6px 14px; border-radius: 8px; font-size: 0.82rem;
    background: var(--bg-card); border: 1px solid var(--border);
    color: var(--text-secondary); text-decoration: none; margin-bottom: 14px;
}
.email-view-back:hover { border-color: var(--accent); color: var(--accent); }

/* Pagination */
.email-pager {
    display: flex; justify-content: center; gap: 6px; padding: 12px;
    border-top: 1px solid rgba(255,255,255,0.06);
}
.email-pager a, .email-pager span {
    padding: 5px 12px; border-radius: 6px; font-size: 0.78rem;
    text-decoration: none;
}
.email-pager a { background: var(--bg-card); border: 1px solid var(--border); color: var(--text-secondary); }
.email-pager a:hover { border-color: var(--accent); color: var(--accent); }
.email-pager span.current { background: var(--accent-dim); border: 1px solid var(--border-accent); color: var(--accent); font-weight: 600; }

/* Compose modal */
.compose-overlay {
    display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0;
    background: rgba(0,0,0,0.7); z-index: 9999;
    justify-content: center; align-items: center; padding: 20px;
}
.compose-overlay.open { display: flex; }
.compose-box {
    background: var(--bg-card); border: 1px solid var(--border);
    border-radius: 12px; width: 100%; max-width: 600px;
    box-shadow: 0 20px 60px rgba(0,0,0,0.5);
}
.compose-header {
    display: flex; justify-content: space-between; align-items: center;
    padding: 14px 18px; border-bottom: 1px solid rgba(255,255,255,0.06);
}
.compose-header h3 { margin: 0; font-size: 1rem; color: var(--text-primary); }
.compose-close { background: none; border: none; color: var(--text-muted); font-size: 1.2rem; cursor: pointer; }
.compose-close:hover { color: var(--text-primary); }
.compose-body { padding: 18px; }
.compose-field { margin-bottom: 12px; }
.compose-field label { display: block; font-size: 0.75rem; color: var(--text-muted); margin-bottom: 4px; }
.compose-field input, .compose-field textarea {
    width: 100%; padding: 10px 12px; border-radius: 8px;
    border: 1px solid var(--border); background: var(--bg-input);
    color: var(--text-primary); font-size: 0.85rem; font-family: inherit;
}
.compose-field textarea { min-height: 180px; resize: vertical; }
.compose-actions { display: flex; gap: 10px; padding: 0 18px 18px; }
.compose-send {
    padding: 10px 24px; background: var(--accent); color: #111;
    border: none; border-radius: 8px; font-weight: 700; font-size: 0.85rem; cursor: pointer;
}
.compose-send:hover { opacity: 0.9; }

/* Empty state */
.email-empty {
    text-align: center; padding: 60px 20px; color: var(--text-muted);
}
.email-empty-icon { font-size: 3rem; margin-bottom: 10px; }

/* Error state */
.email-error {
    text-align: center; padding: 40px 20px;
    background: rgba(255,68,68,0.05); border: 1px solid rgba(255,68,68,0.15);
    border-radius: var(--radius-lg);
}

@media (max-width: 700px) {
    .email-layout { grid-template-columns: 1fr; }
    .email-row { grid-template-columns: 20px 1fr 80px; }
    .email-from { display: none; }
}
</style>

<?php if ($error && empty($folders)): ?>
<!-- CONNECTION ERROR / NOT CONFIGURED -->
<?php
// Detect "not configured" vs "real connection failure" so we can show a
// friendlier message when the user simply hasn't set up email yet.
$_imap_cfg = function_exists('getImapSettings') ? getImapSettings() : [];
$not_configured = empty($_imap_cfg['host']) || empty($_imap_cfg['user']) || empty($_imap_cfg['pass']);
?>
<div class="email-error">
    <div style="font-size: 2.5rem; margin-bottom: 10px;"><?= $not_configured ? '📭' : '⚠️' ?></div>
    <div style="font-size: 1.1rem; color: var(--text-primary); margin-bottom: 6px;">
        <?= $not_configured ? 'Email not set up yet' : 'Cannot Connect to Email' ?>
    </div>
    <div style="font-size: 0.85rem; color: var(--text-muted); margin-bottom: 16px; max-width: 480px; margin-left: auto; margin-right: auto; line-height: 1.55;">
        <?php if ($not_configured): ?>
            Hook up your email account so Kali can read and reply on your behalf. You'll need IMAP &amp; SMTP credentials from your provider (Gmail, Outlook, your own mail server, etc.).
        <?php else: ?>
            <?= htmlspecialchars($error) ?>
        <?php endif; ?>
    </div>
    <a href="settings.php#services" style="padding: 8px 20px; background: var(--accent); color: #111; border-radius: 8px; text-decoration: none; font-weight: 600; font-size: 0.85rem;">⚙️ Configure Email</a>
</div>

<?php else: ?>
<div class="email-layout">

    <!-- SIDEBAR -->
    <div class="email-sidebar">
        <button class="email-compose-btn" onclick="openCompose()">✏️ Compose</button>

        <?php foreach ($folders as $f):
            $icon = $folder_icons[$f] ?? '📁';
            $display = $f;
            // Clean up INBOX. prefix
            if (strpos($f, 'INBOX.') === 0) $display = substr($f, 6);
            $active = ($f === $folder) ? 'active' : '';
        ?>
        <a href="email.php?folder=<?php echo urlencode($f); ?>" class="email-folder <?php echo $active; ?>">
            <span class="email-folder-icon"><?php echo $icon; ?></span>
            <span class="email-folder-name"><?php echo htmlspecialchars($display); ?></span>
        </a>
        <?php endforeach; ?>

        <div style="margin-top: 14px; padding-top: 10px; border-top: 1px solid rgba(255,255,255,0.06);">
            <a href="email.php?folder=<?php echo urlencode($folder); ?>" class="email-folder" style="font-size: 0.75rem;" onclick="location.reload(); return false;">
                <span class="email-folder-icon">🔄</span>
                <span class="email-folder-name">Refresh</span>
            </a>
            <a href="settings.php" class="email-folder" style="font-size: 0.75rem;">
                <span class="email-folder-icon">⚙️</span>
                <span class="email-folder-name">Settings</span>
            </a>
        </div>
    </div>

    <!-- MAIN -->
    <div class="email-main">

        <?php if ($view_msg !== null && $full_email): ?>
        <!-- SINGLE EMAIL VIEW -->
        <div class="email-view">
            <a href="email.php?folder=<?php echo urlencode($folder); ?>" class="email-view-back">← Back to <?php echo htmlspecialchars($folder); ?></a>

            <div class="email-view-header">
                <div class="email-view-subject"><?php echo htmlspecialchars($full_email['subject'] ?: '(no subject)'); ?></div>
                <div class="email-view-meta">
                    <strong>From:</strong> <?php echo htmlspecialchars($full_email['from']); ?><br>
                    <strong>To:</strong> <?php echo htmlspecialchars($full_email['to']); ?><br>
                    <?php if (!empty($full_email['cc'])): ?>
                    <strong>Cc:</strong> <?php echo htmlspecialchars($full_email['cc']); ?><br>
                    <?php endif; ?>
                    <?php if (!empty($full_email['reply_to']) && $full_email['reply_to'] !== $full_email['from']): ?>
                    <strong>Reply-To:</strong> <?php echo htmlspecialchars($full_email['reply_to']); ?><br>
                    <?php endif; ?>
                    <strong>Date:</strong> <?php echo htmlspecialchars($full_email['date']); ?>
                    <?php if (!empty($full_email['message_id'])): ?>
                    <br><strong>Message-ID:</strong> <span style="font-family: var(--mono); font-size: 0.72rem;"><?php echo htmlspecialchars($full_email['message_id']); ?></span>
                    <?php endif; ?>
                    <?php if (!empty($full_email['flags'])): ?>
                    <br><strong>Flags:</strong> <?php echo htmlspecialchars($full_email['flags']); ?>
                    <?php endif; ?>
                </div>
                <?php if (!empty($full_email['raw_headers'])): ?>
                <div style="margin-top: 8px;">
                    <button onclick="document.getElementById('rawHeaders').style.display = document.getElementById('rawHeaders').style.display === 'none' ? 'block' : 'none';"
                            style="padding: 4px 12px; border-radius: 6px; border: 1px solid var(--border); background: var(--bg-card); color: var(--text-muted); font-size: 0.72rem; cursor: pointer;">
                        📋 Show All Headers
                    </button>
                    <pre id="rawHeaders" style="display: none; margin-top: 8px; padding: 10px; background: rgba(0,0,0,0.2); border-radius: 6px; font-size: 0.7rem; color: var(--text-muted); line-height: 1.6; max-height: 300px; overflow-y: auto; white-space: pre-wrap; word-break: break-all;"><?php echo htmlspecialchars($full_email['raw_headers']); ?></pre>
                </div>
                <?php endif; ?>
            </div>

            <div class="email-view-body"><?php echo htmlspecialchars($full_email['body'] ?: '(empty body)'); ?></div>
        </div>

        <?php elseif ($error): ?>
        <!-- FOLDER ERROR -->
        <div class="email-toolbar">
            <span class="email-toolbar-title"><?php echo htmlspecialchars($folder); ?></span>
        </div>
        <div class="email-empty">
            <div class="email-empty-icon">⚠️</div>
            <div style="font-size: 0.9rem;"><?php echo htmlspecialchars($error); ?></div>
        </div>

        <?php elseif (empty($emails)): ?>
        <!-- EMPTY FOLDER -->
        <div class="email-toolbar">
            <span class="email-toolbar-title"><?php echo htmlspecialchars($folder); ?></span>
            <span class="email-toolbar-info"><?php echo $total; ?> emails</span>
        </div>
        <div class="email-empty">
            <div class="email-empty-icon">📭</div>
            <div style="font-size: 0.9rem;">No emails in <?php echo htmlspecialchars($folder); ?></div>
        </div>

        <?php else: ?>
        <!-- EMAIL LIST -->
        <div class="email-toolbar">
            <span class="email-toolbar-title">
                <?php echo $folder_icons[$folder] ?? '📁'; ?>
                <?php echo htmlspecialchars($folder); ?>
            </span>
            <span class="email-toolbar-info"><?php echo $total; ?> emails · page <?php echo $page_num; ?>/<?php echo $total_pages; ?></span>
        </div>

        <?php foreach ($emails as $i => $em):
            $is_unread = !empty($em['unread']);
            $msg_num = $total - (($page_num - 1) * $per_page) - $i;
            $date_display = $em['date'];
            // Try to format date nicely
            $ts = @strtotime($em['date']);
            if ($ts) {
                $today = strtotime('today');
                if ($ts >= $today) {
                    $date_display = date('g:i A', $ts);
                } elseif ($ts >= $today - 86400 * 7) {
                    $date_display = date('D g:i A', $ts);
                } else {
                    $date_display = date('M j, Y', $ts);
                }
            }
        ?>
        <a href="email.php?folder=<?php echo urlencode($folder); ?>&msg=<?php echo $msg_num; ?>"
           class="email-row <?php echo $is_unread ? 'unread' : ''; ?>">
            <span class="email-dot <?php echo $is_unread ? 'unread' : 'read'; ?>"></span>
            <span class="email-from"><?php echo htmlspecialchars($em['from'] ?: '(unknown)'); ?></span>
            <span class="email-subject-line">
                <span class="email-subject"><?php echo htmlspecialchars($em['subject'] ?: '(no subject)'); ?></span>
            </span>
            <span class="email-date"><?php echo htmlspecialchars($date_display); ?></span>
        </a>
        <?php endforeach; ?>

        <?php if ($total_pages > 1): ?>
        <div class="email-pager">
            <?php if ($page_num > 1): ?>
            <a href="email.php?folder=<?php echo urlencode($folder); ?>&page=<?php echo $page_num - 1; ?>">← Prev</a>
            <?php endif; ?>

            <?php for ($p = 1; $p <= min($total_pages, 10); $p++): ?>
                <?php if ($p === $page_num): ?>
                <span class="current"><?php echo $p; ?></span>
                <?php else: ?>
                <a href="email.php?folder=<?php echo urlencode($folder); ?>&page=<?php echo $p; ?>"><?php echo $p; ?></a>
                <?php endif; ?>
            <?php endfor; ?>

            <?php if ($page_num < $total_pages): ?>
            <a href="email.php?folder=<?php echo urlencode($folder); ?>&page=<?php echo $page_num + 1; ?>">Next →</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<!-- COMPOSE MODAL -->
<div class="compose-overlay" id="composeOverlay">
    <div class="compose-box">
        <div class="compose-header">
            <h3>✏️ New Email</h3>
            <button class="compose-close" onclick="closeCompose()">✕</button>
        </div>
        <div class="compose-body">
            <div class="compose-field">
                <label>To</label>
                <input type="email" id="composeTo" placeholder="recipient@example.com">
            </div>
            <div class="compose-field">
                <label>Subject</label>
                <input type="text" id="composeSubject" placeholder="Subject">
            </div>
            <div class="compose-field">
                <label>Message</label>
                <textarea id="composeBody" placeholder="Write your message..."></textarea>
            </div>
        </div>
        <div class="compose-actions">
            <button class="compose-send" onclick="sendComposedEmail()">📤 Send</button>
            <span id="composeStatus" style="font-size: 0.82rem; color: var(--text-muted); align-self: center;"></span>
        </div>
    </div>
</div>

<script>
function openCompose() {
    document.getElementById('composeOverlay').classList.add('open');
    document.getElementById('composeTo').focus();
}

function closeCompose() {
    document.getElementById('composeOverlay').classList.remove('open');
}

document.getElementById('composeOverlay').addEventListener('click', function(e) {
    if (e.target === this) closeCompose();
});

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') closeCompose();
});

function sendComposedEmail() {
    const to = document.getElementById('composeTo').value.trim();
    const subject = document.getElementById('composeSubject').value.trim();
    const body = document.getElementById('composeBody').value.trim();
    const status = document.getElementById('composeStatus');

    if (!to || !subject) {
        status.textContent = '⚠️ To and Subject are required';
        status.style.color = '#f59e0b';
        return;
    }

    status.textContent = '⏳ Sending...';
    status.style.color = '#f59e0b';

    fetch('email.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ action: 'send', to, subject, body })
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            status.textContent = '✅ Sent!';
            status.style.color = '#10b981';
            setTimeout(() => {
                closeCompose();
                document.getElementById('composeTo').value = '';
                document.getElementById('composeSubject').value = '';
                document.getElementById('composeBody').value = '';
                status.textContent = '';
            }, 1500);
        } else {
            status.textContent = '❌ ' + (data.error || 'Failed to send');
            status.style.color = '#ef4444';
        }
    })
    .catch(() => {
        status.textContent = '❌ Network error';
        status.style.color = '#ef4444';
    });
}
</script>

<?php require_once 'includes/footer.php'; ?>
