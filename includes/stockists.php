<?php

declare(strict_types=1);

/**
 * Shops the scout leaves alone: three refuse automated visits, and the Buzz Rickson's site
 * has no prices in pounds. It looks for these brands at multi-brand shops instead.
 */
const SHOPS_NOT_READ = ['hm.com', 'uniqlo.com', 'newbalance.co.uk', 'buzzricksons.jp'];

/** Days before asking the same shop about the same brand again. */
const STOCKIST_WAIT_DAYS = ['found' => 7, 'none' => 30, 'failed' => 1];

function shop_not_read(string $url): bool
{
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    foreach (SHOPS_NOT_READ as $domain) {
        if ($host === $domain || str_ends_with($host, '.' . $domain)) {
            return true;
        }
    }
    return false;
}

/** Brands on the watch list whose own shop is not read. */
function stockist_brands(): array
{
    return array_values(array_filter(brands_all(), fn($brand) => empty($brand['never_show']) && shop_not_read((string) $brand['shop_url'])));
}

/** Also matches a longer name for the same brand, such as New Balance Numeric. */
function stockist_brand_matches(string $brand, string $wanted): bool
{
    $brand = suggestions_brand_key($brand);
    $wanted = suggestions_brand_key($wanted);
    return $wanted !== '' && ($brand === $wanted || (mb_strlen($wanted) >= 6 && str_starts_with($brand, $wanted)));
}

/** Multi-brand shops the scout can read, with the brands seen at each. */
function stockist_shops(): array
{
    $shops = [];
    $rows = db()->prepare("SELECT p.url, p.brand, p.retailer, p.shop_id, s.name AS shop_name, s.url AS shop_url
        FROM products p LEFT JOIN shops s ON s.id = p.shop_id WHERE p.currency = ? AND p.url LIKE '%/products/%'");
    $rows->execute([scout_config()['currency']]);
    foreach ($rows->fetchAll() as $row) {
        $host = suggestions_shop_host($row);
        if ($host === '' || shop_not_read((string) $row['url'])) {
            continue;
        }
        $shops[$host] ??= ['url' => origin_of((string) $row['url']), 'name' => '', 'shop_id' => null, 'brands' => []];
        if ($row['shop_id'] !== null) {
            $shops[$host] = ['url' => rtrim((string) $row['shop_url'], '/'), 'name' => (string) $row['shop_name'], 'shop_id' => (int) $row['shop_id']] + $shops[$host];
        } elseif ($shops[$host]['name'] === '') {
            $shops[$host]['name'] = (string) $row['retailer'];
        }
        if (trim((string) $row['brand']) !== '') {
            $shops[$host]['brands'][$row['brand']] = ($shops[$host]['brands'][$row['brand']] ?? 0) + 1;
        }
    }
    return array_filter($shops, fn($shop) => $shop['name'] !== '' && shop_sells_many_brands($shop['brands'], $shop['name']));
}

function stockist_log(): array
{
    $log = json_decode((string) setting_get('stockist_log', '[]'), true);
    return is_array($log) ? $log : [];
}

/** Shop and brand pairs to look up next: shops known to sell the brand first, then the brands most often found. */
function stockist_due(): array
{
    $log = stockist_log();
    $shops = stockist_shops();
    $due = [];
    foreach (stockist_brands() as $brand) {
        $sells = stockist_found((string) $brand['name']);
        foreach ($shops as $host => $shop) {
            $key = suggestions_brand_key($brand['name']) . '|' . $host;
            $last = $log[$key] ?? null;
            if ($last && $last['at'] > time() - STOCKIST_WAIT_DAYS[$last['result']] * 86400) {
                continue;
            }
            $due[] = ['key' => $key, 'brand' => $brand['name'], 'host' => $host, 'shop' => $shop, 'order' => [isset($sells[$host]) ? 0 : 1, $last['at'] ?? 0, -array_sum($sells)]];
        }
    }
    usort($due, fn($a, $b) => $a['order'] <=> $b['order']);
    return $due;
}

/** Look for the brands above at a few multi-brand shops. Returns how many items were saved. */
function stockists_check(int $limit = 3, int $seconds = 12): int
{
    $start = microtime(true);
    $saved = 0;
    foreach (array_slice(stockist_due(), 0, $limit) as $due) {
        if (microtime(true) - $start > $seconds) {
            break;
        }
        $handle = trim(preg_replace('/[^a-z0-9]+/', '-', str_replace(["'", '’'], '', mb_strtolower($due['brand']))) ?? '', '-');
        $page = http_get($due['shop']['url'] . '/collections/' . $handle . '/products.json?limit=50', 8);
        $json = $page['ok'] ? json_decode($page['body'], true) : null;
        $kept = is_array($json['products'] ?? null) ? stockist_save($json['products'], $due['shop'], $due['brand']) : 0;
        $failed = $page['status'] === 0 || $page['status'] === 429 || $page['status'] >= 500;
        $log = stockist_log();
        $log[$due['key']] = ['at' => time(), 'result' => $kept > 0 ? 'found' : ($failed ? 'failed' : 'none')];
        setting_set('stockist_log', json_for_prompt($log));
        $saved += $kept;
        if ($page['status'] === 429) {
            // Many of these shops share one host, so stop asking all of them for now.
            break;
        }
    }
    return $saved;
}

function stockist_save(array $items, array $shop, string $brand): int
{
    $kept = 0;
    $rows = array_values(array_filter(array_map(fn($item) => is_array($item) ? catalog_from_shopify_product($shop, $item) : null, $items)));
    foreach (catalog_credit_makers($rows, (string) $shop['name']) as $row) {
        if (!stockist_brand_matches((string) $row['brand'], $brand) || $row['price'] === null || !catalog_could_buy($row)) {
            continue;
        }
        catalog_upsert_product($shop['shop_id'], ['source' => 'nearby'] + $row);
        $kept++;
    }
    return $kept;
}

/** Where a brand has been found, apart from its own site: host => number of items. */
function stockist_found(string $brand): array
{
    $found = [];
    foreach (db()->query('SELECT url, brand, title FROM products WHERE available IS NULL OR available = 1')->fetchAll() as $row) {
        // Some shops list their own name as the brand and put the real one first in the title.
        $match = stockist_brand_matches((string) $row['brand'], $brand)
            || (mb_strlen(suggestions_brand_key($brand)) >= 6 && stockist_brand_matches((string) $row['title'], $brand));
        if ($match && !shop_not_read((string) $row['url'])) {
            $host = suggestions_shop_host($row);
            $found[$host] = ($found[$host] ?? 0) + 1;
        }
    }
    arsort($found);
    return $found;
}
