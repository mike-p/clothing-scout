<?php

declare(strict_types=1);

/** Background jobs: how each is named in the error log, how long it may take in all, and what to say if it stops. */
const JOBS = [
    'suggestion_job' => ['name' => 'suggestions', 'timeout' => 300, 'stalled' => 'The last search took too long and stopped. Try again.', 'crashed' => 'The search stopped unexpectedly. Try again.'],
    'tweak_job' => ['name' => 'feedback review', 'timeout' => 180, 'stalled' => '', 'crashed' => ''],
];
/** No single step should take this long, so a job that has gone quiet has stopped. */
const JOB_QUIET = 150;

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

/** The latest job of this kind. One that has run too long or gone quiet is marked as failed. */
function job_get(string $key): array
{
    $job = json_decode((string) setting_get($key, '{}'), true);
    $job = is_array($job) ? $job : [];
    if (job_is_active($job) && (time() - (int) ($job['started'] ?? 0) > JOBS[$key]['timeout']
        || (!empty($job['step_at']) && time() - (int) $job['step_at'] > JOB_QUIET))) {
        $step = !empty($job['step']) ? ' Last step: ' . $job['step'] . ' at ' . gmdate('H:i:s', (int) $job['step_at']) . ' UTC, using ' . ($job['memory'] ?? 0) . ' MB (' . ($job['reserved'] ?? 0) . ' MB reserved).' : '';
        job_log_failure(JOBS[$key]['name'], 'Stopped without finishing while ' . $job['state'] . '.' . $step);
        $job = ['state' => 'failed', 'message' => JOBS[$key]['stalled']] + $job;
        job_save($key, $job);
    }
    return $job;
}

function job_save(string $key, array $job): void
{
    setting_set($key, json_encode($job));
    job_trace($key, $job);
}

/** Keep a short history of each job's states and steps, since only the latest is otherwise kept. */
function job_trace(string $key, array $job): void
{
    if ($job === []) {
        return;
    }
    $line = json_encode(['at' => gmdate('c'), 'job' => $key] + array_intersect_key($job, array_flip(['id', 'state', 'step', 'memory', 'reserved', 'count'])), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $path = dirname(error_log_path()) . '/jobs.log';
    if ((int) @filesize($path) > 200000) {
        @rename($path, $path . '.old');
    }
    if (@file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX) !== false) {
        @chmod($path, 0600);
    }
}

function job_is_active(array $job): bool
{
    return in_array($job['state'] ?? '', ['queued', 'running'], true);
}

/** Make a change to a job that two requests could attempt at once. */
function job_locked(callable $change): mixed
{
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $result = $change();
        $pdo->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

/** Returns the new job's id, or null when one is already under way. */
function job_queue(string $key, array $details = []): ?string
{
    return job_locked(function () use ($key, $details): ?string {
        if (job_is_active(job_get($key))) {
            return null;
        }
        $id = bin2hex(random_bytes(8));
        job_save($key, ['id' => $id, 'state' => 'queued', 'started' => time()] + $details);
        return $id;
    });
}

/** Run a queued job here. $work gets the job and returns what to record, including its final state. */
function job_run(string $key, string $id, callable $work): void
{
    $job = job_locked(function () use ($key, $id): ?array {
        $job = job_get($key);
        if (($job['id'] ?? '') !== $id || ($job['state'] ?? '') !== 'queued') {
            return null;
        }
        $job['state'] = 'running';
        job_save($key, $job);
        return $job;
    });
    if ($job === null) {
        return;
    }
    register_shutdown_function(function () use ($key, $id): void {
        $current = job_get($key);
        if (($current['id'] ?? '') === $id && ($current['state'] ?? '') === 'running') {
            job_log_failure(JOBS[$key]['name'], job_fatal_detail());
            job_save($key, ['state' => 'failed', 'message' => JOBS[$key]['crashed']] + $current);
        }
    });
    try {
        job_step('starting', [$key, $id]);
        $result = $work($job);
    } catch (Throwable $e) {
        job_log_failure(JOBS[$key]['name'], job_error_detail($e), $e);
        $result = ['state' => 'failed', 'message' => JOBS[$key]['crashed']];
    }
    job_save($key, $result + ['finished' => time()] + $job);
}

/** Note what the job in this process is doing, so one that dies can be traced. Does nothing elsewhere. */
function job_step(string $step, ?array $start = null): void
{
    static $current = null;
    $current = $start ?? $current;
    if ($current === null) {
        return;
    }
    [$key, $id] = $current;
    $job = job_get($key);
    if (($job['id'] ?? '') === $id && ($job['state'] ?? '') === 'running') {
        job_save($key, ['step' => $step, 'step_at' => time(), 'memory' => (int) round(memory_get_peak_usage(true) / 1048576), 'reserved' => job_reserved_mb()] + $job);
    }
}

function suggestion_job(): array
{
    return job_get('suggestion_job');
}

function suggestion_job_active(): bool
{
    return job_is_active(suggestion_job());
}

/** Queue a search. Returns null when one is already under way. */
function suggestion_job_queue(bool $wide): ?string
{
    suggestions_new_count();
    return job_queue('suggestion_job', ['wide' => $wide]);
}

function suggestion_job_run(string $id): void
{
    job_run('suggestion_job', $id, function (array $job): array {
        $count = suggestions_generate(6, !empty($job['wide']));
        return [
            'state' => 'done',
            'count' => $count,
            'message' => $count ? 'Fresh suggestions are ready.' : 'No new suggestions found. Try adding a brand on your Profile.',
        ];
    });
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
    job_save('suggestion_job', $job);
    return $message;
}

function job_cli(): string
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

/**
 * The shell that runs a job. A process the host kills cannot report it, so the shell waits and does,
 * with the last thing the process said. It also caps glibc's memory arenas: each thread that opens a page
 * would otherwise reserve 64 MB of address space, and the host counts that against its limit.
 * Arguments: php, worker, job key, job id, output file, job name, error log.
 */
function job_worker_script(): string
{
    return <<<'SH'
export MALLOC_ARENA_MAX=2
umask 077
"$1" "$2" "$3" "$4" > "$5" 2>&1
code=$?
if [ "$code" -ne 0 ]; then
    last=$(tail -n 1 "$5" | tr -cd 'A-Za-z0-9 .,:_()[]-' | cut -c1-200)
    printf '{"at":"%s","job":"%s","kind":"failure","detail":"The background process ended with exit status %s (137: killed, 139: crashed). It last said: %s","request":"","trace":[]}\n' "$(date -u +%Y-%m-%dT%H:%M:%S+00:00)" "$6" "$code" "${last:-nothing}" >> "$7"
fi
SH;
}

/** The most address space this process has reserved, in MB, which is what the host limits. 0 where it cannot be read. */
function job_reserved_mb(): int
{
    return preg_match('/^VmPeak:\s+(\d+)/m', (string) @file_get_contents('/proc/self/status'), $m) ? (int) round((int) $m[1] / 1024) : 0;
}

/** Start a queued job in a separate process. Returns false if it could not be started. */
function job_spawn(string $key, string $id): bool
{
    $php = job_cli();
    if ($php === '') {
        return false;
    }
    $log = error_log_path();
    $args = ['sh', $php, __DIR__ . '/job-worker.php', $key, $id, dirname($log) . '/' . $key . '.out', JOBS[$key]['name'], $log];
    exec('nohup sh -c ' . escapeshellarg(job_worker_script()) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' > /dev/null 2>&1 < /dev/null &');
    for ($i = 0; $i < 30; $i++) {
        if ((job_get($key)['state'] ?? '') !== 'queued') {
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
        'running' => job_is_active($job),
        'new' => suggestions_new_count(),
        'drops' => shortlist_new_drops(),
        'tweaks' => tweaks_open_count(),
        'reviewing' => tweak_job_active(),
        'state' => $job['state'] ?? '',
    ];
}
