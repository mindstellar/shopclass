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
 * The shared Category model answers in the language of the request, also when the request
 * language is switched in the middle of a page, without an extra query on a one-language page.
 *
 * Usage:  php tests/models/category/category-language.php
 *         php tests/run-models.php category-language
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\cache\CacheGroup;
use mindstellar\language\RequestLocale;
use mindstellar\routing\CoreRoutes;

$admin = scratchdb_session('osc_models_category_language');

$p      = DB_TABLE_PREFIX;
$locale = seed_locale($admin);
$hindi  = seed_locale($admin, 'hi_IN', 'Hindi');
$cat    = seed_category($admin, 'Vehicles', null, $locale);
seed_exec($admin, "INSERT INTO {$p}t_category_description (fk_i_category_id, fk_c_locale_code, s_name, s_description, s_slug) VALUES (?, ?, ?, '', ?)", 'isss', array($cat, $hindi, 'Vahan', 'vahan'));

\mindstellar\cache\CacheManager::getInstance()->flush();
CacheGroup::forgetGenerations();
$reset = new ReflectionProperty('Category', 'instance');
if (PHP_VERSION_ID < 80100) {
    $reset->setAccessible(true);
}
$reset->setValue(null, null);
RequestLocale::reset();

$default = CoreRoutes::categoryPath($cat);
pin('the default language gives its own slug', 'vehicles', $default);

$inHindi = RequestLocale::run('hi_IN', static fn (): string => CoreRoutes::categoryPath($cat));
pin('inside run(hi_IN) the Hindi slug is used', 'vahan', $inHindi);
pin('the model name follows the language', 'Vahan', RequestLocale::run('hi_IN', static fn (): string => (string) Category::getInstance()->findByPrimaryKey($cat)['s_name']));
pin('after the switch ends the default slug is back', 'vehicles', CoreRoutes::categoryPath($cat));

$queries = harness_query_count(static function () use ($cat) {
    CoreRoutes::categoryPath($cat);
    Category::getInstance()->toTree();
});
pin('a one-language page asks the database nothing more', 0, $queries);
