<?php
require_once __DIR__ . '/../includes/settings_manager.php';
$_smcfg_w7 = sm_load_config();

/**
 * api/model_helper.php — Data-driven best-practice helper for any local Ollama model.
 *
 * Queries Ollama /api/show for the model's real metadata (parameter count,
 * architecture family, quantization, capabilities, KV-head count, native
 * trained context) and computes a recommendation from the math, not from
 * model-name pattern matching. Works for any model you pull tomorrow without
 * needing a code update.
 *
 * Hardware assumption: dual-GPU host with ~40 GB total VRAM (24+16). The
 * VRAM ceiling can be overridden via settings.json:hardware.vram_gb.
 *
 * POST {model: "gemma4:26b", source: "host"|"local"}
 *   → { success, recommendation: { ctx, ctx_label, thinking, family,
 *                                  notes[], warnings[], detected[] } }
 *
 * Wave 1.5 — May 16, 2026
 */

session_start();
header('Content-Type: application/json');

if (empty($_SESSION['user_id']) && empty($_SESSION['authenticated'])) {
    $isLocal = ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1' || ($_SERVER['REMOTE_ADDR'] ?? '') === '::1';
    if (!$isLocal) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'unauthorized']);
        exit;
    }
}

$body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
$model = trim($body['model'] ?? '');
$source = strtolower(trim($body['source'] ?? 'host'));
if ($model === '' || strlen($model) > 200) {
    echo json_encode(['success' => false, 'error' => 'invalid model']);
    exit;
}
if (!in_array($source, ['local', 'host'], true)) {
    // Cloud — return curated provider profile (Ollama Cloud, Anthropic, OpenAI, OpenRouter)
    $rec = _cloudProfile($model);
    echo json_encode(['success' => true, 'recommendation' => $rec]);
    exit;
}

$ollamaBase = $source === 'local' ? 'http://127.0.0.1:11434' : ($_smcfg_w7['ai_providers']['ollama_host']['base_url'] ?? 'http://127.0.0.1:11434');

// ── Hardware budget ─────────────────────────────────────────────────
$settingsFile = __DIR__ . '/../settings.json';
$settings = file_exists($settingsFile) ? (json_decode(file_get_contents($settingsFile), true) ?: []) : [];
$vramGB = (float)($settings['hardware']['vram_gb'] ?? 40.0);
// We cap the KV-cache budget at half of free VRAM to leave room for activations.
$kvBudgetBytes = (int)($vramGB * 1024 * 1024 * 1024 * 0.45);

// ── Query Ollama /api/show ─────────────────────────────────────────
$ch = curl_init("{$ollamaBase}/api/show");
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode(['name' => $model]),
]);
$raw = curl_exec($ch);
$err = curl_error($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($raw === false || $code >= 400) {
    echo json_encode([
        'success' => false,
        'error' => "Ollama /api/show failed (HTTP {$code})",
        'detail' => $err ?: substr((string)$raw, 0, 200),
    ]);
    exit;
}

$show = json_decode($raw, true);
if (!is_array($show)) {
    echo json_encode(['success' => false, 'error' => 'invalid /api/show response']);
    exit;
}

// ── Extract real metadata ──────────────────────────────────────────
$details = $show['details'] ?? [];
$family = strtolower($details['family'] ?? 'unknown');
$paramSizeStr = $details['parameter_size'] ?? '0B';
$quant = $details['quantization_level'] ?? 'Q4_K_M';
$capabilities = array_map('strval', $show['capabilities'] ?? []);
$modelInfo = is_array($show['model_info'] ?? null) ? $show['model_info'] : [];

// Parameter count in billions (e.g. "25.8B" → 25.8)
$paramsB = 0.0;
if (preg_match('/([\d.]+)\s*B/i', $paramSizeStr, $m)) {
    $paramsB = (float)$m[1];
} elseif (preg_match('/([\d.]+)\s*M/i', $paramSizeStr, $m)) {
    $paramsB = (float)$m[1] / 1000.0;
}

// Quantization → bytes per param (rough)
$bytesPerParam = match (true) {
    str_starts_with($quant, 'F16'), str_starts_with($quant, 'BF16') => 2.0,
    str_starts_with($quant, 'F32') => 4.0,
    str_starts_with($quant, 'Q8') => 1.0,
    str_starts_with($quant, 'Q6') => 0.85,
    str_starts_with($quant, 'Q5') => 0.7,
    str_starts_with($quant, 'Q4') => 0.55,
    str_starts_with($quant, 'Q3') => 0.45,
    str_starts_with($quant, 'Q2') => 0.35,
    default => 0.55,  // assume Q4_K_M-ish
};

// Find architecture-prefixed keys without hardcoding names
$archPrefix = '';
foreach (array_keys($modelInfo) as $k) {
    if (str_ends_with($k, '.context_length')) {
        $archPrefix = substr($k, 0, -strlen('.context_length'));
        break;
    }
}

$nativeContext = (int)($modelInfo[$archPrefix . '.context_length'] ?? 0);
$kvHeads = (int)($modelInfo[$archPrefix . '.attention.head_count_kv'] ?? 0);
$embedDim = (int)($modelInfo[$archPrefix . '.embedding_length'] ?? 0);
$layers = (int)($modelInfo[$archPrefix . '.block_count']
              ?? $modelInfo[$archPrefix . '.layer_count']
              ?? 0);
$expertCount = (int)($modelInfo[$archPrefix . '.expert_count'] ?? 0);
$expertsUsed = (int)($modelInfo[$archPrefix . '.expert_used_count'] ?? 0);

$isMoE = $expertCount > 0;
$isVision = in_array('vision', $capabilities, true);
$hasThinking = in_array('thinking', $capabilities, true);
$hasTools = in_array('tools', $capabilities, true);

// ── KV cache math ─────────────────────────────────────────────────
// Approximate KV memory at FP16 = 2 (K+V) * num_kv_heads * head_dim * num_layers
// * context * 2 bytes/value. head_dim ≈ embed_dim / total_heads. We simplify
// using head_count_kv * (embed_dim / head_count_total) ≈ embed_dim * (kv/total).
$totalHeads = (int)($modelInfo[$archPrefix . '.attention.head_count'] ?? max(1, $kvHeads));
$headDim = $totalHeads > 0 ? max(1, $embedDim / $totalHeads) : 128;
$kvBytesPerToken = 0;
if ($kvHeads > 0 && $layers > 0) {
    // 2 (K and V) * heads * head_dim * layers * 2 bytes (fp16)
    $kvBytesPerToken = 2 * $kvHeads * $headDim * $layers * 2;
}

// Solve: max_context = budget / kv_bytes_per_token
// Round to standard window sizes: 8K / 16K / 32K / 64K / 128K / 256K
$standardSteps = [8192, 16384, 32768, 65536, 131072, 262144];
$recommendedCtx = 32768;
if ($kvBytesPerToken > 0) {
    $maxCtxByVRAM = (int)floor($kvBudgetBytes / $kvBytesPerToken);
    // Pick the largest standard step that fits, capped by native trained context
    $cap = $nativeContext > 0 ? $nativeContext : 262144;
    $maxCtxByVRAM = min($maxCtxByVRAM, $cap);
    $recommendedCtx = 8192;
    foreach ($standardSteps as $step) {
        if ($step <= $maxCtxByVRAM) $recommendedCtx = $step;
    }
}

// MoE adjustment — sparse models stay performant at higher contexts since
// only a few experts are active per token, AND most MoE designs use grouped
// KV (KV heads << total heads) so cache memory stays manageable. Default
// MoE recommendation: 128K minimum, 256K preferred if native context allows.
if ($isMoE) {
    $cap = $nativeContext > 0 ? $nativeContext : 262144;
    $moeFloor = min(131072, $cap);
    $moePreferred = min(262144, $cap);
    $recommendedCtx = max($recommendedCtx, $moeFloor);
    if ($cap >= 262144 && $kvBytesPerToken > 0) {
        $kvAt256K = $kvBytesPerToken * 262144;
        if ($kvAt256K < ($vramGB * 1024**3 * 0.6)) {
            $recommendedCtx = $moePreferred;
        }
    }
}

// Vision/coder caps come AFTER the MoE bump so they trim it back down.
// (e.g. gemma4 reports as MoE+vision; vision cap kicks it back to 32K.)
$nameL = strtolower($model);
$isCoder = str_contains($nameL, 'coder');
if ($isVision && $recommendedCtx > 32768) $recommendedCtx = 32768;
if ($isCoder && $recommendedCtx > 65536) $recommendedCtx = 65536;

// ── Thinking recommendation ────────────────────────────────────────
// On = native thinking and not Gemma (Gemma puts everything in thinking field
// and returns empty content — verified May 16, 2026).
$thinking = 'off';
if ($hasThinking && !str_contains($family, 'gemma')) $thinking = 'on';

// ── Notes (data-driven) ────────────────────────────────────────────
$notes = [];
$detected = [];
$warnings = [];

$detected[] = sprintf('%.1fB params · %s · %s',
    $paramsB,
    $quant,
    $family);
if ($isMoE) {
    $detected[] = sprintf('MoE (%d experts, ~%d active per token)',
        $expertCount, $expertsUsed ?: 2);
}
if ($nativeContext > 0) {
    $detected[] = 'Native context: ' . _fmtCtx($nativeContext);
}
if ($capabilities) {
    $detected[] = 'Capabilities: ' . implode(', ', $capabilities);
}

if ($isMoE) {
    $notes[] = 'Mixture-of-Experts architecture — active params per token are much smaller than total. KV cache stays manageable even at large contexts.';
} elseif ($paramsB >= 30) {
    $notes[] = sprintf('Dense %.0fB model — KV cache scales linearly with context. The recommended ctx fits within ~45%% of your %.0f GB VRAM budget.', $paramsB, $vramGB);
} else {
    $notes[] = sprintf('Dense %.1fB model — fits comfortably; you can push context higher if your prompts need it.', $paramsB);
}

if ($isVision) {
    $notes[] = 'Vision-language capable — image tokens are heavy (256–1024 per image). Best assigned to Settings → Tools → Image Analysis slot rather than as default chat.';
}
if ($isCoder) {
    $notes[] = 'Coding-specialized — best assigned to Settings → Tools → Coding slot. Thinking is typically off so the model emits code directly.';
}
if ($hasTools) {
    $notes[] = 'Native tool-calling supported — works with Kali\'s [CMD] tags and @-tools without prompting tricks.';
}

// Family-specific gotchas — add as warnings, not as silent recommendations
if (str_contains($family, 'gemma')) {
    $warnings[] = '**Disable Thinking mode** — Gemma puts reasoning in the `thinking` field and burns its token budget there, returning empty `content`. With thinking off you actually get visible replies.';
    $warnings[] = '**Use the chat endpoint, not generate** — the dashboard already does this; some external scripts may not.';
}
if (!$isMoE && $paramsB >= 26 && $recommendedCtx < 65536) {
    $warnings[] = sprintf('Pushing context above %s on this dense model will OOM or hang silently on first reply.', _fmtCtx($recommendedCtx * 2));
}
if ($paramsB > 0 && $kvBytesPerToken > 0) {
    $totalKvAtRec = $kvBytesPerToken * $recommendedCtx;
    $detected[] = sprintf('KV cache @ %s ≈ %.1f GB',
        _fmtCtx($recommendedCtx),
        $totalKvAtRec / (1024**3));
}

echo json_encode([
    'success' => true,
    'recommendation' => [
        'ctx' => $recommendedCtx,
        'ctx_label' => _fmtCtx($recommendedCtx),
        'native_context' => $nativeContext,
        'native_context_label' => $nativeContext > 0 ? _fmtCtx($nativeContext) : null,
        'thinking' => $thinking,
        'family' => $family,
        'family_label' => _familyLabel($family, $isMoE, $isVision, $isCoder),
        'is_moe' => $isMoE,
        'is_vision' => $isVision,
        'is_coder' => $isCoder,
        'has_thinking' => $hasThinking,
        'has_tools' => $hasTools,
        'params_b' => $paramsB,
        'quantization' => $quant,
        'detected' => $detected,
        'notes' => $notes,
        'warnings' => $warnings,
    ],
]);

function _fmtCtx(int $n): string {
    if ($n >= 1024 * 1024) return round($n / (1024 * 1024), 1) . 'M';
    if ($n >= 1024) {
        $k = $n / 1024;
        return ($k == (int)$k ? (int)$k : round($k, 1)) . 'K';
    }
    return (string)$n;
}

function _familyLabel(string $family, bool $moe, bool $vision, bool $coder): string {
    $base = match (true) {
        str_contains($family, 'gemma') => 'Gemma',
        str_contains($family, 'nemotron') => 'Nemotron',
        str_contains($family, 'qwen') => 'Qwen',
        str_contains($family, 'llama') => 'Llama',
        str_contains($family, 'mistral') => 'Mistral',
        str_contains($family, 'phi') => 'Phi',
        str_contains($family, 'gpt') => 'GPT',
        $family === '' || $family === 'unknown' => 'Generic',
        default => ucfirst($family),
    };
    $tags = [];
    if ($moe) $tags[] = 'MoE';
    elseif (in_array($base, ['Gemma', 'Llama', 'Mistral', 'Phi', 'Qwen'], true)) $tags[] = 'dense';
    if ($vision) $tags[] = 'vision';
    if ($coder) $tags[] = 'coder';
    return $base . ($tags ? ' (' . implode(', ', $tags) . ')' : '');
}

/**
 * Cloud model profile — covers Ollama Cloud (:cloud suffix), Anthropic, OpenAI,
 * OpenRouter, MiniMax. Returns the same shape as local recommendations so the
 * renderer is agnostic.
 */
function _cloudProfile(string $model): array {
    $m = strtolower($model);
    $rec = [
        'ctx' => 131072, 'ctx_label' => '128K',
        'native_context' => 0, 'native_context_label' => null,
        'thinking' => 'on',
        'family' => 'cloud',
        'family_label' => 'Cloud model',
        'is_moe' => false, 'is_vision' => false, 'is_coder' => false,
        'has_thinking' => true, 'has_tools' => true,
        'params_b' => 0.0, 'quantization' => 'cloud-managed',
        'detected' => [],
        'notes' => [],
        'warnings' => [],
        'cost_tier' => 'unknown',
    ];

    // ── Ollama Cloud (free with Ollama account, runs on Ollama's GPUs) ──
    if (str_contains($m, ':cloud')) {
        $rec['family'] = 'ollama-cloud';
        $rec['family_label'] = 'Ollama Cloud';
        $rec['cost_tier'] = 'free';
        $rec['detected'][] = 'Hosted on Ollama Cloud — free with your Ollama account, no API costs';

        if (str_contains($m, 'kimi-k2')) {
            $rec = array_merge($rec, [
                'ctx' => 262144, 'ctx_label' => '256K',
                'native_context' => 262144, 'native_context_label' => '256K',
                'thinking' => 'on', 'is_moe' => true, 'has_thinking' => true,
                'family_label' => 'Ollama Cloud · Kimi-K2 (1T MoE)',
                'params_b' => 1000,
            ]);
            $rec['detected'][] = '1T param MoE — only ~32B active per token';
            $rec['notes'][] = 'Best general-purpose cloud model available — strong reasoning, long context, native thinking.';
            $rec['notes'][] = 'Latency is higher than local (cloud round-trip ~2-4s before first token).';
            $rec['notes'][] = 'You can max context here without VRAM concerns — cloud handles it all.';
        }
        elseif (str_contains($m, 'glm-5') || str_contains($m, 'glm5')) {
            $rec = array_merge($rec, [
                'ctx' => 131072, 'ctx_label' => '128K',
                'native_context' => 131072, 'native_context_label' => '128K',
                'thinking' => 'on', 'has_thinking' => true,
                'family_label' => 'Ollama Cloud · GLM-5',
                'params_b' => 100,
            ]);
            $rec['detected'][] = 'GLM-5 — Tsinghua KEG Lab, balanced reasoning + speed';
            $rec['notes'][] = 'Solid all-rounder. Faster than Kimi-K2, weaker on deep reasoning.';
        }
        elseif (str_contains($m, 'qwen') && str_contains($m, '235b')) {
            $rec = array_merge($rec, [
                'ctx' => 131072, 'ctx_label' => '128K',
                'native_context' => 131072, 'native_context_label' => '128K',
                'thinking' => 'on', 'is_moe' => true, 'is_vision' => str_contains($m, 'vl'),
                'family_label' => 'Ollama Cloud · Qwen3 235B' . (str_contains($m, 'vl') ? ' VL' : ''),
                'params_b' => 235,
            ]);
            $rec['detected'][] = '235B MoE — Alibaba flagship, strong on Chinese + code';
            if (str_contains($m, 'vl')) $rec['notes'][] = 'Vision-language — best for image analysis tasks at scale.';
        }
        elseif (str_contains($m, 'nemotron') && str_contains($m, 'super')) {
            $rec = array_merge($rec, [
                'ctx' => 262144, 'ctx_label' => '256K',
                'thinking' => 'on', 'is_moe' => true,
                'family_label' => 'Ollama Cloud · Nemotron-3 Super',
                'params_b' => 340,
            ]);
            $rec['detected'][] = 'Nvidia flagship MoE — strongest general-purpose Nemotron';
        }
        else {
            $rec['notes'][] = 'Generic Ollama Cloud model — defaults to 128K context with thinking on.';
        }

        $rec['notes'][] = 'No usage limits per Ollama\'s current policy, but expect throttling on extreme volume.';
        $rec['warnings'][] = 'Cloud models have a ~2-4s connection latency. For quick iterative work, prefer local.';
    }
    // ── Anthropic Claude ────────────────────────────────────────────
    elseif (str_contains($m, 'claude') || str_contains($m, 'anthropic')) {
        $rec['family'] = 'anthropic';
        $rec['family_label'] = 'Anthropic Claude';
        $rec['ctx'] = 200000; $rec['ctx_label'] = '200K';
        $rec['native_context'] = 200000; $rec['native_context_label'] = '200K';
        $rec['thinking'] = 'on';
        $rec['has_thinking'] = str_contains($m, 'opus') || str_contains($m, 'sonnet-4');
        $rec['cost_tier'] = 'paid-per-token';
        $rec['detected'][] = 'Anthropic API — pay per million input/output tokens';
        $rec['notes'][] = 'Bigger context = bigger bill. Each turn re-sends the full conversation. At 200K, every reply costs the input cost of all 200K tokens again.';
        $rec['notes'][] = 'For Kali\'s buildContext() at 50KB ≈ 12K tokens — perfectly safe.';
        $rec['warnings'][] = 'Set a budget cap before using Claude as default. A runaway loop on Opus can burn $20+ in minutes.';
    }
    // ── OpenAI ─────────────────────────────────────────────────────
    elseif (str_contains($m, 'gpt-4') || str_contains($m, 'gpt-5') || str_contains($m, 'o1') || str_contains($m, 'o3')) {
        $rec['family'] = 'openai';
        $rec['family_label'] = 'OpenAI ' . (str_contains($m, 'gpt-5') ? 'GPT-5' : (str_contains($m, 'gpt-4') ? 'GPT-4' : 'o-series'));
        $rec['ctx'] = 128000; $rec['ctx_label'] = '128K';
        $rec['native_context'] = 128000; $rec['native_context_label'] = '128K';
        $rec['thinking'] = 'on';
        $rec['cost_tier'] = 'paid-per-token';
        $rec['detected'][] = 'OpenAI API — pay per million input/output tokens';
        $rec['notes'][] = 'GPT-4 and o-series are tool-call native and good with long context.';
        $rec['notes'][] = 'For coding-heavy tasks, prefer GPT-5 or o3. For chat, GPT-4o is cheaper.';
        $rec['warnings'][] = 'Set a hard spending limit at OpenAI dashboard before using as default.';
    }
    // ── OpenRouter (aggregator) ────────────────────────────────────
    elseif (str_contains($m, 'openrouter') || str_contains($m, 'or/')) {
        $rec['family'] = 'openrouter';
        $rec['family_label'] = 'OpenRouter (aggregator)';
        $rec['cost_tier'] = 'paid-per-token';
        $rec['detected'][] = 'Routed via OpenRouter — pricing varies per upstream model';
        $rec['notes'][] = 'OpenRouter passes through the model\'s native context. Check the model card for limits.';
        $rec['notes'][] = 'Good for trying new models without separate API keys.';
        $rec['warnings'][] = 'Some OpenRouter free-tier routes have rate limits (RPM/RPD) that bite during long chains.';
    }
    // ── MiniMax (paid Chinese provider) ────────────────────────────
    elseif (str_contains($m, 'minimax')) {
        $rec['family'] = 'minimax';
        $rec['family_label'] = 'MiniMax';
        $rec['ctx'] = 1000000; $rec['ctx_label'] = '1M';
        $rec['cost_tier'] = 'paid-per-token';
        $rec['detected'][] = 'MiniMax API — supports up to 1M context';
        $rec['notes'][] = 'Useful for very-long-document analysis where 200K isn\'t enough.';
        $rec['notes'][] = 'Quality drops above ~500K — diminishing returns.';
    }
    // ── Generic cloud catch-all ────────────────────────────────────
    else {
        $rec['detected'][] = 'Unknown cloud provider — using safe defaults';
        $rec['notes'][] = 'Test with a short prompt first to confirm connectivity and pricing.';
    }

    // Universal cloud notes
    $rec['notes'][] = 'Bigger context window = bigger send-side cost on every turn. Worth it for memory-heavy work, wasteful for quick chat.';

    return $rec;
}
