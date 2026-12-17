<?php
declare(strict_types=1);

$envFile = dirname(__DIR__) . '/.env';
$fileEnv = [];
if (is_file($envFile) && is_readable($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $trimmed, 2);
        $k = trim($k);
        $v = trim($v, " \t\n\r\0\x0B\"'");
        if ($k !== '') {
            $fileEnv[$k] = $v;
        }
    }
}

$getEnv = static function (string $key, string $default = '') use ($fileEnv): string {
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return (string)$val;
    }
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return (string)$_ENV[$key];
    }
    return $fileEnv[$key] ?? $default;
};

$provider = strtolower(trim($getEnv('AI_PROVIDER')));
$openaiKey = $getEnv('OPENAI_API_KEY');
$groqKey = $getEnv('GROQ_API_KEY');
$grokKey = $getEnv('XAI_API_KEY') ?: $getEnv('GROK_API_KEY');
$geminiKey = $getEnv('GEMINI_API_KEY');
$anthropicKey = $getEnv('ANTHROPIC_API_KEY');
$genericKey = $getEnv('AI_API_KEY');
$ollamaModel = $getEnv('OLLAMA_MODEL');
$ollamaUrl = $getEnv('OLLAMA_BASE_URL');

if ($provider === '') {
    if ($openaiKey !== '') {
        $provider = 'openai';
    } elseif ($groqKey !== '') {
        $provider = 'groq';
    } elseif ($grokKey !== '') {
        $provider = 'grok';
    } elseif ($geminiKey !== '') {
        $provider = 'gemini';
    } elseif ($anthropicKey !== '') {
        $provider = 'anthropic';
    } elseif ($ollamaModel !== '' || $ollamaUrl !== '') {
        $provider = 'ollama';
    }
}

$apiKey = $genericKey;
if ($apiKey === '') {
    $apiKey = match ($provider) {
        'openai' => $openaiKey,
        'groq' => $groqKey,
        'grok' => $grokKey,
        'gemini' => $geminiKey,
        'anthropic' => $anthropicKey,
        default => '',
    };
}

$defaultModels = [
    'openai' => 'gpt-4o-mini',
    'groq' => 'llama-3.3-70b-versatile',
    'grok' => 'grok-3-mini',
    'gemini' => 'gemini-2.5-flash',
    'anthropic' => 'claude-3-5-sonnet-latest',
    'ollama' => $ollamaModel !== '' ? $ollamaModel : 'llama3.1',
];

$defaultUrls = [
    'openai' => 'https://api.openai.com/v1',
    'groq' => 'https://api.groq.com/openai/v1',
    'grok' => 'https://api.x.ai/v1',
    'gemini' => 'https://generativelanguage.googleapis.com/v1beta',
    'anthropic' => 'https://api.anthropic.com/v1',
    'ollama' => $ollamaUrl !== '' ? $ollamaUrl : 'http://127.0.0.1:11434',
];

return [
    'provider' => $provider,
    'api_key' => $apiKey,
    'model' => $getEnv('AI_MODEL', $defaultModels[$provider] ?? ''),
    'base_url' => rtrim($getEnv('AI_BASE_URL', $defaultUrls[$provider] ?? ''), '/'),
    'timeout_sec' => max(10, min(120, (int)$getEnv('AI_TIMEOUT_SEC', '45'))),
    'max_tool_rounds' => 6,
    'rate_limit_per_min' => max(3, min(120, (int)$getEnv('AI_RATE_LIMIT_PER_MIN', '20'))),
];
