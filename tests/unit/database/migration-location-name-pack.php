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
 * Migration 0104 marks names that come from the catalog. Names saved before it stay an admin's own,
 * and a second run changes nothing.
 *
 * Usage:  php tests/unit/database/migration-location-name-pack.php
 */

require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\database\Connection;

$admin = scratchdb_session('osc_migration_location_name_pack');
$conn  = Connection::getInstance();
$table = DB_TABLE_PREFIX . 't_location_name';
$mig   = require ABS_PATH . 'oc-includes/osclass/installer/migrations/0104_location_name_pack.php';
$shape = static fn (): string => (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', $admin->query("SHOW CREATE TABLE $table")->fetch_row()[1]);

seed_locale($admin, 'el_GR', 'Greek');
$fresh = $shape();
$city = DB_TABLE_PREFIX . 't_city';
$admin->query("ALTER TABLE $city DROP INDEX idx_country_name");
$admin->query("ALTER TABLE $table DROP INDEX idx_locale_places, DROP COLUMN s_pack_name");
$admin->query("INSERT INTO $table (e_place_type, s_place_id, fk_c_locale_code, s_name) VALUES ('country', 'gr', 'el_GR', 'Hellas')");

$mig->up($conn);
pin('city paging index installed', 2, $admin->query("SHOW INDEX FROM $city WHERE Key_name='idx_country_name'")->num_rows);
pin('an upgraded table is the same as a new one', $fresh, $shape());
pin('a name saved before counts as typed by an admin', null, $admin->query("SELECT s_pack_name FROM $table")->fetch_row()[0]);
$mig->up($conn);
pin('a second run changes nothing', $fresh, $shape());

exit(harness_result());
