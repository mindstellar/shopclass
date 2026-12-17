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
 * A category page registers its address and hreflang entry per language, each with that
 * language's slug.
 *
 * Usage:  php tests/models/language/category-hreflang.php
 *         php tests/run-models.php category-hreflang
 */

define('WEB_PATH', 'http://cat.test/');

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\language\LanguageAlternates;

$admin = scratchdb_session('osc_models_category_hreflang');

$p  = DB_TABLE_PREFIX;
$en = seed_locale($admin);
$hi = seed_locale($admin, 'hi_IN', 'Hindi');
$id = seed_category($admin, 'Vehicles', null, $en);
seed_exec($admin, "INSERT INTO {$p}t_category_description (fk_i_category_id, fk_c_locale_code, s_name, s_description, s_slug) VALUES (?, ?, ?, '', ?)", 'isss', array($id, $hi, 'Vahan', 'vahan'));
osc_set_preference('language', $en);
osc_set_preference('rewriteEnabled', '1');
osc_set_preference('rewrite_cat_url', '{CATEGORIES}');
osc_set_preference('rewrite_search_url', 'search');
osc_set_preference('language_prefixes', '{"hi_IN":{"p":"hi"}}');
\mindstellar\cache\CacheManager::getInstance()->flush();
mindstellar\cache\CacheGroup::forgetGenerations();

LanguageAlternates::forCategory(['pk_i_id' => $id, 's_slug' => 'vehicles', 'locale' => ['hi_IN' => ['s_slug' => 'vahan']]]);
$list = array_column(LanguageAlternates::hreflang(), 'url', 'locale');

pin('the default language uses its slug', true, str_ends_with($list['en-US'] ?? '', '/vehicles'));
pin('Hindi uses its prefix and slug', true, str_ends_with($list['hi-IN'] ?? '', '/hi/vahan'));
pin('x-default is the default language', $list['en-US'] ?? null, $list['x-default'] ?? '');
pin('the switcher link has the Hindi slug', true, str_ends_with(LanguageAlternates::urlFor('hi_IN'), '/hi/vahan'));

harness_section('a permalink that starts with the slug: the language goes in ?lang=');
osc_set_preference('rewrite_cat_url', '{CATEGORY_SLUG}');
LanguageAlternates::forCategory(['pk_i_id' => $id, 's_slug' => 'vehicles', 'locale' => ['hi_IN' => ['s_slug' => 'vahan']]]);
$list = array_column(LanguageAlternates::hreflang(), 'url', 'locale');
pin('Hindi uses its own slug', osc_base_url() . 'vahan?lang=hi', $list['hi-IN'] ?? '');
pin('the switcher link too', osc_base_url() . 'vahan?lang=hi', LanguageAlternates::urlFor('hi_IN'));
LanguageAlternates::forCategory(['pk_i_id' => $id, 's_slug' => 'vehicles', 'locale' => ['hi_IN' => ['s_slug' => '']]]);
pin('a language with no slug of its own uses the category slug', osc_base_url() . 'vehicles?lang=hi', LanguageAlternates::urlFor('hi_IN'));

LanguageAlternates::reset();
if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
