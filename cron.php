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

$report = watch_run_batch(20, 40);
$rechecked = watch_recheck_saved();
$emailed = alert_send_drops();
if (tweaks_unreviewed() > 0 && claude_available() && !tweak_job_active()) {
    $reviewId = bin2hex(random_bytes(8));
    setting_set('tweak_job', json_encode(['id' => $reviewId, 'state' => 'queued', 'started' => time()]));
    tweaks_review_run($reviewId);
}
header('Content-Type: application/json');
echo json_encode(['ok' => true, 'checked_at' => now_iso(), 'report' => $report, 'rechecked' => $rechecked, 'drops_emailed' => $emailed], JSON_UNESCAPED_SLASHES);
