<?php

declare(strict_types=1);

const ERROR_LOG_BYTES = 1000000;

/**
 * Errors go in a file beside the database, one JSON object per line. A file still works
 * when the database is the thing that has failed, and two processes can write at once.
 */
function error_log_path(): string
{
    return dirname((string) scout_config()['db_path']) . '/errors.log';
}

/** Record every crash and warning, whichever page, request or job it happens in. */
function errors_install(): void
{
    if (PHP_SAPI !== 'cli') {
        ini_set('display_errors', '0');
    }
    set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
        static $seen = [];
        $detail = $message . ' in ' . basename($file) . ':' . $line;
        // Calls marked with @ expect to fail, and one bad line in a loop is only worth recording once.
        if ((error_reporting() & $severity) && !isset($seen[$detail]) && count($seen) < 20) {
            $seen[$detail] = true;
            error_record(error_source(), $detail, 'warning', error_trace((new Exception())->getTrace()));
        }
        return false;
    });
    set_exception_handler(function (Throwable $e): void {
        error_record(error_source(), job_error_detail($e), 'crash', error_trace_of($e));
        error_respond(job_error_detail($e));
        exit(1);
    });
    register_shutdown_function(function (): void {
        $error = error_get_last();
        if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_RECOVERABLE_ERROR], true)) {
            error_record(error_source(), job_fatal_detail(), 'crash');
            error_respond(job_fatal_detail());
        }
    });
}

/** Which part of the scout is running. */
function error_source(): string
{
    $script = basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if ($script === 'cron.php') {
        return 'weekly check';
    }
    if ($script === 'job-worker.php') {
        return JOBS[$_SERVER['argv'][1] ?? '']['name'] ?? 'background job';
    }
    if (PHP_SAPI === 'cli') {
        return $script;
    }
    return isset($_GET['api']) ? 'app' : 'website';
}

/** What was asked for. Leaves out the full address and form contents, which can hold passwords and tokens. */
function error_request(): string
{
    if (PHP_SAPI === 'cli') {
        return '';
    }
    $word = fn(mixed $value) => is_string($value) ? mb_substr(preg_replace('/[^\w-]/', '', $value) ?? '', 0, 40) : '';
    $parts = [(string) ($_SERVER['REQUEST_METHOD'] ?? '')];
    foreach (['api' => $_GET['api'] ?? '', 'page' => isset($_GET['api']) ? '' : scout_page(), 'action' => $_POST['action'] ?? ''] as $name => $value) {
        if ($word($value) !== '') {
            $parts[] = $name . ' ' . $word($value);
        }
    }
    return implode(', ', $parts);
}

/** The path to the failure, without argument values, since those can hold private text. */
function error_trace(array $frames): array
{
    $out = [];
    foreach (array_slice($frames, 0, 15) as $frame) {
        $where = isset($frame['file']) ? basename($frame['file']) . ':' . ($frame['line'] ?? 0) : 'php';
        $out[] = $where . ' ' . ($frame['class'] ?? '') . ($frame['type'] ?? '') . preg_replace('/\{closure.*\}/', '{closure}', $frame['function'] ?? '') . '()';
    }
    return $out;
}

function error_trace_of(Throwable $e): array
{
    $out = error_trace($e->getTrace());
    if ($e->getPrevious()) {
        $out[] = 'caused by ' . job_error_detail($e->getPrevious());
        array_push($out, ...error_trace($e->getPrevious()->getTrace()));
    }
    return $out;
}

function error_record(string $source, string $detail, string $kind = 'failure', array $trace = []): void
{
    static $last = '';
    // A crash inside a background job is reported by the job and by the crash handler.
    if ($kind !== 'warning' && $detail === $last && $detail !== '' && error_get_last() !== null) {
        return;
    }
    $last = $kind === 'warning' ? $last : $detail;
    $entry = ['at' => gmdate('c'), 'job' => $source, 'kind' => $kind, 'detail' => mb_substr($detail, 0, 1000), 'request' => error_request(), 'trace' => $trace];
    $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    $path = error_log_path();
    if ((int) @filesize($path) > ERROR_LOG_BYTES) {
        @rename($path, $path . '.old');
    }
    if (@file_put_contents($path, $line, FILE_APPEND | LOCK_EX) === false) {
        error_log('Clothing scout, ' . $source . ': ' . $detail);
        return;
    }
    clearstatcache(true, $path);
    @chmod($path, 0600);
}

/** The latest errors, newest first. */
function errors_recent(int $limit = 50): array
{
    // Failures recorded before the file existed.
    $before = json_decode((string) setting_get('job_failures', '[]'), true) ?: [];
    $entries = array_reverse($before);
    $path = error_log_path();
    foreach ([$path . '.old', $path] as $file) {
        $size = (int) @filesize($file);
        if ($size === 0) {
            continue;
        }
        $text = (string) @file_get_contents($file, false, null, max(0, $size - 300000));
        foreach (explode("\n", $text) as $line) {
            $entry = json_decode($line, true);
            if (isset($entry['cleared'])) {
                $entries = [];
            } elseif (is_array($entry) && isset($entry['at'], $entry['detail'])) {
                $entries[] = $entry;
            }
        }
    }
    return array_slice(array_reverse($entries), 0, $limit);
}

/** Empty the list. Earlier entries stay in the file, in case they are needed to trace a fault. */
function errors_clear(): bool
{
    $line = json_encode(['cleared' => gmdate('c')]) . "\n";
    return @file_put_contents(error_log_path(), $line, FILE_APPEND | LOCK_EX) !== false;
}

/** Failures since the Feedback page was last opened. Warnings are listed there but not counted. */
function errors_new_count(): int
{
    $seen = setting_get('errors_seen_at');
    if ($seen === null) {
        errors_mark_seen();
        return 0;
    }
    return count(array_filter(errors_recent(), fn($entry) => ($entry['kind'] ?? '') !== 'warning' && $entry['at'] > $seen));
}

function errors_mark_seen(): void
{
    setting_set('errors_seen_at', gmdate('c'));
}

/** Tell the browser or phone that something went wrong, without showing private details. */
function error_respond(string $detail): void
{
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'The scout stopped: ' . $detail . "\nLogged in " . error_log_path() . "\n");
        return;
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
    if (in_array(error_source(), ['app', 'weekly check'], true) || scout_page() === 'status') {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['ok' => false, 'error' => 'Something went wrong. The details were saved in the error log.']);
        return;
    }
    echo '<div style="font:16px/1.5 Palatino,serif;max-width:480px;margin:48px auto;padding:20px"><h1>Something went wrong</h1>'
        . '<p>The details were saved under Recent errors on the Feedback page.</p><p><a href="' . htmlspecialchars(scout_url('suggestions')) . '">Back to Suggestions</a></p></div>';
}
