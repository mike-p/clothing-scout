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
    $profile = profile_get();
    $style = style_get();
    $json = claude_json(
        'You interpret a note a UK shopper left for their clothing scout, and update their profile where the note changes it. '
        . 'Return {"summary":"one short sentence describing what you learned or changed",'
        . '"brands":[{"brand":"official brand name","url":"https://official-shop or empty"}],'
        . '"tags":[{"tag":"kind:value","weight":1.0}],'
        . '"add":{"brands":[],"clothing_types":[],"colours_like":[],"colours_avoid":[]},'
        . '"remove":{"brands":[],"clothing_types":[],"colours_like":[],"colours_avoid":[]},'
        . '"set":{"sizes":"","price_limits":"","notes":""},'
        . '"hide_brands":["brand"],'
        . '"style_summary":"","search_ideas":[]}. '
        . 'Only change profile fields the note actually affects, and leave every other add, remove, set and hide_brands entry out. '
        . 'add and remove take short single entries without commas. When removing, copy the entry exactly as it appears in the profile. '
        . 'set replaces the whole field, so carry over everything in it that still applies. price_limits holds the most they would pay, written as "Up to £200 for most clothes, up to £300 for jackets and coats". notes holds fit, fabric and occasion preferences. '
        . 'A casual "check this out" about a brand only goes in brands. Add a brand to the profile when they say they like, wear or want to keep following it. '
        . 'hide_brands is only for brands they clearly want gone from their suggestions; also remove those from the profile. A caveat such as "expensive" is not a reason to hide. '
        . 'When the profile changes, give style_summary as 2-3 sentences updating the current style summary, and up to 6 search_ideas that reflect the change. Otherwise leave both empty. '
        . 'brands lists only brands or shops they want to try, like or love, up to 6, including multi-brand stockists and boutiques. Leave url empty unless you are confident. '
        . 'If they mention a street or area, include up to 3 real clothing shops or brands found there. '
        . 'Keep caveats such as a brand being expensive in the summary. '
        . 'If they refer to "this brand" without naming it and the recent suggestions do not make it clear, leave brands empty and say so in the summary. '
        . 'kind must be one of: ' . implode(', ', array_diff(PREF_TAG_KINDS, ['price'])) . '. value should be a short lowercase word or phrase likely to appear in product names or descriptions. '
        . 'weight is between -3 and 3: positive for things they want more of, negative for less. Use about 1 for "check this out" and 2.5 for "I love". '
        . 'Include a brand tag for each brand they mention. Reuse existing tags where they fit. Use at most 8 tags.',
        json_for_prompt([
            'note' => $body,
            'profile' => $profile,
            'style_summary' => $style['summary'] ?? '',
            'search_ideas' => $style['search_ideas'] ?? [],
            'watched_brands' => array_column(brands_all(), 'name'),
            'brands_to_explore' => array_column(style_get()['nearby_brands'] ?? [], 'brand'),
            'recent_suggestions' => $recent,
            'existing_tags' => array_slice(array_keys(preference_map()), 0, 80),
        ])
    );

    $tags = [];
    $brands = [];
    $changes = ['add' => [], 'remove' => [], 'set' => [], 'hide' => [], 'style' => []];
    if ($json) {
        $entries = fn($list, int $max = 10) => array_slice(array_values(array_filter(array_map(
            fn($v) => is_string($v) ? mb_substr(trim(str_replace([',', ';', "\n"], ' ', $v)), 0, 80) : '',
            is_array($list) ? $list : []
        ), fn($v) => $v !== '')), 0, $max);
        foreach (array_keys(PROFILE_LIST_FIELDS) as $field) {
            foreach (['add', 'remove'] as $op) {
                $list = $entries(is_array($json[$op] ?? null) ? ($json[$op][$field] ?? []) : []);
                if ($list) {
                    $changes[$op][$field] = $list;
                }
            }
        }
        foreach (['sizes' => 300, 'price_limits' => 120, 'notes' => 1000] as $field => $max) {
            $value = is_array($json['set'] ?? null) ? ($json['set'][$field] ?? '') : '';
            $value = is_scalar($value) ? mb_substr(trim((string) $value), 0, $max) : '';
            if ($field === 'price_limits') {
                $limits = price_limits_parse($value, price_limits());
                $value = $limits ? price_limits_text($limits) : '';
            }
            if ($value !== '') {
                $changes['set'][$field] = $value;
            }
        }
        $changes['hide'] = array_values(array_unique(array_merge($entries($json['hide_brands'] ?? [], 6), $changes['remove']['brands'] ?? [])));
        if ($changes['hide']) {
            $changes['remove']['brands'] = $changes['hide'];
        }
        if ($changes['add'] || $changes['remove'] || $changes['set']) {
            $summaryText = is_string($json['style_summary'] ?? null) ? mb_substr(trim($json['style_summary']), 0, 600) : '';
            if ($summaryText !== '') {
                $changes['style']['summary'] = $summaryText;
            }
            $ideas = array_slice(array_values(array_filter(array_map(
                fn($v) => is_string($v) ? mb_substr(trim($v), 0, 120) : '',
                is_array($json['search_ideas'] ?? null) ? $json['search_ideas'] : []
            ))), 0, 6);
            if ($ideas) {
                $changes['style']['search_ideas'] = $ideas;
            }
        }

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
        // Brands added to the profile also go on the watch list.
        foreach ($changes['add']['brands'] ?? [] as $name) {
            $brands[mb_strtolower($name)] ??= ['brand' => $name, 'url' => ''];
            $tags[tag_normalise('brand:' . $name)] ??= 1.2;
        }
        foreach ($changes['hide'] as $name) {
            unset($brands[mb_strtolower($name)]);
        }
        $given = array_keys($tags);
        foreach (['add' => 1.0, 'remove' => -1.0] as $op => $sign) {
            foreach ($changes[$op] as $field => $list) {
                $weight = $field === 'colours_avoid' ? -$sign : $sign;
                foreach ($list as $item) {
                    $key = profile_item_key($field, $item);
                    $covered = array_filter($given, fn($t) => $t === $key || ($field !== 'brands' && str_contains($key, explode(':', $t, 2)[1] ?? "\0")));
                    if ($key !== '' && !$covered) {
                        $tags[$key] ??= $weight;
                    }
                }
            }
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
    return ['summary' => $summary, 'tags' => $tags, 'brands' => array_values($brands), 'changes' => $changes];
}

function note_add(string $body): ?string
{
    $body = mb_substr(trim($body), 0, 1000);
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
        $existing = brand_find($name);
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

    $changes = $read['changes'];
    $hidden = [];
    foreach ($changes['hide'] as $name) {
        $existing = brand_find($name);
        if ($existing && !empty($existing['never_show'])) {
            continue;
        }
        $name = $existing ? (string) $existing['name'] : $name;
        brand_never_show($name);
        $hidden[] = $name;
    }
    if ($hidden) {
        $summary = trim($summary . ' Hid ' . implode(', ', $hidden) . '.');
    }

    $profileEffects = note_apply_profile($changes, $read['tags']);
    $effects = ['tags' => $read['tags'], 'brands' => $brands, 'added' => $added];
    if ($hidden) {
        $effects['hidden'] = $hidden;
    }
    if ($profileEffects) {
        $effects['profile'] = $profileEffects;
    }

    db()->prepare('INSERT INTO notes(body, interpretation, effects_json, created_at) VALUES(?, ?, ?, ?)')
        ->execute([$body, $summary, json_for_prompt($effects), now_iso()]);
    return $summary;
}

/** Apply a note's profile edits and return what is needed to undo them. */
function note_apply_profile(array $changes, array $tags): array
{
    $profile = profile_get();
    $undo = [];
    foreach (array_keys(PROFILE_LIST_FIELDS) as $field) {
        $before = split_list($profile[$field]);
        $after = split_list(profile_list_edit($field, $profile[$field], $changes['add'][$field] ?? [], $changes['remove'][$field] ?? []));
        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));
        if ($added || $removed) {
            $profile[$field] = implode(', ', $after);
            $undo['lists'][$field] = ['added' => $added, 'removed' => $removed];
        }
    }
    foreach ($changes['set'] as $field => $value) {
        if ($value !== $profile[$field]) {
            $undo['set'][$field] = ['before' => $profile[$field], 'after' => $value];
            $profile[$field] = $value;
        }
    }
    if (!$undo || (trim($profile['brands']) === '' && trim($profile['clothing_types']) === '')) {
        return [];
    }
    profile_store($profile);

    $style = style_get();
    if ($style) {
        $next = array_merge($style, $changes['style']);
        foreach ($tags as $tag => $delta) {
            $likes = array_values(array_diff($next['likes'] ?? [], [$tag]));
            $dislikes = array_values(array_diff($next['dislikes'] ?? [], [$tag]));
            if ($delta > 0) {
                array_unshift($likes, $tag);
            } else {
                array_unshift($dislikes, $tag);
            }
            $next['likes'] = array_slice($likes, 0, 16);
            $next['dislikes'] = array_slice($dislikes, 0, 16);
        }
        foreach (['summary', 'search_ideas', 'likes', 'dislikes'] as $key) {
            if (($next[$key] ?? null) !== ($style[$key] ?? null)) {
                $undo['style'][$key] = ['before' => $style[$key] ?? null, 'after' => $next[$key]];
            }
        }
        setting_set('style_json', json_for_prompt($next));
    }
    return $undo;
}

function note_undo_profile(array $undo): void
{
    $profile = profile_get();
    foreach ($undo['lists'] ?? [] as $field => $edit) {
        $profile[$field] = profile_list_edit($field, $profile[$field], $edit['removed'], $edit['added']);
    }
    // Leave a field alone if a later update has changed it again.
    foreach ($undo['set'] ?? [] as $field => $edit) {
        if (($profile[$field] ?? null) === $edit['after']) {
            $profile[$field] = $edit['before'];
        }
    }
    profile_store($profile);

    $style = style_get();
    foreach ($undo['style'] ?? [] as $key => $edit) {
        if (($style[$key] ?? null) === $edit['after']) {
            $style[$key] = $edit['before'];
        }
    }
    if (!empty($undo['style'])) {
        setting_set('style_json', json_for_prompt($style));
    }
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
    if (!empty($effects['profile'])) {
        note_undo_profile($effects['profile']);
    }
    foreach ($effects['hidden'] ?? [] as $name) {
        brand_allow((string) $name);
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
        $liked = db()->prepare("SELECT 1 FROM suggestions WHERE status IN ('yes', 'good') AND lower(brand) = lower(?) LIMIT 1");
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
