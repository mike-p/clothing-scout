<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

auth_start();
$page = (string) ($_GET['page'] ?? 'suggestions');

if ($page === 'logout') {
    auth_logout();
    scout_redirect('login');
}

if ($page === 'login') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' && auth_logged_in()) {
        scout_redirect(profile_is_ready() ? 'suggestions' : 'setup');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        if (auth_attempt((string) ($_POST['password'] ?? ''))) {
            scout_redirect(profile_is_ready() ? 'suggestions' : 'setup');
        }
        flash_set('That password did not match.');
    }
    render_header('Log in');
    render_flash();
    echo '<section class="panel narrow"><h1>Private scout</h1><p>Sign in to see your suggestions and style notes.</p>';
    echo '<form method="post"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
    echo '<label>Password <input type="password" name="password" required autofocus></label>';
    echo '<button type="submit">Log in</button></form></section>';
    render_footer();
    exit;
}

auth_require();

if (!profile_is_ready() && !in_array($page, ['setup', 'logout'], true)) {
    scout_redirect('setup');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_setup') {
        @set_time_limit(120);
        profile_save($_POST);
        if ($page === 'profile') {
            flash_set('Profile saved.');
            scout_redirect('profile');
        }
        flash_set('Brief saved. The scout will use this as the starting style.');
        scout_redirect('suggestions');
    }

    if ($action === 'add_note') {
        $learned = note_add((string) ($_POST['note'] ?? ''));
        $saved = $page === 'profile' && $learned !== '' && claude_available() && setting_get('last_claude_error', '') === '' ? 'Profile updated.' : 'Note saved.';
        flash_set($learned === null ? 'Write a note first.' : ($saved . ($learned !== '' ? ' ' . $learned : '')));
        scout_redirect($page === 'profile' ? 'profile' : 'suggestions');
    }

    if ($action === 'delete_note') {
        if (note_delete((int) ($_POST['note_id'] ?? 0))) {
            flash_set('Update undone.');
        }
        scout_redirect('profile');
    }

    if ($action === 'generate') {
        $count = suggestions_generate(6, !empty($_POST['wide']));
        flash_set($count ? 'Fresh suggestions are ready.' : 'No new suggestions found. Try adding a brand on your Profile.');
        scout_redirect('suggestions');
    }

    if ($action === 'decide') {
        $decision = (string) ($_POST['decision'] ?? '');
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if (in_array($decision, ['yes', 'no'], true)) {
            $learned = suggestion_decide((int) ($_POST['suggestion_id'] ?? 0), $decision, $reason);
            if ($learned !== null) {
                flash_set($decision === 'yes' ? 'Saved to Liked.' : ('Saved the no.' . ($learned !== '' ? ' Learned: ' . $learned : '')));
            }
        }
        scout_redirect('suggestions');
    }

    if ($action === 'unlike') {
        suggestion_unlike((int) ($_POST['suggestion_id'] ?? 0));
        flash_set('Removed from Liked.');
        scout_redirect('liked');
    }

    if ($action === 'never_brand') {
        brand_never_show((string) ($_POST['brand'] ?? ''));
        flash_set('That brand will stay hidden.');
        scout_redirect('profile');
    }

    if ($action === 'allow_brand') {
        brand_allow((string) ($_POST['brand'] ?? ''));
        flash_set('That brand can appear again.');
        scout_redirect('profile');
    }

    if ($action === 'check_shops') {
        $report = watch_run_batch(6, 30);
        $bits = [];
        foreach ($report as $row) {
            $bits[] = $row['shop'] . ': ' . $row['status'];
        }
        flash_set($bits ? implode(' · ', $bits) : 'No shops to check yet. Add brands on your Profile.');
        scout_redirect('sales');
    }
}

if ($page === 'setup') {
    if (profile_is_ready()) {
        scout_redirect('profile');
    }
    render_header('Setup', 'setup');
    render_flash();
    echo '<section class="panel"><h1>Your brief</h1><p>Start with brands you already wear and the kinds of clothes you like. You can change any of this later on your Profile.</p>';
    render_brief_form(profile_get(), 'Save brief');
    echo '</section>';
    render_footer();
    exit;
}

if ($page === 'suggestions') {
    $pending = suggestions_pending();
    render_header('Suggestions', 'suggestions');
    render_flash();
    echo '<section class="panel"><div class="row"><div><h1>Suggestions</h1><p>Yes saves an item to Liked. Yes and no also help the scout learn your taste, and a reason with a no helps more.</p></div>';
    echo '<form method="post" class="stack" data-busy="Finding suggestions… this can take a minute"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="generate">';
    if (claude_available()) {
        echo '<label class="check"><input type="checkbox" name="wide" value="1" checked> Search the wider web</label>';
    }
    echo '<button type="submit">Get suggestions</button></form></div>';
    render_note_form();
    echo '</section>';
    if (!$pending) {
        echo '<p class="empty">No open suggestions. Get a batch to see what the scout finds for you.</p>';
    } else {
        echo '<div class="grid">';
        foreach ($pending as $item) {
            $extra = '<form method="post" class="decide" data-busy="Saving…"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="decide"><input type="hidden" name="suggestion_id" value="' . h((string) $item['id']) . '">';
            $extra .= '<button name="decision" value="yes" type="submit">Yes</button>';
            $extra .= '<button class="secondary no-toggle" type="button">No</button>';
            $extra .= '<div class="no-box" hidden><label>Why not? (optional) <input name="reason" placeholder="Too boxy, wrong colour, too dressy"></label><button name="decision" value="no" type="submit">Save no</button></div></form>';
            render_product_card($item, $extra);
        }
        echo '</div>';
    }
    render_footer();
    exit;
}

if ($page === 'liked') {
    $liked = suggestions_liked();
    render_header('Liked', 'liked');
    render_flash();
    echo '<section class="panel"><h1>Liked</h1><p>Things you liked and might buy. Prices refresh with the weekly check.</p></section>';
    if (!$liked) {
        echo '<p class="empty">Nothing here yet. Say yes to a suggestion and it will be kept here.</p>';
    } else {
        echo '<div class="grid">';
        foreach ($liked as $item) {
            $extra = '<form method="post" class="decide single"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="unlike"><input type="hidden" name="suggestion_id" value="' . (int) $item['id'] . '"><button class="secondary" type="submit">Remove</button></form>';
            render_product_card($item, $extra);
        }
        echo '</div>';
    }
    render_footer();
    exit;
}

if ($page === 'sales') {
    $sales = products_on_sale();
    $report = watch_last_report();
    render_header('Sales', 'sales');
    render_flash();
    echo '<section class="panel"><div class="row"><div><h1>Sales</h1><p>A weekly check looks for reductions. You can also run a small check now.</p></div>';
    echo '<form method="post" data-busy="Checking shops…"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="check_shops"><button type="submit">Check shops now</button></form></div>';
    if ($report) {
        echo '<ul class="report">';
        foreach ($report as $row) {
            echo '<li>' . h(($row['shop'] ?? 'Shop') . ': ' . ($row['status'] ?? '')) . '</li>';
        }
        echo '</ul>';
    }
    echo '</section>';
    if (!$sales) {
        echo '<p class="empty">No sale matches stored yet. Check shops to look for reductions.</p>';
    } else {
        echo '<div class="grid">';
        foreach ($sales as $item) {
            render_product_card($item);
        }
        echo '</div>';
    }
    render_footer();
    exit;
}

if ($page === 'profile') {
    $profile = profile_get();
    render_header('Profile', 'profile');
    render_flash();
    echo '<section class="panel"><h1>Your profile</h1>';
    render_profile_update_form();
    $style = style_get();
    if (!empty($style['summary'])) {
        echo '<p class="summary">' . h($style['summary']) . '</p>';
    } elseif (claude_available()) {
        echo '<p class="reason">Claude will read your brief the next time you ask for suggestions.</p>';
    }
    echo '<dl class="brief">';
    foreach (profile_labels() as $key => $label) {
        $value = (string) $profile[$key];
        if (isset(PROFILE_LIST_FIELDS[$key])) {
            $value = implode(', ', split_list($value));
        }
        echo '<div><dt>' . h($label) . '</dt><dd>' . h($value !== '' ? $value : '—') . '</dd></div>';
    }
    echo '</dl>';
    if (!claude_available()) {
        echo '<details class="brief-edit"><summary>Edit these details directly</summary>';
        render_brief_form($profile, 'Save profile');
        echo '</details>';
    }
    echo '</section>';

    $notes = notes_all();
    if ($notes) {
        echo '<section class="panel"><h2>Your updates</h2><ul class="list">';
        foreach ($notes as $note) {
            echo '<li><strong>' . h($note['body']) . '</strong> <span class="reason">' . h(date('j M', (int) strtotime((string) $note['created_at']))) . '</span>';
            echo '<form method="post" class="inline"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="delete_note"><input type="hidden" name="note_id" value="' . (int) $note['id'] . '"><button class="secondary" type="submit">Undo</button></form>';
            if (!empty($note['interpretation'])) {
                echo '<br><span class="reason">' . h($note['interpretation']) . '</span>';
            }
            echo '</li>';
        }
        echo '</ul></section>';
    }

    $knownBrands = array_map(fn($b) => mb_strtolower($b['name']), brands_all());
    $explore = array_filter($style['nearby_brands'] ?? [], fn($n) => !in_array(mb_strtolower($n['brand']), $knownBrands, true));
    if ($explore) {
        echo '<section class="panel"><h2>Brands to explore</h2><ul class="list">';
        foreach ($explore as $near) {
            $nearUrl = safe_link($near['url'] ?? '');
            echo '<li><strong>' . ($nearUrl ? '<a href="' . h($nearUrl) . '" target="_blank" rel="noopener noreferrer">' . h($near['brand']) . '</a>' : h($near['brand'])) . '</strong> ' . h($near['why'] ?? '') . '</li>';
        }
        echo '</ul></section>';
    }

    echo '<section class="panel"><h2>Brands</h2><ul class="list">';
    foreach (brands_all() as $brand) {
        echo '<li><strong>' . h($brand['name']) . '</strong> ';
        echo safe_link($brand['shop_url']) ? '<a href="' . h(safe_link($brand['shop_url'])) . '" target="_blank" rel="noopener noreferrer">shop</a>' : 'shop not resolved yet';
        if (!empty($brand['never_show'])) {
            echo ' · hidden<form method="post" class="inline"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="allow_brand"><input type="hidden" name="brand" value="' . h($brand['name']) . '"><button class="secondary" type="submit">Show again</button></form>';
        } else {
            echo '<form method="post" class="inline"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="never_brand"><input type="hidden" name="brand" value="' . h($brand['name']) . '"><button class="secondary" type="submit">Never show</button></form>';
        }
        echo '</li>';
    }
    echo '</ul></section>';

    $prefs = preference_all_effective();
    $likes = array_slice(array_filter($prefs, fn($p) => $p['score'] >= 0.2), 0, 16);
    $cooled = array_slice(array_reverse(array_filter($prefs, fn($p) => $p['score'] <= -0.2)), 0, 16);
    echo '<section class="panel"><h2>Preference memory</h2><p>Scores fade over time. A past no loses force, so the scout keeps trying.</p><div class="split">';
    foreach (['Leaning towards' => $likes, 'Cooled for now' => $cooled] as $heading => $group) {
        echo '<div><h3>' . h($heading) . '</h3><ul class="list">';
        foreach ($group as $pref) {
            echo '<li>' . h(str_replace(':', ': ', $pref['tag'])) . ' · ' . h(number_format((float) $pref['score'], 1)) . '</li>';
        }
        echo $group ? '</ul></div>' : '<li>Nothing yet</li></ul></div>';
    }
    echo '</div></section>';

    $history = array_filter(feedback_history(30), fn($f) => $f['decision'] === 'no' && !empty($f['reason']));
    if ($history) {
        echo '<section class="panel"><h2>Recent nos</h2><ul class="list">';
        foreach (array_slice($history, 0, 10) as $f) {
            echo '<li><strong>' . h($f['item'] ?? 'Item') . '</strong>: ' . h($f['reason'] ?? '');
            if (!empty($f['learned'])) {
                echo '<br><span class="reason">' . h($f['learned']) . '</span>';
            }
            echo '</li>';
        }
        echo '</ul></section>';
    }

    $wardrobe = wardrobe_summary();
    if ($wardrobe) {
        echo '<section class="panel"><h2>Your wardrobe history</h2><p>' . h($wardrobe['summary'] ?? '') . '</p><dl class="brief">';
        foreach (['sizes' => 'Sizes', 'spending' => 'Spending', 'returns' => 'Returns'] as $key => $label) {
            if (!empty($wardrobe[$key])) {
                echo '<div><dt>' . h($label) . '</dt><dd>' . h($wardrobe[$key]) . '</dd></div>';
            }
        }
        echo '</dl>';
        $items = db()->query("SELECT * FROM wardrobe WHERE status != 'returned' ORDER BY bought_on DESC")->fetchAll();
        echo '<details><summary>' . count($items) . ' items from your order history</summary><ul class="list">';
        foreach ($items as $item) {
            $label = trim(($item['brand'] ?: $item['retailer']) . ' · ' . $item['item']);
            $meta = implode(' · ', array_filter([date('M Y', (int) strtotime((string) $item['bought_on'])), $item['colour'], $item['size'], $item['price'] ? money((float) $item['price']) : '', $item['status'] === 'unsure' ? 'unconfirmed' : '']));
            echo '<li>' . h($label) . ' <span class="reason">' . h($meta) . '</span></li>';
        }
        echo '</ul></details></section>';
    }

    $saved = liked_links_recent();
    if ($saved) {
        echo '<section class="panel"><h2>Saved links</h2><ul class="list">';
        foreach ($saved as $link) {
            echo '<li><a href="' . h(safe_link($link['url'])) . '" target="_blank" rel="noopener noreferrer">' . h($link['title'] ?: $link['url']) . '</a></li>';
        }
        echo '</ul></section>';
    }
    render_footer();
    exit;
}

scout_redirect('suggestions');
