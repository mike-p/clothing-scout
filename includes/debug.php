<?php

declare(strict_types=1);

/**
 * A read-only look at what background jobs did and what went wrong, for debugging away from the
 * computer. It needs its own long key, kept beside the database in debug.key and sent in the
 * X-Scout-Debug-Key header. Without that file the view does not exist. Nothing here may call
 * job_get() or anything else that changes a job, setting or list.
 */
const DEBUG_KEY_MIN = 32;
const DEBUG_TRIES = 10;
const DEBUG_WINDOW = 900;

function debug_handle(): void
{
    header('Cache-Control: no-store');
    [$status, $payload] = debug_respond((string) ($_SERVER['REQUEST_METHOD'] ?? ''), (string) ($_SERVER['HTTP_X_SCOUT_DEBUG_KEY'] ?? ''));
    api_json($payload, $status);
}

/** The status and reply for a request, given how it was made and the key it sent. */
function debug_respond(string $method, string $sent): array
{
    $dir = dirname((string) scout_config()['db_path']);
    $key = trim((string) @file_get_contents($dir . '/debug.key'));
    if (strlen($key) < DEBUG_KEY_MIN) {
        return [404, ['ok' => false, 'error' => 'Unknown request.']];
    }
    if ($method !== 'GET') {
        return [405, ['ok' => false, 'error' => 'Read only.']];
    }
    $file = $dir . '/debug-failures';
    $failures = array_values(array_filter(
        array_map('intval', explode("\n", (string) @file_get_contents($file))),
        fn($at) => $at > time() - DEBUG_WINDOW
    ));
    if (count($failures) >= DEBUG_TRIES) {
        return [429, ['ok' => false, 'error' => 'Too many wrong keys. Try again later.']];
    }
    if (!hash_equals($key, $sent)) {
        $failures[] = time();
        @file_put_contents($file, implode("\n", $failures), LOCK_EX);
        return [401, ['ok' => false, 'error' => 'Wrong key.']];
    }
    return [200, debug_report()];
}

/** Take out anything that could be an address, key or token. */
function debug_clean(string $text): string
{
    return preg_replace(
        ['/[\w.+-]+@[\w-]+(\.[\w-]+)+/', '/(https?:\/\/[^\s?#"\']+)[?#][^\s"\']*/', '/\bsk-[\w-]{8,}/', '/\bBearer\s+\S+/i', '/\$2[aby]\$\S+/', '/\b(?=[\w-]*\d)[\w-]{32,}\b/', '/\b(password|token|secret|key)=\S+/i'],
        ['[email]', '$1', '[redacted]', 'Bearer [redacted]', '[redacted]', '[redacted]', '$1=[redacted]'],
        mb_scrub($text)
    ) ?? '[unreadable]';
}

/** The last lines of a file in the data folder. */
function debug_tail(string $path, int $lines): array
{
    $size = (int) @filesize($path);
    if ($size === 0) {
        return [];
    }
    $text = (string) @file_get_contents($path, false, null, max(0, $size - 200000));
    return array_slice(explode("\n", trim($text)), -$lines);
}

/** Errors newest first, including those hidden by Clear. */
function debug_errors(int $limit = 100): array
{
    $entries = [];
    $path = error_log_path();
    $older = json_decode((string) setting_get('job_failures', '[]'), true) ?: [];
    $lines = array_merge(array_map('json_encode', array_reverse($older)), debug_tail($path . '.old', $limit), debug_tail($path, $limit * 2));
    foreach ($lines as $line) {
        $entry = json_decode((string) $line, true);
        if (isset($entry['cleared'])) {
            $entries = array_map(fn($e) => ['cleared' => true] + $e, $entries);
        } elseif (is_array($entry) && isset($entry['at'], $entry['detail'])) {
            $entries[] = [
                'cleared' => false,
                'at' => (string) $entry['at'],
                'job' => (string) ($entry['job'] ?? ''),
                'kind' => (string) ($entry['kind'] ?? ''),
                'detail' => debug_clean((string) $entry['detail']),
                'request' => debug_clean((string) ($entry['request'] ?? '')),
                'trace' => array_map(fn($frame) => debug_clean((string) $frame), (array) ($entry['trace'] ?? [])),
            ];
        }
    }
    return array_slice(array_reverse($entries), 0, $limit);
}

function debug_report(): array
{
    $dir = dirname((string) scout_config()['db_path']);
    $jobs = [];
    $output = [];
    foreach (JOBS as $key => $about) {
        $job = json_decode((string) setting_get($key, '{}'), true) ?: [];
        // Only named fields: a job can also hold what was typed into it.
        $jobs[$key] = array_intersect_key($job, array_flip(['id', 'state', 'started', 'finished', 'step', 'step_at', 'memory', 'reserved', 'count']));
        if (isset($jobs[$key]['step'])) {
            $jobs[$key]['step'] = debug_clean((string) $jobs[$key]['step']);
        }
        $output[$key] = array_map('debug_clean', debug_tail($dir . '/' . $key . '.out', 20));
    }
    $trail = array_values(array_filter(array_map(fn($line) => json_decode($line, true), debug_tail($dir . '/jobs.log', 200)), 'is_array'));
    return [
        'ok' => true,
        'now' => gmdate('c'),
        'jobs' => $jobs,
        'steps' => array_map(fn($row) => isset($row['step']) ? ['step' => debug_clean((string) $row['step'])] + $row : $row, $trail),
        'errors' => debug_errors(),
        'output' => $output,
        'claude_locked' => debug_clean((string) setting_get('claude_locked', '')),
        'last_claude_error' => debug_clean((string) setting_get('last_claude_error', '')),
    ];
}
