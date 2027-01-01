<?php

declare(strict_types=1);

function shop_known_urls(): array
{
    return [
        'uniqlo' => 'https://www.uniqlo.com/uk/en/',
        'cos' => 'https://www.cos.com/en-gb/',
        'arket' => 'https://www.arket.com/en-gb/',
        'weekday' => 'https://www.weekday.com/en-gb/',
        'other stories' => 'https://www.stories.com/en-gb/',
        '& other stories' => 'https://www.stories.com/en-gb/',
        'massimo dutti' => 'https://www.massimodutti.com/gb/',
        'zara' => 'https://www.zara.com/uk/',
        'mango' => 'https://shop.mango.com/gb/',
        'reiss' => 'https://www.reiss.com/',
        'ted baker' => 'https://www.tedbaker.com/uk/',
        'john lewis' => 'https://www.johnlewis.com/',
        'marks spencer' => 'https://www.marksandspencer.com/',
        'marks and spencer' => 'https://www.marksandspencer.com/',
        'm&s' => 'https://www.marksandspencer.com/',
        'next' => 'https://www.next.co.uk/',
        'asos' => 'https://www.asos.com/',
        'end clothing' => 'https://www.endclothing.com/gb/',
        'end.' => 'https://www.endclothing.com/gb/',
        'mr porter' => 'https://www.mrporter.com/',
        'matches' => 'https://www.matchesfashion.com/',
        'toast' => 'https://www.toa.st/uk/',
        'sunspel' => 'https://www.sunspel.com/',
        'albam' => 'https://albamclothing.com/',
        'universal works' => 'https://universalworks.co.uk/',
        'norse projects' => 'https://www.norseprojects.com/',
        'folk' => 'https://www.folkclothing.com/',
        'oliver spencer' => 'https://www.oliverspencer.co.uk/',
        'finisterre' => 'https://finisterre.com/',
        'passenger' => 'https://www.passenger-clothing.com/',
        'howies' => 'https://www.howies.co.uk/',
        'patagonia' => 'https://www.patagonia.com/home/',
        'nike' => 'https://www.nike.com/gb/',
        'adidas' => 'https://www.adidas.co.uk/',
        'new balance' => 'https://www.newbalance.co.uk/',
        'veja' => 'https://www.veja-store.com/en_gb/',
        'allbirds' => 'https://www.allbirds.co.uk/',
        'common projects' => 'https://www.commonprojects.com/',
        'apc' => 'https://www.apcstore.co.uk/',
        'a.p.c.' => 'https://www.apcstore.co.uk/',
        'edwin' => 'https://edwin-europe.com/gb-en',
        'paul smith' => 'https://www.paulsmith.com/uk',
        'nudie' => 'https://www.nudiejeans.com/en-GB',
        'nudie jeans' => 'https://www.nudiejeans.com/en-GB',
        'paynter' => 'https://paynter.co.uk/',
        'colorful standard' => 'https://colorfulstandard.com/en-gb',
        'ymc' => 'https://www.youmustcreate.com/',
        'working class heroes' => 'https://www.workingclassheroes.co.uk/',
        'acne' => 'https://www.acnestudios.com/',
        'acne studios' => 'https://www.acnestudios.com/',
        'our legacy' => 'https://www.ourlegacy.com/',
        'norse' => 'https://www.norseprojects.com/',
        'barbour' => 'https://www.barbour.com/uk/',
        'barbour international' => 'https://www.barbour.com/uk/',
        'private white' => 'https://www.privatewhitevc.com/',
        'private white v.c.' => 'https://www.privatewhitevc.com/',
        'percival' => 'https://www.percivalclo.com/',
        'wax london' => 'https://waxlondon.com/',
        'wax' => 'https://waxlondon.com/',
        'community clothing' => 'https://communityclothing.co.uk/',
        'asket' => 'https://www.asket.com/',
        'everlane' => 'https://www.everlane.com/',
        'uniqlo u' => 'https://www.uniqlo.com/uk/en/',
        'rivet & hyde' => 'https://rivetandhide.com/gbp/',
        'rivet and hyde' => 'https://rivetandhide.com/gbp/',
        'rivet & hide' => 'https://rivetandhide.com/gbp/',
        'rivet and hide' => 'https://rivetandhide.com/gbp/',
        'son of a stag' => 'https://sonofastag.com/',
        'carhartt wip' => 'https://www.carhartt-wip.com/',
        'heresy' => 'https://heresy.ltd/',
        "howlin'" => 'https://howlinknitwear.com/en-uk',
        'country of origin' => 'https://originknitwear.com/',
        'kafka mercantile' => 'https://www.kafkamercantile.com/uk/',
        'yarmouth oilskins' => 'https://yarmouthoilskins.com/',
    ];
}

function shop_resolve_url(string $brand): ?string
{
    $key = mb_strtolower(trim($brand));
    $known = shop_known_urls();
    if (isset($known[$key])) {
        return $known[$key];
    }

    if (preg_match('#^https?://#i', $brand)) {
        return origin_of($brand) ?: $brand;
    }

    $guessed = style_get()['brand_sites'][$key] ?? '';
    if ($guessed !== '' && is_public_url($guessed)) {
        return $guessed;
    }

    $slug = preg_replace('/[^a-z0-9]+/', '', $key) ?: '';
    if ($slug === '') {
        return null;
    }

    $candidates = ["https://www.{$slug}.com", "https://{$slug}.com", "https://www.{$slug}.co.uk", "https://{$slug}.co.uk"];
    $probes = http_get_many($candidates, 8);
    foreach ($candidates as $candidate) {
        $probe = $probes[$candidate] ?? null;
        if ($probe && $probe['ok'] && strlen($probe['body']) > 400 && shop_page_matches_brand($probe, $brand)) {
            return origin_of($probe['url']) ?: $candidate;
        }
    }

    if (claude_available()) {
        $guess = claude_json(
            'You identify official clothing brand shop homepages. Return JSON {"url":"https://..."} or {"url":null}.',
            'Brand: ' . $brand . '. Prefer the UK shop if one exists.'
        );
        $url = safe_link($guess['url'] ?? '');
        if ($url !== '' && shop_page_matches_brand(http_get($url, 8), $brand)) {
            return $url;
        }
    }

    return null;
}

/** Check that a guessed shop page really belongs to the brand. */
function shop_page_matches_brand(array $page, string $brand): bool
{
    $squash = fn(string $s) => preg_replace('/[^a-z0-9]/', '', mb_strtolower($s)) ?? '';
    $slug = $squash($brand);
    if ($slug === '') {
        return false;
    }
    if ($page['ok']) {
        $html = html_entity_decode(substr($page['body'], 0, 300000), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return str_contains($squash($html), $slug);
    }
    // Some real shops refuse automated visits; keep those if the domain matches the name.
    return in_array($page['status'], [403, 429], true)
        && str_contains($squash((string) parse_url($page['url'], PHP_URL_HOST)), $slug);
}

function shop_upsert(string $name, string $url, ?int $brandId = null): int
{
    $origin = origin_of($url) ?: rtrim($url, '/');
    $stmt = db()->prepare('SELECT id FROM shops WHERE url = ? OR url LIKE ?');
    $stmt->execute([$origin, $origin . '/%']);
    $id = $stmt->fetchColumn();
    if ($id) {
        return (int) $id;
    }

    // Keep a regional path such as /uk/en/ so listings come from the right storefront.
    $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
    $stored = ($path !== '' && !str_contains($path, 'products/')) ? $origin . '/' . $path : $origin;
    db()->prepare('INSERT INTO shops(brand_id, name, url, last_status) VALUES(?, ?, ?, ?)')
        ->execute([$brandId, $name, $stored, 'new']);
    return (int) db()->lastInsertId();
}

function shop_detect_platform(array $shop): string
{
    if (!empty($shop['platform'])) {
        return (string) $shop['platform'];
    }
    $probe = http_get(rtrim($shop['url'], '/') . '/products.json?limit=1', 10);
    $platform = 'html';
    if ($probe['ok']) {
        $json = json_decode($probe['body'], true);
        if (is_array($json) && isset($json['products']) && is_array($json['products'])) {
            $platform = 'shopify';
        }
    } elseif ($probe['status'] === 429) {
        // Rate limited: use the homepage this time and probe again later.
        return 'html';
    }

    db()->prepare('UPDATE shops SET platform = ? WHERE id = ?')->execute([$platform, $shop['id']]);
    return $platform;
}

function shop_ensure_from_url(string $url, ?string $brand = null): ?array
{
    $origin = origin_of($url);
    if ($origin === '') {
        return null;
    }
    $host = preg_replace('/^www\./', '', (string) parse_url($origin, PHP_URL_HOST));
    $brandId = null;
    $name = $host;
    if ($brand) {
        $slug = preg_replace('/[^a-z0-9]/', '', mb_strtolower($brand)) ?? '';
        $hostSlug = preg_replace('/[^a-z0-9]/', '', $host) ?? '';
        $known = shop_known_urls()[mb_strtolower($brand)] ?? (style_get()['brand_sites'][mb_strtolower($brand)] ?? '');
        $ownSite = $known !== '' ? origin_of($known) === $origin : ($slug !== '' && str_contains($hostSlug, $slug));
        if ($ownSite) {
            $origin = $known !== '' ? $known : $origin;
            $brandId = brand_upsert($brand, 'link', $origin);
            $name = $brand;
        } else {
            // Bought from a multi-brand retailer: watch the brand's own shop when we know it.
            $stmt = db()->prepare('SELECT * FROM shops WHERE url = ? OR url LIKE ? LIMIT 1');
            $stmt->execute([$origin, $origin . '/%']);
            $retailer = $stmt->fetch();
            if ($retailer && $known === '') {
                return $retailer;
            }
            $brandId = brand_upsert($brand, 'link');
            $stmt = db()->prepare('SELECT s.* FROM shops s WHERE s.brand_id = ? LIMIT 1');
            $stmt->execute([$brandId]);
            $row = $stmt->fetch();
            if ($row) {
                return $row;
            }
            $brandId = null;
        }
    }
    $id = shop_upsert($name, $origin, $brandId);
    $stmt = db()->prepare('SELECT * FROM shops WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}
