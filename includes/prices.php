<?php

declare(strict_types=1);

/**
 * What I would actually pay, in pounds. Items lose ground above "easy" and are
 * left out above "most". Jackets and coats are allowed to cost more.
 * The Profile page can change the "most" figures.
 */
const PRICE_LIMITS = [
    'jacket' => ['easy' => 200.0, 'most' => 300.0],
    'other' => ['easy' => 150.0, 'most' => 200.0],
];

function price_limits_text(array $limits = PRICE_LIMITS): string
{
    return sprintf('Up to £%d for most clothes, up to £%d for jackets and coats', $limits['other']['most'], $limits['jacket']['most']);
}

/** Read limits such as "£200 for most clothes, £300 for jackets". A single figure applies to everything. */
function price_limits_parse(string $text, array $current = PRICE_LIMITS): ?array
{
    $found = [];
    foreach (preg_split('/[,;\n]+|\band\b(?=\s*(?:up to\s*)?£?\d)/i', $text) ?: [] as $part) {
        if (!preg_match_all('/\d{2,4}/', $part, $m)) {
            continue;
        }
        $amount = (float) max(array_map('intval', $m[0]));
        $kind = preg_match('/jacket|coat|outerwear/i', $part) ? 'jacket' : (preg_match('/most|other|else|rest|clothes|clothing/i', $part) ? 'other' : 'both');
        $found[$kind] = $amount;
    }
    if (!$found) {
        return null;
    }
    $limits = PRICE_LIMITS;
    foreach ($limits as $kind => $limit) {
        $most = $found[$kind] ?? $found['both'] ?? $current[$kind]['most'];
        $limits[$kind] = ['easy' => round($most * $limit['easy'] / $limit['most']), 'most' => $most];
    }
    return $limits;
}

function price_limits(bool $reset = false): array
{
    static $limits = null;
    if ($reset) {
        $limits = null;
        return PRICE_LIMITS;
    }
    return $limits ??= price_limits_parse((string) profile_get()['price_limits']) ?? PRICE_LIMITS;
}

function price_limit(array $product): array
{
    $text = strtolower(($product['title'] ?? '') . ' ' . ($product['product_type'] ?? ''));
    $jacket = preg_match('/\b(jackets?|coats?|overcoats?|peacoats?|raincoats?|trench|parkas?|blazers?|anoraks?|bombers?|puffers?|harrington|mac)\b/', $text)
        && !preg_match('/\b(overshirts?|shackets?|shirt[ -]jackets?|cardigans?|jumpers?|sweaters?|sweatshirts?|knitwear)\b/', $text);
    return price_limits()[$jacket ? 'jacket' : 'other'];
}

/** An unknown price is let through, since it cannot be judged. */
function price_fits(array $product): bool
{
    return !isset($product['price']) || (float) $product['price'] <= price_limit($product)['most'];
}

/** 0 at an easy price, sliding to -3 at the limit. */
function price_score(array $product): float
{
    $limit = price_limit($product);
    $over = (float) ($product['price'] ?? 0) - $limit['easy'];
    return $over <= 0 ? 0.0 : -3.0 * min(1.0, $over / ($limit['most'] - $limit['easy']));
}

function price_rule(): string
{
    ['other' => $other, 'jacket' => $jacket] = price_limits();
    return sprintf('Only suggest things at prices they would pay: never over £%d, or £%d for jackets and coats. '
        . 'Prefer items under £%d (£%d for jackets and coats); go above that only for an outstanding match. ',
        $other['most'], $jacket['most'], $other['easy'], $jacket['easy']);
}
