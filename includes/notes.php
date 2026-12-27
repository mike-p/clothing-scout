<?php

declare(strict_types=1);

function notes_all(int $limit = 50): array
{
    $stmt = db()->prepare('SELECT * FROM notes ORDER BY id DESC LIMIT ?');
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function notes_for_prompt(int $limit = 20): array
{
    return array_map(fn($n) => array_filter([
        'note' => $n['body'],
        'learned' => $n['interpretation'],
        'days_ago' => (int) floor((time() - (int) strtotime((string) $n['created_at'])) / 86400),
    ], fn($v) => $v !== null && $v !== ''), notes_all($limit));
}

/** Brands the shopper asked about in a note during the last two weeks. */
function notes_recent_brands(): array
{
    $cutoff = gmdate('c', time() - 14 * 86400);
    $brands = [];
    foreach (notes_all(20) as $note) {
        if ($note['created_at'] < $cutoff) {
            break;
        }
        $effects = json_decode((string) $note['effects_json'], true) ?: [];
        foreach ($effects['brands'] ?? [] as $brand) {
            $brands[mb_strtolower($brand)] = true;
        }
    }
    return $brands;
}

function note_interpret(string $body): array
{
    $recent = db()->query('SELECT brand, title FROM suggestions ORDER BY id DESC LIMIT 18')->fetchAll();
    $json = claude_json(
        'You interpret a quick note a UK shopper left for their clothing scout. '
        . 'Return {"summary":"one short sentence describing what you learned",'
        . '"brands":[{"brand":"official brand name","url":"https://official-shop or empty"}],'
        . '"tags":[{"tag":"kind:value","weight":1.0}]}. '
        . 'brands lists only brands or shops they want to try, like or love, up to 6. Leave url empty unless you are confident. '
        . 'If they mention a street or area, include up to 3 real clothing shops or brands found there. '
        . 'Keep caveats such as a brand being expensive in the summary. '
        . 'If they refer to "this brand" without naming it and the recent suggestions do not make it clear, leave brands empty and say so in the summary. '
        . 'kind must be one of: ' . implode(', ', array_diff(PREF_TAG_KINDS, ['price'])) . '. value should be a short lowercase word or phrase likely to appear in product names or descriptions. '
        . 'weight is between -3 and 3: positive for things they want more of, negative for less. Use about 1 for "check this out" and 2.5 for "I love". '
        . 'Include a brand tag for each brand they mention. Reuse existing tags where they fit. Use at most 8 tags.',
        json_for_prompt([
            'note' => $body,
            'watched_brands' => array_column(brands_all(), 'name'),
            'brands_to_explore' => array_column(style_get()['nearby_brands'] ?? [], 'brand'),
            'recent_suggestions' => $recent,
            'existing_tags' => array_slice(array_keys(preference_map()), 0, 80),
        ])
    );

    $tags = [];
    $brands = [];
    if ($json) {
        foreach (array_slice(is_array($json['tags'] ?? null) ? $json['tags'] : [], 0, 8) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $tag = tag_normalise((string) ($entry['tag'] ?? ''));
            $weight = is_numeric($entry['weight'] ?? null) ? max(-3.0, min(3.0, (float) $entry['weight'])) : 0.0;
            if ($tag !== '' && $weight != 0.0) {
                $tags[$tag] = $weight;
            }
        }
        foreach (array_slice(is_array($json['brands'] ?? null) ? $json['brands'] : [], 0, 6) as $entry) {
            $name = mb_substr(trim((string) (is_array($entry) ? ($entry['brand'] ?? '') : $entry)), 0, 80);
            if ($name === '') {
                continue;
            }
            $brands[mb_strtolower($name)] = ['brand' => $name, 'url' => safe_link(is_array($entry) ? ($entry['url'] ?? '') : '')];
            $tag = tag_normalise('brand:' . $name);
            foreach ($tags as $other => $weight) {
                if ($other !== $tag && str_starts_with($other, 'brand:') && (str_starts_with($tag, $other) || str_starts_with($other, $tag))) {
                    $tags[$tag] ??= $weight;
                    unset($tags[$other]);
                }
            }
            $tags[$tag] ??= 1.0;
        }
        $summary = mb_substr(trim((string) ($json['summary'] ?? '')), 0, 240);
    } else {
        // Without Claude, pick up brands already known to the scout.
        $known = array_merge(array_column(brands_all(), 'name'), array_column(style_get()['nearby_brands'] ?? [], 'brand'), array_column($recent, 'brand'));
        foreach (array_unique(array_filter($known)) as $name) {
            if (preg_match('/\b' . preg_quote((string) $name, '/') . '\b/i', $body)) {
                $brands[mb_strtolower($name)] = ['brand' => $name, 'url' => ''];
                $tags[tag_normalise('brand:' . $name)] = 1.5;
            }
        }
        $summary = $brands ? 'Noted your interest in ' . implode(', ', array_column($brands, 'brand')) . '.' : '';
    }
    return ['summary' => $summary, 'tags' => $tags, 'brands' => array_values($brands)];
}

function note_add(string $body): ?string
{
    $body = mb_substr(trim($body), 0, 500);
    if ($body === '') {
        return null;
    }
    @set_time_limit(120);
    $read = note_interpret($body);

    $pasted = preg_match('#https?://[^\s<>"]+#i', $body, $m) ? safe_link(rtrim($m[0], '.,)')) : '';
    $brands = [];
    $added = [];
    foreach ($read['brands'] as $entry) {
        $name = $entry['brand'];
        $stmt = db()->prepare('SELECT * FROM brands WHERE lower(name) = lower(?)');
        $stmt->execute([$name]);
        $existing = $stmt->fetch();
        if ($existing) {
            $name = (string) $existing['name'];
            if (!empty($existing['never_show'])) {
                brand_allow($name);
            }
            $id = (int) $existing['id'];
        } else {
            $url = note_brand_url($name, $entry['url'], count($read['brands']) === 1 ? $pasted : '');
            $id = brand_upsert($name, 'note', $url ?: null);
            $added[] = $id;
        }
        $brands[] = $name;

    }

    foreach ($read['tags'] as $tag => $delta) {
        preference_bump($tag, $delta);
    }

    $summary = $read['summary'];
    if ($added) {
        $names = array_column(array_filter(brands_all(), fn($b) => in_array((int) $b['id'], $added, true)), 'name');
        $summary = trim($summary . ' Added ' . implode(', ', $names) . ' to your watch list.');
    }

    db()->prepare('INSERT INTO notes(body, interpretation, effects_json, created_at) VALUES(?, ?, ?, ?)')
        ->execute([$body, $summary, json_for_prompt(['tags' => $read['tags'], 'brands' => $brands, 'added' => $added]), now_iso()]);
    return $summary;
}

function note_brand_url(string $brand, string $guess, string $pasted): string
{
    $key = mb_strtolower($brand);
    $slug = preg_replace('/[^a-z0-9]/', '', $key) ?? '';
    $hostHas = fn(string $url) => $slug !== '' && str_contains(preg_replace('/[^a-z0-9]/', '', strtolower((string) parse_url($url, PHP_URL_HOST))) ?? '', $slug);
    if ($pasted !== '' && is_public_url($pasted) && ($hostHas($pasted) || shop_page_matches_brand(http_get(origin_of($pasted), 6), $brand))) {
        return origin_of($pasted);
    }
    if (isset(shop_known_urls()[$key])) {
        return shop_known_urls()[$key];
    }
    foreach (style_get()['nearby_brands'] ?? [] as $near) {
        if (mb_strtolower($near['brand']) === $key && !empty($near['url'])) {
            return $near['url'];
        }
    }
    // Reuse the shop a previously suggested item from this brand came from.
    $stmt = db()->prepare('SELECT url FROM products WHERE lower(brand) = lower(?) ORDER BY id DESC LIMIT 10');
    $stmt->execute([$brand]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $url) {
        if ($hostHas((string) $url)) {
            return origin_of((string) $url);
        }
    }
    if ($guess !== '' && shop_page_matches_brand(http_get($guess, 6), $brand)) {
        return $guess;
    }
    return '';
}

function note_delete(int $id): bool
{
    $stmt = db()->prepare('SELECT * FROM notes WHERE id = ?');
    $stmt->execute([$id]);
    $note = $stmt->fetch();
    if (!$note) {
        return false;
    }
    $effects = json_decode((string) $note['effects_json'], true) ?: [];
    foreach ($effects['tags'] ?? [] as $tag => $delta) {
        preference_bump((string) $tag, -preference_decayed((float) $delta, (string) $note['created_at']));
    }
    db()->prepare('DELETE FROM notes WHERE id = ?')->execute([$id]);

    // Drop a brand this note introduced, unless something else has since used it.
    $stillNoted = [];
    foreach (notes_all(200) as $other) {
        foreach ((json_decode((string) $other['effects_json'], true) ?: [])['brands'] ?? [] as $brand) {
            $stillNoted[mb_strtolower($brand)] = true;
        }
    }
    $inBrief = array_map('mb_strtolower', split_list(profile_get()['brands']));
    foreach ($effects['added'] ?? [] as $brandId) {
        $stmt = db()->prepare("SELECT * FROM brands WHERE id = ? AND source = 'note'");
        $stmt->execute([$brandId]);
        $brand = $stmt->fetch();
        if (!$brand) {
            continue;
        }
        $key = mb_strtolower((string) $brand['name']);
        $liked = db()->prepare("SELECT 1 FROM suggestions WHERE status = 'yes' AND lower(brand) = lower(?) LIMIT 1");
        $liked->execute([$brand['name']]);
        if (isset($stillNoted[$key]) || in_array($key, $inBrief, true) || $liked->fetchColumn()) {
            continue;
        }
        db()->prepare('UPDATE products SET shop_id = NULL, source = ? WHERE shop_id IN (SELECT id FROM shops WHERE brand_id = ?)')->execute(['nearby', $brandId]);
        db()->prepare('DELETE FROM shops WHERE brand_id = ?')->execute([$brandId]);
        db()->prepare('DELETE FROM brands WHERE id = ?')->execute([$brandId]);
    }
    return true;
}
