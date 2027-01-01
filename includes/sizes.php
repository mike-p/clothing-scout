<?php

declare(strict_types=1);

/** Work out which part of the body a word in the profile is about. */
function size_group_words(): array
{
    return [
        'shoe' => 'shoes?|trainers?|sneakers?|boots?|footwear|feet|foot',
        'collar' => 'collars?|neck',
        'chest' => 'chest|blazers?|suit jackets?|tailoring',
        'bottom' => 'waist|trousers?|jeans?|bottoms?|chinos?|pants?|shorts|denim',
        'top' => 'tops?|t-?shirts?|shirts?|knitwear|knits?|jumpers?|sweatshirts?|jackets?|coats?|overshirts?|outerwear',
    ];
}

function size_letter(string $text): string
{
    $text = strtolower(trim($text));
    $words = ['extra small' => 'xs', 'x-small' => 'xs', 'small' => 's', 'medium' => 'm', 'large' => 'l', 'extra large' => 'xl', 'x-large' => 'xl', '2xl' => 'xxl', '3xl' => 'xxxl'];
    $text = $words[$text] ?? $text;
    return preg_match('/^(x{0,3}s|m|x{0,3}l)$/', $text) ? $text : '';
}

/**
 * Read a free-text size line such as "Tops M or L, waist 32-34, shoes UK 10".
 * Anything unclear is left out, because an unknown size must never hide an item.
 */
function sizes_parse_profile(string $text): array
{
    $sizes = ['top' => [], 'bottom_letter' => [], 'bottom' => [], 'shoe' => [], 'collar' => [], 'chest' => []];
    $group = '';
    foreach (preg_split('/[,;\n]+|\.(?=\s|$)|\band\b|&/i', $text) ?: [] as $part) {
        $keywords = [];
        foreach (size_group_words() as $name => $pattern) {
            if (preg_match_all('/\b(?:' . $pattern . ')\b/i', $part, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as [$word, $at]) {
                    $keywords[] = [$name, $at, $at + strlen($word)];
                }
            }
        }
        // Use the closest keyword in this phrase, or carry on from the phrase before.
        $nearest = function (int $from, int $to) use ($keywords, &$group): string {
            $best = $group;
            $gap = PHP_INT_MAX;
            foreach ($keywords as [$name, $start, $end]) {
                $distance = $start >= $to ? $start - $to : $from - $end;
                if ($distance >= 0 && $distance < $gap) {
                    [$best, $gap] = [$name, $distance];
                }
            }
            return $best;
        };

        preg_match_all('/(?<![\w\'’-])(extra small|extra large|x-small|x-large|small|medium|large|[23]xl|x{0,3}s|m|x{0,3}l)(?![\w\'’])/i', $part, $m, PREG_OFFSET_CAPTURE);
        $letterWords = $m[1];
        foreach ($m[1] as [$word, $at]) {
            $where = $nearest($at, $at + strlen($word));
            if ($where === 'bottom') {
                $sizes['bottom_letter'][] = size_letter($word);
            } elseif (in_array($where, ['', 'top', 'chest'], true)) {
                $sizes['top'][] = size_letter($word);
            }
        }

        // Leave out leg lengths, then read numbers and ranges.
        $numeric = preg_replace_callback('/\b(?:leg|length|inseam|inside leg|l)\s*\d+(?:\.\d+)?\b|\b\d+(?:\.\d+)?(?:in|")?\s*(?:l|leg|length|inseam|inside leg)\b/i', fn($x) => str_repeat(' ', strlen($x[0])), $part) ?? $part;
        preg_match_all('/(?<![\d.])(\d{1,2}(?:\.\d)?)(?:\s*(?:-|–|to)\s*(\d{1,2}(?:\.\d)?))?/u', $numeric, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($m as $match) {
            $where = $nearest($match[0][1], $match[0][1] + strlen($match[0][0]));
            // A bare "33 or 34" is almost always a waist size.
            if (!$keywords && in_array($where, ['', 'top'], true) && (float) $match[1][0] >= 26 && (float) $match[1][0] <= 44) {
                $where = 'bottom';
                foreach ($letterWords as [$word]) {
                    $sizes['bottom_letter'][] = size_letter($word);
                }
            }
            if (!in_array($where, ['bottom', 'shoe', 'collar', 'chest'], true)) {
                continue;
            }
            if ($where === 'shoe' && preg_match('/\b(eu|us)\b/i', $part)) {
                continue;
            }
            $low = (float) $match[1][0];
            $high = isset($match[2]) && $match[2][0] !== '' ? (float) $match[2][0] : $low;
            $step = in_array($where, ['shoe', 'collar'], true) ? 0.5 : 1.0;
            for ($n = $low; $n <= min($high, $low + 6); $n += $step) {
                $sizes[$where][] = $n;
            }
        }
        if ($keywords) {
            $group = end($keywords)[0];
        }
    }
    return array_map(fn($list) => array_values(array_unique(array_filter($list))), $sizes);
}

function sizes_mine(): array
{
    static $sizes = null;
    return $sizes ??= sizes_parse_profile((string) profile_get()['sizes']);
}

/** Sizes and stock from Shopify variants, or null when the shop does not say. */
function sizes_from_shopify(array $item): ?array
{
    $position = 0;
    foreach (array_values(is_array($item['options'] ?? null) ? $item['options'] : []) as $i => $option) {
        $name = is_array($option) ? (string) ($option['name'] ?? '') : (string) $option;
        if (preg_match('/\b(size|waist)\b/i', $name)) {
            $position = is_array($option) ? (int) ($option['position'] ?? $i + 1) : $i + 1;
            break;
        }
    }
    if ($position < 1) {
        return null;
    }
    $sizes = [];
    foreach (is_array($item['variants'] ?? null) ? $item['variants'] : [] as $variant) {
        $label = trim((string) ($variant['option' . $position] ?? ''));
        if ($label !== '' && array_key_exists('available', $variant)) {
            $sizes[$label] = ($sizes[$label] ?? false) || !empty($variant['available']);
        }
    }
    return $sizes ?: null;
}

/** Sizes and stock from a product page's structured data. */
function sizes_from_json_ld(array $node): ?array
{
    $sizes = [];
    foreach (is_array($node['hasVariant'] ?? null) ? $node['hasVariant'] : [] as $variant) {
        if (!is_array($variant)) {
            continue;
        }
        $offer = $variant['offers'] ?? [];
        $offer = isset($offer[0]) && is_array($offer[0]) ? $offer[0] : $offer;
        $label = catalog_scalar($variant['size'] ?? '');
        $stock = is_array($offer) ? catalog_scalar($offer['availability'] ?? '') : '';
        if ($label !== '' && $stock !== '') {
            $sizes[$label] = ($sizes[$label] ?? false) || (bool) preg_match('/instock|limitedavailability/i', $stock);
        }
    }
    return $sizes ?: null;
}

function size_product_kind(array $product): string
{
    $text = strtolower(($product['title'] ?? '') . ' ' . ($product['product_type'] ?? ''));
    return match (true) {
        (bool) preg_match('/\b(shoes?|trainers?|sneakers?|boots?|loafers?|sandals?|derby|brogues?|footwear)\b/', $text) => 'shoe',
        (bool) preg_match('/\b(jacket|coat|overshirt|shirt|t-shirt|tee|jumper|cardigan|sweatshirt|hoodie|crewneck|knitwear|gilet|vest|polo|parka|blazer|sweater|anorak|overcoat|outerwear|pullover|shacket|bomber|henley|windbreaker|trench)s?\b/', $text) => 'top',
        (bool) preg_match('/\b(trousers?|jeans?|chinos?|pants?|shorts|joggers?|cords|bottoms)\b/', $text) => 'bottom',
        (bool) preg_match('/\b(knit|fleece|top)s?\b/', $text) => 'top',
        default => '',
    };
}

/** true = in stock in my size, false = not, null = cannot tell. */
function size_fit(array $product, ?array $mine = null): ?bool
{
    $sizes = $product['sizes_json'] ?? null;
    $sizes = is_string($sizes) ? json_decode($sizes, true) : ($product['sizes'] ?? null);
    if (!is_array($sizes) || !$sizes) {
        return null;
    }
    $mine ??= sizes_mine();
    $kind = size_product_kind($product);
    $comparable = false;
    foreach ($sizes as $label => $inStock) {
        $label = strtolower(trim((string) $label));
        if (preg_match('/^(one size|os|o\/s)$/', $label)) {
            return (bool) $inStock;
        }
        $letters = array_values(array_filter(array_map('size_letter', preg_split('#\s*/\s*#', $label) ?: [])));
        if ($letters) {
            $wanted = $kind === 'bottom' ? $mine['bottom_letter'] : ($kind === 'top' ? $mine['top'] : []);
            $match = (bool) array_intersect($letters, $wanted);
        } elseif (preg_match('/^(uk\s*)?(?:w\s*)?(\d{1,2}(?:\.5)?)(?:\s*(?:"|in|w|r|s|l|waist|regular|short|long))?(?:\s*[\/x -]\s*l?\s*\d{2}(?:\s*(?:"|l|in))?)?$/', $label, $m)) {
            $number = (float) $m[2];
            $wanted = match (true) {
                $kind === 'bottom' && $number >= 24 && $number <= 44 => $mine['bottom'],
                $kind === 'shoe' && $number >= 3 && $number <= 15 => $mine['shoe'],
                $kind === 'top' && $number >= 13 && $number <= 19 => $mine['collar'],
                $kind === 'top' && $number >= 34 && $number <= 44 => $mine['chest'],
                default => [],
            };
            $match = in_array($number, $wanted, true);
        } else {
            continue;
        }
        if (!$wanted) {
            continue;
        }
        $comparable = true;
        if ($match && $inStock) {
            return true;
        }
    }
    return $comparable ? false : null;
}

/** Ask Shopify product pages which sizes are left. Other shops are skipped. */
function sizes_refresh(array $products, int $limit = 20): void
{
    $targets = [];
    foreach ($products as $product) {
        $url = (string) ($product['url'] ?? '');
        $handle = catalog_handle_from_url($url);
        if ($handle !== '' && count($targets) < $limit) {
            $targets[origin_of($url) . '/products/' . $handle . '.js'] = $url;
        }
    }
    http_read_many(array_keys($targets), function (array $page, string $request) use ($targets): void {
        $json = $page['ok'] ? json_decode($page['body'], true) : null;
        $sizes = is_array($json) ? sizes_from_shopify($json) : null;
        if ($sizes) {
            db()->prepare('UPDATE products SET sizes_json = ?, stock_checked_at = ? WHERE url = ?')->execute([json_encode($sizes, JSON_UNESCAPED_UNICODE), now_iso(), $targets[$request]]);
        }
    }, 6);
}

/** Drop picks that turn out to be sold out in my size or too dear, and top up from the pool. */
function sizes_check_picks(array $picked, array $pool, int $limit): array
{
    $kept = [];
    $tried = [];
    for ($round = 0; $round < 3; $round++) {
        sizes_refresh(array_filter($picked, fn($row) => size_fit(product_by_url((string) $row['url']) ?? $row) === null));
        foreach ($picked as $row) {
            $tried[$row['url']] = true;
            $current = product_by_url((string) $row['url']) ?? $row;
            if (size_fit($current) !== false && price_fits($current)) {
                $kept[] = $row;
            }
        }
        $brands = array_flip(array_map(fn($row) => suggestions_brand_key($row['brand'] ?? ''), $kept));
        $pool = array_values(array_filter($pool, fn($row) => !isset($tried[$row['url']]) && !isset($brands[suggestions_brand_key($row['brand'] ?? '')])));
        if (count($kept) >= $limit || !$pool || $round === 2) {
            break;
        }
        $picked = array_slice(suggestions_pick_with_exploration($pool, $limit), 0, $limit - count($kept));
    }
    return $kept;
}
