<?php

declare(strict_types=1);

function auth_start(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        ]);
        session_start();
    }
}

const REMEMBER_DAYS = 90;

function auth_password_mark(): string
{
    return hash('sha256', (string) (scout_config()['login_password_hash'] ?? ''));
}

function auth_remember_cookie(string $value, int $expires): void
{
    setcookie('scout_remember', $value, [
        'expires' => $expires,
        'path' => scout_base() . '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    ]);
}

function auth_remember(): void
{
    $token = bin2hex(random_bytes(32));
    $expires = time() + REMEMBER_DAYS * 86400;
    db()->prepare('DELETE FROM remember_tokens WHERE expires_at < ?')->execute([time()]);
    db()->prepare('INSERT INTO remember_tokens(token_hash, password_mark, expires_at) VALUES(?, ?, ?)')
        ->execute([hash('sha256', $token), auth_password_mark(), $expires]);
    auth_remember_cookie($token, $expires);
}

function auth_logged_in(): bool
{
    auth_start();
    if (!empty($_SESSION['scout_auth'])) {
        if (empty($_COOKIE['scout_remember']) && empty($_SESSION['remembered'])) {
            $_SESSION['remembered'] = true;
            auth_remember();
        }
        return true;
    }
    $token = (string) ($_COOKIE['scout_remember'] ?? '');
    if ($token === '') {
        return false;
    }
    $stmt = db()->prepare('SELECT 1 FROM remember_tokens WHERE token_hash = ? AND password_mark = ? AND expires_at > ?');
    $stmt->execute([hash('sha256', $token), auth_password_mark(), time()]);
    if (!$stmt->fetchColumn()) {
        unset($_COOKIE['scout_remember']);
        auth_remember_cookie('', time() - 3600);
        return false;
    }
    session_regenerate_id(true);
    $_SESSION['scout_auth'] = true;
    return true;
}

function auth_require(): void
{
    if (!auth_logged_in()) {
        scout_redirect('login');
    }
}

function auth_attempt(string $password): bool
{
    $hash = (string) (scout_config()['login_password_hash'] ?? '');
    $failures = array_values(array_filter(
        json_decode((string) setting_get('login_failures', '[]'), true) ?: [],
        fn($t) => $t > time() - 900
    ));
    if (count($failures) >= 10) {
        return false;
    }
    if ($hash === '' || !password_verify($password, $hash)) {
        $failures[] = time();
        setting_set('login_failures', json_encode($failures));
        return false;
    }
    setting_set('login_failures', '[]');
    auth_start();
    session_regenerate_id(true);
    $_SESSION['scout_auth'] = true;
    $_SESSION['remembered'] = true;
    auth_remember();
    return true;
}

function auth_logout(): void
{
    auth_start();
    $token = (string) ($_COOKIE['scout_remember'] ?? '');
    if ($token !== '') {
        db()->prepare('DELETE FROM remember_tokens WHERE token_hash = ?')->execute([hash('sha256', $token)]);
        unset($_COOKIE['scout_remember']);
        auth_remember_cookie('', time() - 3600);
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool) $params['secure'], (bool) $params['httponly']);
    }
    session_destroy();
}

function csrf_token(): string
{
    auth_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_check(): void
{
    auth_start();
    $sent = (string) ($_POST['csrf'] ?? '');
    if ($sent === '' || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $sent)) {
        http_response_code(400);
        echo 'Invalid form token. Go back and try again.';
        exit;
    }
}

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
