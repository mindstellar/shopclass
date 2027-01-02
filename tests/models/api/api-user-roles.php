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
 * The read-only `roles` member of the user object: every held role for the user and admins, only
 * public roles for everyone else, one query for a page of users and none when it is not wanted.
 *
 * Usage:  php tests/models/api/api-user-roles.php      (standalone, own scratch database)
 *         php tests/run-models.php api-user-roles      (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/role-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\api\Response;
use mindstellar\api\schema\Schema;
use mindstellar\apikey\ApiKeys;
use mindstellar\apikey\KeyOwner;
use mindstellar\apikey\Scopes;
use mindstellar\model\ApiCredential;
use mindstellar\user\role\UserRoleStore;
use mindstellar\utility\SystemClock;

$admin = api_admin_boot('osc_models_roles_t8_api');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
foreach (['enabled_users' => '1', 'language' => 'en_US'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();

$sue   = seed_user($admin, 'sue', 'sue@example.test');
$tom   = seed_user($admin, 'tom', 'tom@example.test');
$ann   = seed_user($admin, 'ann', 'ann@example.test');
$store = new UserRoleStore();
$now   = '2026-12-01 10:00:00';
$store->put($sue, 'teacher', 'held', null, $now);
$store->put($sue, 'employer', 'held', null, $now);
$store->put($ann, 'teacher', 'asked', null, $now);

$bossId = api_admin_seed_admin($admin, 'boss');
$boss   = api_admin_key($bossId);
$keys   = new ApiKeys(new ApiCredential(), new Scopes(), new SystemClock());
$key    = static fn (int $user): string => $keys->create('key', 'script', ['listings:read', 'account:read'], KeyOwner::user($user))->token();
$call   = api_admin_caller();
$roles  = static function (Response $r): array {
    $roles = $r->body()['data']['roles'] ?? null;
    if (is_array($roles)) {
        sort($roles);
    }

    return [$r->status(), $roles];
};
role_kit_load();

harness_section('GET /account');
pin('a user holding teacher and employer sees both', [200, ['employer', 'teacher']], $roles($call('GET', 'account', null, $key($sue))));
pin('a user with none: []', [200, []], $roles($call('GET', 'account', null, $key($tom))));
pin('an asked role is not held: []', [200, []], $roles($call('GET', 'account', null, $key($ann))));

harness_section('GET /users/{id}, the public view');
$tomKey = $key($tom);
pin('another user sees only the public role', [200, ['teacher']], $roles($call('GET', 'users/' . $sue, null, $tomKey)));
pin('matches the schema', [], api_admin_schema_errors('UserDocument', $call('GET', 'users/' . $sue, null, $tomKey)));

harness_section('admin view');
pin('GET /admin/users/{id}: both', [200, ['employer', 'teacher']], $roles($call('GET', 'admin/users/' . $sue, null, $boss)));
$list   = $call('GET', 'admin/users', null, $boss);
$byId   = array_column($list->body()['data'] ?? [], 'roles', 'id');
pin('the admin list: both for sue, none for tom and ann', [['employer', 'teacher'], [], []], [$byId[$sue] ?? null, $byId[$tom] ?? null, $byId[$ann] ?? null]);
pin('matches the schema', [], api_admin_schema_errors('UserPage', $list));

harness_section('plugin off');
role_kit_unload();
pin('the roles of a plugin that is off are not shown', [200, []], $roles($call('GET', 'admin/users/' . $sue, null, $boss)));
role_kit_load();

harness_section('cost');
for ($i = 0; $i < 22; $i++) {
    $u = seed_user($admin, 'extra' . $i, 'extra' . $i . '@example.test');
    $store->put($u, $i % 2 === 0 ? 'teacher' : 'employer', 'held', null, $now);
}
$page   = static fn (array $query = []): Response => $call('GET', 'admin/users', null, $boss, [], ['limit' => '25'] + $query);
$cost   = static function (array $query = []) use ($page): int {
    $page($query);

    return harness_query_count(static fn () => $page($query));
};
pin('the page has 25 users', 25, count($page()->body()['data'] ?? []));
$withRoles = $cost();
$fewer     = $cost(['limit' => '5']);
role_kit_unload();
$noRoles  = $cost();
$noFewer  = $cost(['limit' => '5']);
role_kit_load();
pin('25 users: one role statement, not 25', 1, $withRoles - $noRoles);
pin('5 users: the same one', 1, $fewer - $noFewer);
pin('fields= without roles: none', $cost(['fields' => 'id,name']), (static function () use ($cost): int {
    role_kit_unload();
    $n = $cost(['fields' => 'id,name']);
    role_kit_load();

    return $n;
})());
pin('fields=roles still shows them', ['employer', 'teacher'], (static function () use ($call, $boss, $sue): array {
    $r = $call('GET', 'admin/users/' . $sue, null, $boss, [], ['fields' => 'id,roles']);
    $roles = (array) ($r->body()['data']['roles'] ?? []);
    sort($roles);

    return $roles;
})());
pin('one user alone (GET /users/{id}) reads its roles in one statement', 1, (static function () use ($call, $sue, $tomKey): int {
    $one = static fn () => $call('GET', 'users/' . $sue, null, $tomKey);
    $one();
    $with = harness_query_count($one);
    role_kit_unload();
    $one();
    $without = harness_query_count($one);
    role_kit_load();

    return $with - $without;
})());

harness_section('the OpenAPI document');
$user = Schema::components()['User'] ?? [];
pin('roles is an array of strings, read-only', ['array', 'string', true], [
    $user['properties']['roles']['type'] ?? null, $user['properties']['roles']['items']['type'] ?? null, $user['properties']['roles']['readOnly'] ?? null,
]);
$bodies = [];
foreach (Schema::components() as $name => $schema) {
    if (isset($schema['properties']['roles']) && $name !== 'User') {
        $bodies[] = $name;
    }
}
pin('no other component, and so no request body, has roles', [], $bodies);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
