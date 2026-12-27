<?php

declare(strict_types=1);

const PREF_HALF_LIFE_DAYS = 45.0;
const PREF_TAG_KINDS = ['brand', 'type', 'colour', 'fit', 'formality', 'price', 'fabric', 'occasion', 'pattern', 'detail'];

function preferences_seed_from_profile(array $profile, ?array $previous = null): void
{
    $raw = setting_get('seeded_tags');
    $seeded = json_decode((string) ($raw ?? '[]'), true) ?: [];
    if ($raw === null && $previous !== null) {
        foreach (['brands' => 'brand', 'clothing_types' => 'type', 'colours_like' => 'colour', 'colours_avoid' => 'colour'] as $field => $kind) {
            foreach (split_list($previous[$field] ?? '') as $value) {
                $seeded[] = tag_normalise($kind . ':' . $value);
            }
        }
    }
    $seed = [];
    foreach (split_list($profile['brands']) as $brand) {
        $seed[tag_normalise('brand:' . $brand)] = 1.2;
    }
    foreach (split_list($profile['clothing_types']) as $type) {
        $seed[tag_normalise('type:' . $type)] = 1.0;
    }
    foreach (split_list($profile['colours_like']) as $colour) {
        $seed[tag_normalise('colour:' . $colour)] = 1.0;
    }
    foreach (split_list($profile['colours_avoid']) as $colour) {
        $seed[tag_normalise('colour:' . $colour)] = -1.0;
    }
    foreach ($seed as $tag => $delta) {
        if ($tag !== '' && !in_array($tag, $seeded, true)) {
            preference_bump($tag, $delta);
            $seeded[] = $tag;
        }
    }
    setting_set('seeded_tags', json_encode($seeded));
}

function tag_normalise(string $tag): string
{
    $tag = mb_strtolower(trim($tag));
    if (!str_contains($tag, ':')) {
        return '';
    }
    [$kind, $value] = array_map('trim', explode(':', $tag, 2));
    $kind = $kind === 'color' ? 'colour' : $kind;
    if (!in_array($kind, PREF_TAG_KINDS, true) || $value === '') {
        return '';
    }
    $value = preg_replace('/\s+/', ' ', $value) ?? $value;
    if ($kind === 'brand') {
        // Treat A.P.C. and APC, or Nudie Jeans and Nudie, as the same brand.
        $value = str_replace(['.', "'", '’'], '', $value);
        $value = preg_replace('/\s+(jeans|co|ltd|inc)$/', '', $value) ?: $value;
    }
    if ($kind === 'fit') {
        // Vague length words would also catch shorts and short sleeves.
        $value = ['short' => 'cropped', 'too short' => 'cropped', 'short length' => 'cropped', 'short cut' => 'cropped'][$value] ?? $value;
    }
    if ($kind === 'type' && mb_strlen($value) > 4 && str_ends_with($value, 's') && !str_ends_with($value, 'ss')) {
        $value = mb_substr($value, 0, -1);
    }
    return $kind . ':' . mb_substr($value, 0, 60);
}

function preference_decayed(float $score, string $updatedAt): float
{
    $ageDays = max(0, (time() - (int) strtotime($updatedAt)) / 86400);
    return $score * pow(0.5, $ageDays / PREF_HALF_LIFE_DAYS);
}

function preference_bump(string $tag, float $delta): void
{
    $tag = tag_normalise($tag);
    if ($tag === '') {
        return;
    }
    $stmt = db()->prepare('SELECT score, updated_at FROM preference_scores WHERE tag = ?');
    $stmt->execute([$tag]);
    $row = $stmt->fetch();
    $current = $row ? preference_decayed((float) $row['score'], (string) $row['updated_at']) : 0.0;
    $score = max(-8.0, min(8.0, $current + $delta));
    db()->prepare('INSERT INTO preference_scores(tag, score, updated_at) VALUES(?, ?, ?) ON CONFLICT(tag) DO UPDATE SET score = excluded.score, updated_at = excluded.updated_at')
        ->execute([$tag, $score, now_iso()]);
    preference_map(true);
}

function preference_map(bool $reset = false): array
{
    static $map = null;
    if ($reset) {
        $map = null;
        return [];
    }
    if ($map === null) {
        $map = [];
        foreach (db()->query('SELECT tag, score, updated_at FROM preference_scores') as $row) {
            $tag = tag_normalise((string) $row['tag']);
            if ($tag !== '') {
                $map[$tag] = ($map[$tag] ?? 0.0) + preference_decayed((float) $row['score'], (string) $row['updated_at']);
            }
        }
    }
    return $map;
}

function preference_effective(string $tag): float
{
    return preference_map()[tag_normalise($tag)] ?? 0.0;
}

function preference_all_effective(): array
{
    $out = [];
    foreach (preference_map() as $tag => $score) {
        $out[] = ['tag' => $tag, 'score' => $score];
    }
    usort($out, fn($a, $b) => $b['score'] <=> $a['score']);
    return $out;
}

function product_tags(array $product): array
{
    $tags = [];
    if (!empty($product['brand'])) {
        $tags[] = tag_normalise('brand:' . $product['brand']);
    }
    if (!empty($product['retailer'])) {
        $retailer = tag_normalise('brand:' . $product['retailer']);
        if ($retailer !== '' && isset(preference_map()[$retailer])) {
            $tags[] = $retailer;
        }
    }
    $typeText = mb_strtolower(($product['title'] ?? '') . ' ' . ($product['product_type'] ?? ''));
    if (!empty($product['product_type'])) {
        // Some shops file items under the wrong category, so trust a garment named in the title.
        $garment = '/\b(t-?shirts?|tees?|overshirts?|shirts?|cardigans?|jumpers?|sweaters?|sweatshirts?|hoodies?|jackets?|coats?|trousers?|jeans?|shorts)\b/';
        $title = mb_strtolower((string) ($product['title'] ?? ''));
        $type = mb_strtolower((string) $product['product_type']);
        if (preg_match($garment, $title, $named) && preg_match($garment, $type, $filed) && rtrim($named[1], 's') !== rtrim($filed[1], 's')) {
            $typeText = $title;
        } else {
            $tags[] = tag_normalise('type:' . $product['product_type']);
        }
    }
    if (!empty($product['colour'])) {
        $colour = catalog_guess_colour((string) $product['colour']) ?: (string) $product['colour'];
        $tags[] = tag_normalise('colour:' . $colour);
    }

    $colourway = catalog_colourway($product);
    $haystack = mb_strtolower(implode(' ', [
        $product['title'] ?? '', $product['product_type'] ?? '', $product['colour'] ?? '', $colourway, $product['description'] ?? '',
    ]));
    // Read colour from the item itself, so a contrast trim in the description is not counted.
    $colourText = mb_strtolower(str_replace(['-', '_'], ' ', implode(' ', [$product['title'] ?? '', $product['colour'] ?? '', $colourway])));
    if (catalog_guess_colour($colourText) === '' && empty($product['colour']) && $colourway === '') {
        $colourText = mb_strtolower((string) ($product['description'] ?? ''));
    }
    foreach (array_keys(preference_map()) as $tag) {
        [$kind, $value] = explode(':', $tag, 2);
        if ($kind === 'brand' || $kind === 'price' || mb_strlen($value) < 3) {
            continue;
        }
        $pattern = '/\b' . preg_quote($value, '/') . '/';
        if ($kind === 'colour') {
            $found = preg_match($pattern, $colourText);
        } elseif ($kind === 'type') {
            $found = preg_match('/(?<![\w-])' . preg_quote($value, '/') . '/', $typeText);
        } elseif ($kind === 'fit') {
            $found = preg_match('/\b' . preg_quote($value, '/') . '\b/', $haystack);
        } else {
            $found = preg_match($pattern, $haystack);
        }
        if ($found) {
            $tags[] = $tag;
        }
    }
    foreach (catalog_colours() as $colour) {
        if (preg_match('/\b' . $colour . '\b/', $colourText)) {
            $tags[] = 'colour:' . ($colour === 'midnight' ? 'navy' : $colour);
        }
    }

    return array_values(array_unique(array_filter($tags)));
}

function product_score(array $product): float
{
    $score = history_score($product) + price_score($product);
    foreach (product_tags($product) as $tag) {
        $score += preference_effective($tag);
    }
    if (!empty($product['on_sale'])) {
        $score += 0.8;
    }
    return $score;
}

/** A complaint that is only about the colour of an item. */
function feedback_is_colour_only(string $reason): bool
{
    return (bool) preg_match('/colou?r|shade/i', $reason)
        && !preg_match('/\b(brand|fit|shape|style|cut|fabric|material|price|expensive|pattern|print|logo)\b/i', $reason);
}

function feedback_tags_from_reason(array $product, string $reason): array
{
    $reasonLower = mb_strtolower($reason);
    $tags = [];
    if (feedback_is_colour_only($reason)) {
        $tags = array_values(array_filter(product_tags($product), fn($tag) => str_starts_with($tag, 'colour:')));
        $colourway = catalog_colourway($product);
        if (!$tags && $colourway !== '' && mb_strlen($colourway) <= 30 && !preg_match('/^(mens?|womens?|sale|copy|new|unisex)$/i', $colourway)) {
            $tags[] = tag_normalise('colour:' . $colourway);
        }
        return array_values(array_filter($tags));
    }
    foreach (product_tags($product) as $tag) {
        [$kind, $value] = explode(':', $tag, 2);
        if (str_contains($reasonLower, $value) || ($kind === 'colour' && preg_match('/colou?r/', $reasonLower)) || ($kind === 'brand' && str_contains($reasonLower, 'brand'))) {
            $tags[] = $tag;
        }
    }
    foreach (['boxy', 'slim', 'oversized', 'cropped', 'check', 'stripe', 'floral', 'logo', 'formal', 'casual', 'linen', 'polyester'] as $word) {
        if (str_contains($reasonLower, $word)) {
            $kind = match ($word) {
                'boxy', 'slim', 'oversized', 'cropped' => 'fit',
                'check', 'stripe', 'floral' => 'pattern',
                'formal', 'casual' => 'formality',
                'linen', 'polyester' => 'fabric',
                default => 'detail',
            };
            $tags[] = $kind . ':' . $word;
        }
    }
    // An unrecognised reason changes nothing and is flagged on the Feedback page.
    return array_values(array_unique($tags));
}

function feedback_interpret(array $product, string $reason): ?array
{
    if (!claude_available()) {
        return null;
    }
    $json = claude_json(
        'You interpret why a shopper rejected a clothing item. Identify only the traits the reason actually complains about. '
        . 'Do not penalise the brand unless the reason is about the brand. '
        . 'Return {"summary":"one short sentence describing the preference learned","tags":[{"tag":"kind:value","weight":1.0}]}. '
        . 'kind must be one of: ' . implode(', ', PREF_TAG_KINDS) . '. value should be a short lowercase word or phrase likely to appear in product names or descriptions. '
        . 'weight is between 0.3 and 2.0. Use 1 to 4 tags. '
        . 'Avoid vague words such as short, long or light; use a specific trait such as fit:cropped instead. '
        . 'If the complaint is only about colour, return only colour tags. For an unusual colour name, include that name and the closest common colour. '
        . 'If you cannot tell which trait was meant, return an empty tags list.',
        json_for_prompt([
            'item' => product_for_prompt($product),
            'reason' => $reason,
            'existing_tags' => array_slice(array_keys(preference_map()), 0, 80),
        ])
    );
    if (!$json || !is_array($json['tags'] ?? null)) {
        return null;
    }
    if (!$json['tags']) {
        return ['tags' => [], 'summary' => ''];
    }
    $colourOnly = feedback_is_colour_only($reason);
    $tags = [];
    foreach (array_slice($json['tags'], 0, 4) as $entry) {
        $tag = tag_normalise((string) (is_array($entry) ? ($entry['tag'] ?? '') : $entry));
        if ($tag === '' || ($colourOnly && !str_starts_with($tag, 'colour:'))) {
            continue;
        }
        $weight = is_array($entry) && is_numeric($entry['weight'] ?? null) ? (float) $entry['weight'] : 1.0;
        $tags[$tag] = max($tags[$tag] ?? 0.0, max(0.3, min(2.0, $weight)));
    }
    if (!$tags) {
        return null;
    }
    return ['tags' => $tags, 'summary' => mb_substr(trim((string) ($json['summary'] ?? '')), 0, 240)];
}

/** Work out which traits a response should change. Returns [weights, interpretation]. */
function feedback_learn(array $product, string $decision, string $reason = '', float $strength = 1.0): array
{
    $interpretation = '';
    if ($decision === 'yes') {
        $weights = array_fill_keys(product_tags($product), 1.5 * $strength);
    } elseif ($decision === 'good') {
        $weights = array_fill_keys(product_tags($product), 0.9 * $strength);
    } elseif ($reason === '') {
        // No reason given: a light nudge against the item's traits.
        $weights = array_fill_keys(product_tags($product), -0.4);
    } else {
        $interpreted = feedback_interpret($product, $reason);
        if ($interpreted) {
            $weights = array_map(fn($w) => -$w, $interpreted['tags']);
            $interpretation = $interpreted['summary'];
        } else {
            $weights = array_fill_keys(feedback_tags_from_reason($product, $reason), -1.2);
        }
    }

    return [$weights, $interpretation];
}

function record_feedback(?int $suggestionId, array $product, string $decision, string $reason = '', float $strength = 1.0): string
{
    [$weights, $interpretation] = feedback_learn($product, $decision, $reason, $strength);
    foreach ($weights as $tag => $delta) {
        preference_bump($tag, $delta);
    }

    db()->prepare('INSERT INTO feedback(suggestion_id, decision, reason, tags_json, created_at, product_url, product_title, interpretation, weights_json) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$suggestionId, $decision, $reason, json_encode(array_keys($weights)), now_iso(), $product['url'] ?? null, $product['title'] ?? null, $interpretation, json_encode((object) $weights)]);

    if ($suggestionId) {
        db()->prepare('UPDATE suggestions SET status = ?, decided_at = ? WHERE id = ?')
            ->execute([$decision, now_iso(), $suggestionId]);
    }
    return $interpretation;
}

function feedback_history(int $limit = 40): array
{
    $stmt = db()->prepare('SELECT f.decision, f.reason, f.interpretation, f.created_at, COALESCE(f.product_title, s.title) AS title, COALESCE(p.brand, s.brand) AS brand, p.price
        FROM feedback f
        LEFT JOIN suggestions s ON s.id = f.suggestion_id
        LEFT JOIN products p ON p.url = COALESCE(f.product_url, s.url)
        ORDER BY f.id DESC LIMIT ?');
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $out[] = array_filter([
            'decision' => ['yes' => 'wants to buy', 'good' => 'good pick, not buying', 'no' => 'not for me'][$row['decision']] ?? $row['decision'],
            'item' => $row['title'],
            'brand' => $row['brand'],
            'price' => $row['price'],
            'reason' => $row['reason'],
            'learned' => $row['interpretation'],
            'days_ago' => (int) floor((time() - (int) strtotime((string) $row['created_at'])) / 86400),
        ], fn($v) => $v !== null && $v !== '');
    }
    return $out;
}

function product_for_prompt(array $product): array
{
    return array_filter([
        'title' => $product['title'] ?? null,
        'brand' => $product['brand'] ?? null,
        'retailer' => $product['retailer'] ?? null,
        'type' => $product['product_type'] ?? null,
        'colour' => !empty($product['colour']) ? $product['colour'] : catalog_colourway($product),
        'price' => $product['price'] ?? null,
        'was' => !empty($product['on_sale']) ? ($product['compare_at_price'] ?? null) : null,
        'on_sale' => !empty($product['on_sale']) ? true : null,
        'currency' => $product['currency'] ?? null,
        'in_my_size' => size_fit($product) ? true : null,
        'description' => !empty($product['description']) ? mb_substr((string) $product['description'], 0, 220) : null,
    ], fn($v) => $v !== null && $v !== '');
}
