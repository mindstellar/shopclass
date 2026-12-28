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
 * Search URLs, plugin route URLs and ajax URLs carry the page language: a path prefix with
 * friendly URLs on, `lang=` with them off (always `lang=` for ajax). A language named in an
 * ajax URL makes the answer shareable. Headers need a web server, so this runs PHP's built-in one.
 *
 * DB-free.  Usage:  php tests/unit/core/language-url-search-ajax.php
 */

define('WEB_PATH', 'http://example.com/');
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/wait-port.php';

if (isset($_GET['mode'])) {
    test_locales(array('en_US', 'es_ES'));
    osc_set_preference('language', 'en_US');
    osc_set_preference('language_prefixes', '{"es_ES":{"p":"es"}}');
    $_SERVER['REQUEST_URI'] = '/?mode=localized' . (isset($_GET['lang']) ? '&lang=' . $_GET['lang'] : '');
    \mindstellar\language\RequestLocale::init();
    \mindstellar\utility\AjaxResponse::localized(array('ok' => 1));

    return;
}

require_once __DIR__ . '/../../../oc-includes/osclass/classes/Rewrite.php';

test_locales(array('en_US', 'es_ES', 'en_GB'));
osc_set_preference('language', 'en_US');
osc_set_preference('language_prefixes', '{"es_ES":{"p":"es"},"en_GB":{"p":"en-gb"}}');
osc_set_preference('rewrite_search_url', 'search');
osc_set_preference('rewrite_search_pattern', 'pattern');
osc_set_preference('rewrite_item_url', '{ITEM_TITLE}_i{ITEM_ID}');
osc_set_preference('rewrite_page_url', '{PAGE_SLUG}-p{PAGE_ID}');
osc_set_preference('rewrite_cat_url', '{CATEGORIES}');
Rewrite::newInstance()->addRoute('demo-page', 'demo/page', 'demo/page', 'demo/page.php');

$friendly = static function (bool $on): void {
    osc_set_preference('rewriteEnabled', $on ? '1' : '0');
};

harness_section('search URLs');
$cases = array(
    array(true, null, 'http://example.com/search/pattern,bike'),
    array(true, 'es_ES', 'http://example.com/es/search/pattern,bike'),
    array(true, 'en_GB', 'http://example.com/en-gb/search/pattern,bike'),
    array(false, null, 'http://example.com/index.php?page=search&sPattern=bike'),
    array(false, 'es_ES', 'http://example.com/index.php?page=search&sPattern=bike&lang=es'),
    array(false, 'en_GB', 'http://example.com/index.php?page=search&sPattern=bike&lang=en-gb'),
);
foreach ($cases as [$on, $locale, $expected]) {
    $friendly($on);
    test_locale($locale);
    pin('search ' . ($on ? 'friendly ' : 'plain ') . ($locale ?? 'default'), $expected, osc_search_url(array('sPattern' => 'bike')));
}
$friendly(true);
test_locale('es_ES');
pin('the bare search page', 'http://example.com/es/search', osc_search_url());
test_locale(null);

harness_section('osc_update_search_url');
$friendly(false);
test_locale('es_ES');
$_GET = $_REQUEST = array('page' => 'search', 'lang' => 'es', 'sPattern' => 'bike');
Params::init();
pin('the lang filter is not carried twice', 'http://example.com/index.php?page=search&sPattern=bike&iPage=2&lang=es', osc_update_search_url(array('iPage' => 2)));
test_locale(null);

harness_section('plugin route URLs');
foreach (array(
    array(true, null, 'http://example.com/demo/page'),
    array(true, 'es_ES', 'http://example.com/es/demo/page'),
    array(false, null, 'http://example.com/index.php?page=custom&route=demo-page'),
    array(false, 'es_ES', 'http://example.com/index.php?page=custom&route=demo-page&lang=es'),
) as [$on, $locale, $expected]) {
    $friendly($on);
    test_locale($locale);
    pin('route ' . ($on ? 'friendly ' : 'plain ') . ($locale ?? 'default'), $expected, osc_route_url('demo-page'));
}
$friendly(true);
$stripped = \mindstellar\language\RequestLocale::resolve(
    array('method' => 'GET', 'uri' => '/es/demo/page', 'base' => '/', 'get' => array(), 'post' => array(), 'referer' => '',
        'baseUrl' => 'http://example.com/', 'friendly' => true),
    \mindstellar\language\LanguagePrefixes::load(),
    static fn (): array => array('en_US', 'es_ES')
);
pin('the prefixed route URL resolves to the route path in Spanish', array('es_ES', '/demo/page'), array($stripped['code'], $stripped['uri']));

harness_section('ajax URLs');
test_locale(null);
pin('hook url, default language', 'http://example.com/index.php?page=ajax&action=runhook&hook=h&a=1', osc_ajax_hook_url('h', array('a' => '1')));
test_locale('es_ES');
foreach (array(true, false) as $on) {
    $friendly($on);
    pin('hook url keeps lang in the query (friendly ' . ($on ? 'on' : 'off') . ')', 'http://example.com/index.php?lang=es&page=ajax&action=runhook&hook=h&a=1', osc_ajax_hook_url('h', array('a' => '1')));
}
pin('route ajax url', 'http://example.com/index.php?lang=es&page=ajax&action=custom&route=demo-page', osc_route_ajax_url('demo-page'));
pin('plugin ajax file url', 'http://example.com/index.php?lang=es&page=ajax&action=custom&ajaxfile=x/y.php', osc_ajax_plugin_url('x/y.php'));
pin('place field ajax base', 'http://example.com/index.php?lang=es', rtrim(_osc_ajax_base(), '?&'));
test_locale(null);

harness_section('localized ajax answer');
$port   = test_free_port();
$server = proc_open(
    array(PHP_BINARY, '-S', '127.0.0.1:' . $port, __FILE__),
    array(array('file', '/dev/null', 'r'), array('file', '/dev/null', 'w'), array('file', '/dev/null', 'w')),
    $pipes
);
$cacheControl = static function (string $query) use ($port): string {
    for ($try = 0; $try < 50; $try++) {
        $stream = @fopen('http://127.0.0.1:' . $port . '/?mode=localized' . $query, 'rb');
        if ($stream !== false) {
            $headers = stream_get_meta_data($stream)['wrapper_data'] ?? array();
            fclose($stream);
            foreach ($headers as $line) {
                if (stripos($line, 'Cache-Control:') === 0) {
                    return trim(substr($line, 14));
                }
            }

            return '';
        }
        usleep(100000);
    }

    return 'server did not start';
};
pin('an answer in the language the URL names is shared', 'public, max-age=0, s-maxage=300, must-revalidate', $cacheControl('&lang=es'));
pin('the default language is shared', 'public, max-age=0, s-maxage=300, must-revalidate', $cacheControl(''));
proc_terminate($server);
proc_close($server);

exit(harness_result());

/* file end: ./tests/unit/core/language-url-search-ajax.php */
