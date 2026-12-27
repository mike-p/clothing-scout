<?php

declare(strict_types=1);

function catalog_upsert_product(?int $shopId, array $product): int
{
    $url = (string) $product['url'];
    $now = now_iso();
    $stmt = db()->prepare('SELECT id, price, compare_at_price, on_sale FROM products WHERE url = ?');
    $stmt->execute([$url]);
    $existing = $stmt->fetch();

    $fields = [
        $shopId,
        $product['external_id'] ?? null,
        $url,
        $product['title'] ?? 'Untitled',
        $product['brand'] ?? null,
        $product['product_type'] ?? null,
        $product['colour'] ?? null,
        $product['image_url'] ?? null,
        $product['price'] ?? null,
        $product['compare_at_price'] ?? null,
        $product['currency'] ?? scout_config()['currency'],
        isset($product['available']) ? (int) (bool) $product['available'] : null,
        !empty($product['on_sale']) ? 1 : 0,
        $now,
    ];

    if ($existing) {
        $id = (int) $existing['id'];
        $oldPrice = $existing['price'] !== null ? (float) $existing['price'] : null;
        $newPrice = isset($product['price']) ? (float) $product['price'] : null;
        if ($newPrice === null) {
            $fields[8] = $existing['price'];
            $fields[9] = $existing['compare_at_price'];
            $fields[12] = (int) $existing['on_sale'];
        }
        db()->prepare("UPDATE products SET shop_id = COALESCE(?, shop_id), external_id = COALESCE(?, external_id), title = ?,
            brand = COALESCE(NULLIF(?, ''), brand), product_type = COALESCE(NULLIF(?, ''), product_type), colour = COALESCE(NULLIF(?, ''), colour),
            image_url = COALESCE(NULLIF(?, ''), image_url), price = ?, compare_at_price = ?, currency = ?, available = CASE WHEN check_status = 'gone' THEN ? ELSE COALESCE(?, available) END, on_sale = ?, last_seen_at = ?, check_status = '' WHERE id = ?")
            ->execute([
                $fields[0], $fields[1], $fields[3], $fields[4], $fields[5], $fields[6], $fields[7],
                $fields[8], $fields[9], $fields[10], $fields[11], $fields[11], $fields[12], $fields[13], $id,
            ]);
        if ($newPrice !== null && ($oldPrice === null || abs($oldPrice - $newPrice) > 0.009)) {
            db()->prepare('INSERT INTO price_history(product_id, price, seen_at) VALUES(?, ?, ?)')->execute([$id, $newPrice, $now]);
        }
        if ($newPrice !== null) {
            $peak = db()->prepare('SELECT MAX(price) FROM price_history WHERE product_id = ?');
            $peak->execute([$id]);
            $highest = (float) $peak->fetchColumn();
            if ($highest > $newPrice + 0.009) {
                db()->prepare('UPDATE products SET on_sale = 1, compare_at_price = MAX(COALESCE(compare_at_price, 0), ?) WHERE id = ?')->execute([$highest, $id]);
            }
        }
    } else {
        db()->prepare('INSERT INTO products(shop_id, external_id, url, title, brand, product_type, colour, image_url, price, compare_at_price, currency, available, on_sale, first_seen_at, last_seen_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([...$fields, $now]);
        $id = (int) db()->lastInsertId();
        if (isset($product['price'])) {
            db()->prepare('INSERT INTO price_history(product_id, price, seen_at) VALUES(?, ?, ?)')->execute([$id, (float) $product['price'], $now]);
        }
    }

    db()->prepare("UPDATE products SET description = COALESCE(NULLIF(?, ''), description), retailer = COALESCE(NULLIF(?, ''), retailer), source = CASE WHEN shop_id IS NULL THEN ? ELSE 'shop' END WHERE id = ?")
        ->execute([(string) ($product['description'] ?? ''), (string) ($product['retailer'] ?? ''), (string) ($product['source'] ?? 'shop'), $id]);
    if (!empty($product['sizes'])) {
        db()->prepare('UPDATE products SET sizes_json = ? WHERE id = ?')->execute([json_encode($product['sizes'], JSON_UNESCAPED_UNICODE), $id]);
    }
    return $id;
}

function product_by_url(string $url): ?array
{
    $stmt = db()->prepare('SELECT * FROM products WHERE url = ?');
    $stmt->execute([$url]);
    return $stmt->fetch() ?: null;
}

function catalog_from_shopify_product(array $shop, array $item): ?array
{
    $handle = (string) ($item['handle'] ?? '');
    if ($handle === '') {
        return null;
    }

    $variants = is_array($item['variants'] ?? null) ? $item['variants'] : [];
    $price = null;
    $compare = null;
    // Some Shopify pages leave stock out, which is not the same as sold out.
    $available = null;
    foreach ($variants as $variant) {
        $variantPrice = isset($variant['price']) ? (float) $variant['price'] : null;
        $variantCompare = isset($variant['compare_at_price']) && $variant['compare_at_price'] !== null && $variant['compare_at_price'] !== ''
            ? (float) $variant['compare_at_price']
            : null;
        if ($variantPrice !== null && ($price === null || $variantPrice < $price)) {
            $price = $variantPrice;
            $compare = $variantCompare;
        }
        if (array_key_exists('available', $variant)) {
            $available = $available || !empty($variant['available']);
        }
    }

    $image = '';
    if (!empty($item['images'][0]['src'])) {
        $image = (string) $item['images'][0]['src'];
    } elseif (!empty($item['image']['src'])) {
        $image = (string) $item['image']['src'];
    }

    $onSale = $compare !== null && $price !== null && $compare > $price;
    $vendor = trim((string) ($item['vendor'] ?? ''));
    $shopName = (string) $shop['name'];
    $vendorKey = tag_normalise('brand:' . $vendor);
    $shopKey = tag_normalise('brand:' . $shopName);
    if ($vendor === '' || ($shopKey !== '' && (str_starts_with($vendorKey, $shopKey) || str_starts_with($shopKey, $vendorKey)))) {
        $vendor = $shopName;
    }

    return [
        'external_id' => (string) ($item['id'] ?? $handle),
        'url' => rtrim($shop['url'], '/') . '/products/' . $handle,
        'title' => (string) ($item['title'] ?? $handle),
        'brand' => $vendor,
        'retailer' => $shopName !== '' && $vendor !== $shopName ? $shopName : '',
        'product_type' => (string) ($item['product_type'] ?? ''),
        'colour' => catalog_guess_colour((string) ($item['title'] ?? '') . ' ' . (is_array($item['tags'] ?? null) ? implode(' ', $item['tags']) : (string) ($item['tags'] ?? ''))),
        'image_url' => $image,
        'price' => $price,
        'compare_at_price' => $compare,
        'currency' => scout_config()['currency'],
        'available' => $available,
        'sizes' => sizes_from_shopify($item),
        'on_sale' => $onSale,
        'description' => catalog_text((string) ($item['body_html'] ?? ''), 400),
    ];
}

function catalog_text(string $html, int $limit = 400): string
{
    $text = html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    return mb_substr($text, 0, $limit);
}

function catalog_colours(): array
{
    return ['navy', 'black', 'white', 'grey', 'gray', 'olive', 'cream', 'brown', 'blue', 'green', 'red', 'beige', 'ecru', 'stone', 'khaki', 'pink', 'burgundy', 'oatmeal', 'orange', 'yellow', 'charcoal', 'tan', 'camel', 'rust', 'purple', 'indigo', 'midnight'];
}

function catalog_guess_colour(string $text): string
{
    $text = mb_strtolower(str_replace(['-', '_'], ' ', $text));
    if (preg_match('/\b(' . implode('|', catalog_colours()) . ')\b/', $text, $m)) {
        return $m[1] === 'midnight' ? 'navy' : $m[1];
    }
    return '';
}

function catalog_fetch_shopify(array $shop, int $page = 1, int $limit = 50): array
{
    $base = rtrim($shop['url'], '/');
    $response = http_get($base . '/products.json?limit=' . $limit . '&page=' . $page, 15);
    $json = $response['ok'] ? json_decode($response['body'], true) : null;
    $source = 'all';

    if (!is_array($json) || !isset($json['products']) || !is_array($json['products'])) {
        return ['ok' => false, 'products' => [], 'source' => $source, 'status' => $response['status']];
    }

    $items = $json['products'];
    $department = style_get()['department'] ?? 'unknown';
    $mixed = (bool) array_filter($items, fn($i) => is_array($i) && !catalog_fits_department(['title' => (string) ($i['title'] ?? ''), 'product_type' => (string) ($i['product_type'] ?? ''), 'url' => '/' . ($i['handle'] ?? '')]));
    if ($mixed && in_array($department, ['menswear', 'womenswear'], true)) {
        $collection = $department === 'menswear' ? 'men' : 'women';
        $scoped = http_get($base . '/collections/' . $collection . '/products.json?limit=' . $limit . '&page=' . $page, 10);
        $scopedJson = $scoped['ok'] ? json_decode($scoped['body'], true) : null;
        if (!empty($scopedJson['products']) && is_array($scopedJson['products'])) {
            $items = $scopedJson['products'];
        }
    }
    if ($page === 1) {
        $sale = http_get($base . '/collections/sale/products.json?limit=' . $limit, 10);
        $saleJson = $sale['ok'] ? json_decode($sale['body'], true) : null;
        if (is_array($saleJson['products'] ?? null)) {
            $items = array_merge($saleJson['products'], $items);
        }
    }

    $products = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $parsed = catalog_from_shopify_product($shop, $item);
        if ($parsed) {
            $products[] = $parsed;
        }
    }

    $currency = catalog_shopify_currency($base);
    if ($currency !== scout_config()['currency']) {
        foreach ($products as &$product) {
            $product['currency'] = $currency;
        }
        unset($product);
    }
    return ['ok' => true, 'products' => catalog_mark_retailer($products), 'source' => $source, 'status' => $response['status']];
}

function catalog_shopify_currency(string $base): string
{
    $cart = http_get(rtrim($base, '/') . '/cart.js', 6);
    $json = $cart['ok'] ? json_decode($cart['body'], true) : null;
    $currency = strtoupper((string) ($json['currency'] ?? ''));
    return preg_match('/^[A-Z]{3}$/', $currency) ? $currency : scout_config()['currency'];
}

/** Only treat a shop as a retailer when it stocks several brands. */
function catalog_mark_retailer(array $products): array
{
    $vendors = array_unique(array_map('mb_strtolower', array_column($products, 'brand')));
    if (count($vendors) < 3) {
        foreach ($products as &$product) {
            $product['retailer'] = '';
        }
        unset($product);
    }
    return $products;
}

function catalog_extract_json_ld(string $html): array
{
    $found = [];
    if (!preg_match_all('#<script[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $matches)) {
        return $found;
    }
    foreach ($matches[1] as $block) {
        $decoded = json_decode(trim($block), true) ?? json_decode(html_entity_decode(trim($block), ENT_QUOTES | ENT_HTML5), true);
        if (!is_array($decoded)) {
            continue;
        }
        $stack = [$decoded];
        while ($stack) {
            $node = array_shift($stack);
            if (!is_array($node)) {
                continue;
            }
            $types = (array) ($node['@type'] ?? []);
            if (array_intersect($types, ['Product', 'ProductGroup'])) {
                if (empty($node['offers']) && !empty($node['hasVariant'][0]['offers'])) {
                    $node['offers'] = $node['hasVariant'][0]['offers'];
                }
                $found[] = $node;
                continue;
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $stack[] = $child;
                }
            }
        }
    }
    return $found;
}

function catalog_scalar(mixed $value): string
{
    if (is_array($value)) {
        $value = $value['name'] ?? $value['url'] ?? $value['contentUrl'] ?? ($value[0] ?? '');
        return is_array($value) ? catalog_scalar($value) : catalog_scalar((string) (is_scalar($value) ? $value : ''));
    }
    return is_scalar($value) ? trim((string) $value) : '';
}

function catalog_meta(string $html, string $property): string
{
    $patterns = [
        '#<meta[^>]+(?:property|name)=["\']' . preg_quote($property, '#') . '["\'][^>]+content=["\']([^"\']+)["\']#i',
        '#<meta[^>]+content=["\']([^"\']+)["\'][^>]+(?:property|name)=["\']' . preg_quote($property, '#') . '["\']#i',
    ];
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $html, $match)) {
            return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
        }
    }
    return '';
}

function catalog_parse_product_html(string $url, string $html): array
{
    $product = [
        'url' => $url,
        'title' => '',
        'brand' => '',
        'product_type' => '',
        'colour' => '',
        'image_url' => '',
        'price' => null,
        'compare_at_price' => null,
        'currency' => scout_config()['currency'],
        'available' => null,
        'on_sale' => false,
        'external_id' => null,
    ];

    foreach (catalog_extract_json_ld($html) as $node) {
        $product['title'] = catalog_text(catalog_scalar($node['name'] ?? ''), 200);
        $product['brand'] = catalog_scalar($node['brand'] ?? '');
        $product['product_type'] = catalog_scalar($node['category'] ?? '');
        $product['colour'] = catalog_scalar($node['color'] ?? '');
        $product['image_url'] = catalog_scalar($node['image'] ?? '');
        $product['description'] = catalog_text(catalog_scalar($node['description'] ?? ''));
        $product['structured'] = true;
        $product['sizes'] = sizes_from_json_ld($node);
        $offers = $node['offers'] ?? null;
        if (isset($offers[0]) && is_array($offers[0])) {
            $offers = $offers[0];
        }
        if (is_array($offers)) {
            $price = $offers['price'] ?? $offers['lowPrice'] ?? ($offers['priceSpecification']['price'] ?? null);
            if (is_numeric($price) && (float) $price > 0) {
                $product['price'] = (float) $price;
            }
            if (!empty($offers['priceCurrency']) && is_string($offers['priceCurrency'])) {
                $product['currency'] = $offers['priceCurrency'];
            }
            $availability = catalog_scalar($offers['availability'] ?? '');
            if ($availability !== '') {
                $product['available'] = str_contains(mb_strtolower($availability), 'instock');
            }
        }
        break;
    }

    $product['title'] = $product['title'] ?: catalog_meta($html, 'og:title');
    $product['image_url'] = $product['image_url'] ?: catalog_meta($html, 'og:image');
    if ($product['price'] === null) {
        $priceMeta = catalog_meta($html, 'product:price:amount') ?: catalog_meta($html, 'og:price:amount');
        if ($priceMeta !== '') {
            $product['price'] = (float) $priceMeta;
            $metaCurrency = catalog_meta($html, 'product:price:currency') ?: catalog_meta($html, 'og:price:currency');
            if ($metaCurrency !== '') {
                $product['currency'] = strtoupper($metaCurrency);
                $product['meta_price'] = true;
            }
        }
    }
    if ($product['title'] === '' && preg_match('#<title>(.*?)</title>#is', $html, $match)) {
        $product['title'] = trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5));
    }
    $product['colour'] = $product['colour'] ?: catalog_guess_colour($product['title']);
    $product['image_url'] = safe_link(absolute_url($url, $product['image_url']));
    $product['description'] = ($product['description'] ?? '') ?: catalog_text(catalog_meta($html, 'og:description'));
    $product['retailer'] = catalog_meta($html, 'og:site_name');
    if ($product['compare_at_price'] !== null && $product['price'] !== null && $product['compare_at_price'] > $product['price']) {
        $product['on_sale'] = true;
    }
    return $product;
}

function catalog_handle_from_url(string $url): string
{
    $path = parse_url($url, PHP_URL_PATH) ?: '';
    if (preg_match('#/products/([^/?]+)#', $path, $match)) {
        return $match[1];
    }
    return '';
}

function catalog_title_from_handle(string $handle): string
{
    $title = str_replace(['-', '_'], ' ', $handle);
    return ucwords(trim($title));
}

function catalog_find_listed_product(string $url): ?array
{
    $origin = origin_of($url);
    $key = listing_product_key($url);
    if ($origin === '' || $key === '') {
        return null;
    }
    $stmt = db()->prepare('SELECT name FROM shops WHERE url = ? OR url LIKE ?');
    $stmt->execute([$origin, $origin . '/%']);
    $name = (string) ($stmt->fetchColumn() ?: '');
    $response = http_get($origin . '/', 12);
    if (!$response['ok']) {
        return null;
    }
    $name = $name ?: catalog_meta($response['body'], 'og:site_name');
    foreach (catalog_products_from_listing(['url' => $origin, 'name' => $name], $response['url'], $response['body']) as $product) {
        if (listing_product_key($product['url']) === $key) {
            $product['url'] = $url;
            return $product;
        }
    }
    return null;
}

function catalog_read_product_url(string $url): array
{
    $origin = origin_of($url);
    $path = parse_url($url, PHP_URL_PATH) ?: '';

    if ($origin && preg_match('#/products/([^/?]+)#', $path, $match)) {
        $jsonResponse = http_get($origin . '/products/' . $match[1] . '.json', 10);
        $json = $jsonResponse['ok'] ? json_decode($jsonResponse['body'], true) : null;
        if (is_array($json) && !empty($json['product']) && is_array($json['product'])) {
            $parsed = catalog_from_shopify_product(['url' => $origin, 'name' => ''], $json['product']);
            if ($parsed) {
                $parsed['url'] = $url;
                $parsed['structured'] = true;
                return ['ok' => true, 'product' => $parsed, 'source' => 'shopify-product', 'html' => ''];
            }
        }
        $blocked = $jsonResponse['status'] === 429;
    } else {
        $blocked = false;
    }

    $response = $blocked ? ['ok' => false, 'status' => 429, 'url' => $url, 'body' => ''] : http_get($url, 12);
    if ($response['ok']) {
        $product = catalog_parse_product_html($response['url'], $response['body']);
        $product['url'] = $response['url'];
        if ($product['title'] !== '') {
            return ['ok' => true, 'product' => $product, 'source' => 'html', 'html' => $response['body']];
        }
    }

    $known = product_by_url($url);
    if ($known && $known['price'] !== null) {
        return ['ok' => true, 'product' => $known, 'source' => 'stored', 'html' => ''];
    }

    $listed = catalog_find_listed_product($url);
    if ($listed) {
        return ['ok' => true, 'product' => $listed, 'source' => 'listing', 'html' => ''];
    }

    $handle = catalog_handle_from_url($url);
    if ($handle !== '') {
        return [
            'ok' => true,
            'product' => [
                'url' => $url,
                'title' => catalog_title_from_handle($handle),
                'brand' => '',
                'product_type' => '',
                'colour' => catalog_guess_colour($handle),
                'image_url' => '',
                'price' => null,
                'compare_at_price' => null,
                'currency' => scout_config()['currency'],
                'available' => null,
                'on_sale' => false,
            ],
            'source' => 'url-handle',
            'html' => '',
        ];
    }

    return ['ok' => false, 'product' => null, 'error' => 'Could not read that page (' . ($response['status'] ?? 0) . ').', 'html' => ''];
}

function catalog_sale_link(string $html): string
{
    preg_match_all('#href=["\']([^"\'?\#]*(?:/|-)(?:sale|outlet)(?=/|-|["\']|\.html)[^"\'?\#]*)["\']#i', $html, $m);
    $department = style_get()['department'] ?? 'unknown';
    $fallback = '';
    foreach (array_unique($m[1]) as $href) {
        $href = html_entity_decode($href);
        $path = strtolower((string) parse_url($href, PHP_URL_PATH));
        if (preg_match('/terms|condition|legal|privacy|policy|wholesale|presale|pre-sale|products\//', $path)) {
            continue;
        }
        $women = (bool) preg_match('/women|ladies|female/', $path);
        $men = !$women && (bool) preg_match('/(^|[\/-])(men|mens|male)([\/-]|$)/', $path);
        if (($department === 'menswear' && $women) || ($department === 'womenswear' && $men)) {
            continue;
        }
        if (($department === 'menswear' && $men) || ($department === 'womenswear' && $women)) {
            return $href;
        }
        $fallback = $fallback ?: $href;
    }
    return $fallback;
}

function catalog_fits_department(array $product): bool
{
    static $department = 'unknown';
    if ($department === 'unknown') {
        $department = style_get()['department'] ?? 'unknown';
    }
    $text = strtolower(($product['title'] ?? '') . ' ' . ($product['product_type'] ?? '') . ' ' . basename((string) parse_url((string) ($product['url'] ?? ''), PHP_URL_PATH)));
    if (preg_match('/\b(kids?|children|baby|toddler)\b/', $text)) {
        return false;
    }
    // Leave out accessories, homeware and other non-clothing that multi-brand shops also stock.
    $type = strtolower((string) ($product['product_type'] ?? ''));
    $kind = strtolower(($product['title'] ?? '') . ' ' . $type . ' ' . ($product['brand'] ?? ''));
    if (preg_match('/accessor|lifestyle|lifestore|non.?apparel|homeware|home goods|publication|magazine|\bbooks?\b|jewel|eyewear|headwear|\bhats?\b|\bcaps?\b|\bbags?\b|luggage|fragrance|grooming|stationery|objects?/', $type)) {
        return false;
    }
    if (preg_match('/\b(gift ?card|gift voucher|key ?chains?|keyrings?|bracelets?|necklaces?|earrings?|pendants?|sterling silver|wallets?|bandanas?|socks?|underwear|boxer briefs|candles?|incense|ceramics?|mugs?|stickers?|sunglasses|eyewear|towels?|blankets?|tote|backpack|beanie|scarf|scarves|gloves|belts?|magazines?|card holder|washbag|gift set|hemming|stitching service)\b/', $kind)) {
        return false;
    }
    $women = (bool) preg_match('/\b(women|womens|woman|female|ladies|skirt|dress(?![ -](shirt|trouser|pant|shoe))|blouse|bra|leggings)\b/', $text);
    if ($department === 'menswear') {
        return !$women;
    }
    if ($department === 'womenswear') {
        return $women || !preg_match('/\b(men|mens|male)\b/', $text);
    }
    return true;
}

function catalog_browse_link(string $html): string
{
    preg_match_all('#href=["\']([^"\'?\#]+)["\']#i', $html, $m);
    $department = style_get()['department'] ?? 'unknown';
    $best = '';
    $bestScore = 0;
    foreach (array_unique($m[1]) as $href) {
        $href = html_entity_decode($href);
        $path = preg_replace('/\.html?$/i', '', strtolower((string) parse_url($href, PHP_URL_PATH))) ?? '';
        $women = (bool) preg_match('/women|ladies|female/', $path);
        $men = !$women && (bool) preg_match('/(^|[\/-])(men|mens|male)([\/-]|$)/', $path);
        if (($department === 'menswear' && $women) || ($department === 'womenswear' && $men) || str_contains($path, 'kids')) {
            continue;
        }
        $score = 0;
        if (preg_match('#(new-arrivals|new-in|just-in|whats-new|new)/?$#', $path)) {
            $score = 3;
        } elseif (preg_match('#/(men|mens|male|women|womens|female|all|shop|clothing|apparel)/?$#', $path)) {
            $score = 2;
        }
        if ($score && (($department === 'menswear' && $men) || ($department === 'womenswear' && $women))) {
            $score++;
        }
        if ($score > $bestScore) {
            [$best, $bestScore] = [$href, $score];
        }
    }
    return $best;
}

function catalog_fetch_html_shop(array $shop, int $limit = 30): array
{
    $base = rtrim($shop['url'], '/');
    $response = http_get(preg_match('/\.html?$/i', $base) ? $base : $base . '/', 15);
    if (!$response['ok']) {
        return ['ok' => false, 'products' => [], 'status' => $response['status']];
    }
    $products = [];
    foreach (catalog_products_from_listing($shop, $response['url'], $response['body']) as $product) {
        $products[$product['url']] = $product;
    }

    // Some homepages show little stock, so fall back to a new-arrivals or department page.
    if (count(array_filter($products, fn($p) => $p['price'] !== null)) < 8) {
        $more = catalog_browse_link($response['body']);
        $moreUrl = $more !== '' ? absolute_url($response['url'], $more) : '';
        if ($moreUrl !== '' && origin_of($moreUrl) === origin_of($response['url'])) {
            $page = http_get($moreUrl, 10);
            if ($page['ok']) {
                foreach (catalog_products_from_listing($shop, $page['url'], $page['body']) as $product) {
                    $products[$product['url']] = $product;
                }
            }
        }
    }

    // Multi-brand shops carry a lot, so also browse a rotating page of their clothing.
    if (array_filter($products, fn($p) => !empty($p['retailer'])) && preg_match('#href=["\']([^"\'?\#]*/(?:apparel|clothing)(?:\.html?)?/?)["\']#i', $response['body'], $m)) {
        $cursor = max(1, (int) ($shop['check_cursor'] ?? 0) % 5 + 1);
        $url = absolute_url($response['url'], $m[1]) . ($cursor > 1 ? '?p=' . $cursor : '');
        if (origin_of($url) === origin_of($response['url'])) {
            $page = http_get($url, 10);
            if ($page['ok']) {
                $clothing = [];
                foreach (catalog_products_from_listing($shop, $page['url'], $page['body']) as $product) {
                    $clothing[$product['url']] = $product;
                }
                if (count($clothing) >= 8) {
                    // Keep new arrivals only from brands that sell clothing here.
                    $makers = array_flip(array_column($clothing, 'brand'));
                    $products = array_filter($products, fn($p) => isset($makers[$p['brand']])) + $clothing;
                    $limit = max($limit, 70);
                }
            }
        }
    }

    // Look for a sale page linked from the homepage.
    $saleHref = catalog_sale_link($response['body']);
    if ($saleHref !== '') {
        $saleUrl = absolute_url($response['url'], $saleHref);
        if (origin_of($saleUrl) === origin_of($response['url'])) {
            $sale = http_get($saleUrl, 10);
            if ($sale['ok']) {
                foreach (array_slice(catalog_products_from_listing($shop, $sale['url'], $sale['body']), 0, (int) ($limit / 2)) as $product) {
                    $products = [$product['url'] => $product] + $products;
                }
            }
        }
    }

    $priced = array_filter($products, fn($p) => $p['price'] !== null);
    $products = $priced ?: $products;
    if (!$products) {
        return ['ok' => false, 'products' => [], 'status' => $response['status']];
    }
    return ['ok' => true, 'products' => array_slice(array_values($products), 0, $limit), 'status' => $response['status']];
}

function catalog_search_products(string $query, int $limit = 24): array
{
    $terms = array_values(array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query)) ?: [], fn($t) => mb_strlen($t) > 2)));
    $rows = db()->query('SELECT * FROM products WHERE price IS NOT NULL AND (available IS NULL OR available = 1) ORDER BY last_seen_at DESC LIMIT 600')->fetchAll();
    $scored = [];
    foreach ($rows as $row) {
        if (!empty($row['brand']) && brand_is_blocked((string) $row['brand'])) {
            continue;
        }
        $hay = mb_strtolower(($row['title'] ?? '') . ' ' . ($row['brand'] ?? '') . ' ' . ($row['product_type'] ?? '') . ' ' . ($row['colour'] ?? '') . ' ' . ($row['description'] ?? ''));
        $hits = 0;
        foreach ($terms as $term) {
            if (str_contains($hay, rtrim($term, 's'))) {
                $hits++;
            }
        }
        if ($hits === 0 && $terms) {
            continue;
        }
        $row['match_hits'] = $hits;
        $row['score'] = product_score($row) * 0.5 + $hits * 1.5;
        $scored[] = $row;
    }
    usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
    return array_slice($scored, 0, $limit);
}

/** Split a product title into the style name and its colourway, where the title shows one. */
function catalog_style_parts(string $title): array
{
    $title = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
    $garment = '/\b(t-?shirts?|shirts?|overshirts?|jackets?|coats?|overcoats?|jumpers?|sweaters?|sweatshirts?|hoodies?|crewnecks?|cardigans?|knits?|polos?|trousers?|pants?|jeans?|chinos?|shorts|vests?|gilets?|parkas?|blazers?|boots?|shoes?|trainers?|sneakers?|henleys?|fleece|coveralls?|trench|bomber|derby|loafers?|tees?|crew|tops?|suits?|rugby|smocks?|anoraks?|blousons?)\b/iu';

    // "Bomber Jacket | Nylon | Brown"
    $pipes = explode(' | ', $title);
    if (count($pipes) >= 3) {
        return [implode(' ', array_slice($pipes, 0, -1)), end($pipes)];
    }

    if (preg_match('/^(.+?)\s+[-–—|]\s+(.+)$/u', $title, $m) || preg_match('/^(.+?):\s+(.+)$/u', $title, $m)) {
        [$head, $tail] = [$m[1], $m[2]];
        // "Flower Mountain | Yamano 3 - Brown": the first part is a label.
        if (preg_match('/^(.+?)\s+[-–—]\s+(.+)$/u', $tail, $inner) && !preg_match($garment, $head)) {
            return [$head . ' ' . $inner[1], $inner[2]];
        }
        // "Whiting - Navy Check Overshirt": the style name comes first.
        if (!preg_match($garment, $head) && preg_match($garment, $tail, $g, PREG_OFFSET_CAPTURE)) {
            $end = $g[0][1] + strlen($g[0][0]);
            $rest = trim(substr($tail, $end));
            return [$head . ' ' . $g[0][0], trim(substr($tail, 0, $g[0][1]) . ' ' . $rest)];
        }
        if (mb_strlen($tail) <= 50) {
            return [$head, $tail];
        }
    }
    if (preg_match('/^(.+?)\s+in\s+(.+)$/iu', $title, $m) && preg_match($garment, $m[1])) {
        return [$m[1], $m[2]];
    }

    // Trailing colour words, e.g. "Harris Field Jacket Cotton Black".
    $words = explode(' ', $title);
    $colourWords = array_merge(catalog_colours(), ['sage', 'claret', 'wine', 'chestnut', 'espresso', 'cognac', 'moss', 'forest', 'dark', 'light', 'deep', 'pale', 'off', 'off-white', 'natural', 'sand', 'tobacco', 'multi', 'multicolour', 'marl', 'heather', 'fawn', 'taupe', 'mustard', 'teal', 'lilac', 'violet', 'cobalt', 'ink', 'loden', 'bottle', 'army', 'racing', 'midnight', 'ivory', 'ecru', 'oatmeal', 'and', '&', 'stripe', 'check', 'plaid', 'mens', 'men\'s']);
    $tail = [];
    while (count($words) > 2) {
        $word = mb_strtolower(end($words));
        $bits = preg_split('#[/]#', $word) ?: [$word];
        $isColour = !array_filter($bits, fn($b) => !in_array($b, $colourWords, true));
        if (!$isColour) {
            break;
        }
        array_unshift($tail, array_pop($words));
    }
    $isColourway = fn(string $c) => $c !== '' && (catalog_guess_colour($c) !== '' || preg_match('/sage|claret|wine|chestnut|espresso|cognac|moss|natural|sand|multi|fawn|taupe|mustard|teal|lilac|violet|cobalt|loden|ivory/i', $c));
    $colourway = implode(' ', $tail);
    if ($isColourway($colourway)) {
        return [implode(' ', $words), $colourway];
    }

    // Leading colour words, e.g. "Dark Grey Corduroy Utility Jacket".
    $words = explode(' ', $title);
    $lead = [];
    $leadWords = array_diff(array_merge($colourWords, ['mid', 'sky', 'bright']), ['stripe', 'check', 'plaid', 'mens', 'men\'s']);
    while (count($words) > 2 && !array_filter(explode('/', mb_strtolower($words[0])), fn($b) => !in_array($b, $leadWords, true))) {
        $lead[] = array_shift($words);
    }
    $colourway = implode(' ', $lead);
    if ($isColourway($colourway)) {
        return [implode(' ', $words), $colourway];
    }
    return [$title, ''];
}

/** The colourway of a product, falling back to the end of its URL. */
function catalog_colourway(array $product): string
{
    $colour = catalog_style_parts((string) ($product['title'] ?? ''))[1];
    if ($colour !== '') {
        return $colour;
    }
    $slug = strtolower(basename((string) parse_url((string) ($product['url'] ?? ''), PHP_URL_PATH)));
    $slug = preg_replace('/\.html?$/', '', $slug) ?? $slug;
    $words = preg_split('/[^a-z0-9]+/', mb_strtolower((string) ($product['title'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $last = end($words);
    if ($last && preg_match('/(?:^|-)' . preg_quote($last, '/') . '-([a-z]+(?:-[a-z]+){0,3})$/', $slug, $m)) {
        return ucwords(str_replace('-', ' ', $m[1]));
    }
    return ucwords((string) ($product['colour'] ?? ''));
}

function catalog_style_key(array $product): string
{
    [$style] = catalog_style_parts((string) ($product['title'] ?? ''));
    $brand = suggestions_brand_key((string) ($product['brand'] ?? ''));
    return $brand . '|' . (preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower($style)) ?? $style);
}

function products_on_sale(int $limit = 30): array
{
    $rows = db()->query('SELECT * FROM products WHERE on_sale = 1 AND (available IS NULL OR available = 1) ORDER BY last_seen_at DESC LIMIT 1500')->fetchAll();
    $decided = [];
    foreach (db()->query("SELECT url, title, brand FROM suggestions WHERE status IN ('yes', 'good', 'no', 'removed')") as $done) {
        $decided[url_key((string) $done['url'])] = true;
        $decided[catalog_style_key($done)] = true;
    }
    $rows = array_values(array_filter($rows, fn($row) => size_fit($row) !== false && price_fits($row) && !isset($decided[url_key((string) $row['url'])])
        && !isset($decided[catalog_style_key($row)])
        && (empty($row['brand']) || !brand_is_blocked((string) $row['brand']))));
    foreach ($rows as &$row) {
        $row['score'] = product_score($row);
    }
    unset($row);
    $rows = array_values(array_filter($rows, fn($row) => $row['score'] > -1));
    usort($rows, fn($a, $b) => $b['score'] <=> $a['score']);
    // Show one colour of each item and a mix of brands.
    $picked = [];
    $perBrand = [];
    foreach ($rows as $row) {
        if (($row['currency'] && $row['currency'] !== scout_config()['currency']) || !catalog_fits_department($row)) {
            continue;
        }
        $style = catalog_style_key($row);
        if (isset($picked[$style])) {
            $colour = catalog_colourway($row);
            $taken = array_map('mb_strtolower', array_column($picked[$style]['other_colours'], 'name'));
            $taken[] = mb_strtolower(catalog_colourway($picked[$style]));
            if ($colour !== '' && in_array(mb_strtolower($colour), $taken, true)) {
                continue;
            }
            $picked[$style]['other_colours'][] = ['name' => $colour ?: 'another version', 'url' => $row['url'], 'price' => $row['price']];
            continue;
        }
        $key = suggestions_brand_key($row['brand'] ?? '');
        if (($perBrand[$key] ?? 0) >= 3 || count($picked) >= $limit) {
            continue;
        }
        $perBrand[$key] = ($perBrand[$key] ?? 0) + 1;
        $row['other_colours'] = [];
        $picked[$style] = $row;
    }
    foreach ($picked as &$row) {
        if ($row['other_colours'] && catalog_style_parts((string) $row['title'])[1] === '') {
            $colour = catalog_colourway($row);
            if ($colour !== '') {
                $row['title'] .= ' – ' . $colour;
            }
        }
    }
    unset($row);
    return array_values($picked);
}
