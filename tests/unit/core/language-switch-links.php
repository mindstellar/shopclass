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
 * The language switch link is the current page's own address in the other language, and
 * osc_home_url() keeps the language. A listing and a page switch to their own title in that
 * language; every other page keeps its path and changes the prefix.
 *
 * DB-free.  Usage:  php tests/unit/core/language-switch-links.php
 */

define('WEB_PATH', 'http://example.com/');
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../../oc-includes/osclass/classes/Rewrite.php';

use mindstellar\language\LanguageAlternates;
use mindstellar\language\RequestLocale;

test_locales(array('en_US', 'es_ES', 'en_GB'));
osc_set_preference('language', 'en_US');
osc_set_preference('language_prefixes', '{"es_ES":{"p":"es"},"en_GB":{"p":"en-gb"}}');
osc_set_preference('rewrite_search_url', 'search');
osc_set_preference('rewrite_search_pattern', 'pattern');
osc_set_preference('rewrite_item_url', '{ITEM_TITLE}_i{ITEM_ID}');
osc_set_preference('rewrite_page_url', '{PAGE_SLUG}-p{PAGE_ID}');

$visit = static function (bool $friendly, string $uri): void {
    osc_set_preference('rewriteEnabled', $friendly ? '1' : '0');
    LanguageAlternates::reset();
    $_SERVER['REQUEST_URI'] = $uri;
    $_GET                   = array();
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);
    RequestLocale::init();
};

harness_section('osc_home_url');
$visit(true, '/');
pin('default language', 'http://example.com/', osc_home_url());
pin('named language', 'http://example.com/es/', osc_home_url('es_ES'));
pin('region prefix', 'http://example.com/en-gb/', osc_home_url('en_GB'));
test_locale('es_ES');
pin('current language is kept', 'http://example.com/es/', osc_home_url());
pin('asking for the default drops the prefix', 'http://example.com/', osc_home_url('en_US'));
$visit(false, '/');
test_locale('es_ES');
pin('friendly URLs off', 'http://example.com/?lang=es', osc_home_url());
$visit(true, '/');
osc_set_preference('rewrite_item_url', '{ITEM_CITY}/{ITEM_TITLE}_i{ITEM_ID}');
pin('a permalink that starts with a placeholder puts the language in the query', 'http://example.com/?lang=es', osc_home_url('es_ES'));
osc_set_preference('rewrite_item_url', '{ITEM_TITLE}_i{ITEM_ID}');
pin('and back in the path once it no longer does', 'http://example.com/es/', osc_home_url('es_ES'));

harness_section('switch link, any page');
$cases = array(
    array(true, '/', 'es_ES', 'http://example.com/es/'),
    array(true, '/search/pattern,bike', 'es_ES', 'http://example.com/es/search/pattern,bike'),
    array(true, '/es/search/pattern,bike', 'en_US', 'http://example.com/search/pattern,bike'),
    array(true, '/es/search/pattern,bike', 'en_GB', 'http://example.com/en-gb/search/pattern,bike'),
    array(true, '/es_ES/search/pattern,bike', 'en_GB', 'http://example.com/en-gb/search/pattern,bike'),
    array(true, '/es/search?iPage=2', 'en_US', 'http://example.com/search?iPage=2'),
    array(false, '/index.php?page=search&sPattern=bike', 'es_ES', 'http://example.com/index.php?page=search&sPattern=bike&lang=es'),
    array(false, '/index.php?page=search&sPattern=bike&lang=es', 'en_US', 'http://example.com/index.php?page=search&sPattern=bike'),
    array(false, '/index.php?page=search&lang=es', 'en_GB', 'http://example.com/index.php?page=search&lang=en-gb'),
);
foreach ($cases as [$on, $uri, $to, $expected]) {
    $visit($on, $uri);
    pin(($on ? 'friendly ' : 'plain ') . $uri . ' to ' . $to, $expected, osc_change_language_url($to));
}
$visit(true, '/');
pin('a language that is not enabled falls back to the language route', osc_core_url('language', array('locale' => 'fr_FR')), osc_change_language_url('fr_FR'));

harness_section('switch link, listing');
$item = array(
    'pk_i_id' => 7, 's_city' => '', 's_title' => 'Red bike', 'fk_i_category_id' => 1,
    'locale' => array('en_US' => array('s_title' => 'Red bike'), 'es_ES' => array('s_title' => 'Bici roja')),
);
foreach (array(true, false) as $on) {
    $visit($on, $on ? '/red-bike_i7' : '/index.php?page=item&id=7');
    LanguageAlternates::forItem($item);
    $es = osc_change_language_url('es_ES');
    pin('spanish title in the spanish link (friendly ' . ($on ? 'on' : 'off') . ')', $on ? 'http://example.com/es/bici-roja_i7' : 'http://example.com/index.php?page=item&id=7&lang=es', $es);
    pin('default link has no prefix (friendly ' . ($on ? 'on' : 'off') . ')', $on ? 'http://example.com/red-bike_i7' : 'http://example.com/index.php?page=item&id=7', osc_change_language_url('en_US'));
    pin('a language with no text keeps the shown title', $on ? 'http://example.com/en-gb/red-bike_i7' : 'http://example.com/index.php?page=item&id=7&lang=en-gb', osc_change_language_url('en_GB'));
}

harness_section('switch link, static page');
$page = array(
    'pk_i_id' => 3, 's_internal_name' => 'about',
    'locale' => array('en_US' => array('s_title' => 'About us'), 'es_ES' => array('s_title' => 'Sobre nosotros')),
);
$visit(true, '/about-p3');
LanguageAlternates::forPage($page);
pin('spanish page link', 'http://example.com/es/about-p3', osc_change_language_url('es_ES'));
pin('a page with no text in a language still links', 'http://example.com/en-gb/about-p3', osc_change_language_url('en_GB'));
$visit(false, '/index.php?page=page&id=3');
LanguageAlternates::forPage($page);
pin('plain page link', 'http://example.com/index.php?page=page&id=3&lang=es', osc_change_language_url('es_ES'));

exit(harness_result());
