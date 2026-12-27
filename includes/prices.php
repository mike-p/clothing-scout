<?php

declare(strict_types=1);

/**
 * What I would actually pay, in pounds. Items lose ground above "easy" and are
 * left out above "most". Jackets and coats are allowed to cost more.
 */
const PRICE_LIMITS = [
    'jacket' => ['easy' => 200.0, 'most' => 300.0],
    'other' => ['easy' => 150.0, 'most' => 200.0],
];

function price_limit(array $product): array
{
    $text = strtolower(($product['title'] ?? '') . ' ' . ($product['product_type'] ?? ''));
    $jacket = preg_match('/\b(jackets?|coats?|overcoats?|peacoats?|raincoats?|trench|parkas?|blazers?|anoraks?|bombers?|puffers?|harrington|mac)\b/', $text)
        && !preg_match('/\b(overshirts?|shackets?|shirt[ -]jackets?|cardigans?|jumpers?|sweaters?|sweatshirts?|knitwear)\b/', $text);
    return PRICE_LIMITS[$jacket ? 'jacket' : 'other'];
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
    $other = PRICE_LIMITS['other'];
    $jacket = PRICE_LIMITS['jacket'];
    return sprintf('Only suggest things at prices they would pay: never over £%d, or £%d for jackets and coats. '
        . 'Prefer items under £%d (£%d for jackets and coats); go above that only for an outstanding match. These limits replace any budget in the brief. ',
        $other['most'], $jacket['most'], $other['easy'], $jacket['easy']);
}
