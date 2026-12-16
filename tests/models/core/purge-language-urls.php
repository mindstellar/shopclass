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
 * The purge list for an edited listing, page or category holds every language version: the
 * prefixed paths with friendly URLs on, the `lang=` forms with them off, each with its own title.
 * Usage: php tests/models/core/purge-language-urls.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\cache\PurgeUrls;

$admin = api_admin_boot('osc_models_purge_language_urls');
scratchdb_pin_site_mode($admin, 'classifieds');

$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_locale($admin, 'es_ES', 'Espanol');
seed_locale($admin, 'en_GB', 'British');
osc_invalidate_locale_cache();
foreach ([
    'language'           => 'en_US',
    'language_prefixes'  => '{"es_ES":{"p":"es"},"en_GB":{"p":"en-gb"}}',
    'rewrite_item_url'   => '{ITEM_TITLE}_i{ITEM_ID}',
    'rewrite_page_url'   => '{PAGE_SLUG}-p{PAGE_ID}',
    'rewrite_cat_url'    => '{CATEGORIES}',
    'rewrite_search_url' => 'search',
    'rewrite_user_profile' => 'user/profile',
] as $k => $v) {
    Preference::getInstance()->replace($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();

$cat  = seed_category($admin, 'Motors');
$user = seed_user($admin, 'sue', 'sue@example.test');
$id   = seed_item($admin, $cat, $user, 'Red bike');
seed_exec($admin, "INSERT INTO {$p}t_item_description (fk_i_item_id, fk_c_locale_code, s_title, s_description) VALUES (?, 'es_ES', 'Bici roja', 'x')", 'i', [$id]);
$page = seed_page($admin, 'about', 'About us');
seed_exec($admin, "INSERT INTO {$p}t_pages_description (fk_i_pages_id, fk_c_locale_code, s_title, s_text) VALUES (?, 'es_ES', 'Sobre', 'x')", 'i', [$page]);

$friendly = static function (bool $on): void {
    Preference::getInstance()->replace('rewriteEnabled', $on ? '1' : '0');
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$item = static fn (): array => Item::getInstance()->findByPrimaryKey($id);
$sorted = static function (array $urls): array {
    sort($urls);

    return $urls;
};

harness_section('friendly URLs on');
$friendly(true);
test_locale('es_ES');
$urls = PurgeUrls::item($item());
foreach ([
    'the listing in English'           => "http://localhost/red-bike_i{$id}",
    'the listing in Spanish, its own title' => "http://localhost/es/bici-roja_i{$id}",
    'the listing in British English'   => "http://localhost/en-gb/red-bike_i{$id}",
    'the home page in Spanish'         => 'http://localhost/es/',
    'the category in Spanish'          => 'http://localhost/es/motors',
    'the seller profile in Spanish'    => 'http://localhost/es/user/profile/sue',
] as $label => $url) {
    check($label, in_array($url, $urls, true), implode("\n", $urls));
}
check('no listing URL in another language carries no prefix twice', !preg_grep('~/es/(es|en-gb)/~', $urls), implode("\n", $urls));
pin('the request language is restored', 'es_ES', osc_current_user_locale());
test_locale(null);
pin('the same list from any request language', $sorted($urls), $sorted(PurgeUrls::item($item())));

$pageRow = Page::getInstance()->findByPrimaryKey($page);
pin('the page in each language', $sorted([
    'http://localhost/',
    'http://localhost/es/',
    'http://localhost/en-gb/',
    "http://localhost/about-p{$page}",
    "http://localhost/es/about-p{$page}",
    "http://localhost/en-gb/about-p{$page}",
]), $sorted(PurgeUrls::page($pageRow)));
pin('the category in each language', $sorted([
    'http://localhost/',
    'http://localhost/es/',
    'http://localhost/en-gb/',
    'http://localhost/motors',
    'http://localhost/es/motors',
    'http://localhost/en-gb/motors',
]), $sorted(PurgeUrls::category($cat)));

harness_section('friendly URLs off');
$friendly(false);
$urls = PurgeUrls::item($item());
foreach ([
    'the listing, default language' => "http://localhost/index.php?page=item&id={$id}",
    'the listing, lang=es'          => "http://localhost/index.php?page=item&id={$id}&lang=es",
    'the listing, lang=en-gb'       => "http://localhost/index.php?page=item&id={$id}&lang=en-gb",
    'the home page, lang=es'        => 'http://localhost/?lang=es',
    'the category, lang=es'         => "http://localhost/index.php?page=search&sCategory={$cat}&lang=es",
] as $label => $url) {
    check($label, in_array($url, $urls, true), implode("\n", $urls));
}
pin('the page, lang= forms', $sorted([
    'http://localhost/',
    'http://localhost/?lang=es',
    'http://localhost/?lang=en-gb',
    "http://localhost/index.php?page=page&id={$page}",
    "http://localhost/index.php?page=page&id={$page}&lang=es",
    "http://localhost/index.php?page=page&id={$page}&lang=en-gb",
]), $sorted(PurgeUrls::page($pageRow)));

harness_section('one language');
$admin->query("UPDATE {$p}t_locale SET b_enabled = 0 WHERE pk_c_code <> 'en_US'");
osc_invalidate_locale_cache();
scratchdb_forget_cache();
View::getInstance()->_exportVariableToView('locales', OSCLocale::getInstance()->listAllEnabled());
$friendly(true);
pin('only the default URLs', $sorted([
    'http://localhost/',
    'http://localhost/motors',
]), $sorted(PurgeUrls::category($cat)));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
