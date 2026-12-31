<?php

declare(strict_types=1);

/** Brands and shops waiting to be explored. */
function discover_queue(): array
{
    $raw = setting_get('explore_queue');
    $queue = $raw === null ? (style_get()['nearby_brands'] ?? []) : (json_decode($raw, true) ?: []);
    $known = [];
    foreach (brands_all() as $brand) {
        $known[tag_normalise('brand:' . $brand['name'])] = true;
    }
    return array_values(array_filter($queue, fn($b) => !empty($b['url']) && !isset($known[tag_normalise('brand:' . $b['brand'])])));
}

function discover_refill(): array
{
    $tried = json_decode((string) setting_get('explore_tried', '[]'), true) ?: [];
    $tried = array_values(array_unique(array_merge(array_column(style_get()['nearby_brands'] ?? [], 'brand'), $tried)));
    $triedKeys = array_flip(array_map(fn($n) => tag_normalise('brand:' . $n), $tried));
    $context = style_context();
    $json = claude_json(
        'You widen a UK shopper\'s clothing search. Suggest 10 new places to look that are not already watched or tried. '
        . 'Mix independent brands with multi-brand stockists and boutiques that sell to the UK in GBP. Include at least three multi-brand stockists. '
        . 'Make about half close to their taste and half more adventurous: different countries, less obvious labels, bolder fabrics or cuts that could still work for them. '
        . 'Prefer shops with their own online store. Return {"places":[{"brand":"name","url":"https://official-shop","why":"short reason"}]}.',
        json_for_prompt([
            'brief' => $context['brief'],
            'style' => $context['style']['summary'] ?? '',
            'notes' => array_slice($context['notes'], 0, 8),
            'purchase_history' => $context['purchase_history']['summary'] ?? '',
            'watched' => array_column(brands_all(), 'name'),
            'tried' => array_slice($tried, -80),
        ])
    );
    $places = [];
    foreach (array_slice(is_array($json['places'] ?? null) ? $json['places'] : [], 0, 10) as $place) {
        $name = is_array($place) ? mb_substr(trim((string) ($place['brand'] ?? '')), 0, 80) : '';
        if ($name === '' || brand_find($name) || isset($triedKeys[tag_normalise('brand:' . $name)])) {
            continue;
        }
        $tried[] = $name;
        $url = shop_known_urls()[mb_strtolower($name)] ?? safe_link($place['url'] ?? '');
        if ($url !== '' && is_public_url($url)) {
            $places[$url] = ['brand' => $name, 'url' => $url, 'why' => mb_substr(trim((string) ($place['why'] ?? '')), 0, 160)];
        }
    }
    setting_set('explore_tried', json_encode(array_slice($tried, -150)));

    $verified = [];
    foreach (http_get_many(array_keys($places), 6) as $url => $page) {
        if ($page['ok'] && shop_page_matches_brand($page, $places[$url]['brand'])) {
            $verified[] = $places[$url];
        }
    }
    $queue = array_merge(discover_queue(), $verified);
    setting_set('explore_queue', json_for_prompt($queue));
    return $queue;
}

/** Pull listings from a few brands or shops the scout has not explored yet. */
function discover_nearby_brands(int $count = 4): int
{
    style_ensure();
    $queue = discover_queue();
    if (count($queue) < $count && claude_available()) {
        $queue = discover_refill();
    }
    $picked = [];
    foreach (array_splice($queue, 0, $count) as $place) {
        $picked[rtrim($place['url'], '/')] = $place['brand'];
    }
    setting_set('explore_queue', json_for_prompt($queue));

    $feeds = [];
    foreach ($picked as $url => $name) {
        $feeds[$url . '/products.json?limit=150'] = $url;
    }
    $saved = 0;
    $store = function (array $rows) use (&$saved) {
        $kept = 0;
        $perBrand = [];
        $multi = (bool) array_filter($rows, fn($r) => !empty($r['retailer']));
        foreach ($rows as $row) {
            if ($kept >= 24) {
                break;
            }
            $brand = suggestions_brand_key((string) $row['brand']);
            if ($multi && ($perBrand[$brand] ?? 0) >= 4) {
                continue;
            }
            if ($row['price'] === null || $row['available'] === false || !price_fits($row)
                || !catalog_fits_department($row) || brand_is_blocked((string) $row['brand'])) {
                continue;
            }
            $perBrand[$brand] = ($perBrand[$brand] ?? 0) + 1;
            catalog_upsert_product(null, ['source' => 'nearby'] + $row);
            $kept++;
        }
        $saved += $kept;
    };
    $html = [];
    foreach (http_get_many(array_keys($feeds), 8) as $feed => $page) {
        $url = $feeds[$feed];
        $json = $page['ok'] ? json_decode($page['body'], true) : null;
        if (!is_array($json['products'] ?? null) || !$json['products']) {
            $html[$url . '/'] = $picked[$url];
            continue;
        }
        if (catalog_shopify_currency($url) !== scout_config()['currency']) {
            continue;
        }
        $rows = [];
        foreach ($json['products'] as $item) {
            $row = is_array($item) ? catalog_from_shopify_product(['url' => $url, 'name' => $picked[$url]], $item) : null;
            if ($row) {
                $rows[] = $row;
            }
        }
        $store(catalog_mark_retailer($rows));
    }
    foreach (http_get_many(array_keys($html), 8) as $url => $page) {
        if (!$page['ok']) {
            continue;
        }
        $shop = ['url' => $url, 'name' => $html[$url]];
        $rows = array_filter(catalog_products_from_listing($shop, $page['url'], $page['body']), fn($r) => $r['price'] !== null);
        if (count($rows) < 6) {
            $more = catalog_browse_link($page['body']);
            $moreUrl = $more !== '' ? absolute_url($page['url'], $more) : '';
            if ($moreUrl !== '' && origin_of($moreUrl) === origin_of($page['url'])) {
                $listing = http_get($moreUrl, 8);
                if ($listing['ok']) {
                    $rows = array_merge($rows, catalog_products_from_listing($shop, $listing['url'], $listing['body']));
                }
            }
        }
        $store($rows);
    }
    return $saved;
}

/** Read products from shop listing pages that turned up in a web search. */
function discover_from_search_pages(array $sources, int $pages = 3): int
{
    $urls = [];
    $hosts = [];
    foreach ($sources as $source) {
        $url = safe_link($source['url']);
        $host = preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST))) ?? '';
        if ($url === '' || isset($hosts[$host]) || listing_product_key($url) !== '') {
            continue;
        }
        if (preg_match('/reddit|youtube|wikipedia|pinterest|instagram|facebook|tiktok|gq|esquire|mrporter|endclothing|asos|amazon|ebay|etsy|vinted|lyst|google|zalando|farfetch|ssense|nordstrom|macys|johnlewis|next\.co/', $host)) {
            continue;
        }
        if (!preg_match('#/(collections?|categor(y|ies)|shop|products|c|men|mens|sale|brands?)/#i', (string) parse_url($url, PHP_URL_PATH))) {
            continue;
        }
        $hosts[$host] = true;
        $urls[] = $url;
        if (count($urls) >= $pages) {
            break;
        }
    }
    $saved = 0;
    foreach (http_get_many($urls, 8) as $url => $page) {
        if (!$page['ok']) {
            continue;
        }
        $name = catalog_meta($page['body'], 'og:site_name');
        if ($name === '') {
            continue;
        }
        $kept = 0;
        foreach (catalog_products_from_listing(['url' => $page['url'], 'name' => $name], $page['url'], $page['body']) as $row) {
            if ($kept >= 12) {
                break;
            }
            if ($row['price'] === null || $row['image_url'] === '' || !catalog_fits_department($row) || brand_is_blocked((string) $row['brand'])) {
                continue;
            }
            catalog_upsert_product(null, ['source' => 'nearby'] + $row);
            $kept++;
        }
        $saved += $kept;
    }
    return $saved;
}

function discover_item_shape(): string
{
    return '{"url":"exact product page URL from your search results","title":"product name","brand":"brand","retailer":"shop selling it",'
        . '"type":"garment type","colour":"main colour","price":number or null,"was":number or null,"currency":"GBP","reason":"why"}';
}

function discover_search_rules(): string
{
    return 'Search the web for real, currently listed clothing products sold to UK shoppers. '
        . 'Only return individual product pages whose exact URL appeared in your search results. '
        . 'Never return category pages, search pages, articles or invented URLs. '
        . 'Only give a price if you saw it in the results; otherwise use null.';
}

/**
 * Keep only web items whose URL came from the search tool, then fill in
 * images and prices from the product pages themselves.
 */
function discover_accept(array $items, array $sources, int $limit = 8): array
{
    $accepted = [];
    foreach ($items as $item) {
        if (!is_array($item) || count($accepted) >= $limit) {
            continue;
        }
        $key = url_key(safe_link($item['url'] ?? ''));
        if ($key === '' || !isset($sources[$key]) || isset($accepted[$key])) {
            continue;
        }
        $url = $sources[$key]['url'];
        if (preg_match('#^(https?://[^/]+)(?:/[a-z]{2}(?:-[a-z]{2})?)?/collections/[^/]+/products/([^/?\#]+)#i', $url, $m)) {
            $url = $m[1] . '/products/' . $m[2];
        }
        if (preg_match('#/(?:en[-_])?(?:us|ca|au|de|fr|cr|eu|jp)(?:/|$)#i', (string) parse_url($url, PHP_URL_PATH))) {
            continue;
        }
        $brand = mb_substr(trim((string) ($item['brand'] ?? '')), 0, 80);
        if ($brand !== '' && brand_is_blocked($brand)) {
            continue;
        }
        $price = is_numeric($item['price'] ?? null) && (float) $item['price'] > 0 ? (float) $item['price'] : null;
        $was = is_numeric($item['was'] ?? null) && (float) $item['was'] > 0 ? (float) $item['was'] : null;
        if ($price === null || $was === null || $was <= $price) {
            $was = null;
        }
        $currency = strtoupper((string) ($item['currency'] ?? ''));
        $title = mb_substr(trim((string) ($item['title'] ?? '')), 0, 200) ?: $sources[$key]['title'];
        if ($title === '') {
            continue;
        }
        $accepted[$key] = [
            'url' => $url,
            'title' => $title,
            'brand' => $brand,
            'retailer' => mb_substr(trim((string) ($item['retailer'] ?? '')), 0, 80) ?: preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST)),
            'product_type' => mb_substr(trim((string) ($item['type'] ?? '')), 0, 60),
            'colour' => mb_substr(trim((string) ($item['colour'] ?? '')), 0, 40) ?: catalog_guess_colour($title),
            'price' => $price,
            'compare_at_price' => $was,
            'currency' => preg_match('/^[A-Z]{3}$/', $currency) ? $currency : scout_config()['currency'],
            'on_sale' => $was !== null,
            'image_url' => '',
            'available' => null,
            'reason' => mb_substr(trim((string) ($item['reason'] ?? '')), 0, 300),
            'explore' => !empty($item['explore']) ? 1 : 0,
            'source' => 'web',
        ];
    }

    $pages = http_get_many(array_column($accepted, 'url'), 8);

    // When a product page is unavailable, look for the same item on the shop's homepage.
    $homes = [];
    foreach ($accepted as $item) {
        $page = $pages[$item['url']] ?? null;
        if ((!$page || !$page['ok']) && listing_product_key($item['url']) !== '') {
            $homes[origin_of($item['url']) . '/'] = true;
        }
    }
    $listKey = fn(string $url) => preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST))) . '|' . listing_product_key($url);
    $listed = [];
    foreach (http_get_many(array_slice(array_keys($homes), 0, 4), 6) as $home => $page) {
        if ($page['ok']) {
            foreach (catalog_products_from_listing(['url' => $home, 'name' => ''], $page['url'], $page['body']) as $row) {
                $listed[$listKey($row['url'])] = $row;
            }
        }
    }

    // Shopify search pages often stay readable when product pages are rate limited.
    $searches = [];
    foreach ($accepted as $item) {
        $page = $pages[$item['url']] ?? null;
        if ((!$page || !$page['ok']) && str_contains($item['url'], '/products/') && !isset($listed[$listKey($item['url'])])) {
            $searches[] = origin_of($item['url']) . '/search?type=product&q=' . rawurlencode($item['title']);
        }
    }
    foreach (http_get_many(array_slice($searches, 0, 4), 6) as $search => $page) {
        if ($page['ok']) {
            foreach (catalog_products_from_listing(['url' => $search, 'name' => ''], $page['url'], $page['body']) as $row) {
                $listed[$listKey($row['url'])] = $row;
            }
        }
    }

    $out = [];
    foreach ($accepted as $key => $item) {
        $page = $pages[$item['url']] ?? null;
        if (isset($listed[$listKey($item['url'])])) {
            $row = $listed[$listKey($item['url'])];
            $item['image_url'] = $row['image_url'];
            if ($row['price'] !== null) {
                $item['price'] = $row['price'];
                $item['compare_at_price'] = $row['compare_at_price'];
                $item['on_sale'] = $row['on_sale'];
                $item['currency'] = $row['currency'];
            }
        }
        if ($page && in_array($page['status'], [404, 410], true)) {
            continue;
        }
        if ($page && $page['ok']) {
            $parsed = catalog_parse_product_html($page['url'], $page['body']);
            // A redirect to a category page usually means the product is gone.
            if (url_key($page['url']) !== url_key($item['url']) && empty($parsed['structured'])) {
                continue;
            }
            $item['image_url'] = $parsed['image_url'];
            $item['description'] = $parsed['description'] ?? '';
            $item['category'] = $parsed['category'] ?? '';
            $item['sizes'] = $parsed['sizes'] ?? null;
            if (!empty($parsed['product_type'])) {
                $item['product_type'] = $parsed['product_type'];
            }
            if (!empty($parsed['structured']) && $parsed['price'] !== null) {
                if ($item['compare_at_price'] !== null && ($parsed['currency'] !== $item['currency'] || $item['compare_at_price'] <= $parsed['price'])) {
                    $item['compare_at_price'] = null;
                    $item['on_sale'] = false;
                }
                $item['price'] = $parsed['price'];
                $item['currency'] = $parsed['currency'];
                $item['available'] = $parsed['available'];
            }
            if ($item['brand'] === '') {
                $item['brand'] = $parsed['brand'];
            }
        }
        if ($item['available'] === false) {
            continue;
        }
        $item = catalog_confirm_hat($item);
        if (!catalog_fits_department($item) || !price_fits($item)) {
            continue;
        }
        $item['id'] = catalog_upsert_product(null, $item);
        $out[] = $item;
    }
    return $out;
}
