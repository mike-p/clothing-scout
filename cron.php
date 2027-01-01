<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

$token = (string) ($_GET['token'] ?? '');
$expected = (string) (scout_config()['cron_token'] ?? '');
if ($expected === '' || !hash_equals($expected, $token)) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'Forbidden']);
    exit;
}

$result = watch_weekly_run([
    'report' => fn() => watch_run_batch(20, 40),
    'stockists' => fn() => stockists_check(12, 40),
    'rechecked' => fn() => watch_recheck_saved(),
    'drops_emailed' => fn() => alert_send_drops(),
    'feedback_review' => function () {
        if (tweaks_unreviewed() === 0 || !claude_available() || tweak_job_active()) {
            return false;
        }
        $reviewId = bin2hex(random_bytes(8));
        setting_set('tweak_job', json_encode(['id' => $reviewId, 'state' => 'queued', 'started' => time()]));
        tweaks_review_run($reviewId);
        return true;
    },
]);
http_response_code($result['ok'] ? 200 : 500);
header('Content-Type: application/json');
echo json_encode($result, JSON_UNESCAPED_SLASHES);
