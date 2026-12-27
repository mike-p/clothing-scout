<?php

declare(strict_types=1);

function watch_check_shop(array $shop): array
{
    $platform = shop_detect_platform($shop);
    $page = max(1, (int) $shop['check_cursor'] + 1);
    if ($page > 3) {
        $page = 1;
    }

    if ($platform === 'shopify') {
        $result = catalog_fetch_shopify($shop, $page, 50);
        if (empty($result['ok'])) {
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
        $nextCursor = ($platform === 'shopify' && $saved > 0) ? $page : 0;
    } else {
        $code = $result['status'] ?? 'error';
        $status = $code === 200 ? 'no listings found on the homepage' : 'could not check (' . $code . ')';
        $nextCursor = (int) $shop['check_cursor'];
    }

    db()->prepare('UPDATE shops SET last_checked_at = ?, last_status = ?, check_cursor = ? WHERE id = ?')
        ->execute([now_iso(), $status, $nextCursor, $shop['id']]);

    return ['shop' => $shop['name'], 'saved' => $saved, 'status' => $status, 'platform' => $platform];
}

function watch_recheck_saved(int $limit = 20): int
{
    // Refresh prices on liked items that the latest shop check did not cover.
    $stmt = db()->prepare("SELECT p.* FROM products p
        WHERE p.last_seen_at < ? AND (p.url IN (SELECT url FROM liked_links) OR p.url IN (SELECT url FROM suggestions WHERE status = 'yes'))
        ORDER BY p.last_seen_at ASC LIMIT " . $limit);
    $stmt->execute([gmdate('c', time() - 86400)]);
    $rows = $stmt->fetchAll();
    $pages = http_get_many(array_column($rows, 'url'), 8);
    $updated = 0;
    foreach ($rows as $row) {
        $page = $pages[$row['url']] ?? null;
        if (!$page || !$page['ok']) {
            db()->prepare('UPDATE products SET last_seen_at = ? WHERE id = ?')->execute([now_iso(), $row['id']]);
            continue;
        }
        $parsed = catalog_parse_product_html($page['url'], $page['body']);
        if (empty($parsed['structured']) || $parsed['price'] === null || $parsed['currency'] !== $row['currency']) {
            db()->prepare('UPDATE products SET last_seen_at = ? WHERE id = ?')->execute([now_iso(), $row['id']]);
            continue;
        }
        $row['price'] = $parsed['price'];
        $row['available'] = $parsed['available'];
        $row['on_sale'] = $row['compare_at_price'] !== null && (float) $row['compare_at_price'] > $parsed['price'];
        catalog_upsert_product($row['shop_id'] !== null ? (int) $row['shop_id'] : null, $row);
        $updated++;
    }
    return $updated;
}

function watch_run_batch(int $shopLimit = 6, int $seconds = 40): array
{
    $current = (int) ini_get('max_execution_time');
    if ($current !== 0) {
        @set_time_limit(max(60, $seconds + 30, $current));
    }
    $start = microtime(true);
    $shops = db()->query('SELECT s.* FROM shops s LEFT JOIN brands b ON b.id = s.brand_id
        WHERE COALESCE(b.never_show, 0) = 0
        ORDER BY CASE WHEN s.last_checked_at IS NULL THEN 0 ELSE 1 END, s.last_checked_at ASC LIMIT ' . $shopLimit)->fetchAll();
    $report = [];
    foreach ($shops as $shop) {
        if (microtime(true) - $start > $seconds) {
            break;
        }
        $report[] = watch_check_shop($shop);
    }
    setting_set('last_watch_at', now_iso());
    setting_set('last_watch_report', json_encode($report));
    return $report;
}

function watch_last_report(): array
{
    $decoded = json_decode((string) setting_get('last_watch_report', '[]'), true);
    return is_array($decoded) ? $decoded : [];
}
