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
 * Pins the old `/language/xx_YY` switch: a 302 to the Referer's page in that language, with no
 * cookie, and the front page for a Referer from another host.
 *
 * DB-free.  Usage:  php tests/unit/language/language-switch-redirect.php
 */

define('WEB_PATH', 'http://example.com/');
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\language\LanguagePrefixes;

foreach (array(
    'rewrite_item_url'   => '{ITEM_TITLE}_i{ITEM_ID}',
    'rewrite_page_url'   => '{PAGE_SLUG}-p{PAGE_ID}',
    'rewrite_cat_url'    => '{CATEGORIES}',
    'language'           => 'en_US',
    'rewriteEnabled'     => '1',
) as $name => $value) {
    osc_set_preference($name, $value);
}
test_locales(array('en_US', 'es_ES', 'en_GB'));
osc_set_preference(LanguagePrefixes::PREFERENCE, (string) json_encode(array(
    'es_ES' => array('p' => 'es', 'old' => array()),
    'en_GB' => array('p' => 'en-gb', 'old' => array('uk')),
)));

/**
 * One visit to the switch route.
 *
 * @return string the address and status it sent the visitor to
 */
function language_switch(string $locale, string $referer): string
{
    $_GET                      = array('page' => 'language', 'locale' => $locale);
    $_POST                     = array();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['HTTP_REFERER']   = $referer;
    unset($_COOKIE['oc_userLocale']);
    Params::init();
    $page = new class () extends CWebLanguage {
        use StopsAtRedirect;
    };
    try {
        $page->doModel();
    } catch (TestRedirect $e) {
        return $e->url . ' ' . $e->getCode();
    }

    return 'no redirect';
}

harness_section('the switch goes to the same page in that language');
pin('a plain page gets the prefix', 'http://example.com/es/blue-bike_i42 302', language_switch('es_ES', 'http://example.com/blue-bike_i42'));
pin('a prefix is swapped', 'http://example.com/en-gb/blue-bike_i42?x=1 302', language_switch('en_GB', 'http://example.com/es/blue-bike_i42?x=1'));
pin('the default language drops it', 'http://example.com/blue-bike_i42 302', language_switch('en_US', 'http://example.com/es/blue-bike_i42'));
pin('a prefix names the language too', 'http://example.com/en-gb/contact 302', language_switch('en-gb', 'http://example.com/contact'));
pin('no cookie is written', false, isset($_COOKIE['oc_userLocale']));

harness_section('without a Referer from this site');
pin('another host goes to the language home', 'http://example.com/es/ 302', language_switch('es_ES', 'http://evil.test/blue-bike_i42'));
pin('no Referer goes to the language home', 'http://example.com/es/ 302', language_switch('es_ES', ''));
pin('an unknown language keeps the page', 'http://example.com/es/contact 302', language_switch('fr_FR', 'http://example.com/es/contact'));

harness_section('friendly URLs off');
osc_set_preference('rewriteEnabled', '0');
pin('the language goes in ?lang=', 'http://example.com/index.php?page=item&id=4&lang=es 302', language_switch('es_ES', 'http://example.com/index.php?page=item&id=4&lang=en-gb'));

exit(harness_result());

/* file end: ./tests/unit/language/language-switch-redirect.php */
