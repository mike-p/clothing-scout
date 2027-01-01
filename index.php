<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

if (isset($_GET['api'])) {
    api_handle((string) $_GET['api']);
}

$page = scout_page();

// Old ?page= links, such as bookmarks, move to the readable address.
if (isset($_GET['page'], SCOUT_PAGES[$page]) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $query = array_diff_key($_GET, ['page' => 1]);
    header('Location: ' . scout_url($page) . ($query ? '?' . http_build_query($query) : ''), true, 301);
    exit;
}

auth_start();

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

    // Everything else is shared with the app. Here it only needs a page to go back to.
    $back = [
        'add_note' => $page === 'profile' ? 'profile' : 'suggestions',
        'delete_note' => 'profile',
        'generate' => 'suggestions',
        'decide' => $page === 'sales' ? 'sales' : 'suggestions',
        'undo_feedback' => 'feedback',
        'correct_feedback' => 'feedback',
        'review_feedback' => 'feedback',
        'tweak' => 'feedback',
        'unlike' => 'liked',
        'never_brand' => 'profile',
        'allow_brand' => 'profile',
        'check_prices' => 'liked',
        'save_alert' => 'liked',
        'check_shops' => 'sales',
        'more_sales' => 'sales',
        'clear_errors' => 'profile',
    ][$action] ?? null;
    if ($back !== null) {
        $fields = ['type' => $action === 'add_note' ? 'note' : $action, 'apply' => ($_POST['choice'] ?? '') === 'apply', 'email' => $_POST['alert_email'] ?? ''] + $_POST;
        $answered = false;
        // Actions on a part of Profile go back to that part.
        $tab = ['delete_note' => 'updates', 'never_brand' => 'brands', 'allow_brand' => 'brands', 'clear_errors' => 'errors'][$action] ?? '';
        // Correcting or undoing a response keeps the same place in the list.
        $target = in_array($action, ['correct_feedback', 'undo_feedback'], true)
            ? feedback_url($_GET) . '#responses' : scout_url($back) . ($tab === '' ? '' : '?tab=' . $tab);
        try {
            $message = action_run($fields, function () use ($target, &$answered): void {
                $answered = true;
                // Answer the browser, then keep working here.
                ignore_user_abort(true);
                session_write_close();
                while (ob_get_level() > 0) {
                    ob_end_clean();
                }
                header('Location: ' . $target, true, 303);
                header('Content-Length: 0');
                header('Connection: close');
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                } else {
                    flush();
                }
            });
        } catch (InvalidArgumentException) {
            $message = 'That could not be done.';
        }
        if ($answered) {
            exit;
        }
        // The page itself shows that a search is under way.
        if ($action !== 'generate') {
            flash_set($message);
        }
        header('Location: ' . $target);
        exit;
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

if ($page === 'status') {
    session_write_close();
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(suggestions_status() + ['errors' => errors_new_count()]);
    exit;
}

if ($page === 'suggestions') {
    $searching = suggestion_job_active();
    $latest = suggestions_latest_id();
    $pending = suggestions_pending();
    suggestions_mark_seen($latest);
    $outcome = $searching ? '' : suggestion_job_take_message();
    render_header('Suggestions', 'suggestions');
    render_flash();
    if ($outcome !== '') {
        echo '<p class="flash">' . h($outcome) . '</p>';
    }
    echo '<section class="panel"><div class="row tight"><div><h1>Suggestions</h1><p>' . ($pending ? count($pending) . ' to look at. Every answer helps the scout learn.' : 'Get a batch to see what the scout finds for you.') . '</p><a class="note-link" href="#scout-note">Give the scout feedback</a></div>';
    if ($searching) {
        echo '<div class="stack searching" role="status"><p>Finding suggestions in the background. You can use the rest of the scout while it works.</p>';
        echo '<a class="shop-link" href="' . h(scout_url('suggestions')) . '" hidden data-show-new>Show new suggestions</a></div></div>';
    } else {
        echo '<form method="post" class="stack" data-busy="Starting…"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="generate"><input type="hidden" name="wide" value="1">';
        echo '<button type="submit">' . ($pending ? 'Get more' : 'Get suggestions') . '</button></form></div>';
    }
    echo '</section>';
    if ($pending) {
        echo '<div class="grid">';
        foreach ($pending as $item) {
            render_product_card($item, decision_form('suggestion_id', (int) $item['id']));
        }
        echo '</div>';
    }
    echo '<section class="panel">';
    render_note_form();
    echo '</section>';
    render_footer();
    exit;
}

if ($page === 'liked') {
    $liked = suggestions_liked();
    shortlist_mark_seen();
    render_header('Shortlist', 'liked');
    render_flash();
    echo '<section class="panel"><div class="row"><div><h1>Shortlist</h1><p>Things you might buy. The weekly check refreshes prices and flags anything that has come down since you saved it.</p></div>';
    if ($liked) {
        echo '<form method="post" data-busy="Checking prices…"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="check_prices"><button class="secondary" type="submit">Check prices now</button></form>';
    }
    echo '</div><form method="post" class="note-form" data-busy="Saving…"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="save_alert">';
    echo '<input type="email" name="alert_email" aria-label="Email for price drops" placeholder="Email me when a price drops" value="' . h(alert_email()) . '">';
    echo '<button class="secondary" type="submit">Save</button></form></section>';
    if (!$liked) {
        echo '<p class="empty">Nothing here yet. Choose Save to buy on Suggestions or Sales and it will be kept here.</p>';
    } else {
        echo '<div class="grid">';
        foreach ($liked as $item) {
            $extra = '<form method="post" class="decide single" data-busy="Removing…"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="unlike"><input type="hidden" name="suggestion_id" value="' . (int) $item['id'] . '"><button class="secondary" type="submit">Remove</button></form>';
            render_product_card($item, $extra);
        }
        echo '</div>';
    }
    render_footer();
    exit;
}

if ($page === 'sales') {
    $set = sales_set();
    $sales = $set['items'];
    $report = watch_last_report();
    render_header('Sales', 'sales');
    render_flash();
    echo '<section class="panel"><div class="row"><div><h1>Sales</h1><p>' . h($sales
        ? (count($sales) < $set['size'] ? count($sales) . ' left of ' . $set['size'] : count($sales) . ' picked for you') . ', from ' . $set['total'] . ' sale items that match your profile. A fresh set each day.'
        : 'A weekly check looks for reductions. You can also run a small check now.') . '</p></div>';
    echo '<form method="post" data-busy="Checking shops…"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="check_shops"><button type="submit">Check shops now</button></form></div>';
    if ($report) {
        echo '<ul class="report">';
        foreach ($report as $row) {
            echo '<li>' . h(($row['shop'] ?? 'Shop') . ': ' . ($row['status'] ?? '')) . '</li>';
        }
        echo '</ul>';
    }
    echo '</section>';
    if (!$sales && !$set['more']) {
        echo '<p class="empty">No sale matches stored yet. Check shops to look for reductions.</p>';
    } else {
        echo '<div class="grid">';
        foreach ($sales as $item) {
            render_product_card($item, decision_form('product_id', (int) $item['id']));
        }
        echo '</div>';
        if ($set['more']) {
            echo '<section class="panel"><h2>' . ($sales ? 'That&rsquo;s today&rsquo;s set' : 'All done for today') . '</h2><p>' . h($set['more'] . ' more sale item' . ($set['more'] === 1 ? ' matches' : 's match') . ' your profile. There is a fresh set tomorrow, or you can see more now.') . '</p>';
            echo '<form method="post"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="more_sales"><button type="submit" class="secondary">Show ' . min(SALES_SET_SIZE, $set['more']) . ($sales ? ' different ones' : ' more') . '</button></form></section>';
        }
    }
    render_footer();
    exit;
}

if ($page === 'shops') {
    render_header('Shops', 'shops');
    render_flash();
    render_shop_directory(shop_directory());
    render_footer();
    exit;
}

if ($page === 'feedback') {
    $filter = (string) ($_GET['show'] ?? '');
    $filter = isset(FEEDBACK_LABELS[$filter]) ? $filter : null;
    render_header('Feedback', 'feedback');
    render_flash();
    render_profile_tabs('feedback');
    render_tweaks();

    $older = !empty($_GET['older']);
    $list = feedback_page(feedback_all($filter), (int) ($_GET['p'] ?? 1), $older);
    $rows = $list['rows'];
    $here = ['show' => $filter, 'older' => $older];
    echo '<section class="panel" id="responses"><h2>Your responses</h2><p class="filters">';
    foreach (['' => 'All'] + FEEDBACK_LABELS as $key => $label) {
        $href = feedback_url(['show' => $key]) . '#responses';
        echo '<a href="' . h($href) . '"' . ((string) $filter === $key ? ' class="active" aria-current="true"' : '') . '>' . h($label) . '</a>';
    }
    echo '</p>';
    if (!$rows) {
        echo '<p class="reason">' . ($list['hidden'] ? 'No responses in the last ' . FEEDBACK_RECENT_DAYS . ' days.' : 'No responses yet.') . '</p>';
    } else {
        echo '<table class="feedback-table"><thead><tr><th>Item</th><th>Response</th><th>What changed</th><th><span class="sr-only">Actions</span></th></tr></thead><tbody>';
        foreach ($rows as $row) {
            render_feedback_row($row);
        }
        echo '</tbody></table>';
    }
    render_feedback_pager($list, $here);
    echo '</section>';

    render_footer();
    exit;
}

if ($page === 'profile') {
    $tab = (string) ($_GET['tab'] ?? '');
    $tab = in_array($tab, ['brands', 'updates', 'scores', 'wardrobe', 'errors'], true) ? $tab : '';
    if ($tab === 'errors') {
        errors_mark_seen();
    }
    render_header('Profile', $tab === 'errors' ? 'errors' : 'profile');
    render_flash();
    render_profile_tabs($tab);
    if ($tab === '') {
    $profile = profile_get();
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
    echo '<p><a class="shop-link" href="' . h(scout_url('logout')) . '">Log out</a></p>';
    }

    if ($tab === 'updates') {
    $notes = notes_all();
    if (!$notes) {
        echo '<p class="empty">No updates yet. Add one on Your profile.</p>';
    } else {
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
    }

    if ($tab === 'brands') {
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
    }

    if ($tab === 'scores') {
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
    echo '</div><details><summary>All ' . count($prefs) . ' preference scores</summary><ul class="list scores">';
    foreach ($prefs as $pref) {
        echo '<li>' . h(str_replace(':', ': ', $pref['tag'])) . ' · ' . h(number_format((float) $pref['score'], 1)) . '</li>';
    }
    echo '</ul></details></section>';
    }

    if ($tab === 'wardrobe') {
    $wardrobe = wardrobe_summary();
    if (!$wardrobe) {
        echo '<p class="empty">No order history yet.</p>';
    } else {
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
    }

    if ($tab === 'errors') {
        echo '<section class="panel">';
        render_errors(errors_recent(), true);
        echo '</section>';
    }

    render_footer();
    exit;
}

scout_redirect('suggestions');
