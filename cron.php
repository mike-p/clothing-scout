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
header('Content-Type: application/json');
echo json_encode(['ok' => true, 'checked_at' => now_iso(), 'report' => $report, 'rechecked' => $rechecked, 'drops_emailed' => $emailed], JSON_UNESCAPED_SLASHES);
