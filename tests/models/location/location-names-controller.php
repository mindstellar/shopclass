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
 * The Names section of the locations add and edit drawers, posted to the real controller: names[] reach
 * t_location_name, a post without names keeps them, the drawer is filled from them, and a post
 * that fails the CSRF check writes nothing.
 *
 * Usage:  php tests/models/location/location-names-controller.php
 *         php tests/run-models.php location-names-controller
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

require_once __DIR__ . '/../../lib/stops-at-redirect.php';

$admin = scratchdb_session('osc_models_location_names_controller');

/** The real controller, which ends in a TestRedirect. */
final class TestLocations extends CAdminSettingsLocations
{
    use StopsAtRedirect;
}

$p = DB_TABLE_PREFIX;
seed_locale($admin, 'en_US', 'English');
seed_locale($admin, 'de_DE', 'Deutsch');
$country = seed_country($admin, 'DE', 'Germany');
$region  = seed_region($admin, $country, 'Bavaria');
$city    = seed_city($admin, $region, 'Munich', $country);
osc_set_preference('version', OSCLASS_VERSION);
osc_set_preference('admin_theme', 'modern');
harness_reset_container();
test_sign_in_admin(api_admin_seed_admin($admin, 'boss'));
$store = new LocationNameStore();

/** One request to the controller with a valid CSRF token unless $request names one; returns what it ended in. */
$post = static function (array $request): string {
    $_GET     = array();
    $_POST    = $_REQUEST = $request + array(
        'page' => 'settings', 'action' => 'locations',
    ) + test_csrf_fields();
    Params::init();
    $done = test_request(static fn () => (new TestLocations())->doModel());

    return $done['redirect'] === '' ? 'no answer' : (string) ($done['messages'][0] ?? 'redirect');
};

harness_section('saving names');
$post(array('type' => 'edit_region', 'region_id' => $region, 'e_region' => 'Bavaria', 'names' => array('de_DE' => 'Bayern', 'en_US' => '')));
pin('a region edit saves its names', array('de_DE' => 'Bayern'), $store->all('region', $region));
$post(array('type' => 'edit_city', 'city_id' => $city, 'e_city' => 'Munich', 'names' => array('de_DE' => 'München')));
pin('a city edit saves its names', array('de_DE' => 'München'), $store->all('city', $city));
$post(array('type' => 'edit_country', 'country_code' => 'DE', 'e_country' => 'Germany', 'names' => array('de_DE' => 'Deutschland')));
pin('a country edit saves its names', array('de_DE' => 'Deutschland'), $store->all('country', 'DE'));
$post(array('type' => 'edit_region', 'region_id' => $region, 'e_region' => 'Bavaria State'));
pin('an edit with no names keeps them', array('de_DE' => 'Bayern'), $store->all('region', $region));
pin('...and still renames', 'Bavaria State', (string) $admin->query("SELECT s_name FROM {$p}t_region WHERE pk_i_id = $region")->fetch_row()[0]);
$answer = $post(array('type' => 'edit_city', 'city_id' => $city, 'e_city' => 'Munich', 'names' => array('xx_XX' => 'x')));
pin('a language the site lacks is refused with its reason', 'error:xx_XX is not a language of this site', $answer);
pin('...and writes nothing', array('de_DE' => 'München'), $store->all('city', $city));
$answer = $post(array('type' => 'edit_city', 'city_id' => $city, 'e_city' => 'Munich', 'names' => array('<b>x</b>' => 'x')));
pin('a posted language code is escaped in the flash', 'error:&lt;b&gt;x&lt;/b&gt; is not a language of this site', $answer);

harness_section('names when adding a place');
$post(array('type' => 'add_region', 'country_c_parent' => 'DE', 'region' => 'Saxony', 'names' => array('de_DE' => 'Sachsen', 'en_US' => '')));
$saxony = (int) $admin->query("SELECT pk_i_id FROM {$p}t_region WHERE s_name = 'Saxony'")->fetch_row()[0];
pin('a new region keeps its names', array('de_DE' => 'Sachsen'), $store->all('region', $saxony));
$post(array('type' => 'add_city', 'region_parent' => $saxony, 'city' => 'Dresden', 'names' => array('de_DE' => 'Dresden DE')));
$dresden = (int) ($admin->query("SELECT pk_i_id FROM {$p}t_city WHERE s_name = 'Dresden'")->fetch_row()[0] ?? 0);
pin('a new city keeps its names', array('de_DE' => 'Dresden DE'), $store->all('city', $dresden));
$post(array('type' => 'add_country', 'c_manual' => '1', 'c_country' => 'AT', 'country' => 'Austria', 'names' => array('de_DE' => 'Österreich')));
pin('a new country keeps its names', array('de_DE' => 'Österreich'), $store->all('country', 'AT'));
$answer = $post(array('type' => 'add_city', 'region_parent' => $saxony, 'city' => 'Leipzig', 'names' => array('xx_XX' => 'x')));
pin('a new place with a language the site lacks is refused', 'error:xx_XX is not a language of this site', $answer);
pin('...and is not added', 0, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_city WHERE s_name = 'Leipzig'")->fetch_row()[0]);
$_GET = $_POST = $_REQUEST = array('form' => 'add');
Params::init();
$addForm = (new ReflectionMethod('CAdminSettingsLocations', 'formModel'))->invoke((new ReflectionClass('TestLocations'))->newInstanceWithoutConstructor(), array('found' => true, 'level' => 'city'), false);
pin('the add drawer has one blank field per language, the site\'s own first', array('en_US' => '', 'de_DE' => ''), array_column($addForm['names'] ?? array(), 'value', 'code'));

harness_section('the drawer is filled from the stored names');
$_GET = $_POST = $_REQUEST = array('form' => 'edit', 'id' => (string) $region);
Params::init();
$formModel = new ReflectionMethod('CAdminSettingsLocations', 'formModel');
$form      = $formModel->invoke((new ReflectionClass('TestLocations'))->newInstanceWithoutConstructor(), array('found' => true, 'level' => 'region'), false);
pin('one field per language, each with its stored name', array('en_US' => '', 'de_DE' => 'Bayern'), array_column($form['names'] ?? array(), 'value', 'code'));

harness_section('the CSRF check');
foreach (array('region' => array($region, array('type' => 'edit_region', 'region_id' => $region, 'e_region' => 'Bavaria')), 'city' => array($city, array('type' => 'edit_city', 'city_id' => $city, 'e_city' => 'Munich'))) as $level => [$id, $edit]) {
    $before = $store->all($level, $id);
    pin("a $level edit with a forged token is refused", 'error:Invalid CSRF token.', $post($edit + array('names' => array('de_DE' => 'Gestohlen'), 'CSRFToken' => 'forged')));
    pin('...and writes no name', array(true, $before), array($before !== array(), $store->all($level, $id)));
}

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
