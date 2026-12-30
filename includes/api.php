<?php

declare(strict_types=1);

const API_TOKEN_DAYS = 90;

function api_handle(string $route): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $body = api_body();

    if ($route === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        api_login((string) ($body['password'] ?? ''));
    }

    api_require_token();

    match ($route) {
        'bootstrap' => api_json(api_bootstrap()),
        'status' => api_json(suggestions_status() + ['claude' => claude_available()]),
        'actions' => api_actions(is_array($body['actions'] ?? null) ? $body['actions'] : []),
        default => api_fail(404, 'Unknown request.'),
    };
}

function api_body(): array
{
    $raw = file_get_contents('php://input') ?: '';
    $decoded = $raw === '' ? [] : json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function api_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function api_fail(int $status, string $message): void
{
    api_json(['ok' => false, 'error' => $message], $status);
}

function api_login(string $password): void
{
    if (!auth_attempt($password)) {
        api_fail(401, 'That password did not match.');
    }
    $token = bin2hex(random_bytes(32));
    db()->prepare('DELETE FROM api_tokens WHERE expires_at < ?')->execute([time()]);
    db()->prepare('INSERT INTO api_tokens(token_hash, password_mark, expires_at) VALUES(?, ?, ?)')
        ->execute([hash('sha256', $token), auth_password_mark(), time() + API_TOKEN_DAYS * 86400]);
    api_json(['ok' => true, 'token' => $token, 'expires_in' => API_TOKEN_DAYS * 86400]);
}

function api_require_token(): void
{
    $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_X_SCOUT_TOKEN'] ?? '');
    if ($header !== '' && !str_starts_with(strtolower($header), 'bearer ')) {
        $header = 'Bearer ' . $header;
    }
    if (!preg_match('/^Bearer\s+(\S+)$/i', $header, $match)) {
        api_fail(401, 'Sign in again.');
    }
    $stmt = db()->prepare('SELECT 1 FROM api_tokens WHERE token_hash = ? AND password_mark = ? AND expires_at > ?');
    $stmt->execute([hash('sha256', $match[1]), auth_password_mark(), time()]);
    if (!$stmt->fetchColumn()) {
        api_fail(401, 'Sign in again.');
    }
}

function api_card(array $item, string $kind): array
{
    return [
        'kind' => $kind,
        'id' => (int) ($item['id'] ?? 0),
        'url' => (string) ($item['url'] ?? ''),
        'title' => (string) ($item['title'] ?? ''),
        'brand' => (string) ($item['brand'] ?? ''),
        'retailer' => (string) ($item['retailer'] ?? ''),
        'image_url' => (string) ($item['image_url'] ?? ''),
        'price' => isset($item['price']) ? (float) $item['price'] : null,
        'compare_at_price' => isset($item['compare_at_price']) ? (float) $item['compare_at_price'] : null,
        'currency' => (string) ($item['currency'] ?? scout_config()['currency']),
        'on_sale' => !empty($item['on_sale']),
        'explore' => !empty($item['explore']),
        'reason' => (string) ($item['reason'] ?? ''),
        'price_drop' => (string) ($item['price_drop'] ?? ''),
        'other_colours' => array_values($item['other_colours'] ?? []),
    ];
}

function api_bootstrap(): array
{
    $profile = profile_get();
    return [
        'ok' => true,
        'saved_at' => now_iso(),
        'claude' => claude_available(),
        'status' => suggestions_status(),
        'suggestions' => array_map(fn($row) => api_card($row, 'suggestion'), suggestions_pending()),
        'sales' => array_map(fn($row) => api_card($row, 'product'), products_on_sale()),
        'shortlist' => array_map(fn($row) => api_card($row, 'shortlist'), suggestions_liked()),
        'profile' => [
            'summary' => (string) (style_get()['summary'] ?? ''),
            'fields' => $profile,
            'labels' => profile_labels(),
        ],
        'tweaks' => array_map(fn($tweak) => [
            'id' => (int) $tweak['id'],
            'kind' => $tweak['kind'],
            'title' => $tweak['title'],
            'why' => $tweak['why'],
        ], tweaks_list()),
    ];
}

/** Apply queued phone actions in order. Each action keeps the id the phone gave it. */
function api_actions(array $actions): void
{
    $results = [];
    foreach (array_slice($actions, 0, 40) as $action) {
        if (!is_array($action)) {
            continue;
        }
        $id = (string) ($action['id'] ?? '');
        try {
            $results[] = ['id' => $id, 'ok' => true, 'message' => api_run_action($action)];
        } catch (Throwable $e) {
            $results[] = ['id' => $id, 'ok' => false, 'message' => 'That change could not be saved.'];
            job_log_failure('app', job_error_detail($e));
        }
    }
    api_json(['ok' => true, 'results' => $results, 'state' => api_bootstrap()]);
}

function api_run_action(array $action): string
{
    $type = (string) ($action['type'] ?? '');
    if ($type === 'decide') {
        $decision = (string) ($action['decision'] ?? '');
        if (!in_array($decision, ['yes', 'good', 'no'], true)) {
            throw new InvalidArgumentException('Unknown decision.');
        }
        $reason = $decision === 'no' ? trim((string) ($action['reason'] ?? '')) : '';
        $learned = isset($action['product_id'])
            ? product_decide((int) $action['product_id'], $decision, $reason)
            : suggestion_decide((int) ($action['suggestion_id'] ?? 0), $decision, $reason);
        if ($learned === null) {
            return 'That item had already been answered.';
        }
        tweaks_maybe_review();
        return match ($decision) {
            'yes' => 'Saved to your Shortlist.',
            'good' => 'Noted as a good pick.',
            default => 'Noted that it is not for you.' . ($learned !== '' ? ' Learned: ' . $learned : ''),
        };
    }
    if ($type === 'note') {
        $learned = note_add((string) ($action['note'] ?? ''));
        return $learned === null ? 'Write a note first.' : ($learned !== '' ? $learned : 'Note saved.');
    }
    if ($type === 'unlike') {
        suggestion_unlike((int) ($action['suggestion_id'] ?? 0));
        return 'Removed from your Shortlist.';
    }
    if ($type === 'generate') {
        $jobId = suggestion_job_queue(!empty($action['wide']));
        if ($jobId !== null && !suggestion_job_spawn($jobId)) {
            suggestion_job_run($jobId);
        }
        return 'Search started.';
    }
    if ($type === 'tweak') {
        return tweak_decide((int) ($action['tweak_id'] ?? 0), !empty($action['apply']));
    }
    throw new InvalidArgumentException('Unknown action.');
}
