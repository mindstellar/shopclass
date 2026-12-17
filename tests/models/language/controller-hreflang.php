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
 * The real listing, page and search controllers under /hi/ hand the head a Hindi canonical and
 * the page's hreflang set. A category page announces each language; any other search none.
 *
 * Usage:  php tests/models/language/controller-hreflang.php
 *         php tests/run-models.php controller-hreflang
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

use mindstellar\language\LanguageAlternates;
use mindstellar\language\LanguagePrefixes;
use mindstellar\language\RequestLocale;

if (api_admin_isolated(__FILE__)) {
    return;
}

ob_start();
$admin = api_admin_boot('osc_models_controller_hreflang');
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_locale($admin, 'hi_IN', 'Hindi');
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$category = seed_category($admin, 'Vehicles');
seed_exec($admin, "INSERT INTO {$p}t_category_description (fk_i_category_id, fk_c_locale_code, s_name, s_description, s_slug) VALUES (?, 'hi_IN', 'Vahan', '', 'vahan')", 'i', array($category));
$owner = seed_user($admin, 'olga', 'olga@example.test');
$item  = seed_item($admin, $category, $owner, 'Blue bike');
seed_exec($admin, "INSERT INTO {$p}t_item_description (fk_i_item_id, fk_c_locale_code, s_title, s_description) VALUES (?, 'hi_IN', 'Neeli cycle', 'text')", 'i', array($item));
$page = seed_page($admin, 'about', 'About us');
seed_exec($admin, "INSERT INTO {$p}t_pages_description (fk_i_pages_id, fk_c_locale_code, s_title, s_text) VALUES (?, 'hi_IN', 'Hamare bare mein', '<p>text</p>')", 'i', array($page));
osc_set_preference('language', 'en_US');
foreach (array(
    LanguagePrefixes::PREFERENCE => (string) json_encode(array('hi_IN' => array('p' => 'hi', 'old' => array()))),
    'rewriteEnabled'             => '1',
    'rewrite_item_url'           => '{ITEM_TITLE}_i{ITEM_ID}',
    'rewrite_page_url'           => '{PAGE_SLUG}-p{PAGE_ID}',
    'rewrite_cat_url'            => '{CATEGORIES}',
    'rewrite_search_url'         => 'search',
    'rewrite_search_pattern'     => 'pattern',
    'rewrite_search_category'    => 'category',
    'seo_url_search_prefix'      => '',
) as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
\mindstellar\cache\CacheManager::getInstance()->flush();
\mindstellar\cache\CacheGroup::forgetGenerations();
View::getInstance()->_erase('locales');

/** A controller of the front end with the template only named. */
trait OnlyNamesTheView
{
    use StopsAtRedirect;

    public function doView($file)
    {
        $GLOBALS['view'] = $file;
    }
}

final class HreflangItem extends CWebItem
{
    use OnlyNamesTheView;
}

final class HreflangPage extends CWebPage
{
    use OnlyNamesTheView;
}

final class HreflangSearch extends CWebSearch
{
    use OnlyNamesTheView;
}

/**
 * One GET of $uri as oc-load.php runs it; $get is what routing made of the path.
 *
 * @return array{redirect: string, canonical: string, hreflang: array<string,string>, head: string}
 */
function hreflang_visit(callable $controller, string $uri, array $get): array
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
    LanguageAlternates::reset();
    View::getInstance()->_erase('canonical');
    RequestLocale::init();
    Params::init();
    $r = test_request(static fn () => $controller()->doModel(), 'pubMessages');
    ob_start();
    osc_head();
    $head = (string) ob_get_clean();

    return array(
        'redirect'  => $r['redirect'],
        'canonical' => (string) View::getInstance()->_get('canonical'),
        'hreflang'  => array_column(LanguageAlternates::hreflang(), 'url', 'locale'),
        'head'      => $head,
    );
}

/** The canonical and alternate links osc_head() printed, one line each. */
function hreflang_head_links(string $head): array
{
    preg_match_all('/<link rel="(?:canonical"|alternate" hreflang=)[^>]*>/', $head, $m);

    return $m[0];
}

$base = osc_base_url();

harness_section('a listing under /hi/');
$r = hreflang_visit(static fn () => new HreflangItem(), '/hi/neeli-cycle_i' . $item, array('page' => 'item', 'id' => (string) $item));
pin('no redirect', '', $r['redirect']);
pin('the controller hands the view the Hindi canonical', $base . 'hi/neeli-cycle_i' . $item, $r['canonical']);
pin('the head prints that canonical and the listing\'s two languages plus x-default', array(
    '<link rel="canonical" href="' . $base . 'hi/neeli-cycle_i' . $item . '">',
    '<link rel="alternate" hreflang="en-US" href="' . $base . 'blue-bike_i' . $item . '">',
    '<link rel="alternate" hreflang="hi-IN" href="' . $base . 'hi/neeli-cycle_i' . $item . '">',
    '<link rel="alternate" hreflang="x-default" href="' . $base . 'blue-bike_i' . $item . '">',
), hreflang_head_links($r['head']));

harness_section('a static page under /hi/');
$r = hreflang_visit(static fn () => new HreflangPage(), '/hi/about-p' . $page, array('page' => 'page', 'id' => (string) $page));
pin('the controller hands the view the Hindi canonical', $base . 'hi/about-p' . $page, $r['canonical']);
pin('both languages and x-default', array('en-US', 'hi-IN', 'x-default'), array_keys($r['hreflang']));

harness_section('a category page');
$r = hreflang_visit(static fn () => new HreflangSearch(), '/hi/vahan', array('page' => 'search', 'sCategory' => 'vahan'));
pin('no redirect', '', $r['redirect']);
pin('each language with its slug, then x-default', array(
    'en-US'     => $base . 'vehicles',
    'hi-IN'     => $base . 'hi/vahan',
    'x-default' => $base . 'vehicles',
), $r['hreflang']);
pin('the head prints the three', 3, substr_count($r['head'], 'rel="alternate" hreflang='));
$r = hreflang_visit(static fn () => new HreflangSearch(), '/hi/search/category,vahan/sOrder,i_price', array('page' => 'search', 'sCategory' => 'vahan', 'sOrder' => 'i_price'));
pin('sorted, it is the same category page: no redirect and the same set', array('', 3), array($r['redirect'], count($r['hreflang'])));

harness_section('other searches announce nothing');
$none = static function (string $uri, array $get): array {
    $r = hreflang_visit(static fn () => new HreflangSearch(), $uri, $get);

    return array($r['redirect'], $r['hreflang']);
};
pin('a category with a keyword', array('', array()), $none('/hi/search/category,vahan/pattern,bike', array('page' => 'search', 'sCategory' => 'vahan', 'sPattern' => 'bike')));
pin('page 2 of a category', array('', array()), $none('/hi/vahan/2', array('page' => 'search', 'sCategory' => 'vahan', 'iPage' => '2')));
pin('a category feed', array('', array()), $none('/hi/search/category,vahan/sFeed,rss', array('page' => 'search', 'sCategory' => 'vahan', 'sFeed' => 'rss')));

harness_section('friendly URLs off');
Preference::getInstance()->set('rewriteEnabled', '0');
$r = hreflang_visit(static fn () => new HreflangSearch(), '/index.php?page=search&sCategory=' . $category . '&lang=hi', array());
pin('the page in Hindi is not redirected to itself', '', $r['redirect']);
pin('a category by id announces each language with ?lang=', array(
    'en-US'     => $base . 'index.php?page=search&sCategory=' . $category,
    'hi-IN'     => $base . 'index.php?page=search&sCategory=' . $category . '&lang=hi',
    'x-default' => $base . 'index.php?page=search&sCategory=' . $category,
), $r['hreflang']);
$r = hreflang_visit(static fn () => new HreflangSearch(), '/index.php?page=search&sCategory=' . $category . '&sPattern=bike&lang=hi', array());
pin('with a keyword, none', array('', array()), array($r['redirect'], $r['hreflang']));
Preference::getInstance()->set('rewriteEnabled', '1');

LanguageAlternates::reset();
$result = harness_result();
ob_end_flush();
exit($result);
