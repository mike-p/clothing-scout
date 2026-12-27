<?php

declare(strict_types=1);

function money(?float $amount, ?string $currency = null): string
{
    if ($amount === null) {
        return 'Price unknown';
    }
    $currency = $currency ?: scout_config()['currency'];
    $symbol = $currency === 'GBP' ? '£' : ($currency . ' ');
    return $symbol . number_format($amount, 2);
}

function render_note_form(): void
{
    echo '<form method="post" class="note-form" data-busy="Saving note…"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="add_note">';
    echo '<input name="note" maxlength="500" required aria-label="Add a note" placeholder="Note, e.g. check out Folk">';
    echo '<button class="secondary" type="submit">Add note</button></form>';
}

function render_header(string $title, string $active = ''): void
{
    $pages = [
        'suggestions' => 'Suggestions',
        'liked' => 'Liked',
        'sales' => 'Sales',
        'profile' => 'Profile',
        'setup' => 'Setup',
    ];
    echo '<!DOCTYPE html><html lang="en-GB"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<meta name="robots" content="noindex,nofollow"><title>' . h($title) . ' · Clothing scout</title>';
    echo '<link rel="stylesheet" href="' . h(scout_asset('assets/app.css')) . '"></head><body>';
    echo '<header class="top"><div class="wrap top-inner"><a class="brand" href="' . h(scout_url('suggestions')) . '">Clothing scout</a>';
    if (auth_logged_in()) {
        echo '<nav>';
        foreach ($pages as $page => $label) {
            $class = $active === $page ? 'active' : '';
            echo '<a class="' . $class . '" href="' . h(scout_url($page)) . '">' . h($label) . '</a>';
        }
        echo '<a href="' . h(scout_url('logout')) . '">Log out</a></nav>';
    }
    echo '</div></header><main class="wrap">';
    if (auth_logged_in()) {
        $error = (string) setting_get('last_claude_error', '');
        if (claude_lock() !== '') {
            echo '<p class="notice">Claude was disconnected because usage went over the limit. The scout is using basic matching until it is reconnected.</p>';
        } elseif (!claude_available()) {
            echo '<p class="notice">Claude is not connected, so the scout is using basic matching.</p>';
        } elseif ($error !== '') {
            echo '<p class="notice">' . h($error) . ' Basic matching was used instead.</p>';
        }
    }
}

function render_footer(): void
{
    echo '</main><script src="' . h(scout_asset('assets/app.js')) . '"></script></body></html>';
}

function flash_get(): string
{
    auth_start();
    $message = (string) ($_SESSION['flash'] ?? '');
    unset($_SESSION['flash']);
    return $message;
}

function flash_set(string $message): void
{
    auth_start();
    $_SESSION['flash'] = $message;
}

function render_flash(): void
{
    $message = flash_get();
    if ($message !== '') {
        echo '<p class="flash">' . h($message) . '</p>';
    }
}

function render_product_card(array $item, string $extra = ''): void
{
    $url = h(safe_link($item['url'] ?? ''));
    $image = safe_link($item['image_url'] ?? '');
    $title = (string) ($item['title'] ?? 'Untitled');
    $brand = (string) ($item['brand'] ?? '');
    $retailer = (string) ($item['retailer'] ?? '');
    $label = $brand !== '' ? $brand : ($retailer !== '' ? $retailer : 'Shop');
    if ($retailer !== '' && $brand !== '' && mb_stripos($retailer, $brand) === false && mb_stripos($brand, $retailer) === false) {
        $label .= ' at ' . $retailer;
    }

    echo '<article class="card">';
    if ($image !== '') {
        echo '<a href="' . $url . '" target="_blank" rel="noopener noreferrer" tabindex="-1" aria-hidden="true"><img src="' . h($image) . '" alt="" loading="lazy" referrerpolicy="no-referrer"></a>';
    } else {
        echo '<div class="no-image">' . h($label) . '</div>';
    }
    echo '<div class="card-body">';
    echo '<p class="eyebrow">' . h($label)
        . (!empty($item['on_sale']) ? ' <span class="badge sale">Sale</span>' : '')
        . (!empty($item['explore']) ? ' <span class="badge">New idea</span>' : '') . '</p>';
    echo '<h3><a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . h($title) . '</a></h3>';
    echo '<p class="price">' . h(money(isset($item['price']) ? (float) $item['price'] : null, $item['currency'] ?? null));
    if (!empty($item['compare_at_price']) && !empty($item['price']) && (float) $item['compare_at_price'] > (float) $item['price']) {
        echo ' <span class="was">' . h(money((float) $item['compare_at_price'], $item['currency'] ?? null)) . '</span>';
    }
    echo '</p>';
    if (!empty($item['reason'])) {
        echo '<p class="reason">' . h($item['reason']) . '</p>';
    }
    if ($url !== '') {
        echo '<a class="shop-link" href="' . $url . '" target="_blank" rel="noopener noreferrer">View in shop</a>';
    }
    echo $extra;
    echo '</div></article>';
}
