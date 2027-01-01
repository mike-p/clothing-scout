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
    echo '<input id="scout-note" name="note" maxlength="500" required aria-label="Add a note" placeholder="Note, e.g. check out Folk">';
    echo '<button class="secondary" type="submit">Add note</button></form>';
}

function render_profile_update_form(): void
{
    echo '<form method="post" class="stack profile-update" data-busy="Updating your profile…"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="add_note">';
    echo '<label>Update your profile<textarea name="note" rows="3" maxlength="1000" required placeholder="e.g. I\'m now a 34 waist, raise my jacket limit to £350 and add corduroy trousers"></textarea></label>';
    echo '<button type="submit">Update profile</button></form>';
}

function render_brief_form(array $profile, string $button): void
{
    echo '<form method="post" class="stack" data-busy="Reading your brief…"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="save_setup">';
    $fields = [
        'brands' => ['Brands you own or like', 'One per line, or separated by commas'],
        'clothing_types' => ['Types of clothes', 'Overshirts, merino knits, straight jeans…'],
        'sizes' => ['Sizes', 'Tops M, waist 32, shoes 9'],
        'colours_like' => ['Colours you like', 'Navy, ecru, olive'],
        'colours_avoid' => ['Colours to treat carefully', 'Bright orange, neon'],
        'price_limits' => ['Price limits', price_limits_text()],
        'notes' => ['Anything else', 'Fit notes, occasions, fabrics'],
    ];
    foreach ($fields as $name => [$label, $placeholder]) {
        $tag = in_array($name, ['price_limits', 'sizes'], true) ? 'input' : 'textarea';
        echo '<label>' . h($label);
        if ($tag === 'input') {
            echo '<input name="' . h($name) . '" value="' . h($profile[$name]) . '" placeholder="' . h($placeholder) . '">';
        } else {
            echo '<textarea name="' . h($name) . '" rows="3" placeholder="' . h($placeholder) . '">' . h($profile[$name]) . '</textarea>';
        }
        echo '</label>';
    }
    echo '<button type="submit">' . h($button) . '</button></form>';
}

/** The app's tab icons, drawn simply. Only the phone's tab bar shows them. */
const NAV_ICONS = [
    'suggestions' => '<path d="M10 4l1.8 5.2L17 11l-5.2 1.8L10 18l-1.8-5.2L3 11l5.2-1.8zM18 3v5M15.5 5.5h5"/>',
    'sales' => '<path d="M3 12V4h8l10 10-8 8zM7.5 8.5h.01"/>',
    'liked' => '<path d="M6 3h12v18l-6-4-6 4z"/>',
    'shops' => '<path d="M4 10v11h16V10M3 10l2-6h14l2 6zM9 21v-6h6v6"/>',
    'profile' => '<circle cx="12" cy="8" r="4"/><path d="M4 21c1-5 4-7 8-7s7 2 8 7"/>',
];

function nav_badge(int $count, string $label, string $class = ''): string
{
    return $count > 0 ? '<span class="new-count' . $class . '" aria-label="' . $count . ' ' . h($label) . '">' . $count . '</span>' : '';
}

/** The parts of Profile, as on the app's Profile screen. Feedback is only listed on a phone, where it has no tab of its own. */
function render_profile_tabs(string $current): void
{
    $tabs = [
        '' => 'Your profile',
        'feedback' => 'Feedback',
        'brands' => 'Brands',
        'updates' => 'Your updates',
        'scores' => 'Preference scores',
        'wardrobe' => 'Wardrobe history',
        'errors' => 'Recent errors',
    ];
    $counts = ['feedback' => [tweaks_open_count(), 'suggested tweaks'], 'errors' => [errors_new_count(), 'new errors']];
    echo '<nav class="sub-tabs' . ($current === 'feedback' ? ' phone-only' : '') . '" aria-label="Profile">';
    foreach ($tabs as $tab => $label) {
        $href = $tab === 'feedback' ? scout_url('feedback') : scout_url('profile') . ($tab === '' ? '' : '?tab=' . $tab);
        $class = trim(($current === $tab ? 'active' : '') . ($tab === 'feedback' ? ' phone-only' : ''));
        echo '<a class="' . $class . '" href="' . h($href) . '"' . ($current === $tab ? ' aria-current="page"' : '') . '>' . h($label) . nav_badge(...($counts[$tab] ?? [0, ''])) . '</a>';
    }
    echo '</nav>';
}

function render_header(string $title, string $active = ''): void
{
    $pages = [
        'suggestions' => 'Suggestions',
        'sales' => 'Sales',
        'liked' => 'Shortlist',
        'shops' => 'Shops',
        'feedback' => 'Feedback',
        'profile' => 'Profile',
    ];
    if ($active === 'setup') {
        $pages = ['setup' => 'Setup'];
    }
    echo '<!DOCTYPE html><html lang="en-GB"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">';
    echo '<meta name="robots" content="noindex,nofollow"><title>' . h($title) . ' · Clothing scout</title>';
    echo '<link rel="icon" href="' . h(scout_asset('assets/favicon.ico')) . '" sizes="48x48">';
    echo '<link rel="icon" type="image/png" href="' . h(scout_asset('assets/icon.png')) . '" sizes="192x192">';
    echo '<link rel="apple-touch-icon" href="' . h(scout_asset('assets/apple-touch-icon.png')) . '">';
    echo '<link rel="stylesheet" href="' . h(scout_asset('assets/app.css')) . '"></head><body>';
    echo '<header class="top"><div class="wrap top-inner"><a class="brand" href="' . h(scout_url('suggestions')) . '">';
    echo '<img src="' . h(scout_asset('assets/icon.png')) . '" alt="" width="32" height="32">Clothing scout</a>';
    if (auth_logged_in()) {
        $status = suggestions_status();
        echo '<nav data-status="' . h(scout_url('status')) . '" data-running="' . ($status['running'] ? '1' : '0') . '" data-reviewing="' . ($status['reviewing'] ? '1' : '0') . '">';
        foreach ($pages as $page => $label) {
            // On a phone Feedback is part of Profile, so Profile stays marked while you are there.
            $class = $active === $page ? 'active' : ($page === 'profile' && $active === 'feedback' ? 'active-phone' : '');
            $class .= $page === 'feedback' ? ' wide-only' : '';
            $badge = '';
            if ($page === 'suggestions') {
                if ($status['new'] > 0) {
                    $class .= ' has-new';
                    $badge = '<span class="new-count" aria-label="' . $status['new'] . ' new">' . $status['new'] . '</span>';
                } elseif ($status['running']) {
                    $class .= ' is-searching';
                    $badge = '<span class="searching-dot" aria-label="Searching"></span>';
                }
            }
            if ($page === 'liked' && $status['drops'] > 0) {
                $class .= ' has-new';
                $badge = '<span class="new-count" aria-label="' . $status['drops'] . ' price drops">' . $status['drops'] . '</span>';
            }
            if ($page === 'feedback' && $status['tweaks'] > 0) {
                $class .= ' has-new';
                $badge = '<span class="new-count" aria-label="' . $status['tweaks'] . ' suggested tweaks">' . $status['tweaks'] . '</span>';
            }
            // Errors are on Profile everywhere. A phone's Profile tab counts the tweaks too.
            if ($page === 'profile') {
                $errors = errors_new_count();
                $class .= $errors > 0 ? ' has-new' : '';
                $badge = nav_badge($errors, 'new errors', ' wide-only') . nav_badge($status['tweaks'] + $errors, 'new', ' phone-only');
            }
            $hook = ['suggestions' => ' data-suggestions-tab', 'liked' => ' data-shortlist-tab', 'feedback' => ' data-feedback-tab', 'profile' => ' data-profile-tab'][$page] ?? '';
            $icon = isset(NAV_ICONS[$page]) ? '<svg viewBox="0 0 24 24" aria-hidden="true">' . NAV_ICONS[$page] . '</svg>' : '';
            echo '<a class="' . trim($class) . '" href="' . h(scout_url($page)) . '"' . $hook . '>' . $icon . h($label) . $badge . '</a>';
        }
        // Log out is on Profile, which is not there until the first brief is saved.
        if ($active === 'setup') {
            echo '<a href="' . h(scout_url('logout')) . '">Log out</a>';
        }
        echo '</nav>';
    }
    // Pages of items are a single narrower column, so each card can sit on its side.
    $feed = in_array($active, ['suggestions', 'sales', 'liked'], true) ? ' feed' : '';
    echo '</div></header><main class="wrap' . $feed . '">';
    if (auth_logged_in()) {
        $error = (string) setting_get('last_claude_error', '');
        if (claude_lock() !== '') {
            echo '<p class="notice">Claude was disconnected because usage went over the limit. The scout is using basic matching until it is reconnected.</p>';
        } elseif (!claude_available()) {
            echo '<p class="notice">Claude is not connected, so the scout is using basic matching.</p>';
        } elseif ($error !== '') {
            echo '<p class="notice">' . h($error) . ' Basic matching was used instead.</p>';
        }
        $new = $active === 'errors' ? 0 : errors_new_count();
        $weekly = watch_weekly_status();
        $alerts = array_filter([$new ? ($new === 1 ? 'Something failed' : $new . ' things failed') . ' since you last looked.' : '', $weekly['problem'] ? $weekly['text'] : '']);
        if ($alerts && $active !== 'errors') {
            echo '<p class="notice">' . h(implode(' ', $alerts)) . ' <a href="' . h(scout_url('profile')) . '?tab=errors">See what happened</a></p>';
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

/** Small line icons, drawn in the colour of the text beside them. */
function icon(string $name): string
{
    $paths = [
        'thumb-up' => '<path d="M7 10v12"/><path d="M15 5.88 14 10h5.83a2 2 0 0 1 1.92 2.56l-2.33 8A2 2 0 0 1 17.5 22H4a2 2 0 0 1-2-2v-8a2 2 0 0 1 2-2h2.76a2 2 0 0 0 1.79-1.11L12 2a3.13 3.13 0 0 1 3 3.88Z"/>',
        'thumb-down' => '<path d="M17 14V2"/><path d="M9 18.12 10 14H4.17a2 2 0 0 1-1.92-2.56l2.33-8A2 2 0 0 1 6.5 2H20a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2h-2.76a2 2 0 0 0-1.79 1.11L12 22a3.13 3.13 0 0 1-3-3.88Z"/>',
        'arrow-out' => '<path d="M7 17 17 7"/><path d="M8 7h9v9"/>',
    ];
    return '<svg class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths[$name] . '</svg>';
}

function decision_form(string $field, int $id): string
{
    return '<form method="post" class="decide" data-busy="Saving…"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="decide">'
        . '<input type="hidden" name="' . h($field) . '" value="' . $id . '">'
        . '<button class="save" name="decision" value="yes" type="submit">Save to buy</button>'
        . '<span class="quick"><button class="quiet" name="decision" value="good" type="submit">' . icon('thumb-up') . 'Good pick</button>'
        . '<button class="quiet no-toggle" type="button">' . icon('thumb-down') . 'Not for me</button></span>'
        . '<div class="no-box" hidden><input name="reason" aria-label="Why not? (optional)" placeholder="Why not? (optional)"><button name="decision" value="no" type="submit">Send</button></div></form>';
}

function render_product_card(array $item, string $extra = ''): void
{
    $url = h(safe_link($item['url'] ?? ''));
    $image = photo_link($item['image_url'] ?? '');
    $title = (string) ($item['title'] ?? 'Untitled');
    $brand = (string) ($item['brand'] ?? '');
    $retailer = (string) ($item['retailer'] ?? '');
    $label = $brand !== '' ? $brand : ($retailer !== '' ? $retailer : 'Shop');
    if ($retailer !== '' && $brand !== '' && mb_stripos($retailer, $brand) === false && mb_stripos($brand, $retailer) === false) {
        $label .= ' at ' . $retailer;
    }

    $badges = (!empty($item['on_sale']) ? '<span class="badge sale">Sale</span>' : '')
        . (!empty($item['explore']) ? '<span class="badge">New idea</span>' : '');

    echo '<article class="card"><div class="card-photo">';
    if ($image !== '') {
        echo '<a href="' . $url . '" target="_blank" rel="noopener noreferrer" tabindex="-1" aria-hidden="true"><img src="' . h($image) . '" alt="" loading="lazy" referrerpolicy="no-referrer"></a>';
    } else {
        echo '<div class="no-image">' . h($label) . '</div>';
    }
    echo $badges !== '' ? '<p class="badges">' . $badges . '</p></div>' : '</div>';
    echo '<div class="card-body"><div class="card-top"><div class="card-source"><p class="eyebrow">' . h($label) . '</p>';
    if ($url !== '') {
        echo '<a class="view-link" href="' . $url . '" target="_blank" rel="noopener noreferrer">View in shop ' . icon('arrow-out') . '</a>';
    }
    echo '</div><p class="price">' . h(money(isset($item['price']) ? (float) $item['price'] : null, $item['currency'] ?? null));
    if (!empty($item['compare_at_price']) && !empty($item['price']) && (float) $item['compare_at_price'] > (float) $item['price']) {
        echo ' <span class="was">' . h(money((float) $item['compare_at_price'], $item['currency'] ?? null)) . '</span>';
    }
    echo '</p></div>';
    echo '<h3><a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . h($title) . '</a></h3>';
    if (!empty($item['price_drop'])) {
        echo '<p class="price-drop' . (!empty($item['new_drop']) ? ' fresh' : '') . '">' . h($item['price_drop']) . '</p>';
    }
    if (!empty($item['other_colours'])) {
        $links = [];
        foreach (array_slice($item['other_colours'], 0, 5) as $other) {
            $links[] = '<a href="' . h(safe_link($other['url'])) . '" target="_blank" rel="noopener noreferrer">' . h($other['name']) . '</a>';
        }
        $more = count($item['other_colours']) - count($links);
        echo '<p class="reason">Also on sale in ' . implode(', ', $links) . ($more > 0 ? ' and ' . $more . ' more' : '') . '.</p>';
    }
    if (!empty($item['reason'])) {
        echo '<p class="reason">' . h($item['reason']) . '</p>';
    }
    $stock = product_stock_note($item);
    if ($stock !== '') {
        echo '<p class="price-drop">' . h($stock) . '</p>';
    }
    echo $extra !== '' ? '<div class="card-actions">' . $extra . '</div>' : '';
    echo '</div></article>';
}

function form_start(string $action, string $class = '', string $busy = 'Saving…'): string
{
    return '<form method="post" class="' . h($class) . '" data-busy="' . h($busy) . '"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="' . h($action) . '">';
}

function score_changes(array $scores): string
{
    $out = [];
    foreach ($scores as $tag => $change) {
        $out[] = '<span class="change ' . ($change < 0 ? 'down' : 'up') . '">' . h(str_replace(':', ': ', (string) $tag)) . ' ' . ($change > 0 ? '+' : '−') . h(number_format(abs((float) $change), 1)) . '</span>';
    }
    return $out ? '<span class="changes">' . implode(' ', $out) . '</span>' : '<span class="reason">Nothing changed</span>';
}

function render_tweaks(): void
{
    $job = tweak_job();
    $reviewing = tweak_job_active();
    $open = tweaks_list();
    echo '<section class="panel"><div class="row"><div><h1>Feedback</h1><p>Everything you have told the scout, and what it learned from each response.</p></div>';
    if ($reviewing) {
        echo '<div class="stack searching" role="status" data-reviewing-panel><p>Looking over your feedback…</p><a class="shop-link" href="' . h(scout_url('feedback')) . '" hidden data-show-new>Show results</a></div>';
    } elseif (claude_available()) {
        echo form_start('review_feedback', '', 'Starting…') . '<button class="secondary" type="submit">Review my feedback</button></form>';
    }
    echo '</div><h2>Suggested tweaks</h2>';
    if (!$open) {
        $message = ($job['state'] ?? '') === 'failed' ? 'The last review did not finish. Try again.' : 'No tweaks to look at. The scout reviews your feedback after every few responses.';
        echo '<p class="reason">' . h($message) . '</p>';
    }
    foreach ($open as $tweak) {
        $payload = $tweak['payload'];
        echo '<article class="tweak"><h3>' . h($tweak['title']) . '</h3><p>' . h($tweak['why']) . '</p>';
        if ($tweak['kind'] === 'correct') {
            echo '<p class="reason">Replaces what was learned from ' . h($payload['item'] ?? 'that response') . '.</p>';
        }
        if (!empty($payload['scores'])) {
            echo '<p>' . score_changes($payload['scores']) . '</p>';
        }
        if (!empty($payload['note'])) {
            echo '<p class="reason">Adds to your profile: “' . h($payload['note']) . '”</p>';
        }
        if ($tweak['kind'] === 'code') {
            echo '<p class="reason">This needs a change to how the scout is built.</p>';
        }
        echo form_start('tweak', 'actions') . '<input type="hidden" name="tweak_id" value="' . (int) $tweak['id'] . '">';
        echo '<button name="choice" value="apply" type="submit">' . ($tweak['kind'] === 'code' ? 'Keep for later' : 'Apply') . '</button>';
        echo '<button class="secondary" name="choice" value="dismiss" type="submit">Dismiss</button></form></article>';
    }
    $kept = tweaks_list('kept');
    if ($kept) {
        echo '<h3 class="kept-heading">Changes to the scout kept for later</h3><ul class="list">';
        foreach ($kept as $tweak) {
            echo '<li><strong>' . h($tweak['title']) . '</strong> <span class="reason">' . h($tweak['why']) . '</span>';
            echo form_start('tweak', 'inline') . '<input type="hidden" name="tweak_id" value="' . (int) $tweak['id'] . '"><button class="secondary small" name="choice" value="dismiss" type="submit">Remove</button></form></li>';
        }
        echo '</ul>';
    }
    echo '</section>';
}

function render_feedback_row(array $row): void
{
    $id = (int) $row['id'];
    $url = safe_link((string) $row['url']);
    $title = h((string) ($row['title'] ?: 'Item'));
    $source = empty($row['suggestion_id']) ? 'Link' : (trim((string) $row['suggestion_reason']) === '' ? 'Sales' : 'Suggestions');
    $meta = implode(' · ', array_filter([$row['brand'], $row['price'] !== null ? money((float) $row['price'], $row['currency']) : '', $source, date('j M', (int) strtotime((string) $row['created_at']))]));

    echo '<tr' . ($row['unclear'] ? ' class="unclear"' : '') . '><td>' . ($url ? '<a href="' . h($url) . '" target="_blank" rel="noopener noreferrer">' . $title . '</a>' : $title);
    echo '<br><span class="reason">' . h($meta) . '</span></td><td><strong>' . h(FEEDBACK_LABELS[$row['decision']] ?? $row['decision']) . '</strong>';
    if (trim((string) $row['reason']) !== '') {
        echo '<br>“' . h($row['reason']) . '”';
    }
    echo '</td><td>';
    if ($row['unclear']) {
        echo '<p class="warning">Could not interpret this reason.</p>';
    } elseif (trim((string) $row['interpretation']) !== '') {
        echo '<p>' . h($row['interpretation']) . '</p>';
    }
    echo score_changes($row['weights']) . '</td><td class="row-actions">';
    echo '<details><summary>Correct</summary>' . form_start('correct_feedback', 'stack') . '<input type="hidden" name="feedback_id" value="' . $id . '"><label>Response<select name="decision">';
    foreach (FEEDBACK_LABELS as $key => $label) {
        echo '<option value="' . $key . '"' . ($row['decision'] === $key ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select></label><label>Reason for Not for me<input name="reason" maxlength="500" value="' . h($row['decision'] === 'no' ? (string) $row['reason'] : '') . '"></label><button type="submit">Save</button></form></details>';
    echo form_start('undo_feedback') . '<input type="hidden" name="feedback_id" value="' . $id . '"><button class="secondary small" type="submit">Undo</button></form></td></tr>';
}

/** Links to newer and older pages of responses, and to those past the age cut-off. */
function render_feedback_pager(array $list, array $here): void
{
    $link = fn(array $query, string $label) => '<a class="shop-link" href="' . h(feedback_url($query) . '#responses') . '">' . h($label) . '</a>';
    $out = [];
    if ($list['page'] > 1) {
        $out[] = $link(['p' => $list['page'] - 1] + $here, 'Newer');
    }
    if ($list['pages'] > 1) {
        $out[] = '<span class="reason">Page ' . $list['page'] . ' of ' . $list['pages'] . '</span>';
    }
    if ($list['page'] < $list['pages']) {
        $out[] = $link(['p' => $list['page'] + 1] + $here, 'Older');
    } elseif ($list['hidden']) {
        $out[] = $link(['older' => true, 'p' => $list['older_page']] + $here, 'Show ' . $list['hidden'] . ' older than ' . FEEDBACK_RECENT_DAYS . ' days');
    }
    if ($out) {
        echo '<nav class="pager" aria-label="Pages of responses">' . implode('', $out) . '</nav>';
    }
}

function render_errors(array $entries, bool $open): void
{
    echo '<details id="errors"' . ($open ? ' open' : '') . '><summary>Recent errors</summary><p class="reason">' . h(watch_weekly_status()['text']) . '</p>';
    if (!$entries) {
        echo '<p class="reason">No errors to look at.</p></details>';
        return;
    }
    echo form_start('clear_errors', '', 'Clearing…') . '<button class="secondary small" type="submit">Clear</button></form>';
    echo '<ul class="list">';
    foreach ($entries as $entry) {
        $label = date('j M H:i:s', (int) strtotime((string) $entry['at'])) . ' · ' . $entry['job'] . (($entry['kind'] ?? '') === 'warning' ? ' · warning' : '');
        echo '<li>' . h($label) . ' <span class="reason">' . h($entry['detail']) . '</span>';
        $more = array_merge(!empty($entry['request']) ? ['Request: ' . $entry['request']] : [], $entry['trace'] ?? []);
        if ($more) {
            echo '<details class="trace"><summary>Details</summary><pre>' . h(implode("\n", $more)) . '</pre></details>';
        }
        echo '</li>';
    }
    echo '</ul></details>';
}
