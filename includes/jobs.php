<?php

declare(strict_types=1);

const SUGGESTION_JOB_TIMEOUT = 300;
/** No single step should take this long, so a search that has gone quiet has stopped. */
const SUGGESTION_JOB_QUIET = 150;

/** Record a failure that was handled, with the path to it when there is one. */
function job_log_failure(string $job, string $detail, ?Throwable $e = null): void
{
    error_record($job, $detail, 'failure', $e ? error_trace_of($e) : []);
}

function job_error_detail(Throwable $e): string
{
    return get_class($e) . ': ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine();
}

function job_fatal_detail(): string
{
    $error = error_get_last();
    return $error ? $error['message'] . ' in ' . basename($error['file']) . ':' . $error['line'] : 'Stopped without an error message.';
}

function suggestion_job(): array
{
    $job = json_decode((string) setting_get('suggestion_job', '{}'), true);
    $job = is_array($job) ? $job : [];
    if (in_array($job['state'] ?? '', ['queued', 'running'], true) && (time() - (int) ($job['started'] ?? 0) > SUGGESTION_JOB_TIMEOUT
        || (!empty($job['step_at']) && time() - (int) $job['step_at'] > SUGGESTION_JOB_QUIET))) {
        $step = !empty($job['step']) ? ' Last step: ' . $job['step'] . ' at ' . gmdate('H:i:s', (int) $job['step_at']) . ' UTC, using ' . ($job['memory'] ?? 0) . ' MB.' : '';
        job_log_failure('suggestions', 'Stopped without finishing while ' . $job['state'] . '.' . $step);
        $job['state'] = 'failed';
        $job['message'] = 'The last search took too long and stopped. Try again.';
        suggestion_job_save($job);
    }
    return $job;
}

function suggestion_job_save(array $job): void
{
    setting_set('suggestion_job', json_encode($job));
}

/** Note what the search in this process is doing, so one that dies can be traced. Does nothing elsewhere. */
function suggestion_job_step(string $step, ?string $start = null): void
{
    static $id = '';
    if ($start !== null) {
        $id = $start;
    }
    if ($id === '') {
        return;
    }
    $job = suggestion_job();
    if (($job['id'] ?? '') === $id && ($job['state'] ?? '') === 'running') {
        suggestion_job_save(['step' => $step, 'step_at' => time(), 'memory' => (int) round(memory_get_peak_usage(true) / 1048576)] + $job);
    }
}

function suggestion_job_active(?array $job = null): bool
{
    $job ??= suggestion_job();
    return in_array($job['state'] ?? '', ['queued', 'running'], true);
}

/** Queue a background search. Returns false when one is already under way. */
function suggestion_job_queue(bool $wide): ?string
{
    suggestions_new_count();
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        if (suggestion_job_active()) {
            $pdo->exec('COMMIT');
            return null;
        }
        $id = bin2hex(random_bytes(8));
        suggestion_job_save(['id' => $id, 'state' => 'queued', 'wide' => $wide, 'started' => time()]);
        $pdo->exec('COMMIT');
        return $id;
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

function suggestion_job_claim(string $id): ?array
{
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $job = suggestion_job();
        if (($job['id'] ?? '') !== $id || ($job['state'] ?? '') !== 'queued') {
            $pdo->exec('COMMIT');
            return null;
        }
        $job['state'] = 'running';
        suggestion_job_save($job);
        $pdo->exec('COMMIT');
        return $job;
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

function suggestion_job_run(string $id): void
{
    $job = suggestion_job_claim($id);
    if ($job === null) {
        return;
    }
    register_shutdown_function(function () use ($id) {
        $current = suggestion_job();
        if (($current['id'] ?? '') === $id && ($current['state'] ?? '') === 'running') {
            job_log_failure('suggestions', job_fatal_detail());
            suggestion_job_save(['state' => 'failed', 'message' => 'The search stopped unexpectedly. Try again.'] + $current);
        }
    });
    try {
        suggestion_job_step('starting', $id);
        $count = suggestions_generate(6, !empty($job['wide']));
        $result = [
            'state' => 'done',
            'count' => $count,
            'message' => $count ? 'Fresh suggestions are ready.' : 'No new suggestions found. Try adding a brand on your Profile.',
        ];
    } catch (Throwable $e) {
        job_log_failure('suggestions', job_error_detail($e), $e);
        $result = ['state' => 'failed', 'message' => 'The search stopped unexpectedly. Try again.'];
    }
    suggestion_job_save($result + ['finished' => time()] + $job);
}

/** Hand back the outcome of a finished search once. */
function suggestion_job_take_message(): string
{
    $job = suggestion_job();
    if (!in_array($job['state'] ?? '', ['done', 'failed'], true) || empty($job['message'])) {
        return '';
    }
    $message = (string) $job['message'];
    $job['message'] = '';
    suggestion_job_save($job);
    return $message;
}

function suggestion_job_cli(): string
{
    if (!function_exists('exec') || in_array('exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true)) {
        return '';
    }
    $version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    $candidates = in_array(PHP_SAPI, ['cli', 'cli-server'], true) ? [PHP_BINARY] : [];
    array_push($candidates, "/usr/bin/php{$version}-cli", PHP_BINDIR . '/php', "/usr/bin/php{$version}", '/usr/bin/php');
    foreach ($candidates as $path) {
        if ($path !== '' && @is_executable($path)) {
            return $path;
        }
    }
    return '';
}

/** Start the search in a separate process. Returns false if it could not be started. */
function suggestion_job_spawn(string $id): bool
{
    $php = suggestion_job_cli();
    if ($php === '') {
        return false;
    }
    $command = escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/suggestion-worker.php') . ' ' . escapeshellarg($id);
    exec('nohup ' . $command . ' > /dev/null 2>&1 < /dev/null &');
    for ($i = 0; $i < 30; $i++) {
        if ((suggestion_job()['state'] ?? '') !== 'queued') {
            return true;
        }
        usleep(100000);
    }
    return false;
}

function suggestions_latest_id(): int
{
    return (int) db()->query('SELECT COALESCE(MAX(id), 0) FROM suggestions')->fetchColumn();
}

function suggestions_new_count(): int
{
    $seen = setting_get('suggestions_seen_id');
    if ($seen === null) {
        suggestions_mark_seen();
        return 0;
    }
    $stmt = db()->prepare("SELECT title, price FROM suggestions WHERE status = 'pending' AND id > ?");
    $stmt->execute([(int) $seen]);
    return count(array_filter($stmt->fetchAll(), 'price_fits'));
}

function suggestions_mark_seen(?int $id = null): void
{
    setting_set('suggestions_seen_id', (string) ($id ?? suggestions_latest_id()));
}

function suggestions_status(): array
{
    $job = suggestion_job();
    return [
        'running' => suggestion_job_active($job),
        'new' => suggestions_new_count(),
        'drops' => shortlist_new_drops(),
        'tweaks' => tweaks_open_count(),
        'reviewing' => tweak_job_active(),
        'state' => $job['state'] ?? '',
    ];
}
