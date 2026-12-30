<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

if (isset($_GET['api'])) {
    api_handle((string) $_GET['api']);
}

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
        $jobId = suggestion_job_queue(!empty($_POST['wide']));
        if ($jobId === null || suggestion_job_spawn($jobId)) {
            scout_redirect('suggestions');
        }
        // No separate process available: answer the browser, then keep working here.
        ignore_user_abort(true);
        session_write_close();
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Location: ' . scout_url('suggestions'), true, 303);
        header('Content-Length: 0');
        header('Connection: close');
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            flush();
        }
        suggestion_job_run($jobId);
        exit;
    }

    if ($action === 'decide') {
        $decision = (string) ($_POST['decision'] ?? '');
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if (in_array($decision, ['yes', 'good', 'no'], true)) {
            $reason = $decision === 'no' ? $reason : '';
            $learned = isset($_POST['product_id'])
                ? product_decide((int) $_POST['product_id'], $decision, $reason)
                : suggestion_decide((int) ($_POST['suggestion_id'] ?? 0), $decision, $reason);
            if ($learned !== null) {
                flash_set(match ($decision) {
                    'yes' => 'Saved to your Shortlist.',
                    'good' => 'Noted as a good pick.',
                    default => 'Noted that it is not for you.' . ($learned !== '' ? ' Learned: ' . $learned
                        : ($reason !== '' ? ' I could not work out what to learn from that reason. You can correct it on the Feedback page.' : '')),
                });
                tweaks_maybe_review();
            }
        }
        scout_redirect($page === 'sales' ? 'sales' : 'suggestions');
    }

    if ($action === 'undo_feedback') {
        flash_set(feedback_undo((int) ($_POST['feedback_id'] ?? 0)) ? 'Response undone.' : 'That response is no longer there.');
        scout_redirect('feedback');
    }

    if ($action === 'correct_feedback') {
        @set_time_limit(90);
        $learned = feedback_correct((int) ($_POST['feedback_id'] ?? 0), (string) ($_POST['decision'] ?? ''), (string) ($_POST['reason'] ?? ''));
        flash_set($learned === null ? 'That response could not be changed.' : 'Response updated.' . ($learned !== '' ? ' Learned: ' . $learned : ''));
        scout_redirect('feedback');
    }

    if ($action === 'review_feedback') {
        tweaks_maybe_review(true);
        scout_redirect('feedback');
    }

    if ($action === 'tweak') {
        flash_set(tweak_decide((int) ($_POST['tweak_id'] ?? 0), ($_POST['choice'] ?? '') === 'apply'));
        scout_redirect('feedback');
    }

    if ($action === 'unlike') {
        suggestion_unlike((int) ($_POST['suggestion_id'] ?? 0));
        flash_set('Removed from your Shortlist.');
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

    if ($action === 'check_prices') {
        @set_time_limit(90);
        $updated = watch_recheck_saved(20, 3600);
        $drops = shortlist_new_drops();
        flash_set($drops ? ($drops === 1 ? 'One item has come down.' : $drops . ' items have come down.')
            : ($updated ? 'Prices checked. No new reductions.' : 'No prices were updated. They may have been checked in the last hour, or the shops could not be read.'));
        scout_redirect('liked');
    }

    if ($action === 'save_alert') {
        flash_set(alert_save((string) ($_POST['alert_email'] ?? '')));
        scout_redirect('liked');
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

if ($page === 'status') {
    session_write_close();
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(suggestions_status());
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
    echo '<section class="panel"><div class="row"><div><h1>Suggestions</h1><p>Save to buy adds an item to your Shortlist. Good pick means the scout was on track. Every answer helps it learn your taste.</p></div>';
    if ($searching) {
        echo '<div class="stack searching" role="status"><p>Finding suggestions in the background. You can use the rest of the scout while it works.</p>';
        echo '<a class="shop-link" href="' . h(scout_url('suggestions')) . '" hidden data-show-new>Show new suggestions</a></div></div>';
    } else {
        echo '<form method="post" class="stack" data-busy="Starting…"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="generate">';
        if (claude_available()) {
            echo '<label class="check"><input type="checkbox" name="wide" value="1" checked> Search the wider web</label>';
        }
        echo '<button type="submit">Get suggestions</button></form></div>';
    }
    render_note_form();
    echo '</section>';
    if (!$pending) {
        if (!$searching) {
            echo '<p class="empty">No open suggestions. Get a batch to see what the scout finds for you.</p>';
        }
    } else {
        echo '<div class="grid">';
        foreach ($pending as $item) {
            render_product_card($item, decision_form('suggestion_id', (int) $item['id']));
        }
        echo '</div>';
    }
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
            render_product_card($item, decision_form('product_id', (int) $item['id']));
        }
        echo '</div>';
    }
    render_footer();
    exit;
}

if ($page === 'feedback') {
    $filter = (string) ($_GET['show'] ?? '');
    $filter = isset(FEEDBACK_LABELS[$filter]) ? $filter : null;
    render_header('Feedback', 'feedback');
    render_flash();
    render_tweaks();

    $rows = feedback_all($filter);
    echo '<section class="panel"><h2>Your responses</h2><p class="filters">';
    foreach (['' => 'All'] + FEEDBACK_LABELS as $key => $label) {
        $href = scout_url('feedback') . ($key !== '' ? '&show=' . $key : '');
        echo '<a href="' . h($href) . '"' . ((string) $filter === $key ? ' class="active" aria-current="true"' : '') . '>' . h($label) . '</a>';
    }
    echo '</p>';
    if (!$rows) {
        echo '<p class="reason">No responses yet.</p>';
    } else {
        echo '<table class="feedback-table"><thead><tr><th>Item</th><th>Response</th><th>What changed</th><th><span class="sr-only">Actions</span></th></tr></thead><tbody>';
        foreach ($rows as $row) {
            render_feedback_row($row);
        }
        echo '</tbody></table>';
    }
    echo '</section>';

    $prefs = preference_all_effective();
    echo '<section class="panel"><details><summary>All ' . count($prefs) . ' preference scores</summary><ul class="list scores">';
    foreach ($prefs as $pref) {
        echo '<li>' . h(str_replace(':', ': ', $pref['tag'])) . ' · ' . h(number_format((float) $pref['score'], 1)) . '</li>';
    }
    echo '</ul></details>';
    $failures = json_decode((string) setting_get('job_failures', '[]'), true) ?: [];
    if ($failures) {
        echo '<details><summary>Recent errors</summary><ul class="list">';
        foreach ($failures as $failure) {
            echo '<li>' . h(date('j M H:i', (int) strtotime((string) $failure['at'])) . ' · ' . $failure['job']) . ' <span class="reason">' . h($failure['detail']) . '</span></li>';
        }
        echo '</ul></details>';
    }
    echo '</section>';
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

    $explore = discover_queue();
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

    render_footer();
    exit;
}

scout_redirect('suggestions');
