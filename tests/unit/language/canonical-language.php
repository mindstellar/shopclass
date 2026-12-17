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
 * The head prints one hreflang set, and a page's canonical is in a language it has text in.
 *
 * DB-free.  Usage:  php tests/unit/language/canonical-language.php
 */

define('WEB_PATH', 'http://example.com/');
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\language\LanguageAlternates as Alt;
use mindstellar\language\LanguagePrefixes;
use mindstellar\language\RequestLocale;

osc_set_preference('language', 'en_US');
osc_set_preference('rewriteEnabled', '1');
osc_set_preference('rewrite_item_url', '{ITEM_TITLE}_i{ITEM_ID}');
osc_set_preference('rewrite_page_url', '{PAGE_SLUG}-p{PAGE_ID}');
test_locales(array('en_US', 'hi_IN'));
osc_set_preference(LanguagePrefixes::PREFERENCE, (string) json_encode(array('hi_IN' => array('p' => 'hi', 'old' => array()))));
$_SERVER['REQUEST_URI'] = '/';

/** What osc_head() prints for the hreflang part. */
$head = static function (): string {
    ob_start();
    osc_head();

    return (string) ob_get_clean();
};
$links = static fn (string $html): int => substr_count($html, 'rel="alternate" hreflang=');

harness_section('hreflang in the head');
Alt::reset();
pin('a page that announces nothing prints none', 0, $links($head()));
Alt::announceAll();
$out = $head();
pin('the front page prints a link per language and x-default', 3, $links($out));
check('the Hindi link', str_contains($out, '<link rel="alternate" hreflang="hi-IN" href="http://example.com/hi/">'));
check('x-default is the default language', str_contains($out, 'hreflang="x-default" href="http://example.com/"'));
\mindstellar\theme\ThemeSupports::getInstance()->reset();
osc_add_theme_support('head', array('hreflang' => false));
pin('a theme can opt out', 0, $links($head()));
\mindstellar\theme\ThemeSupports::getInstance()->reset();

harness_section('canonical of a listing');
$item = static fn (array $texts): array => array('pk_i_id' => 7, 's_title' => 'Van', 'fk_i_category_id' => 1, 'locale' => $texts);
Alt::forItem($item(array('en_US' => array('s_title' => 'Van'), 'hi_IN' => array('s_title' => 'Gaadi'))));
pin('English', 'http://example.com/van_i7', Alt::canonicalUrl());
pin('Hindi', 'http://example.com/hi/gaadi_i7', RequestLocale::run('hi_IN', static fn (): string => Alt::canonicalUrl()));
Alt::forItem($item(array('en_US' => array('s_title' => 'Van'), 'hi_IN' => array('s_title' => ''))));
$hi = RequestLocale::run('hi_IN', static fn (): string => Alt::canonicalUrl());
pin('a listing with no Hindi text is canonical to its English URL', 'http://example.com/van_i7', $hi);
pin('and announces no Hindi entry', array(), Alt::hreflang());
Alt::forItem($item(array('en_US' => array('s_title' => ''), 'hi_IN' => array('s_title' => 'Gaadi'))));
pin('a listing with only Hindi text is canonical to the Hindi URL', 'http://example.com/hi/gaadi_i7', Alt::canonicalUrl());

harness_section('canonical of a static page');
Alt::forPage(array('pk_i_id' => 3, 's_internal_name' => 'about', 'locale' => array('en_US' => array('s_title' => 'About'))));
pin('one text: canonical is that text', 'http://example.com/about-p3', RequestLocale::run('hi_IN', static fn (): string => Alt::canonicalUrl()));
pin('and no hreflang', array(), Alt::hreflang());

harness_section('friendly URLs off');
osc_set_preference('rewriteEnabled', '0');
Alt::reset();
Alt::announceAll();
$_SERVER['REQUEST_URI'] = '/';
check('the Hindi canonical and hreflang carry ?lang=', str_contains(RequestLocale::run('hi_IN', static fn (): string => Alt::canonicalUrl()), 'lang=hi'));
$printed = $head();
check('the head prints it', str_contains($printed, 'hreflang="hi-IN" href="http://example.com/?lang=hi"'));
Alt::reset();
$_SERVER['REQUEST_URI'] = '/index.php?page=search&sCategory=3&lang=hi';
pin('a page with no addresses of its own drops ?lang= for the default language and keeps the rest', 'http://example.com/index.php?page=search&sCategory=3', Alt::urlFor('en_US'));
pin('and carries it once for Hindi', 'http://example.com/index.php?page=search&sCategory=3&lang=hi', Alt::urlFor('hi_IN'));
$_SERVER['REQUEST_URI'] = '/';

Alt::reset();
exit(harness_result());
