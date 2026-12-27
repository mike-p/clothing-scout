<?php

declare(strict_types=1);

/** Pull a few listings from brands Claude suggested exploring. */
function discover_nearby_brands(int $count = 2): int
{
    $known = array_map(fn($b) => mb_strtolower($b['name']), brands_all());
    $nearby = array_values(array_filter(style_ensure()['nearby_brands'] ?? [], fn($b) => !empty($b['url']) && !in_array(mb_strtolower($b['brand']), $known, true)));
    if (!$nearby) {
        return 0;
    }
    $cursor = (int) setting_get('nearby_cursor', '0');
    $picked = [];
    for ($i = 0; $i < min($count, count($nearby)); $i++) {
        $brand = $nearby[($cursor + $i) % count($nearby)];
        $picked[rtrim($brand['url'], '/') . '/'] = $brand['brand'];
    }
    setting_set('nearby_cursor', (string) (($cursor + $count) % count($nearby)));

    $saved = 0;
    foreach (http_get_many(array_keys($picked), 8) as $url => $page) {
        if (!$page['ok']) {
            continue;
        }
        $rows = catalog_products_from_listing(['url' => $url, 'name' => $picked[$url]], $page['url'], $page['body']);
        foreach (array_slice($rows, 0, 15) as $row) {
            if ($row['price'] === null || !catalog_fits_department($row)) {
                continue;
            }
            catalog_upsert_product(null, $row + ['source' => 'nearby']);
            $saved++;
        }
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
        $item['id'] = catalog_upsert_product(null, $item);
        $out[] = $item;
    }
    return $out;
}
