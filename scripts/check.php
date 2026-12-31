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

tweak_add('scores', 'More Folk', 'Test', ['scores' => ['brand:folk' => 1.0]]);
tweak_decide(1, true);
tweak_decide(1, true);
check('tweak applies once', $near(preference_effective('brand:folk')), 1.0);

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
check('failure recorded', count(json_decode((string) setting_get('job_failures'), true)), 1);

echo $failures ? "{$failures} of {$count} checks failed\n" : "All {$count} checks passed\n";
exit($failures ? 1 : 0);
