<?php
/**
 * IWW Proposals — unified multi-LLM adapter
 * Supports Anthropic (Claude), OpenAI (GPT), and Google Gemini.
 *
 * Usage:
 *   $r = llm_complete($systemPrompt, $userPrompt, ['max_tokens' => 2048]);
 *   if ($r['ok']) echo $r['text'];
 */
require_once __DIR__ . '/_db.php';

/** Known models per provider, used by settings UI */
function llm_known_models(): array {
    return [
        'anthropic' => [
            'claude-haiku-4-5'  => 'Claude Haiku 4.5 (fast, affordable)',
            'claude-sonnet-4-5' => 'Claude Sonnet 4.5 (balanced)',
            'claude-opus-4-5'   => 'Claude Opus 4.5 (most capable)',
        ],
        'openai' => [
            'gpt-4o-mini' => 'GPT-4o mini (fast, affordable)',
            'gpt-4o'      => 'GPT-4o (balanced)',
            'gpt-4.1'     => 'GPT-4.1 (most capable)',
        ],
        'gemini' => [
            'gemini-2.0-flash' => 'Gemini 2.0 Flash (fast)',
            'gemini-2.5-pro'   => 'Gemini 2.5 Pro (most capable)',
        ],
    ];
}

/** Get the default (or a specific) active provider row */
function llm_provider(?int $id = null): ?array {
    if ($id) return row('SELECT * FROM llm_providers WHERE id=? AND active=1', [$id]);
    return row('SELECT * FROM llm_providers WHERE is_default=1 AND active=1')
        ?? row('SELECT * FROM llm_providers WHERE active=1 ORDER BY id LIMIT 1');
}

/**
 * Run a completion against the configured provider.
 * Options: provider_id, model, max_tokens, temperature
 * Returns ['ok'=>bool, 'text'=>string, 'error'=>string]
 */
function llm_complete(string $system, string $user, array $opts = []): array {
    // Per-request override (set by admin/ai.php from the editor's model picker)
    if (!empty($GLOBALS['LLM_OVERRIDE'])) $opts = $opts + $GLOBALS['LLM_OVERRIDE'];
    $prov = llm_provider($opts['provider_id'] ?? null);
    if (!$prov || !$prov['api_key']) {
        return ['ok'=>false, 'text'=>'', 'error'=>'No LLM provider configured. Add one in Settings.'];
    }
    $model     = ($opts['model'] ?? '') !== '' ? $opts['model'] : $prov['default_model'];
    $maxTokens = (int)($opts['max_tokens'] ?? 8192); // generous: reasoning models (Kimi, o-series) spend tokens thinking
    $temp      = (float)($opts['temperature'] ?? 0.7);

    switch ($prov['provider']) {
        case 'anthropic': return _llm_anthropic($prov, $model, $system, $user, $maxTokens, $temp);
        case 'openai':    return _llm_openai($prov, $model, $system, $user, $maxTokens, $temp);
        case 'gemini':    return _llm_gemini($prov, $model, $system, $user, $maxTokens, $temp);
        case 'custom':    return _llm_openai($prov, $model, $system, $user, $maxTokens, $temp); // OpenAI-compatible
        default:          return ['ok'=>false, 'text'=>'', 'error'=>'Unknown provider type: ' . $prov['provider']];
    }
}

/** Test a provider config without saving */
function llm_test(string $provider, string $apiKey, string $model, string $baseUrl = ''): array {
    $prov = ['provider'=>$provider, 'api_key'=>$apiKey, 'base_url'=>$baseUrl];
    $system = 'You are a helpful assistant.';
    $user   = 'Reply with exactly: OK';
    switch ($provider) {
        case 'anthropic': return _llm_anthropic($prov, $model, $system, $user, 32, 0);
        case 'openai':    return _llm_openai($prov, $model, $system, $user, 1024, 0);
        case 'gemini':    return _llm_gemini($prov, $model, $system, $user, 32, 0);
        case 'custom':    return _llm_openai($prov, $model, $system, $user, 1024, 0);
    }
    return ['ok'=>false, 'text'=>'', 'error'=>'Unknown provider'];
}

/**
 * Ask the LLM for JSON output; parses the response robustly
 * (strips markdown fences, finds first { ... } block).
 */
function llm_json(string $system, string $user, array $opts = []): array {
    $r = llm_complete($system, $user, $opts);
    if (!$r['ok']) return $r;
    $text = trim($r['text']);
    // Strip markdown code fences
    if (preg_match('/```(?:json)?\s*([\s\S]*?)```/', $text, $m)) $text = trim($m[1]);
    // Fall back to extracting outermost JSON object/array
    if (!str_starts_with($text, '{') && !str_starts_with($text, '[')) {
        if (preg_match('/[\{\[][\s\S]*[\}\]]/', $text, $m)) $text = $m[0];
    }
    $data = json_decode($text, true);
    if ($data === null) {
        return ['ok'=>false, 'text'=>$r['text'], 'error'=>'LLM did not return valid JSON'];
    }
    return ['ok'=>true, 'data'=>$data, 'text'=>$r['text'], 'error'=>''];
}

// ── Provider implementations ──────────────────────────────────────────────

function _llm_anthropic(array $prov, string $model, string $system, string $user, int $maxTokens, float $temp): array {
    $url = ($prov['base_url'] ?: 'https://api.anthropic.com') . '/v1/messages';
    $payload = [
        'model'       => $model ?: 'claude-haiku-4-5',
        'max_tokens'  => $maxTokens,
        'temperature' => $temp,
        'system'      => $system,
        'messages'    => [['role'=>'user','content'=>$user]],
    ];
    $headers = [
        'Content-Type: application/json',
        'x-api-key: ' . $prov['api_key'],
        'anthropic-version: 2023-06-01',
    ];
    [$code, $body, $err] = _llm_http($url, $payload, $headers);
    if ($err) return ['ok'=>false,'text'=>'','error'=>"Connection error: $err"];
    $data = json_decode($body, true);
    if ($code !== 200) {
        return ['ok'=>false,'text'=>'','error'=>$data['error']['message'] ?? "Anthropic API error (HTTP $code)"];
    }
    return ['ok'=>true, 'text'=>$data['content'][0]['text'] ?? '', 'error'=>''];
}

function _llm_openai(array $prov, string $model, string $system, string $user, int $maxTokens, float $temp): array {
    // Accept a bare host (https://api.openai.com), a /v1 base (https://api.fireworks.ai/inference/v1),
    // or the full endpoint (…/chat/completions) — normalise to the full endpoint.
    $base = rtrim($prov['base_url'] ?: 'https://api.openai.com', '/');
    if (preg_match('#/chat/completions$#', $base))      $url = $base;
    elseif (preg_match('#/v\d+$#', $base))              $url = $base . '/chat/completions';
    else                                                $url = $base . '/v1/chat/completions';
    $payload = [
        'model'       => $model ?: 'gpt-4o-mini',
        'max_tokens'  => $maxTokens,
        'temperature' => $temp,
        'messages'    => [
            ['role'=>'system','content'=>$system],
            ['role'=>'user','content'=>$user],
        ],
    ];
    $headers = [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $prov['api_key'],
    ];
    [$code, $body, $err] = _llm_http($url, $payload, $headers);
    if ($err) return ['ok'=>false,'text'=>'','error'=>"Connection error: $err"];
    $data = json_decode($body, true);
    if ($code !== 200) {
        return ['ok'=>false,'text'=>'','error'=>$data['error']['message'] ?? "OpenAI API error (HTTP $code)"];
    }
    $text = $data['choices'][0]['message']['content'] ?? '';
    if (trim($text) === '') {
        $why = ($data['choices'][0]['finish_reason'] ?? '') === 'length'
            ? 'The model ran out of tokens while reasoning (finish_reason=length).'
            : 'The model returned an empty response.';
        return ['ok'=>false,'text'=>'','error'=>$why];
    }
    return ['ok'=>true, 'text'=>$text, 'error'=>''];
}

function _llm_gemini(array $prov, string $model, string $system, string $user, int $maxTokens, float $temp): array {
    $model = $model ?: 'gemini-2.0-flash';
    $base  = $prov['base_url'] ?: 'https://generativelanguage.googleapis.com';
    $url   = "$base/v1beta/models/$model:generateContent?key=" . urlencode($prov['api_key']);
    $payload = [
        'system_instruction' => ['parts'=>[['text'=>$system]]],
        'contents'           => [['role'=>'user','parts'=>[['text'=>$user]]]],
        'generationConfig'   => ['maxOutputTokens'=>$maxTokens, 'temperature'=>$temp],
    ];
    [$code, $body, $err] = _llm_http($url, $payload, ['Content-Type: application/json']);
    if ($err) return ['ok'=>false,'text'=>'','error'=>"Connection error: $err"];
    $data = json_decode($body, true);
    if ($code !== 200) {
        return ['ok'=>false,'text'=>'','error'=>$data['error']['message'] ?? "Gemini API error (HTTP $code)"];
    }
    $text = '';
    foreach (($data['candidates'][0]['content']['parts'] ?? []) as $part) $text .= $part['text'] ?? '';
    return ['ok'=>true, 'text'=>$text, 'error'=>''];
}

function _llm_http(string $url, array $payload, array $headers): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 90,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return [$code, $body ?: '', $err];
}
