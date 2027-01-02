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
 * The category x region and category x city sitemaps list one clean search URL per pair that has
 * a live listing, with no param of the sitemap route leaked in, and itemUrl() builds the same
 * link as the listing helper.
 *
 * Usage:  php tests/models/content/sitemap-urls.php  (own scratch database)
 *         php tests/run-models.php sitemap-urls      (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

$admin = scratchdb_session('osc_models_sitemap_urls');
$p     = DB_TABLE_PREFIX;

seed_locale($admin);
seed_currency($admin);
$country = seed_country($admin);
$region  = seed_region($admin, $country, 'Alpha');
$other   = seed_region($admin, $country, 'Beta');
$city    = seed_city($admin, $region, 'Springfield', $country);
$cars    = seed_category($admin, 'Cars');
$boats   = seed_category($admin, 'Boats');

$place = static function (int $item, int $regionId, ?int $cityId) use ($admin, $p): void {
    $admin->query("UPDATE {$p}t_item_location SET fk_i_region_id = $regionId, fk_i_city_id = " . ($cityId ?? 'NULL') . " WHERE fk_i_item_id = $item");
};
$place(seed_item($admin, $cars, null, 'Live car'), $region, $city);
$place(seed_item($admin, $boats, null, 'Live boat, no city'), $region, null);
$place(seed_item($admin, $boats, null, 'Blocked boat', 9.0, 1, 0), $other, null);

/** The <loc> of every <url> in a sitemap document. */
$locs = static function (string $xml): array {
    $dom = new DOMDocument();
    $dom->loadXML($xml);
    $out = array();
    foreach ($dom->getElementsByTagName('loc') as $node) {
        $out[] = $node->textContent;
    }
    sort($out);

    return $out;
};

foreach (array('0' => 'plain links', '1' => 'friendly links') as $rewrite => $mode) {
    Preference::getInstance()->set('rewriteEnabled', $rewrite);
    harness_section("category x location sitemaps, $mode");

    // The request is in the state Sitemap::serve() leaves it in.
    Params::setParam('page', 'sitemap');
    Params::setParam('sitemap_doc', 'cat_cities');
    scratchdb_forget_cache();
    $found = $locs(Sitemap::getInstance()->generateCatCitySitemap(false));
    pin("cat x city: one URL, the pair with a live listing and a city ($mode)", array(osc_search_url(array('sCategory' => $cars, 'sCity' => $city))), $found);
    check("cat x city URL carries no sitemap_doc ($mode)", strpos($found[0] ?? '', 'sitemap_doc') === false, $found[0] ?? '');

    Params::setParam('sitemap_doc', 'cat_regions');
    scratchdb_forget_cache();
    $found = $locs(Sitemap::getInstance()->generateCatRegionSitemap(false));
    $want  = array(
        osc_search_url(array('sCategory' => $boats, 'sRegion' => $region)),
        osc_search_url(array('sCategory' => $cars, 'sRegion' => $region)),
    );
    sort($want);
    pin("cat x region: the live pairs only, not the blocked listing's region ($mode)", $want, $found);
    check("cat x region URLs carry no sitemap_doc ($mode)", strpos(implode(' ', $found), 'sitemap_doc') === false, implode(' ', $found));
}

harness_section('itemUrl() builds the listing helper link');

Preference::getInstance()->set('rewriteEnabled', '1');
Preference::getInstance()->set('rewrite_item_url', '{ITEM_TITLE}_i{ITEM_ID}');
$row  = array('pk_i_id' => 7, 's_title' => 'Red, fast car', 's_city' => 'Springfield', 'fk_i_category_id' => $cars);
$link = Sitemap::getInstance()->itemUrl(7, 'Red, fast car', $cars, 'Springfield');
pin('itemUrl() is osc_item_url_from_item() for the same listing', osc_item_url_from_item($row), $link);
pin('the comma of a title becomes a dash in the link', osc_base_url() . 'red-fast-car_i7', $link);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}

/* file end: ./tests/models/content/sitemap-urls.php */
