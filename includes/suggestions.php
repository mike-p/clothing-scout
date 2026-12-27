<?php

declare(strict_types=1);

function suggestions_pending(): array
{
    return db()->query("SELECT * FROM suggestions WHERE status = 'pending' ORDER BY id DESC LIMIT 18")->fetchAll();
}

function suggestions_liked(): array
{
    $rows = db()->query("SELECT s.*, p.price AS now_price, p.compare_at_price AS now_compare, p.on_sale AS now_sale, p.available AS now_available, p.image_url AS now_image
        FROM suggestions s LEFT JOIN products p ON p.url = s.url
        WHERE s.status = 'yes' ORDER BY s.decided_at DESC, s.id DESC")->fetchAll();
    foreach ($rows as &$row) {
        if ($row['now_price'] !== null) {
            $row['price'] = $row['now_price'];
            $row['compare_at_price'] = $row['now_compare'];
            $row['on_sale'] = $row['now_sale'];
        }
        $row['image_url'] = $row['image_url'] ?: $row['now_image'];
        $row['explore'] = 0;
        $row['reason'] = 'Liked ' . date('j M Y', (int) strtotime((string) ($row['decided_at'] ?: $row['created_at'])))
            . ($row['now_available'] !== null && !(int) $row['now_available'] ? ' · Currently out of stock' : '');
    }
    unset($row);
    return $rows;
}

function suggestion_unlike(int $id): void
{
    db()->prepare("UPDATE suggestions SET status = 'removed' WHERE id = ? AND status = 'yes'")->execute([$id]);
}

function suggestions_recently_seen_urls(): array
{
    $cutoff = gmdate('c', time() - 30 * 86400);
    $stmt = db()->prepare("SELECT url FROM suggestions WHERE created_at >= ? OR status IN ('pending', 'yes') UNION SELECT url FROM liked_links");
    $stmt->execute([$cutoff]);
    $urls = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $url) {
        $urls[url_key((string) $url)] = true;
    }
    return $urls;
}

function suggestions_candidate_pool(): array
{
    $rows = db()->query('SELECT * FROM products WHERE (available IS NULL OR available = 1) AND price IS NOT NULL ORDER BY last_seen_at DESC LIMIT 400')->fetchAll();
    $seen = suggestions_recently_seen_urls();
    $pool = [];
    foreach ($rows as $row) {
        if (isset($seen[url_key((string) $row['url'])])) {
            continue;
        }
        if (!empty($row['brand']) && brand_is_blocked((string) $row['brand'])) {
            continue;
        }
        $row['score'] = product_score($row);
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
    $exploreSlots = max(1, (int) floor($limit / 4));
    foreach (array_slice($pool, 0, $limit - $exploreSlots) as $row) {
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
        if (!isset($picked[$row['url']])) {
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

function suggestions_shortlist(array $pool): array
{
    // Mix the best-scoring items with a spread of others so Claude has real choice.
    $noted = notes_recent_brands();
    $asked = [];
    $perBrand = [];
    foreach ($pool as $row) {
        $brand = mb_strtolower((string) ($row['brand'] ?? ''));
        if (isset($noted[$brand]) && ($perBrand[$brand] ?? 0) < 3 && count($asked) < 6) {
            $asked[$row['url']] = $row;
            $perBrand[$brand] = ($perBrand[$brand] ?? 0) + 1;
        }
    }
    $pool = array_values(array_filter($pool, fn($r) => !isset($asked[$r['url']])));
    $top = array_values($asked);
    $rest = [];
    $counts = [];
    foreach ($pool as $row) {
        $brand = mb_strtolower((string) ($row['brand'] ?? ''));
        if (count($top) < 16 + count($asked) && ($counts[$brand] ?? 0) < 3) {
            $top[] = $row;
            $counts[$brand] = ($counts[$brand] ?? 0) + 1;
        } else {
            $rest[] = $row;
        }
    }
    shuffle($rest);
    $nearby = array_values(array_filter($rest, fn($r) => ($r['source'] ?? '') === 'nearby'));
    usort($nearby, fn($a, $b) => $b['score'] <=> $a['score']);
    $other = array_values(array_filter($rest, fn($r) => ($r['source'] ?? '') !== 'nearby'));
    return array_merge($top, array_slice(array_merge(array_slice($nearby, 0, 8), $other), 0, 14));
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
        if (isset($noted[mb_strtolower((string) ($row['brand'] ?? ''))])) {
            $candidate['asked_about'] = true;
        }
        $candidates[] = $candidate;
    }
    $seen = array_keys(suggestions_recently_seen_urls());

    $system = 'You are a personal stylist choosing ' . $limit . ' clothing suggestions. ' . style_rules() . ' '
        . 'Aim for variety across garment types and brands. Make one or two picks exploratory: a nearby brand, a new idea, or a previously cooled brand. '
        . 'Mark those with "explore":true. Candidates marked new_brand come from brands worth exploring; include at least one when a suitable one exists. '
        . 'Candidates marked asked_about come from brands the shopper recently mentioned in a note; include one or two of them. '
        . 'Follow the shopper\'s recent reasons closely. ';
    $input = ['shopper' => style_context(), 'candidates' => $candidates];

    if ($wide) {
        $webCount = $shortlist ? (int) ceil($limit / 2) : $limit;
        $system .= discover_search_rules() . ' Find up to ' . ($webCount + 2) . ' products on the web, favouring sales and brands beyond the ones already in candidates. '
            . 'Include a good match even if its price is not shown. Do not repeat anything in already_seen. '
            . 'Also rank ' . $limit . ' candidates in local; the top ones will be used. '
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
        $json = claude_json($system . 'Choose only from candidates. Return {"local":[{"id":0,"reason":"why","explore":false}]}.', json_for_prompt($input));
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
    $local = array_values($local);
    while (($web || $local) && count($picked) < $limit) {
        if ($local) {
            $picked[] = array_shift($local);
        }
        if ($web && count($picked) < $limit) {
            $picked[] = array_shift($web);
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

    $pool = suggestions_candidate_pool();
    $stale = db()->prepare('SELECT COUNT(*) FROM shops s LEFT JOIN brands b ON b.id = s.brand_id WHERE (s.last_checked_at IS NULL OR s.last_checked_at < ?) AND COALESCE(b.never_show, 0) = 0');
    $stale->execute([gmdate('c', time() - 3 * 86400)]);
    $unchecked = (int) $stale->fetchColumn();
    if ($unchecked > 0) {
        watch_run_batch(min(8, $unchecked), 20);
    } elseif (count($pool) < 12 || !claude_available()) {
        watch_run_batch(count($pool) < 12 ? 2 : 1, 25);
    }
    if ($wide && claude_available()) {
        discover_nearby_brands();
    }
    $pool = suggestions_candidate_pool();

    $picked = claude_available() ? suggestions_from_claude($pool, $limit, $wide) : null;
    $picked ??= suggestions_pick_with_exploration($pool, $limit);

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

    // A yes on a newly discovered brand adds that brand to the watch list.
    if ($decision === 'yes' && !empty($product['brand'])) {
        $exists = db()->prepare('SELECT 1 FROM brands WHERE lower(name) = lower(?)');
        $exists->execute([$product['brand']]);
        if (!$exists->fetchColumn()) {
            shop_ensure_from_url((string) $product['url'], (string) $product['brand']);
        }
    }
    return $learned;
}
