<?php

declare(strict_types=1);

function suggestions_pending(): array
{
    $rows = db()->query("SELECT * FROM suggestions WHERE status = 'pending' ORDER BY id DESC")->fetchAll();
    $rows = array_values(array_filter($rows, function (array $row): bool {
        $product = product_by_url((string) $row['url']);
        return price_fits($row) && catalog_fits_department($product ? $product + $row : $row);
    }));
    return array_slice($rows, 0, 18);
}

function suggestions_liked(): array
{
    $rows = db()->query("SELECT s.*, p.price AS now_price, p.compare_at_price AS now_compare, p.on_sale AS now_sale, p.available AS now_available, p.image_url AS now_image,
            p.check_status, p.last_seen_at AS price_seen_at, p.stock_checked_at, p.sizes_json, p.product_type
        FROM suggestions s LEFT JOIN products p ON p.url = s.url
        WHERE s.status = 'yes' ORDER BY s.decided_at DESC, s.id DESC")->fetchAll();
    foreach ($rows as &$row) {
        $saved = $row['saved_price'] ?? $row['price'];
        $seen = $row['seen_price'] ?? $saved;
        $row['price_drop'] = '';
        $row['new_drop'] = false;
        if ($saved !== null && $row['now_price'] !== null && (float) $saved > 0) {
            $saved = (float) $saved;
            $now = (float) $row['now_price'];
            if ($now < $saved - 0.009) {
                $percent = (int) round(($saved - $now) / $saved * 100);
                $row['price_drop'] = 'Down ' . money($saved - $now, $row['currency']) . ($percent > 0 ? ' (' . $percent . '%)' : '') . ' since you saved it at ' . money($saved, $row['currency']);
                $row['new_drop'] = $now < (float) $seen - 0.009;
            } elseif ($now > $saved + 0.009) {
                $row['price_drop'] = 'Up from ' . money($saved, $row['currency']) . ' when you saved it';
            }
        }
        if ($row['now_price'] !== null) {
            $row['price'] = $row['now_price'];
            $row['compare_at_price'] = $row['now_compare'];
            $row['on_sale'] = $row['now_sale'];
        }
        $row['image_url'] = $row['image_url'] ?: $row['now_image'];
        $row['explore'] = 0;
        $row['reason'] = 'Saved ' . date('j M Y', (int) strtotime((string) ($row['decided_at'] ?: $row['created_at'])))
            . shortlist_stock_note($row);
    }
    unset($row);
    // Fresh reductions first.
    usort($rows, fn($a, $b) => $b['new_drop'] <=> $a['new_drop']);
    return $rows;
}

function shortlist_stock_note(array $row): string
{
    if (($row['check_status'] ?? '') === 'gone') {
        return ' · This may no longer be on sale';
    }
    $note = '';
    if (($row['check_status'] ?? '') === 'unreadable') {
        $note = ' · The shop could not be checked. Price last seen ' . date('j M', (int) strtotime((string) $row['price_seen_at']));
    }
    if ($row['now_available'] !== null && !(int) $row['now_available']) {
        return $note . ' · Currently out of stock' . shortlist_checked_note($row);
    }
    return $note . match (size_fit($row)) {
        true => ' · In stock in your size',
        false => ' · Not in stock in your size',
        null => '',
    } . shortlist_checked_note($row);
}

/** When the shop last told us about stock. Items read before that was recorded show when they were last read. */
function shortlist_checked_note(array $row): string
{
    if (!empty($row['stock_checked_at'])) {
        return ' · Stock checked ' . date('j M', (int) strtotime((string) $row['stock_checked_at']));
    }
    if (($row['check_status'] ?? '') === 'unreadable' || empty($row['price_seen_at'])) {
        return '';
    }
    return ' · Last checked ' . date('j M', (int) strtotime((string) $row['price_seen_at']));
}

function shortlist_new_drops(): int
{
    return (int) db()->query("SELECT COUNT(*) FROM suggestions s JOIN products p ON p.url = s.url
        WHERE s.status = 'yes' AND p.price IS NOT NULL
        AND p.price < COALESCE(s.saved_price, s.price) - 0.009
        AND p.price < COALESCE(s.seen_price, s.saved_price, s.price) - 0.009")->fetchColumn();
}

function shortlist_mark_seen(): void
{
    db()->exec("UPDATE suggestions SET seen_price = (SELECT p.price FROM products p WHERE p.url = suggestions.url)
        WHERE status = 'yes' AND EXISTS (SELECT 1 FROM products p WHERE p.url = suggestions.url AND p.price IS NOT NULL)");
}

function suggestion_unlike(int $id): void
{
    db()->prepare("UPDATE suggestions SET status = 'removed' WHERE id = ? AND status = 'yes'")->execute([$id]);
}

function suggestions_recently_seen_urls(): array
{
    $cutoff = gmdate('c', time() - 30 * 86400);
    $stmt = db()->prepare("SELECT url FROM suggestions WHERE created_at >= ? OR status IN ('pending', 'yes')");
    $stmt->execute([$cutoff]);
    $urls = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $url) {
        $urls[url_key((string) $url)] = true;
    }
    return $urls;
}

/** Brand identity that ignores spacing and punctuation. */
function suggestions_brand_key(?string $brand): string
{
    $tag = tag_normalise('brand:' . $brand);
    return $tag === '' ? '' : (preg_replace('/[^\p{L}\p{N}]/u', '', substr($tag, 6)) ?? '');
}

function suggestions_candidate_pool(): array
{
    $rows = db()->query('SELECT p.*, s.name AS shop_name FROM products p LEFT JOIN shops s ON s.id = p.shop_id
        WHERE (p.available IS NULL OR p.available = 1) AND p.price IS NOT NULL ORDER BY p.last_seen_at DESC LIMIT 4000')->fetchAll();
    $seen = suggestions_recently_seen_urls();
    $seenStyles = [];
    foreach (db()->query("SELECT title, brand FROM suggestions WHERE status IN ('pending', 'yes', 'good', 'no', 'removed') ORDER BY id DESC LIMIT 300") as $done) {
        $seenStyles[catalog_style_key($done)] = true;
    }
    $blocked = [];
    foreach (brands_all() as $brand) {
        if (!empty($brand['never_show'])) {
            $blocked[suggestions_brand_key($brand['name'])] = true;
        }
    }
    // Brands shown lately lose a little ground so the same few do not keep coming back.
    $recent = [];
    foreach (db()->query('SELECT brand FROM suggestions ORDER BY id DESC LIMIT 24')->fetchAll(PDO::FETCH_COLUMN) as $brand) {
        $key = suggestions_brand_key($brand);
        $recent[$key] = ($recent[$key] ?? 0) + 1;
    }
    $pool = [];
    $perBrand = [];
    foreach ($rows as $row) {
        if (isset($seen[url_key((string) $row['url'])]) || isset($seenStyles[catalog_style_key($row)])) {
            continue;
        }
        if (size_fit($row) === false || !price_fits($row)) {
            continue;
        }
        $key = suggestions_brand_key($row['brand'] ?? '');
        if (isset($blocked[$key]) || isset($blocked[suggestions_brand_key($row['shop_name'] ?? '')])
            || isset($blocked[suggestions_brand_key($row['retailer'] ?? '')])) {
            continue;
        }
        if (($perBrand[$key] ?? 0) >= 40 || ($row['currency'] && $row['currency'] !== scout_config()['currency']) || !catalog_fits_department($row)) {
            continue;
        }
        $perBrand[$key] = ($perBrand[$key] ?? 0) + 1;
        $row['score'] = product_score($row) - min(3.0, 0.8 * ($recent[$key] ?? 0));
        $pool[] = $row;
    }
    usort($pool, fn($a, $b) => $b['score'] <=> $a['score']);
    return $pool;
}

function suggestions_pick_with_exploration(array $pool, int $limit = 6): array
{
    if (!$pool) {
        return [];
    }

    $picked = [];
    $brands = [];
    $exploreSlots = max(1, (int) floor($limit / 3));
    foreach ($pool as $row) {
        if (count($picked) >= $limit - $exploreSlots) {
            break;
        }
        $key = suggestions_brand_key($row['brand'] ?? '');
        if (isset($brands[$key])) {
            continue;
        }
        $brands[$key] = true;
        $row['explore'] = 0;
        $picked[$row['url']] = $row;
    }

    $cooled = array_values(array_filter($pool, fn($row) => !empty($row['brand']) && preference_effective('brand:' . $row['brand']) < 0));
    if (!$cooled) {
        $cooled = array_slice(array_reverse($pool), 0, 8);
    }
    foreach (array_merge($cooled, $pool) as $row) {
        if (count($picked) >= $limit) {
            break;
        }
        $key = suggestions_brand_key($row['brand'] ?? '');
        if (!isset($picked[$row['url']]) && !isset($brands[$key])) {
            $brands[$key] = true;
            $row['explore'] = 1;
            $picked[$row['url']] = $row;
        }
    }

    foreach ($picked as &$row) {
        $row['reason'] = suggestions_reason_for($row);
    }
    unset($row);
    return array_values($picked);
}

function suggestions_reason_for(array $product): string
{
    $bits = [];
    if (!empty($product['on_sale'])) {
        $bits[] = 'It is currently reduced.';
    }
    if (!empty($product['explore'])) {
        $bits[] = 'This is a fresh try, including brands or looks that cooled off before.';
    } elseif (!empty($product['brand'])) {
        $bits[] = 'It is from ' . $product['brand'] . ', which is on your radar.';
    }
    return implode(' ', $bits) ?: 'It lines up with the clothes and colours in your brief.';
}

const NEW_SHOP_PLACES = 2;

function suggestions_shop_host(array $row): string
{
    return preg_replace('/^www\./', '', strtolower((string) parse_url((string) ($row['url'] ?? ''), PHP_URL_HOST))) ?? '';
}

/** Shops already followed, or that have had an item suggested before. */
function suggestions_known_shops(): array
{
    $known = [];
    foreach (db()->query('SELECT url FROM suggestions UNION SELECT url FROM shops')->fetchAll() as $row) {
        $known[suggestions_shop_host($row)] = true;
    }
    return $known;
}

/** Make sure a batch includes items from shops not seen before, swapping out the lowest picks if needed. */
function suggestions_reserve_new_shops(array $picked, array $pool, int $limit, int $places = NEW_SHOP_PLACES): array
{
    $known = suggestions_known_shops();
    $isNew = fn(array $row) => !isset($known[suggestions_shop_host($row)]);
    $hosts = [];
    $keep = [];
    foreach ($picked as $i => $row) {
        if ($isNew($row) && !isset($hosts[suggestions_shop_host($row)])) {
            $hosts[suggestions_shop_host($row)] = true;
            $keep[$i] = true;
        }
    }
    $need = $places - count($hosts);
    if ($need <= 0) {
        return $picked;
    }
    $brands = array_flip(array_map(fn($row) => suggestions_brand_key($row['brand'] ?? ''), $picked));
    $options = [];
    foreach ($pool as $row) {
        $host = suggestions_shop_host($row);
        if ($isNew($row) && !isset($hosts[$host]) && !isset($options[$host]) && !isset($brands[suggestions_brand_key($row['brand'] ?? '')])
            && $row['score'] > -1 && !empty($row['image_url']) && catalog_garment_type((string) $row['title'], (string) ($row['product_type'] ?? '')) !== '') {
            $options[$host] = $row;
        }
    }
    $options = array_slice($options, 0, 6);
    sizes_refresh(array_filter($options, fn($row) => size_fit($row) === null));
    foreach ($options as $row) {
        $row = array_merge($row, array_intersect_key(product_by_url((string) $row['url']) ?? [], ['sizes_json' => 1, 'price' => 1, 'available' => 1]));
        $brand = suggestions_brand_key($row['brand'] ?? '');
        if ($need <= 0) {
            break;
        }
        if (isset($brands[$brand]) || size_fit($row) === false || !price_fits($row)) {
            continue;
        }
        $row['explore'] = 1;
        $row['reason'] = 'It is from ' . (($row['retailer'] ?? '') ?: ($row['brand'] ?? '') ?: 'a shop') . ', a shop you have not been shown before.';
        if (count($picked) >= $limit) {
            $spare = array_diff(array_keys($picked), array_keys($keep));
            if (!$spare) {
                break;
            }
            unset($picked[max($spare)]);
        }
        $picked[] = $row;
        $keep[array_key_last($picked)] = true;
        $brands[$brand] = true;
        $need--;
    }
    return array_values($picked);
}

function suggestions_shortlist(array $pool): array
{
    // Spread the shortlist across many brands so Claude has real choice.
    $noted = notes_recent_brands();
    $byBrand = [];
    foreach ($pool as $row) {
        $byBrand[suggestions_brand_key($row['brand'] ?? '')][] = $row;
    }

    $take = function (int|string $key, int $n) use (&$byBrand): array {
        $items = array_slice($byBrand[$key] ?? [], 0, 8);
        shuffle($items);
        $chosen = array_slice($items, 0, $n);
        $urls = array_column($chosen, 'url');
        $byBrand[$key] = array_values(array_filter($byBrand[$key] ?? [], fn($r) => !in_array($r['url'], $urls, true)));
        if (!$byBrand[$key]) {
            unset($byBrand[$key]);
        }
        return $chosen;
    };

    $out = [];
    $askedKeys = [];
    foreach ($byBrand as $key => $items) {
        if (suggestions_asked_about($items[0], $noted)) {
            $askedKeys[] = $key;
        }
    }
    shuffle($askedKeys);
    foreach (array_slice($askedKeys, 0, 6) as $key) {
        array_push($out, ...$take($key, 1));
    }

    // Shops not shown before, one item each.
    $known = suggestions_known_shops();
    $newShops = [];
    foreach ($byBrand as $key => $items) {
        foreach ($items as $row) {
            $host = suggestions_shop_host($row);
            if (!isset($known[$host]) && count($newShops[$host] ?? []) < 8) {
                $newShops[$host][] = [$key, $row];
            }
        }
    }
    $hosts = array_keys($newShops);
    shuffle($hosts);
    foreach (array_slice($hosts, 0, 8) as $host) {
        [$key, $row] = $newShops[$host][array_rand($newShops[$host])];
        $row['new_shop'] = true;
        $out[] = $row;
        $byBrand[$key] = array_values(array_filter($byBrand[$key] ?? [], fn($r) => $r['url'] !== $row['url']));
        if (!$byBrand[$key]) {
            unset($byBrand[$key]);
        }
    }

    // Newly discovered brands.
    $fresh = array_keys(array_filter($byBrand, fn($items) => in_array($items[0]['source'] ?? '', ['nearby', 'web'], true)));
    shuffle($fresh);
    foreach (array_slice($fresh, 0, 6) as $key) {
        array_push($out, ...$take($key, 1));
    }

    // Stock carried by multi-brand shops.
    $stocked = array_keys(array_filter($byBrand, fn($items) => !empty($items[0]['retailer']) && ($items[0]['source'] ?? '') === 'shop'));
    shuffle($stocked);
    foreach (array_slice($stocked, 0, 8) as $key) {
        array_push($out, ...$take($key, 1));
    }

    // The rest of the watch list, one item per brand at a time.
    $keys = array_keys($byBrand);
    $head = array_slice($keys, 0, 20);
    shuffle($head);
    $keys = array_merge($head, array_slice($keys, 20));
    $present = array_flip(array_map(fn($r) => suggestions_brand_key($r['brand'] ?? ''), $out));
    foreach ([1, 2] as $round) {
        foreach ($keys as $key) {
            if (count($out) >= 40) {
                break 2;
            }
            if (isset($byBrand[$key]) && !($round === 1 && isset($present[$key]))) {
                array_push($out, ...$take($key, 1));
            }
        }
    }
    return $out;
}

function suggestions_asked_about(array $row, array $noted): bool
{
    foreach ([$row['brand'] ?? '', $row['retailer'] ?? '', $row['shop_name'] ?? ''] as $name) {
        if ($name !== '' && isset($noted[mb_strtolower((string) $name)])) {
            return true;
        }
    }
    return false;
}

function suggestions_from_claude(array $pool, int $limit, bool $wide): ?array
{
    $shortlist = suggestions_shortlist($pool);
    $candidates = [];
    $noted = notes_recent_brands();
    foreach ($shortlist as $i => $row) {
        $candidate = ['id' => $i, 'score' => round($row['score'], 1)] + product_for_prompt($row);
        if (($row['source'] ?? '') === 'nearby') {
            $candidate['new_brand'] = true;
        }
        if (!empty($row['new_shop'])) {
            $candidate['new_shop'] = true;
        }
        if (suggestions_asked_about($row, $noted)) {
            $candidate['asked_about'] = true;
        }
        $candidates[] = $candidate;
    }
    $seen = array_keys(suggestions_recently_seen_urls());

    $system = 'You are a personal stylist choosing ' . $limit . ' clothing suggestions. ' . style_rules() . ' '
        . 'Use a different brand for every pick and vary the garment types. Avoid brands in recently_suggested_brands unless one is an outstanding match. '
        . 'About half the picks should be exploratory: unfamiliar brands, stockists, or a previously cooled brand. '
        . 'Make one or two genuinely daring: a bolder cut, fabric, pattern or colour, or a style outside their usual, that still has a reason to suit them. '
        . 'Mark exploratory and daring picks with "explore":true. Candidates marked new_brand come from brands worth exploring; include some when available. '
        . 'Candidates marked new_shop come from shops the shopper has never been shown: put your best ' . NEW_SHOP_PLACES . ' of these, from different brands, first in local. '
        . 'Candidates marked asked_about come from brands or shops the shopper recently mentioned in a note; include one or two of them. '
        . 'Follow the shopper\'s recent reasons closely. ';
    $recentBrands = array_values(array_unique(array_filter(db()->query('SELECT brand FROM suggestions ORDER BY id DESC LIMIT 18')->fetchAll(PDO::FETCH_COLUMN))));
    $input = ['shopper' => style_context(), 'candidates' => $candidates, 'recently_suggested_brands' => $recentBrands];

    if ($wide) {
        $webCount = $shortlist ? (int) ceil($limit / 2) : $limit;
        $system .= discover_search_rules() . ' Find up to ' . ($webCount + 2) . ' products on the web, favouring sales and brands beyond the ones already in candidates. '
            . 'Search for labels and independent stockists the shopper has not seen yet, and make at least one web find a daring choice. '
            . 'Include a good match even if its price is not shown. Do not repeat anything in already_seen. '
            . 'Also rank ' . ($limit + 2) . ' candidates in local; the top ones will be used. '
            . 'Return {"web":[' . discover_item_shape() . '],"local":[{"id":0,"reason":"why","explore":false}]}.';
        $input['already_seen'] = array_slice($seen, -60);
        $unreadable = db()->query("SELECT s.name FROM shops s LEFT JOIN brands b ON b.id = s.brand_id WHERE COALESCE(b.never_show, 0) = 0 AND s.last_checked_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM products p WHERE p.shop_id = s.id AND p.price IS NOT NULL)")->fetchAll(PDO::FETCH_COLUMN);
        if ($unreadable) {
            shuffle($unreadable);
            $input['brands_to_search_online'] = array_slice($unreadable, 0, 3);
            $system .= ' These brands_to_search_online are on the watch list but their shops could not be read directly, so include one of them in your searches.';
        }
        $result = claude_search_json($system, json_for_prompt($input), 3, 0, 80);
        if ($result === null) {
            return $shortlist ? suggestions_from_claude($pool, $limit, false) : null;
        }
        $json = $result['json'];
        // Shop pages found by the search feed the next batch.
        discover_from_search_pages($result['sources']);
        $web = array_values(array_filter(
            discover_accept((array) ($json['web'] ?? []), $result['sources'], $webCount + 2),
            fn($row) => !in_array(url_key($row['url']), $seen, true)
        ));
        // Prefer results we could confirm with a price and picture.
        usort($web, fn($a, $b) => (($b['price'] !== null) + ($b['image_url'] !== '')) <=> (($a['price'] !== null) + ($a['image_url'] !== '')));
        if (count($shortlist) >= $limit) {
            $web = array_values(array_filter($web, fn($row) => $row['price'] !== null));
        }
        $web = array_slice($web, 0, $webCount);
    } else {
        $json = claude_json($system . 'Choose only from candidates, ranking up to ' . ($limit + 2) . '. Return {"local":[{"id":0,"reason":"why","explore":false}]}.', json_for_prompt($input));
        if ($json === null) {
            return null;
        }
        $web = [];
    }

    $local = [];
    foreach ((array) ($json['local'] ?? []) as $pick) {
        $id = is_array($pick) ? ($pick['id'] ?? null) : null;
        if (!is_numeric($id) || !isset($shortlist[(int) $id]) || isset($local[(int) $id])) {
            continue;
        }
        $row = $shortlist[(int) $id];
        $row['explore'] = !empty($pick['explore']) ? 1 : 0;
        $row['reason'] = mb_substr(trim((string) ($pick['reason'] ?? '')), 0, 300) ?: suggestions_reason_for($row);
        $local[(int) $id] = $row;
    }

    $picked = [];
    $spare = [];
    $used = [];
    $local = array_values($local);
    // The reserved places come first, so web finds cannot push them out.
    $reserved = array_slice(array_filter($local, fn($row) => !empty($row['new_shop'])), 0, NEW_SHOP_PLACES, true);
    $local = array_merge($reserved, array_diff_key($local, $reserved));
    while (($web || $local) && count($picked) < $limit) {
        foreach (['local', 'web'] as $from) {
            $row = $from === 'local' ? array_shift($local) : array_shift($web);
            if (!$row || count($picked) >= $limit) {
                continue;
            }
            $key = suggestions_brand_key($row['brand'] ?? '');
            if ($key !== '' && isset($used[$key])) {
                $spare[] = $row;
                continue;
            }
            $used[$key] = true;
            $picked[] = $row;
        }
    }
    // A second item from the same brand is only used when no other brand is left.
    if (count($picked) < $limit) {
        foreach ($spare as $row) {
            if (count($picked) >= $limit) {
                break;
            }
            $picked[] = $row;
        }
    }
    return $picked ?: null;
}

function suggestions_generate(int $limit = 6, bool $wide = true): int
{
    @set_time_limit(180);
    foreach (brands_all() as $brand) {
        if (!empty($brand['shop_url']) && empty($brand['never_show'])) {
            shop_upsert($brand['name'], $brand['shop_url'], (int) $brand['id']);
        }
    }

    job_step('checking your shops');
    $pool = suggestions_candidate_pool();
    $cutoff = gmdate('c', time() - 3 * 86400);
    $unchecked = count(array_filter(watch_shops(), fn($shop) => $shop['last_checked_at'] === null || $shop['last_checked_at'] < $cutoff));
    if ($unchecked > 0) {
        watch_run_batch(min(8, $unchecked), 20);
    } elseif (count($pool) < 12 || !claude_available()) {
        watch_run_batch(count($pool) < 12 ? 2 : 1, 25);
    } else {
        watch_run_batch(2, 12);
    }
    job_step('looking for brands at other shops');
    stockists_check();
    job_step('trying new shops');
    if ($wide && claude_available()) {
        discover_nearby_brands();
    }
    job_step('opening product pages');
    $pool = catalog_review_pool(suggestions_candidate_pool());

    job_step('choosing suggestions');
    $picked = claude_available() ? suggestions_from_claude($pool, $limit, $wide) : null;
    $picked ??= suggestions_pick_with_exploration($pool, $limit);
    job_step('checking sizes');
    $picked = sizes_check_picks($picked, $pool, $limit);
    $picked = array_values(array_filter($picked, function (array $row): bool {
        $product = product_by_url((string) $row['url']) ?? $row;
        $product = catalog_confirm_hat($product + $row);
        return catalog_fits_department($product);
    }));
    $picked = suggestions_reserve_new_shops($picked, $pool, $limit);

    $insert = db()->prepare('INSERT INTO suggestions(product_id, url, title, brand, image_url, price, compare_at_price, on_sale, reason, explore, status, created_at, retailer, currency) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach (array_reverse($picked) as $row) {
        $insert->execute([
            $row['id'] ?? null,
            $row['url'],
            $row['title'],
            $row['brand'] ?? null,
            $row['image_url'] ?? null,
            $row['price'] ?? null,
            $row['compare_at_price'] ?? null,
            !empty($row['on_sale']) ? 1 : 0,
            $row['reason'] ?? suggestions_reason_for($row),
            !empty($row['explore']) ? 1 : 0,
            'pending',
            now_iso(),
            $row['retailer'] ?? null,
            $row['currency'] ?? null,
        ]);
    }
    return count($picked);
}

/** Record a decision on a product shown outside Suggestions, such as a sale. */
function product_decide(int $productId, string $decision, string $reason = ''): ?string
{
    $stmt = db()->prepare('SELECT * FROM products WHERE id = ?');
    $stmt->execute([$productId]);
    $product = $stmt->fetch();
    if (!$product) {
        return null;
    }
    $key = url_key((string) $product['url']);
    $pendingId = null;
    foreach (db()->query("SELECT id, url, status FROM suggestions WHERE status IN ('pending', 'yes', 'good', 'no', 'removed')") as $row) {
        if (url_key((string) $row['url']) !== $key) {
            continue;
        }
        if ($row['status'] !== 'pending') {
            return null;
        }
        $pendingId ??= (int) $row['id'];
    }
    if ($pendingId === null) {
        db()->prepare('INSERT INTO suggestions(product_id, url, title, brand, image_url, price, compare_at_price, on_sale, reason, explore, status, created_at, retailer, currency) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$product['id'], $product['url'], $product['title'], $product['brand'], $product['image_url'], $product['price'], $product['compare_at_price'],
                (int) $product['on_sale'], '', 0, 'pending', now_iso(), $product['retailer'], $product['currency']]);
        $pendingId = (int) db()->lastInsertId();
    }
    return suggestion_decide($pendingId, $decision, $reason);
}

function suggestion_decide(int $id, string $decision, string $reason = ''): ?string
{
    $stmt = db()->prepare("SELECT * FROM suggestions WHERE id = ? AND status = 'pending'");
    $stmt->execute([$id]);
    $suggestion = $stmt->fetch();
    if (!$suggestion) {
        return null;
    }
    $product = product_by_url((string) $suggestion['url']) ?? $suggestion;
    $learned = record_feedback($id, $product, $decision, mb_substr($reason, 0, 500));
    if ($decision === 'yes') {
        $price = $product['price'] ?? $suggestion['price'];
        db()->prepare('UPDATE suggestions SET saved_price = ?, seen_price = ? WHERE id = ?')->execute([$price, $price, $id]);
    }

    // Approving a newly discovered brand adds that brand to the watch list.
    if (in_array($decision, ['yes', 'good'], true) && !empty($product['brand'])) {
        $exists = db()->prepare('SELECT 1 FROM brands WHERE lower(name) = lower(?)');
        $exists->execute([$product['brand']]);
        if (!$exists->fetchColumn()) {
            shop_ensure_from_url((string) $product['url'], (string) $product['brand']);
        }
    }
    return $learned;
}
