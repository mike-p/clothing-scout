<?php

declare(strict_types=1);

/** Days to wait before trying a shop again after its first, second and third failure. */
const DISCOVER_RETRY_DAYS = [1, 3, 7];

/** What happened with each new shop, newest first. Shops with a retry_at will be tried again. */
function discover_log(): array
{
    $log = json_decode((string) setting_get('explore_log', '[]'), true);
    return is_array($log) ? $log : [];
}

function discover_log_save(array $log): void
{
    uasort($log, fn($a, $b) => strcmp((string) $b['at'], (string) $a['at']));
    // Shops still waiting for another try are kept however old the record is.
    $keep = array_slice($log, 0, 150, true) + array_filter($log, fn($entry) => $entry['retry_at'] !== null);
    setting_set('explore_log', json_for_prompt($keep));
}

/** Count a try before reading the shop, so a search that stops half way does not lose it. */
function discover_start(array $place, bool $checked = true): void
{
    $log = discover_log();
    $key = tag_normalise('brand:' . $place['brand']);
    $tries = (int) ($log[$key]['tries'] ?? 0) + 1;
    $days = DISCOVER_RETRY_DAYS[$tries - 1] ?? null;
    $log[$key] = [
        'brand' => $place['brand'],
        'url' => $place['url'],
        'why' => $place['why'] ?? '',
        'checked' => $checked,
        'tries' => $tries,
        'at' => now_iso(),
        'result' => 'The search stopped before this shop was read',
        'retry_at' => $days === null ? null : gmdate('c', time() + $days * 86400),
    ];
    discover_log_save($log);
}

function discover_finish(string $brand, string $result, bool $retry): void
{
    $log = discover_log();
    $key = tag_normalise('brand:' . $brand);
    if (!isset($log[$key])) {
        return;
    }
    $log[$key]['result'] = $result;
    if (!$retry) {
        $log[$key]['retry_at'] = null;
    }
    discover_log_save($log);
}

/** Shops whose wait is over, longest waiting first. */
function discover_due(): array
{
    $due = array_filter(discover_log(), fn($entry) => $entry['retry_at'] !== null && $entry['retry_at'] <= now_iso() && !brand_find((string) $entry['brand']));
    uasort($due, fn($a, $b) => strcmp((string) $a['retry_at'], (string) $b['retry_at']));
    return array_values($due);
}

function discover_status_text(int $status): string
{
    return match (true) {
        $status === 0 => 'did not answer',
        $status === 429 => 'said there were too many visits',
        in_array($status, [401, 403], true) => 'refused the visit',
        in_array($status, [404, 410], true) => 'has no page at that address',
        default => 'answered with error ' . $status,
    };
}

/** Keep places whose address belongs to the named shop. The rest are recorded, and retried if the problem may pass. */
function discover_verify(array $places): array
{
    $pages = http_get_many(array_column($places, 'url'), 6);
    $verified = [];
    foreach ($places as $place) {
        $page = $pages[$place['url']] ?? ['ok' => false, 'status' => 0, 'url' => $place['url'], 'body' => ''];
        // This also accepts a real shop that refuses automated visits, when its address matches its name.
        if (shop_page_matches_brand($page, $place['brand'])) {
            $verified[] = $place;
            continue;
        }
        discover_start($place, false);
        if ($page['ok']) {
            discover_finish($place['brand'], 'The page at that address does not mention this shop', false);
        } else {
            discover_finish($place['brand'], 'The shop ' . discover_status_text((int) $page['status']), !in_array($page['status'], [404, 410], true));
        }
    }
    return $verified;
}

/**
 * Once only: shops tried before results were recorded were dropped for good if anything went wrong.
 * Those with a known address are tried again, and Claude may suggest the others again.
 */
function discover_recover_lost(): void
{
    if (setting_get('explore_log') !== null) {
        return;
    }
    $read = [];
    foreach (db()->query('SELECT DISTINCT brand, retailer FROM products')->fetchAll() as $row) {
        $read[suggestions_brand_key($row['brand'])] = true;
        $read[suggestions_brand_key($row['retailer'])] = true;
    }
    // Some shops are saved under their web address instead of their name.
    foreach (db()->query('SELECT url FROM products UNION SELECT url FROM shops')->fetchAll() as $row) {
        $read[suggestions_brand_key(explode('.', suggestions_shop_host($row))[0])] = true;
    }
    foreach (discover_queue() as $place) {
        $read[suggestions_brand_key($place['brand'])] = true;
    }
    $log = [];
    $tried = [];
    foreach (json_decode((string) setting_get('explore_tried', '[]'), true) ?: [] as $name) {
        if (isset($read[suggestions_brand_key($name)]) || brand_find($name)) {
            $tried[] = $name;
            continue;
        }
        $url = shop_known_urls()[mb_strtolower($name)] ?? '';
        if ($url !== '') {
            $tried[] = $name;
            $log[tag_normalise('brand:' . $name)] = ['brand' => $name, 'url' => $url, 'why' => '', 'checked' => true, 'tries' => 0,
                'at' => now_iso(), 'result' => 'Nothing was saved last time', 'retry_at' => now_iso()];
        }
    }
    setting_set('explore_tried', json_encode($tried));
    discover_log_save($log);
}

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
        if ($url !== '') {
            $places[$url] = ['brand' => $name, 'url' => $url, 'why' => mb_substr(trim((string) ($place['why'] ?? '')), 0, 160)];
        }
    }
    setting_set('explore_tried', json_encode(array_slice($tried, -150)));

    $queue = array_merge(discover_queue(), discover_verify(array_values($places)));
    setting_set('explore_queue', json_for_prompt($queue));
    return $queue;
}

/** Pull listings from a few brands or shops the scout has not explored yet. */
function discover_nearby_brands(int $count = 4): int
{
    style_ensure();
    discover_recover_lost();
    $queue = discover_queue();
    $due = discover_due();
    if (count($queue) + count($due) < $count && claude_available()) {
        $queue = discover_refill();
    }
    // Up to half the places go to shops that failed before, or more when there are few new ones.
    $again = array_slice($due, 0, max(intdiv($count, 2), $count - count($queue)));
    $unchecked = array_filter($again, fn($place) => empty($place['checked']));
    $again = array_merge(array_filter($again, fn($place) => !empty($place['checked'])), $unchecked ? discover_verify(array_values($unchecked)) : []);
    $picked = [];
    foreach (array_merge($again, array_splice($queue, 0, max(0, $count - count($again)))) as $place) {
        $picked[rtrim($place['url'], '/')] = $place['brand'];
        discover_start($place);
    }
    setting_set('explore_queue', json_for_prompt($queue));

    $feeds = [];
    foreach ($picked as $url => $name) {
        $feeds[$url . '/products.json?limit=150'] = $url;
    }
    $saved = 0;
    $found = array_fill_keys(array_keys($picked), 0);
    $keptBy = $found;
    $problem = [];
    $store = function (string $from, array $rows) use (&$saved, &$found, &$keptBy) {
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
        $found[$from] += count($rows);
        $keptBy[$from] += $kept;
    };
    $html = [];
    foreach (http_get_many(array_keys($feeds), 8) as $feed => $page) {
        $url = $feeds[$feed];
        $json = $page['ok'] ? json_decode($page['body'], true) : null;
        if (!is_array($json['products'] ?? null) || !$json['products']) {
            $html[$url . '/'] = $picked[$url];
            continue;
        }
        $currency = catalog_shopify_currency($url);
        if ($currency !== scout_config()['currency']) {
            discover_finish($picked[$url], 'Prices are in ' . $currency, false);
            unset($found[$url]);
            continue;
        }
        $rows = [];
        foreach ($json['products'] as $item) {
            $row = is_array($item) ? catalog_from_shopify_product(['url' => $url, 'name' => $picked[$url]], $item) : null;
            if ($row) {
                $rows[] = $row;
            }
        }
        $store($url, catalog_mark_retailer($rows));
    }
    $homes = http_get_many(array_keys($html), 8);
    foreach ($html as $url => $name) {
        $from = rtrim($url, '/');
        $page = $homes[$url] ?? ['ok' => false, 'status' => 0];
        if (!$page['ok']) {
            $problem[$from] = (int) $page['status'];
            continue;
        }
        $shop = ['url' => $url, 'name' => $name];
        $rows = array_filter(catalog_products_from_listing($shop, $page['url'], $page['body']), fn($r) => $r['price'] !== null);
        if (count($rows) < 6) {
            $more = catalog_browse_link($page['body']);
            $moreUrl = $more !== '' ? absolute_url($page['url'], $more) : '';
            if ($moreUrl !== '' && origin_of($moreUrl) === origin_of($page['url'])) {
                $listing = http_get($moreUrl, 8);
                if ($listing['ok']) {
                    $rows = array_merge($rows, catalog_products_from_listing($shop, $listing['url'], $listing['body']));
                } else {
                    $problem[$from] = (int) $listing['status'];
                }
            }
        }
        $store($from, $rows);
    }
    foreach ($found as $url => $count) {
        if ($keptBy[$url] > 0) {
            discover_finish($picked[$url], $keptBy[$url] . ' items saved', false);
        } elseif ($count > 0) {
            discover_finish($picked[$url], 'Nothing there suited your brief, sizes or prices', true);
        } elseif (isset($problem[$url])) {
            discover_finish($picked[$url], 'The shop ' . discover_status_text($problem[$url]), true);
        } else {
            discover_finish($picked[$url], 'The shop opened but no products could be read', true);
        }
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
