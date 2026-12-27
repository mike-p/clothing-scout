<?php

declare(strict_types=1);

function lookup_enrich_with_claude(array $product, string $note, string $html = '', bool $needsFetch = false): array
{
    if (!claude_available()) {
        return $product;
    }

    $pageText = $html !== '' ? catalog_text(preg_replace('#<(script|style|svg)[^>]*>.*?</\1>#is', ' ', $html) ?? '', 3000) : '';
    $payload = json_for_prompt([
        'url' => $product['url'] ?? '',
        'known' => product_for_prompt($product),
        'shopper_note' => $note,
        'page_text' => $pageText,
    ]);
    $system = 'Identify the clothing product at this link. Return {"title":"","brand":"","retailer":"","type":"garment type","colour":"",'
        . '"price":number or null,"was":number or null,"currency":"GBP","description":"one sentence on cut, fabric and style","search_terms":["up to 4 phrases"]}. '
        . 'Use only facts from the data provided' . ($needsFetch ? ' or from fetching and searching for this exact page' : '') . '. Leave unknown fields empty or null.';

    if ($needsFetch) {
        $result = claude_search_json($system, $payload, 1, 1, 40);
        $json = $result['json'] ?? null;
    } else {
        $content = [['type' => 'text', 'text' => $payload]];
        $image = safe_link($product['image_url'] ?? '');
        if ($image !== '') {
            array_unshift($content, ['type' => 'image', 'source' => ['type' => 'url', 'url' => $image]]);
        }
        $json = claude_json($system, $content);
        if ($json === null && $image !== '') {
            $json = claude_json($system, $payload);
        }
    }
    if (!$json) {
        return $product;
    }

    $map = ['title' => 'title', 'brand' => 'brand', 'retailer' => 'retailer', 'type' => 'product_type', 'colour' => 'colour', 'description' => 'description'];
    foreach ($map as $from => $to) {
        $value = trim(catalog_scalar($json[$from] ?? ''));
        if ($value === '') {
            continue;
        }
        $keepKnown = in_array($to, ['title', 'brand'], true) && !empty($product['structured']) && !empty($product[$to]);
        if (!$keepKnown) {
            $product[$to] = mb_substr($value, 0, $to === 'description' ? 300 : 160);
        }
    }
    if (($product['price'] ?? null) === null && is_numeric($json['price'] ?? null) && (float) $json['price'] > 0) {
        $product['price'] = (float) $json['price'];
        if (is_numeric($json['was'] ?? null) && (float) $json['was'] > $product['price']) {
            $product['compare_at_price'] = (float) $json['was'];
            $product['on_sale'] = true;
        }
        if (is_string($json['currency'] ?? null) && preg_match('/^[A-Z]{3}$/', $json['currency'])) {
            $product['currency'] = $json['currency'];
        }
    }
    $product['search_terms'] = array_slice(array_values(array_filter((array) ($json['search_terms'] ?? []), 'is_string')), 0, 4);
    return $product;
}

function lookup_same_item(array $product): array
{
    $matches = [];
    $title = mb_strtolower((string) ($product['title'] ?? ''));
    $brand = mb_strtolower((string) ($product['brand'] ?? ''));
    $origin = origin_of((string) ($product['url'] ?? ''));
    foreach (db()->query('SELECT * FROM products ORDER BY last_seen_at DESC LIMIT 600') as $row) {
        if (origin_of((string) $row['url']) === $origin) {
            continue;
        }
        similar_text($title, mb_strtolower((string) $row['title']), $percent);
        $sameBrand = $brand !== '' && mb_strtolower((string) $row['brand']) === $brand;
        if ($percent >= 90 || ($sameBrand && $percent >= 80)) {
            $matches[] = $row;
        }
    }
    return $matches;
}

function lookup_local_similar(array $product, int $limit = 12): array
{
    $terms = array_merge([$product['product_type'] ?? '', $product['colour'] ?? '', $product['title'] ?? ''], $product['search_terms'] ?? []);
    $candidates = catalog_search_products(implode(' ', $terms), $limit + 1);
    $key = url_key((string) ($product['url'] ?? ''));
    return array_slice(array_values(array_filter($candidates, fn($row) => url_key((string) $row['url']) !== $key)), 0, $limit);
}

function lookup_wide_search(array $product, array $local): ?array
{
    $localForPrompt = [];
    foreach ($local as $i => $row) {
        $localForPrompt[] = ['id' => $i] + product_for_prompt($row);
    }

    $result = claude_search_json(
        'You are a personal shopping scout. ' . discover_search_rules() . ' ' . style_rules() . "\n"
        . 'Find (1) other retailers selling this exact same item and (2) similar items with a comparable cut, fabric, colour and feel, including other brands. '
        . 'Return {"same":[' . discover_item_shape() . '],"similar":[' . discover_item_shape() . '],"local_similar":[{"id":0,"reason":"why"}]}. '
        . 'Up to 4 same, up to 6 similar from the web, and up to 4 local_similar chosen from local_candidates. Only include genuinely close matches.',
        json_for_prompt([
            'item' => ['url' => $product['url']] + product_for_prompt($product),
            'search_terms' => $product['search_terms'] ?? [],
            'local_candidates' => $localForPrompt,
            'shopper' => style_context(),
        ]),
        3,
        0,
        80
    );
    if ($result === null) {
        return null;
    }

    $json = $result['json'];
    $origin = origin_of((string) $product['url']);
    $same = array_values(array_filter(
        discover_accept((array) ($json['same'] ?? []), $result['sources'], 4),
        fn($row) => origin_of($row['url']) !== $origin
    ));
    $similar = discover_accept((array) ($json['similar'] ?? []), $result['sources'], 6);
    foreach (array_slice((array) ($json['local_similar'] ?? []), 0, 4) as $pick) {
        $id = is_array($pick) ? ($pick['id'] ?? null) : null;
        if (is_numeric($id) && isset($local[(int) $id])) {
            $row = $local[(int) $id];
            $row['reason'] = mb_substr((string) ($pick['reason'] ?? ''), 0, 300);
            $similar[] = $row;
        }
    }
    return ['same' => $same, 'similar' => $similar];
}

function lookup_dedupe(array $rows, array $exclude = []): array
{
    $seen = array_fill_keys(array_map('url_key', $exclude), true);
    $out = [];
    foreach ($rows as $row) {
        $key = url_key((string) ($row['url'] ?? ''));
        if ($key === '' || isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = $row;
    }
    return $out;
}

function lookup_run(string $url, string $note = ''): array
{
    @set_time_limit(180);
    $url = trim($url);
    $note = mb_substr(trim($note), 0, 500);
    if ($url === '' || !is_public_url($url)) {
        return ['ok' => false, 'error' => 'Paste a full product link, starting with https://'];
    }

    $read = catalog_read_product_url($url);
    $product = is_array($read['product'] ?? null) ? $read['product'] : ['url' => $url, 'title' => '', 'brand' => '', 'price' => null];
    $product['url'] = $product['url'] ?: $url;
    $thin = empty($read['ok']) || ($read['source'] ?? '') === 'url-handle' || ($product['price'] ?? null) === null;

    if (empty($read['ok']) && $note === '' && !claude_available()) {
        return ['ok' => false, 'error' => ($read['error'] ?? 'Could not read that link.') . ' Add a short note about the piece and try again.'];
    }

    $product = lookup_enrich_with_claude($product, $note, (string) ($read['html'] ?? ''), $thin);
    if (empty($product['title'])) {
        if ($note === '') {
            return ['ok' => false, 'error' => 'Could not work out what that link is. Add a short note about the piece and try again.'];
        }
        $product['title'] = $note;
    }
    if ($note !== '' && empty($product['description'])) {
        $product['description'] = $note;
    }

    $shop = shop_ensure_from_url($product['url'], ($product['brand'] ?? '') ?: null);
    $shopId = ($shop && origin_of($shop['url']) === origin_of($product['url'])) ? (int) $shop['id'] : null;
    catalog_upsert_product($shopId, $product + ['source' => 'link']);
    $product['id'] = product_by_url($product['url'])['id'] ?? null;

    $seen = db()->prepare('SELECT 1 FROM liked_links WHERE url = ? LIMIT 1');
    $seen->execute([$product['url']]);
    $alreadyLiked = (bool) $seen->fetchColumn();
    db()->prepare('INSERT INTO liked_links(url, note, title, brand, product_json, created_at) VALUES(?, ?, ?, ?, ?, ?)')
        ->execute([$product['url'], $note, $product['title'], $product['brand'] ?? '', json_for_prompt($product), now_iso()]);
    if (!$alreadyLiked) {
        record_feedback(null, $product, 'yes', $note !== '' ? $note : 'Liked from a pasted link', 1.2);
    }

    if ($shop && empty($shop['last_checked_at'])) {
        watch_check_shop($shop);
    }

    $local = lookup_local_similar($product);
    $wide = claude_available() ? lookup_wide_search($product, $local) : null;

    $buy = lookup_dedupe(array_merge([$product], $wide['same'] ?? [], lookup_same_item($product)));
    usort($buy, fn($a, $b) => ($a['price'] ?? PHP_FLOAT_MAX) <=> ($b['price'] ?? PHP_FLOAT_MAX));
    $similar = lookup_dedupe($wide ? $wide['similar'] : array_slice($local, 0, 8), array_column($buy, 'url'));

    $result = [
        'ok' => true,
        'product' => $product,
        'buy' => $buy,
        'similar' => array_slice($similar, 0, 10),
        'note' => $note,
        'wide' => $wide !== null,
    ];
    db()->prepare('INSERT INTO lookups(url, note, result_json, created_at) VALUES(?, ?, ?, ?)')
        ->execute([$product['url'], $note, json_for_prompt($result), now_iso()]);
    return $result;
}

function lookup_latest(): ?array
{
    $row = db()->query('SELECT result_json FROM lookups ORDER BY id DESC LIMIT 1')->fetch();
    $decoded = $row ? json_decode((string) $row['result_json'], true) : null;
    return is_array($decoded) ? $decoded : null;
}

function liked_links_recent(int $limit = 12): array
{
    $stmt = db()->prepare('SELECT * FROM liked_links WHERE id IN (SELECT MAX(id) FROM liked_links GROUP BY url) ORDER BY id DESC LIMIT ?');
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}
