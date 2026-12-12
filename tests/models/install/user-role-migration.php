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
 * A new install has t_user_role with its key, index and cascade; migration 0103 gives an upgraded
 * site the same table, can run again, and keeps the rows it already has.
 *
 * Usage:  php tests/models/install/user-role-migration.php   (standalone, own scratch database)
 *         php tests/run-models.php user-role-migration        (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\database\Connection;

$admin = api_admin_boot('osc_models_roles_t1_migration');
$p     = DB_TABLE_PREFIX;
$t     = "{$p}t_user_role";

$shape = static function () use ($admin, $t): array {
    $cols = [];
    foreach ($admin->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t' ORDER BY ORDINAL_POSITION") as $r) {
        $cols[] = [$r['COLUMN_NAME'], strtolower((string) $r['COLUMN_TYPE']), $r['IS_NULLABLE'], $r['COLUMN_DEFAULT'], $r['COLLATION_NAME']];
    }
    $idx = [];
    foreach ($admin->query("SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t' GROUP BY INDEX_NAME ORDER BY INDEX_NAME") as $r) {
        $idx[$r['INDEX_NAME']] = $r['c'];
    }
    $fk = [];
    foreach ($admin->query("SELECT c.COLUMN_NAME, c.REFERENCED_TABLE_NAME, r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE c JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = c.TABLE_SCHEMA AND r.CONSTRAINT_NAME = c.CONSTRAINT_NAME AND r.TABLE_NAME = c.TABLE_NAME WHERE c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = '$t'") as $r) {
        $fk[] = [$r['COLUMN_NAME'], $r['REFERENCED_TABLE_NAME'], $r['DELETE_RULE']];
    }

    return ['cols' => $cols, 'idx' => $idx, 'fk' => $fk];
};
$rows = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM $t")->fetch_row()[0];

harness_section('a new install');
seed_locale($admin);
check('install SQL runs', $admin->multi_query(scratchdb_install_sql()));
while ($admin->more_results() && $admin->next_result()) {
    // drain
}
$fresh = $shape();
pin('the primary key is user then role', 'fk_i_user_id,s_role', $fresh['idx']['PRIMARY'] ?? null);
pin('the state index is there', 's_state,s_role,fk_i_user_id', $fresh['idx']['idx_state_role'] ?? null);
pin('deleting a user cascades', [['fk_i_user_id', "{$p}t_user", 'CASCADE']], $fresh['fk']);
$col = array_column($fresh['cols'], 4, 0);
pin('the role is case-exact ascii', 'ascii_bin', $col['s_role'] ?? null);
pin('the state too', 'ascii_bin', $col['s_state'] ?? null);
pin('the state defaults to held', ['s_state', 'varchar(8)', 'NO', 'held'], array_slice(array_replace($fresh['cols'][2], [3 => trim((string) $fresh['cols'][2][3], "'")]), 0, 4));

harness_section('an upgraded 7.1 site');
$admin->query("DROP TABLE $t");
$mig  = require ABS_PATH . 'oc-includes/osclass/installer/migrations/0103_user_role.php';
$conn = Connection::getInstance();
$mig->up($conn);
pin('the migration builds the same table', $fresh, $shape());

harness_section('a second run');
$uid = seed_user($admin, 'rita', 'rita@example.test');
seed_exec($admin, "INSERT INTO $t (fk_i_user_id, s_role, s_state, dt_date, s_note) VALUES (?, 'teacher', 'held', NOW(), 'kept')", 'i', [$uid]);
try {
    $mig->up($conn);
    $rerun = null;
} catch (Throwable $e) {
    $rerun = $e->getMessage();
}
pin('a second run does not throw', null, $rerun);
pin('nothing changes', $fresh, $shape());
pin('the row is still there', 1, $rows());

harness_section('the cascade');
$admin->query('SET FOREIGN_KEY_CHECKS = 1');
$admin->query("DELETE FROM {$p}t_user WHERE pk_i_id = $uid");
pin('deleting the user deletes the row', 0, $rows());

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
