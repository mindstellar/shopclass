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
 * RolePolicy answers who holds a role: only held rows of registered roles, only for confirmed and
 * unblocked accounts, with one query per user per request; osc_user_has_role() asks it.
 *
 * Usage:  php tests/models/user/user-role-policy.php      (standalone, own scratch database)
 *         php tests/run-models.php user-role-policy       (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/role-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\auth\Actor;
use mindstellar\container\Container;
use mindstellar\database\Db;
use mindstellar\user\role\RolePolicy;
use mindstellar\user\role\RoleService;
use mindstellar\user\role\UserRoleStore;

$admin = api_admin_boot('osc_models_roles_t4_policy');
seed_locale($admin);
$p = DB_TABLE_PREFIX;

$store  = new UserRoleStore();
$now    = '2026-12-01 10:00:00';
$policy = static fn (): RolePolicy => Container::root()->get(RolePolicy::class);
$rowCount = static fn (int $uid): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_user_role WHERE fk_i_user_id = $uid")->fetch_row()[0];

$ann = seed_user($admin, 'ann', 'ann@example.test');
$store->put($ann, 'employer', 'held', null, $now);

harness_section('one role does not leak');
role_kit_load();
check('employer is held', $policy()->holds($ann, 'employer'));
check('holding employer is not holding teacher', !$policy()->holds($ann, 'teacher'));
$store->put($ann, 'pilot', 'held', null, $now);
role_kit_load();
check('nor a held row of a role nobody registered', !$policy()->holds($ann, 'pilot'));
pin('rolesOf() leaves it out', ['employer'], $policy()->rolesOf($ann));
pin('rolesOfMany() too', [$ann => ['employer']], $policy()->rolesOfMany([$ann]));
$store->remove($ann, 'pilot');

harness_section('plugin off');
$store->put($ann, 'teacher', 'held', null, $now);
role_kit_unload();
check('a held row of an unregistered role does not hold', !$policy()->holds($ann, 'teacher'));
pin('rolesOf() is empty', [], $policy()->rolesOf($ann));
pin('rolesOfMany() is empty for the user', [$ann => []], $policy()->rolesOfMany([$ann]));
pin('the rows are still there', 2, $rowCount($ann));
role_kit_load();
pin('loading the plugin brings them back', ['employer', 'teacher'], $policy()->rolesOf($ann));

harness_section('account state');
$bob = seed_user($admin, 'bob', 'bob@example.test', 0, 1);
$cat = seed_user($admin, 'cat', 'cat@example.test', 1, 0);
$store->put($bob, 'teacher', 'held', null, $now);
$store->put($cat, 'teacher', 'held', null, $now);
check('a not-confirmed user holds nothing', !$policy()->holds($bob, 'teacher'));
check('a blocked user holds nothing', !$policy()->holds($cat, 'teacher'));
$admin->query("UPDATE {$p}t_user SET b_enabled = 1 WHERE pk_i_id = $cat");
role_kit_load();
check('unblocking brings it back on the next request', $policy()->holds($cat, 'teacher'));
pin('with no role write', 1, $rowCount($cat));
check('a user id with no account holds nothing', !$policy()->holds(99999, 'teacher'));

harness_section('transaction reads');
Db::beginTransaction();
try {
    Db::execute("UPDATE {$p}t_user SET b_enabled = 0 WHERE pk_i_id = ?", [$cat]);
    check('a transaction sees the block despite a cached grant', !$policy()->holds($cat, 'teacher'));
    $policy()->forget($cat);
    check('a cold lookup sees the block', !$policy()->holds($cat, 'teacher'));
} finally {
    Db::rollBack();
}
check('a rollback leaves no cached refusal', $policy()->holds($cat, 'teacher'));

harness_section('rolesOfMany');
pin(
    'one list per user, registered roles only, [] for none',
    [$ann => ['employer', 'teacher'], $bob => ['teacher'], 99999 => []],
    $policy()->rolesOfMany([$ann, $bob, 99999, 0])
);

harness_section('cost');
role_kit_load();
$q = harness_query_count(static function () use ($policy, $ann): void {
    $policy()->holds($ann, 'teacher');
    $policy()->holds($ann, 'employer');
    $policy()->holds($ann, 'pilot');
    $policy()->rolesOf($ann);
});
pin('three holds() and a rolesOf() for one user are one statement', 1, $q);
$ids = [$ann, $bob, $cat];
for ($i = 0; $i < 22; $i++) {
    $ids[] = 5000 + $i;
}
pin('rolesOfMany() for 25 users is one statement', 1, harness_query_count(static fn () => $policy()->rolesOfMany($ids)));
$full = api_admin_seed_admin($admin, 'boss');
Container::root()->get(RoleService::class)->take($ann, 'teacher', Actor::admin($full));
check('after take() the same request sees the change', !$policy()->holds($ann, 'teacher'));
Container::root()->get(RoleService::class)->give($ann, 'teacher', Actor::admin($full));
check('and after give()', $policy()->holds($ann, 'teacher'));

role_kit_unload();
$q = harness_query_count(static function () use ($policy, $ann): void {
    $policy()->holds($ann, 'teacher');
    $policy()->rolesOf($ann);
    $policy()->rolesOfMany([$ann]);
});
pin('with no role registered they are none', 0, $q);

harness_section('osc_user_has_role');
role_kit_load();
check('with nobody signed in it is false', osc_user_has_role('teacher') === false);
check('a holder: true, as holds()', osc_user_has_role('teacher', $ann) === true && $policy()->holds($ann, 'teacher'));
$admin->query("UPDATE {$p}t_user SET b_enabled = 0 WHERE pk_i_id = $cat");
role_kit_load();
check('a blocked holder: false, as holds()', osc_user_has_role('teacher', $cat) === false && !$policy()->holds($cat, 'teacher'));
check('a role the user does not hold', osc_user_has_role('employer', $bob) === false);
test_sign_in_user(User::getInstance()->findByPrimaryKey($ann));
check('the signed-in holder: true with no user id', osc_user_has_role('teacher') === true);
test_sign_in_user(User::getInstance()->findByPrimaryKey($cat));
check('the signed-in blocked holder: false', osc_user_has_role('teacher') === false);
test_sign_in_user(null);
check('signed out again: false', osc_user_has_role('teacher') === false);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
