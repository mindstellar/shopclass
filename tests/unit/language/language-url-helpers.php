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
 * Pins the theme language helpers: osc_home_url() gives the front page in a language and
 * osc_language_field() prints the hidden lang field for any language but the default.
 *
 * DB-free.  Usage:  php tests/unit/language/language-url-helpers.php
 */

define('WEB_PATH', 'http://example.com/');
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\language\LanguagePrefixes;
use mindstellar\language\RequestLocale;

osc_set_preference('language', 'en_US');
osc_set_preference('rewriteEnabled', '1');
test_locales(array('en_US', 'es_ES'));
osc_set_preference('rewrite_item_url', '{ITEM_TITLE}_i{ITEM_ID}');
osc_set_preference('rewrite_page_url', '{PAGE_SLUG}-p{PAGE_ID}');
osc_set_preference(LanguagePrefixes::PREFERENCE, (string) json_encode(array(
    'es_ES' => array('p' => 'es', 'old' => array()),
)));

harness_section('osc_home_url()');
pin('the default language has no prefix', 'http://example.com/', osc_home_url());
pin('a named language gets its prefix', 'http://example.com/es/', osc_home_url('es_ES'));
pin('the current language', 'http://example.com/es/', RequestLocale::run('es_ES', static fn (): string => osc_home_url()));

pin(
    'the menu Home item follows the language',
    'http://example.com/es/',
    RequestLocale::run('es_ES', static fn (): string => (string) (\mindstellar\menu\MenuService::coreBuiltin('home')['url'] ?? ''))
);

harness_section('osc_language_field()');
pin('no field for the default language', '', osc_language_field());
pin(
    'the prefix for another language',
    '<input type="hidden" name="lang" value="es" />',
    RequestLocale::run('es_ES', static fn (): string => osc_language_field())
);

harness_section('page links in a language');
pin('an empty locale is the current language', 'http://example.com/es/about-p3', RequestLocale::run('es_ES', static fn (): string => \mindstellar\pages\PageQuery::siteUrl(3, 'about', 'about', '')));
pin('a named language', 'http://example.com/es/about-p3', \mindstellar\pages\PageQuery::siteUrl(3, 'about', 'about', 'es_ES'));
pin('the default language', 'http://example.com/about-p3', \mindstellar\pages\PageQuery::siteUrl(3, 'about', 'about', 'en_US'));

harness_section('hreflang of the current page');
$alt = \mindstellar\language\LanguageAlternates::class;
$alt::reset();
pin('a page that announces nothing has none', [], $alt::hreflang());
$alt::announceAll();
$_SERVER['REQUEST_URI'] = '/es/';
pin('the front page lists every language and x-default', ['en-US', 'es-ES', 'x-default'], array_column($alt::hreflang(), 'locale'));
pin('x-default is the default language', 'http://example.com/', $alt::hreflang()[2]['url']);
$alt::reset();
$row = static fn (array $texts): array => ['pk_i_id' => 7, 's_title' => 'Van', 'fk_i_category_id' => 1, 'locale' => $texts];
$alt::forItem($row(['en_US' => ['s_title' => 'Van'], 'es_ES' => ['s_title' => 'Furgoneta']]));
pin('a listing with two texts lists both', ['en-US', 'es-ES', 'x-default'], array_column($alt::hreflang(), 'locale'));
$alt::forItem($row(['en_US' => ['s_title' => 'Van'], 'es_ES' => ['s_title' => '']]));
pin('a listing with one text lists none', [], $alt::hreflang());
pin('but the switcher still has a link for the other language', true, str_contains($alt::urlFor('es_ES'), '/es/'));
$alt::forPage(['pk_i_id' => 3, 's_internal_name' => 'about', 'locale' => ['en_US' => ['s_title' => 'About']]]);
pin('a page with one text lists none', [], $alt::hreflang());
$alt::reset();

harness_section('REST seo in a language');
$seo = \mindstellar\seo\SeoResolver::fromSite();
pin('home in Spanish is the Spanish front page', 'http://example.com/es/', $seo->home('es_ES')['canonical']);
pin('home has the full set', ['http://example.com/', 'http://example.com/es/', 'http://example.com/'], array_column($seo->home('es_ES')['hreflang'], 'url'));

harness_section('mail links');
pin('a mail built in Spanish links the Spanish site', true, str_contains(RequestLocale::run('es_ES', static fn (): string => (string) \mindstellar\mail\Mailer::beauty('{WEB_URL}', [[], []])), 'http://example.com/es/'));

exit(harness_result());
