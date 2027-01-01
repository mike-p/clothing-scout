<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

[, $key, $id] = $argv + ['', '', ''];
match ($key) {
    'suggestion_job' => suggestion_job_run($id),
    'tweak_job' => tweaks_review_run($id),
};
