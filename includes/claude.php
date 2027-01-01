<?php

declare(strict_types=1);

const CLAUDE_LIMITS = [
    'requests_per_hour' => 40,
    'requests_per_day' => 120,
    'searches_per_day' => 45,
    'tokens_per_day' => 1500000,
];

function claude_available(): bool
{
    return trim((string) (scout_config()['anthropic_api_key'] ?? '')) !== '' && claude_lock() === '';
}

function claude_lock(): string
{
    return (string) setting_get('claude_locked', '');
}

/**
 * Reserve one Claude request against the usage limits. Going over a limit
 * disconnects Claude until it is reconnected from the server command line.
 */
function claude_reserve(int $searches): ?int
{
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        if (claude_lock() !== '') {
            $pdo->exec('COMMIT');
            return null;
        }
        $now = time();
        $pdo->prepare('DELETE FROM claude_usage WHERE at < ?')->execute([$now - 86400]);
        $stmt = $pdo->prepare('SELECT COALESCE(SUM(at >= ?), 0) AS hour, COUNT(*) AS day, COALESCE(SUM(searches), 0) AS searches, COALESCE(SUM(tokens), 0) AS tokens FROM claude_usage');
        $stmt->execute([$now - 3600]);
        $used = $stmt->fetch();

        $reason = match (true) {
            $used['hour'] >= CLAUDE_LIMITS['requests_per_hour'] => 'too many requests in an hour',
            $used['day'] >= CLAUDE_LIMITS['requests_per_day'] => 'too many requests in a day',
            $used['searches'] + $searches > CLAUDE_LIMITS['searches_per_day'] => 'too many web searches in a day',
            $used['tokens'] >= CLAUDE_LIMITS['tokens_per_day'] => 'too many tokens used in a day',
            default => '',
        };
        if ($reason !== '') {
            setting_set('claude_locked', now_iso() . ': ' . $reason);
            $pdo->exec('COMMIT');
            return null;
        }
        $pdo->prepare('INSERT INTO claude_usage(at, searches) VALUES(?, ?)')->execute([$now, $searches]);
        $id = (int) $pdo->lastInsertId();
        $pdo->exec('COMMIT');
        return $id;
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

function claude_record_usage(int $id, array $usage): void
{
    $tokens = (int) ($usage['input_tokens'] ?? 0) + (int) ($usage['output_tokens'] ?? 0)
        + (int) ($usage['cache_creation_input_tokens'] ?? 0) + (int) ($usage['cache_read_input_tokens'] ?? 0);
    $searches = (int) ($usage['server_tool_use']['web_search_requests'] ?? 0);
    db()->prepare('UPDATE claude_usage SET tokens = ?, searches = ? WHERE id = ?')->execute([$tokens, $searches, $id]);
}

/**
 * Send one Messages API request, resuming paused server-tool turns.
 * Returns ['text' => string, 'blocks' => array] or null on failure.
 */
function claude_request(string $system, string|array $user, array $options = []): ?array
{
    if (!claude_available()) {
        return null;
    }

    $config = scout_config();
    $timeout = (int) ($options['timeout'] ?? 60);
    $deadline = microtime(true) + $timeout;
    $payload = [
        'model' => $config['anthropic_model'],
        // Thinking is always on for current models and counts toward max_tokens.
        'max_tokens' => max(4000, (int) ($options['max_tokens'] ?? 4000)),
        'output_config' => ['effort' => $options['effort'] ?? 'low'],
        'system' => $system,
        'messages' => [['role' => 'user', 'content' => $user]],
    ];
    if (!empty($options['tools'])) {
        $payload['tools'] = $options['tools'];
    }

    $searches = 0;
    foreach ($options['tools'] ?? [] as $tool) {
        if (($tool['name'] ?? '') === 'web_search') {
            $searches += (int) ($tool['max_uses'] ?? 0);
        }
    }

    $blocks = [];
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $remaining = (int) ceil($deadline - microtime(true));
        if ($remaining < 5) {
            break;
        }
        $usageId = claude_reserve($searches);
        if ($usageId === null) {
            return null;
        }
        suggestion_job_step('waiting for Claude');
        $response = http_post_json('https://api.anthropic.com/v1/messages', $payload, [
            'x-api-key: ' . trim((string) $config['anthropic_api_key']),
            'anthropic-version: ' . $config['anthropic_version'],
        ], $remaining);

        $json = json_decode($response['body'], true);
        if (!$response['ok'] || !is_array($json) || !is_array($json['content'] ?? null)) {
            $detail = is_array($json) ? (string) ($json['error']['message'] ?? '') : (string) $response['error'];
            $message = trim('Claude request failed (' . $response['status'] . '). ' . mb_substr($detail, 0, 200));
            setting_set('last_claude_error', $message);
            job_log_failure('claude', $message);
            return null;
        }

        claude_record_usage($usageId, is_array($json['usage'] ?? null) ? $json['usage'] : []);

        foreach ($json['content'] as $block) {
            $blocks[] = $block;
        }

        if (($json['stop_reason'] ?? '') !== 'pause_turn') {
            break;
        }
        // Resend the paused turn unchanged so server tools can continue.
        $payload['messages'] = [
            ['role' => 'user', 'content' => $user],
            ['role' => 'assistant', 'content' => array_map('claude_preserve_objects', $blocks)],
        ];
    }

    $text = '';
    foreach ($blocks as $block) {
        if (($block['type'] ?? '') === 'text') {
            $text .= (string) ($block['text'] ?? '');
        }
    }

    setting_set('last_claude_error', '');
    return ['text' => trim($text), 'blocks' => $blocks];
}

function claude_preserve_objects(array $block): array
{
    if (array_key_exists('input', $block) && $block['input'] === []) {
        $block['input'] = new stdClass();
    }
    return $block;
}

function claude_complete(string $system, string|array $user, int $maxTokens = 4000): ?string
{
    $result = claude_request($system, $user, ['max_tokens' => $maxTokens]);
    $text = $result['text'] ?? '';
    return $text !== '' ? $text : null;
}

function claude_extract_json(string $text): ?array
{
    $candidates = [];
    if (preg_match_all('/```(?:json)?\s*(.*?)```/s', $text, $matches)) {
        $candidates = array_reverse($matches[1]);
    }
    $candidates[] = $text;

    foreach ($candidates as $candidate) {
        $candidate = trim($candidate);
        $decoded = json_decode($candidate, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        $end = strrpos($candidate, '}');
        if ($end === false) {
            continue;
        }
        $offset = 0;
        while (($start = strpos($candidate, '{', $offset)) !== false && $start < $end) {
            $decoded = json_decode(substr($candidate, $start, $end - $start + 1), true);
            if (is_array($decoded)) {
                return $decoded;
            }
            $offset = $start + 1;
        }
    }
    return null;
}

/** Download a product photo for Claude, or null when it cannot be read. */
function claude_image_from_url(string $url): ?array
{
    $url = safe_link($url);
    if ($url === '' || !is_public_url($url)) {
        return null;
    }
    $page = http_get($url, 12);
    $type = claude_image_type($page['body']);
    if (!$page['ok'] || $type === '' || strlen($page['body']) > 4_500_000) {
        return null;
    }
    return [
        'type' => 'image',
        'source' => ['type' => 'base64', 'media_type' => $type, 'data' => base64_encode($page['body'])],
    ];
}

function claude_image_type(string $bytes): string
{
    return match (true) {
        str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
        str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'image/png',
        str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a') => 'image/gif',
        str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
        default => '',
    };
}

function claude_json(string $system, string|array $user, int $maxTokens = 4000): ?array
{
    $text = claude_complete($system . "\nReply with a single JSON object only.", $user, $maxTokens);
    return $text === null ? null : claude_extract_json($text);
}

function claude_web_tools(int $searches = 3, int $fetches = 0): array
{
    $tools = [[
        'type' => 'web_search_20260318',
        'name' => 'web_search',
        'allowed_callers' => ['direct'],
        'max_uses' => $searches,
        'user_location' => ['type' => 'approximate', 'country' => 'GB', 'timezone' => 'Europe/London'],
    ]];
    if ($fetches > 0) {
        $tools[] = [
            'type' => 'web_fetch_20260318',
            'name' => 'web_fetch',
            'allowed_callers' => ['direct'],
            'max_uses' => $fetches,
            'max_content_tokens' => 6000,
        ];
    }
    return $tools;
}

/**
 * Run a web-search request and return the parsed JSON plus the URLs the
 * search tool actually returned, so invented links can be rejected.
 */
function claude_search_json(string $system, string $user, int $searches = 3, int $fetches = 0, int $timeout = 90): ?array
{
    $result = claude_request(
        $system . "\nWhen you are done, finish with a single JSON object inside a ```json code block.",
        $user,
        ['tools' => claude_web_tools($searches, $fetches), 'max_tokens' => 8000, 'timeout' => $timeout]
    );
    if ($result === null) {
        return null;
    }

    $sources = [];
    foreach ($result['blocks'] as $block) {
        $type = $block['type'] ?? '';
        if ($type === 'web_search_tool_result' && is_array($block['content'] ?? null)) {
            foreach ($block['content'] as $item) {
                if (is_array($item) && !empty($item['url'])) {
                    $sources[url_key((string) $item['url'])] = ['url' => (string) $item['url'], 'title' => (string) ($item['title'] ?? '')];
                }
            }
        } elseif ($type === 'web_fetch_tool_result' && !empty($block['content']['url'])) {
            $sources[url_key((string) $block['content']['url'])] = ['url' => (string) $block['content']['url'], 'title' => ''];
        } elseif ($type === 'text') {
            foreach ($block['citations'] ?? [] as $citation) {
                if (!empty($citation['url'])) {
                    $sources[url_key((string) $citation['url'])] ??= ['url' => (string) $citation['url'], 'title' => (string) ($citation['title'] ?? '')];
                }
            }
        }
    }

    $json = claude_extract_json($result['text']);
    if ($json === null) {
        setting_set('last_claude_error', 'Claude did not return usable search results.');
        return null;
    }
    return ['json' => $json, 'sources' => $sources];
}

function url_key(string $url): string
{
    $parts = parse_url(trim($url));
    if (!$parts || empty($parts['host'])) {
        return '';
    }
    $host = preg_replace('/^www\./', '', strtolower($parts['host']));
    $path = rtrim($parts['path'] ?? '', '/');
    return $host . strtolower($path);
}

function json_for_prompt(mixed $value): string
{
    return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}
