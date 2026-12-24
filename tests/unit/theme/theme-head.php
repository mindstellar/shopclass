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
 * Pins what core prints into <head> and onto <body>.
 *
 * osc_head() ends by running the `header` hook, which is where every enqueued
 * stylesheet and script lives, along with the robots meta. Both directions of
 * getting that wrong are silent in a way a page still renders through: running
 * it twice ships every asset twice, and dropping it ships an unstyled page with
 * no robots meta and no plugin output at all.
 *
 * The parts are opt-out, and a theme that declares nothing gets all of them --
 * so a theme adopting osc_head() without a declaration must still get a title.
 *
 * Body classes reach a class attribute, and one of them is built from a static
 * page's internal name, which an admin types.
 *
 * DB-free. Usage:  php tests/unit/theme/theme-head.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

mkdir(osc_themes_path() . 'fixture');
file_put_contents(osc_themes_path() . 'fixture/index.php', "<?php\n/*\nTheme Name: Fixture\nVersion: 1.0.0\n*/\n");
osc_set_preference('theme', 'fixture');
osc_set_preference('pageTitle', 'Example Site');
WebThemes::init();
test_locales(array('en_US', array('pk_c_code' => 'ar_SA', 's_direction' => 'rtl')));

// No search here names a category, and the real one reads them all when it is made.
test_instance(Category::class, new class () extends Category {
    public function __construct()
    {
    }
});

$GLOBALS['hookRuns'] = 0;
osc_add_hook('header', static function (): void {
    $GLOBALS['hookRuns']++;
});

/** The address query of each page a test names. */
const PAGES = array(
    'home'            => array(),
    'search'          => array('page' => 'search'),
    'item'            => array('page' => 'item', 'id' => '7'),
    'item-post'       => array('page' => 'item', 'action' => 'item_add'),
    'contact'         => array('page' => 'contact'),
    'login'           => array('page' => 'login'),
    'register'        => array('page' => 'register', 'action' => 'register'),
    'public-profile'  => array('page' => 'user', 'action' => 'pub_profile', 'id' => '5'),
    'dashboard'       => array('page' => 'user', 'action' => 'dashboard'),
    'profile'         => array('page' => 'user', 'action' => 'profile'),
    'items'           => array('page' => 'user', 'action' => 'items'),
    'alerts'          => array('page' => 'user', 'action' => 'alerts'),
    'change-email'    => array('page' => 'user', 'action' => 'change_email'),
    'change-password' => array('page' => 'user', 'action' => 'change_password'),
    'change-username' => array('page' => 'user', 'action' => 'change_username'),
    'messages'        => array('page' => 'messages'),
    'static-page'     => array('page' => 'page', 'id' => '4'),
);

/** Open a page, with more of the address. */
$open = static function (string $page, array $query = array()): void {
    test_visit((PAGES[$page] ?? array()) + $query);
    if ($page === '404') {
        Rewrite::getInstance()->set_location('error');
    }
};
/** What a controller hands the page. */
$give = static function (array $values): void {
    foreach ($values as $name => $value) {
        View::getInstance()->_exportVariableToView($name, $value);
    }
};
$give(array(
    'canonical' => 'https://example.test/here',
    'items'     => array(),
    'item'      => array('pk_i_id' => '7', 's_category_name' => 'Bikes', 's_city' => '', 's_region' => '', 'locale' => array('en_US' => array('s_title' => 'A listing "quoted" & sold', 's_description' => 'A description.'))),
));

$supports = \mindstellar\theme\ThemeSupports::getInstance();

/** Capture what osc_head() prints. */
$head = static function (): string {
    $GLOBALS['hookRuns'] = 0;
    ob_start();
    osc_head();

    return (string) ob_get_clean();
};

harness_section('osc_head(): a theme that declares nothing gets everything');
$open('item');
// The API tag is printed once a request, so the page that declines it has to come first.
osc_add_theme_support('head', array('api' => false));
$withoutApi = $head();
$supports->reset();
$out = $head();
check('charset', strpos($out, '<meta charset="utf-8">') !== false);
check('viewport', strpos($out, 'name="viewport"') !== false);
check('title', strpos($out, '<title>') !== false);
check('description', strpos($out, 'name="description" content="A description."') !== false);
check('canonical', strpos($out, 'rel="canonical" href="https://example.test/here"') !== false);
check('feed', strpos($out, 'application/rss+xml') !== false);
check('the API meta tag', strpos($out, 'name="shopclass-api"') !== false);
pin('the header hook ran exactly once', 1, $GLOBALS['hookRuns']);

harness_section('osc_head(): the title is escaped');
// meta_title() returns whatever an item was named, unescaped.
check(
    'quotes and ampersands do not reach the markup raw',
    strpos($head(), '<title>A listing &quot;quoted&quot; &amp; sold - Example Site</title>') !== false
);

harness_section('osc_head(): an empty part prints nothing rather than an empty tag');
$open('home');
$out = $head();
check('no empty description', strpos($out, 'name="description"') === false);
check('no empty keywords', strpos($out, 'name="keywords"') === false);

harness_section('osc_head(): parts are opt-out, one at a time');
$open('item');
foreach (array('charset', 'viewport', 'title', 'description', 'canonical', 'feed', 'api') as $part) {
    $supports->reset();
    osc_add_theme_support('head', array($part => false));
    $out    = $part === 'api' ? $withoutApi : $head();
    $marker = array(
        'charset'     => '<meta charset',
        'viewport'    => 'name="viewport"',
        'title'       => '<title>',
        'description' => 'name="description"',
        'canonical'   => 'rel="canonical"',
        'feed'        => 'application/rss+xml',
        'api'         => 'name="shopclass-api"',
    );
    check('"' . $part . '" can be declined', strpos($out, $marker[$part]) === false);
    pin('and the header hook still runs once without ' . $part, 1, $GLOBALS['hookRuns']);
}

harness_section('osc_head(): the share tags and JSON-LD are parts too');
$open('home');
$supports->reset();
$out = $head();
check('a theme that declared nothing gets neither', strpos($out, 'og:') === false && strpos($out, 'ld+json') === false);
osc_add_theme_support('head');
$out = $head();
check('nor does one that declared head support alone', strpos($out, 'og:') === false && strpos($out, 'ld+json') === false);
$supports->reset();
osc_add_theme_support('head', array('social' => true, 'jsonld' => true));
$out = $head();
preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $out, $ld);
$graph = count($ld[1]) === 1 ? json_decode($ld[1][0], true) : null;
check('a theme that asks for both gets og:title and one JSON-LD script', strpos($out, '<meta property="og:title"') !== false && count($ld[1]) === 1);
check('the script decodes to one @graph', is_array($graph) && isset($graph['@graph']) && count($graph) === 2);
$supports->reset();
osc_add_theme_support('head', array('jsonld' => true));
check('"jsonld" alone prints no share tags', strpos($head(), '<meta property="og:') === false && strpos($head(), 'ld+json') !== false);
$supports->reset();
osc_add_theme_support('head', array('social' => true));
check('"social" alone prints no script', strpos($head(), 'ld+json') === false && strpos($head(), '<meta property="og:title"') !== false);
$supports->reset();
osc_add_theme_support('head', array('social' => false, 'jsonld' => false));
check('both declined: no share tag and no script', strpos($head(), 'og:') === false && strpos($head(), '<script') === false);
$supports->reset();

harness_section('osc_head(): a bare declaration still means everything');
$supports->reset();
osc_add_theme_support('head');
check('title survives a bare true', strpos($head(), '<title>') !== false);

harness_section('osc_head(): the search feed points at the current search');
$supports->reset();
$open('search', array('sPattern' => 'cars'));
check('results page feeds the search', strpos($head(), 'href="http://localhost/index.php?page=search&amp;sPattern=cars&amp;sFeed=rss"') !== false);
$open('item');
check('everywhere else feeds the site', strpos($head(), 'href="http://localhost/index.php?page=search&amp;sFeed=rss"') !== false);

harness_section('osc_head(): rel=prev / rel=next on a paged results page');
$supports->reset();
/** A results page: $page counts from 0, the iPage in the address from 1. */
$results = static function (int $page, int $total) use ($open, $give): void {
    $open('search', array('sPattern' => 'cars') + ($page > 0 ? array('iPage' => (string) ($page + 1)) : array()));
    $give(array('search_page' => $page, 'search_total_pages' => $total));
};

// Page 0 is the first page, so it has no predecessor.
$results(0, 3);
$h = $head();
check('the first page has no rel=prev', strpos($h, 'rel="prev"') === false);
check('...but does have rel=next, to page 2', strpos($h, '<link rel="next" href="http://localhost/index.php?page=search&amp;sPattern=cars&amp;iPage=2">') !== false);

$results(1, 3);
$h = $head();
check('page 2 points back to page 1, which has no page number', strpos($h, '<link rel="prev" href="http://localhost/index.php?page=search&amp;sPattern=cars">') !== false);
check('...and forward to page 3', strpos($h, '<link rel="next" href="http://localhost/index.php?page=search&amp;sPattern=cars&amp;iPage=3">') !== false);

$results(2, 3);
$h = $head();
check('the last page points back to page 2', strpos($h, '<link rel="prev" href="http://localhost/index.php?page=search&amp;sPattern=cars&amp;iPage=2">') !== false);
check('...and nowhere forward', strpos($h, 'rel="next"') === false);

// One page of results is not a sequence.
$results(0, 1);
$h = $head();
check('a single page of results gets neither', strpos($h, 'rel="next"') === false && strpos($h, 'rel="prev"') === false);

$open('item');
$give(array('search_page' => 1, 'search_total_pages' => 3));
check('a listing page gets neither', strpos($head(), 'rel="next"') === false);

$results(1, 3);
check('...while the same values on a results page give one', strpos($head(), 'rel="next"') !== false);
$supports->reset();
osc_add_theme_support('head', array('pagination' => false));
check('a theme can opt out', strpos($head(), 'rel="next"') === false);
$supports->reset();
$open('item');

harness_section('osc_language_attributes()');
pin('an underscore locale is written with a hyphen', 'lang="en-US" dir="ltr"', osc_language_attributes(false));
test_locale('ar_SA');
pin('and a right-to-left locale says so', 'lang="ar-SA" dir="rtl"', osc_language_attributes(false));
test_locale(null);

harness_section('osc_body_class(): one class per page');
$expected = array(
    'home'           => 'home',
    'search'         => 'search',
    'item'           => 'item',
    'item-post'      => 'item-post',
    'contact'        => 'contact',
    'login'          => 'login',
    'register'       => 'register',
    '404'            => 'error-404',
    'public-profile' => 'user-public-profile',
);
foreach ($expected as $page => $class) {
    // '404' is a numeric key, which PHP stores as an int.
    $open((string) $page);
    check($page . ' -> ' . $class, in_array($class, osc_body_class_list(), true));
}

harness_section('osc_body_class(): every account view also carries "user"');
foreach (array('dashboard', 'profile', 'items', 'alerts', 'change-email', 'change-password',
               'change-username') as $page) {
    $open($page);
    check($page . ' is inside the account area', in_array('user', osc_body_class_list(), true));
}
$open('item');
check('a listing is not', !in_array('user', osc_body_class_list(), true));

harness_section('osc_body_class(): the messages pages');
$open('messages');
$classes = osc_body_class_list();
check('the inbox is in the account area and tagged messages', in_array('user', $classes, true) && in_array('messages', $classes, true));
check('the inbox is not a chat', !in_array('messages-chat', $classes, true));
$open('messages', array('action' => 'thread', 'id' => '7'));
check('a conversation is also messages-chat', in_array('messages-chat', osc_body_class_list(), true));
$open('item');
check('other pages carry neither', array_intersect(array('messages', 'messages-chat'), osc_body_class_list()) === array());

harness_section('osc_body_class(): a static page carries its slug');
$open('static-page');
$give(array('page' => array('pk_i_id' => '4', 's_internal_name' => 'about-us')));
$classes = osc_body_class_list();
check('page', in_array('page', $classes, true));
check('page-about-us', in_array('page-about-us', $classes, true));
// The slug is typed by an admin and lands in a class attribute.
$give(array('page' => array('pk_i_id' => '4', 's_internal_name' => 'About Us" onload="x')));
check(
    'a slug that could break out of the attribute is flattened',
    in_array('page-about-us--onload--x', osc_body_class_list(), true)
);

harness_section('osc_body_class(): who is looking');
$open('home');
check('logged-out', in_array('logged-out', osc_body_class_list(), true));
test_sign_in_user(array());
$classes = osc_body_class_list();
check('logged-in', in_array('logged-in', $classes, true));
check('and not both', !in_array('logged-out', $classes, true));
check('locale', in_array('lang-en-us', $classes, true));
check('theme', in_array('theme-fixture', $classes, true));
WebThemes::getInstance()->setCurrentTheme('previewed');
check('a theme preview names the previewed theme', in_array('theme-previewed', osc_body_class_list(), true));
WebThemes::getInstance()->setCurrentTheme('fixture');
check('no rtl on a left-to-right locale', !in_array('rtl', $classes, true));
test_locale('ar_SA');
check('rtl', in_array('rtl', osc_body_class_list(), true));
test_locale(null);

harness_section('osc_body_class(): extras and the filter');
check('a caller string is added', in_array('mine', osc_body_class_list('mine'), true));
check('several are', in_array('two', osc_body_class_list('one two'), true));
$plugin = static function (array $classes): array {
    $classes[] = 'from-a-plugin';

    return $classes;
};
osc_add_filter('body_class', $plugin);
check('a plugin adds one', in_array('from-a-plugin', osc_body_class_list(), true));
osc_remove_filter('body_class', $plugin);
$plugin = static fn (): string => 'not-a-list';
osc_add_filter('body_class', $plugin);
check('a filter returning junk is ignored', in_array('home', osc_body_class_list(), true));
osc_remove_filter('body_class', $plugin);

harness_section('osc_body_class(): the attribute, not just the value');
$open('home');
$attr = osc_body_class('', false);
check('prints class="..."', strpos($attr, 'class="home ') === 0);

exit(harness_result());
