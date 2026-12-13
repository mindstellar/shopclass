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

harness_section('guarded writes');
$eve = seed_user($admin, 'eve', 'eve@example.test');
pin('insertNew writes a new row', true, $store->insertNew($eve, 'teacher', 'asked', 'hello', $now));
pin('insertNew over a row is false', false, $store->insertNew($eve, 'teacher', 'held', null, $now));
pin('and leaves the row as it was', ['state' => 'asked', 'date' => $now, 'note' => 'hello'], $store->detailsOf($eve)['teacher']);
pin('move from the wrong state is false', false, $store->move($eve, 'teacher', 'refused', 'held', null, $now));
pin('and changes nothing', 'asked', $store->rowsOf($eve)['teacher']);
pin('move from the right state is true', true, $store->move($eve, 'teacher', 'asked', 'refused', 'no', '2026-12-03 09:00:00'));
pin('with the new state, note and date', ['state' => 'refused', 'date' => '2026-12-03 09:00:00', 'note' => 'no'], $store->detailsOf($eve)['teacher']);
pin('move of a missing row is false', false, $store->move($eve, 'employer', 'asked', 'held', null, $now));
pin('removeIn in another state is false', false, $store->removeIn($eve, 'teacher', 'asked'));
pin('removeIn in its state is true', true, $store->removeIn($eve, 'teacher', 'refused'));
pin('and the row is gone', [], $store->detailsOf($eve));

harness_section('waiting requests');
$store->remove($bob, 'teacher');
$wait = [];
foreach (['w1' => [1, 1], 'w2' => [1, 1], 'w3' => [1, 1], 'blocked' => [1, 0], 'unconfirmed' => [0, 1]] as $name => [$active, $enabled]) {
    $wait[$name] = seed_user($admin, $name, "$name@example.test", $active, $enabled);
}
$store->insertNew($wait['w2'], 'teacher', 'asked', 'second', '2026-12-02 10:00:00');
$store->insertNew($wait['w1'], 'teacher', 'asked', null, '2026-12-01 10:00:00');
$store->insertNew($wait['w3'], 'employer', 'asked', 'third', '2026-12-03 10:00:00');
$store->insertNew($wait['w3'], 'ghost', 'asked', 'off', '2026-11-01 10:00:00');
$store->insertNew($wait['blocked'], 'teacher', 'asked', 'b', '2026-11-01 10:00:00');
$store->insertNew($wait['unconfirmed'], 'teacher', 'asked', 'u', '2026-11-01 10:00:00');
$listed = static fn (array $rows): array => array_map(static fn (array $r): string => $r['name'] . ':' . $r['role'], $rows);
$known  = ['teacher', 'employer'];
pin('oldest first, live users and given roles only', ['w1:teacher', 'w2:teacher', 'w3:employer'], $listed($store->waiting($known, null, 50, 0)));
pin('a row carries the user, note and date', [
    'user_id' => $wait['w2'], 'name' => 'w2', 'email' => 'w2@example.test', 'role' => 'teacher', 'note' => 'second', 'date' => '2026-12-02 10:00:00',
], $store->waiting($known, null, 50, 0)[1]);
pin('a missing note is null', null, $store->waiting($known, null, 50, 0)[0]['note']);
pin('filtered by role', ['w3:employer'], $listed($store->waiting($known, 'employer', 50, 0)));
pin('a filter outside the given roles lists nothing', [], $store->waiting($known, 'ghost', 50, 0));
pin('limit and offset', ['w2:teacher'], $listed($store->waiting($known, null, 1, 1)));
pin('no roles lists nothing', [], $store->waiting([], null, 50, 0));
pin('countWaiting matches', 3, $store->countWaiting($known));
pin('countWaiting by role', 2, $store->countWaiting($known, 'teacher'));
pin('countWaiting of no roles is 0 without a query', [0, 0], [$store->countWaiting([]), harness_query_count(static fn () => $store->countWaiting([]))]);
pin('held and refused rows are not waiting', 3, (static function () use ($store, $wait, $known, $now): int {
    $store->put($wait['w1'], 'employer', 'held', null, $now);
    $store->put($wait['w2'], 'employer', 'refused', 'no', $now);

    return $store->countWaiting($known);
})());

harness_section('personal data');
$out = PersonalData::export($ann);
pin('the export lists the role rows', ['teacher'], array_column($out['data']['t_user_role']['rows'] ?? [], 's_role'));
$out = PersonalData::export($wait['w2']);
pin('the export holds the request note', ['no', 'second'], array_column($out['data']['t_user_role']['rows'] ?? [], 's_note'));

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
