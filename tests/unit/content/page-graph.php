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
 * The share tags and JSON-LD osc_head() prints for each kind of page, and osc_breadcrumb()
 * dropping its microdata when the JSON-LD already holds the trail. DB-free.
 * Usage: php tests/unit/content/page-graph.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/listing-form-stubs.php';

use mindstellar\seo\ListingTypeMap;
use mindstellar\seo\PageGraph;

osc_set_preference('pageTitle', 'Example Site');
osc_set_preference('pageDesc', 'A site.');
osc_set_preference('site_mode', 'classifieds');
osc_set_preference('comment_ratings', '0');
osc_set_preference('rewriteEnabled', '0');
listing_form_setting(array('price' => 'optional'));
test_locales(array('en_US'));
/** Back to a theme that declared `head` support and nothing else. */
$declared = static function (array $args = array()): void {
    \mindstellar\theme\ThemeSupports::getInstance()->reset();
    osc_add_theme_support('head', $args + array('social' => true, 'jsonld' => true));
};
$declared();

test_instance(Category::class, new class () extends Category {
    public function __construct()
    {
    }

    public function findByPrimaryKey($categoryID, $locale = '')
    {
        return array(
            '3' => array('pk_i_id' => '3', 'fk_i_parent_id' => '1', 's_name' => 'Vans', 'b_price_enabled' => '1'),
            '1' => array('pk_i_id' => '1', 'fk_i_parent_id' => null, 's_name' => 'Vehicles', 'b_price_enabled' => '1'),
            '7' => array('pk_i_id' => '7', 'fk_i_parent_id' => null, 's_name' => '', 'b_price_enabled' => '1'),
        )[(string) $categoryID] ?? false;
    }
});

test_instance(Currency::class, new class () extends Currency {
    public function listAll()
    {
        return array(array('pk_c_code' => 'EUR', 's_name' => 'Euro', 's_description' => 'EUR', 'b_enabled' => '1', 'i_decimals' => '2'));
    }
});

$open = static function (array $query, array $view = array()): void {
    test_instance(View::class, null);
    test_visit($query);
    foreach ($view as $name => $value) {
        View::getInstance()->_exportVariableToView($name, $value);
    }
};
$head = static function (): string {
    ob_start();
    osc_head();

    return (string) ob_get_clean();
};
$scripts = static function (string $html): array {
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);

    return array_map(static fn (string $json): array => json_decode($json, true), $m[1]);
};
$nodes = static function (string $html) use ($scripts): array {
    $out = array();
    foreach ($scripts($html) as $script) {
        foreach ($script['@graph'] as $node) {
            $out[$node['@type']] = $node;
        }
    }

    return $out;
};

$item = static fn (array $over = array()): array => $over + array(
    'pk_i_id' => '9', 'fk_i_category_id' => '3', 'b_active' => '1', 'b_enabled' => '1', 'b_spam' => '0',
    'dt_expiration' => '2999-01-01 00:00:00', 'dt_pub_date' => '2026-12-01 10:00:00', 'i_price' => '125500000',
    'fk_c_currency_code' => 'EUR', 's_contact_name' => 'Ana', 's_contact_phone' => '+49 30 1', 's_address' => 'Main 1',
    's_city' => 'Berlin', 's_region' => 'Berlin', 's_zip' => '10178', 'fk_c_country_code' => 'DE',
    'd_coord_lat' => '52.5', 'd_coord_long' => '13.4', 's_category_name' => 'Vans',
    'locale' => array('en_US' => array('s_title' => 'Red </script><script>x van', 's_description' => 'Runs well. <!-- note')),
);
$listing = static function (array $over = array(), array $view = array()) use ($open, $item): void {
    $open(array('page' => 'item', 'id' => '9'), $view + array(
        'item'      => $item($over),
        'canonical' => 'https://example.test/item-9',
        'resources' => array(array('pk_i_id' => '5', 's_path' => 'oc-content/uploads/0/', 's_extension' => 'jpg', 's_content_type' => 'image/jpeg', 's_name' => 'a')),
    ));
};

harness_section('home');
$open(array(), array('canonical' => 'https://example.test/'));
$out = $head();
$n   = $nodes($out);
pin('one script', 1, count($scripts($out)));
pin('WebSite and Organization, no breadcrumbs', array('WebSite', 'Organization'), array_keys($n));
check('the search target holds the placeholder', str_contains($n['WebSite']['potentialAction']['target']['urlTemplate'], '{search_term_string}'));
check('og:type website and site name', str_contains($out, 'property="og:type" content="website"') && str_contains($out, 'property="og:site_name" content="Example Site"'));
check('twitter summary without an image', str_contains($out, 'name="twitter:card" content="summary"'));

harness_section('home: the theme image');
$declared(array('image' => static fn (): string => 'https://example.test/logo.png'));
$out = $head();
check('og:image and large card', str_contains($out, 'og:image" content="https://example.test/logo.png"') && str_contains($out, 'summary_large_image'));
pin('Organization logo', 'https://example.test/logo.png', $nodes($out)['Organization']['logo']);
$declared(array('image' => static fn (): string => 'javascript:alert(1)'));
check('a non-http image is ignored', !str_contains($head(), 'og:image'));
$declared();

harness_section('listing: default type is a product');
$listing();
$out = $head();
$n   = $nodes($out);
pin('Product and breadcrumbs', array('Product', 'BreadcrumbList'), array_keys($n));
pin('price in major units', array('125.50', 'EUR'), array($n['Product']['offers']['price'], $n['Product']['offers']['priceCurrency']));
pin('url is the canonical', 'https://example.test/item-9', $n['Product']['url']);
pin('trail: home, parent, category, listing', 4, count($n['BreadcrumbList']['itemListElement']));
check('image is the normal size photo', str_contains($n['Product']['image'][0], '/5.jpg'));
check('og:type product, og:url the canonical, first photo', str_contains($out, 'og:type" content="product"') && str_contains($out, 'og:url" content="https://example.test/item-9"') && str_contains($out, '/5.jpg'));
check('listing text cannot close the script', substr_count($out, '</script>') === 1);
pin('one script', 1, count($scripts($out)));

harness_section('listing: the offer names the seller');
$company = ['user' => ['pk_i_id' => '14', 'b_company' => '1']];
$listing(['fk_i_user_id' => '14'], $company);
pin('a company sells as an organization', ['@type' => 'Organization', 'name' => 'Ana'], $nodes($head())['Product']['offers']['seller']);
$listing(['fk_i_user_id' => '15'], $company);
pin('a different company in the view is not the seller', 'Person', $nodes($head())['Product']['offers']['seller']['@type']);
$listing(['fk_i_user_id' => '14'], ['user' => ['pk_i_id' => '14', 'b_company' => '0']]);
pin('a private seller stays a person', 'Person', $nodes($head())['Product']['offers']['seller']['@type']);

harness_section('listing: photos switched off');
listing_form_setting(['price' => 'optional', 'photos' => 'off']);
$listing();
$out = $head();
check('hidden photos stay out of the share tags', !str_contains($out, 'og:image') && str_contains($out, 'content="summary"'));
$product = $nodes($out)['Product'] ?? [];
pin('the product keeps its offer', 'Offer', $product['offers']['@type'] ?? null);
check('hidden photos stay out of the product', !isset($product['image']));
listing_form_setting(['price' => 'optional']);

harness_section('listing: category type');
osc_set_preference(ListingTypeMap::MAP_PREFERENCE, '{"1":"sports_activity_location"}');
$listing();
$n = $nodes($head());
$p = $n['SportsActivityLocation'] ?? array();
pin('the parent category\'s type is inherited', true, isset($n['SportsActivityLocation']));
pin('by default: city and country, no street, map point or phone', array('Berlin', 'DE', false, false, false), array($p['address']['addressLocality'] ?? null, $p['address']['addressCountry'] ?? null, isset($p['address']['streetAddress']), isset($p['geo']), isset($p['telephone'])));
osc_set_preference(PageGraph::CONTACT_PREFERENCE, '1');
$listing();
$p = $nodes($head())['SportsActivityLocation'] ?? array();
pin('with the owner\'s consent: street', 'Main 1', $p['address']['streetAddress'] ?? null);
pin('geo', array(52.5, 13.4), array($p['geo']['latitude'] ?? null, $p['geo']['longitude'] ?? null));
pin('telephone while public', '+49 30 1', $p['telephone'] ?? null);
osc_set_preference('reg_user_can_contact', '1');
$listing();
check('no telephone when only signed-in users may contact', !isset($nodes($head())['SportsActivityLocation']['telephone']));
osc_set_preference('reg_user_can_contact', '0');
osc_set_preference('api_hide_phone', '1');
$listing();
check('no telephone when phones are hidden', !isset($nodes($head())['SportsActivityLocation']['telephone']));
osc_set_preference('api_hide_phone', '0');
$listing(array('d_coord_lat' => '', 'd_coord_long' => ''));
check('no geo without the listing\'s own point', !isset($nodes($head())['SportsActivityLocation']['geo']));
osc_set_preference(PageGraph::CONTACT_PREFERENCE, '0');
osc_set_preference(ListingTypeMap::MAP_PREFERENCE, '{"3":"none"}');
$listing();
pin('type none prints only the trail', array('BreadcrumbList'), array_keys($nodes($head())));
osc_set_preference(ListingTypeMap::MAP_PREFERENCE, '{}');

harness_section('listing: no price');
$listing(array('i_price' => ''));
pin('no Product node without a price', array('BreadcrumbList'), array_keys($nodes($head())));

harness_section('listing: expired');
$expired = ['dt_expiration' => '2001-01-01 00:00:00'];
$listing($expired);
$out = $head();
$n = $nodes($out);
pin('an expired product keeps its trail', ['Product', 'BreadcrumbList'], array_keys($n));
pin('the expired offer is out of stock', 'https://schema.org/OutOfStock', $n['Product']['offers']['availability'] ?? null);
check('share tags still print', str_contains($out, 'og:title'));

$listing($expired + ['i_price' => '']);
pin('no price or rating leaves only the trail', ['BreadcrumbList'], array_keys($nodes($head())));
osc_set_preference(ListingTypeMap::DEFAULT_PREFERENCE, 'none');
$listing($expired);
pin('an explicit site opt-out keeps the trail', ['BreadcrumbList'], array_keys($nodes($head())));
osc_set_preference(ListingTypeMap::MAP_PREFERENCE, '{"1":"place"}');
$listing($expired);
pin('an expired listing inherits its category type', ['Place', 'BreadcrumbList'], array_keys($nodes($head())));
osc_set_preference(ListingTypeMap::DEFAULT_PREFERENCE, '');
osc_set_preference(ListingTypeMap::MAP_PREFERENCE, '{"3":"none"}');
$listing($expired);
pin('a category can opt out even when the default is Product', ['BreadcrumbList'], array_keys($nodes($head())));
osc_set_preference(ListingTypeMap::MAP_PREFERENCE, '{}');
$listing($expired + ['b_enabled' => '0']);
$out = $head();
check('a disabled listing with an old date stays hidden', !$scripts($out) && !str_contains($out, 'og:title'));

harness_section('other pages');
$open(array('page' => 'search', 'sCategory' => '3'), array('items' => array(), 'search_category' => array('3'), 'canonical' => 'https://example.test/vans'));
$n = $nodes($head());
pin('a category prints its trail', array('BreadcrumbList'), array_keys($n));
pin('category trail: home, parent, category', 3, count($n['BreadcrumbList']['itemListElement']));
$open(array('page' => 'search', 'sCategory' => '7'), array('items' => array(), 'search_category' => array('7'), 'canonical' => 'https://example.test/nameless'));
pin('a one-step trail prints no BreadcrumbList', 0, count($scripts($head())));
$open(array('page' => 'search', 'sPattern' => 'vans'), array('items' => array(), 'search_category' => array()));
$out = $head();
pin('a filtered search has no JSON-LD', 0, count($scripts($out)));
check('but has share tags', str_contains($out, 'og:title'));
$open(array('page' => 'login'));
$out = $head();
pin('login has no JSON-LD', 0, count($scripts($out)));
$open(array('page' => 'page', 'id' => '4'), array('canonical' => 'https://example.test/about', 'page' => array('pk_i_id' => '4', 'locale' => array('en_US' => array('s_title' => 'About us', 's_text' => 'Hello')))));
$out = $head();
pin('a static page prints its trail', array('BreadcrumbList'), array_keys($nodes($out)));
check('og:type article', str_contains($out, 'og:type" content="article"'));

harness_section('opt-in');
$listing();
$declared(array('social' => false));
$out = $head();
check('social off: no og tags, JSON-LD stays', !str_contains($out, 'og:') && count($scripts($out)) === 1);
$declared(array('jsonld' => false));
$out = $head();
check('jsonld off: no script, og tags stay', count($scripts($out)) === 0 && str_contains($out, 'og:title'));
$declared(array('social' => false, 'jsonld' => false));
$out = $head();
check('both off: no og tags, no script', !str_contains($out, 'og:') && !str_contains($out, 'ld+json'));
\mindstellar\theme\ThemeSupports::getInstance()->reset();
$out = $head();
check('a theme that declared nothing keeps its own: no og tags, no script', !str_contains($out, 'og:') && !str_contains($out, 'ld+json'));
foreach (array('head support alone' => true, 'head support with other keys' => array('feed' => false)) as $what => $args) {
    \mindstellar\theme\ThemeSupports::getInstance()->reset();
    osc_add_theme_support('head', $args);
    $out = $head();
    check($what . ' keeps the theme\'s own tags', !str_contains($out, 'og:') && !str_contains($out, 'ld+json'));
}
\mindstellar\theme\ThemeSupports::getInstance()->reset();
$declared();

harness_section('the owner\'s switches');
$listing();
osc_set_preference(PageGraph::SOCIAL_PREFERENCE, '0');
$out = $head();
check('share tags off: no og tags, JSON-LD stays', !str_contains($out, 'og:') && count($scripts($out)) === 1);
osc_set_preference(PageGraph::SOCIAL_PREFERENCE, '1');
osc_set_preference(PageGraph::JSONLD_PREFERENCE, '0');
$out = $head();
check('JSON-LD off: no script, og tags stay', count($scripts($out)) === 0 && str_contains($out, 'og:title'));
check('and the breadcrumb keeps its microdata', str_contains((string) osc_breadcrumb('&raquo;', false), 'itemtype'));
osc_set_preference(PageGraph::JSONLD_PREFERENCE, '1');

harness_section('og:url follows the canonical');
$listing(array(), array('canonical' => 'https://example.test/hi/item-9'));
check('og:url equals the canonical link', str_contains($head(), 'og:url" content="https://example.test/hi/item-9"'));

harness_section('osc_breadcrumb()');
$listing();
$html = osc_breadcrumb('&raquo;', false);
check('no microdata when the trail is in the JSON-LD, before osc_head() runs too', $html !== '' && !str_contains($html, 'itemscope') && !str_contains($html, 'itemprop') && str_contains($html, 'class="breadcrumb"'));
$declared(array('jsonld' => false));
$listing();
check('microdata kept with the part off', str_contains((string) osc_breadcrumb('&raquo;', false), 'itemscope'));
\mindstellar\theme\ThemeSupports::getInstance()->reset();
$listing();
check('microdata kept for a theme that declared nothing', str_contains((string) osc_breadcrumb('&raquo;', false), 'itemscope'));
$declared();
$listing($expired);
$html = (string) osc_breadcrumb('&raquo;', false);
check('expired listings do not repeat the JSON-LD trail in microdata', $html !== '' && !str_contains($html, 'itemscope'));
$open(array('page' => 'search', 'sCategory' => '7'), array('items' => array(), 'search_category' => array('7'), 'canonical' => 'https://example.test/nameless'));
check('microdata kept when the JSON-LD trail has one step', !PageGraph::breadcrumbsInJsonLd());

harness_section('a plugin that owns the listing');
$plugins = array();
$calls   = 0;
$built   = [];
osc_add_hook('seo_listing_types', static function ($event) use (&$plugins, &$calls, &$built): void {
    foreach ($plugins as $id => $claim) {
        $event->add(
            $id,
            ucfirst($id),
            static function (\mindstellar\seo\ListingFacts $f) use ($id, &$built): array {
                $built[] = $f->status;

                return ['@type' => ucfirst($id), 'name' => $f->title];
            },
            static function (\mindstellar\seo\ListingFacts $f) use ($claim, &$calls) {
                $calls++;

                return $claim($f);
            }
        );
    }
});
$yes = static fn () => true;
$typesOf = static fn (): array => array_keys($nodes($head()));

$plugins = array('course' => $yes);
osc_set_preference(ListingTypeMap::MAP_PREFERENCE, '{"1":"sports_activity_location"}');
$listing();
pin('a claim beats the category type', array('Course', 'BreadcrumbList'), $typesOf());
$plugins = ['course' => static fn (\mindstellar\seo\ListingFacts $f): bool => $f->status === 'expired'];
$listing($expired);
pin('the plugin still owns its expired listing', ['Course', 'BreadcrumbList'], $typesOf());
pin('the builder sees both listing states', ['active', 'expired'], $built);
$plugins = ['course' => $yes];
osc_set_preference(ListingTypeMap::DEFAULT_PREFERENCE, 'place');
osc_set_preference(ListingTypeMap::MAP_PREFERENCE, '{}');
$listing();
pin('a claim beats the site default', array('Course', 'BreadcrumbList'), $typesOf());
osc_set_preference(ListingTypeMap::MAP_PREFERENCE, '{"3":"none"}');
$listing();
pin('a claim beats a category set to nothing', array('Course', 'BreadcrumbList'), $typesOf());
osc_set_preference(ListingTypeMap::MAP_PREFERENCE, '{}');
osc_set_preference(ListingTypeMap::DEFAULT_PREFERENCE, '');

$plugins = array('course' => static fn () => false);
osc_set_preference(ListingTypeMap::MAP_PREFERENCE, '{"1":"sports_activity_location"}');
$listing();
pin('no claim falls through to the category', array('SportsActivityLocation', 'BreadcrumbList'), $typesOf());
osc_set_preference(ListingTypeMap::MAP_PREFERENCE, '{}');
$listing();
pin('no claim and no category: the site default', array('Product', 'BreadcrumbList'), $typesOf());

$plugins = array('first' => $yes, 'second' => $yes);
$listing();
pin('two claims: the first added wins', array('First', 'BreadcrumbList'), $typesOf());

$plugins = array('broken' => static function (): bool {
    throw new RuntimeException('boom');
}, 'odd' => static fn () => 'yes', 'good' => $yes);
$listing();
$logged = ini_set('error_log', '/dev/null');
pin('a throwing or non-bool claim is ignored', array('Good', 'BreadcrumbList'), $typesOf());
ini_set('error_log', (string) $logged);

$plugins = array('course' => $yes);
osc_set_preference(PageGraph::JSONLD_PREFERENCE, '0');
$listing();
$calls = 0;
$head();
pin('JSON-LD off: no claim is asked', 0, $calls);
osc_set_preference(ListingTypeMap::DEFAULT_PREFERENCE, 'course');
$listing($expired);
$built = [];
$out = $head();
pin('sharing an expired listing skips the disabled node builder', [], $built);
check('share tags still print with JSON-LD off', str_contains($out, 'og:title'));
osc_set_preference(ListingTypeMap::DEFAULT_PREFERENCE, '');
osc_set_preference(PageGraph::JSONLD_PREFERENCE, '1');

$listing();
$calls = 0;
$head();
pin('a claim is asked once per page', 1, $calls);
$plugins = array();

exit(harness_result());
