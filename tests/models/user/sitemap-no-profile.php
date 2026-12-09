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
 * The sitemap lists no public user profile, in shop mode and in classifieds mode, with plain and
 * friendly links, while a user with a live listing is on the site.
 *
 * Usage:  php tests/models/user/sitemap-no-profile.php      (standalone, own scratch database)
 *         php tests/run-models.php sitemap-no-profile  (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

$admin = scratchdb_session('osc_models_sitemap_no_profile');

seed_locale($admin);
seed_currency($admin);
$country = seed_country($admin);
$city    = seed_city($admin, seed_region($admin, $country, 'Alpha'), 'Springfield', $country);
$cars    = seed_category($admin, 'Cars');
$sam     = seed_user($admin, 'samseller', 'sam@example.test');
$item    = seed_item($admin, $cars, $sam, 'Live car');
$admin->query('UPDATE ' . DB_TABLE_PREFIX . "t_item_location SET fk_i_city_id = $city WHERE fk_i_item_id = $item");

/** Every sitemap document, joined. */
$all = static function (): string {
    scratchdb_forget_cache();
    $map = Sitemap::getInstance();

    return $map->generateIndex(false) . $map->generateItemSitemap(0, false) . $map->generateCategorySitemap(false)
        . $map->generatePageSitemap(false) . $map->generateCitiesSitemap(false) . $map->generateRegionsSitemap(false)
        . $map->generateCountriesSitemap(false) . $map->generateCatRegionSitemap(false) . $map->generateCatCitySitemap(false);
};

foreach (array('shop', 'classifieds') as $mode) {
    foreach (array('0' => 'plain links', '1' => 'friendly links') as $rewrite => $links) {
        Preference::getInstance()->set('site_mode', $mode);
        Preference::getInstance()->set('rewriteEnabled', $rewrite);
        osc_reset_preferences();
        $profiles = array(
            osc_core_url('user_pub_profile', array('username' => 'samseller')),
            osc_core_url('user_pub_profile_id', array('id' => $sam)),
        );
        $xml = $all();
        $listing = Sitemap::getInstance()->itemUrl($item, 'Live car', $cars, 'Springfield');
        check("$mode, $links: the sitemap lists the listing", str_contains($xml, '<loc>' . osc_esc_html($listing) . '</loc>'), $listing);
        check("$mode, $links: and no user profile", !str_contains($xml, 'pub_profile') && !str_contains($xml, 'samseller')
            && !str_contains($xml, osc_esc_html($profiles[0])) && !str_contains($xml, osc_esc_html($profiles[1])));
    }
}

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
