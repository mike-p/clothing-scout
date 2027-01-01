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
        'extras' => api_json(api_extras()),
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
        'image_url' => photo_link($item['image_url'] ?? ''),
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
        'status' => suggestions_status() + ['errors' => errors_new_count(), 'outcome' => api_search_outcome()],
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
            'details' => api_tweak_details($tweak),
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
    } elseif ($list === 'errors') {
        errors_mark_seen();
    }
}

/** How the last search ended, kept for the phone until another one starts. */
function api_search_outcome(): ?array
{
    $job = suggestion_job();
    if (!in_array($job['state'] ?? '', ['done', 'failed'], true)) {
        return null;
    }
    $count = (int) ($job['count'] ?? 0);
    return [
        'id' => (string) ($job['id'] ?? ''),
        'ok' => $job['state'] === 'done',
        'message' => $job['state'] === 'failed' ? 'The search did not finish. Try again.'
            : ($count ? $count . ' new ' . ($count === 1 ? 'suggestion' : 'suggestions') . ' found.' : 'No new suggestions found. Try adding a brand on your Profile.'),
    ];
}

function api_tweak_details(array $tweak): string
{
    $payload = $tweak['payload'];
    $lines = [];
    if ($tweak['kind'] === 'correct') {
        $lines[] = 'Replaces what was learned from ' . ($payload['item'] ?? 'that response') . '.';
    }
    if (!empty($payload['scores'])) {
        $lines[] = implode(', ', array_map(fn($tag, $change) => str_replace(':', ': ', (string) $tag) . ' ' . ($change > 0 ? '+' : '−') . number_format(abs((float) $change), 1), array_keys($payload['scores']), $payload['scores']));
    }
    if (!empty($payload['note'])) {
        $lines[] = 'Adds to your profile: “' . $payload['note'] . '”';
    }
    if ($tweak['kind'] === 'code') {
        $lines[] = 'This needs a change to how the scout is built.';
    }
    return implode("\n", $lines);
}

/** Everything on the website's Shops, Feedback and Profile pages that the phone only needs when it opens those screens. */
function api_extras(): array
{
    $groups = [];
    foreach (shop_directory() as $key => $shops) {
        $groups[] = [
            'key' => $key,
            'title' => SHOP_GROUPS[$key][0],
            'about' => SHOP_GROUPS[$key][1],
            'shops' => array_map(fn($shop) => [
                'name' => (string) $shop['name'],
                'url' => safe_link($shop['url']),
                'facts' => shop_facts($shop),
                'note' => (string) $shop['note'],
            ], $shops),
        ];
    }
    $wardrobe = wardrobe_summary();
    $owned = db()->query("SELECT * FROM wardrobe WHERE status != 'returned' ORDER BY bought_on DESC")->fetchAll();
    return [
        'ok' => true,
        'shops' => $groups,
        'brands' => array_map(fn($brand) => ['name' => (string) $brand['name'], 'url' => safe_link($brand['shop_url']), 'hidden' => !empty($brand['never_show'])], brands_all()),
        'scores' => array_map(fn($pref) => ['tag' => str_replace(':', ': ', (string) $pref['tag']), 'change' => round((float) $pref['score'], 2)], array_values(preference_all_effective())),
        'notes' => array_map(fn($note) => ['id' => (int) $note['id'], 'body' => (string) $note['body'], 'meaning' => (string) ($note['interpretation'] ?? ''),
            'when' => date('j M', (int) strtotime((string) $note['created_at']))], notes_all()),
        'wardrobe' => [
            'summary' => (string) ($wardrobe['summary'] ?? ''),
            'details' => array_values(array_filter(array_map(fn($key, $label) => ['title' => $label, 'text' => (string) ($wardrobe[$key] ?? '')],
                ['sizes', 'spending', 'returns'], ['Sizes', 'Spending', 'Returns']), fn($row) => $row['text'] !== '')),
            'items' => array_map(fn($item) => [
                'title' => trim(($item['brand'] ?: $item['retailer']) . ' · ' . $item['item'], ' ·'),
                'text' => implode(' · ', array_filter([$item['bought_on'] ? date('M Y', (int) strtotime((string) $item['bought_on'])) : '', $item['colour'], $item['size'], $item['price'] ? money((float) $item['price']) : '', $item['status'] === 'unsure' ? 'unconfirmed' : ''])),
            ], $owned),
        ],
        'kept' => array_map(fn($tweak) => ['id' => (int) $tweak['id'], 'kind' => $tweak['kind'], 'title' => $tweak['title'], 'why' => $tweak['why'], 'details' => ''], tweaks_list('kept')),
        'report' => array_values(array_map(fn($row) => ['title' => (string) ($row['shop'] ?? 'Shop'), 'text' => (string) ($row['status'] ?? '')], watch_last_report())),
        'alert_email' => alert_email(),
        'weekly' => watch_weekly_status()['text'],
        'errors' => array_map(fn($entry) => [
            'title' => date('j M H:i:s', (int) strtotime((string) $entry['at'])) . ' · ' . $entry['job'] . (($entry['kind'] ?? '') === 'warning' ? ' · warning' : ''),
            'detail' => (string) $entry['detail'],
            'trace' => implode("\n", array_merge(!empty($entry['request']) ? ['Request: ' . $entry['request']] : [], $entry['trace'] ?? [])),
        ], errors_recent()),
    ];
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
    @set_time_limit(150);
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
            job_log_failure('app', (string) ($action['type'] ?? '') . ': ' . job_error_detail($e), $e);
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
    if ($type === 'undo_feedback') {
        return feedback_undo((int) ($action['feedback_id'] ?? 0)) ? 'Response undone.' : 'That response is no longer there.';
    }
    if ($type === 'correct_feedback') {
        $learned = feedback_correct((int) ($action['feedback_id'] ?? 0), (string) ($action['decision'] ?? ''), (string) ($action['reason'] ?? ''));
        return $learned === null ? 'That response could not be changed.' : 'Response updated.' . ($learned !== '' ? ' Learned: ' . $learned : '');
    }
    if ($type === 'review_feedback') {
        return tweaks_maybe_review(true) ? 'Looking over your feedback.' : 'There is nothing new to review.';
    }
    if ($type === 'delete_note') {
        return note_delete((int) ($action['note_id'] ?? 0)) ? 'Update undone.' : 'That update is no longer there.';
    }
    if ($type === 'never_brand') {
        brand_never_show((string) ($action['brand'] ?? ''));
        return 'That brand will stay hidden.';
    }
    if ($type === 'allow_brand') {
        brand_allow((string) ($action['brand'] ?? ''));
        return 'That brand can appear again.';
    }
    if ($type === 'save_alert') {
        return alert_save((string) ($action['email'] ?? ''));
    }
    if ($type === 'check_prices') {
        return watch_prices_now();
    }
    if ($type === 'check_shops') {
        return watch_shops_now();
    }
    throw new InvalidArgumentException('Unknown action.');
}
