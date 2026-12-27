<?php

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$file = __DIR__ . $path;

if ((str_starts_with($path, '/assets/') || in_array($path, ['/cron.php', '/robots.txt'], true)) && is_file($file)) {
    return false;
}

require __DIR__ . '/index.php';
