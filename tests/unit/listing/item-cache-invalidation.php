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
 * `invalidate_item_cache` — the one hook a page cache outside PHP has to hang off.
 *
 * osc_invalidate_item_cache() is where every event that makes an item's rendered page
 * wrong already converges: an edit, an image added or removed, the listing deleted, and
 * the storage worker once an offload has rewritten the image URLs. That last one has no
 * hook of its own — the storage offload job calls this function directly — so before this hook
 * existed, a proxy or CDN had no way to learn that a cached listing page was still
 * pointing at local files the offload had moved.
 *
 * Pinned here: the hook fires, carries the id as an int, fires on both the locale branch
 * and the early-boot branch, and stays silent for an id that was never valid.
 *
 * The helper only reaches the object cache and the plugin layer, so this runs with no database.
 * Usage:  php tests/unit/listing/item-cache-invalidation.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

$GLOBALS['okCount']    = 0;
$GLOBALS['failCount']  = 0;
$GLOBALS['failLabels'] = array();

$GLOBALS['fired'] = array();
osc_add_hook('invalidate_item_cache', static function (...$args) {
    $GLOBALS['fired'][] = array('hook' => 'invalidate_item_cache', 'args' => $args);
});

/** The cache key of a listing's resources in one language. */
function resources_key(int $itemId, string $locale): string
{
    return md5(osc_base_url() . 'ItemResource:getAllResourcesFromItem:' . $itemId) . $locale;
}

/** Invalidate and return only the invalidate_item_cache firings. */
function invalidations($itemId, array $locales = array())
{
    $GLOBALS['fired'] = array();
    test_locales($locales);
    osc_invalidate_item_cache($itemId);

    return array_values(array_filter($GLOBALS['fired'], static function ($f) {
        return $f['hook'] === 'invalidate_item_cache';
    }));
}

harness_section('invalidate_item_cache — the hook fires');

$two = array('en_US', 'fr_FR');

$f = invalidations(42, $two);
pin('the hook fires once', 1, count($f));
pin('...carrying the item id', 42, $f[0]['args'][0] ?? null);
check('...as an int, not the string it may have arrived as', ($f[0]['args'][0] ?? null) === 42);

$f = invalidations('42', $two);
check('a numeric string id is normalised before the hook sees it', ($f[0]['args'][0] ?? null) === 42);

harness_section('invalidate_item_cache — every branch reaches it');

$cache = \mindstellar\cache\CacheManager::getInstance();
foreach ($two as $code) {
    $cache->set(resources_key(7, $code), 'rows');
}
pin('the keys are there before', array('rows', 'rows'), array($cache->get(resources_key(7, 'en_US')), $cache->get(resources_key(7, 'fr_FR'))));
$f = invalidations(7, $two);
check(
    'the locale branch still clears its per-locale keys',
    $cache->get(resources_key(7, 'en_US')) === false && $cache->get(resources_key(7, 'fr_FR')) === false
);
pin('...and fires the hook after them', 1, count($f));

/* No locale list yet (early boot, install): the helper falls back to the current-locale
   key and returns. That return used to be before the hook. */
$cache->set(resources_key(7, 'en_US'), 'rows');
$f = invalidations(7, array());
pin('the early-boot branch fires it too', 1, count($f));
check('...after it clears the key of the current language', $cache->get(resources_key(7, 'en_US')) === false);
pin('...with the same id', 7, $f[0]['args'][0] ?? null);

harness_section('invalidate_item_cache — nothing to invalidate, nothing announced');

foreach (array(0, -1, 'abc', null) as $bad) {
    $f = invalidations($bad, $two);
    check('an id of ' . var_export($bad, true) . ' announces nothing', $f === array());
}

exit(harness_result());
