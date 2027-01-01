<?php

declare(strict_types=1);

// Used by check.php: draws one website page from its throwaway database, signed in (except the login page).

if (PHP_SAPI !== 'cli' || $argc !== 3) {
    http_response_code(404);
    exit;
}

[, $dir, $slug] = $argv;
define('SCOUT_TEST_CONFIG', ['db_path' => $dir . '/check.sqlite', 'anthropic_api_key' => '']);
$_SERVER['SCRIPT_NAME'] = '/scout/index.php';
$_SERVER['REQUEST_URI'] = '/scout/' . $slug;
$_SERVER['REQUEST_METHOD'] = 'GET';
session_save_path($dir);
session_start();
if ($slug !== 'login') {
    $_SESSION = ['scout_auth' => true, 'remembered' => true];
}
require dirname(__DIR__) . '/index.php';
