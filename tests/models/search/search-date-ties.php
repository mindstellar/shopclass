<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Listings that share a date keep one order across pages: each one shows on exactly one page,
 * ordered by id in the sort's direction, for every date sort, with and without a category.
 *
 * Usage:  php tests/models/search/search-date-ties.php   (standalone, own scratch database)
 *         php tests/run-models.php search-date-ties
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/harness.php';

$admin  = scratchdb_session('osc_models_search_date_ties');
$locale = seed_locale($admin);
seed_country($admin, 'US', 'United States');
seed_currency($admin);
$cat   = seed_category($admin, 'Cars', null, $locale);
$other = seed_category($admin, 'Bikes', null, $locale);

$ids = array();
for ($i = 0; $i < 25; $i++) {
    $ids[] = seed_item($admin, $cat, null, 'Car ' . $i);
}
seed_item($admin, $other, null, 'Bike');
// Every listing shares one second, as an import makes them.
$admin->query('UPDATE ' . DB_TABLE_PREFIX . "t_item SET dt_pub_date = '2026-01-01 10:00:00', dt_mod_date = '2026-01-01 10:00:00', dt_expiration = '2099-01-01 00:00:00'");

$pages = static function (string $column, string $direction, ?int $category): array {
    $seen = array();
    for ($page = 0; $page < 4; $page++) {
        $s = new Search();
        if ($category !== null) {
            $s->addCategory($category);
        }
        $s->order($column, $direction);
        $s->page($page, 10);
        foreach ($s->doSearch(false, false) as $row) {
            $seen[] = (int) $row['pk_i_id'];
        }
    }

    return $seen;
};

foreach (array('dt_pub_date', 'dt_mod_date', 'dt_expiration') as $column) {
    foreach (array('DESC', 'ASC') as $direction) {
        $want = $ids;
        $direction === 'DESC' ? rsort($want) : sort($want);
        pin("$column $direction in a category: each tied listing once, by id", $want, $pages($column, $direction, $cat));
    }
}
$all = $pages('dt_pub_date', 'DESC', null);
pin('newest first without a category: 26 listings, none twice', 26, count(array_unique($all)));
pin('newest first without a category: the same count of rows', 26, count($all));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
