<?php

declare(strict_types=1);

const SCOUT_ROOT = __DIR__ . '/..';

// The host runs on another zone. Times are stored with their offset, so this only changes what is shown.
date_default_timezone_set('Europe/London');

function scout_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $file = SCOUT_ROOT . '/config.php';
    if (PHP_SAPI === 'cli' && defined('SCOUT_TEST_CONFIG')) {
        $config = SCOUT_TEST_CONFIG;
    } elseif (!is_file($file)) {
        http_response_code(500);
        echo 'Missing config.php. Copy config.example.php and add your login hash and Claude key.';
        exit;
    } else {
        $config = require $file;
    }
    $config['db_path'] = $config['db_path'] ?? (SCOUT_ROOT . '/data/scout.sqlite');
    if (!(PHP_SAPI === 'cli' && defined('SCOUT_TEST_CONFIG')) && getenv('SCOUT_DB_PATH')) {
        $config['db_path'] = getenv('SCOUT_DB_PATH');
    }
    $config['anthropic_model'] = $config['anthropic_model'] ?? 'claude-sonnet-5-6';
    $config['anthropic_version'] = $config['anthropic_version'] ?? '2023-06-01';
    $config['user_agent'] = $config['user_agent'] ?? 'ClothingScout/1.0';
    $config['currency'] = $config['currency'] ?? 'GBP';
    return $config;
}

function scout_base(): string
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
    if ($dir === '' || $dir === '/' || $dir === '.') {
        return '';
    }
    return $dir;
}

// Pages people can visit, each with the address shown for it.
const SCOUT_PAGES = [
    'suggestions' => 'suggestions',
    'sales' => 'sales',
    'liked' => 'shortlist',
    'shops' => 'shops',
    'feedback' => 'feedback',
    'profile' => 'profile',
    'setup' => 'setup',
    'login' => 'login',
    'logout' => 'logout',
];

function scout_url(string $page = ''): string
{
    return scout_base() . '/' . ($page === '' ? '' : rawurlencode(SCOUT_PAGES[$page] ?? $page));
}

/** The page asked for, from the address or from an old ?page= link. */
function scout_page(): string
{
    if (isset($_GET['page'])) {
        return (string) $_GET['page'];
    }
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $base = scout_base() . '/';
    $slug = trim(str_starts_with($path, $base) ? substr($path, strlen($base)) : $path, '/');
    if ($slug === '' || $slug === 'index.php') {
        return 'suggestions';
    }
    $page = array_search($slug, SCOUT_PAGES, true);
    return $page === false ? $slug : $page;
}

function scout_asset(string $path): string
{
    $version = @filemtime(SCOUT_ROOT . '/' . ltrim($path, '/')) ?: 1;
    return scout_base() . '/' . ltrim($path, '/') . '?v=' . $version;
}

function scout_redirect(string $page): void
{
    header('Location: ' . scout_url($page));
    exit;
}

function scout_data_dir(): string
{
    $dir = SCOUT_ROOT . '/data';
    if (!is_dir($dir)) {
        mkdir($dir, 0770, true);
    }
    return $dir;
}

require_once __DIR__ . '/errors.php';
errors_install();
require_once __DIR__ . '/http.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/claude.php';
require_once __DIR__ . '/profile.php';
require_once __DIR__ . '/preferences.php';
require_once __DIR__ . '/notes.php';
require_once __DIR__ . '/shops.php';
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/listing.php';
require_once __DIR__ . '/sales.php';
require_once __DIR__ . '/sizes.php';
require_once __DIR__ . '/history.php';
require_once __DIR__ . '/prices.php';
require_once __DIR__ . '/discover.php';
require_once __DIR__ . '/suggestions.php';
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/alerts.php';
require_once __DIR__ . '/feedback.php';
require_once __DIR__ . '/actions.php';
require_once __DIR__ . '/api.php';
require_once __DIR__ . '/debug.php';
require_once __DIR__ . '/watch.php';
require_once __DIR__ . '/stockists.php';
require_once __DIR__ . '/view.php';
require_once __DIR__ . '/directory.php';

scout_data_dir();
db();
