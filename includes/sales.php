<?php

declare(strict_types=1);

/** Sales are shown as one set a day that gets shorter as it is answered, not as an endless list. */
const SALES_SET_SIZE = 20;

function sales_day(int $time): string
{
    return (new DateTimeImmutable('@' . $time))->setTimezone(new DateTimeZone('Europe/London'))->format('Y-m-d');
}

/** Today's set, with how many it started with and how many sale items suit me in all. */
function sales_set(): array
{
    $all = products_on_sale();
    $set = json_decode((string) setting_get('sales_set', '{}'), true);
    if (!is_array($set['items'] ?? null) || sales_day((int) ($set['picked_at'] ?? 0)) !== sales_day(time())
        || (!$set['items'] && $all)) {
        $set = sales_pick($all, $set['shown'] ?? []);
    }
    $byStyle = [];
    foreach ($all as $row) {
        $byStyle[catalog_style_key($row)] = $row;
    }
    $items = array_values(array_intersect_key($byStyle, array_flip($set['items'])));
    $buyable = count(array_filter($all, fn($row) => product_stock_note($row) === ''));
    $left = count(array_filter($items, fn($row) => product_stock_note($row) === ''));
    return [
        'items' => $items,
        'size' => count($set['items']),
        'total' => $buyable,
        'more' => max(0, $buyable - $left),
        'picked_at' => (int) $set['picked_at'],
    ];
}

/** Swap the set for the next best items. Ones already shown wait until everything else has had a turn. */
function sales_next(): string
{
    $set = json_decode((string) setting_get('sales_set', '{}'), true);
    $count = count(sales_pick(products_on_sale(), $set['shown'] ?? [])['items']);
    return $count ? "Here are {$count} more." : 'There is nothing else in the sales for you right now.';
}

function sales_pick(array $all, array $shown): array
{
    $all = array_filter($all, fn($row) => product_stock_note($row) === '');
    $new = array_filter($all, fn($row) => !in_array(catalog_style_key($row), $shown, true));
    if (!$new) {
        [$new, $shown] = [$all, []];
    }
    // One from each brand first, then a second, so no brand fills the set.
    $turn = [];
    $queue = [];
    foreach (array_values($new) as $i => $row) {
        $brand = suggestions_brand_key($row['brand'] ?? '');
        $turn[$brand] = ($turn[$brand] ?? 0) + 1;
        $queue[] = [$turn[$brand], $i, catalog_style_key($row)];
    }
    sort($queue);
    $items = array_column(array_slice($queue, 0, SALES_SET_SIZE), 2);
    $set = ['items' => $items, 'picked_at' => time(), 'shown' => array_slice([...$shown, ...$items], -1000)];
    setting_set('sales_set', json_for_prompt($set));
    return $set;
}
