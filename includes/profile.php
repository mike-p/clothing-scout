<?php

declare(strict_types=1);

function profile_defaults(): array
{
    return [
        'brands' => '',
        'clothing_types' => '',
        'sizes' => '',
        'colours_like' => '',
        'colours_avoid' => '',
        'budget' => '',
        'notes' => '',
    ];
}

function profile_labels(): array
{
    return [
        'brands' => 'Brands',
        'clothing_types' => 'Clothes',
        'sizes' => 'Sizes',
        'colours_like' => 'Colours you like',
        'colours_avoid' => 'Colours to avoid',
        'budget' => 'Budget',
        'notes' => 'Other notes',
    ];
}

const PROFILE_LIST_FIELDS = ['brands' => 'brand', 'clothing_types' => 'type', 'colours_like' => 'colour', 'colours_avoid' => 'colour'];

function profile_store(array $profile): void
{
    setting_set('profile_json', json_encode(array_merge(profile_defaults(), $profile), JSON_UNESCAPED_UNICODE));
}

function profile_item_key(string $field, string $item): string
{
    return tag_normalise((PROFILE_LIST_FIELDS[$field] ?? 'detail') . ':' . $item);
}

/** Add and remove entries in one of the list fields, keeping the rest as written. */
function profile_list_edit(string $field, string $value, array $add, array $remove): string
{
    $drop = array_map(fn($i) => profile_item_key($field, $i), $remove);
    $items = array_values(array_filter(split_list($value), fn($i) => !in_array(profile_item_key($field, $i), $drop, true)));
    $have = array_map(fn($i) => profile_item_key($field, $i), $items);
    foreach ($add as $item) {
        $key = profile_item_key($field, $item);
        if ($key !== '' && !in_array($key, $have, true)) {
            $items[] = $item;
            $have[] = $key;
        }
    }
    return implode(', ', $items);
}

function profile_get(): array
{
    $raw = setting_get('profile_json');
    if ($raw === null) {
        return profile_defaults();
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? array_merge(profile_defaults(), $decoded) : profile_defaults();
}

function profile_is_ready(): bool
{
    $profile = profile_get();
    return trim($profile['brands']) !== '' || trim($profile['clothing_types']) !== '';
}

function profile_save(array $input): void
{
    $previous = setting_get('profile_json') !== null ? profile_get() : null;
    $profile = profile_defaults();
    foreach ($profile as $key => $_) {
        $profile[$key] = trim((string) ($input[$key] ?? ''));
    }
    setting_set('profile_json', json_encode($profile, JSON_UNESCAPED_UNICODE));
    style_interpret($profile);
    brands_sync_from_brief($profile['brands']);
    preferences_seed_from_profile($profile, $previous);
}

function style_get(): array
{
    $decoded = json_decode((string) setting_get('style_json', '{}'), true);
    return is_array($decoded) ? $decoded : [];
}

function style_interpret(?array $profile = null): array
{
    $profile ??= profile_get();
    $json = claude_json(
        'You are a personal stylist for a UK shopper. Interpret their written brief. '
        . 'Return {"summary":"2-3 sentences describing their style","department":"menswear|womenswear|unisex|unknown",'
        . '"likes":["kind:value"],"dislikes":["kind:value"],'
        . '"brand_sites":[{"brand":"name as given","url":"https://official-uk-shop"}],'
        . '"nearby_brands":[{"brand":"name","url":"https://official-shop","why":"short reason"}],'
        . '"search_ideas":["short shopping search phrases"]}. '
        . 'kind must be one of: ' . implode(', ', array_diff(PREF_TAG_KINDS, ['price'])) . '. '
        . 'Infer department from the brands and clothing types. Give up to 6 nearby brands they did not list, and up to 6 search ideas. '
        . 'Only include brand sites you are confident about.',
        json_for_prompt($profile)
    );
    if (!$json) {
        return style_get();
    }

    $clean = fn($list, int $max) => array_slice(array_values(array_filter(array_map(
        fn($v) => is_string($v) ? mb_substr(trim($v), 0, 120) : '',
        is_array($list) ? $list : []
    ))), 0, $max);

    $style = [
        'summary' => mb_substr(trim((string) ($json['summary'] ?? '')), 0, 600),
        'department' => in_array($json['department'] ?? '', ['menswear', 'womenswear', 'unisex'], true) ? $json['department'] : 'unknown',
        'likes' => array_values(array_filter(array_map('tag_normalise', $clean($json['likes'] ?? [], 12)))),
        'dislikes' => array_values(array_filter(array_map('tag_normalise', $clean($json['dislikes'] ?? [], 12)))),
        'search_ideas' => $clean($json['search_ideas'] ?? [], 6),
        'nearby_brands' => [],
        'brand_sites' => [],
    ];
    foreach (array_slice(is_array($json['brand_sites'] ?? null) ? $json['brand_sites'] : [], 0, 30) as $site) {
        if (is_array($site) && !empty($site['brand']) && safe_link($site['url'] ?? '')) {
            $style['brand_sites'][mb_strtolower(trim((string) $site['brand']))] = safe_link($site['url']);
        }
    }
    foreach (array_slice(is_array($json['nearby_brands'] ?? null) ? $json['nearby_brands'] : [], 0, 6) as $near) {
        if (is_array($near) && !empty($near['brand'])) {
            $style['nearby_brands'][] = [
                'brand' => mb_substr(trim((string) $near['brand']), 0, 80),
                'url' => safe_link($near['url'] ?? ''),
                'why' => mb_substr(trim((string) ($near['why'] ?? '')), 0, 160),
            ];
        }
    }

    // Claude can guess a wrong domain, so confirm each site mentions the brand.
    $checks = [];
    foreach ($style['brand_sites'] as $brand => $url) {
        $checks[$url] = (string) $brand;
    }
    foreach ($style['nearby_brands'] as $near) {
        if ($near['url'] !== '') {
            $checks[$near['url']] = $near['brand'];
        }
    }
    $verified = [];
    foreach (http_get_many(array_keys($checks), 6) as $url => $page) {
        if (shop_page_matches_brand($page, $checks[$url])) {
            $verified[$url] = true;
        }
    }
    $style['brand_sites'] = array_filter($style['brand_sites'], fn($url) => isset($verified[$url]));
    foreach ($style['nearby_brands'] as &$near) {
        $near['url'] = shop_known_urls()[mb_strtolower($near['brand'])] ?? (isset($verified[$near['url']]) ? $near['url'] : '');
    }
    unset($near);

    $seeded = json_decode((string) setting_get('style_seeded_tags', '[]'), true) ?: [];
    foreach (['likes' => 0.6, 'dislikes' => -0.6] as $group => $delta) {
        foreach ($style[$group] as $tag) {
            if (!in_array($tag, $seeded, true)) {
                preference_bump($tag, $delta);
                $seeded[] = $tag;
            }
        }
    }
    setting_set('style_seeded_tags', json_encode($seeded));
    setting_set('style_json', json_for_prompt($style));
    return $style;
}

function style_ensure(): array
{
    $style = style_get();
    if (!$style && claude_available() && profile_is_ready()) {
        $style = style_interpret();
    }
    return $style;
}

function style_context(): array
{
    $style = style_ensure();
    unset($style['brand_sites']);
    $prefs = preference_all_effective();
    $strong = array_values(array_filter($prefs, fn($p) => abs($p['score']) >= 0.3));
    usort($strong, fn($a, $b) => abs($b['score']) <=> abs($a['score']));
    $scores = [];
    foreach (array_slice($strong, 0, 30) as $p) {
        $scores[$p['tag']] = round($p['score'], 1);
    }
    $blocked = array_values(array_map(fn($b) => $b['name'], array_filter(brands_all(), fn($b) => !empty($b['never_show']))));

    return [
        'brief' => profile_get(),
        'style' => $style,
        'preference_scores' => $scores,
        'recent_feedback' => feedback_history(40),
        'notes' => notes_for_prompt(),
        'purchase_history' => wardrobe_for_prompt(),
        'liked_links' => array_map(fn($l) => array_filter(['title' => $l['title'], 'brand' => $l['brand'], 'note' => $l['note']]), liked_links_recent(10)),
        'never_show_brands' => $blocked,
        'today' => gmdate('Y-m-d'),
    ];
}

function style_rules(): string
{
    return 'Use the shopper context. Respect their department, sizes and budget. '
        . 'In recent_feedback, "wants to buy" is the strongest approval and "good pick, not buying" is also positive. '
        . 'Treat feedback as guidance that fades with age: recent reasons matter most, and older rejections can be revisited. '
        . 'Act on their notes, especially recent ones. '
        . 'Use purchase_history as background on what they actually buy and wear; avoid suggesting items they already own. '
        . 'Never include brands listed in never_show_brands. Prefer items currently on sale when they fit. '
        . 'Write reasons in plain British English, one or two sentences, addressed to the shopper.';
}

function wardrobe_summary(): array
{
    $decoded = json_decode((string) setting_get('wardrobe_json', '{}'), true);
    return is_array($decoded) ? $decoded : [];
}

function wardrobe_for_prompt(): array
{
    $summary = wardrobe_summary();
    if (!$summary) {
        return [];
    }
    $recent = db()->query("SELECT bought_on, brand, item, colour, size, price FROM wardrobe WHERE status = 'kept' AND category NOT IN ('Underwear', 'Socks') ORDER BY bought_on DESC LIMIT 30")->fetchAll();
    return [
        'summary' => $summary['summary'] ?? '',
        'sizes' => $summary['sizes'] ?? '',
        'spending' => $summary['spending'] ?? '',
        'returns' => $summary['returns'] ?? '',
        'recently_kept' => array_map(fn($r) => trim($r['bought_on'] . ' ' . $r['brand'] . ' ' . $r['item'] . ' ' . $r['colour'] . ' ' . $r['size'] . ($r['price'] ? ' £' . round((float) $r['price']) : '')), $recent),
    ];
}

function split_list(string $value): array
{
    $parts = preg_split('/[\n,;]+/', $value) ?: [];
    $out = [];
    foreach ($parts as $part) {
        $part = trim($part);
        if ($part !== '') {
            $out[] = $part;
        }
    }
    return array_values(array_unique($out));
}

function brands_sync_from_brief(string $brandsText): void
{
    foreach (split_list($brandsText) as $name) {
        brand_upsert($name, 'brief');
    }
}

function brand_upsert(string $name, string $source = 'brief', ?string $shopUrl = null): int
{
    $name = trim($name);
    $stmt = db()->prepare('SELECT id, shop_url FROM brands WHERE lower(name) = lower(?)');
    $stmt->execute([$name]);
    $row = $stmt->fetch();

    if ($row) {
        if ($shopUrl && empty($row['shop_url'])) {
            $update = db()->prepare('UPDATE brands SET shop_url = ? WHERE id = ?');
            $update->execute([$shopUrl, $row['id']]);
        }
        return (int) $row['id'];
    }

    $insert = db()->prepare('INSERT INTO brands(name, shop_url, source, created_at) VALUES(?, ?, ?, ?)');
    $insert->execute([$name, $shopUrl, $source, now_iso()]);
    $id = (int) db()->lastInsertId();
    $resolved = $shopUrl ?: shop_resolve_url($name);
    if ($resolved) {
        db()->prepare('UPDATE brands SET shop_url = ? WHERE id = ?')->execute([$resolved, $id]);
        shop_upsert($name, $resolved, $id);
    }
    return $id;
}

function brand_find(string $name): ?array
{
    $key = tag_normalise('brand:' . $name);
    foreach (brands_all() as $brand) {
        if (tag_normalise('brand:' . $brand['name']) === $key) {
            return $brand;
        }
    }
    return null;
}

function brand_never_show(string $name): void
{
    $name = trim($name);
    if ($name === '') {
        return;
    }
    db()->prepare('INSERT INTO brands(name, source, created_at, never_show) SELECT ?, ?, ?, 1 WHERE NOT EXISTS (SELECT 1 FROM brands WHERE lower(name) = lower(?))')
        ->execute([$name, 'manual', now_iso(), $name]);
    db()->prepare('UPDATE brands SET never_show = 1 WHERE lower(name) = lower(?)')->execute([$name]);
    db()->prepare("UPDATE suggestions SET status = 'hidden' WHERE status = 'pending' AND lower(brand) = lower(?)")->execute([$name]);
}

function brand_allow(string $name): void
{
    db()->prepare('UPDATE brands SET never_show = 0 WHERE lower(name) = lower(?)')->execute([trim($name)]);
}

function brands_all(): array
{
    return db()->query('SELECT * FROM brands ORDER BY name COLLATE NOCASE')->fetchAll();
}

function brand_is_blocked(string $name): bool
{
    $stmt = db()->prepare('SELECT never_show FROM brands WHERE lower(name) = lower(?)');
    $stmt->execute([$name]);
    return (int) $stmt->fetchColumn() === 1;
}

function profile_budget_max(): ?float
{
    $budget = profile_get()['budget'];
    // A range such as "0-300" means up to 300.
    if (preg_match_all('/\d+(?:\.\d+)?/', str_replace(',', '', $budget), $match)) {
        $max = max(array_map('floatval', $match[0]));
        return $max > 0 ? $max : null;
    }
    return null;
}
