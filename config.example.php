<?php

return [
    // Paste your Claude API key here. Leave blank to use the built-in matcher.
    'anthropic_api_key' => '',
    'anthropic_model' => 'claude-sonnet-5-6',
    'anthropic_version' => '2023-06-01',

    // Store a password hash, not the plain password.
    // php -r "echo password_hash('your-password', PASSWORD_DEFAULT), PHP_EOL;"
    'login_password_hash' => '',

    // Secret for the daily cron URL: /cron.php?token=...
    'cron_token' => '',

    // Sender for price drop emails. Leave blank to use clothing-scout@ your own domain.
    'alert_from' => '',

    // To send through a mailbox, set its password here. The sender address above (or its default) must be that mailbox.
    // Leave blank to use the server's own mail(). The server and port default to smtp.ionos.co.uk and 465.
    'smtp_password' => '',
    'smtp_host' => '',
    'smtp_port' => 465,

    'db_path' => __DIR__ . '/data/scout.sqlite',
    'user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    'currency' => 'GBP',
];
