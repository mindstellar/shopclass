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
 * No user-facing writer gives or takes a role: the account and sign-up API routes, the admin user
 * patch, the web profile and sign-up forms and AccountInput all leave t_user_role as it was. The
 * API answers a roles member as it answers any member it does not know.
 *
 * Usage:  php tests/models/user/role-closed-doors.php      (standalone, own scratch database)
 *         php tests/run-models.php role-closed-doors       (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/role-kit.php';

// A controller redirect exits once an earlier file swapped the shared session or defined IS_AJAX.
if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\api\Response;
use mindstellar\apikey\ApiSettings;
use mindstellar\auth\Actor;
use mindstellar\user\AccountInput;
use mindstellar\user\AccountService;
use mindstellar\user\role\RoleSettings;
use mindstellar\user\role\UserRoleStore;

$admin = api_admin_boot('osc_models_roles_t8_doors');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
foreach ([
    'enabled_users'             => '1',
    'enabled_user_registration' => '1',
    'enabled_user_validation'   => '1',
    'language'                  => 'en_US',
] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.71';

$sue  = seed_user($admin, 'sue', 'sue@example.test');
$tom  = seed_user($admin, 'tom', 'tom@example.test');
$hash = password_hash('open sesame', PASSWORD_BCRYPT, ['cost' => BCRYPT_COST]);
$admin->query("UPDATE {$p}t_user SET s_password = '" . $admin->real_escape_string($hash) . "'");
$store = new UserRoleStore();
$store->put($sue, 'teacher', 'held', null, '2026-12-01 10:00:00');
$store->put($tom, 'employer', 'asked', 'I hire', '2026-12-01 10:00:00');
role_kit_load();

$bossId = api_admin_seed_admin($admin, 'boss');
$boss   = api_admin_key($bossId);
$call   = api_admin_caller(static fn (): ApiSettings => new ApiSettings(true, userKeys: true, registration: true));
$token  = static fn (string $email): string => (string) ($call('POST', 'auth/token', ['grant_type' => 'password', 'username' => $email, 'password' => 'open sesame'])->body()['access_token'] ?? '');
$rows   = static fn (): array => $admin->query("SELECT fk_i_user_id, s_role, s_state, s_note FROM {$p}t_user_role ORDER BY fk_i_user_id, s_role")->fetch_all(MYSQLI_ASSOC);
$before = $rows();
pin('the seeded rows', 2, count($before));
// Status and problem code, plus the pointers of any field errors.
$answer = static fn (Response $r): array => [$r->status(), $r->body()['code'] ?? null, array_column($r->body()['errors'] ?? [], 'pointer')];
$pointer = static fn (array $a, string $from, string $to): array => [$a[0], $a[1], array_map(static fn ($x) => str_replace($from, $to, (string) $x), $a[2])];

harness_section('PATCH /account');
$sueToken = $token('sue@example.test');
check('sue signs in', $sueToken !== '');
foreach (['roles' => ['employer'], 'role' => 'employer', 's_role' => 'employer'] as $member => $value) {
    $sent    = $answer($call('PATCH', 'account', ['name' => 'Sue', $member => $value], $sueToken));
    $unknown = $answer($call('PATCH', 'account', ['name' => 'Sue', 'zz_unknown' => $value], $sueToken));
    pin("$member is answered as any unknown member", $pointer($unknown, 'zz_unknown', $member), $sent);
    pin("$member writes no row", $before, $rows());
}
$call('PATCH', 'account', ['roles' => []], $sueToken);
pin('an empty roles takes nothing', $before, $rows());

harness_section('POST /users (sign-up)');
$signup  = static fn (string $name, array $more): array => ['name' => ucfirst($name), 'email' => $name . '@example.test', 'password' => 'pass word', 'username' => $name] + $more;
$sent    = $answer($call('POST', 'users', $signup('neo', ['roles' => ['teacher']])));
$unknown = $answer($call('POST', 'users', $signup('ned', ['zz_unknown' => ['teacher']])));
pin('roles is answered as any unknown member', $pointer($unknown, 'zz_unknown', 'roles'), $sent);
pin('no row for anyone', $before, $rows());

role_kit_mode('teacher', RoleSettings::ASK);
foreach (['signup_role' => 'teacher', 'signup_role_note' => 'I teach'] as $member => $value) {
    $sent    = $answer($call('POST', 'users', $signup('nia' . strlen($member), [$member => $value])));
    $unknown = $answer($call('POST', 'users', $signup('nib' . strlen($member), ['zz_unknown' => $value])));
    pin("$member is answered as any unknown member", $pointer($unknown, 'zz_unknown', $member), $sent);
}
pin('no row for anyone with teacher open to ask', $before, $rows());
role_kit_mode('teacher', RoleSettings::ADMIN);

harness_section('PATCH /admin/users/{id}');
$sent    = $answer($call('PATCH', 'admin/users/' . $tom, ['name' => 'Tom', 'roles' => ['employer', 'teacher']], $boss));
$unknown = $answer($call('PATCH', 'admin/users/' . $tom, ['name' => 'Tom', 'zz_unknown' => ['employer']], $boss));
pin('roles is answered as any unknown member', $pointer($unknown, 'zz_unknown', 'roles'), $sent);
pin('the asked row stays asked, no row is added', $before, $rows());
$call('PATCH', 'admin/users/' . $sue, ['roles' => []], $boss);
pin('an empty roles takes nothing from sue', $before, $rows());

harness_section('the web profile form');
$userRow = static fn (int $id): array => (array) $admin->query("SELECT * FROM {$p}t_user WHERE pk_i_id = $id")->fetch_assoc();
$profile = static function (int $id, array $fields) use ($userRow): array {
    test_sign_in_user($userRow($id));
    $sent = test_public_request(static fn () => (new class () extends CWebUser {
        use StopsAtRedirect;
    })->doModel(), ['page' => 'user', 'action' => 'profile_post'], $fields);
    test_sign_in_user(null);

    return $sent;
};
$sent = $profile($sue, ['s_name' => 'Sue Saved', 'roles' => ['employer'], 'roles_shown' => '1']);
pin('the profile saves', 'Sue Saved', $userRow($sue)['s_name']);
pin('roles[] with roles_shown gives nothing', $before, $rows());
$profile($sue, ['s_name' => 'Sue', 'roles_shown' => '1']);
pin('roles_shown with nothing ticked takes nothing', $before, $rows());
$profile($tom, ['s_name' => 'Tom', 'roles' => ['employer'], 'roles_shown' => '1']);
pin('an asked role is not approved by its holder', $before, $rows());

harness_section('the web sign-up form');
test_sign_in_user(null);
$sent = test_public_request(static fn () => (new class () extends CWebRegister {
    use StopsAtRedirect;
})->doModel(), ['page' => 'register', 'action' => 'register_post'], [
    's_name' => 'Web', 's_email' => 'web@example.test', 's_username' => 'webuser', 's_password' => 'Web-pass-9', 's_password2' => 'Web-pass-9',
    'roles'  => ['teacher', 'employer'], 'roles_shown' => '1',
]);
$web = (int) ($admin->query("SELECT pk_i_id FROM {$p}t_user WHERE s_email = 'web@example.test'")->fetch_row()[0] ?? 0);
check('the account is made', $web > 0);
pin('with no role row', $before, $rows());
role_kit_mode('teacher', RoleSettings::ASK);
test_public_request(static fn () => (new class () extends CWebRegister {
    use StopsAtRedirect;
})->doModel(), ['page' => 'register', 'action' => 'register_post'], [
    's_name' => 'Web2', 's_email' => 'web2@example.test', 's_username' => 'webuser2', 's_password' => 'Web-pass-9', 's_password2' => 'Web-pass-9',
    'roles'  => ['teacher'], 'role' => 'teacher', 'signup_role' => ['teacher'], 's_state' => 'held',
]);
check('with teacher open to ask, the account is made', (int) ($admin->query("SELECT pk_i_id FROM {$p}t_user WHERE s_email = 'web2@example.test'")->fetch_row()[0] ?? 0) > 0);
pin('and roles[], role, signup_role[] and s_state write no row', $before, $rows());
role_kit_mode('teacher', RoleSettings::ADMIN);

harness_section('AccountInput');
foreach ([false, true] as $asAdmin) {
    $request = ['s_name' => 'Sue', 's_email' => 'sue@example.test', 's_username' => 'sue', 'roles' => ['employer'], 'roles_shown' => '1', 'role' => 'employer', 's_role' => 'employer'];
    $form    = Params::withRequest($request, static fn (): array => AccountInput::read($asAdmin));
    $label   = $asAdmin ? 'read(true)' : 'read(false)';
    pin("$label carries no role key", [], array_values(array_filter(array_keys($form), static fn ($k): bool => str_contains(strtolower((string) $k), 'role'))));
    (new AccountService())->update($sue, $form, $asAdmin ? Actor::admin($bossId) : Actor::user($sue, '192.0.2.71'));
    pin("$label saved through AccountService writes no row", $before, $rows());
}

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
