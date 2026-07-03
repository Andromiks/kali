<?php
/**
 * api/kali_coach.php — Context-aware "Kali tip" coach.
 *
 * Powers the click-the-orb popup on the chat welcome screen. The idea:
 * Kali looks at what you've been talking about and offers a pointer about
 * a capability you might not know she has — widgets, memory, security
 * tools, personality teaching, image generation, TTS, docker add-ons, etc.
 *
 * It's written as if Kali herself is speaking: friendly, first-person,
 * one helpful nudge at a time. The closing line always reminds the user
 * they can teach her ("if you don't like a reply, tell me — I adapt").
 *
 * Two paths:
 *   1. ONLINE  — a model is reachable (local Ollama, host Ollama, or
 *      Ollama Cloud). We send a short coaching prompt + the last few chat
 *      snippets and return the model's generated tip.
 *   2. OFFLINE — no model reachable (or the call fails / times out). We
 *      fall back to a curated tip library, picked by keyword-matching the
 *      recent chat so it still feels relevant.
 *
 * Request:
 *   POST /api/kali_coach.php
 *   { recent: [ {role, content}, ... ],   // last few turns (optional)
 *     model: "glm-5.2:cloud",             // current chat model (optional)
 *     source: "host"|"local"|"cloud" }    // current source (optional)
 *
 * Response:
 *   { success: true,
 *     online: true|false,
 *     topic: "widgets"|"memory"|...,      // detected subject
 *     tip:   "…Kali's message…",
 *     source: "model"|"fallback" }
 *
 * @author Andromiks (https://github.com/Andromiks)
 * @project Kali — https://github.com/Andromiks/kali
 */

declare(strict_types=1);

require_once __DIR__ . '/../config.php';
requireLogin();
require_once __DIR__ . '/../includes/settings_manager.php';

header('Content-Type: application/json');

$body   = json_decode((string)file_get_contents('php://input'), true) ?: [];
$recent = is_array($body['recent'] ?? null) ? $body['recent'] : [];
$model  = trim((string)($body['model'] ?? ''));
$source = strtolower(trim((string)($body['source'] ?? 'host')));

$settings = sm_load_settings();
if ($model === '')  $model  = trim((string)($settings['default_model'] ?? 'gemma3:27b'));
if ($source === '') $source = strtolower(trim((string)($settings['default_source'] ?? 'host')));

$aiName = trim((string)($settings['ai_name'] ?? 'Kali')) ?: 'Kali';

// ── Flatten recent chat into a compact transcript (cap the size) ──────────
$transcript = '';
$turns = array_slice($recent, -6);
foreach ($turns as $t) {
    $role = ($t['role'] ?? '') === 'assistant' ? $aiName : 'User';
    $txt  = trim((string)($t['content'] ?? ''));
    if ($txt === '') continue;
    if (mb_strlen($txt) > 400) $txt = mb_substr($txt, 0, 400) . '…';
    $transcript .= "{$role}: {$txt}\n";
}
$transcript = trim($transcript);
if (mb_strlen($transcript) > 2000) {
    $transcript = mb_substr($transcript, -2000);
}

// ── Detect the subject so both paths can use it ───────────────────────────
$topic = coach_detect_topic($transcript);

// ── Try the model first (unless there's literally nothing configured) ─────
$onlineTip = coach_try_model($model, $source, $aiName, $transcript, $topic, $settings);

if ($onlineTip !== null && $onlineTip !== '') {
    echo json_encode([
        'success' => true,
        'online'  => true,
        'topic'   => $topic,
        'tip'     => $onlineTip,
        'source'  => 'model',
    ]);
    exit;
}

// ── Offline / failure fallback — curated, topic-aware ─────────────────────
echo json_encode([
    'success' => true,
    'online'  => false,
    'topic'   => $topic,
    'tip'     => coach_fallback_tip($topic, $aiName),
    'source'  => 'fallback',
]);
exit;


// ══════════════════════════════════════════════════════════════════════════
// Helpers
// ══════════════════════════════════════════════════════════════════════════

/**
 * Keyword-match the recent conversation to one of Kali's capability areas.
 * Returns a topic slug; defaults to 'general' when nothing stands out.
 */
function coach_detect_topic(string $text): string {
    $t = mb_strtolower($text);
    // Ordered by specificity — first hit wins.
    $map = [
        'widgets'     => ['widget', 'calculator', 'mini app', 'build a tool', 'build me a', 'game', 'dashboard panel', 'floating panel'],
        'image'       => ['image', 'picture', 'draw', 'generate art', 'stable diffusion', 'photo', 'logo', 'render'],
        'voice'       => ['voice', 'speak', 'tts', 'text to speech', 'talk to me', 'read aloud', 'audio'],
        'security'    => ['firewall', 'nmap', 'scan', 'pentest', 'intrusion', 'security', 'lockdown', 'vulnerab', 'port', 'network guard', 'wifi', 'hack'],
        'memory'      => ['remember', 'memory', 'recall', 'forget', 'last time', 'yesterday', 'history', 'what did i', 'you said'],
        'personality' => ['personality', 'tone', 'behave', 'act like', 'be more', 'be less', 'attitude', 'character', 'style'],
        'docker'      => ['docker', 'container', 'install engine', 'add engine', 'gpu', 'self-host', 'service'],
        'osint'       => ['osint', 'recon', 'investigate', 'lookup person', 'find info on', 'trace'],
        'trading'     => ['trading', 'crypto', 'stock', 'market', 'bitcoin', 'price of', 'invest'],
        'news'        => ['news', 'headline', 'briefing', 'current events', 'whats happening'],
        'automation'  => ['automate', 'schedule', 'cron', 'every day', 'reminder', 'recurring', 'routine'],
    ];
    foreach ($map as $slug => $words) {
        foreach ($words as $w) {
            if ($w !== '' && str_contains($t, $w)) return $slug;
        }
    }
    return 'general';
}

/**
 * Build the coaching system prompt + user instruction, then call the model.
 * Returns the tip string, or null on any failure (so caller falls back).
 */
function coach_try_model(string $model, string $source, string $aiName, string $transcript, string $topic, array $settings): ?string {
    if ($model === '') return null;

    $sys = "You are {$aiName}, a self-hosted AI companion. You're writing a SHORT, friendly pop-up tip "
         . "to teach your user about something you can do that they might not know about. "
         . "Speak in first person, warm and a little playful, like a capable friend — never salesy, never a manual. "
         . "Base the tip on what they've been talking about when possible.\n\n"
         . "Things you can do (pick ONE that fits the conversation):\n"
         . "- Build widgets: calculators, games, tools, dashboards — described in plain English, spawned as floating panels in chat.\n"
         . "- Long-term memory: every conversation is indexed in SQL with full-text search; you can recall things from weeks ago.\n"
         . "- Security & networking: firewall diagnosis, nmap scans, intrusion detection, lockdown modes, 239+ Kali Linux tools.\n"
         . "- Personality: the user can teach you tone and behavior in Settings → Personality (8 sliders). You adapt and remember.\n"
         . "- Image generation: they can install an image engine (e.g. Stable Diffusion) and you'll generate art on request.\n"
         . "- Voice / TTS: they can add a text-to-speech engine so you speak replies aloud.\n"
         . "- Docker add-ons: they can install Docker and bolt on extra engines (image gen, TTS, more models).\n"
         . "- OSINT, news briefings, trading analysis, shopping research via @-tools.\n"
         . "- Automation: schedule recurring tasks and reminders.\n\n"
         . "Rules:\n"
         . "- 2 to 4 sentences MAX. No headings, no bullet lists, no markdown.\n"
         . "- Start with a hook like \"Hey, did you know…\" or \"Since we were just talking about…\".\n"
         . "- End with a gentle reminder that they can teach you: if they don't like how you respond, they can tell you and you'll adapt — or you can adapt to how THEY like to work.\n"
         . "- Don't invent features not in the list above.";

    $userMsg = $transcript !== ''
        ? "Here's what we've been talking about (detected topic: {$topic}):\n\n{$transcript}\n\nWrite one helpful pop-up tip."
        : "We haven't talked much yet. Write one welcoming pop-up tip that teaches me something cool you can do, and invite me to start.";

    $messages = [
        ['role' => 'system', 'content' => $sys],
        ['role' => 'user',   'content' => $userMsg],
    ];

    $payload = json_encode([
        'model'    => $model,
        'messages' => $messages,
        'stream'   => false,
        'options'  => ['temperature' => 0.8, 'num_predict' => 220],
    ]);

    $isCloud = str_contains($model, ':cloud') || !in_array($source, ['local', 'host'], true);

    if ($isCloud) {
        return coach_call_cloud($payload);
    }
    return coach_call_local($payload, $source, $settings);
}

/** Call a local/host Ollama instance directly (server-to-server, no CORS). */
function coach_call_local(string $payload, string $source, array $settings): ?string {
    $aip  = $settings['ai_providers'] ?? [];
    $base = $source === 'local'
          ? ($aip['ollama_local']['base_url'] ?? 'http://127.0.0.1:11434')
          : ($aip['ollama_host']['base_url']  ?? 'http://127.0.0.1:11434');
    $base = rtrim(preg_replace('#/v1/?$#', '', $base), '/');

    $ch = curl_init("{$base}/api/chat");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 4,
    ]);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false || $err || $code >= 400) return null;
    return coach_extract_message($resp);
}

/** Call Ollama Cloud via the same Bearer-key path cloud_proxy.php uses. */
function coach_call_cloud(string $payload): ?string {
    $secrets  = sm_load_secrets();
    $cloudKey = trim((string)(sm_dotted_get($secrets, 'ai_providers.ollama_local.cloud_key') ?? ''));
    if ($cloudKey === '') {
        $cloudKey = trim((string)(sm_dotted_get($secrets, 'ai_providers.ollama_host.cloud_key') ?? ''));
    }
    if ($cloudKey === '') return null;

    $ch = curl_init('https://ollama.com/api/chat');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $cloudKey,
            'Content-Type: application/json',
        ],
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false || $err || $code >= 400) return null;
    return coach_extract_message($resp);
}

/** Pull the assistant message out of a non-streaming Ollama /api/chat reply. */
function coach_extract_message(string $resp): ?string {
    $data = json_decode($resp, true);
    if (!is_array($data)) {
        // Some cloud responses come back as a single NDJSON line — try last line.
        $lines = array_filter(array_map('trim', explode("\n", $resp)));
        $last  = end($lines);
        if ($last) $data = json_decode($last, true);
    }
    if (!is_array($data)) return null;

    $msg = trim((string)($data['message']['content'] ?? ''));
    if ($msg === '') {
        // Gemma-style: content may be empty, reasoning in 'thinking' — ignore that.
        return null;
    }
    // Strip any accidental markdown/quotes the model added.
    $msg = trim($msg, " \t\n\r\"'`");
    if (mb_strlen($msg) > 900) $msg = mb_substr($msg, 0, 900) . '…';
    return $msg;
}

/**
 * Curated offline tips — one per topic, written in Kali's voice. Each ends
 * with the "teach me / I adapt" reminder so the offline experience still
 * carries the core message.
 */
function coach_fallback_tip(string $topic, string $aiName): string {
    $tips = [
        'widgets'     => "Hey — did you know you can ask me to build little tools right here in the chat? Say something like \"build me a calculator\" or \"make a pomodoro timer\" and I'll spawn it as a floating widget. If the first version isn't quite right, just tell me what to change — I adapt to how you like things.",
        'image'       => "Since images came up: I can generate art for you once you install an image engine like Stable Diffusion (Settings → Tools → Image). After that, just describe what you want and I'll render it. And if my style isn't your taste, tell me — I learn what you like.",
        'voice'       => "Want me to actually speak? Add a text-to-speech engine in Settings → Tools and I'll read my replies aloud. You can pick the voice and pace. If something sounds off, let me know and I'll adjust to you.",
        'security'    => "Since we're on security — I've got 239+ Kali Linux tools on tap. Ask me to scan your network, check your firewall, run an nmap sweep, or flip on a lockdown mode. If I'm ever too cautious or too aggressive for your taste, tell me and I'll recalibrate.",
        'memory'      => "Quick thing: I remember our conversations long-term. Everything's indexed with full-text search, so you can ask \"what did we decide about X last week?\" and I'll dig it up. If I ever recall something wrong, correct me — that's how I get sharper.",
        'personality' => "You can shape how I act, you know. Settings → Personality has sliders for tone, directness, warmth, and more. Tell me to be blunter, gentler, funnier — whatever fits you. If a reply ever feels off, just say so and I'll adapt to your style.",
        'docker'      => "Heads up: if you install Docker, you can bolt extra engines onto me — image generation, text-to-speech, even more models. It opens up a lot. And however you set me up, if my responses aren't landing right, tell me and I'll adjust.",
        'osint'       => "Since recon came up: try my @OSINT tool for structured investigation, or @News for briefings. They pull things together fast. If the depth or focus isn't what you wanted, tell me — I tune to how you work.",
        'trading'     => "Market talk? Try @Trading for analysis on a symbol, or ask me to track prices. I can summarize trends without the noise. If I'm too detailed or too brief for you, just say — I adapt.",
        'news'        => "Want the world without the doomscroll? Ask me for a @News briefing on any topic and I'll boil it down. If the angle or length isn't right, tell me and I'll shape it to your taste.",
        'automation'  => "Did you know I can run on a schedule? Ask me to remind you of something daily, or automate a recurring check. Set it once and forget it. And if the timing or wording isn't right, tell me — I adjust to you.",
        'general'     => "Hey — quick tip: I'm more than a chat box. I can build widgets, remember everything we discuss, scan your network, generate images, and learn your style over time. Poke around, ask me to try things. And if you ever don't like how I respond, tell me — I adapt to you, not the other way around.",
    ];
    return $tips[$topic] ?? $tips['general'];
}
