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
 * The location screens' posts that change data: the recount checks the CSRF token before it counts,
 * and an import refuses a country the catalog does not list, or one already installed, before it
 * fetches anything. The catalog is a cached manifest, so no request leaves the machine.
 *
 * Usage:  php tests/models/location/location-admin-actions.php      (standalone, own scratch database)
 *         php tests/run-models.php location-admin-actions  (as part of the suite)
 */

// The runner has OC_ADMIN already, and starts this file in a process of its own.
defined('MODELS_RUNNER') || define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

$admin = api_admin_boot('osc_models_location_admin_actions');
$p     = DB_TABLE_PREFIX;
$col   = static fn (string $sql) => $admin->query($sql)->fetch_row()[0];

seed_locale($admin);
seed_country($admin, 'US', 'United States');
seed_region($admin, 'US', 'Texas');
Preference::getInstance()->replace('version', OSCLASS_VERSION);
Preference::getInstance()->replace('admin_theme', 'modern');
require_once __DIR__ . '/../../lib/admin-shell.php';
test_sign_in_admin(api_admin_seed_admin($admin, 'boss'));

// The catalog as a fresh cached manifest: United States (installed here) and Germany.
$entry = static fn (string $code, string $name): array => array(
    'code' => $code, 'name' => $name, 'json' => $code . '.json', 'sha' => 'sha-' . $code, 'data' => $code . '.ndjson', 'dsha' => 'sha-' . $code, 'rows' => 3, 'regions' => 1,
);
file_put_contents(osc_uploads_path() . 'location-catalog.json', json_encode(array('countries' => array($entry('us', 'United States'), $entry('de', 'Germany')))));
osc_set_preference('location_catalog_source', md5(osc_get_locations_json_url()));
osc_update_check_save('location', array('checked' => time()));
$rows = static fn (): string => $col("SELECT COUNT(*) FROM {$p}t_country") . '/' . $col("SELECT COUNT(*) FROM {$p}t_region");

/** One post to Settings > Locations. */
$locations = static fn (array $post, bool $token = true): array => test_admin_request(static fn () => (new class () extends CAdminSettingsLocations {
    use StopsAtRedirect;
})->doModel(), 'settings', 'locations', $post, array(), $token);

harness_section('recount');
$recount = static fn (bool $token): array => test_admin_request(static fn () => (new class () extends CAdminTools {
    use StopsAtRedirect;
})->doModel(), 'tools', 'locations_post', array('return' => 'locations'), array(), $token);
osc_set_preference('location_todo', '7');
$r = $recount(false);
pin('a recount without a token is refused before it counts', array(array('error:Probable invalid request.'), '7'), array($r['messages'], (string) osc_get_preference('location_todo')));
$r = $recount(true);
pin('...and with the token it counts', array(array('ok:' . _m('Listing counts are recalculated')), true), array($r['messages'], (string) osc_get_preference('location_todo') !== '7'));

harness_section('import');
$before = $rows();
$r      = $locations(array('type' => 'locations_import', 'location' => 'zz'));
pin('a country the catalog does not list is refused', array('error:' . _m('The catalog has no such country')), $r['messages']);
$r = $locations(array('type' => 'locations_import', 'location' => '../../etc/passwd'));
pin('...and so is a path', array('error:' . _m('The catalog has no such country')), $r['messages']);
$r = $locations(array('type' => 'add_country', 'c_country' => 'US', 'country' => 'United States', 'import_instead' => '1'));
pin('"import instead" refuses a country already installed', array('error:' . sprintf(_m('%s is already installed. Preview its update on the Data tab before importing it again.'), 'United States')), $r['messages']);
$r = $locations(array('type' => 'add_country', 'c_country' => 'ZZ', 'country' => 'Nowhere', 'import_instead' => '1'));
pin('...and one the catalog does not list', array('error:' . sprintf(_m('The catalog has no country with the code %s. Add it by hand instead.'), 'ZZ')), $r['messages']);
pin('nothing was imported or added', $before, $rows());

// Last, as DEMO stays defined: a demo site checks the token, then refuses the recount.
define('DEMO', true);
osc_set_preference('location_todo', '7');
$r = $recount(true);
pin('a demo site refuses the recount, and nothing is counted', array(array('warning:' . \mindstellar\security\Demo::message()), '7'), array($r['messages'], (string) osc_get_preference('location_todo')));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
