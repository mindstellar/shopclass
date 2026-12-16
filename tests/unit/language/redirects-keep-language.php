<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * A front-end action that sends the visitor home sends them to the home page of the language
 * the request was in: a path prefix, the posted `lang` field, or `?lang=`.
 *
 * DB-free.  Usage:  php tests/unit/language/redirects-keep-language.php
 */

define('WEB_PATH', 'http://example.com/');
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\language\LanguagePrefixes;
use mindstellar\language\RequestLocale;

foreach (array('rewriteEnabled' => '1', 'language' => 'en_US', 'enabled_users' => '0') as $name => $value) {
    osc_set_preference($name, $value);
}
test_locales(array('en_US', 'es_ES'));
osc_set_preference(LanguagePrefixes::PREFERENCE, '{"es_ES":{"p":"es"}}');

/** Where one request to a public controller is sent. */
function redirects_keep_language(string $method, string $uri, array $post, callable $make): string
{
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $get);
    $_GET                      = $get;
    $_POST                     = $post;
    $_REQUEST                  = $post + $get;
    $_SERVER['REQUEST_URI']    = REL_WEB_URL . $uri;
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['HTTP_REFERER']   = '';
    RequestLocale::init();
    Params::init();

    return test_request($make, 'pubMessages')['redirect'];
}

$login = static function (): void {
    new class () extends CWebLogin {
        use StopsAtRedirect;
    };
};
$logout = static function (): void {
    $page = new class () extends CWebMain {
        use StopsAtRedirect;
    };
    $page->doModel();
};

harness_section('home, in the language of the request');
pin('a POST with lang=es', 'http://example.com/es/', redirects_keep_language('POST', 'index.php', array('page' => 'login', 'lang' => 'es'), $login));
pin('a GET under /es/', 'http://example.com/es/', redirects_keep_language('GET', 'es/?page=main&action=logout', array(), $logout));
pin('the default language has no prefix', 'http://example.com/', redirects_keep_language('POST', 'index.php', array('page' => 'login'), $login));
osc_set_preference('rewriteEnabled', '0');
pin('friendly URLs off: ?lang=es', 'http://example.com/?lang=es', redirects_keep_language('GET', 'index.php?page=main&action=logout&lang=es', array(), $logout));

exit(harness_result());
