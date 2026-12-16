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
 * Pins how a request's language is decided: a URL prefix (removed before routing), `?lang=`,
 * the hidden form field and Referer of a POST, old forms flagged for redirects, and the default
 * for a GET with nothing in the URL.
 *
 * DB-free.  Usage:  php tests/unit/language/request-locale.php
 */

define('WEB_PATH', 'http://example.com/');
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\language\LanguagePrefixes;
use mindstellar\language\RequestLocale;

foreach (array(
    'rewrite_item_url'   => '{ITEM_TITLE}_i{ITEM_ID}',
    'rewrite_page_url'   => '{PAGE_SLUG}-p{PAGE_ID}',
    'rewrite_cat_url'    => '{CATEGORIES}',
    'rewrite_search_url' => 'search',
    'rewrite_contact'    => 'contact',
    'language'           => 'en_US',
    'rewriteEnabled'     => '1',
) as $name => $value) {
    osc_set_preference($name, $value);
}
test_locales(array('en_US', 'es_ES', 'en_GB'));
osc_set_preference(LanguagePrefixes::PREFERENCE, (string) json_encode(array(
    'en_US' => array('p' => '', 'old' => array('us')),
    'es_ES' => array('p' => 'es', 'old' => array()),
    'en_GB' => array('p' => 'en-gb', 'old' => array('uk')),
    'de_DE' => array('p' => 'de', 'old' => array()),
)));
unset($_COOKIE['oc_userLocale']);

/**
 * One front-end request through RequestLocale and the router, as oc-load.php runs them.
 *
 * @return array{locale: string, location: string, params: array<string, string>, uri: string, redirect: string}
 */
function request_locale_visit(string $uri, string $method = 'GET', array $post = array(), string $referer = ''): array
{
    $query = (string) parse_url($uri, PHP_URL_QUERY);
    parse_str($query, $get);
    $_GET                      = $get;
    $_POST                     = $post;
    $_SERVER['REQUEST_URI']    = REL_WEB_URL . $uri;
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['HTTP_REFERER']   = $referer;
    RequestLocale::init();
    Params::init();
    test_instance(Rewrite::class, null);
    $redirect = '';
    try {
        Rewrite::getInstance()->init();
    } catch (TestRedirect $e) {
        $redirect = $e->url . ' ' . $e->getCode();
    }
    $params = array();
    foreach (array('page', 'id', 'action') as $key) {
        $params[$key] = (string) Params::getParam($key);
    }

    return array(
        'locale'   => osc_current_user_locale(),
        'location' => (string) Rewrite::getInstance()->get_location(),
        'params'   => $params,
        'uri'      => $_SERVER['REQUEST_URI'],
        'redirect' => $redirect,
    );
}

harness_section('a live prefix is removed before routing');
$plain = request_locale_visit('blue-bike_i42');
$es    = request_locale_visit('es/blue-bike_i42');
pin('a listing under /es/ is Spanish', 'es_ES', $es['locale']);
pin('it routes to the listing', array('page' => 'item', 'id' => '42', 'action' => ''), $es['params']);
pin('as the listing with no prefix', $plain['params'], $es['params']);
pin('the router sees the path without the prefix', REL_WEB_URL . 'blue-bike_i42', $es['uri']);
pin('the original address is kept', REL_WEB_URL . 'es/blue-bike_i42', RequestLocale::originalUri());
pin('a current prefix is no redirect', null, RequestLocale::redirect());
$gb = request_locale_visit('en-gb/contact');
pin('a region prefix routes to the same page', array('en_GB', 'contact'), array($gb['locale'], $gb['location']));
pin('the front page under /es is Spanish', 'es_ES', request_locale_visit('es')['locale']);
pin('a query after the prefix stays', REL_WEB_URL . '?page=search', request_locale_visit('es?page=search')['uri']);

harness_section('addresses that are never in a language');
pin('/es/api is left alone', array('en_US', REL_WEB_URL . 'es/api/v1/items'), (function (): array {
    $_GET = array();
    $_SERVER['REQUEST_URI'] = REL_WEB_URL . 'es/api/v1/items';
    RequestLocale::init();

    return array(osc_current_user_locale(), $_SERVER['REQUEST_URI']);
})());
$request = static fn (string $uri, bool $friendly): array => array(
    'method' => 'GET', 'uri' => $uri, 'base' => '/', 'get' => array(), 'post' => array(),
    'referer' => '', 'baseUrl' => 'http://example.com/', 'friendly' => $friendly,
);
$sitemap = RequestLocale::resolve($request('/es/sitemap.xml', true), LanguagePrefixes::load(), static fn (): array => array('en_US', 'es_ES'));
pin('/es/sitemap.xml is left alone', null, $sitemap['code']);
$unknown = request_locale_visit('fr/contact', 'GET');
pin('an unknown first segment is normal routing', array('en_US', REL_WEB_URL . 'fr/contact'), array($unknown['locale'], $unknown['uri']));
$cat = RequestLocale::resolve($request('/es/x', false), LanguagePrefixes::load(), static fn (): array => array('en_US', 'es_ES'));
pin('with friendly URLs off a path prefix means nothing', null, $cat['code']);

osc_set_preference('rewrite_item_url', '{ITEM_CITY}/{ITEM_TITLE}_i{ITEM_ID}');
$city = request_locale_visit('es/blue-bike_i42');
pin('a listing structure that starts with the city keeps /es/ as the city', array('en_US', REL_WEB_URL . 'es/blue-bike_i42'), array($city['locale'], $city['uri']));
osc_set_preference('rewrite_item_url', '{CATEGORIES}/{ITEM_TITLE}_i{ITEM_ID}');
pin('one that starts with the categories still reads the prefix', 'es_ES', request_locale_visit('es/blue-bike_i42')['locale']);
osc_set_preference('rewrite_item_url', '{ITEM_TITLE}_i{ITEM_ID}');

harness_section('?lang= carries the prefix');
pin('?lang=es is Spanish', 'es_ES', request_locale_visit('index.php?page=search&lang=es')['locale']);
pin('?lang=en-gb is British English', 'en_GB', request_locale_visit('index.php?page=contact&lang=en-gb')['locale']);
pin('a ?lang= array is ignored', 'en_US', request_locale_visit('index.php?page=search&lang[]=es')['locale']);
osc_set_preference('rewriteEnabled', '0');
pin('friendly URLs off: ?lang=es is Spanish', 'es_ES', request_locale_visit('index.php?page=item&id=42&lang=es')['locale']);
osc_set_preference('rewriteEnabled', '1');

harness_section('old forms are flagged for redirects');
$cases = array(
    'a code in the path'                       => array('es_ES/blue-bike_i42', 'es_ES', array('code' => 'es_ES', 'reason' => 'code')),
    'a code in ?lang='                         => array('index.php?page=search&lang=es_ES', 'es_ES', array('code' => 'es_ES', 'reason' => 'code')),
    'the default code in the path'             => array('en_US/blue-bike_i42', 'en_US', array('code' => 'en_US', 'reason' => 'code')),
    'a renamed prefix'                         => array('uk/contact', 'en_GB', array('code' => 'en_GB', 'reason' => 'renamed')),
    'a disabled language\'s prefix'            => array('de/contact', 'en_US', array('code' => 'en_US', 'reason' => 'disabled')),
    'the old prefix of the language now default' => array('us/contact', 'en_US', array('code' => 'en_US', 'reason' => 'default')),
    'a renamed prefix in ?lang='               => array('index.php?page=search&lang=uk', 'en_GB', array('code' => 'en_GB', 'reason' => 'renamed')),
);
$sent = array(
    'a code in the path'                         => 'es/blue-bike_i42',
    'a code in ?lang='                           => 'index.php?page=search&lang=es',
    'the default code in the path'               => 'blue-bike_i42',
    'a renamed prefix'                           => 'en-gb/contact',
    'a disabled language\'s prefix'              => 'contact',
    'the old prefix of the language now default' => 'contact',
    'a renamed prefix in ?lang='                 => 'index.php?page=search&lang=en-gb',
);
foreach ($cases as $label => [$uri, $locale, $redirect]) {
    $seen = request_locale_visit($uri);
    pin($label, array($locale, $redirect), array($seen['locale'], RequestLocale::redirect()));
    pin($label . ' is a 301', osc_base_url() . $sent[$label] . ' 301', $seen['redirect']);
}
pin('a current prefix is not redirected', '', request_locale_visit('es/contact')['redirect']);
pin('an old code is removed so a POST still routes', REL_WEB_URL . 'blue-bike_i42', request_locale_visit('es_ES/blue-bike_i42', 'POST')['uri']);
pin('a renamed prefix is removed so a POST still routes', 'contact', request_locale_visit('uk/contact', 'POST')['location']);
pin('a code that is not enabled goes to the default language', array('en_US', array('code' => 'en_US', 'reason' => 'disabled'), osc_base_url() . 'index.php?page=search 301'), (function (): array {
    $seen = request_locale_visit('index.php?page=search&lang=de_DE');

    return array($seen['locale'], RequestLocale::redirect(), $seen['redirect']);
})());
osc_set_preference('rewrite_item_url', '{ITEM_CITY}/{ITEM_TITLE}_i{ITEM_ID}');
pin('a permalink that starts with the city: an old code path still redirects', osc_base_url() . 'madrid/blue-bike_i42?lang=es 301', request_locale_visit('es_ES/madrid/blue-bike_i42')['redirect']);
osc_set_preference('rewrite_item_url', '{ITEM_TITLE}_i{ITEM_ID}');

harness_section('a POST with nothing in the URL');
pin('the hidden lang field decides', 'es_ES', request_locale_visit('index.php', 'POST', array('page' => 'contact', 'lang' => 'es'))['locale']);
pin('then a same-host Referer prefix', 'en_GB', request_locale_visit('index.php', 'POST', array('page' => 'contact'), 'http://example.com/en-gb/contact')['locale']);
pin('then a same-host Referer ?lang=', 'es_ES', request_locale_visit('index.php', 'POST', array('page' => 'contact'), 'http://example.com/index.php?page=contact&lang=es')['locale']);
pin('the field wins over the Referer', 'es_ES', request_locale_visit('index.php', 'POST', array('page' => 'contact', 'lang' => 'es'), 'http://example.com/en-gb/contact')['locale']);
pin('another host\'s Referer is ignored', 'en_US', request_locale_visit('index.php', 'POST', array('page' => 'contact'), 'http://evil.test/es/contact')['locale']);
pin('a POST to a prefixed path uses the path', 'en_GB', request_locale_visit('en-gb/contact', 'POST', array('lang' => 'es'))['locale']);
pin('a GET never reads the Referer', 'en_US', request_locale_visit('contact', 'GET', array(), 'http://example.com/es/contact')['locale']);

harness_section('a GET with no language');
pin('is the default language', 'en_US', request_locale_visit('contact')['locale']);
$_COOKIE['oc_userLocale'] = 'es_ES';
pin('an old language cookie is ignored', 'en_US', request_locale_visit('contact')['locale']);
pin('the URL still decides with one', 'en_GB', request_locale_visit('en-gb/contact')['locale']);
unset($_COOKIE['oc_userLocale']);
Session::getInstance()->_setEphemeral('userLocale', 'es_ES');
pin('so is a language in the session', 'en_US', request_locale_visit('contact')['locale']);
Session::getInstance()->_setEphemeral('userLocale', '');

harness_section('explicit switches');
request_locale_visit('es/contact');
pin('run() switches inside the callback', 'en_GB', RequestLocale::run('en_GB', static fn (): string => osc_current_user_locale()));
pin('and restores the URL language after', 'es_ES', osc_current_user_locale());
try {
    RequestLocale::run('en_GB', static function (): void {
        throw new RuntimeException('boom');
    });
} catch (RuntimeException) {
}
pin('also after an exception', 'es_ES', osc_current_user_locale());
RequestLocale::set('../x');
pin('an invalid code is ignored', 'es_ES', osc_current_user_locale());
RequestLocale::set('en_GB');
pin('set() wins over the URL', 'en_GB', osc_current_user_locale());

harness_section('the language a plugin prefers');
request_locale_visit('es/contact');
osc_set_current_user_locale('en_GB');
pin('the URL wins over osc_set_current_user_locale()', 'es_ES', osc_current_user_locale());
request_locale_visit('contact');
osc_set_current_user_locale('en_GB');
pin('with nothing in the URL it answers', 'en_GB', osc_current_user_locale());
pin('run() still wins over it', 'es_ES', RequestLocale::run('es_ES', static fn (): string => osc_current_user_locale()));

harness_section('a preferred language lasts one request');
request_locale_visit('contact');
osc_set_current_user_locale('es_ES');
pin('it answers in this request', 'es_ES', osc_current_user_locale());
pin('the next request is the default again', 'en_US', request_locale_visit('contact')['locale']);

harness_section('the admin keeps its own language');
$_SERVER['REQUEST_URI'] = REL_WEB_URL . 'es/contact';
pin('init() leaves the address alone under OC_ADMIN', REL_WEB_URL . 'es/contact', (function (): string {
    $child = tempnam(sys_get_temp_dir(), 'rl');
    file_put_contents($child, '<?php define("OC_ADMIN", true); define("WEB_PATH", "http://example.com/"); require ' . var_export(dirname(__DIR__, 2) . '/lib/boot.php', true) . ';'
        . ' osc_set_preference("rewriteEnabled", "1"); test_locales(["en_US", "es_ES"]);'
        . ' osc_set_preference("language_prefixes", \'{"es_ES":{"p":"es"}}\');'
        . ' $_SERVER["REQUEST_URI"] = REL_WEB_URL . "es/contact"; \mindstellar\language\RequestLocale::init(); echo $_SERVER["REQUEST_URI"];');
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child));
    unlink($child);

    return $out;
})());

exit(harness_result());

/* file end: ./tests/unit/language/request-locale.php */
