<?php

declare(strict_types=1);

function is_public_url(string $url): bool
{
    static $checked = [];
    $parts = parse_url($url);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true) || $host === '' || !str_contains($host, '.')) {
        return false;
    }
    if (isset($parts['port']) && !in_array((int) $parts['port'], [80, 443], true)) {
        return false;
    }
    if (isset($checked[$host])) {
        return $checked[$host];
    }
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    $ok = $ips !== [];
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            $ok = false;
        }
    }
    return $checked[$host] = $ok;
}

function safe_link(mixed $url): string
{
    $url = is_string($url) ? trim($url) : '';
    return preg_match('#^https?://#i', $url) ? $url : '';
}

function http_get_handle(string $url, int $timeout): CurlHandle
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => min(8, $timeout),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_USERAGENT => scout_config()['user_agent'],
        CURLOPT_HTTPHEADER => [
            'Accept: text/html,application/json;q=0.9,*/*;q=0.8',
            'Accept-Language: en-GB,en;q=0.8',
        ],
        // Ask Shopify stores for UK pricing even when the host is abroad.
        CURLOPT_COOKIE => 'localization=GB; cart_currency=' . scout_config()['currency'],
        CURLOPT_ENCODING => '',
    ]);
    return $ch;
}

function http_get_many(array $urls, int $timeout = 10): array
{
    $multi = curl_multi_init();
    $handles = [];
    foreach (array_unique($urls) as $url) {
        if (!is_public_url($url)) {
            continue;
        }
        $handles[$url] = http_get_handle($url, $timeout);
        curl_multi_add_handle($multi, $handles[$url]);
    }
    do {
        $status = curl_multi_exec($multi, $running);
        if ($running) {
            curl_multi_select($multi, 1.0);
        }
    } while ($running && $status === CURLM_OK);

    $out = [];
    foreach ($handles as $url => $ch) {
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $body = (string) curl_multi_getcontent($ch);
        $out[$url] = [
            'ok' => $code >= 200 && $code < 300 && $body !== '',
            'status' => $code,
            'url' => (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL) ?: $url,
            'body' => $body,
        ];
        curl_multi_remove_handle($multi, $ch);
    }
    curl_multi_close($multi);
    return $out;
}

function http_get(string $url, int $timeout = 18): array
{
    if (!is_public_url($url)) {
        return ['ok' => false, 'status' => 0, 'url' => $url, 'type' => '', 'body' => '', 'error' => 'Invalid URL'];
    }
    $ch = http_get_handle($url, $timeout);

    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $final = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $error = curl_error($ch);
    curl_close($ch);

    return [
        'ok' => $body !== false && $status >= 200 && $status < 400,
        'status' => $status,
        'url' => $final !== '' ? $final : $url,
        'type' => $type,
        'body' => $body === false ? '' : (string) $body,
        'error' => $error,
    ];
}

function http_post_json(string $url, array $payload, array $headers, int $timeout = 45): array
{
    $ch = curl_init($url);
    $headers[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => $timeout,
    ]);

    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    return [
        'ok' => $body !== false && $status >= 200 && $status < 300,
        'status' => $status,
        'body' => $body === false ? '' : (string) $body,
        'error' => $error,
    ];
}

function origin_of(string $url): string
{
    $parts = parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
        return '';
    }
    return $parts['scheme'] . '://' . $parts['host'];
}

function absolute_url(string $base, string $maybeRelative): string
{
    if ($maybeRelative === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $maybeRelative)) {
        return $maybeRelative;
    }
    $origin = origin_of($base);
    if ($origin === '') {
        return $maybeRelative;
    }
    if (str_starts_with($maybeRelative, '//')) {
        $scheme = parse_url($base, PHP_URL_SCHEME) ?: 'https';
        return $scheme . ':' . $maybeRelative;
    }
    if (str_starts_with($maybeRelative, '/')) {
        return $origin . $maybeRelative;
    }
    $path = parse_url($base, PHP_URL_PATH) ?: '/';
    $dir = preg_replace('#/[^/]*$#', '/', $path) ?: '/';
    return $origin . $dir . $maybeRelative;
}
