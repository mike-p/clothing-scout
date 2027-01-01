<?php

declare(strict_types=1);

function watch_check_shop(array $shop): array
{
    $platform = shop_detect_platform($shop);
    $refused = 0;
    $page = max(1, (int) $shop['check_cursor'] + 1);
    if ($page > 3) {
        $page = 1;
    }

    if ($platform === 'shopify') {
        $vendors = db()->prepare('SELECT COUNT(DISTINCT brand) FROM products WHERE shop_id = ?');
        $vendors->execute([$shop['id']]);
        $result = catalog_fetch_shopify($shop, $page, (int) $vendors->fetchColumn() >= 3 ? 120 : 50);
        if (empty($result['ok'])) {
            $refused = (int) ($result['status'] ?? 0);
            $result = catalog_fetch_html_shop($shop, 30);
            $platform = 'html';
        }
    } else {
        $result = catalog_fetch_html_shop($shop, 30);
    }

    $saved = 0;
    if (!empty($result['ok'])) {
        foreach ($result['products'] as $product) {
            if (!empty($product['brand']) && brand_is_blocked((string) $product['brand'])) {
                continue;
            }
            if (!catalog_fits_department($product)) {
                continue;
            }
            catalog_upsert_product((int) $shop['id'], $product);
            $saved++;
        }
        $status = 'checked ' . $saved . ' items';
        $multi = (bool) array_filter($result['products'], fn($p) => !empty($p['retailer']));
        $nextCursor = ($platform === 'shopify' && $saved > 0) ? $page : ($multi ? ((int) $shop['check_cursor'] + 1) % 5 : 0);
    } else {
        // Being turned away from the product list matters more than what the homepage then showed.
        $code = in_array($refused, [403, 429], true) ? $refused : ($result['status'] ?? 'error');
        $status = $code === 200 ? 'no listings found on the homepage' : 'could not check (' . $code . ')';
        $nextCursor = (int) $shop['check_cursor'];
    }

    db()->prepare('UPDATE shops SET last_checked_at = ?, last_status = ?, check_cursor = ? WHERE id = ?')
        ->execute([now_iso(), $status, $nextCursor, $shop['id']]);

    return ['shop' => $shop['name'], 'saved' => $saved, 'status' => $status, 'platform' => $platform];
}

/** Items due a price check: the Shortlist first, then sale items, longest unchecked first. */
function watch_recheck_due(int $limit, int $olderThan): array
{
    $stmt = db()->prepare("SELECT p.* FROM products p
        WHERE MAX(p.last_seen_at, COALESCE(p.check_tried_at, '')) < ? AND (p.url IN (SELECT url FROM suggestions WHERE status = 'yes') OR p.on_sale = 1)
        ORDER BY p.url IN (SELECT url FROM suggestions WHERE status = 'yes') DESC,
            MAX(p.last_seen_at, COALESCE(p.check_tried_at, '')) ASC LIMIT " . $limit);
    $stmt->execute([gmdate('c', time() - $olderThan)]);
    return $stmt->fetchAll();
}

/** Refresh prices on saved and sale items that the latest shop check did not cover. */
function watch_recheck_saved(int $limit = 20, int $olderThan = 86400): int
{
    $rows = watch_recheck_due($limit, $olderThan);
    $updated = 0;
    // Read each group before opening the next, so only a few full pages are held at once.
    foreach (array_chunk($rows, HTTP_AT_ONCE) as $group) {
        $pages = http_get_many(array_column($group, 'url'), 8);
        foreach ($group as $row) {
            $page = $pages[$row['url']] ?? null;
            if (!$page || !$page['ok']) {
                watch_mark_unread((int) $row['id'], in_array($page['status'] ?? 0, [404, 410], true));
                continue;
            }
            $parsed = catalog_parse_product_html($page['url'], $page['body']);
            if ((empty($parsed['structured']) && empty($parsed['meta_price'])) || $parsed['price'] === null || $parsed['currency'] !== $row['currency']) {
                // Landing on a different page without a product usually means it has been taken down.
                $moved = url_key($page['url']) !== url_key((string) $row['url']) && empty($parsed['structured']);
                watch_mark_unread((int) $row['id'], $moved);
                continue;
            }
            $row['price'] = $parsed['price'];
            $row['available'] = $parsed['available'];
            $row['sizes'] = $parsed['sizes'] ?? null;
            $row['description'] = ($parsed['description'] ?? '') ?: ($row['description'] ?? '');
            $row['category'] = ($parsed['category'] ?? '') ?: ($row['category'] ?? '');
            $row['on_sale'] = $row['compare_at_price'] !== null && (float) $row['compare_at_price'] > $parsed['price'];
            catalog_upsert_product($row['shop_id'] !== null ? (int) $row['shop_id'] : null, $row);
            $updated++;
        }
    }
    sizes_refresh($rows, $limit);
    return $updated;
}

/** Note a failed check without pretending the price is fresh. */
function watch_mark_unread(int $productId, bool $gone): void
{
    db()->prepare("UPDATE products SET check_tried_at = ?, check_status = ?, available = CASE WHEN ? = 1 THEN 0 ELSE available END WHERE id = ?")
        ->execute([now_iso(), $gone ? 'gone' : 'unreadable', $gone ? 1 : 0, $productId]);
}

/** Shops to check, longest unchecked first. Leaves out hidden brands and shops that cannot be read. */
function watch_shops(): array
{
    $shops = db()->query('SELECT s.* FROM shops s LEFT JOIN brands b ON b.id = s.brand_id
        WHERE COALESCE(b.never_show, 0) = 0
        ORDER BY CASE WHEN s.last_checked_at IS NULL THEN 0 ELSE 1 END, s.last_checked_at ASC')->fetchAll();
    return array_values(array_filter($shops, fn($shop) => !shop_not_read((string) $shop['url'])));
}

function watch_run_batch(int $shopLimit = 6, int $seconds = 40): array
{
    $current = (int) ini_get('max_execution_time');
    if ($current !== 0) {
        @set_time_limit(max(60, $seconds + 30, $current));
    }
    $start = microtime(true);
    $report = [];
    foreach (array_slice(watch_shops(), 0, $shopLimit) as $shop) {
        if (microtime(true) - $start > $seconds) {
            break;
        }
        try {
            $report[] = watch_check_shop($shop);
        } catch (Throwable $e) {
            // One bad shop should not stop the rest being checked.
            job_log_failure('shop check', $shop['name'] . ': ' . job_error_detail($e), $e);
            $status = 'could not check (error)';
            db()->prepare('UPDATE shops SET last_checked_at = ?, last_status = ? WHERE id = ?')->execute([now_iso(), $status, $shop['id']]);
            $report[] = ['shop' => $shop['name'], 'saved' => 0, 'status' => $status, 'platform' => ''];
        }
    }
    setting_set('last_watch_at', now_iso());
    setting_set('last_watch_report', json_encode($report));
    return $report;
}

/** Refresh saved prices now. Returns a message for the page or the phone. */
function watch_prices_now(): string
{
    $updated = watch_recheck_saved(20, 3600);
    $drops = shortlist_new_drops();
    if ($drops) {
        return $drops === 1 ? 'One item has come down.' : $drops . ' items have come down.';
    }
    return $updated ? 'Prices checked. No new reductions.' : 'No prices were updated. They may have been checked in the last hour, or the shops could not be read.';
}

/** Check a few shops now. */
function watch_shops_now(): string
{
    $bits = array_map(fn($row) => $row['shop'] . ': ' . $row['status'], watch_run_batch(6, 30));
    return $bits ? implode(' · ', $bits) : 'No shops to check yet. Add brands on your Profile.';
}

function watch_last_report(): array
{
    $decoded = json_decode((string) setting_get('last_watch_report', '[]'), true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * The weekly check. Each step runs even if an earlier one fails, and the outcome is kept
 * so a check that never starts, or never finishes, can be spotted.
 */
function watch_weekly_run(array $steps): array
{
    $started = time();
    setting_set('weekly_check', json_encode(['started' => $started]));
    $results = [];
    $failed = [];
    foreach ($steps as $name => $step) {
        try {
            $results[$name] = $step();
        } catch (Throwable $e) {
            job_log_failure('weekly check', $name . ': ' . job_error_detail($e), $e);
            $results[$name] = null;
            $failed[] = $name;
        }
    }
    setting_set('weekly_check', json_encode(['started' => $started, 'finished' => time(), 'failed' => $failed]));
    return ['ok' => !$failed, 'checked_at' => now_iso()] + $results + ['failed' => $failed];
}

/** What to say about the last weekly check, and whether it needs attention. */
function watch_weekly_status(): array
{
    $last = json_decode((string) setting_get('weekly_check', '{}'), true) ?: [];
    if (empty($last['started'])) {
        return ['text' => 'No weekly check recorded yet.', 'problem' => false];
    }
    $when = date('j M H:i', (int) $last['started']);
    if (time() - (int) $last['started'] > 8 * 86400) {
        return ['text' => 'The weekly check has not run since ' . $when . '.', 'problem' => true];
    }
    if (empty($last['finished'])) {
        $stuck = time() - (int) $last['started'] > 900;
        return ['text' => 'The weekly check started ' . $when . ($stuck ? ' but did not finish.' : ' and is still running.'), 'problem' => $stuck];
    }
    if (!empty($last['failed'])) {
        return ['text' => 'The weekly check on ' . $when . ' had problems with: ' . implode(', ', $last['failed']) . '.', 'problem' => true];
    }
    return ['text' => 'The weekly check last ran ' . $when . ' and finished normally.', 'problem' => false];
}
