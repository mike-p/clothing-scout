<?php

declare(strict_types=1);

function listing_product_key(string $url): string
{
    $path = (string) parse_url($url, PHP_URL_PATH);
    if (preg_match('#/products/([^/?\#]+)#i', $path, $m)) {
        return strtolower($m[1]);
    }
    if (preg_match('#/(product|p|item|prd)/[^/]+#i', $path) || preg_match('#/p\d{5,}#i', $path)) {
        return strtolower(rtrim($path, '/'));
    }
    if (preg_match('#/(brands?|designers|categories|category)/#i', $path)) {
        return '';
    }
    // Salesforce-style product pages end in a SKU, e.g. /name-MKN1760ST51.html
    if (preg_match('#-[A-Z0-9]*\d{4}[A-Z0-9]*\.html$#', $path)) {
        return strtolower($path);
    }
    return '';
}

function listing_image(DOMElement $img, string $base): string
{
    foreach (['data-src', 'src', 'data-srcset', 'srcset'] as $attr) {
        $value = trim($img->getAttribute($attr));
        if ($value === '' || str_starts_with($value, 'data:')) {
            continue;
        }
        if (str_contains($attr, 'srcset') && preg_match_all('/(\S+)\s+(\d+)w/', $value, $set, PREG_SET_ORDER)) {
            $value = end($set)[1];
            foreach ($set as $entry) {
                if ((int) $entry[2] >= 400) {
                    $value = $entry[1];
                    break;
                }
            }
        }
        $value = preg_split('/\s+/', $value)[0];
        $value = str_replace('{width}', '600', $value);
        $value = preg_replace('/([?&]width=)\d+/', '${1}600', $value) ?? $value;
        return safe_link(absolute_url($base, $value));
    }
    return '';
}

function listing_prices(string $text): array
{
    preg_match_all('/(?:£|GBP)\s?([0-9][0-9,]*(?:\.[0-9]{2})?)(?![0-9%])|(?<![0-9.,])([0-9][0-9,]*(?:\.[0-9]{2})?)\s?GBP\b/u', $text, $m);
    $found = array_filter(array_merge($m[1], $m[2]), fn($p) => $p !== '');
    $prices = array_values(array_unique(array_map(fn($p) => (float) str_replace(',', '', $p), $found)));
    $prices = array_values(array_filter($prices, fn($p) => $p >= 5));
    if (!$prices || count($prices) > 2) {
        return [$prices[0] ?? null, null];
    }
    $price = min($prices);
    $compare = max($prices);
    return [$price, ($compare > $price && $compare <= $price * 4) ? $compare : null];
}

function catalog_products_from_listing(array $shop, string $baseUrl, string $html): array
{
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
    libxml_clear_errors();
    $xp = new DOMXPath($dom);
    foreach ($xp->query('//script|//style|//noscript|//svg|//template') as $node) {
        $node->parentNode?->removeChild($node);
    }

    $origin = origin_of($baseUrl);
    $shopHost = preg_replace('/^www\./', '', (string) parse_url($shop['url'], PHP_URL_HOST));
    $links = [];
    // Magento-style listings mark their product links.
    foreach ($xp->query('//a[@href][contains(@class,"product-item-link") or contains(@class,"product-item-photo")]') as $a) {
        $url = absolute_url($baseUrl, $a->getAttribute('href'));
        $host = preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST));
        $key = strtolower(rtrim((string) parse_url($url, PHP_URL_PATH), '/'));
        if ($host === $shopHost && $key !== '' && !preg_match('/gift-?card|voucher/i', $key)) {
            $a->setAttribute('data-scout-key', $key);
            $links[$key][] = [$a, $url];
        }
    }

    if (!$links) {
        foreach ($xp->query('//a[@href]') as $a) {
            $url = absolute_url($baseUrl, $a->getAttribute('href'));
            $host = preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST));
            $key = listing_product_key($url);
            if ($key === '' || $host !== $shopHost || preg_match('/gift-?card|voucher/i', $key)) {
                continue;
            }
            $a->setAttribute('data-scout-key', $key);
            $links[$key][] = [$a, $url];
        }
    }

    if (!$links) {
        // Unfamiliar URL schemes: treat a link as a product when it sits in a small priced card with an image.
        foreach ($xp->query('//a[@href]') as $a) {
            $url = absolute_url($baseUrl, $a->getAttribute('href'));
            $host = preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST));
            $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
            if ($host !== $shopHost || $path === '' || preg_match('/gift-?card|voucher|cart|basket|account|login|blog|journal|collections?\/|brands?\/|categories\//i', $path)) {
                continue;
            }
            $key = strtolower($path);
            $card = $a;
            for ($depth = 0; $depth < 4 && $card instanceof DOMElement; $depth++, $card = $card->parentNode) {
                $text = preg_replace('/\s+/u', ' ', $card->textContent) ?? '';
                if (strlen($text) > 1500) {
                    break;
                }
                if (listing_prices($text)[0] === null || $xp->query('.//img', $card)->length === 0) {
                    continue;
                }
                $single = true;
                foreach ($xp->query('.//a[@href]', $card) as $other) {
                    $otherPath = rtrim((string) parse_url(absolute_url($baseUrl, $other->getAttribute('href')), PHP_URL_PATH), '/');
                    if ($otherPath !== '' && strtolower($otherPath) !== $key) {
                        $single = false;
                        break;
                    }
                }
                if ($single) {
                    $a->setAttribute('data-scout-key', $key);
                    $links[$key][] = [$a, $url];
                }
                break;
            }
        }
    }

    $stocked = listing_stocked_brands($xp);
    $products = [];
    foreach ($links as $key => $anchors) {
        $best = null;
        foreach (array_slice($anchors, 0, 3) as [$a, $url]) {
            // Climb to the largest container that still holds only this product.
            $card = $a;
            for ($depth = 0; $depth < 8 && $card->parentNode instanceof DOMElement; $depth++) {
                $parent = $card->parentNode;
                if (in_array($parent->nodeName, ['body', 'main', 'html'], true)) {
                    break;
                }
                $others = $xp->query('.//a[@data-scout-key and @data-scout-key!=' . listing_xpath_literal((string) $key) . ']', $parent);
                if ($others->length > 0 || strlen(preg_replace('/\s+/u', ' ', $parent->textContent) ?? '') > 4000) {
                    break;
                }
                $card = $parent;
            }

            $parts = [];
            foreach ($xp->query('.//text()', $card) as $node) {
                $parts[] = $node->nodeValue;
            }
            $text = trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)) ?? '');
            [$price, $compare] = listing_prices($text);
            $image = '';
            foreach ($xp->query('.//img', $card) as $img) {
                $candidate = listing_image($img, $baseUrl);
                if ($candidate === '') {
                    continue;
                }
                $image = $image ?: $candidate;
                if (!str_contains($img->getAttribute('class'), 'alternate')) {
                    $image = $candidate;
                    break;
                }
            }

            $meta = [];
            foreach ($xp->query('descendant-or-self::*[@data-product-link]', $card) as $node) {
                $decoded = json_decode($node->getAttribute('data-product-link'), true);
                if (is_array($decoded)) {
                    $meta = $decoded;
                    break;
                }
            }

            $handle = catalog_handle_from_url($url);
            $title = catalog_scalar($meta['name'] ?? '');
            if ($title === '') {
                foreach ($xp->query('.//h2|.//h3|.//h4|.//*[contains(@class,"title") or contains(@class,"name") or contains(@class,"heading")]', $card) as $node) {
                    $candidate = trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
                    if (mb_strlen($candidate) >= 4 && mb_strlen($candidate) <= 120 && !str_contains($candidate, '£') && !str_contains($candidate, 'GBP')
                        && !preg_match('/^(view|shop|quick|add|buy|see|sale|new|menu)\b/i', $candidate)) {
                        $title = $candidate;
                        break;
                    }
                }
            }
            if ($title === '') {
                $candidate = trim($a->getAttribute('title'));
                if (mb_strlen($candidate) >= 4 && mb_strlen($candidate) <= 120) {
                    $title = $candidate;
                }
            }
            $title = trim(preg_replace('/\s*-?\d{1,2}%\s*off\s*$/i', '', $title) ?? $title);
            $slug = $handle !== '' ? $handle : basename((string) parse_url($url, PHP_URL_PATH));
            if ($title === '') {
                // Pick the card text that best matches the product's URL.
                $words = array_filter(explode('-', strtolower($slug)), fn($w) => strlen($w) > 2);
                $bestHits = 1;
                foreach ($xp->query('.//p|.//span|.//div[not(*)]|.//a', $card) as $node) {
                    $candidate = trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
                    if (mb_strlen($candidate) < 6 || mb_strlen($candidate) > 100 || preg_match('/£|GBP|%/', $candidate)) {
                        continue;
                    }
                    $lower = mb_strtolower($candidate);
                    $hits = count(array_filter($words, fn($w) => str_contains($lower, $w)));
                    if ($hits > $bestHits) {
                        [$title, $bestHits] = [$candidate, $hits];
                    }
                }
            }
            $title = $title ?: catalog_title_from_handle(preg_replace(['/(-[A-Z0-9]*\d{4}[A-Z0-9]*)?\.html?$/', '/__\d+$/'], '', $slug) ?? $slug);
            if (preg_match('/colou?r:\s*([\p{L} ]{3,30}?)(?=\s{2}|$| size)/iu', $text, $cm) && catalog_guess_colour($title) === '') {
                $title .= ' – ' . trim($cm[1]);
            }
            if (is_numeric($meta['price'] ?? null)) {
                $price = (float) $meta['price'];
                $compare = ($compare !== null && $compare > $price) ? $compare : null;
            }

            $brand = catalog_scalar($meta['brand'] ?? '');
            $retailer = '';
            if ($brand === '' && $stocked) {
                $brand = listing_brand_in_title($title, $stocked);
                $retailer = $brand !== '' ? (string) $shop['name'] : '';
            }

            $product = [
                'external_id' => (string) ($meta['id'] ?? $key),
                'url' => $handle !== '' ? $origin . '/products/' . $handle : strtok($url, '?#'),
                'title' => $title,
                'brand' => $brand ?: (string) $shop['name'],
                'retailer' => $retailer,
                'product_type' => catalog_scalar($meta['category'] ?? ''),
                'colour' => catalog_guess_colour($title . ' ' . $slug),
                'image_url' => $image,
                'price' => $price,
                'compare_at_price' => $compare,
                'currency' => scout_config()['currency'],
                'available' => null,
                'on_sale' => $compare !== null || (bool) preg_match('/\b\d{1,2}% off\b/i', $text),
            ];
            $quality = ($price !== null ? 2 : 0) + ($image !== '' ? 1 : 0);
            if ($best === null || $quality > $best[0]) {
                $best = [$quality, $product];
            }
            if ($quality === 3) {
                break;
            }
        }
        if ($best && $best[0] > 0) {
            $products[] = $best;
        }
    }

    usort($products, fn($a, $b) => $b[0] <=> $a[0]);
    return catalog_credit_makers(array_map(fn($entry) => $entry[1], $products), (string) $shop['name']);
}

/** Brand names listed in a multi-brand shop's navigation. */
function listing_stocked_brands(DOMXPath $xp): array
{
    $brands = [];
    foreach ($xp->query('//a[@href][contains(@href,"/brands/") or contains(@href,"/brand/") or contains(@href,"/designers/")]') as $a) {
        $name = trim(preg_replace('/\s+/u', ' ', $a->textContent) ?? '') ?: trim($a->getAttribute('title'));
        if (mb_strlen($name) >= 2 && mb_strlen($name) <= 40 && !preg_match('/^(view|shop|all|see)\b/i', $name)) {
            $brands[mb_strtolower($name)] = $name;
        }
    }
    return count($brands) >= 4 ? array_values($brands) : [];
}

function listing_brand_in_title(string $title, array $brands): string
{
    $squash = fn(string $s) => preg_replace('/[^a-z0-9]/', '', mb_strtolower($s)) ?? '';
    $hay = $squash($title);
    $best = '';
    $bestLen = 0;
    foreach ($brands as $brand) {
        $full = $squash($brand);
        $short = $squash(preg_replace('/\s+(jeans|denim|co\.?|socks|boots|leathers?|\d{4})$/i', '', $brand) ?? $brand);
        foreach ([$full, $short] as $key) {
            if (strlen($key) >= 3 && strlen($key) > $bestLen && str_starts_with($hay, $key)) {
                [$best, $bestLen] = [$brand, strlen($key)];
            }
        }
    }
    return $best;
}

function listing_xpath_literal(string $value): string
{
    return str_contains($value, "'") ? '"' . str_replace('"', '', $value) . '"' : "'" . $value . "'";
}
