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
 * RoleService is the only writer of roles: a full admin gives and takes, everyone else is refused,
 * each change is one log line and one event, and the role modes are stored per registered role.
 *
 * Usage:  php tests/models/user/user-role-service.php     (standalone, own scratch database)
 *         php tests/run-models.php user-role-service      (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/role-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\auth\Actor;
use mindstellar\boot\CoreServices;
use mindstellar\container\Container;
use mindstellar\database\DbException;
use mindstellar\exception\ForbiddenException;
use mindstellar\exception\InvalidException;
use mindstellar\exception\NotFoundException;
use mindstellar\user\role\event\UserRoleChanged;
use mindstellar\user\role\RolePolicy;
use mindstellar\user\role\RoleService;
use mindstellar\user\role\RoleSettings;
use mindstellar\user\role\UserRoleStore;

$admin = api_admin_boot('osc_models_roles_t4_service');
seed_locale($admin);
$p = DB_TABLE_PREFIX;

role_kit_load();
$service = static fn (): RoleService => Container::root()->get(RoleService::class);
$policy  = static fn (): RolePolicy => Container::root()->get(RolePolicy::class);
$store   = new UserRoleStore();
$now     = '2026-12-01 10:00:00';

$full = api_admin_seed_admin($admin, 'boss');
$mod  = api_admin_seed_admin($admin, 'mod', true);
$by   = Actor::admin($full);

$events = [];
CoreServices::dispatcher()->listen(UserRoleChanged::class, static function (UserRoleChanged $e) use (&$events): void {
    $events[] = [$e->userId(), $e->roleId(), $e->held(), $e->adminId()];
});
$logs = static function (int $uid) use ($admin, $p): array {
    $out = [];
    $res = $admin->query("SELECT s_action, s_data, s_who, fk_i_who_id FROM {$p}t_log WHERE s_section = 'user' AND fk_i_id = $uid AND s_action LIKE 'role_%' ORDER BY s_action, s_data");
    while ($r = $res->fetch_row()) {
        $out[] = [$r[0], $r[1], $r[2], (int) $r[3]];
    }

    return $out;
};
$rows = static function (int $uid) use ($admin, $p): array {
    $out = [];
    $res = $admin->query("SELECT s_role, s_state, s_note FROM {$p}t_user_role WHERE fk_i_user_id = $uid ORDER BY s_role");
    while ($r = $res->fetch_row()) {
        $out[$r[0]] = [$r[1], $r[2]];
    }

    return $out;
};

harness_section('give and take');
$ann    = seed_user($admin, 'ann', 'ann@example.test');
$events = [];
check('give teacher changes something', $service()->give($ann, 'teacher', $by) === true);
check('give employer changes something', $service()->give($ann, 'employer', $by) === true);
pin('two rows', ['employer' => ['held', null], 'teacher' => ['held', null]], $rows($ann));
check('holds() is true for each', $policy()->holds($ann, 'teacher') && $policy()->holds($ann, 'employer'));
pin('rolesOf() lists both', ['employer', 'teacher'], $policy()->rolesOf($ann));
pin('one event per give, with the admin', [[$ann, 'teacher', true, $full], [$ann, 'employer', true, $full]], $events);
pin('one log line per give, with the admin', [['role_give', 'employer', 'admin', $full], ['role_give', 'teacher', 'admin', $full]], $logs($ann));

$events = [];
check('giving a held role again changes nothing', $service()->give($ann, 'teacher', $by) === false);
pin('still one teacher row', 2, count($rows($ann)));
pin('no event for it', [], $events);
pin('no log line for it', 2, count($logs($ann)));

check('take employer changes something', $service()->take($ann, 'employer', $by) === true);
pin('teacher stays', ['teacher' => ['held', null]], $rows($ann));
pin('the take fired with held false', [[$ann, 'employer', false, $full]], $events);
pin('and logged', ['role_take', 'employer', 'admin', $full], $logs($ann)[2] ?? null);
check('take of a role not held is false', $service()->take($ann, 'employer', $by) === false);

harness_section('asked and refused rows');
$bob = seed_user($admin, 'bob', 'bob@example.test');
$store->put($bob, 'teacher', 'asked', 'please', $now);
$store->put($bob, 'employer', 'refused', 'no', $now);
check('an asked row does not hold', !$policy()->holds($bob, 'teacher'));
check('a refused row does not hold', !$policy()->holds($bob, 'employer'));
check('take on an asked row changes nothing', $service()->take($bob, 'teacher', $by) === false);
pin('the asked row stays', ['asked', 'please'], $rows($bob)['teacher']);
check('give turns asked into held', $service()->give($bob, 'teacher', $by));
check('give turns refused into held', $service()->give($bob, 'employer', $by));
pin('both held, notes cleared', ['employer' => ['held', null], 'teacher' => ['held', null]], $rows($bob));

harness_section('refused callers');
$cat = seed_user($admin, 'cat', 'cat@example.test');
$store->put($cat, 'teacher', 'held', null, $now);
$callers = [
    'a moderator'   => Actor::admin($mod),
    'the user'      => Actor::user($cat),
    'a guest'       => Actor::guest(),
    'admin rights with no admin' => Actor::admin(0),
    'an admin id with no row'    => Actor::admin(99999),
];
foreach ($callers as $who => $actor) {
    foreach ([
        'give'    => static fn () => $service()->give($cat, 'employer', $actor),
        'take'    => static fn () => $service()->take($cat, 'teacher', $actor),
        'setHeld' => static fn () => $service()->setHeld($cat, ['employer'], $actor),
    ] as $what => $call) {
        $threw = false;
        try {
            $call();
        } catch (ForbiddenException $e) {
            $threw = true;
        }
        check("$who is refused by $what", $threw);
    }
}
pin('no row changed', ['teacher' => ['held', null]], $rows($cat));

harness_section('bad targets');
$threw = '';
try {
    $service()->give($cat, 'pilot', $by);
} catch (InvalidException $e) {
    $threw = 'invalid';
}
pin('a role nobody registered is refused', 'invalid', $threw);
$threw = '';
try {
    $service()->give(99999, 'teacher', $by);
} catch (NotFoundException $e) {
    $threw = 'not found';
}
pin('a user that does not exist is refused', 'not found', $threw);
pin('and has no row', [], $rows(99999));

harness_section('setHeld');
$dan = seed_user($admin, 'dan', 'dan@example.test');
$store->put($dan, 'teacher', 'held', null, $now);
$store->put($dan, 'pilot', 'held', null, $now);
pin('held teacher, ticked employer: gives employer, takes teacher', ['given' => ['employer'], 'taken' => ['teacher']], $service()->setHeld($dan, ['employer', 'pilot'], $by));
pin('a ticked role whose plugin is off stays', ['employer' => ['held', null], 'pilot' => ['held', null]], $rows($dan));
$store->put($dan, 'teacher', 'asked', 'me', $now);
pin('an asked row left unticked stays', ['given' => [], 'taken' => []], $service()->setHeld($dan, ['employer', 'ghost', 'pilot'], $by));
pin('asked, and the unknown ticked ids are ignored', ['employer' => ['held', null], 'pilot' => ['held', null], 'teacher' => ['asked', 'me']], $rows($dan));
pin('ticking the asked one makes it held', ['given' => ['teacher'], 'taken' => []], $service()->setHeld($dan, ['teacher', 'employer', 'pilot'], $by));
pin('nothing else ticked takes both', ['given' => [], 'taken' => ['teacher', 'employer']], $service()->setHeld($dan, ['pilot'], $by));
$store->put($dan, 'ghost', 'held', null, $now);
pin('an unticked role whose plugin is off is taken', ['given' => [], 'taken' => ['ghost']], $service()->setHeld($dan, ['pilot'], $by));
pin('and its row is gone', ['pilot' => ['held', null]], $rows($dan));

harness_section('a failed role save');
$events = [];
$before = $logs($dan);
$admin->query("CREATE TRIGGER {$p}stop_role_save BEFORE DELETE ON {$p}t_user_role
               FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'blocked by test'");
$failed = false;
try {
    // Give teacher, then fail taking the unregistered pilot role.
    $service()->setHeld($dan, ['teacher'], $by);
} catch (DbException $e) {
    $failed = true;
} finally {
    $admin->query("DROP TRIGGER {$p}stop_role_save");
}
check('the second change failed', $failed);
pin('both role changes roll back', ['pilot' => ['held', null]], $rows($dan));
pin('no event escaped', [], $events);
pin('no role log escaped', $before, $logs($dan));

harness_section('take of a role whose plugin is off');
role_kit_unload();
pin('take still removes the held row', true, $service()->take($dan, 'pilot', $by));
role_kit_load();

harness_section('settings');
$settings = static fn (): RoleSettings => Container::root()->get(RoleSettings::class);
pin('a role with nothing stored is admin', 'admin', $settings()->mode('teacher'));
$settings()->save(['teacher' => 'ask', 'employer' => 'open', 'pilot' => 'open']);
pin('teacher is stored as ask', 'ask', $settings()->mode('teacher'));
pin('employer is stored as open', 'open', $settings()->mode('employer'));
pin('an unregistered id is not stored', '', (string) osc_get_preference('mode_pilot', RoleSettings::SECTION));
$settings()->save(['teacher' => 'root']);
pin('an unknown value is dropped', 'ask', $settings()->mode('teacher'));
$settings()->save(['teacher' => 'admin']);
pin('admin is stored', 'admin', $settings()->mode('teacher'));
osc_set_preference('mode_employer', 'root', RoleSettings::SECTION);
pin('a stored bad value reads as admin', 'admin', $settings()->mode('employer'));
pin('in the table too', 'admin', (string) $admin->query("SELECT s_value FROM {$p}t_preference WHERE s_section = 'user_roles' AND s_name = 'mode_teacher'")->fetch_row()[0]);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
