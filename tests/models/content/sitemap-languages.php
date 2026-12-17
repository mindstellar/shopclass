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
 * The sitemap with several languages: one entry per language a listing has text in, each with the
 * full set of alternates and x-default, item files sized for the languages, one cached copy for
 * every language, no language-prefixed sitemap, and an unchanged document with one language.
 *
 * Usage:  php tests/models/content/sitemap-languages.php
 *         php tests/run-models.php sitemap-languages
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\language\LanguagePrefixes;
use mindstellar\language\RequestLocale;

$admin = scratchdb_session('osc_models_sitemap_languages');
$p     = DB_TABLE_PREFIX;

seed_locale($admin);
seed_locale($admin, 'es_ES', 'Espanol');
seed_currency($admin);
$cars  = seed_category($admin, 'Cars');
$bike  = seed_item($admin, $cars, null, 'Blue bike');
$car   = seed_item($admin, $cars, null, 'Red car');
seed_exec(
    $admin,
    "INSERT INTO {$p}t_item_description (fk_i_item_id, fk_c_locale_code, s_title, s_description) VALUES (?, 'es_ES', 'Bici azul', 'texto')",
    'i',
    array($bike)
);
seed_page($admin, 'about', 'About us');
foreach (array(
    'language'           => 'en_US',
    'language_prefixes'  => '{"es_ES":{"p":"es"}}',
    'rewriteEnabled'     => '1',
    'rewrite_item_url'   => '{ITEM_TITLE}_i{ITEM_ID}',
    'rewrite_cat_url'    => '{CATEGORIES}',
    'rewrite_page_url'   => '{PAGE_SLUG}-p{PAGE_ID}',
    'rewrite_search_url' => 'search',
) as $k => $v) {
    Preference::getInstance()->replace($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
osc_invalidate_locale_cache();

/** A sitemap document as XML, from a fresh cache. */
$load = static function (string $xml): DOMXPath {
    $dom = new DOMDocument();
    $dom->loadXML($xml);
    $xp = new DOMXPath($dom);
    $xp->registerNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
    $xp->registerNamespace('x', 'http://www.w3.org/1999/xhtml');

    return $xp;
};
$items  = static function () use ($load): DOMXPath {
    Sitemap::getInstance()->clearCache();

    return $load(Sitemap::getInstance()->generateItemSitemap(0, false));
};
$locs = static fn (DOMXPath $xp): array => array_map(
    static fn (DOMNode $n): string => $n->nodeValue,
    iterator_to_array($xp->query('//s:url/s:loc'))
);
$perPage = null;
osc_add_filter('sitemap_items_source', static function ($default, $args) use (&$perPage) {
    $perPage = $args['per_page'];

    return $default;
});
Preference::getInstance()->replace('sitemap_number', '10');

harness_section('two languages');
$xp   = $items();
$base = osc_base_url();
pin('a listing with two texts, then one with a single text', array(
    $base . 'blue-bike_i' . $bike,
    $base . 'es/bici-azul_i' . $bike,
    $base . 'red-car_i' . $car,
), $locs($xp));
pin('alternates of the first entry, itself and x-default included', array(
    'en-US ' . $base . 'blue-bike_i' . $bike,
    'es-ES ' . $base . 'es/bici-azul_i' . $bike,
    'x-default ' . $base . 'blue-bike_i' . $bike,
), array_map(
    static fn (DOMElement $l): string => $l->getAttribute('hreflang') . ' ' . $l->getAttribute('href'),
    iterator_to_array($xp->query('//s:url[1]/x:link'))
));
pin('the Spanish entry carries the same set', 3, $xp->query('//s:url[2]/x:link')->length);
pin('a listing with one text has no alternates', 0, $xp->query('//s:url[3]/x:link')->length);
pin('the xhtml namespace is declared', 'http://www.w3.org/1999/xhtml', $xp->document->documentElement->lookupNamespaceURI('xhtml'));
pin('an item file holds the setting divided by the languages', 5, $perPage);

harness_section('pages and the home page list every language');
$pages = $load(Sitemap::getInstance()->generatePageSitemap(false));
$home  = $pages->query('(//s:url[s:loc="' . $base . '"])[1]/x:link');
pin('the home page has en-US, es-ES and x-default', array('en-US', 'es-ES', 'x-default'), array_map(
    static fn (DOMElement $l): string => $l->getAttribute('hreflang'),
    iterator_to_array($home)
));
check('the Spanish home page is listed', in_array($base . 'es/', $locs($pages), true), implode(' ', $locs($pages)));

harness_section('categories, static pages and search');
seed_exec($admin, "INSERT INTO {$p}t_category_description (fk_i_category_id, fk_c_locale_code, s_name, s_description, s_slug) VALUES (?, 'es_ES', 'Coches', '', 'coches')", 'i', array($cars));
$admin->query("UPDATE {$p}t_category SET i_num_items = 2 WHERE pk_i_id = " . (int) $cars);
seed_page($admin, 'terms', 'Terms');
$terms = (int) $admin->query("SELECT pk_i_id FROM {$p}t_pages WHERE s_internal_name = 'terms'")->fetch_row()[0];
seed_exec($admin, "INSERT INTO {$p}t_pages_description (fk_i_pages_id, fk_c_locale_code, s_title, s_text) VALUES (?, 'es_ES', 'Condiciones', 'texto')", 'i', array($terms));
scratchdb_forget_cache();
Sitemap::getInstance()->clearCache();
View::getInstance()->_erase('pages');
$cats = $load(Sitemap::getInstance()->generateCategorySitemap(false));
pin('each language lists the category with its own slug', array($base . 'cars', $base . 'es/coches'), $locs($cats));
pin('with both as alternates', array('en-US ' . $base . 'cars', 'es-ES ' . $base . 'es/coches', 'x-default ' . $base . 'cars'), array_map(
    static fn (DOMElement $l): string => $l->getAttribute('hreflang') . ' ' . $l->getAttribute('href'),
    iterator_to_array($cats->query('//s:url[1]/x:link'))
));
Preference::getInstance()->replace('rewrite_cat_url', 'c/{CATEGORY_SLUG}');
Sitemap::getInstance()->clearCache();
pin('a permalink with the slug only has it per language too', array($base . 'c/cars', $base . 'es/c/coches'), $locs($load(Sitemap::getInstance()->generateCategorySitemap(false))));
Preference::getInstance()->replace('rewriteEnabled', '0');
Sitemap::getInstance()->clearCache();
pin('friendly URLs off: the id, with ?lang= for Spanish', array(
    $base . 'index.php?page=search&sCategory=' . $cars,
    $base . 'index.php?page=search&sCategory=' . $cars . '&lang=es',
), $locs($load(Sitemap::getInstance()->generateCategorySitemap(false))));
Preference::getInstance()->replace('rewriteEnabled', '1');
Preference::getInstance()->replace('rewrite_cat_url', '{CATEGORIES}');
Sitemap::getInstance()->clearCache();
$pages = $load(Sitemap::getInstance()->generatePageSitemap(false));
$about = array_values(array_filter($locs($pages), static fn (string $u): bool => str_contains($u, 'about')));
pin('a page with English text only is listed once', 1, count($about));
pin('without alternates', 0, $pages->query('//s:url[contains(s:loc, "about")]/x:link')->length);
$termsUrls = array_values(array_filter($locs($pages), static fn (string $u): bool => str_contains($u, 'terms')));
pin('a page with two texts is listed in both', 2, count($termsUrls));
pin('search is listed once, without alternates', array(1, 0), array(
    count(array_filter($locs($pages), static fn (string $u): bool => str_contains($u, 'search'))),
    $pages->query('//s:url[contains(s:loc, "search")]/x:link')->length,
));

harness_section('one copy for every language');
Sitemap::getInstance()->clearCache();
test_locale('es_ES');
$inSpanish = Sitemap::getInstance()->generatePageSitemap(false);
test_locale(null);
pin('the same document whatever the request language', Sitemap::getInstance()->generatePageSitemap(false), $inSpanish);
$found = false;
osc_cache_get('sitemap_page_xml', $found);
check('it is cached under the default language', (bool) $found);
RequestLocale::run('es_ES', static fn () => osc_cache_set('sitemap_page_xml', '<old/>', 60));
osc_sitemap_clear_cache();
$found = true;
osc_cache_get('sitemap_page_xml', $found);
check('clearing drops it', !$found);
$found = true;
RequestLocale::run('es_ES', static function () use (&$found): void {
    osc_cache_get('sitemap_page_xml', $found);
});
check('and a copy an older version cached per language', !$found);

harness_section('one language');
Preference::getInstance()->replace('language_prefixes', '');
$admin->query("UPDATE {$p}t_locale SET b_enabled = 0, b_enabled_bo = 0 WHERE pk_c_code = 'es_ES'");
scratchdb_forget_cache();
osc_reset_preferences();
osc_invalidate_locale_cache();
View::getInstance()->_erase('locales');
$xp = $items();
pin('no alternates', 0, $xp->query('//x:link')->length);
pin('no xhtml namespace', null, $xp->document->documentElement->lookupNamespaceURI('xhtml'));
pin('full item file size', 10, $perPage);
pin('one URL per listing', array($base . 'blue-bike_i' . $bike, $base . 'red-car_i' . $car), $locs($xp));

harness_section('no language-prefixed sitemap');
$result = RequestLocale::resolve(
    array('method' => 'GET', 'uri' => '/es/sitemap.xml', 'base' => '/', 'get' => array(), 'post' => array(),
        'referer' => '', 'baseUrl' => $base, 'friendly' => true),
    LanguagePrefixes::shared(),
    static fn (): array => array('en_US', 'es_ES')
);
pin('/es/sitemap.xml is not read as Spanish', null, $result['code']);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
