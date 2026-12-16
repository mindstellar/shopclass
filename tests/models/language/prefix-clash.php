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
 * A language prefix equal to a route, a root category or (when pages sit at the root) a static
 * page is refused. System info lists clashes that exist already.
 *
 * Usage:  php tests/models/language/prefix-clash.php
 *         php tests/run-models.php prefix-clash
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\exception\ConflictException;
use mindstellar\language\LanguagePrefixes;
use mindstellar\language\LanguageService;
use mindstellar\routing\ReservedSlugs;

$admin = scratchdb_session('osc_models_prefix_clash');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
$root = seed_category($admin, 'Es', null);
seed_category($admin, 'Inner', $root);
$admin->query("INSERT INTO {$p}t_pages (s_internal_name, dt_pub_date) VALUES ('de', NOW()), ('about-us', NOW())");

osc_set_preference('rewrite_search_url', 'search');
osc_set_preference('rewrite_page_url', '{PAGE_SLUG}-p{PAGE_ID}');
osc_set_preference('rewrite_cat_url', '{CATEGORIES}');
osc_set_preference('language_prefixes', '');

harness_section('what a new prefix may take');
pin('free', null, ReservedSlugs::prefixClash('fr'));
pin('a fixed name', 'fixed', ReservedSlugs::prefixClash('sitemap'));
pin('a route', 'route', ReservedSlugs::prefixClash('search'));
pin('a root category', 'category', ReservedSlugs::prefixClash('es'));
pin('the category match ignores case', 'category', ReservedSlugs::prefixClash('ES'));
pin('a child category is no clash', null, ReservedSlugs::prefixClash('inner'));
pin('a page is no clash while pages carry an id', null, ReservedSlugs::prefixClash('de'));
osc_set_preference('rewrite_page_url', '{PAGE_SLUG}');
pin('a page is a clash when pages sit at the root', 'page', ReservedSlugs::prefixClash('de'));
pin('...only the page named so', null, ReservedSlugs::prefixClash('about'));
check('the message names what clashes', str_contains(ReservedSlugs::prefixMessage('es', 'category'), 'category'));
osc_set_preference('rewrite_page_url', '{PAGE_SLUG}-p{PAGE_ID}');

harness_section('clashes that exist already');
osc_set_preference('language_prefixes', json_encode(array(
    'es_ES' => array('p' => 'es'),
    'de_DE' => array('p' => 'de'),
    'fr_FR' => array('p' => 'fr'),
    'it_IT' => array('p' => 'search'),
)));
$found = ReservedSlugs::conflicts()['prefixes'];
sort($found);
pin('listed with what they clash with', array('de (page)', 'es (category)', 'search (route)'), array_values(array_unique($found)));

harness_section('the languages screen checks the same clashes');
seed_locale($admin, 'es_ES', 'Spanish');
seed_locale($admin, 'fr_FR', 'French');
osc_set_preference('language', 'en_US');
osc_set_preference('language_prefixes', '');
osc_invalidate_locale_cache();
$service = LanguageService::make();
check('enabling gives a prefix', $service->syncPrefixes());
$synced = LanguagePrefixes::load();
pin('es_ES skips "es", a root category', 'es-es', $synced->prefixFor('es_ES'));
pin('fr_FR takes its language part', 'fr', $synced->prefixFor('fr_FR'));
$refused = static function (string $prefix) use ($service): ?string {
    try {
        $service->setPrefix('fr_FR', $prefix);
    } catch (ConflictException $e) {
        return $e->getMessage();
    }

    return null;
};
check('a rename to a root category is refused', str_contains((string) $refused('es'), 'category'));
osc_set_preference('rewrite_search_url', 'srh');
check('a rename to a route is refused', str_contains((string) $refused('srh'), 'page address'));
pin('the prefix is unchanged', 'fr', LanguagePrefixes::load()->prefixFor('fr_FR'));
pin('a free rename saves', array(true, 'fra'), array($service->setPrefix('fr_FR', 'fra'), LanguagePrefixes::load()->prefixFor('fr_FR')));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
