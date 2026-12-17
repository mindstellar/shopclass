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
 * GET seo through the in-process client: each kind of page answers, an unknown or hidden
 * listing, an unknown category or page and a missing id are refused, and friendly URLs off
 * and on give matching canonicals. DB-backed. Usage: php tests/unit/api/api-seo.php
 */

define('WEB_PATH', 'http://seo.test/');

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';

use mindstellar\api\InternalClient;

$admin = scratchdb_session('osc_api_seo');

seed_locale($admin, 'en_US', 'English');
seed_locale($admin, 'de_DE', 'Deutsch');

$motors  = seed_category($admin, 'Motors');
$cars    = seed_category($admin, 'Cars', $motors);
$live    = seed_item($admin, $cars, null, 'Red car');
$hidden  = seed_item($admin, $cars, null, 'Hidden car', 19.5, 1, 0);
$about   = seed_page($admin, 'about', 'About us');
$german  = seed_page($admin, 'imprint', 'Imprint', 1, 0, 'de_DE');
$system  = seed_page($admin, 'email_test', 'System mail', 0, 1);
osc_set_preference('pageTitle', 'The Shop');
osc_set_preference('language', 'en_US');
osc_set_preference('language_prefixes', '{"de_DE":{"p":"de"}}');

$client = InternalClient::site();
$get    = static fn (array $query): array => $client->call('GET', 'seo', $query);

harness_section('each kind');
$home = $get(['for' => 'home']);
pin('home answers', 200, $home['status']);
pin('home title is the site title', 'The Shop', $home['body']['data']['title'] ?? null);

$listing = $get(['for' => 'listing', 'id' => (string) $live]);
pin('listing answers', 200, $listing['status']);
pin('listing title', 'Red car - The Shop', $listing['body']['data']['title'] ?? null);
pin('listing breadcrumbs', ['Home', 'Motors', 'Cars', 'Red car'], array_column($listing['body']['data']['breadcrumbs'] ?? [], 'label'));

$category = $get(['for' => 'category', 'id' => 'cars']);
pin('category by slug answers', 200, $category['status']);
pin('category by id gives the same canonical', $category['body']['data']['canonical'] ?? null, $get(['for' => 'category', 'id' => (string) $cars])['body']['data']['canonical'] ?? '');

$page = $get(['for' => 'page', 'id' => 'about']);
pin('page answers', 200, $page['status']);
pin('page title', 'About us - The Shop', $page['body']['data']['title'] ?? null);
pin('page by id gives the same canonical', $page['body']['data']['canonical'] ?? null, $get(['for' => 'page', 'id' => (string) $about])['body']['data']['canonical'] ?? '');

$search = $get(['for' => 'search', 'q' => 'car']);
pin('search answers and is not indexed', ['noindex, follow', 200], [$search['body']['data']['robots'] ?? null, $search['status']]);

harness_section('refusals');
pin('unknown listing is 404', 404, $get(['for' => 'listing', 'id' => '99999'])['status']);
pin('hidden listing is 404', 404, $get(['for' => 'listing', 'id' => (string) $hidden])['status']);
pin('unknown category is 404', 404, $get(['for' => 'category', 'id' => 'nope'])['status']);
pin('unknown page is 404', 404, $get(['for' => 'page', 'id' => 'nope'])['status']);
pin('a system page is 404', 404, $get(['for' => 'page', 'id' => 'email_test'])['status']);
pin('a missing id is 422', 422, $get(['for' => 'listing'])['status']);
pin('an unknown kind is 422', 422, $get(['for' => 'cart'])['status']);
pin('an unknown locale is 422', 422, $get(['for' => 'home', 'locale' => 'xx_XX'])['status']);

harness_section('locale and friendly URLs');
$de = $get(['for' => 'page', 'id' => 'imprint', 'locale' => 'de_DE']);
pin('a German page keeps its language in the canonical', true, str_ends_with((string) ($de['body']['data']['canonical'] ?? ''), '&lang=de'));
$plain = $page['body']['data']['canonical'] ?? '';
check('without friendly URLs the page canonical is a query URL with the id', str_contains($plain, '?') && str_contains($plain, 'id=' . $about));

$query = [$listing['body']['data']['canonical'] ?? null, $category['body']['data']['canonical'] ?? null];
pin('a listing and a category have their own query URL', ['http://seo.test/index.php?page=item&id=' . $live, 'http://seo.test/index.php?page=search&sCategory=cars'], $query);

foreach (['rewriteEnabled' => '1', 'rewrite_item_url' => '{CATEGORIES}/{ITEM_TITLE}_i{ITEM_ID}', 'rewrite_page_url' => '{PAGE_SLUG}-p{PAGE_ID}', 'rewrite_cat_url' => '{CATEGORIES}', 'rewrite_search_url' => 'search', 'rewrite_search_pattern' => 'pattern'] as $name => $value) {
    osc_set_preference($name, $value);
}
$friendly = $get(['for' => 'page', 'id' => 'about'])['body']['data']['canonical'] ?? '';
check('with friendly URLs the page canonical has no query string', $friendly !== '' && !str_contains($friendly, '?'));
pin('and a listing has its friendly URL', 'http://seo.test/motors/cars/red-car_i' . $live, $get(['for' => 'listing', 'id' => (string) $live])['body']['data']['canonical'] ?? null);
pin('a slash in a search word does not cut the address', 'http://seo.test/search/pattern,a+c+car', $get(['for' => 'search', 'q' => 'a/c car'])['body']['data']['canonical'] ?? null);
check('both canonicals point at the same host', parse_url($friendly, PHP_URL_HOST) === parse_url($plain, PHP_URL_HOST));

harness_section('a language other than the default');
$deHome = $get(['for' => 'home', 'locale' => 'de_DE'])['body']['data'] ?? [];
pin('the German home canonical is the German front page', 'http://seo.test/de/', $deHome['canonical'] ?? null);
$byCode = static fn (array $list): array => array_column($list, 'url', 'locale');
pin('the German home lists every language and x-default', ['de-DE' => 'http://seo.test/de/', 'en-US' => 'http://seo.test/', 'x-default' => 'http://seo.test/'], $byCode($deHome['hreflang'] ?? []));
$deCat = $get(['for' => 'category', 'id' => 'cars', 'locale' => 'de_DE'])['body']['data'] ?? [];
pin('the German category canonical has the German prefix', 'http://seo.test/de/motors/cars', $deCat['canonical'] ?? null);
pin('the category lists both languages and x-default', ['de-DE' => 'http://seo.test/de/motors/cars', 'en-US' => 'http://seo.test/motors/cars', 'x-default' => 'http://seo.test/motors/cars'], $byCode($deCat['hreflang'] ?? []));
pin('a listing with one text has no hreflang', [], $listing['body']['data']['hreflang'] ?? null);

exit(harness_result());
