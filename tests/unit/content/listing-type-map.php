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
 * The listing type of a category: own type, then parents, then the site default; unknown ids
 * fall back; save() drops deleted categories; resolving runs no query.
 *
 * DB-backed.  Usage: php tests/unit/content/listing-type-map.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';

use mindstellar\category\CategoryTree;
use mindstellar\seo\ListingTypeMap;

scratchdb_session(scratchdb_name('osc_listing_type_map'));

$known = array('product' => 'Shop product', 'event' => 'Event', 'place' => 'Place', 'none' => 'Nothing', 'course' => 'Course');
// 1 > 2 > 3 > 6, 1 > 4, 5 alone
$tree = new CategoryTree(array(1 => null, 2 => 1, 3 => 2, 4 => 1, 5 => null, 6 => 3));

/** Stores both preferences and loads the map. */
$mapWith = static function (array $overrides, string $default = '') use ($tree, $known): ListingTypeMap {
    osc_set_preference(ListingTypeMap::DEFAULT_PREFERENCE, $default);
    osc_set_preference(ListingTypeMap::MAP_PREFERENCE, (string) json_encode($overrides === array() ? new stdClass() : $overrides));

    return ListingTypeMap::load();
};

harness_section('Resolving');
$map = $mapWith(array(1 => 'place', 3 => 'event'));
pin('own type wins', 'event', $map->typeFor(3, $tree, $known));
pin('child inherits the parent', 'place', $map->typeFor(4, $tree, $known));
pin('grandparent reaches down', 'place', $map->typeFor(2, $tree, $known));
pin('no entry anywhere gives the default, product when unset', 'product', $map->typeFor(5, $tree, $known));
pin('a set default is used', 'event', $mapWith(array(), 'event')->typeFor(5, $tree, $known));
pin('an id the tree has never seen takes the default', 'product', $map->typeFor(99, $tree, $known));
$near = $mapWith(array(1 => 'event', 2 => 'place'));
pin('the nearest parent wins over the farther one', 'place', $near->typeFor(6, $tree, $known));
pin('and a child with no own type takes it too', 'place', $near->typeFor(3, $tree, $known));
pin('a child\'s own type beats both parents', 'product', $mapWith(array(1 => 'event', 2 => 'place', 3 => 'product'))->typeFor(3, $tree, $known));
pin('none is a real type', 'none', $mapWith(array(2 => 'none'))->typeFor(3, $tree, $known));

harness_section('Unknown ids');
pin('an unregistered category type falls to the default', 'product', $mapWith(array(1 => 'job_posting'))->typeFor(2, $tree, $known));
pin('an unregistered default gives none', 'none', $mapWith(array(), 'job_posting')->typeFor(5, $tree, $known));
pin('a category type still resolves with an unregistered default', 'event', $mapWith(array(5 => 'event'), 'job_posting')->typeFor(5, $tree, $known));

harness_section('Saving');
ListingTypeMap::save(array(1 => 'place', 3 => 'event', 77 => 'event', 4 => 'bogus', 5 => 'off', 0 => 'event'), $tree, $known);
pin('deleted categories, unknown types and off are dropped', array(1 => 'place', 3 => 'event'), ListingTypeMap::load()->overrides());
check('saveDefault refuses an unknown type', !ListingTypeMap::saveDefault('bogus', $known));
check('saveDefault stores a known one', ListingTypeMap::saveDefault('place', $known));
pin('and load reads it', 'place', ListingTypeMap::load()->siteDefault($known));
ListingTypeMap::saveDefault('', $known);
pin('an empty default is product again', 'product', ListingTypeMap::load()->siteDefault($known));

harness_section('Cost');
$map = $mapWith(array(1 => 'place', 3 => 'event'));
$queries = harness_query_count(static function () use ($map, $tree, $known): void {
    for ($i = 1; $i <= 5; $i++) {
        $map->typeFor($i, $tree, $known);
    }
});
pin('resolving runs no query', 0, $queries);

exit(harness_result());
