<?php

declare(strict_types=1);

// Quick checks for the scout's core rules. Uses a throwaway database and never calls Claude.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$dir = sys_get_temp_dir() . '/clothing-scout-check-' . bin2hex(random_bytes(4));
mkdir($dir);
register_shutdown_function(function () use ($dir) {
    array_map('unlink', glob($dir . '/*') ?: []);
    @rmdir($dir);
});
define('SCOUT_TEST_CONFIG', ['db_path' => $dir . '/check.sqlite', 'anthropic_api_key' => '']);
require dirname(__DIR__) . '/includes/bootstrap.php';

$failures = 0;
$count = 0;
function check(string $name, mixed $actual, mixed $expected): void
{
    global $failures, $count;
    $count++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL {$name}\n  expected " . json_encode($expected) . "\n  got      " . json_encode($actual) . "\n";
    }
}
$near = fn(float $value) => round($value, 1);

profile_store(['brands' => 'Folk', 'clothing_types' => 'Overshirts', 'sizes' => 'Top M, Large in Japanese brands, Medium 33 or 34, collar 16, chest 40']);
setting_set('style_json', json_encode(['department' => 'menswear', 'summary' => 'Test']));
brand_upsert('Folk');

// Sizes
$sizes = sizes_mine();
check('top sizes', $sizes['top'], ['m', 'l']);
check('waist sizes', $sizes['bottom'], [33.0, 34.0]);
check('letter waist', $sizes['bottom_letter'], ['m']);
check('collar', $sizes['collar'], [16.0]);
check('chest', $sizes['chest'], [40.0]);
check('size range', sizes_parse_profile('waist 32-34')['bottom'], [32.0, 33.0, 34.0]);
check('in stock', size_fit(['title' => 'Overshirt', 'sizes' => ['M' => true]]), true);
check('sold out', size_fit(['title' => 'Overshirt', 'sizes' => ['M' => false, 'S' => true]]), false);
check('unknown size', size_fit(['title' => 'Trainers', 'sizes' => ['9' => true]]), null);
check('waist stock', size_fit(['title' => 'Jeans', 'sizes' => ['W33 L32' => true]]), true);
check('collar stock', size_fit(['title' => 'Shirt', 'sizes' => ['15' => true, '16' => false]]), false);

// Prices
check('default limits', price_limits(), PRICE_LIMITS);
check('shirt over limit', price_fits(['title' => 'Shirt', 'price' => 210]), false);
check('jacket under limit', price_fits(['title' => 'Waxed Jacket', 'price' => 280]), true);
check('overshirt is not a jacket', price_fits(['title' => 'Overshirt', 'product_type' => 'Light Jacket', 'price' => 210]), false);
check('unknown price', price_fits(['title' => 'Shirt']), true);
check('easy price', price_score(['title' => 'Shirt', 'price' => 100]), 0.0);
check('single limit', price_limits_parse('250')['jacket']['most'], 250.0);
check('jacket only', price_limits_text(price_limits_parse('£350 for jackets')), 'Up to £200 for most clothes, up to £350 for jackets and coats');
check('no limit given', price_limits_parse('cheap'), null);
$undo = note_apply_profile(['add' => [], 'remove' => [], 'set' => ['price_limits' => price_limits_text(price_limits_parse('£150 for most clothes, £300 for jackets'))], 'style' => []], []);
check('profile limit applies', price_fits(['title' => 'Shirt', 'price' => 160]), false);
note_undo_profile($undo);
check('undo restores limit', price_limits(), PRICE_LIMITS);

// Colours and styles
$navy = ['title' => 'Field Jacket - Navy', 'brand' => 'Folk'];
$olive = ['title' => 'Field Jacket - Olive', 'brand' => 'Folk'];
check('same style', catalog_style_key($navy), catalog_style_key($olive));
check('colourway', catalog_colourway($olive), 'Olive');
check('colour from link', catalog_colourway(['title' => 'Folke Overshirt', 'url' => 'https://shop.test/products/folke-overshirt-mahogany']), 'Mahogany');
check('same brand', suggestions_brand_key('A.P.C.'), suggestions_brand_key('APC'));
check('title from link', catalog_title_from_handle('navy-wool-overshirt'), 'Navy Wool Overshirt');
$untitled = catalog_products_from_listing(['url' => 'https://shop.test', 'name' => 'Test Shop'], 'https://shop.test/men', '<a href="/products/navy-wool-overshirt"><img src="/a.jpg" alt="">£120.00</a>');
check('listing falls back to the link title', $untitled[0]['title'] ?? '', 'Navy Wool Overshirt');

// Photos
$photo = fn(string $image) => catalog_parse_product_html('https://shop.test/products/shirt', '<meta property="og:image" content="https://shop.test/share.jpg"><script type="application/ld+json">{"@type":"Product","name":"Shirt","image":' . $image . '}</script>')['image_url'];
check('photo address, not its name', $photo('{"@type":"ImageObject","name":"Model wearing a shirt","url":"https://shop.test/a.jpg"}'), 'https://shop.test/a.jpg');
check('first of several photos', $photo('[{"@type":"ImageObject","name":"Front","contentUrl":"https://shop.test/b.jpg"}]'), 'https://shop.test/b.jpg');
check('description is not a photo', $photo('"Model wearing a shirt"'), 'https://shop.test/share.jpg');

// Traits
preference_bump('type:t-shirt', 0.1);
preference_bump('type:shirt', 0.1);
preference_bump('type:jacket', 0.1);
preference_bump('type:cardigan', 0.1);
$tags = product_tags(['title' => 'Zip Cardigan', 'product_type' => 'T-Shirts', 'colour' => 'navy', 'description' => 'Worn over a shirt, with a red trim, like a jacket.']);
sort($tags);
check('traits come from the item', $tags, ['colour:navy', 'type:cardigan']);
check('collection label ignored', in_array('type:outerwear-winter archive 26', product_tags(['title' => 'Norton Jacket', 'product_type' => 'Outerwear-Winter Archive 26', 'brand' => 'Oliver Spencer']), true), false);
check('collection label becomes the garment', in_array('type:jacket', product_tags(['title' => 'Norton Jacket', 'product_type' => 'Outerwear-Winter Archive 26']), true), true);
preference_bump('brand:universal works', 1);
check('shop is not a second brand', in_array('brand:universal works', product_tags(['title' => 'Wave Man', 'brand' => 'Flower Mountain', 'retailer' => 'Universal Works']), true), false);
$profile = profile_get();
$profile['notes'] = "Don't need another jacket for now.";
profile_store($profile);
preference_bump('type:jacket', 2);
check('paused jacket boost is held back', preference_paused(['title' => 'Fleece Jacket', 'product_type' => 'Outerwear'], 'type:jacket'), true);
check('overshirt is not paused as a shirt', preference_paused(['title' => 'Navy Overshirt'], 'type:shirt'), false);
check('t-shirt is not a shirt', in_array('type:shirt', product_tags(['title' => 'Plain T-shirt']), true), false);
check('short means cropped', tag_normalise('fit:short'), 'fit:cropped');
check('burnt orange is orange', tag_normalise('colour:orange (burnt)'), 'colour:orange');
check('tangerine is orange', catalog_guess_colour('Tangerine sweatshirt'), 'orange');
check('sweatshirt labels match', tag_normalise('type:japanese sweatshirt'), 'type:sweatshirt');
check('cable knit is one trait', tag_normalise('detail:cable knit'), 'detail:cable');
check('brand name is not a colour', in_array('colour:white', product_tags(['title' => 'Whitesville Sweatpants', 'brand' => 'Whitesville', 'colour' => 'navy']), true), false);
check('navy sweatpants stay navy', in_array('colour:navy', product_tags(['title' => 'Whitesville Sweatpants', 'brand' => 'Whitesville', 'colour' => 'navy']), true), true);
check('jpeg photo', claude_image_type("\xFF\xD8\xFF\xE0"), 'image/jpeg');
check('page is not a photo', claude_image_type('<html>'), '');
check('bobble hat is shown', catalog_fits_department(['title' => 'Navy Bobble Hat', 'product_type' => 'Bobble hat']), true);
check('hat without a bobble is left out', catalog_fits_department(['title' => 'SE10 Ribbed Wool', 'description' => 'A classic ribbed knit hat in lambswool.']), false);
check('beanie without a bobble is left out', catalog_fits_department(['title' => "Heimat 'Muetze' Expedition Hat", 'product_type' => 'Beanies', 'description' => 'The mother of all hats.']), false);
check('bobble in the description is enough', catalog_fits_department(['title' => 'Lambswool Hat', 'description' => 'Hand knit with a wool bobble.']), true);
check('women in the link are left out', catalog_fits_department(['title' => 'Crew Jumper', 'url' => 'https://shop.test/women/crew-jumper']), false);
check('model wearing size 10 is womenswear', catalog_fits_department(['title' => 'Crew Jumper', 'product_type' => 'Knitwear', 'description' => 'Model is 5\'9" and is wearing size 10. Dropped shoulder.']), false);
check('men\'s jumper stays', catalog_fits_department(['title' => 'Crew Jumper', 'product_type' => 'Knitwear', 'description' => 'Model is wearing size M.', 'sizes' => ['M' => true, 'L' => true]]), true);
check('women\'s size run is left out', catalog_fits_department(['title' => 'Wool Jumper', 'product_type' => 'Knitwear', 'sizes' => ['8' => true, '10' => true, '12' => true, '14' => true]]), false);
check('breadcrumb women is left out', catalog_looks_womenswear(['title' => 'Crew Jumper', 'category' => 'Home Women Knitwear']), true);

// Feedback
check('colour complaint', feedback_tags_from_reason(['title' => 'Navy Overshirt', 'brand' => 'Folk'], 'bad colour'), ['colour:navy']);
check('unclear complaint', feedback_tags_from_reason(['title' => 'Navy Overshirt', 'brand' => 'Folk'], 'hmm'), []);

$add = fn(string $slug, string $title, float $price = 100.0, array $extra = []) => catalog_upsert_product(null, $extra + [
    'url' => 'https://shop.test/products/' . $slug, 'title' => $title, 'brand' => 'Folk', 'price' => $price,
    'compare_at_price' => $price + 50, 'on_sale' => true, 'available' => true, 'image_url' => 'https://shop.test/a.jpg',
]);
$first = $add('field-jacket-navy', 'Field Jacket - Navy');
$add('field-jacket-olive', 'Field Jacket - Olive');
$add('dear-shirt', 'Dear Shirt', 400);
$add('gone-jumper', 'Gone Jumper', 80, ['sizes' => ['M' => false, 'S' => true]]);

$sales = products_on_sale();
check('one sale item', count($sales), 1);
check('other colour noted', count($sales[0]['other_colours'] ?? []), 1);
check('pool filters price and size', count(suggestions_candidate_pool()), 2);

product_decide($first, 'yes');
check('save raises score', $near(preference_effective('brand:folk')), 1.5);
check('saved to shortlist', count(suggestions_liked()), 1);
check('decided style leaves sales', count(products_on_sale()), 0);

catalog_upsert_product(null, ['url' => 'https://shop.test/products/field-jacket-navy', 'title' => 'Field Jacket - Navy', 'price' => 80.0]);
check('price drop flagged', shortlist_new_drops(), 1);
shortlist_mark_seen();
check('price drop seen', shortlist_new_drops(), 0);

catalog_upsert_product(null, ['url' => 'https://shop.test/products/field-jacket-navy', 'title' => 'Field Jacket - Navy', 'price' => 70.0]);
api_mark_seen('shortlist', 0);
check('app clears price drop badge', shortlist_new_drops(), 0);
db()->exec("UPDATE products SET last_seen_at = '2020-01-02T00:00:00+00:00'");
db()->exec("UPDATE products SET last_seen_at = '2020-01-03T00:00:00+00:00' WHERE id = " . (int) $first);
check('shortlist is rechecked before sales', array_map('intval', array_column(watch_recheck_due(1, 86400), 'id')), [(int) $first]);
check('sales are still rechecked', count(watch_recheck_due(20, 86400)) > 1, true);
db()->prepare('UPDATE products SET last_seen_at = ?')->execute([now_iso()]);

suggestions_mark_seen(0);
$newId = [];
foreach (['one', 'two'] as $slug) {
    db()->prepare("INSERT INTO suggestions(url, title, price, status, created_at) VALUES(?, 'Shirt', 50, 'pending', ?)")->execute(['https://shop.test/new-' . $slug, now_iso()]);
    $newId[] = (int) db()->lastInsertId();
}
api_mark_seen('suggestions', $newId[0]);
check('app clears only what it showed', suggestions_new_count(), 1);
api_mark_seen('suggestions', $newId[1]);
api_mark_seen('suggestions', $newId[0]);
check('app never brings a badge back', suggestions_new_count(), 0);
db()->exec("DELETE FROM suggestions WHERE url LIKE 'https://shop.test/new-%'");

$id = (int) feedback_all()[0]['id'];
feedback_correct($id, 'good', '');
check('correction replaces score', $near(preference_effective('brand:folk')), 0.9);
check('correction leaves shortlist', count(suggestions_liked()), 0);
feedback_undo($id);
check('undo restores score', $near(preference_effective('brand:folk')), 0.0);
check('undo returns item to sales', count(products_on_sale()), 1);
db()->exec("UPDATE products SET available = 0, check_status = 'gone' WHERE title LIKE 'Field Jacket%'");
$goneSale = products_on_sale();
check('gone sale stays listed', count($goneSale), 1);
check('gone sale is labelled', product_stock_note($goneSale[0]), 'This page is gone');
db()->exec("UPDATE products SET available = 1, check_status = '' WHERE title LIKE 'Field Jacket%'");

product_decide($first, 'no', 'hmm');
check('unclear reason flagged', feedback_all()[0]['unclear'], true);
check('unclear reason changes nothing', $near(preference_effective('brand:folk')), 0.0);

// A pass with no reason spares well-liked traits.
$passScore = fn(string $tag) => $near(preference_effective($tag));
preference_bump('type:jumper', 2.0);
preference_bump('colour:olive', 0.3);
$passed = ['url' => 'https://shop.test/pass', 'title' => 'Olive Jumper'];
record_feedback(null, $passed, 'no');
check('no reason keeps a liked trait', $passScore('type:jumper'), 2.0);
check('no reason marks down the rest', $passScore('colour:olive'), -0.1);
$passId = (int) feedback_all()[0]['id'];
feedback_correct($passId, 'yes', '');
feedback_correct($passId, 'no', '');
check('correcting to no judges without the old answer', [$passScore('type:jumper'), $passScore('colour:olive')], [2.0, -0.1]);
feedback_undo($passId);
check('undo leaves a spared trait alone', [$passScore('type:jumper'), $passScore('colour:olive')], [2.0, 0.3]);

tweak_add('scores', 'More Folk', 'Test', ['scores' => ['brand:folk' => 1.0]]);
tweak_decide(1, true);
tweak_decide(1, true);
check('tweak applies once', $near(preference_effective('brand:folk')), 1.0);

// New shops
$place = fn(string $name) => ['brand' => $name, 'url' => 'https://' . strtolower($name) . '.test', 'why' => ''];
setting_set('explore_tried', json_encode(['Folk', 'Shop', 'Heresy', 'Lost Label']));
discover_recover_lost();
check('lost shop with a known address is retried', array_column(discover_due(), 'brand'), ['Heresy']);
check('other lost shops can be suggested again', json_decode(setting_get('explore_tried'), true), ['Folk', 'Shop', 'Heresy']);
setting_set('explore_log', '[]');
discover_start($place('Alpha'));
check('a stopped search keeps the shop', discover_log()['brand:alpha']['retry_at'] !== null, true);
check('a failed shop waits first', discover_due(), []);
$log = discover_log();
$log['brand:alpha']['retry_at'] = '2020-01-01T00:00:00+00:00';
discover_log_save($log);
check('a failed shop comes back', array_column(discover_due(), 'brand'), ['Alpha']);
foreach ([2, 3, 4] as $try) {
    discover_start($place('Alpha'));
}
check('a shop is dropped after four tries', discover_log()['brand:alpha']['retry_at'], null);
discover_start($place('Beta'));
discover_finish('Beta', '3 items saved', false);
check('a shop that worked is not retried', discover_log()['brand:beta']['retry_at'], null);
check('blocked shop with a matching address is kept', shop_page_matches_brand(['ok' => false, 'status' => 403, 'url' => 'https://beta.test/', 'body' => ''], 'Beta'), true);

$item = fn(string $shop, string $brand, float $score, string $title = 'Wool Jumper') => ['url' => "https://{$shop}.test/products/" . strtolower($brand), 'title' => $title, 'brand' => $brand,
    'price' => 50.0, 'image_url' => 'x', 'score' => $score, 'sizes_json' => '{"M":true}'];
db()->prepare("INSERT INTO suggestions(url, title, status, created_at) VALUES('https://old.test/products/a', 'Shirt', 'no', ?)")->execute([now_iso()]);
$old = array_map(fn($n) => $item('old', 'Old' . $n, 5), range(1, 6));
$pool = array_merge($old, [$item('newa', 'Na', 3), $item('newa', 'Nb', 2.5), $item('newb', 'Brooch', 2.4, 'Mushroom Brooch'), $item('newc', 'Nc', 2)]);
$hosts = fn(array $rows) => array_map('suggestions_shop_host', $rows);
check('two places go to new shops', $hosts(suggestions_reserve_new_shops($old, $pool, 6)), ['old.test', 'old.test', 'old.test', 'old.test', 'newa.test', 'newc.test']);
check('new shops already picked are kept', $hosts(suggestions_reserve_new_shops([$pool[9], ...array_slice($old, 0, 5)], $pool, 6)), ['newc.test', 'old.test', 'old.test', 'old.test', 'old.test', 'newa.test']);
check('no new shops leaves the batch alone', suggestions_reserve_new_shops($old, $old, 6), $old);
db()->exec("DELETE FROM suggestions WHERE url LIKE 'https://old.test/%'");

// Another process saving between a read and a write must not block the write.
$other = new PDO('sqlite:' . $dir . '/check.sqlite');
foreach (['fetch', 'fetchColumn'] as $read) {
    $open = db()->query('SELECT COUNT(*) FROM products');
    $open->$read();
    $other->exec("INSERT OR REPLACE INTO settings(key, value) VALUES('other', '{$read}')");
    try {
        setting_set('lock_check', $read);
    } catch (PDOException $e) {
    }
    check("write after {$read} is not locked", setting_get('lock_check'), $read);
}
unset($other, $open);

// Background failures
setting_set('suggestion_job', json_encode(['id' => 'x', 'state' => 'running', 'started' => time() - 1000]));
check('stale search fails', suggestion_job()['state'], 'failed');
check('failure recorded', array_column(errors_recent(), 'detail'), ['Stopped without finishing while running.']);

// Error log
setting_set('errors_seen_at', '2020-01-01T00:00:00+00:00');
$secret = function (string $password) {
    throw new RuntimeException('Broken');
};
try {
    $secret('hunter2');
} catch (RuntimeException $e) {
    job_log_failure('test', job_error_detail($e), $e);
}
check('errors keep the path to the failure', count(errors_recent()[0]['trace']) > 0, true);
check('errors leave out private values', str_contains((string) file_get_contents(error_log_path()), 'hunter2'), false);
error_record('test', 'Only a warning', 'warning');
check('new failures are counted, warnings are not', errors_new_count(), 2);
errors_mark_seen();
check('opening the list clears the count', errors_new_count(), 0);
check('clear is an action', action_run(['type' => 'clear_errors']), 'Errors cleared.');
check('cleared errors leave the list', errors_recent(), []);
check('cleared errors stay in the file', str_contains((string) file_get_contents(error_log_path()), 'Only a warning'), true);
error_record('test', 'After clearing');
check('later errors are listed', array_column(errors_recent(), 'detail'), ['After clearing']);
check('times are shown in UK time', [date('j M H:i', strtotime('2026-12-31T23:36:00+00:00')), date('j M H:i', strtotime('2026-07-01T12:00:00+00:00'))], ['31 Dec 23:36', '1 Jul 13:00']);
$weekly = watch_weekly_run(['shops' => fn() => throw new RuntimeException('Down'), 'prices' => fn() => 3]);
check('weekly check carries on after a failure', [$weekly['ok'], $weekly['prices'], $weekly['failed']], [false, 3, ['shops']]);
check('weekly check failure needs attention', watch_weekly_status()['problem'], true);
setting_set('weekly_check', json_encode(['started' => time() - 9 * 86400, 'finished' => time() - 9 * 86400]));
check('overdue weekly check needs attention', watch_weekly_status()['problem'], true);

// Shops page
check('own-brand shop', shop_sells_many_brands(['Folk' => 90, 'Folk Clothing' => 5, 'Novesta' => 5], 'Folk'), false);
check('multi-brand shop', shop_sells_many_brands(['Folk' => 30, 'Orslow' => 30, 'Shop' => 5], 'Shop'), true);
db()->exec('DELETE FROM feedback; DELETE FROM suggestions; DELETE FROM price_history; DELETE FROM products; DELETE FROM shops');
$insert = db()->prepare("INSERT INTO products(url, title, brand, source, first_seen_at, last_seen_at) VALUES(?, 'Shirt', ?, 'nearby', '', '')");
$insert->execute(['https://www.followed.test/products/a', 'Followed']);
$insert->execute(['https://found.test/products/a', 'Found']);
$insert->execute(['https://shown.test/products/a', 'Shown']);
db()->exec("INSERT INTO shops(name, url, last_status, last_checked_at) VALUES('Followed', 'https://followed.test', 'checked 1 items', '2026-01-01'), ('Shut', 'https://shut.test', 'could not check (403)', '2026-01-01')");
db()->exec("INSERT INTO suggestions(url, title, status, created_at) VALUES('https://shown.test/products/a', 'Shirt', 'no', '')");
setting_set('explore_queue', json_encode([$place('Queued')]));
setting_set('explore_log', '[]');
discover_start($place('Waiting'));
check('shops are grouped', array_map(fn($shops) => array_column($shops, 'name'), shop_directory()),
    ['brands' => ['Followed'], 'unseen' => ['Found'], 'seen' => ['Shown'], 'next' => ['Queued'], 'trouble' => ['Shut', 'Waiting']]);

// Brands found at other shops
check('blocked shop is not read', [shop_not_read('https://www2.hm.com/en_gb/x'), shop_not_read('https://notuniqlo.com/')], [true, false]);
check('blocked shop is not visited', http_get('https://www.uniqlo.com/uk/en')['status'], 403);
check('brand names match', [stockist_brand_matches("BUZZ RICKSON'S", "Buzz Rickson's"), stockist_brand_matches('New Balance Numeric', 'New Balance'), stockist_brand_matches('HMS Shirts', 'H&M')], [true, true, false]);
brand_upsert('New Balance', 'note', 'https://www.newbalance.co.uk/');
$balanceShop = shop_upsert('New Balance', 'https://www.newbalance.co.uk/');
check('blocked shop is not checked', in_array($balanceShop, array_column(watch_shops(), 'id'), true), false);
foreach (['Folk', 'Orslow', 'Gramicci'] as $label) {
    catalog_upsert_product(null, ['url' => 'https://stockist.test/products/' . $label, 'title' => 'Shirt', 'brand' => $label, 'retailer' => 'Stockist', 'price' => 50, 'source' => 'nearby']);
}
check('stockist is due a look', array_column(stockist_due(), 'key'), ['newbalance|stockist.test']);
$shoe = fn(string $vendor, string $title, bool $in) => ['id' => $title, 'handle' => strtolower($title), 'title' => $title, 'vendor' => $vendor, 'product_type' => 'Trainers', 'variants' => [['price' => '90.00', 'available' => $in]]];
check('only the wanted brand is saved', stockist_save([$shoe('New Balance', 'One', true), $shoe('New Balance', 'Two', false), $shoe('Vans', 'Three', true)], stockist_shops()['stockist.test'], 'New Balance'), 1);
check('found elsewhere is shown', array_column(shop_directory()['elsewhere'], 'note', 'name'), ['New Balance' => 'Found at Stockist']);
setting_set('stockist_log', json_encode(['newbalance|stockist.test' => ['at' => time() - 3600, 'result' => 'none']]));
check('stockist is not asked again too soon', stockist_due(), []);

// Multi-brand shops that give their own name as the brand
$known = ['https://other.test/products/1' => 'Allevol', 'https://cafe.test/products/2' => 'Sugar Cane', 'https://cafe.test/products/3' => 'Soundman', 'https://cafe.test/products/4' => 'Chamula'];
foreach ($known as $url => $label) {
    catalog_upsert_product(null, ['url' => $url, 'title' => $label . ' Shirt', 'brand' => $label]);
}
$asCafe = fn(string $title, string $host = 'cafe.test') => ['url' => "https://{$host}/products/x", 'title' => $title, 'brand' => 'Cafe', 'retailer' => ''];
$credit = fn(string $title, string $host = 'cafe.test') => array_values(array_intersect_key(catalog_credit_makers([$asCafe($title, $host)], 'Cafe')[0], ['brand' => 1, 'retailer' => 1]));
check('maker read from the title', $credit('Allevol Loopwheel Sweatshirt'), ['Allevol', 'Cafe']);
check('unknown maker stays with the shop', $credit('Cushman Loopwheel Sweatshirt'), ['Cafe', '']);
check('only the start of a title counts', $credit('Sweatshirt for Allevol fans'), ['Cafe', '']);
check('part of a word does not count', $credit('Allevolution Sweatshirt'), ['Cafe', '']);
check('a collaboration stays with the shop', $credit('Allevol x Cafe Sweatshirt'), ['Cafe', '']);
check('a shop with one brand is left alone', $credit('Allevol Sweatshirt', 'single.test'), ['Cafe', '']);
brand_never_show('Cafe');
check('hiding a shop still hides what it sells', catalog_suits_me(['title' => 'Shirt', 'brand' => 'Allevol', 'retailer' => 'Cafe']), false);
brand_allow('Cafe');

// Phone app: the same pages and actions as the website
$extras = api_extras();
check('phone gets the shop groups', array_column($extras['shops'], 'key'), array_keys(shop_directory()));
check('phone gets every brand', count($extras['brands']), count(brands_all()));
check('phone gets the errors', count($extras['errors']), count(errors_recent()));
check('phone reply can be sent', json_encode($extras) !== false, true);
action_run(['type' => 'never_brand', 'brand' => 'Hidden Label']);
check('phone can hide a brand', brand_is_blocked('Hidden Label'), true);
action_run(['type' => 'allow_brand', 'brand' => 'Hidden Label']);
check('phone can show it again', brand_is_blocked('Hidden Label'), false);
db()->exec("INSERT INTO suggestions(url, title, brand, reason, status, created_at) VALUES('https://phone.test/products/a', 'Phone Shirt', 'Folk', 'Because', 'pending', '')");
$phoneId = (int) db()->lastInsertId();
action_run(['type' => 'decide', 'suggestion_id' => $phoneId, 'decision' => 'good']);
$response = feedback_all()[0];
action_run(['type' => 'correct_feedback', 'feedback_id' => $response['id'], 'decision' => 'yes']);
check('phone is told which responses are older', array_map(fn($days) => api_feedback(['created_at' => gmdate('c', time() - $days * 86400)] + $response)['older'], [29, 31]), [false, true]);
check('phone can correct a response', [feedback_find((int) $response['id'])['decision'], suggestions_liked()[0]['id'] ?? null], ['yes', $phoneId]);
action_run(['type' => 'undo_feedback', 'feedback_id' => $response['id']]);
check('phone can undo a response', [feedback_find((int) $response['id']), array_column(suggestions_pending(), 'id')], [null, [$phoneId]]);
// The shell around a job caps memory arenas and reports how a failed process ended.
$fake = $dir . '/fake-php';
file_put_contents($fake, "#!/bin/sh\necho \"arenas=\$MALLOC_ARENA_MAX\"\necho 'Out of memory \"quoted\"'\nexit 1\n");
chmod($fake, 0700);
$shellLog = $dir . '/shell.log';
exec('sh -c ' . escapeshellarg(job_worker_script()) . ' ' . implode(' ', array_map('escapeshellarg', ['sh', $fake, 'w', 'k', 'i', $dir . '/shell.out', 'suggestions', $shellLog])));
$entry = json_decode(trim((string) @file_get_contents($shellLog)), true);
check('job processes cap memory arenas', str_contains((string) @file_get_contents($dir . '/shell.out'), 'arenas=2'), true);
check('a failed job process says why', str_ends_with((string) ($entry['detail'] ?? ''), 'It last said: Out of memory quoted'), true);

job_save('suggestion_job', ['id' => 'x', 'state' => 'done', 'count' => 1, 'message' => 'Fresh']);
check('phone hears how a search ended', api_search_outcome()['message'], '1 new suggestion found.');
job_save('suggestion_job', ['id' => 'x', 'state' => 'running', 'started' => time()]);
job_step('opening product pages', ['suggestion_job', 'x']);
check('a search notes its step', suggestion_job()['step'], 'opening product pages');
check('a busy search is left alone', suggestion_job_active(), true);
job_save('suggestion_job', ['step_at' => time() - 151] + suggestion_job());
check('a quiet search is stopped', suggestion_job()['state'], 'failed');
check('the log names the step', str_contains(errors_recent()[0]['detail'], 'opening product pages'), true);
job_save('suggestion_job', ['id' => 'x', 'state' => 'running', 'started' => time()]);
check('no result while searching', api_search_outcome(), null);
job_save('suggestion_job', []);
check('undoing twice is harmless', action_run(['type' => 'undo_feedback', 'feedback_id' => $response['id']]), 'That response is no longer there.');

// The read-only debug view
$view = fn(string $key, string $method = 'GET') => debug_respond($method, $key);
$debugKey = str_repeat('k1', 24);
@unlink($dir . '/debug.key');
check('debug view is off without a key', $view('')[0], 404);
file_put_contents($dir . '/debug.key', 'short');
check('debug view ignores a short key', $view('short')[0], 404);
file_put_contents($dir . '/debug.key', $debugKey . "\n");
check('debug view is read only', $view($debugKey, 'POST')[0], 405);
job_save('suggestion_job', ['id' => 'q', 'state' => 'running', 'started' => time() - 9999, 'step' => 'fetching pages', 'step_at' => time() - 9999, 'text' => 'private words']);
error_record('suggestions', 'Failed for someone@example.com at https://shop.test/x?token=abc123 with sk-ant-abcdefghijkl');
errors_clear();
$before = [db()->query('SELECT key, value FROM settings ORDER BY key')->fetchAll(), file_get_contents(error_log_path())];
[$status, $report] = $view($debugKey);
$sent = json_encode($report, JSON_UNESCAPED_SLASHES);
check('debug view answers the right key', $status, 200);
check('debug view changes nothing', [db()->query('SELECT key, value FROM settings ORDER BY key')->fetchAll(), file_get_contents(error_log_path())], $before);
check('debug view shows cleared errors', [$report['errors'][0]['cleared'], str_starts_with($report['errors'][0]['detail'], 'Failed for [email]')], [true, true]);
check('debug view hides private text', array_filter(['someone@', 'abc123', 'sk-ant', 'private words', $debugKey], fn($word) => str_contains($sent, $word)), []);
check('debug view shows the steps', [$report['jobs']['suggestion_job']['state'], end($report['steps'])['step']], ['running', 'fetching pages']);
$codes = array_map(fn() => $view('wrong')[0], range(1, 10));
check('wrong keys are limited', [array_unique($codes), $view($debugKey)[0]], [[401], 429]);
unlink($dir . '/debug-failures');
job_save('suggestion_job', []);

// Shortlist says how old its stock information is
$stockUrl = 'https://stock.test/products/jumper';
$stockItem = ['url' => $stockUrl, 'title' => 'Stock Jumper', 'brand' => 'Folk', 'price' => 50.0, 'available' => true];
$stockId = catalog_upsert_product(null, $stockItem);
db()->prepare("INSERT INTO suggestions(product_id, url, title, brand, reason, status, created_at, decided_at) VALUES(?, ?, 'Stock Jumper', 'Folk', '', 'yes', '2026-12-30', '2026-12-30')")->execute([$stockId, $stockUrl]);
$stockNote = fn() => array_column(suggestions_liked(), 'reason', 'url')[$stockUrl];
$age = fn() => db()->exec("UPDATE products SET stock_checked_at = '2026-12-27T10:00:00+00:00' WHERE id = {$stockId}");
$today = 'Stock checked ' . date('j M');
check('stock date is shown', str_ends_with($stockNote(), $today), true);
$age();
check('old stock keeps its date', str_ends_with($stockNote(), 'Stock checked 27 Dec'), true);
catalog_upsert_product(null, ['available' => null] + $stockItem);
check('a price-only read is not a stock check', str_ends_with($stockNote(), 'Stock checked 27 Dec'), true);
catalog_upsert_product(null, ['sizes' => ['M' => true]] + $stockItem);
check('reading sizes is a stock check', str_ends_with($stockNote(), $today), true);
$age();
catalog_upsert_product(null, $stockItem);
check('in stock does not refresh old sizes', str_ends_with($stockNote(), 'Stock checked 27 Dec'), true);
catalog_upsert_product(null, ['available' => false] + $stockItem);
check('sold out is a stock check', str_contains($stockNote(), 'Currently out of stock · ' . $today), true);
db()->exec("UPDATE products SET stock_checked_at = NULL, last_seen_at = '2026-12-27T10:00:00+00:00' WHERE id = {$stockId}");
check('older items show when they were read', str_ends_with($stockNote(), 'Last checked 27 Dec'), true);

// iPhones refuse photos sent over plain http
check('photo is sent securely', api_card(['image_url' => 'http://shop.test/a.jpg?v=1'], 'suggestion')['image_url'], 'https://shop.test/a.jpg?v=1');
check('secure photo is unchanged', photo_link('https://shop.test/a.jpg'), 'https://shop.test/a.jpg');
check('missing photo stays empty', photo_link(null), '');

// The live server stops requests that open too many pages at once
check('few pages are opened at once', HTTP_AT_ONCE <= 8, true);
$turns = http_read_many(array_map(fn($i) => "http://127.0.0.1/{$i}", range(1, 20)), fn($page) => $page['ok'] || $page['body'] !== '' ? 'opened' : $page['status']);
check('blocked addresses are never opened, and each gets a turn', [count($turns), array_unique(array_values($turns))], [20, [0]]);
check('reading stops at the deadline', http_read_many(['http://127.0.0.1/1'], fn($page) => 1, 8, microtime(true) - 1), []);
$direct = array_filter(glob(dirname(__DIR__) . '/includes/*.php'), fn($file) => basename($file) !== 'http.php' && preg_match('/curl_(multi_)?init|http_get_group/', (string) file_get_contents($file)));
check('pages are only opened through http.php', array_map('basename', array_values($direct)), []);

// Sales come as one set a day that ends
db()->exec('PRAGMA foreign_keys = OFF');
db()->exec('DELETE FROM suggestions');
db()->exec('DELETE FROM products');
db()->exec('PRAGMA foreign_keys = ON');
foreach (range(1, 48) as $i) {
    $add('set-item-' . $i, 'Setpiece' . $i . 'x Jumper', 50, ['brand' => 'Brand ' . ($i % 10)]);
}
$set = sales_set();
check('set is small, with the total', [count($set['items']), $set['size'], $set['total'], $set['more']], [20, 20, 48, 28]);
check('set mixes brands', max(array_count_values(array_column($set['items'], 'brand'))), 2);
$firstSet = array_column($set['items'], 'id');
check('set stays the same', array_column(sales_set()['items'], 'id'), $firstSet);
// Already known, so approving one does not go looking for a real website with that name.
foreach (range(0, 9) as $i) {
    db()->prepare("INSERT OR IGNORE INTO brands(name, source, created_at) VALUES(?, 'test', '')")->execute(['Brand ' . $i]);
}
product_decide((int) $firstSet[0], 'good');
$left = array_column(sales_set()['items'], 'id');
check('answering shortens the set', [count($left), array_diff($left, $firstSet)], [19, []]);
foreach (array_slice($firstSet, 1) as $done) {
    product_decide((int) $done, 'good');
}
$set = sales_set();
check('a finished set is not refilled', [count($set['items']), $set['total'], $set['more']], [0, 28, 28]);
check('more is asked for', action_run(['type' => 'more_sales']), 'Here are 20 more.');
$second = array_column(sales_set()['items'], 'id');
sales_next();
$third = array_column(sales_set()['items'], 'id');
check('unanswered items are not repeated', [count($third), array_intersect($second, $third)], [8, []]);
sales_next();
check('then they come round again', count(sales_set()['items']), 20);
setting_set('sales_set', json_encode(['picked_at' => time() - 86400] + json_decode(setting_get('sales_set'), true)));
check('a new day brings a new set', sales_set()['picked_at'] > time() - 60, true);

// The website and app share one set of actions, rules and background jobs
$say = function (array $action): string {
    try {
        return action_run($action);
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
};
check('unknown action is refused', $say(['type' => 'nonsense']), 'Unknown action.');
check('unknown decision is refused', $say(['type' => 'decide', 'decision' => 'maybe']), 'Unknown decision.');
check('answering twice says so', $say(['type' => 'decide', 'decision' => 'yes', 'suggestion_id' => 999999]), 'That item had already been answered.');
check('empty note is refused', $say(['type' => 'note', 'note' => ' ']), 'Write a note first.');
$mine = ['title' => 'Mens Jumper', 'brand' => 'Folk', 'price' => 50.0, 'available' => true];
check('suitable item can be bought', catalog_could_buy($mine), true);
check('sold out item suits but cannot be bought', [catalog_suits_me(['available' => false] + $mine), catalog_could_buy(['available' => false] + $mine)], [true, false]);
check('dear item suits but cannot be bought', [catalog_suits_me(['price' => 5000.0] + $mine), catalog_could_buy(['price' => 5000.0] + $mine)], [true, false]);
action_run(['type' => 'never_brand', 'brand' => 'Folk']);
check('hidden brand does not suit', catalog_suits_me($mine), false);
action_run(['type' => 'allow_brand', 'brand' => 'Folk']);
foreach (array_keys(JOBS) as $key) {
    job_save($key, []);
    $id = job_queue($key);
    check("{$key} queues once", [is_string($id), job_queue($key)], [true, null]);
    job_run($key, 'someone-else', fn() => ['state' => 'done']);
    check("{$key} ignores another id", job_get($key)['state'], 'queued');
    job_run($key, $id, fn() => throw new RuntimeException('broken'));
    check("{$key} failure is logged", [job_get($key)['state'], str_contains(errors_recent()[0]['detail'], 'broken')], ['failed', true]);
    $id = job_queue($key);
    job_run($key, $id, fn() => ['state' => 'done']);
    check("{$key} finishes", job_get($key)['state'], 'done');
    job_save($key, []);
}

// Page addresses
$_SERVER['SCRIPT_NAME'] = '/scout/index.php';
check('readable address', scout_url('sales'), '/scout/sales');
check('address can differ from the code name', scout_url('liked'), '/scout/shortlist');
check('home address', scout_url(), '/scout/');
$at = function (string $uri): string {
    $_SERVER['REQUEST_URI'] = $uri;
    return scout_page();
};
check('page from address', [$at('/scout/shortlist?x=1'), $at('/scout/sales/'), $at('/scout/'), $at('/scout/index.php')], ['liked', 'sales', 'suggestions', 'suggestions']);
$_GET['page'] = 'feedback';
check('old link still read', $at('/scout/?page=feedback'), 'feedback');
unset($_GET['page'], $_SERVER['REQUEST_URI'], $_SERVER['SCRIPT_NAME']);

// The Feedback list is paged, and leaves off old responses unless asked.
$nowAt = strtotime('2027-03-01T12:00:00+00:00');
$many = [];
for ($i = 0; $i < 45; $i++) {
    $many[] = ['id' => 100 - $i, 'created_at' => gmdate('c', $nowAt - ($i < 25 ? $i : 31 + $i) * 86400)];
}
$first20 = feedback_page($many, 1, false, $nowAt);
check('first page of responses', [count($first20['rows']), $first20['pages'], $first20['hidden']], [20, 2, 20]);
check('older link lands where the older ones start', $first20['older_page'], 2);
check('page past the end shows the last one', [feedback_page($many, 9, false, $nowAt)['page'], count(feedback_page($many, 9, false, $nowAt)['rows'])], [2, 5]);
check('older responses on request', [feedback_page($many, 3, true, $nowAt)['pages'], count(feedback_page($many, 3, true, $nowAt)['rows'])], [3, 5]);
$_SERVER['SCRIPT_NAME'] = '/scout/index.php';
check('list address keeps only known settings', feedback_url(['show' => 'no', 'p' => '3', 'older' => '1', 'x' => 'y']), '/scout/feedback?show=no&older=1&p=3');
check('list address ignores bad values', feedback_url(['show' => ['no'], 'p' => '-2']), '/scout/feedback');
unset($_SERVER['SCRIPT_NAME']);

// Every page loads. Each is drawn in its own process, as the website would, from this throwaway database.
db()->exec("INSERT INTO suggestions(url, title, brand, reason, status, created_at) VALUES('https://page.test/products/a', 'Page Pending Shirt', 'Folk', 'Because', 'pending', '')");
db()->exec("INSERT INTO suggestions(url, title, brand, reason, status, created_at) VALUES('https://page.test/products/b', 'Page Saved Shirt', 'Folk', 'Because', 'pending', '')");
action_run(['type' => 'decide', 'suggestion_id' => (int) db()->lastInsertId(), 'decision' => 'yes']);
catalog_upsert_product(null, ['url' => 'https://page.test/products/c', 'title' => 'Page Sale Shirt', 'brand' => 'Folk', 'price' => 40.0, 'compare_at_price' => 80.0, 'on_sale' => 1, 'available' => 1]);
setting_set('sales_set', '{}');
$pages = [
    'suggestions' => 'Page Pending Shirt',
    'sales' => '<h1>Sales</h1>',
    'shortlist' => 'Page Saved Shirt',
    'shops' => '<h1>',
    'feedback' => 'Page Saved Shirt',
    'profile' => 'Your profile',
    'login' => 'Private scout',
    'status' => '"running"',
];
foreach ($pages as $slug => $expected) {
    $log = error_log_path();
    clearstatcache();
    $logged = is_file($log) ? filesize($log) : 0;
    $output = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/render-page.php') . ' ' . escapeshellarg($dir) . ' ' . escapeshellarg($slug) . ' 2>&1', $output, $code);
    $html = implode("\n", $output);
    clearstatcache();
    $errors = is_file($log) ? trim((string) file_get_contents($log, false, null, $logged)) : '';
    $complete = $slug === 'status' || str_contains($html, '</html>');
    check("{$slug} page loads", [$code, $complete, str_contains($html, $expected), $errors], [0, true, true, '']);
}
$drawn = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/render-page.php') . ' ' . escapeshellarg($dir) . ' profile');
check('Profile has its parts and log out', array_map(fn($link) => str_contains($drawn, 'href="/scout/' . $link . '"'), ['feedback', 'profile?tab=brands', 'profile?tab=updates', 'profile?tab=scores', 'profile?tab=wardrobe', 'profile?tab=errors', 'logout']), array_fill(0, 7, true));
foreach (['cron.php', 'includes/job-worker.php'] as $file) {
    $output = [];
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg(dirname(__DIR__) . '/' . $file) . ' 2>&1', $output, $code);
    check("{$file} has no syntax errors", $code, 0);
}

echo $failures ? "{$failures} of {$count} checks failed\n" : "All {$count} checks passed\n";
exit($failures ? 1 : 0);
