<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$configPath = $root . '/config.php';
$dataDir = $root . '/data';

if (!is_dir($dataDir)) {
    mkdir($dataDir, 0770, true);
}

if (is_file($configPath)) {
    fwrite(STDOUT, "config.php already exists\n");
    exit(0);
}

$password = bin2hex(random_bytes(4));
$cron = bin2hex(random_bytes(16));
$hash = password_hash($password, PASSWORD_DEFAULT);
$apiKey = getenv('ANTHROPIC_API_KEY') ?: '';

$export = var_export([
    'anthropic_api_key' => $apiKey,
    'anthropic_model' => 'claude-sonnet-5-6',
    'anthropic_version' => '2023-06-01',
    'login_password_hash' => $hash,
    'cron_token' => $cron,
    'db_path' => $root . '/data/scout.sqlite',
    'user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    'currency' => 'GBP',
], true);

file_put_contents($configPath, "<?php\n\nreturn {$export};\n");
file_put_contents($dataDir . '/.local-login', "password={$password}\ncron_token={$cron}\n");
chmod($configPath, 0600);
chmod($dataDir . '/.local-login', 0600);

fwrite(STDOUT, "Created config.php\n");
fwrite(STDOUT, "Local login password written to data/.local-login\n");
