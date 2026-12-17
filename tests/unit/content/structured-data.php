<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * StructuredData: the node each core listing type builds from fixed facts, the site and
 * breadcrumb nodes, and the script tag that can never be closed by listing text. DB-free.
 * Usage: php tests/unit/content/structured-data.php
 */

require_once __DIR__ . '/../../lib/api-boot.php';

use mindstellar\seo\ListingFacts;
use mindstellar\seo\ListingTypes;
use mindstellar\seo\StructuredData;

$types = new ListingTypes();
$sd    = new StructuredData($types);

$facts = static fn (array $over = []): ListingFacts => new ListingFacts(...$over + [
    'id' => 9, 'categoryId' => 3, 'title' => 'Red van', 'description' => 'Runs well.', 'url' => 'https://s.test/item-9',
    'photos' => ['https://s.test/9.jpg', 'https://s.test/9b.jpg'], 'priceMinor' => 12500, 'currency' => 'EUR',
    'categoryName' => 'Vans', 'sellerName' => 'Ana', 'street' => 'Main 1', 'city' => 'Berlin', 'region' => 'Berlin',
    'zip' => '10178', 'country' => 'DE', 'lat' => 52.5, 'lng' => 13.4, 'telephone' => '+49 30 1',
]);
$node = static fn (string $type, ListingFacts $f): ?array => $types->build($type, $f);

harness_section('product');
$p = $node('product', $facts());
pin('a product node', 'Product', $p['@type']);
pin('name, description, url', ['Red van', 'Runs well.', 'https://s.test/item-9'], [$p['name'], $p['description'], $p['url']]);
pin('photos', ['https://s.test/9.jpg', 'https://s.test/9b.jpg'], $p['image']);
pin('category', 'Vans', $p['category']);
pin('offer price and currency from minor units', ['125.00', 'EUR'], [$p['offers']['price'], $p['offers']['priceCurrency']]);
pin('in stock', 'https://schema.org/InStock', $p['offers']['availability']);
pin('seller is a person', ['Person', 'Ana'], [$p['offers']['seller']['@type'], $p['offers']['seller']['name']]);
pin('a company seller', 'Organization', $node('product', $facts(['sellerIsCompany' => true]))['offers']['seller']['@type']);
pin('an expired listing is out of stock', 'https://schema.org/OutOfStock', $node('product', $facts(['status' => 'expired']))['offers']['availability']);
pin('a zero-decimal currency', '12500', $node('product', $facts(['currency' => 'JPY', 'decimals' => 0]))['offers']['price']);
pin('photos stop at six', 6, count($node('product', $facts(['photos' => array_map(static fn (int $i): string => "https://s.test/$i.jpg", range(1, 9))]))['image']));
pin('no price and no rating gives no node', null, $node('product', $facts(['priceMinor' => null])));
pin('a price of zero is still a price', '0.00', $node('product', $facts(['priceMinor' => 0]))['offers']['price']);
$rated = $node('product', $facts(['priceMinor' => null, 'rating' => ['value' => 4.5, 'count' => 3]]));
pin('a rating alone keeps the node, without offers', [true, false], [$rated['aggregateRating']['ratingCount'] === 3, isset($rated['offers'])]);
pin('rating bounds', [5, 1], [$rated['aggregateRating']['bestRating'], $rated['aggregateRating']['worstRating']]);
pin('a rating of no votes is left out', null, $node('product', $facts(['rating' => ['value' => 0.0, 'count' => 0]]))['aggregateRating'] ?? null);
$one = $node('product', $facts(['variants' => ['count' => 1, 'lowMinor' => 500, 'highMinor' => 500, 'sku' => 'RV-1', 'inStock' => true]]));
pin('one variant: its sku and price', ['RV-1', '5.00', 'Offer'], [$one['sku'], $one['offers']['price'], $one['offers']['@type']]);
$many = $node('product', $facts(['variants' => ['count' => 3, 'lowMinor' => 500, 'highMinor' => 900, 'sku' => null, 'inStock' => false]]));
pin('variants with different prices give an aggregate offer', ['AggregateOffer', '5.00', '9.00', 3], [$many['offers']['@type'], $many['offers']['lowPrice'], $many['offers']['highPrice'], $many['offers']['offerCount']]);
pin('every variant out of stock', 'https://schema.org/OutOfStock', $many['offers']['availability']);
pin('no sku with several variants', false, isset($many['sku']));

harness_section('place types and organization');
foreach (['local_business' => 'LocalBusiness', 'sports_activity_location' => 'SportsActivityLocation', 'place' => 'Place'] as $id => $type) {
    $n = $node($id, $facts());
    pin($id . ' type', $type, $n['@type']);
    pin($id . ' address, geo, telephone', [['@type' => 'PostalAddress', 'streetAddress' => 'Main 1', 'addressLocality' => 'Berlin', 'addressRegion' => 'Berlin', 'postalCode' => '10178', 'addressCountry' => 'DE'], ['@type' => 'GeoCoordinates', 'latitude' => 52.5, 'longitude' => 13.4], '+49 30 1'], [$n['address'], $n['geo'], $n['telephone']]);
}
$bare = $node('place', $facts(['lat' => null, 'lng' => null, 'street' => '', 'region' => '', 'zip' => '', 'telephone' => '']));
pin('empty parts are left out', ['@type' => 'PostalAddress', 'addressLocality' => 'Berlin', 'addressCountry' => 'DE'], $bare['address']);
pin('no geo and no telephone', [false, false], [isset($bare['geo']), isset($bare['telephone'])]);
pin('an empty address is left out whole', false, isset($node('place', $facts(['city' => '', 'street' => '', 'region' => '', 'zip' => '', 'country' => '']))['address']));
$org = $node('organization', $facts());
pin('organization: logo is the first photo', ['Organization', 'https://s.test/9.jpg', '+49 30 1', false], [$org['@type'], $org['logo'], $org['telephone'], isset($org['geo'])]);

harness_section('event');
$day = 1767225600;
$ev  = $node('event', $facts(['customDates' => static fn (): array => [['type' => 'DATEINTERVAL', 'from' => $day, 'to' => $day + 86400 * 2]]]));
pin('start and end dates', ['Event', '2026-01-01', '2026-01-03'], [$ev['@type'], $ev['startDate'], $ev['endDate']]);
pin('location is a place named for the city', ['Place', 'Berlin'], [$ev['location']['@type'], $ev['location']['name']]);
pin('offline, priced', ['https://schema.org/OfflineEventAttendanceMode', '125.00'], [$ev['eventAttendanceMode'], $ev['offers']['price']]);
$single = $node('event', $facts(['customDates' => static fn (): array => [['type' => 'DATE', 'from' => null, 'to' => null], ['type' => 'DATE', 'from' => $day, 'to' => null]]]));
pin('the first filled date field is used, a date has no end', ['2026-01-01', false], [$single['startDate'], isset($single['endDate'])]);
pin('no date field gives no node', null, $node('event', $facts()));
pin('only empty date fields give no node', null, $node('event', $facts(['customDates' => static fn (): array => [['type' => 'DATE', 'from' => null, 'to' => null]]])));
pin('none prints nothing', null, $node('none', $facts()));
pin('an unknown id prints nothing', null, $node('mystery', $facts()));

harness_section('graph');
$crumbs = [['label' => 'Home', 'url' => 'https://s.test/'], ['label' => 'Vans', 'url' => 'https://s.test/vans']];
$site   = ['name' => 'Shop', 'url' => 'https://s.test/', 'language' => 'en-US', 'search' => 'https://s.test/search?sPattern={search_term_string}', 'logo' => 'https://s.test/logo.png'];
$g      = $sd->graph(null, null, [], $site);
pin('home: WebSite then Organization', ['WebSite', 'Organization'], array_column($g, '@type'));
pin('search action', ['SearchAction', 'https://s.test/search?sPattern={search_term_string}', 'required name=search_term_string'], [$g[0]['potentialAction']['@type'], $g[0]['potentialAction']['target']['urlTemplate'], $g[0]['potentialAction']['query-input']]);
pin('organization logo', 'https://s.test/logo.png', $g[1]['logo']);
$noLogo = $sd->graph(null, null, [], ['name' => 'Shop', 'url' => 'https://s.test/', 'language' => 'en-US', 'search' => 'x']);
pin('no logo, none printed', false, isset($noLogo[1]['logo']));
$g = $sd->graph('product', $facts(), $crumbs);
pin('listing: product then breadcrumbs, no site nodes', ['Product', 'BreadcrumbList'], array_column($g, '@type'));
pin('breadcrumb positions and items', [[1, 'Home', 'https://s.test/'], [2, 'Vans', 'https://s.test/vans']], array_map(static fn (array $i): array => [$i['position'], $i['name'], $i['item']], $g[1]['itemListElement']));
pin('type none keeps the breadcrumbs', ['BreadcrumbList'], array_column($sd->graph('none', $facts(), $crumbs), '@type'));
pin('a type with no node keeps the breadcrumbs', ['BreadcrumbList'], array_column($sd->graph('product', $facts(['priceMinor' => null]), $crumbs), '@type'));
pin('nothing to say gives no script', '', $sd->script($sd->graph()));

harness_section('script');
$evil = $facts(['title' => '</script><script>alert(1)</script>', 'description' => "<!-- x --> & ' \" \u{2028} caf\u{e9}"]);
$html = $sd->script($sd->graph('product', $evil, $crumbs));
check('one script, closed once, at the end', substr_count($html, '</script') === 1 && str_ends_with($html, '</script>') && substr_count($html, '<script') === 1);
check('no raw comment opener inside', !str_contains($html, '<!--'));
$json = substr($html, strlen('<script type="application/ld+json">'), -strlen('</script>'));
$back = json_decode($json, true);
pin('the text comes back unchanged', ['</script><script>alert(1)</script>', "<!-- x --> & ' \" \u{2028} caf\u{e9}"], [$back['@graph'][0]['name'], $back['@graph'][0]['description']]);
pin('context is schema.org', 'https://schema.org', $back['@context']);
$bad = $sd->script($sd->graph('product', $facts(['title' => "bad \xB1 byte"])));
check('invalid UTF-8 is replaced, not dropped', str_contains($bad, 'bad') && $bad !== '');
pin('an unencodable graph prints nothing', '', $sd->script([['@type' => 'Thing', 'n' => NAN]]));

exit(harness_result());
