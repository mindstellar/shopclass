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
 * UserRoleStore reads and writes t_user_role; deleting an account removes its rows, with or
 * without the foreign key, and the personal-data export lists them.
 *
 * Usage:  php tests/models/user/user-role-store.php       (standalone, own scratch database)
 *         php tests/run-models.php user-role-store        (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\auth\Actor;
use mindstellar\privacy\PersonalData;
use mindstellar\user\AccountService;
use mindstellar\user\role\UserRoleStore;

$admin = api_admin_boot('osc_models_roles_t1_store');
seed_locale($admin);
$p     = DB_TABLE_PREFIX;
$store = new UserRoleStore();
$now   = '2026-12-01 10:00:00';
$rows  = static fn (int $uid): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_user_role WHERE fk_i_user_id = $uid")->fetch_row()[0];

$ann = seed_user($admin, 'ann', 'ann@example.test');
$bob = seed_user($admin, 'bob', 'bob@example.test');
$cat = seed_user($admin, 'cat', 'cat@example.test');

harness_section('put');
$store->put($ann, 'teacher', 'asked', 'first', $now);
$store->put($ann, 'teacher', 'held', null, '2026-12-02 10:00:00');
pin('two puts for one user and role leave one row', 1, $rows($ann));
$row = $admin->query("SELECT s_state, s_note, dt_date FROM {$p}t_user_role WHERE fk_i_user_id = $ann")->fetch_assoc();
pin('with the last state, note and date', ['held', null, '2026-12-02 10:00:00'], array_values($row));
$store->put($ann, 'employer', 'held', null, $now);
pin('a second role is a second row', 2, $rows($ann));

harness_section('reads');
$store->put($bob, 'teacher', 'asked', 'please', $now);
$store->put($bob, 'employer', 'refused', 'no', $now);
$store->put($cat, 'teacher', 'held', null, $now);
pin('heldByUsers lists held roles only', ['employer', 'teacher'], $store->heldByUsers([$ann])[$ann] ?? []);
pin('heldByUsers leaves out asked and refused', [], $store->heldByUsers([$bob])[$bob] ?? []);
pin('rowsOf shows every state', ['employer' => 'refused', 'teacher' => 'asked'], $store->rowsOf($bob));
pin('heldByUsers groups by user', [$ann => ['employer', 'teacher'], $cat => ['teacher']], $store->heldByUsers([$ann, $bob, $cat]));
pin('heldByUsers of nobody is empty', [], $store->heldByUsers([]));
$ids = [];
for ($i = 0; $i < 25; $i++) {
    $ids[] = $i === 0 ? $ann : 1000 + $i;
}
pin('heldByUsers for 25 users is one statement', 1, harness_query_count(static fn () => $store->heldByUsers($ids)));
pin('counts counts held rows only', ['employer' => 1, 'teacher' => 2], $store->counts());

harness_section('remove');
pin('a missing row is false', false, $store->remove($ann, 'nothing'));
pin('a row is true', true, $store->remove($ann, 'employer'));
pin('and gone', ['teacher'], $store->heldByUsers([$ann])[$ann] ?? []);

harness_section('personal data');
$out = PersonalData::export($ann);
pin('the export lists the role rows', ['teacher'], array_column($out['data']['t_user_role']['rows'] ?? [], 's_role'));

harness_section('deleting the account');
(new AccountService())->delete($ann, Actor::admin(1));
pin('removes the rows', 0, $rows($ann));

$fk = $admin->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$p}t_user_role' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetch_row()[0];
$admin->query("ALTER TABLE {$p}t_user_role DROP FOREIGN KEY `$fk`");
$dan = seed_user($admin, 'dan', 'dan@example.test');
$store->put($dan, 'teacher', 'held', null, $now);
(new AccountService())->delete($dan, Actor::admin(1));
pin('removes the rows on an install without the foreign key', 0, $rows($dan));
$admin->query("ALTER TABLE {$p}t_user_role ADD FOREIGN KEY (fk_i_user_id) REFERENCES {$p}t_user (pk_i_id) ON DELETE CASCADE");

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
