<?php

declare(strict_types=1);

const SHOP_GROUPS = [
    'brands' => ['Brands you follow', 'Checked regularly for new items and reductions.'],
    'stockists' => ['Multi-brand shops you follow', 'Checked regularly. Each one sells several labels.'],
    'elsewhere' => ['Brands found at other shops', 'Their own sites cannot be read, so the scout looks for them at multi-brand shops instead.'],
    'unseen' => ['New finds you have not seen yet', 'Found by the scout. Two places in each batch are kept for these.'],
    'seen' => ['New finds you have seen', 'Found by the scout, with at least one item suggested so far.'],
    'next' => ['Coming up', 'The scout will look at these in its next few searches.'],
    'trouble' => ['Could not be read', 'The scout tried these but could not get any items.'],
    'hidden' => ['Hidden', 'You asked not to see these. Change this under Brands on your Profile.'],
];

/** Every shop the scout knows about, sorted into the groups above. */
function shop_directory(): array
{
    $stock = [];
    foreach (db()->query('SELECT url, brand, retailer, available FROM products')->fetchAll() as $row) {
        $host = suggestions_shop_host($row);
        $stock[$host] ??= ['items' => 0, 'brands' => [], 'retailers' => [], 'url' => origin_of((string) $row['url'])];
        $stock[$host]['items'] += $row['available'] === null || (int) $row['available'] === 1 ? 1 : 0;
        foreach (['brand' => 'brands', 'retailer' => 'retailers'] as $field => $list) {
            if (trim((string) $row[$field]) !== '') {
                $stock[$host][$list][$row[$field]] = ($stock[$host][$list][$row[$field]] ?? 0) + 1;
            }
        }
    }
    $shown = [];
    foreach (db()->query('SELECT url, status FROM suggestions')->fetchAll() as $row) {
        $host = suggestions_shop_host($row);
        $shown[$host]['shown'] = ($shown[$host]['shown'] ?? 0) + 1;
        $shown[$host]['saved'] = ($shown[$host]['saved'] ?? 0) + ($row['status'] === 'yes' ? 1 : 0);
    }
    $log = [];
    foreach (discover_log() as $entry) {
        $log[suggestions_shop_host($entry)] = $entry;
    }
    $names = [];
    foreach (json_decode((string) setting_get('explore_tried', '[]'), true) ?: [] as $name) {
        $names[suggestions_brand_key($name)] = $name;
    }

    $groups = array_fill_keys(array_keys(SHOP_GROUPS), []);
    $done = [];
    $add = function (string $group, string $host, array $shop) use (&$groups, &$done, $stock, $shown) {
        $done[$host] = true;
        $groups[$group][] = $shop + ['host' => $host, 'note' => '', 'items' => $stock[$host]['items'] ?? 0, 'brands' => count($stock[$host]['brands'] ?? []),
            'shown' => $shown[$host]['shown'] ?? 0, 'saved' => $shown[$host]['saved'] ?? 0];
    };
    // Some shops were saved under their web address. Use a proper name if one has turned up since.
    $tidy = function (string $name, string $host) use ($names, $stock): string {
        if (strtolower($name) !== $host) {
            return $name;
        }
        $others = array_diff(array_keys($stock[$host]['retailers'] ?? []), [$name]);
        return $names[suggestions_brand_key(explode('.', $host)[0])] ?? (string) (reset($others) ?: $name);
    };

    $elsewhere = [];
    foreach (db()->query('SELECT s.*, COALESCE(b.never_show, 0) AS hidden FROM shops s LEFT JOIN brands b ON b.id = s.brand_id')->fetchAll() as $row) {
        $host = suggestions_shop_host($row);
        if (!$row['hidden'] && shop_not_read((string) $row['url'])) {
            $elsewhere[$host] = $row;
            $done[$host] = true;
            continue;
        }
        $status = (string) $row['last_status'];
        $read = str_starts_with($status, 'checked');
        if (preg_match('/^could not check \((\d+)\)$/', $status, $code)) {
            $status = 'The shop ' . discover_status_text((int) $code[1]);
        }
        $note = $row['last_checked_at'] === null ? 'Not checked yet' : ($read ? 'Checked ' : ucfirst($status) . ' on ') . date('j M', (int) strtotime((string) $row['last_checked_at']));
        $group = match (true) {
            (bool) $row['hidden'] => 'hidden',
            !$read && $row['last_checked_at'] !== null => 'trouble',
            shop_sells_many_brands($stock[$host]['brands'] ?? [], (string) $row['name']) => 'stockists',
            default => 'brands',
        };
        $add($group, $host, ['name' => $tidy((string) $row['name'], $host), 'url' => $row['url'], 'note' => $note]);
    }
    foreach ($stock as $host => $found) {
        if (isset($done[$host]) || $host === '') {
            continue;
        }
        arsort($found['retailers']);
        arsort($found['brands']);
        $name = $log[$host]['brand'] ?? array_key_first($found['retailers']) ?? (count($found['brands']) === 1 ? array_key_first($found['brands']) : $host);
        $add(brand_is_blocked((string) $name) ? 'hidden' : (isset($shown[$host]) ? 'seen' : 'unseen'), $host, ['name' => $tidy((string) $name, $host), 'url' => $found['url']]);
    }
    foreach (discover_queue() as $place) {
        $host = suggestions_shop_host($place);
        if (!isset($done[$host])) {
            $add('next', $host, ['name' => $place['brand'], 'url' => $place['url'], 'note' => (string) ($place['why'] ?? '')]);
        }
    }
    foreach ($log as $host => $entry) {
        if (!isset($done[$host])) {
            $add('trouble', $host, ['name' => $entry['brand'], 'url' => $entry['url'], 'note' => $entry['result'] . '. '
                . ($entry['retry_at'] !== null ? 'Trying again from ' . date('j M', (int) strtotime((string) $entry['retry_at'])) : 'Not trying again')]);
        }
    }
    $shopNames = array_column(array_merge(...array_values($groups)), 'name', 'host');
    foreach ($elsewhere as $host => $row) {
        $found = stockist_found((string) $row['name']);
        $places = array_map(fn($at) => $shopNames[$at] ?? $at, array_keys($found));
        $more = count($places) - 4;
        $groups['elsewhere'][] = ['name' => $row['name'], 'url' => $row['url'], 'host' => $host, 'items' => array_sum($found), 'brands' => 0,
            'shown' => 0, 'saved' => 0, 'note' => $places ? 'Found at ' . implode(', ', array_slice($places, 0, 4)) . ($more > 0 ? ' and ' . $more . ' more' : '') : 'Not found at another shop yet'];
    }
    foreach ($groups as &$shops) {
        usort($shops, fn($a, $b) => strcasecmp((string) $a['name'], (string) $b['name']));
    }
    return array_filter($groups);
}

/** A shop with several labels, where most items are not its own. */
function shop_sells_many_brands(array $brands, string $name): bool
{
    $own = array_sum(array_filter($brands, fn($brand) => catalog_same_brand((string) $brand, $name), ARRAY_FILTER_USE_KEY));
    return count($brands) >= 3 && $own < array_sum($brands) / 2;
}

function shop_facts(array $shop): string
{
    return implode(' · ', array_filter([
        $shop['items'] ? $shop['items'] . ($shop['items'] === 1 ? ' item' : ' items') : '',
        $shop['brands'] >= 3 ? $shop['brands'] . ' brands' : '',
        $shop['shown'] ? $shop['shown'] . ' suggested' : '',
        $shop['saved'] ? $shop['saved'] . ' on your Shortlist' : '',
    ]));
}

function render_shop_directory(array $groups): void
{
    echo '<section class="panel"><h1>Shops</h1><p>Everywhere the scout looks, and how it is getting on with each one.</p><p class="filters">';
    foreach ($groups as $key => $shops) {
        echo '<a href="#shops-' . $key . '">' . h(SHOP_GROUPS[$key][0]) . ' · ' . count($shops) . '</a>';
    }
    echo '</p></section>';
    foreach ($groups as $key => $shops) {
        echo '<section class="panel shop-group" id="shops-' . $key . '"><h2>' . h(SHOP_GROUPS[$key][0]) . '</h2><p class="reason">' . h(SHOP_GROUPS[$key][1]) . '</p><ul class="shops">';
        foreach ($shops as $shop) {
            $url = safe_link($shop['url']);
            echo '<li><strong>' . ($url ? '<a href="' . h($url) . '" target="_blank" rel="noopener noreferrer">' . h($shop['name']) . '</a>' : h($shop['name'])) . '</strong>';
            foreach ([shop_facts($shop), $shop['note']] as $line) {
                echo $line !== '' ? '<span class="reason">' . h($line) . '</span>' : '';
            }
            echo '</li>';
        }
        echo '</ul></section>';
    }
}
