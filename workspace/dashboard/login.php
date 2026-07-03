<?php
require_once 'config.php';
require_once __DIR__ . '/includes/version.php';

// Redirect if already logged in
if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
    header('Location: kali_home.php');
    exit;
}

// Redirect to welcome / setup if no users exist
if (!hasUsers()) {
    require_once __DIR__ . '/includes/settings_manager.php';
    $sc = sm_load_settings();
    if (empty($sc['setup']['welcome_seen'])) {
        header('Location: welcome.php');
    } else {
        header('Location: setup.php');
    }
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = $_POST['username'] ?? '';
    $password = $_POST['password'] ?? '';

    // Rate limit: basic CSRF-like delay
    usleep(200000); // 200ms to slow brute force

    $user = authenticateUser($username, $password);
    if ($user) {
        // Regenerate session ID to prevent fixation
        session_regenerate_id(true);
        $_SESSION['logged_in'] = true;
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['display_name'] = $user['display_name'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['login_time'] = time();

        // If the user just finished the first-run wizard, route them to the
        // AI Providers tab so they can drop in cloud keys (Ollama Cloud,
        // OpenAI, etc.) before they hit chat. The flag is a one-shot.
        $postSetup = $_SESSION['post_setup_redirect'] ?? '';
        unset($_SESSION['post_setup_redirect']);

        $dest = $postSetup ?: 'kali_home.php';
        header('Location: ' . $dest);
        exit;
    } else {
        $error = 'Invalid credentials.';
        // Check if account is locked
        $db = getAuthDB();
        if ($db) {
            $stmt = $db->prepare("SELECT failed_attempts, locked_until FROM users WHERE username = ?");
            $stmt->execute([trim($username)]);
            $check = $stmt->fetch();
            if ($check && $check['failed_attempts'] >= 5 && $check['locked_until'] && strtotime($check['locked_until']) > time()) {
                $mins = ceil((strtotime($check['locked_until']) - time()) / 60);
                $error = "Account locked. Try again in {$mins} minute(s).";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Login — Kali Dashboard</title>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/style.css">
    <style>
    .login-bg { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: #060910; overflow: hidden; z-index: 0; }
    .particle { position: absolute; width: 2px; height: 2px; background: var(--accent); border-radius: 50%; opacity: 0; animation: float-up linear infinite; }
    @keyframes float-up { 0% { opacity: 0; transform: translateY(0) scale(1); } 10% { opacity: 0.6; } 90% { opacity: 0.3; } 100% { opacity: 0; transform: translateY(-100vh) scale(0.5); } }
    .orb { position: absolute; border-radius: 50%; filter: blur(80px); opacity: 0.15; animation: drift 20s ease-in-out infinite; }
    .orb-1 { width: 400px; height: 400px; background: radial-gradient(circle, #00d4ff, transparent 70%); top: -100px; left: -100px; animation-duration: 25s; }
    .orb-2 { width: 350px; height: 350px; background: radial-gradient(circle, #a78bfa, transparent 70%); bottom: -80px; right: -80px; animation-duration: 30s; animation-delay: -10s; }
    .orb-3 { width: 250px; height: 250px; background: radial-gradient(circle, #00d4ff, transparent 70%); top: 50%; left: 60%; animation-duration: 22s; animation-delay: -5s; opacity: 0.08; }
    @keyframes drift { 0%, 100% { transform: translate(0, 0) scale(1); } 25% { transform: translate(30px, -20px) scale(1.05); } 50% { transform: translate(-20px, 30px) scale(0.95); } 75% { transform: translate(15px, 15px) scale(1.02); } }
    .grid-overlay { position: absolute; top: 0; left: 0; width: 100%; height: 100%; background-image: linear-gradient(rgba(0,212,255,0.03) 1px, transparent 1px), linear-gradient(90deg, rgba(0,212,255,0.03) 1px, transparent 1px); background-size: 60px 60px; animation: grid-scroll 40s linear infinite; }
    @keyframes grid-scroll { 0% { transform: translate(0, 0); } 100% { transform: translate(60px, 60px); } }
    .scan-line { position: absolute; left: 0; width: 100%; height: 2px; background: linear-gradient(90deg, transparent, var(--accent), transparent); opacity: 0.08; animation: scan 8s ease-in-out infinite; }
    @keyframes scan { 0%, 100% { top: -2px; opacity: 0; } 10% { opacity: 0.08; } 90% { opacity: 0.08; } 100% { top: 100%; opacity: 0; } }
    .login-body { display: flex; justify-content: center; align-items: center; min-height: 100vh; padding: 20px; position: relative; z-index: 1; }
    .login-card { background: rgba(15, 18, 30, 0.85); backdrop-filter: blur(20px); border: 1px solid rgba(0,212,255,0.15); border-radius: 20px; padding: 48px 40px 40px; width: 400px; text-align: center; position: relative; overflow: hidden; animation: card-enter 0.8s ease-out; box-shadow: 0 20px 60px rgba(0,0,0,0.5), 0 0 40px rgba(0,212,255,0.05); }
    @keyframes card-enter { 0% { opacity: 0; transform: translateY(30px) scale(0.96); } 100% { opacity: 1; transform: translateY(0) scale(1); } }
    .login-card::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 1px; background: linear-gradient(90deg, transparent, var(--accent), transparent); opacity: 0.5; }
    .login-card .glow-top { position: absolute; top: -60px; left: 50%; transform: translateX(-50%); width: 200px; height: 120px; background: radial-gradient(ellipse, rgba(0,212,255,0.15), transparent 70%); pointer-events: none; }
    .login-logo { position: relative; z-index: 1; margin-bottom: 14px; animation: logo-float 4s ease-in-out infinite; }
    .login-logo img { width: 200px; height: auto; max-width: 80%; filter: drop-shadow(0 0 30px rgba(0,212,255,0.45)); transition: filter 0.3s; }
    .login-logo img:hover { filter: drop-shadow(0 0 40px rgba(0,212,255,0.65)); }
    @keyframes logo-float { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-6px); } }
    .login-card h1 { color: #e2e8f0; font-size: 2rem; font-weight: 800; letter-spacing: 6px; text-shadow: 0 0 20px rgba(0,212,255,0.3); margin-bottom: 6px; position: relative; z-index: 1; }
    .login-card .tagline {
        color: #94a3b8;
        font-size: 0.95rem;
        font-weight: 500;
        margin-bottom: 8px;
        letter-spacing: 0.5px;
        position: relative;
        z-index: 1;
        line-height: 1.5;
    }
    .login-card .tagline-pillars {
        color: #64748b;
        font-size: 0.72rem;
        font-weight: 600;
        letter-spacing: 4px;
        text-transform: uppercase;
        margin-bottom: 32px;
        position: relative;
        z-index: 1;
    }
    .login-card .tagline-pillars span { color: var(--accent); }
    .login-form { position: relative; z-index: 1; }
    .input-group { position: relative; margin-bottom: 16px; }
    .input-group .input-icon { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); font-size: 0.9rem; color: #475569; pointer-events: none; transition: color 0.2s; }
    .input-group input { width: 100%; padding: 14px 16px 14px 42px; background: rgba(0,0,0,0.3); border: 1px solid rgba(255,255,255,0.08); border-radius: 12px; color: #e2e8f0; font-size: 0.95rem; font-family: var(--font); transition: all 0.25s; outline: none; }
    .input-group input::placeholder { color: #475569; }
    .input-group input:focus { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(0,212,255,0.1), 0 0 20px rgba(0,212,255,0.05); background: rgba(0,0,0,0.4); }
    .input-group input:focus ~ .input-icon { color: var(--accent); }
    .login-btn { width: 100%; padding: 14px; margin-top: 8px; background: linear-gradient(135deg, #00b4d8, #00d4ff); border: none; border-radius: 12px; color: #0a0d14; font-size: 1rem; font-weight: 700; letter-spacing: 2px; cursor: pointer; transition: all 0.3s; position: relative; overflow: hidden; }
    .login-btn:hover { transform: translateY(-2px); box-shadow: 0 8px 30px rgba(0,212,255,0.3); }
    .login-btn::after { content: ''; position: absolute; top: -50%; left: -50%; width: 200%; height: 200%; background: linear-gradient(transparent, rgba(255,255,255,0.1), transparent); transform: rotate(45deg); animation: btn-shine 3s ease-in-out infinite; }
    @keyframes btn-shine { 0%, 100% { transform: rotate(45deg) translateX(-100%); } 50% { transform: rotate(45deg) translateX(100%); } }
    .login-error { color: #ff4444; font-size: 0.85rem; margin-top: 14px; padding: 8px 12px; background: rgba(255,68,68,0.08); border-radius: 8px; border: 1px solid rgba(255,68,68,0.2); animation: shake 0.4s ease; }
    @keyframes shake { 0%, 100% { transform: translateX(0); } 25% { transform: translateX(-6px); } 75% { transform: translateX(6px); } }
    .login-footer { margin-top: 28px; font-size: 0.7rem; color: #334155; letter-spacing: 0.5px; position: relative; z-index: 1; }
    </style>
</head>
<body>
    <div class="login-bg">
        <div class="orb orb-1"></div><div class="orb orb-2"></div><div class="orb orb-3"></div>
        <div class="grid-overlay"></div><div class="scan-line"></div>
    </div>
    <div class="login-body">
        <div class="login-card">
            <div class="glow-top"></div>
            <div class="login-logo"><img src="static/kali-logo.png" alt="Kali"></div>
            <p class="tagline">The more you talk, the more she adapts.</p>
            <p class="tagline-pillars">Learn <span>·</span> Evolve <span>·</span> Enhance</p>
            <form method="POST" action="login.php" class="login-form" autocomplete="on">
                <div class="input-group">
                    <input type="text" name="username" id="username" placeholder="Username" required autocomplete="username">
                    <span class="input-icon">👤</span>
                </div>
                <div class="input-group">
                    <input type="password" name="password" id="password" placeholder="Password" required autocomplete="current-password">
                    <span class="input-icon">🔒</span>
                </div>
                <button type="submit" class="login-btn">LOGIN</button>
            </form>
            <?php if ($error): ?>
                <p class="login-error"><?php echo htmlspecialchars($error); ?></p>
            <?php endif; ?>
            <div class="forgot-link" style="margin-top: 18px; font-size: 0.78rem; color: #64748b; position: relative; z-index: 1;">
                <a href="#" id="forgotLink" style="color: #64748b; text-decoration: none; border-bottom: 1px dotted #475569; transition: color .15s;" onmouseover="this.style.color='#94a3b8'" onmouseout="this.style.color='#64748b'">Forgot your password?</a>
            </div>
            <div class="login-footer">Self-hosted · Yours alone · <?= htmlspecialchars(KALI_VERSION_DISPLAY, ENT_QUOTES) ?></div>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <script>
    (function() {
        const bg = document.querySelector('.login-bg');
        if (!bg) return;
        for (let i = 0; i < 40; i++) {
            const p = document.createElement('div');
            p.className = 'particle';
            p.style.left = Math.random() * 100 + '%';
            p.style.top = (60 + Math.random() * 40) + '%';
            p.style.width = p.style.height = (1 + Math.random() * 2) + 'px';
            p.style.animationDuration = (8 + Math.random() * 12) + 's';
            p.style.animationDelay = (Math.random() * 10) + 's';
            p.style.background = Math.random() > 0.7 ? '#a78bfa' : 'var(--accent)';
            bg.appendChild(p);
        }
    })();
    const u = document.getElementById('username');
    if (u && !u.value) u.focus();

    // Forgot-password handler — explains the self-hosted recovery path.
    // No email reset flow because there's no SMTP setup required for onboarding;
    // users own their machine, so terminal access is the recovery path.
    const forgotLink = document.getElementById('forgotLink');
    if (forgotLink) {
        forgotLink.addEventListener('click', function(e) {
            e.preventDefault();
            if (typeof Swal === 'undefined') {
                alert('Run ./scripts/reset-password.sh from the repo root in a terminal on this machine.');
                return;
            }
            Swal.fire({
                title: '🔑 Reset your password',
                html: `
                    <div style="text-align:left; line-height:1.7; color:#cbd5e1;">
                        <p style="margin:0 0 14px 0;">Kali runs entirely on <strong>your own machine</strong> — there's no email recovery because there's no third party. If you have terminal access to this computer, you can reset any password in under a minute.</p>

                        <div style="font-weight:600; color:#e2e8f0; margin-bottom:6px;">Open a terminal and run:</div>
                        <pre style="margin:0 0 12px 0; padding:12px 14px; background:rgba(0,0,0,0.4); border-radius:8px; font-family:'JetBrains Mono', monospace; font-size:0.82rem; color:#94a3b8; white-space:pre-wrap;">cd path/to/your/kali/repo
./scripts/reset-password.sh</pre>

                        <p style="margin:0 0 8px 0; font-size:0.85rem;">It'll show you the list of users, ask which one to reset, and prompt for a new password (typed silently). The change takes effect immediately — refresh this page and log in with the new password.</p>

                        <div style="margin-top:14px; padding:10px 12px; background:rgba(255,193,7,0.06); border:1px solid rgba(255,193,7,0.25); border-radius:6px; font-size:0.78rem; color:#fde68a;">
                            <strong>Other useful commands:</strong>
                            <ul style="margin:6px 0 0 18px; padding:0;">
                                <li><code style="background:rgba(0,0,0,0.25); padding:1px 5px; border-radius:3px;">./scripts/reset-password.sh --list</code> — show all users without changing anything</li>
                                <li><code style="background:rgba(0,0,0,0.25); padding:1px 5px; border-radius:3px;">./scripts/reset-password.sh USERNAME</code> — skip the username prompt</li>
                            </ul>
                        </div>
                    </div>
                `,
                width: 600,
                background: '#0f1220',
                color: '#cbd5e1',
                confirmButtonText: 'Got it',
                confirmButtonColor: '#00b4d8',
                customClass: {
                    popup: 'kali-swal-popup',
                    title: 'kali-swal-title',
                    htmlContainer: 'kali-swal-html',
                    confirmButton: 'kali-swal-confirm',
                },
            });
        });
    }
    </script>
</body>
</html>
