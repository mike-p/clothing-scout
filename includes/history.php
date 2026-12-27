<?php

declare(strict_types=1);

const HISTORY_HALF_LIFE_DAYS = 730.0;

/**
 * Turn past orders into gentle scores. Worked out fresh each time from the
 * wardrobe table, so it never overwrites what feedback has taught the scout.
 * Kept items count for a brand, garment or colour; a worse than usual return
 * rate counts against it. Unconfirmed items are ignored.
 */
function history_map(): array
{
    static $map = null;
    if ($map !== null) {
        return $map;
    }
    $map = [];
    $totals = [];
    $kept = $returned = 0.0;
    $rows = db()->query("SELECT * FROM wardrobe WHERE status IN ('kept', 'returned') AND COALESCE(category, '') NOT IN ('Underwear', 'Socks', 'Accessory')")->fetchAll();
    foreach ($rows as $row) {
        $bought = strtotime((string) $row['bought_on']) ?: time();
        $weight = pow(0.5, max(0, time() - $bought) / 86400 / HISTORY_HALF_LIFE_DAYS);
        $colour = catalog_guess_colour((string) $row['colour']);
        $tags = [
            tag_normalise('brand:' . (trim((string) $row['brand']) ?: (string) $row['retailer'])),
            tag_normalise('type:' . $row['category']),
            $colour !== '' ? 'colour:' . $colour : '',
        ];
        $slot = $row['status'] === 'kept' ? 0 : 1;
        $slot === 0 ? $kept += $weight : $returned += $weight;
        foreach (array_filter($tags) as $tag) {
            $totals[$tag] ??= [0.0, 0.0];
            $totals[$tag][$slot] += $weight;
        }
    }
    if ($kept + $returned <= 0) {
        return $map;
    }
    $usual = $returned / ($kept + $returned);
    foreach ($totals as $tag => [$k, $r]) {
        // A few orders say little, so lean towards the usual return rate.
        $rate = ($r + 3 * $usual) / ($k + $r + 3);
        $strength = ['brand' => 1.0, 'type' => 0.6, 'colour' => 0.5][explode(':', $tag, 2)[0]];
        $map[$tag] = $strength * max(-1.5, min(1.5, 0.4 * log(1 + $k) + 2 * ($usual - $rate)));
    }
    return $map;
}

function history_score(array $product): float
{
    $map = history_map();
    if (!$map) {
        return 0.0;
    }
    $score = $map[tag_normalise('brand:' . ($product['brand'] ?? ''))] ?? 0.0;
    $colour = catalog_guess_colour((string) ($product['colour'] ?? '')) ?: catalog_guess_colour((string) ($product['title'] ?? ''));
    $score += $map['colour:' . $colour] ?? 0.0;

    // Use the single most specific garment, so a T-shirt is not also a shirt.
    $text = strtolower(($product['title'] ?? '') . ' ' . ($product['product_type'] ?? ''));
    $best = '';
    foreach (array_keys($map) as $tag) {
        if (!str_starts_with($tag, 'type:')) {
            continue;
        }
        $type = substr($tag, 5);
        $plural = $type === 'short' ? 's' : 's?';
        if (strlen($type) > strlen($best) && preg_match('/(?<![\w-])' . preg_quote($type, '/') . $plural . '\b/', $text)) {
            $best = $type;
        }
    }
    return $score + ($best !== '' ? $map['type:' . $best] : 0.0);
}
