<?php

declare(strict_types=1);

// GabayBatas AI Assistant. The app sends the question, the Legal Information
// context it found for it, and the earlier turns of the conversation; the
// Gemini key never leaves the server. The app saves the exchange itself
// through ai_message_save.php.

require_once __DIR__ . '/_bootstrap.php';

api_require_method('POST');

$user = api_current_user($conn);
if (!$user) {
    api_error('Unauthorized.', 401);
}

$configPath = __DIR__ . '/../../config/gemini.local.php';
if (!is_file($configPath)) {
    api_error('AI service is not configured.', 503);
}

$config = require $configPath;
$apiKey = trim((string)($config['api_key'] ?? ''));
$model = trim((string)($config['model'] ?? 'gemini-3.6-flash'));
if ($apiKey === '') {
    api_error('AI service is not configured.', 503);
}

$length = static fn(string $text): int => function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);

$payload = api_json_input();
$message = trim((string)($payload['message'] ?? ''));
if ($message === '') {
    api_error('Message cannot be empty.', 422);
}
if ($length($message) > 2000) {
    api_error('Message is too long. Please keep it under 2,000 characters.', 422);
}

// Legal Information articles the app matched to the question (optional).
$context = trim((string)($payload['context'] ?? ''));
if ($length($context) > 20000) {
    $context = function_exists('mb_substr') ? mb_substr($context, 0, 20000) : substr($context, 0, 20000);
}

// Earlier turns of this conversation: [{"role": "user"|"model", "text": "..."}], oldest first.
$contents = [];
$historyInput = is_array($payload['history'] ?? null) ? array_slice($payload['history'], -20) : [];
foreach ($historyInput as $turn) {
    $role = ($turn['role'] ?? '') === 'model' ? 'model' : 'user';
    $text = trim((string)($turn['text'] ?? ''));
    if ($text === '') {
        continue;
    }
    if ($length($text) > 6000) {
        $text = function_exists('mb_substr') ? mb_substr($text, 0, 6000) : substr($text, 0, 6000);
    }
    $contents[] = ['role' => $role, 'parts' => [['text' => $text]]];
}

// The articles go with the current question only, so the history stays short.
$prompt = $context === ''
    ? $message
    : "APPROVED GABAYBATAS LEGAL INFORMATION (from the app)\n{$context}\nEND OF APPROVED INFORMATION\n\nResident's question:\n{$message}";
$contents[] = ['role' => 'user', 'parts' => [['text' => $prompt]]];

$requestBody = [
    'system_instruction' => ['parts' => [['text' => require __DIR__ . '/../../includes/ai_instruction.php']]],
    'contents' => $contents,
    'generationConfig' => [
        'temperature' => 0.2,
        'maxOutputTokens' => 2200,
        // The facts come from the app's articles, so a low thinking level keeps replies fast.
        'thinkingConfig' => ['thinkingLevel' => 'low'],
    ],
];

@set_time_limit(90);
$callGemini = static function (string $model, int $timeout) use ($apiKey, $requestBody): array {
    $ch = curl_init(
        'https://generativelanguage.googleapis.com/v1beta/models/'
        . rawurlencode($model)
        . ':generateContent'
    );
    if ($ch === false) {
        return [false, 'curl_init failed', 0];
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $apiKey],
        CURLOPT_POSTFIELDS => json_encode($requestBody, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    ]);
    $raw = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$raw, $error, $status];
};

// The free tier gives each model its own daily allowance, so when a model is out of
// replies or overloaded, the next model in the list answers instead. The list comes from
// 'models' in config/gemini.local.php (best first); older configs use 'model' + 'fallback_model'.
$configured = is_array($config['models'] ?? null)
    ? $config['models']
    : [$model, (string)($config['fallback_model'] ?? 'gemini-3.8-flash')];
$models = array_values(array_unique(array_filter(array_map(
    static fn($m): string => trim((string)$m),
    $configured
))));
if (!$models) {
    api_error('AI service is not configured.', 503);
}
// The web host stops waiting after about a minute (HTTP 504), so the whole search for an
// answer must end within 45 seconds: each model gets at most 20 seconds, and a busy model is
// skipped at once for the next one instead of being retried.
$budget = 45;
$perModel = 20;

// Models that just failed are skipped for a while, so only the first question pays the wait:
// busy or too slow for 5 minutes, out of daily replies until Google resets the free tier
// (midnight Pacific time). Kept in a small file; if it cannot be read, every model is tried.
$statusFile = __DIR__ . '/../../storage/ai_model_status.json';
$skipUntil = is_file($statusFile) ? (array)json_decode((string)@file_get_contents($statusFile), true) : [];
$now = time();
$skipUntil = array_filter($skipUntil, static fn($until): bool => (int)$until > $now);
$available = array_values(array_filter($models, static fn(string $m): bool => !isset($skipUntil[$m])));
// If every model is marked, try them all anyway rather than refusing.
$tryList = $available ?: $models;
$markSkip = static function (string $model, bool $daily) use (&$skipUntil): void {
    $skipUntil[$model] = $daily
        ? (new DateTimeImmutable('tomorrow', new DateTimeZone('America/Los_Angeles')))->getTimestamp()
        : time() + 300;
};

$startedAt = microtime(true);
[$rawResponse, $curlError, $httpStatus] = [false, 'no model was tried', 0];
// A model skipped as busy (not out of replies) may answer again soon, so the "today's limit"
// message is only right when every skipped model is out of daily replies.
$allDailyLimited = true;
foreach (array_diff($models, $tryList) as $skipped) {
    if ((int)$skipUntil[$skipped] <= $now + 300) {
        $allDailyLimited = false;
    }
}
foreach ($tryList as $tryModel) {
    $remaining = (int)floor($budget - (microtime(true) - $startedAt));
    if ($remaining < 6) {
        $allDailyLimited = false;
        break;
    }
    [$rawResponse, $curlError, $httpStatus] = $callGemini($tryModel, min($perModel, $remaining));
    $isDailyLimit = $httpStatus === 429 && stripos((string)$rawResponse, 'per day') !== false;
    // With only one model configured, a momentary "busy" gets one more try.
    if (count($tryList) === 1 && $curlError === '' && in_array($httpStatus, [429, 500, 503], true)
        && !$isDailyLimit && $budget - (microtime(true) - $startedAt) > 15) {
        sleep(2);
        [$rawResponse, $curlError, $httpStatus] = $callGemini($tryModel, $perModel);
        $isDailyLimit = $httpStatus === 429 && stripos((string)$rawResponse, 'per day') !== false;
    }
    if ($rawResponse === false || $curlError !== '') {
        error_log('GabayBatas AI: Gemini ' . $tryModel . ' connection error: ' . $curlError);
        $allDailyLimited = false;
        $markSkip($tryModel, false);
        continue;
    }
    if ($httpStatus >= 200 && $httpStatus < 300) {
        $model = $tryModel;
        unset($skipUntil[$tryModel]);
        break;
    }
    $allDailyLimited = $allDailyLimited && $isDailyLimit;
    $markSkip($tryModel, $isDailyLimit);
    error_log('GabayBatas AI: Gemini ' . $tryModel . ' HTTP ' . $httpStatus);
}
if (is_dir(dirname($statusFile))) {
    @file_put_contents($statusFile, json_encode($skipUntil), LOCK_EX);
}

if ($rawResponse === false || $curlError !== '') {
    api_error('The AI assistant is temporarily unavailable. Please try again.', 502);
}

$response = json_decode((string)$rawResponse, true);
if (!is_array($response)) {
    api_error('The AI assistant returned an invalid response.', 502);
}

if ($httpStatus < 200 || $httpStatus >= 300) {
    $providerMessage = trim((string)($response['error']['message'] ?? ''));
    error_log('GabayBatas AI: Gemini HTTP ' . $httpStatus . ': ' . $providerMessage);
    // The free tier allows a fixed number of replies per day for each model.
    if ($allDailyLimited) {
        api_error("The AI assistant has reached today's limit. Please try again tomorrow.", 429);
    }
    api_error(in_array($httpStatus, [429, 503], true)
        ? 'The AI assistant is busy right now. Please try again in a moment.'
        : 'The AI assistant could not answer right now. Please try again.', 502);
}

// Join the text parts (thinking parts are not returned as text).
$reply = '';
foreach ((array)($response['candidates'][0]['content']['parts'] ?? []) as $part) {
    if (empty($part['thought'])) {
        $reply .= (string)($part['text'] ?? '');
    }
}
$reply = trim($reply);
// Apps before 1.0.2 cannot show the Submit a Case button, so they get the reply without its tag.
if (empty($payload['submit_button'])) {
    $reply = trim((string)preg_replace('/\s*\[SUBMIT_CASE:?[^\]]*\]/u', '', $reply));
}
if ($reply === '') {
    api_error('The AI assistant returned an empty response.', 502);
}

api_success([
    'message' => 'AI response generated.',
    'data' => [
        'reply' => $reply,
        'model' => $model,
    ],
]);
