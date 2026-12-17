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
 * A listing, static page or search asked for with ?lang= (a prefix or a code) is shown in that
 * language because the URL decided it, and a redirect to the right address keeps it.
 *
 * Usage:  php tests/models/language/page-language-from-url.php
 *         php tests/run-models.php page-language-from-url
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

use mindstellar\language\LanguagePrefixes;
use mindstellar\language\RequestLocale;

if (api_admin_isolated(__FILE__)) {
    return;
}

ob_start();
$admin = api_admin_boot('osc_models_page_language_from_url');
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

seed_locale($admin);
seed_locale($admin, 'es_ES', 'Spanish');
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$owner = seed_user($admin, 'olga', 'olga@example.test');
$item  = seed_item($admin, seed_category($admin), $owner, 'Blue bike');
$page  = seed_page($admin, 'about', 'About us');
seed_exec($admin, 'INSERT INTO ' . DB_TABLE_PREFIX . 't_pages_description (fk_i_pages_id, fk_c_locale_code, s_title, s_text) VALUES (?, ?, ?, ?)', 'isss', array($page, 'es_ES', 'Sobre nosotros', '<p>Sobre nosotros</p>'));
osc_set_preference('language', 'en_US');
osc_set_preference(LanguagePrefixes::PREFERENCE, (string) json_encode(array(
    'en_US' => array('p' => '', 'old' => array()),
    'es_ES' => array('p' => 'es', 'old' => array()),
)));
View::getInstance()->_erase('locales');

/** The real listing controller with the template only named. */
final class LangItem extends CWebItem
{
    use StopsAtRedirect;

    public function doView($file)
    {
        $GLOBALS['view'] = $file;
    }
}

/** The real page controller with the template only named. */
final class LangPage extends CWebPage
{
    use StopsAtRedirect;

    public function doView($file)
    {
        $GLOBALS['view'] = $file;
    }
}

/** The real search controller with the template only named. */
final class LangSearch extends CWebSearch
{
    use StopsAtRedirect;

    public function doView($file)
    {
        $GLOBALS['view'] = $file;
    }
}

/**
 * One GET of $uri through RequestLocale and a controller, as oc-load.php runs them with friendly
 * URLs on. $get is what routing made of the path.
 *
 * @return array{locale: string, redirect: string, view: ?string}
 */
function page_language_friendly(callable $controller, string $uri, array $get): array
{
    $_COOKIE                   = array();
    $GLOBALS['view']           = null;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI']    = $uri;
    $_SERVER['QUERY_STRING']   = (string) parse_url($uri, PHP_URL_QUERY);
    parse_str($_SERVER['QUERY_STRING'], $query);
    $_GET     = $get + $query;
    $_POST    = array();
    $_REQUEST = $_GET;
    RequestLocale::init();
    Params::init();
    $r = test_request(static fn () => $controller()->doModel(), 'pubMessages');

    return array('locale' => osc_current_user_locale(), 'redirect' => $r['redirect'], 'view' => $GLOBALS['view']);
}

/**
 * One GET through RequestLocale and a controller, as oc-load.php runs them.
 *
 * @return array{locale: string, cookie: array<mixed>, view: ?string}
 */
function page_language_visit(callable $controller, array $get): array
{
    $_COOKIE         = array();
    $GLOBALS['view'] = null;
    test_public_request(static function () use ($controller): void {
        RequestLocale::init();
        $controller()->doModel();
    }, $get);

    return array('locale' => osc_current_user_locale(), 'cookie' => $_COOKIE, 'view' => $GLOBALS['view']);
}

harness_section('a listing');
$r = page_language_visit(static fn () => new LangItem(), array('page' => 'item', 'id' => (string) $item, 'lang' => 'es'));
pin('?lang=es shows it in Spanish, with no cookie', array('es_ES', array(), 'item.php'), array($r['locale'], $r['cookie'], $r['view']));
$r = page_language_visit(static fn () => new LangItem(), array('page' => 'item', 'id' => (string) $item, 'lang' => 'es_ES'));
pin('the old ?lang=es_ES too', array('es_ES', array()), array($r['locale'], $r['cookie']));
$r = page_language_visit(static fn () => new LangItem(), array('page' => 'item', 'id' => (string) $item));
pin('no language in the URL is the default', array('en_US', array()), array($r['locale'], $r['cookie']));

harness_section('a listing, friendly URLs on');
foreach (array(
    'rewriteEnabled'         => '1',
    'rewrite_item_url'       => '{ITEM_TITLE}_i{ITEM_ID}',
    'rewrite_search_url'     => 'search',
    'rewrite_search_pattern' => 'pattern',
    'seo_url_search_prefix'  => '',
) as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
foreach (array('es' => 'the prefix', 'es_ES' => 'the code') as $lang => $form) {
    $r = page_language_friendly(static fn () => new LangItem(), '/index.php?page=item&id=' . $item . '&lang=' . $lang, array('page' => 'item', 'id' => (string) $item));
    check("?lang= with $form redirects to the listing's address", $r['redirect'] !== '' && str_contains($r['redirect'], '_i' . $item));
    $to = (string) parse_url($r['redirect'], PHP_URL_PATH) . '?' . (string) parse_url($r['redirect'], PHP_URL_QUERY);
    $r  = page_language_friendly(static fn () => new LangItem(), $to, array('page' => 'item', 'id' => (string) $item));
    pin("... and the listing it lands on, with $form, is in Spanish", array('es_ES', '', 'item.php'), array($r['locale'], $r['redirect'], $r['view']));
}

harness_section('a search, friendly URLs on');
$r = page_language_friendly(static fn () => new LangSearch(), '/search?lang=es', array('page' => 'search'));
pin('?lang=es is not a search filter: no redirect, and the page is in Spanish', array('es_ES', '', 'search.php'), array($r['locale'], $r['redirect'], $r['view']));
$r = page_language_friendly(static fn () => new LangSearch(), '/search?sPattern=bike&lang=es', array('page' => 'search', 'sPattern' => 'bike'));
pin('a redirect to the friendly search address keeps the language', 'http://localhost/es/search/pattern,bike', $r['redirect']);
pin('home with ?lang=es is in Spanish', 'es_ES', page_language_friendly(static fn () => new class () extends CWebMain {
    use StopsAtRedirect;

    public function doView($file)
    {
        $GLOBALS['view'] = $file;
    }
}, '/?lang=es', array())['locale']);
Preference::getInstance()->set('rewriteEnabled', '0');

harness_section('a static page');
$r = page_language_visit(static fn () => new LangPage(), array('page' => 'page', 'id' => (string) $page, 'lang' => 'es'));
pin('?lang=es shows it in Spanish', array('es_ES', 'page.php'), array($r['locale'], $r['view']));
check('its canonical is the Spanish page', str_ends_with((string) View::getInstance()->_get('canonical'), '&lang=es'));
$r = page_language_visit(static fn () => new LangPage(), array('page' => 'page', 'id' => (string) $page, 'lang' => 'es_ES'));
pin('?lang=es_ES shows it in Spanish, with no cookie', array('es_ES', array(), 'page.php'), array($r['locale'], $r['cookie'], $r['view']));
check('its canonical is the Spanish page', str_ends_with((string) View::getInstance()->_get('canonical'), '&lang=es'));

$result = harness_result();
ob_end_flush();
exit($result);
