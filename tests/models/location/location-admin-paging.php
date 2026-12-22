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
 * Settings > Locations rows per page: iDisplayLength picks 1 to 100 rows, 50 by default, and
 * every link the list gives keeps it.
 *
 * Usage:  php tests/models/location/location-admin-paging.php      (standalone, own scratch database)
 *         php tests/run-models.php location-admin-paging  (as part of the suite)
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

$admin = api_admin_boot('osc_models_location_admin_paging');
seed_locale($admin);
seed_country($admin, 'US', 'United States');
for ($i = 1; $i <= 120; $i++) {
    seed_region($admin, 'US', sprintf('Region %03d', $i));
}
Preference::getInstance()->replace('version', OSCLASS_VERSION);
Preference::getInstance()->replace('admin_theme', 'modern');
require_once __DIR__ . '/../../lib/admin-shell.php';
test_sign_in_admin(api_admin_seed_admin($admin, 'boss'));

/** The US region list for one request: rows shown, rows per page, and the base link. */
$level = static function (array $query): array {
    test_admin_request(static fn () => (new class () extends CAdminSettingsLocations {
        use StopsAtRedirect;
    })->doModel(), 'settings', 'locations', array(), $query + array('country' => 'US'), false, 'GET');
    $loc = __get('locations');

    return array(count($loc['rows']), $loc['per'], $loc['base']);
};

harness_section('rows per page');
foreach (array('10' => 10, '25' => 25, '100' => 100, '' => 50, '0' => 50, 'abc' => 50, '500' => 100) as $asked => $rows) {
    $query = $asked === '' ? array() : array('iDisplayLength' => (string) $asked);
    pin("iDisplayLength=$asked shows $rows rows", array($rows, $rows), array_slice($level($query), 0, 2));
}
pin('page 2 at 100 rows holds the last 20', 20, $level(array('iDisplayLength' => '100', 'iPage' => '2'))[0]);

harness_section('links keep it');
check('the list link carries a chosen length', str_ends_with($level(array('iDisplayLength' => '25'))[2], '&iDisplayLength=25'));
check('the default length stays out of the link', !str_contains($level(array())[2], 'iDisplayLength'));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
