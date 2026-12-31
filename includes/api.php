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
        'seen' => api_seen((string) ($body['list'] ?? ''), (int) ($body['up_to'] ?? 0)),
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
        'stock_note' => product_stock_note($item),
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
        'feedback' => array_map('api_feedback', feedback_all()),
    ];
}

/** Clear a tab's badge once the phone has shown that list. */
function api_seen(string $list, int $upTo): void
{
    api_mark_seen($list, $upTo);
    api_json(api_bootstrap());
}

function api_mark_seen(string $list, int $upTo): void
{
    if ($list === 'suggestions') {
        // Only what the phone showed, and never back past what the website has shown.
        suggestions_mark_seen(max((int) setting_get('suggestions_seen_id', '0'), min($upTo, suggestions_latest_id())));
    } elseif ($list === 'shortlist') {
        shortlist_mark_seen();
    }
}

function api_feedback(array $row): array
{
    $changes = [];
    foreach ($row['weights'] as $tag => $change) {
        $changes[] = [
            'tag' => str_replace(':', ': ', (string) $tag),
            'change' => (float) $change,
        ];
    }
    $source = empty($row['suggestion_id']) ? 'Link' : (trim((string) ($row['suggestion_reason'] ?? '')) === '' ? 'Sales' : 'Suggestions');
    return [
        'id' => (int) $row['id'],
        'title' => (string) ($row['title'] ?: 'Item'),
        'url' => (string) ($row['url'] ?? ''),
        'brand' => (string) ($row['brand'] ?? ''),
        'price' => $row['price'] !== null ? (float) $row['price'] : null,
        'currency' => (string) ($row['currency'] ?? ''),
        'decision' => (string) $row['decision'],
        'decision_label' => FEEDBACK_LABELS[$row['decision']] ?? (string) $row['decision'],
        'reason' => (string) ($row['reason'] ?? ''),
        'interpretation' => (string) ($row['interpretation'] ?? ''),
        'unclear' => !empty($row['unclear']),
        'source' => $source,
        'when' => date('j M', (int) strtotime((string) $row['created_at'])),
        'changes' => $changes,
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
            $message = api_run_action($action);
            $results[] = ['id' => $id, 'ok' => true, 'message' => $message];
            api_log_action($action, true, $message);
        } catch (Throwable $e) {
            $results[] = ['id' => $id, 'ok' => false, 'message' => 'That change could not be saved.'];
            api_log_action($action, false, job_error_detail($e));
            job_log_failure('app', job_error_detail($e));
        }
    }
    api_json(['ok' => true, 'results' => $results, 'state' => api_bootstrap()]);
}

function api_log_action(array $action, bool $ok, string $message): void
{
    $log = json_decode((string) setting_get('app_actions', '[]'), true) ?: [];
    array_unshift($log, [
        'at' => now_iso(),
        'type' => (string) ($action['type'] ?? ''),
        'decision' => (string) ($action['decision'] ?? ''),
        'product_id' => $action['product_id'] ?? null,
        'suggestion_id' => $action['suggestion_id'] ?? null,
        'tweak_id' => $action['tweak_id'] ?? null,
        'apply' => $action['apply'] ?? null,
        'ok' => $ok,
        'message' => $message,
    ]);
    setting_set('app_actions', json_encode(array_slice($log, 0, 20)));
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
        $productId = (int) ($action['product_id'] ?? 0);
        $learned = $productId > 0
            ? product_decide($productId, $decision, $reason)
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
