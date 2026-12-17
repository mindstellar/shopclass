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
    'language'          => 'en_US',
    'language_prefixes' => '{"es_ES":{"p":"es"}}',
    'rewriteEnabled'    => '1',
    'rewrite_item_url'  => '{ITEM_TITLE}_i{ITEM_ID}',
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

harness_section('one copy for every language');
Sitemap::getInstance()->clearCache();
test_locale('es_ES');
$inSpanish = Sitemap::getInstance()->generatePageSitemap(false);
test_locale(null);
pin('the same document whatever the request language', Sitemap::getInstance()->generatePageSitemap(false), $inSpanish);
$found = false;
osc_cache_get('sitemap_page_xml', $found);
check('it is cached under the default language', (bool) $found);
osc_sitemap_clear_cache();
$found = true;
osc_cache_get('sitemap_page_xml', $found);
check('clearing drops it', !$found);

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
