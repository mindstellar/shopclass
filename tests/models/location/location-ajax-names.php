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
 * The location AJAX lists and suggestions answer in the language of the screen: inside the admin
 * that is the admin's language, not the one a visitor picked on the site.
 *
 * Usage:  php tests/models/location/location-ajax-names.php
 *         php tests/run-models.php location-ajax-names
 */

// The runner has OC_ADMIN already, and starts this file in a process of its own.
defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

use mindstellar\location\LocationNameStore;

if (api_admin_isolated(__FILE__)) {
    return;
}
ob_start();

$admin = scratchdb_session('osc_models_location_ajax_names');

seed_locale($admin, 'en_US', 'English');
seed_locale($admin, 'de_DE', 'Deutsch');
$country = seed_country($admin, 'DE', 'Germany');
$region  = seed_region($admin, $country, 'Bavaria');
seed_city($admin, $region, 'Munich', $country);
harness_reset_container();
$store = new LocationNameStore();
$store->set('country', 'DE', 'de_DE', 'Deutschland');
$store->set('region', $region, 'de_DE', 'Bayern');
$store->set('city', (int) $admin->query('SELECT pk_i_id FROM ' . DB_TABLE_PREFIX . "t_city WHERE s_name = 'Munich'")->fetch_row()[0], 'de_DE', 'München');

// The admin works in German; the site's own visitor cookie says English.
Session::getInstance()->_set('adminLocale', 'de_DE');
$_COOKIE['oc_userLocale'] = 'en_US';
$_SERVER['HTTP_HOST']     = 'localhost';

/** One public AJAX answer, decoded. */
$ajax = static function (string $action, array $query): array {
    $_GET = $_REQUEST = array('page' => 'ajax', 'action' => $action) + $query;
    $_POST = array();
    Params::init();

    return (array) json_decode(html_of(static fn () => (new CWebAjax())->doModel()), true);
};
$names = static fn (array $rows, string $key): array => array_column($rows, $key);

pin('regions() lists the region in the admin\'s language', array('Bayern'), $names($ajax('regions', array('countryId' => 'DE')), 's_name'));
pin('cities() lists the city in it', array('München'), $names($ajax('cities', array('regionId' => $region)), 's_name'));
pin('location suggests the city in it', array('München (Bayern)'), $names($ajax('location', array('term' => 'Mün')), 'label'));
pin('location_countries suggests the country in it', array('Deutschland'), $names($ajax('location_countries', array('term' => 'Deu')), 'label'));
pin('location_regions suggests the region in it', array('Bayern'), $names($ajax('location_regions', array('term' => 'Bay', 'country' => 'DE')), 'label'));
pin('location_cities suggests the city in it', array('München'), $names($ajax('location_cities', array('term' => 'Mün', 'region' => $region)), 'label'));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
