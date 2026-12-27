<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

$id = (string) ($argv[1] ?? '');
if (str_starts_with($id, 'tweaks:')) {
    tweaks_review_run(substr($id, 7));
    exit;
}
suggestion_job_run($id);
