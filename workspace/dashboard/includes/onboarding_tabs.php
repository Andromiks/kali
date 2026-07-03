<?php
/**
 * onboarding_tabs.php — HTML for the 5 new Settings tabs (Wave 3).
 *
 * Included from settings.php near the end of the tab content area.
 * Reads merged config via sm_load_config() and renders per-tab forms.
 * All POST endpoints handled by includes/onboarding_actions.php.
 */
require_once __DIR__ . '/settings_manager.php';
require_once __DIR__ . '/csrf.php';

$ob_cfg     = sm_load_config();
$ob_masked  = sm_apply_mask($ob_cfg);
$ob_csrf    = csrf_token();

$_ob_search = $ob_masked['search']        ?? [];
$_ob_aip    = $ob_masked['ai_providers']  ?? [];
$_ob_msg    = $ob_masked['messaging']     ?? [];
$_ob_svc    = $ob_masked['services']      ?? [];
$_ob_sec    = $ob_masked['security']      ?? [];
?>

<!-- ==================== SEARCH & WEB TAB ==================== -->
<div id="tab-search_web" class="settings-section">
    <h2 style="margin-bottom: 8px;">🔎 Search & Web</h2>
    <p class="text-sm text-muted" style="margin-bottom: 18px;">Choose which search backend Kali uses for web search. Your default depends on what you have running locally — SearXNG is recommended for self-hosted privacy.</p>

    <div class="card mb-2" style="padding: 16px;">
        <div style="display: grid; grid-template-columns: 1fr 2fr; gap: 12px; align-items: center;">
            <label>Engine type</label>
            <select id="ob-search-engine" onchange="ob_renderSearchKeys()">
                <option value="searxng"   <?= ($_ob_search['engine_type'] ?? '') === 'searxng'   ? 'selected' : '' ?>>SearXNG (self-hosted)</option>
                <option value="brave"     <?= ($_ob_search['engine_type'] ?? '') === 'brave'     ? 'selected' : '' ?>>Brave Search API</option>
                <option value="duckduckgo"<?= ($_ob_search['engine_type'] ?? '') === 'duckduckgo'? 'selected' : '' ?>>DuckDuckGo (anonymous, no key)</option>
                <option value="google_cse"<?= ($_ob_search['engine_type'] ?? '') === 'google_cse'? 'selected' : '' ?>>Google CSE (custom search)</option>
            </select>

            <label>Base URL</label>
            <input type="text" id="ob-search-base-url" value="<?= htmlspecialchars($_ob_search['base_url'] ?? '') ?>" placeholder="http://127.0.0.1:8888">

            <div id="ob-search-keys-wrap" style="display: contents;"></div>
        </div>

        <div style="margin-top: 14px; display: flex; gap: 8px; align-items: center;">
            <button class="btn btn-primary" onclick="ob_saveSearch()">💾 Save & Test</button>
            <span id="ob-search-result" class="ob-validator-result"></span>
        </div>
    </div>
</div>

<!-- ==================== AI PROVIDERS TAB ==================== -->
<div id="tab-ai_providers" class="settings-section">
    <h2 style="margin-bottom: 8px;">🤖 AI Providers</h2>
    <p class="text-sm text-muted" style="margin-bottom: 18px;">Configure each AI provider. Click <strong>Save & Validate</strong> on a row to test the credential and persist the change. Required fields are marked with <span style="color: var(--accent);">*</span>.</p>

    <?php
    // One-shot welcome banner shown right after the user finishes the setup wizard,
    // so they know why they landed here and not on the dashboard home.
    $_post_setup_first_visit = false;
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['post_setup_show_banner'] ?? false)) {
        $_post_setup_first_visit = true;
        unset($_SESSION['post_setup_show_banner']);
    }
    ?>
    <?php if ($_post_setup_first_visit): ?>
    <div class="card mb-2" style="
        padding: 16px 18px; margin-bottom: 16px;
        background: linear-gradient(135deg, rgba(167,139,250,0.08), rgba(0,212,255,0.06));
        border: 1px solid rgba(167,139,250,0.25);
        border-radius: 12px;
        position: relative;
    ">
        <div style="display:flex; align-items:flex-start; gap:14px;">
            <div style="font-size:1.5rem; line-height:1; flex-shrink:0;">🎉</div>
            <div style="flex:1;">
                <strong style="color:#e2e8f0; font-size:1rem; display:block; margin-bottom:4px;">You're set up. One last step.</strong>
                <p style="margin:0 0 8px; color:#94a3b8; font-size:0.88rem; line-height:1.5;">
                    Drop in your AI provider keys here. For <strong style="color:#a78bfa;">Ollama Cloud</strong> models (the <code>:cloud</code> ones — easiest, no GPU needed), paste your key from
                    <a href="https://ollama.com/settings/keys" target="_blank" rel="noopener" style="color:#00d4ff;">ollama.com/settings/keys ↗</a> into the <strong>Cloud key</strong> field below. Then hit Save & Validate.
                </p>
                <p style="margin:0; color:#64748b; font-size:0.82rem;">
                    Already running Ollama locally with downloaded models? You can skip this and just go to <a href="kali_home.php" style="color:#00d4ff;">the dashboard</a>.
                </p>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php
    $_provider_labels = [
        'ollama_local'             => ['🦙 Ollama (local)',          false, true],   // 3rd: cloud-auth?
        'ollama_host'              => ['🦙 Ollama (host PC)',        false, true],
        'openai'                   => ['💠 OpenAI',                   true,  false],
        'anthropic'                => ['🌀 Anthropic',                true,  false],
        'openrouter'               => ['🔀 OpenRouter',               true,  false],
        'custom_openai_compatible' => ['🛠️ Custom (OpenAI-compatible)', true,  false],
    ];
    foreach ($_provider_labels as $pid => [$label, $needs_key, $supports_cloud_auth]):
        $p_cfg = $_ob_aip[$pid] ?? ['enabled' => false, 'base_url' => ''];
    ?>
    <div class="card mb-2" style="padding: 14px; margin-bottom: 10px;" data-provider="<?= $pid ?>">
        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px;">
            <strong style="font-size: 1rem;"><?= $label ?></strong>
            <label style="display: flex; align-items: center; gap: 6px;">
                <input type="checkbox" class="ob-prov-enabled" <?= !empty($p_cfg['enabled']) ? 'checked' : '' ?>>
                <span style="font-size: 0.85rem;">Enabled</span>
            </label>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 3fr; gap: 8px 12px; align-items: center;">
            <label style="font-size: 0.85rem;">Base URL <?= $needs_key ? '<span style="color: var(--accent);">*</span>' : '' ?></label>
            <input type="text" class="ob-prov-base-url" value="<?= htmlspecialchars($p_cfg['base_url'] ?? '') ?>" placeholder="https://api.example.com/v1">

            <?php if ($needs_key): ?>
            <label style="font-size: 0.85rem;">API key <span style="color: var(--accent);">*</span></label>
            <input type="text" class="ob-prov-api-key" value="<?= htmlspecialchars($p_cfg['api_key'] ?? '') ?>" placeholder="(unchanged if blank)">
            <?php endif; ?>

            <?php if ($supports_cloud_auth): ?>
            <label style="font-size: 0.85rem;">
                Cloud key
                <span style="display: block; font-size: 0.7rem; color: var(--text-muted, #94a3b8); font-weight: 400; margin-top: 2px;">optional · for <code>:cloud</code> models</span>
            </label>
            <div>
                <input type="text" class="ob-prov-cloud-key" value="<?= !empty($p_cfg['cloud_key_set']) ? '••••••••••••••••' : '' ?>" placeholder="Paste Ollama Cloud API key here" style="width: 100%;">
                <div style="font-size: 0.75rem; color: var(--text-muted, #94a3b8); margin-top: 6px; line-height: 1.5;">
                    Need one? Sign in at <a href="https://ollama.com/signin" target="_blank" rel="noopener" style="color: #00d4ff;">ollama.com/signin ↗</a> and create one under <a href="https://ollama.com/settings/keys" target="_blank" rel="noopener" style="color: #00d4ff;">ollama.com/settings/keys ↗</a> (the <strong>API keys</strong> section, not Device keys).
                    <br>Required only for models tagged <code>:cloud</code>. Kali sends those requests directly to <code>ollama.com</code> with this key — your local Ollama daemon is not involved.
                </div>
            </div>
            <?php endif; ?>
        </div>

        <div style="margin-top: 12px; display: flex; gap: 8px; align-items: center;">
            <button class="btn btn-primary" onclick="ob_saveProvider(this)" data-provider="<?= $pid ?>">💾 Save & Validate</button>
            <span class="ob-prov-result ob-validator-result"></span>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<!-- ==================== MESSAGING TAB ==================== -->
<div id="tab-messaging" class="settings-section">
    <h2 style="margin-bottom: 8px;">💬 Messaging Channels</h2>
    <p class="text-sm text-muted" style="margin-bottom: 18px;">Configure how Kali reaches you when she needs to. Telegram is the most plug-and-play; WhatsApp requires a Business API account; Signal needs <code>signal-cli</code> already registered.</p>

    <!-- Telegram -->
    <?php $tg = $_ob_msg['telegram'] ?? []; ?>
    <div class="card mb-2" style="padding: 14px; margin-bottom: 10px;">
        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px;">
            <strong>📨 Telegram</strong>
            <label style="display: flex; align-items: center; gap: 6px;">
                <input type="checkbox" id="ob-tg-enabled" <?= !empty($tg['enabled']) ? 'checked' : '' ?>>
                <span style="font-size: 0.85rem;">Enabled</span>
            </label>
        </div>

        <p style="margin: 0 0 12px 0; font-size: 0.85rem; color: var(--text-muted, #94a3b8); line-height: 1.55;">
            Want Kali to message you on Telegram? You'll need two things: a <strong>bot token</strong> (from Telegram itself) and a <strong>chat ID</strong> (your personal chat with that bot). Takes about 2 minutes &mdash; the guide below walks you through it.
        </p>

        <div style="display: grid; grid-template-columns: 1fr 3fr; gap: 8px 12px; align-items: center;">
            <label>Bot token <span style="color: var(--accent);">*</span></label>
            <input type="text" id="ob-tg-bot-token" value="<?= htmlspecialchars($tg['bot_token'] ?? '') ?>" placeholder="paste the long token from @BotFather">
            <label>Chat ID <span style="color: var(--accent);">*</span></label>
            <input type="text" id="ob-tg-chat-id" value="<?= htmlspecialchars($tg['chat_id'] ?? '') ?>" placeholder="the number you found in /getUpdates">
        </div>
        <div style="margin-top: 12px; display: flex; gap: 8px; align-items: center;">
            <button class="btn btn-primary" onclick="ob_saveChannel('telegram')">💾 Save & Validate</button>
            <span id="ob-tg-result" class="ob-validator-result"></span>
        </div>

        <details style="margin-top: 14px; font-size: 0.86rem;">
            <summary style="cursor: pointer; color: #00d4ff; font-weight: 600; outline: none; user-select: none; padding: 6px 0;">
                📖 Show me how to set this up (step by step)
            </summary>
            <div style="margin-top: 10px; padding: 14px 16px; background: rgba(0,212,255,0.04); border: 1px solid rgba(0,212,255,0.18); border-radius: 8px; line-height: 1.7; color: #cbd5e1;">

                <div style="margin-bottom: 16px;">
                    <div style="font-size: 0.95rem; font-weight: 600; color: #e2e8f0; margin-bottom: 6px;">
                        🟦 Step 1 &mdash; Make a Telegram bot
                    </div>
                    <div style="padding-left: 8px; border-left: 2px solid rgba(0,212,255,0.3); padding-top: 4px; padding-bottom: 4px;">
                        <p style="margin: 0 0 6px 0;">In Telegram, search for <a href="https://t.me/BotFather" target="_blank" rel="noopener" style="color: #00d4ff; font-weight: 600;">@BotFather ↗</a> and tap <strong>Start</strong>.</p>
                        <p style="margin: 0 0 6px 0;">Send the message <code style="background: rgba(255,255,255,0.06); padding: 2px 6px; border-radius: 4px;">/newbot</code></p>
                        <p style="margin: 0 0 6px 0;">It'll ask for two things:</p>
                        <ol style="margin: 0 0 0 20px; padding: 0;">
                            <li>A <strong>name</strong> for the bot &mdash; whatever you want, e.g. <em>"My Kali"</em></li>
                            <li>A <strong>username</strong> &mdash; must end in <code style="background: rgba(255,255,255,0.06); padding: 1px 5px; border-radius: 4px;">bot</code>, e.g. <code style="background: rgba(255,255,255,0.06); padding: 1px 5px; border-radius: 4px;">my_kali_bot</code></li>
                        </ol>
                        <p style="margin: 8px 0 0 0;">BotFather replies with a long token that looks like:</p>
                        <p style="margin: 4px 0 0 0; font-family: 'JetBrains Mono', monospace; font-size: 0.78rem; background: rgba(0,0,0,0.3); padding: 6px 10px; border-radius: 4px; word-break: break-all; color: #94a3b8;">
                            123456789:ABC-DEF1234ghIkl-zyx57W2v1u123ew11
                        </p>
                        <p style="margin: 6px 0 0 0;"><strong style="color: #3dd88e;">→ Copy it into the "Bot token" field above.</strong></p>
                    </div>
                </div>

                <div style="margin-bottom: 16px;">
                    <div style="font-size: 0.95rem; font-weight: 600; color: #e2e8f0; margin-bottom: 6px;">
                        🟦 Step 2 &mdash; Find your Chat ID
                    </div>
                    <div style="padding-left: 8px; border-left: 2px solid rgba(0,212,255,0.3); padding-top: 4px; padding-bottom: 4px;">
                        <p style="margin: 0 0 6px 0;">Search Telegram for the bot you just made, open it, and tap <strong>Start</strong> (or send any message like <em>"hi"</em>).</p>
                        <p style="margin: 0 0 6px 0;">In a new browser tab, paste this URL &mdash; <strong>swap in your token</strong>:</p>
                        <p style="margin: 4px 0 0 0; font-family: 'JetBrains Mono', monospace; font-size: 0.78rem; background: rgba(0,0,0,0.3); padding: 6px 10px; border-radius: 4px; word-break: break-all; color: #94a3b8;">
                            https://api.telegram.org/bot<span style="color: #fbbf24;">YOUR_TOKEN</span>/getUpdates
                        </p>
                        <p style="margin: 8px 0 0 0;">You'll see a JSON response. Look for a number after <code>"chat":{"id":</code> &mdash; it'll be a 9 or 10 digit number:</p>
                        <p style="margin: 4px 0 0 0; font-family: 'JetBrains Mono', monospace; font-size: 0.78rem; background: rgba(0,0,0,0.3); padding: 6px 10px; border-radius: 4px; color: #94a3b8;">
                            "chat":{"id":<span style="color: #3dd88e; font-weight: 600;">987654321</span>,"first_name":...
                        </p>
                        <p style="margin: 6px 0 0 0;"><strong style="color: #3dd88e;">→ Copy that number into the "Chat ID" field above.</strong></p>
                        <p style="margin: 8px 0 0 0; font-size: 0.78rem; color: #94a3b8;">
                            <strong>If you see <code>"result":[]</code> (empty)</strong>: you didn't message the bot yet. Send it any message in Telegram, then refresh the URL.
                        </p>
                    </div>
                </div>

                <div style="margin-bottom: 8px;">
                    <div style="font-size: 0.95rem; font-weight: 600; color: #e2e8f0; margin-bottom: 6px;">
                        🟦 Step 3 &mdash; Save and test
                    </div>
                    <div style="padding-left: 8px; border-left: 2px solid rgba(0,212,255,0.3); padding-top: 4px; padding-bottom: 4px;">
                        <p style="margin: 0 0 6px 0;">Tick the <strong>Enabled</strong> box at the top of this card.</p>
                        <p style="margin: 0 0 6px 0;">Click <strong>💾 Save &amp; Validate</strong>.</p>
                        <p style="margin: 0;">A green <strong>✓</strong> means Kali successfully reached Telegram. Now she can message you when she has something to share &mdash; security alerts, reminders, completed tasks, all of it.</p>
                    </div>
                </div>

                <div style="margin-top: 14px; padding: 10px 12px; background: rgba(255,193,7,0.06); border: 1px solid rgba(255,193,7,0.25); border-radius: 6px; font-size: 0.8rem; color: #fde68a; line-height: 1.55;">
                    <strong>🔒 Keep your bot token private.</strong> Anyone with it can send messages as your bot. Kali stores it in <code style="background: rgba(0,0,0,0.25); padding: 1px 5px; border-radius: 3px;">secrets.json</code> with mode 0600 and the file is gitignored, so it never gets committed by accident.
                </div>
            </div>
        </details>
    </div>

    <!-- WhatsApp -->
    <?php $wa = $_ob_msg['whatsapp'] ?? []; ?>
    <div class="card mb-2" style="padding: 14px; margin-bottom: 10px;">
        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px;">
            <strong>📱 WhatsApp Business</strong>
            <label style="display: flex; align-items: center; gap: 6px;">
                <input type="checkbox" id="ob-wa-enabled" <?= !empty($wa['enabled']) ? 'checked' : '' ?>>
                <span style="font-size: 0.85rem;">Enabled</span>
            </label>
        </div>

        <p style="margin: 0 0 12px 0; font-size: 0.85rem; color: var(--text-muted, #94a3b8); line-height: 1.55;">
            WhatsApp needs a <strong>Business API account</strong> (free for testing) through Meta. More work than Telegram, but if WhatsApp is your daily driver this is worth it. Skip if unsure.
        </p>

        <div style="display: grid; grid-template-columns: 1fr 3fr; gap: 8px 12px; align-items: center;">
            <label>Access token <span style="color: var(--accent);">*</span></label>
            <input type="text" id="ob-wa-access-token" value="<?= htmlspecialchars($wa['access_token'] ?? '') ?>" placeholder="EAA... (from Meta dashboard)">
            <label>Phone number ID <span style="color: var(--accent);">*</span></label>
            <input type="text" id="ob-wa-phone-id" value="<?= htmlspecialchars($wa['phone_number_id'] ?? '') ?>" placeholder="from Meta Business app">
            <label>Phone number <span style="color: var(--accent);">*</span></label>
            <input type="text" id="ob-wa-phone" value="<?= htmlspecialchars($wa['phone_number'] ?? '') ?>" placeholder="+15551234567">
        </div>
        <div style="margin-top: 12px; display: flex; gap: 8px; align-items: center;">
            <button class="btn btn-primary" onclick="ob_saveChannel('whatsapp')">💾 Save & Validate</button>
            <span id="ob-wa-result" class="ob-validator-result"></span>
        </div>

        <details style="margin-top: 14px; font-size: 0.86rem;">
            <summary style="cursor: pointer; color: #00d4ff; font-weight: 600; outline: none; user-select: none; padding: 6px 0;">
                📖 Show me how to set this up (10 minutes, step by step)
            </summary>
            <div style="margin-top: 10px; padding: 14px 16px; background: rgba(0,212,255,0.04); border: 1px solid rgba(0,212,255,0.18); border-radius: 8px; line-height: 1.7; color: #cbd5e1;">
                <p style="margin: 0 0 12px 0;">WhatsApp uses Meta's <strong>WhatsApp Business Platform</strong>. Free for testing, but requires a Facebook account and more setup than Telegram. If you don't already use WhatsApp daily, just leave this disabled &mdash; Telegram is the easier path.</p>

                <div style="margin-bottom: 16px;">
                    <div style="font-size: 0.95rem; font-weight: 600; color: #e2e8f0; margin-bottom: 6px;">
                        🟦 Step 1 &mdash; Create a Meta developer account
                    </div>
                    <div style="padding-left: 8px; border-left: 2px solid rgba(0,212,255,0.3); padding-top: 4px; padding-bottom: 4px;">
                        <p style="margin: 0;">Go to <a href="https://developers.facebook.com/" target="_blank" rel="noopener" style="color: #00d4ff; font-weight: 600;">developers.facebook.com ↗</a> and sign in with your Facebook account. If you've never registered as a developer, accept the terms.</p>
                    </div>
                </div>

                <div style="margin-bottom: 16px;">
                    <div style="font-size: 0.95rem; font-weight: 600; color: #e2e8f0; margin-bottom: 6px;">
                        🟦 Step 2 &mdash; Create a Business app
                    </div>
                    <div style="padding-left: 8px; border-left: 2px solid rgba(0,212,255,0.3); padding-top: 4px; padding-bottom: 4px;">
                        <p style="margin: 0 0 6px 0;">Go to <a href="https://developers.facebook.com/apps/" target="_blank" rel="noopener" style="color: #00d4ff;">My Apps ↗</a> and click <strong>Create App</strong>.</p>
                        <ol style="margin: 0 0 0 20px; padding: 0;">
                            <li>App type: <strong>Business</strong></li>
                            <li>Name: anything (e.g. <em>"Kali Notifications"</em>)</li>
                            <li>Contact email: your email</li>
                        </ol>
                    </div>
                </div>

                <div style="margin-bottom: 16px;">
                    <div style="font-size: 0.95rem; font-weight: 600; color: #e2e8f0; margin-bottom: 6px;">
                        🟦 Step 3 &mdash; Add the WhatsApp product
                    </div>
                    <div style="padding-left: 8px; border-left: 2px solid rgba(0,212,255,0.3); padding-top: 4px; padding-bottom: 4px;">
                        <p style="margin: 0 0 6px 0;">On your app's dashboard, find <strong>WhatsApp</strong> in the products list and click <strong>Set up</strong>.</p>
                        <p style="margin: 0;">Meta provisions a test phone number for you automatically. You'll land on the <strong>API Setup</strong> screen.</p>
                    </div>
                </div>

                <div style="margin-bottom: 16px;">
                    <div style="font-size: 0.95rem; font-weight: 600; color: #e2e8f0; margin-bottom: 6px;">
                        🟦 Step 4 &mdash; Copy three values
                    </div>
                    <div style="padding-left: 8px; border-left: 2px solid rgba(0,212,255,0.3); padding-top: 4px; padding-bottom: 4px;">
                        <p style="margin: 0 0 6px 0;">The API Setup screen shows everything you need:</p>
                        <ol style="margin: 0 0 0 20px; padding: 0;">
                            <li><strong>Temporary access token</strong> &mdash; long string starting with <code style="background: rgba(255,255,255,0.06); padding: 1px 5px; border-radius: 4px;">EAA...</code></li>
                            <li><strong>Phone number ID</strong> &mdash; the long numeric ID for the test number Meta gave you (NOT the phone number itself)</li>
                            <li><strong>From</strong> &mdash; the actual phone number with country code (e.g. <code style="background: rgba(255,255,255,0.06); padding: 1px 5px; border-radius: 4px;">+15551234567</code>)</li>
                        </ol>
                        <p style="margin: 6px 0 0 0;"><strong style="color: #3dd88e;">→ Paste each into the matching field above.</strong></p>
                    </div>
                </div>

                <div style="margin-bottom: 16px;">
                    <div style="font-size: 0.95rem; font-weight: 600; color: #e2e8f0; margin-bottom: 6px;">
                        🟦 Step 5 &mdash; Add your real phone as a test recipient
                    </div>
                    <div style="padding-left: 8px; border-left: 2px solid rgba(0,212,255,0.3); padding-top: 4px; padding-bottom: 4px;">
                        <p style="margin: 0 0 6px 0;">Meta only delivers messages to <strong>verified test numbers</strong> while you're using a temporary token.</p>
                        <p style="margin: 0 0 6px 0;">On the API Setup page, find <strong>To</strong> &rarr; <strong>Manage phone number list</strong> &rarr; add your real phone number &rarr; verify with the SMS code Meta sends you.</p>
                        <p style="margin: 0; font-size: 0.78rem; color: #94a3b8;">Without this step, Kali can send the message but you'll never receive it.</p>
                    </div>
                </div>

                <div style="margin-bottom: 8px;">
                    <div style="font-size: 0.95rem; font-weight: 600; color: #e2e8f0; margin-bottom: 6px;">
                        🟦 Step 6 &mdash; Save &amp; validate
                    </div>
                    <div style="padding-left: 8px; border-left: 2px solid rgba(0,212,255,0.3); padding-top: 4px; padding-bottom: 4px;">
                        <p style="margin: 0;">Tick <strong>Enabled</strong> at the top, click <strong>💾 Save &amp; Validate</strong>. Kali validates the token by hitting Meta's Graph API. Green ✓ means you're connected.</p>
                    </div>
                </div>

                <div style="margin-top: 14px; padding: 10px 12px; background: rgba(255,193,7,0.06); border: 1px solid rgba(255,193,7,0.25); border-radius: 6px; font-size: 0.8rem; color: #fde68a; line-height: 1.55;">
                    ⚠️ <strong>The temporary access token expires after 24 hours.</strong> For permanent use, create a <strong>System User</strong> in Business Settings → <strong>Generate token</strong> with <code style="background: rgba(0,0,0,0.25); padding: 1px 5px; border-radius: 3px;">whatsapp_business_messaging</code> permission. That token doesn't expire. Worth doing once you confirm Kali can reach you.
                </div>
            </div>
        </details>
    </div>

    <!-- Signal -->
    <?php $sg = $_ob_msg['signal'] ?? []; ?>
    <div class="card mb-2" style="padding: 14px; margin-bottom: 10px;">
        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px;">
            <strong>📲 Signal (signal-cli)</strong>
            <label style="display: flex; align-items: center; gap: 6px;">
                <input type="checkbox" id="ob-sg-enabled" <?= !empty($sg['enabled']) ? 'checked' : '' ?>>
                <span style="font-size: 0.85rem;">Enabled</span>
            </label>
        </div>

        <p style="margin: 0 0 12px 0; font-size: 0.85rem; color: var(--text-muted, #94a3b8); line-height: 1.55;">
            Signal works through <code>signal-cli</code> &mdash; a command-line tool that needs to be installed and registered with your phone number first. Most private of the three options.
        </p>

        <div style="display: grid; grid-template-columns: 1fr 3fr; gap: 8px 12px; align-items: center;">
            <label>Phone number <span style="color: var(--accent);">*</span></label>
            <input type="text" id="ob-sg-phone" value="<?= htmlspecialchars($sg['phone_number'] ?? '') ?>" placeholder="+15551234567">
            <label>signal-cli path <span style="color: var(--accent);">*</span></label>
            <input type="text" id="ob-sg-cli-path" value="<?= htmlspecialchars($sg['cli_path'] ?? '/usr/local/bin/signal-cli') ?>" placeholder="/usr/local/bin/signal-cli">
        </div>
        <div style="margin-top: 12px; display: flex; gap: 8px; align-items: center;">
            <button class="btn btn-primary" onclick="ob_saveChannel('signal')">💾 Save & Validate</button>
            <span id="ob-sg-result" class="ob-validator-result"></span>
        </div>

        <details style="margin-top: 14px; font-size: 0.86rem;">
            <summary style="cursor: pointer; color: #00d4ff; font-weight: 600; outline: none; user-select: none; padding: 6px 0;">
                📖 Show me how to set this up (5 minutes, step by step)
            </summary>
            <div style="margin-top: 10px; padding: 14px 16px; background: rgba(0,212,255,0.04); border: 1px solid rgba(0,212,255,0.18); border-radius: 8px; line-height: 1.7; color: #cbd5e1;">
                <p style="margin: 0 0 12px 0;">Signal uses <strong>signal-cli</strong> &mdash; a command-line tool that runs on your machine and registers itself as a Signal device. Most private of the three options, but requires a few terminal commands.</p>

                <div style="margin-bottom: 16px;">
                    <div style="font-size: 0.95rem; font-weight: 600; color: #e2e8f0; margin-bottom: 6px;">
                        🟦 Step 1 &mdash; Install signal-cli
                    </div>
                    <div style="padding-left: 8px; border-left: 2px solid rgba(0,212,255,0.3); padding-top: 4px; padding-bottom: 4px;">
                        <p style="margin: 0 0 6px 0;">Download the latest release from <a href="https://github.com/AsamK/signal-cli/releases" target="_blank" rel="noopener" style="color: #00d4ff; font-weight: 600;">github.com/AsamK/signal-cli/releases ↗</a> (the <code style="background: rgba(255,255,255,0.06); padding: 1px 5px; border-radius: 4px;">signal-cli-X.Y.Z.tar.gz</code> file).</p>
                        <p style="margin: 0 0 4px 0;">Extract and put the binary in your PATH:</p>
                        <pre style="margin: 4px 0 6px 0; padding: 8px 10px; background: rgba(0,0,0,0.3); border-radius: 4px; font-family: 'JetBrains Mono', monospace; font-size: 0.78rem; color: #94a3b8; white-space: pre-wrap; word-break: break-all;">tar -xzf signal-cli-*.tar.gz
sudo mv signal-cli-*/bin/signal-cli /usr/local/bin/
sudo mv signal-cli-*/lib /usr/local/lib/signal-cli</pre>
                        <p style="margin: 0 0 4px 0;">Verify it's installed:</p>
                        <pre style="margin: 4px 0 0 0; padding: 8px 10px; background: rgba(0,0,0,0.3); border-radius: 4px; font-family: 'JetBrains Mono', monospace; font-size: 0.78rem; color: #94a3b8;">signal-cli --version</pre>
                        <p style="margin: 6px 0 0 0;"><strong style="color: #3dd88e;">→ Should print a version number like <code>0.13.x</code>.</strong></p>
                        <p style="margin: 8px 0 0 0; font-size: 0.78rem; color: #94a3b8;">
                            <strong>Need Java?</strong> signal-cli needs Java 17+. Install with <code style="background: rgba(255,255,255,0.06); padding: 1px 5px; border-radius: 4px;">sudo apt install openjdk-17-jre-headless</code> on Debian/Kali, or <code style="background: rgba(255,255,255,0.06); padding: 1px 5px; border-radius: 4px;">brew install openjdk@17</code> on macOS.
                        </p>
                    </div>
                </div>

                <div style="margin-bottom: 16px;">
                    <div style="font-size: 0.95rem; font-weight: 600; color: #e2e8f0; margin-bottom: 6px;">
                        🟦 Step 2 &mdash; Register your phone number
                    </div>
                    <div style="padding-left: 8px; border-left: 2px solid rgba(0,212,255,0.3); padding-top: 4px; padding-bottom: 4px;">
                        <p style="margin: 0 0 6px 0;">Pick a phone number Kali will use. <strong>It must be different from the one on your main Signal app</strong> (Signal allows only one primary device per number &mdash; see the warning below for workarounds).</p>
                        <p style="margin: 0 0 4px 0;">From your terminal:</p>
                        <pre style="margin: 4px 0 6px 0; padding: 8px 10px; background: rgba(0,0,0,0.3); border-radius: 4px; font-family: 'JetBrains Mono', monospace; font-size: 0.78rem; color: #94a3b8;">signal-cli -u <span style="color: #fbbf24;">+15551234567</span> register</pre>
                        <p style="margin: 0 0 4px 0;">Signal sends a verification code via SMS or voice call. Enter it with:</p>
                        <pre style="margin: 4px 0 0 0; padding: 8px 10px; background: rgba(0,0,0,0.3); border-radius: 4px; font-family: 'JetBrains Mono', monospace; font-size: 0.78rem; color: #94a3b8;">signal-cli -u <span style="color: #fbbf24;">+15551234567</span> verify <span style="color: #fbbf24;">123456</span></pre>
                        <p style="margin: 8px 0 0 0; font-size: 0.78rem; color: #94a3b8;">
                            <strong>Captcha required?</strong> If Signal asks for a captcha, open <a href="https://signalcaptchas.org/registration/generate" target="_blank" rel="noopener" style="color: #00d4ff;">signalcaptchas.org/registration/generate ↗</a>, solve it, copy the resulting URL token, and pass it: <code style="background: rgba(255,255,255,0.06); padding: 1px 5px; border-radius: 4px;">signal-cli -u +YOUR_NUMBER register --captcha YOUR_TOKEN</code>
                        </p>
                    </div>
                </div>

                <div style="margin-bottom: 16px;">
                    <div style="font-size: 0.95rem; font-weight: 600; color: #e2e8f0; margin-bottom: 6px;">
                        🟦 Step 3 &mdash; Test it works
                    </div>
                    <div style="padding-left: 8px; border-left: 2px solid rgba(0,212,255,0.3); padding-top: 4px; padding-bottom: 4px;">
                        <p style="margin: 0 0 4px 0;">Send yourself a test message:</p>
                        <pre style="margin: 4px 0 0 0; padding: 8px 10px; background: rgba(0,0,0,0.3); border-radius: 4px; font-family: 'JetBrains Mono', monospace; font-size: 0.78rem; color: #94a3b8; white-space: pre-wrap; word-break: break-all;">signal-cli -u <span style="color: #fbbf24;">+15551234567</span> send -m "Hello from Kali" <span style="color: #fbbf24;">+15559876543</span></pre>
                        <p style="margin: 6px 0 0 0;"><strong style="color: #3dd88e;">→ If your other phone gets the message, you're live.</strong></p>
                    </div>
                </div>

                <div style="margin-bottom: 8px;">
                    <div style="font-size: 0.95rem; font-weight: 600; color: #e2e8f0; margin-bottom: 6px;">
                        🟦 Step 4 &mdash; Fill in the fields above
                    </div>
                    <div style="padding-left: 8px; border-left: 2px solid rgba(0,212,255,0.3); padding-top: 4px; padding-bottom: 4px;">
                        <p style="margin: 0 0 6px 0;">Use the same phone number you just registered, and the path <code style="background: rgba(255,255,255,0.06); padding: 1px 5px; border-radius: 4px;">/usr/local/bin/signal-cli</code> (or wherever you installed it).</p>
                        <p style="margin: 0;">Tick <strong>Enabled</strong>, click <strong>💾 Save &amp; Validate</strong>. Kali runs <code style="background: rgba(255,255,255,0.06); padding: 1px 5px; border-radius: 4px;">signal-cli --version</code> to confirm it can reach the binary.</p>
                    </div>
                </div>

                <div style="margin-top: 14px; padding: 10px 12px; background: rgba(255,193,7,0.06); border: 1px solid rgba(255,193,7,0.25); border-radius: 6px; font-size: 0.8rem; color: #fde68a; line-height: 1.55;">
                    ⚠️ <strong>Signal limits one primary device per phone number.</strong> If your daily-driver Signal app is on that number, registering signal-cli will kick the app off. Two ways around it:
                    <ul style="margin: 6px 0 0 20px; padding: 0;">
                        <li><strong>Use a separate number</strong> (Google Voice, Twilio, secondary SIM) &mdash; cleanest option.</li>
                        <li><strong>Link signal-cli as a secondary device</strong> instead of registering &mdash; your phone stays the primary. Run <code style="background: rgba(0,0,0,0.25); padding: 1px 5px; border-radius: 3px;">signal-cli link -n "kali"</code> and scan the QR code with your phone's Signal app (Settings → Linked devices).</li>
                    </ul>
                </div>
            </div>
        </details>
    </div>
</div>

<!-- ==================== SERVICES TAB ==================== -->
<div id="tab-services" class="settings-section">
    <h2 style="margin-bottom: 8px;">⚙️ External Services</h2>
    <p class="text-sm text-muted" style="margin-bottom: 18px;">Endpoints for the supporting services Kali uses. Test each one to confirm it's reachable from your install.</p>

    <?php
    $_simple_services = [
        ['searxng',      '🔎 SearXNG',          'http://127.0.0.1:8888'],
        ['comfyui',      '🎨 ComfyUI',          'http://127.0.0.1:8188'],
        ['whisper_asr',  '🎤 Whisper ASR',      'http://127.0.0.1:6000'],
        ['piper_tts',    '🔊 Piper TTS',        'http://127.0.0.1:5500'],
    ];
    foreach ($_simple_services as [$sid, $label, $placeholder]):
        $sc = $_ob_svc[$sid] ?? [];
    ?>
    <div class="card mb-2" style="padding: 14px; margin-bottom: 10px;">
        <strong><?= $label ?></strong>
        <div style="display: grid; grid-template-columns: 1fr 3fr; gap: 8px 12px; align-items: center; margin-top: 10px;">
            <label>Base URL</label>
            <input type="text" id="ob-svc-<?= $sid ?>-base-url" value="<?= htmlspecialchars($sc['base_url'] ?? '') ?>" placeholder="<?= $placeholder ?>">
        </div>
        <div style="margin-top: 12px; display: flex; gap: 8px; align-items: center;">
            <button class="btn btn-primary" onclick="ob_saveService('<?= $sid ?>')">💾 Save & Test</button>
            <span id="ob-svc-<?= $sid ?>-result" class="ob-validator-result"></span>
        </div>
    </div>
    <?php endforeach; ?>

    <!-- Embeddings -->
    <?php $emb = $_ob_svc['embeddings'] ?? []; ?>
    <div class="card mb-2" style="padding: 14px; margin-bottom: 10px;">
        <strong>🧠 Embeddings (Ollama)</strong>
        <div style="display: grid; grid-template-columns: 1fr 3fr; gap: 8px 12px; align-items: center; margin-top: 10px;">
            <label>Base URL</label>
            <input type="text" id="ob-svc-embeddings-base-url" value="<?= htmlspecialchars($emb['base_url'] ?? '') ?>" placeholder="http://127.0.0.1:11434">
            <label>Model</label>
            <input type="text" id="ob-svc-embeddings-model" value="<?= htmlspecialchars($emb['model'] ?? '') ?>" placeholder="qwen3-embedding:8b">
        </div>
        <div style="margin-top: 12px; display: flex; gap: 8px; align-items: center;">
            <button class="btn btn-primary" onclick="ob_saveService('embeddings')">💾 Save & Test</button>
            <span id="ob-svc-embeddings-result" class="ob-validator-result"></span>
        </div>
    </div>

    <!-- Agent browser -->
    <?php $ab = $_ob_svc['agent_browser'] ?? []; ?>
    <div class="card mb-2" style="padding: 14px; margin-bottom: 10px;">
        <strong>🌐 agent-browser (binary)</strong>
        <div style="display: grid; grid-template-columns: 1fr 3fr; gap: 8px 12px; align-items: center; margin-top: 10px;">
            <label>Binary path</label>
            <input type="text" id="ob-svc-agent_browser-binary-path" value="<?= htmlspecialchars($ab['binary_path'] ?? '') ?>" placeholder="/usr/local/bin/agent-browser">
        </div>
        <div style="margin-top: 12px; display: flex; gap: 8px; align-items: center;">
            <button class="btn btn-primary" onclick="ob_saveService('agent_browser')">💾 Save & Test</button>
            <span id="ob-svc-agent_browser-result" class="ob-validator-result"></span>
        </div>
    </div>

    <!-- IMAP -->
    <?php $im = $_ob_svc['imap'] ?? []; ?>
    <div class="card mb-2" style="padding: 14px; margin-bottom: 10px;">
        <strong>📥 IMAP</strong>
        <div style="display: grid; grid-template-columns: 1fr 3fr; gap: 8px 12px; align-items: center; margin-top: 10px;">
            <label>Host</label>
            <input type="text" id="ob-svc-imap-host" value="<?= htmlspecialchars($im['host'] ?? '') ?>" placeholder="imap.example.com">
            <label>Port</label>
            <input type="number" id="ob-svc-imap-port" value="<?= htmlspecialchars((string)($im['port'] ?? 993)) ?>">
            <label>Encryption</label>
            <select id="ob-svc-imap-encryption">
                <option value="ssl"      <?= ($im['encryption'] ?? '') === 'ssl'      ? 'selected' : '' ?>>SSL/TLS</option>
                <option value="starttls" <?= ($im['encryption'] ?? '') === 'starttls' ? 'selected' : '' ?>>STARTTLS</option>
                <option value="none"     <?= ($im['encryption'] ?? '') === 'none'     ? 'selected' : '' ?>>None</option>
            </select>
            <label>Username</label>
            <input type="text" id="ob-svc-imap-username" value="<?= htmlspecialchars($im['username'] ?? '') ?>">
            <label>Password</label>
            <input type="password" id="ob-svc-imap-password" value="<?= htmlspecialchars($im['password'] ?? '') ?>" placeholder="(unchanged if blank)">
        </div>
        <div style="margin-top: 12px; display: flex; gap: 8px; align-items: center;">
            <button class="btn btn-primary" onclick="ob_saveService('imap')">💾 Save & Test</button>
            <span id="ob-svc-imap-result" class="ob-validator-result"></span>
        </div>
    </div>

    <!-- SMTP -->
    <?php $sm = $_ob_svc['smtp'] ?? []; ?>
    <div class="card mb-2" style="padding: 14px; margin-bottom: 10px;">
        <strong>📤 SMTP</strong>
        <div style="display: grid; grid-template-columns: 1fr 3fr; gap: 8px 12px; align-items: center; margin-top: 10px;">
            <label>Host</label>
            <input type="text" id="ob-svc-smtp-host" value="<?= htmlspecialchars($sm['host'] ?? '') ?>" placeholder="smtp.example.com">
            <label>Port</label>
            <input type="number" id="ob-svc-smtp-port" value="<?= htmlspecialchars((string)($sm['port'] ?? 587)) ?>">
            <label>Encryption</label>
            <select id="ob-svc-smtp-encryption">
                <option value="starttls" <?= ($sm['encryption'] ?? '') === 'starttls' ? 'selected' : '' ?>>STARTTLS</option>
                <option value="ssl"      <?= ($sm['encryption'] ?? '') === 'ssl'      ? 'selected' : '' ?>>SSL/TLS</option>
                <option value="none"     <?= ($sm['encryption'] ?? '') === 'none'     ? 'selected' : '' ?>>None</option>
            </select>
            <label>Username</label>
            <input type="text" id="ob-svc-smtp-username" value="<?= htmlspecialchars($sm['username'] ?? '') ?>">
            <label>Password</label>
            <input type="password" id="ob-svc-smtp-password" value="<?= htmlspecialchars($sm['password'] ?? '') ?>" placeholder="(unchanged if blank)">
        </div>
        <div style="margin-top: 12px; display: flex; gap: 8px; align-items: center;">
            <button class="btn btn-primary" onclick="ob_saveService('smtp')">💾 Save & Test</button>
            <span id="ob-svc-smtp-result" class="ob-validator-result"></span>
        </div>
    </div>

    <!-- Security sub-section -->
    <div class="card mb-2" style="padding: 14px; margin-bottom: 10px; border: 1px solid rgba(255,193,7,0.35); background: rgba(255,193,7,0.05);">
        <strong style="color: #ffc107;">🛡️ Local-Target Security</strong>
        <p class="text-sm" style="margin: 6px 0 10px;">Controls whether probes are allowed to connect to <strong>local-network</strong> hosts (127.0.0.0/8, 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, IPv6 link-local). Default <strong>ON</strong> for laptop / self-hosted use. Set <strong>OFF</strong> if this dashboard ever runs in a multi-tenant context to prevent server-side request forgery.</p>
        <label style="display: flex; align-items: center; gap: 8px;">
            <input type="checkbox" id="ob-sec-allow-local" <?= !empty($_ob_sec['allow_local_targets'] ?? true) ? 'checked' : '' ?>>
            <span><code>security.allow_local_targets</code> — allow local-network probe targets</span>
        </label>
        <div style="margin-top: 12px; display: flex; gap: 8px; align-items: center;">
            <button class="btn btn-primary" onclick="ob_saveSecurity()">💾 Save</button>
            <span id="ob-sec-result" class="ob-validator-result"></span>
        </div>
    </div>
</div>

<!-- ──────────────────────────────────────────────────────────────────── -->
<style>
.ob-validator-result {
    font-size: 0.85rem;
    padding: 4px 10px;
    border-radius: 4px;
    display: inline-block;
    min-height: 1.4em;
}
.ob-vr-ok   { color: #3dd88e; background: rgba(61,216,142,0.10); border: 1px solid rgba(61,216,142,0.35); }
.ob-vr-warn { color: #fbbf24; background: rgba(251,191,36,0.10); border: 1px solid rgba(251,191,36,0.35); }
.ob-vr-err  { color: #ff7a87; background: rgba(255,122,135,0.10); border: 1px solid rgba(255,122,135,0.35); }
.ob-vr-pending { color: var(--text-muted); }
</style>

<script>
(function(){
    const OB_CSRF = <?= json_encode($ob_csrf) ?>;

    function ob_post(action, payload) {
        return fetch('settings.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(Object.assign({ action, csrf: OB_CSRF }, payload || {})),
        }).then(r => r.json());
    }

    function ob_renderResult(elId_or_el, vr, missing, force_disabled) {
        const el = (typeof elId_or_el === 'string') ? document.getElementById(elId_or_el) : elId_or_el;
        if (!el) return;
        if (force_disabled && missing && missing.length) {
            el.className = 'ob-validator-result ob-vr-warn';
            el.textContent = '⚠ Saved with disabled — missing: ' + missing.join(', ');
            return;
        }
        if (!vr) {
            el.className = 'ob-validator-result';
            el.textContent = '✓ saved';
            return;
        }
        const cls = vr.ok ? 'ob-vr-ok' : (vr.code === 'timeout' ? 'ob-vr-warn' : 'ob-vr-err');
        const dot = vr.ok ? '✅' : (vr.code === 'timeout' ? '⏱' : '❌');
        el.className = 'ob-validator-result ' + cls;
        el.textContent = dot + ' ' + (vr.detail || vr.code) + ' (' + vr.latency_ms + 'ms)';
    }

    // ── Search & Web ─────────────────────────────────────────────────
    window.ob_renderSearchKeys = function() {
        const wrap = document.getElementById('ob-search-keys-wrap');
        const engine = document.getElementById('ob-search-engine').value;
        let html = '';
        if (engine === 'brave') {
            html = '<label>API key <span style="color: var(--accent);">*</span></label>'
                 + '<input type="text" id="ob-search-api-key" placeholder="(unchanged if blank)">';
        } else if (engine === 'google_cse') {
            html = '<label>API key <span style="color: var(--accent);">*</span></label>'
                 + '<input type="text" id="ob-search-api-key" placeholder="(unchanged if blank)">'
                 + '<label>Search engine ID (cx)</label>'
                 + '<input type="text" id="ob-search-cx" placeholder="(unchanged if blank)">';
        }
        wrap.innerHTML = html;
    };
    document.addEventListener('DOMContentLoaded', ob_renderSearchKeys);

    window.ob_saveSearch = async function() {
        const engine = document.getElementById('ob-search-engine').value;
        const payload = {
            engine_type: engine,
            base_url:    document.getElementById('ob-search-base-url').value,
        };
        const keyEl = document.getElementById('ob-search-api-key');
        if (keyEl && keyEl.value !== '') payload.api_key = keyEl.value;
        const cxEl = document.getElementById('ob-search-cx');
        if (cxEl && cxEl.value !== '') payload.cx = cxEl.value;

        const r = await ob_post('ob_save_search', payload);
        if (!r.ok) { ob_renderResult('ob-search-result', { ok: false, code: 'unknown_error', detail: r.error || 'save failed', latency_ms: 0 }); return; }
        ob_renderResult('ob-search-result', r.validator_result);
    };

    // ── AI Providers ─────────────────────────────────────────────────
    window.ob_saveProvider = async function(btn) {
        // Skip past the button (which also carries data-provider) to find the
        // actual provider card.
        const card = btn.closest('.card[data-provider]');
        if (!card) {
            console.error('ob_saveProvider: no .card[data-provider] ancestor');
            return;
        }
        const provider = card.dataset.provider;
        const labelEl = card.querySelector('strong');
        const providerLabel = labelEl ? labelEl.textContent.trim() : provider;
        const payload = {
            provider,
            enabled:  card.querySelector('.ob-prov-enabled').checked,
            base_url: card.querySelector('.ob-prov-base-url').value,
        };
        const keyInput = card.querySelector('.ob-prov-api-key');
        if (keyInput && keyInput.value !== '') payload.api_key = keyInput.value;
        // Ollama Cloud key (optional, only on ollama_local row). Skip if it's still
        // the masked placeholder — that means "leave the existing key alone".
        const cloudKeyInput = card.querySelector('.ob-prov-cloud-key');
        if (cloudKeyInput && cloudKeyInput.value !== '' && !cloudKeyInput.value.startsWith('••')) {
            payload.cloud_key = cloudKeyInput.value;
        }

        // Visual loading state on the button
        btn.disabled = true;
        const oldText = btn.textContent;
        btn.textContent = '⏳ Saving…';

        const r = await ob_post('ob_save_provider', payload);

        btn.disabled = false;
        btn.textContent = oldText;

        const resultEl = card.querySelector('.ob-prov-result');
        if (!r.ok) {
            ob_renderResult(resultEl, { ok: false, code: 'unknown_error', detail: r.error || 'save failed', latency_ms: 0 });
            ob_showSaveResult(providerLabel, { ok: false, error: r.error || 'save failed' });
            return;
        }
        ob_renderResult(resultEl, r.validator_result, r.missing_fields, r.force_disabled);

        // Mask the cloud key after a successful save so it doesn't sit in plain text
        if (cloudKeyInput && payload.cloud_key) {
            cloudKeyInput.value = '••••••••••••••••';
        }

        // Pop a confirmation so the user knows it worked (the inline ✓ is easy to miss)
        ob_showSaveResult(providerLabel, {
            ok: true,
            vr: r.validator_result,
            missing: r.missing_fields,
            force_disabled: r.force_disabled,
            had_cloud_key: !!payload.cloud_key,
            had_api_key: !!payload.api_key,
            provider
        });
    };

    // Pretty SweetAlert confirmation for any "Save & Validate" click
    function ob_showSaveResult(label, info) {
        if (typeof Swal === 'undefined') return;  // graceful skip

        if (info.error) {
            Swal.fire({
                title: 'Save failed',
                html: `<div style="text-align:left; color:#94a3b8;">${escapeHtml(label)} could not be saved.<br><br><code style="color:#ff7a87;">${escapeHtml(info.error)}</code></div>`,
                icon: 'error',
                background: '#0f1220',
                customClass: { popup: 'kali-swal-popup', title: 'kali-swal-title', htmlContainer: 'kali-swal-html', confirmButton: 'kali-swal-confirm' }
            });
            return;
        }

        const vr = info.vr;
        const probeOk = vr && vr.ok;
        const probeFailed = vr && !vr.ok;

        let title, bodyHtml, icon = 'success';

        if (info.force_disabled && info.missing && info.missing.length) {
            title = '⚠️ Saved — but disabled';
            icon = 'warning';
            bodyHtml = `
                <div style="text-align:left; color:#94a3b8; line-height:1.6;">
                    <strong style="color:#e2e8f0;">${escapeHtml(label)}</strong> was saved, but turned off because required fields are missing:
                    <ul style="margin:8px 0 0 22px; color:#fbbf24;">
                        ${info.missing.map(m => `<li><code>${escapeHtml(m)}</code></li>`).join('')}
                    </ul>
                </div>
            `;
        } else if (probeFailed) {
            title = '⚠️ Saved — but probe failed';
            icon = 'warning';
            const reason = vr.detail || vr.code || 'unknown';
            bodyHtml = `
                <div style="text-align:left; color:#94a3b8; line-height:1.6;">
                    <strong style="color:#e2e8f0;">${escapeHtml(label)}</strong> credentials were saved, but the connection check failed:
                    <div style="margin-top:8px; padding:10px 12px; background:rgba(255,68,68,0.08); border:1px solid rgba(255,68,68,0.25); border-radius:8px;">
                        <code style="color:#ff7a87; font-size:0.85rem;">${escapeHtml(reason)}</code>
                    </div>
                    <p style="margin-top:10px; font-size:0.85rem;">Double-check the URL and key, or try again in a moment.</p>
                </div>
            `;
        } else {
            title = '✅ Saved & verified';
            const latency = (vr && vr.latency_ms) ? ` <span style="color:#64748b; font-size:0.78rem;">(${vr.latency_ms}ms)</span>` : '';
            const lines = [];
            lines.push(`<li style="padding:4px 0 4px 22px; position:relative;"><span style="position:absolute; left:0; color:#3dd88e;">✓</span> Settings saved to <code>settings.json</code></li>`);
            if (info.had_api_key) {
                lines.push(`<li style="padding:4px 0 4px 22px; position:relative;"><span style="position:absolute; left:0; color:#3dd88e;">✓</span> API key stored in <code>secrets.json</code> (mode 0600)</li>`);
            }
            if (info.had_cloud_key) {
                lines.push(`<li style="padding:4px 0 4px 22px; position:relative;"><span style="position:absolute; left:0; color:#3dd88e;">✓</span> Cloud key stored in <code>secrets.json</code> (mode 0600)</li>`);
                lines.push(`<li style="padding:4px 0 4px 22px; position:relative;"><span style="position:absolute; left:0; color:#3dd88e;">✓</span> <code>:cloud</code> models will route to <code>ollama.com</code> with this key</li>`);
            }
            lines.push(`<li style="padding:4px 0 4px 22px; position:relative;"><span style="position:absolute; left:0; color:#3dd88e;">✓</span> Connection probe succeeded</li>`);
            bodyHtml = `
                <div style="text-align:left; color:#94a3b8; line-height:1.7;">
                    <p style="color:#e2e8f0; margin-bottom:10px;"><strong>${escapeHtml(label)}</strong> is configured and reachable.${latency}</p>
                    <ul style="list-style:none; padding:0; font-size:0.9rem;">
                        ${lines.join('')}
                    </ul>
                </div>
            `;
        }

        Swal.fire({
            title,
            html: bodyHtml,
            icon,
            background: '#0f1220',
            confirmButtonText: 'Got it',
            customClass: { popup: 'kali-swal-popup', title: 'kali-swal-title', htmlContainer: 'kali-swal-html', confirmButton: 'kali-swal-confirm' }
        });
    }

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    }

    // ── Messaging ───────────────────────────────────────────────────
    window.ob_saveChannel = async function(channel) {
        const payload = { channel };
        if (channel === 'telegram') {
            payload.enabled   = document.getElementById('ob-tg-enabled').checked;
            payload.bot_token = document.getElementById('ob-tg-bot-token').value || undefined;
            payload.chat_id   = document.getElementById('ob-tg-chat-id').value;
        } else if (channel === 'whatsapp') {
            payload.enabled         = document.getElementById('ob-wa-enabled').checked;
            payload.access_token    = document.getElementById('ob-wa-access-token').value || undefined;
            payload.phone_number_id = document.getElementById('ob-wa-phone-id').value;
            payload.phone_number    = document.getElementById('ob-wa-phone').value;
        } else if (channel === 'signal') {
            payload.enabled      = document.getElementById('ob-sg-enabled').checked;
            payload.phone_number = document.getElementById('ob-sg-phone').value;
            payload.cli_path     = document.getElementById('ob-sg-cli-path').value;
        }

        const r = await ob_post('ob_save_channel', payload);
        const resultId = `ob-${channel === 'telegram' ? 'tg' : channel === 'whatsapp' ? 'wa' : 'sg'}-result`;
        if (!r.ok) { ob_renderResult(resultId, { ok: false, code: 'unknown_error', detail: r.error || 'save failed', latency_ms: 0 }); return; }
        ob_renderResult(resultId, r.validator_result, r.missing_fields, r.force_disabled);
    };

    // ── Services ────────────────────────────────────────────────────
    window.ob_saveService = async function(service) {
        const payload = { service };
        const get = (id) => document.getElementById(id)?.value;
        if (['searxng','comfyui','whisper_asr','piper_tts'].includes(service)) {
            payload.base_url = get(`ob-svc-${service}-base-url`);
        } else if (service === 'embeddings') {
            payload.base_url = get('ob-svc-embeddings-base-url');
            payload.model    = get('ob-svc-embeddings-model');
        } else if (service === 'agent_browser') {
            payload.binary_path = get('ob-svc-agent_browser-binary-path');
        } else if (service === 'imap' || service === 'smtp') {
            payload.host       = get(`ob-svc-${service}-host`);
            payload.port       = parseInt(get(`ob-svc-${service}-port`), 10) || 0;
            payload.encryption = get(`ob-svc-${service}-encryption`);
            payload.username   = get(`ob-svc-${service}-username`);
            const pw = get(`ob-svc-${service}-password`);
            if (pw && pw !== '') payload.password = pw;
        }

        const r = await ob_post('ob_save_service', payload);
        const resultId = `ob-svc-${service}-result`;
        if (!r.ok) { ob_renderResult(resultId, { ok: false, code: 'unknown_error', detail: r.error || 'save failed', latency_ms: 0 }); return; }
        ob_renderResult(resultId, r.validator_result, r.missing_fields, false);
    };

    // ── Security ────────────────────────────────────────────────────
    window.ob_saveSecurity = async function() {
        const allow = document.getElementById('ob-sec-allow-local').checked;
        const r = await ob_post('ob_save_security', { allow_local_targets: allow });
        const el = document.getElementById('ob-sec-result');
        if (!r.ok) { el.className = 'ob-validator-result ob-vr-err'; el.textContent = '❌ ' + (r.error || 'save failed'); return; }
        el.className = 'ob-validator-result ob-vr-ok';
        el.textContent = '✅ saved (allow_local_targets=' + (allow ? 'true' : 'false') + ')';
    };
})();
</script>
