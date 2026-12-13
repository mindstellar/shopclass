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
 * Role requests in RoleService and RolePolicy: users ask, cancel and take open roles for themselves only, a full
 * admin approves or refuses, the mode is read from the settings, every write is guarded by the state it expects,
 * and the events fire once, after the write.
 *
 * Usage:  php tests/models/user/role-requests.php     (standalone, own scratch database)
 *         php tests/run-models.php role-requests      (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/role-kit.php';
require_once __DIR__ . '/../../lib/test-clock.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\auth\Actor;
use mindstellar\boot\CoreServices;
use mindstellar\container\Container;
use mindstellar\exception\ForbiddenException;
use mindstellar\exception\InvalidException;
use mindstellar\user\role\event\RoleRequestDecided;
use mindstellar\user\role\event\RoleRequested;
use mindstellar\user\role\event\UserRoleChanged;
use mindstellar\user\role\RolePolicy;
use mindstellar\user\role\RoleService;
use mindstellar\user\role\RoleSettings;
use mindstellar\utility\Clock;

$admin = api_admin_boot('osc_models_roles2_t1_requests');
seed_locale($admin);
$p = DB_TABLE_PREFIX;

$time   = strtotime('2026-12-01 10:00:00');
$onTick = null;
// A tick callback runs once, inside the service's next read of the clock.
$clock = new TestClock(static function () use (&$time, &$onTick): int {
    if ($onTick !== null) {
        $tick   = $onTick;
        $onTick = null;
        $tick();
    }

    return $time;
});
Container::root()->set(Clock::class, static fn (): Clock => $clock);
role_kit_load();
role_kit_mode('teacher', RoleSettings::ASK);
role_kit_mode('employer', RoleSettings::OPEN);
$service = static fn (): RoleService => Container::root()->get(RoleService::class);
$policy  = static fn (): RolePolicy => Container::root()->get(RolePolicy::class);

$full = api_admin_seed_admin($admin, 'boss');
$mod  = api_admin_seed_admin($admin, 'mod', true);
$boss = Actor::admin($full);

$events = [];
$d      = CoreServices::dispatcher();
$d->listen(RoleRequested::class, static function (RoleRequested $e) use (&$events): void {
    $events[] = ['requested', $e->userId(), $e->roleId(), $e->note()];
});
$d->listen(RoleRequestDecided::class, static function (RoleRequestDecided $e) use (&$events): void {
    $events[] = ['decided', $e->userId(), $e->roleId(), $e->outcome(), $e->reason(), $e->adminId()];
});
$d->listen(UserRoleChanged::class, static function (UserRoleChanged $e) use (&$events): void {
    $events[] = ['changed', $e->userId(), $e->roleId(), $e->held(), $e->adminId()];
});

$rows = static function (int $uid) use ($admin, $p): array {
    $out = [];
    $res = $admin->query("SELECT s_role, s_state, s_note, dt_date FROM {$p}t_user_role WHERE fk_i_user_id = $uid ORDER BY s_role");
    while ($r = $res->fetch_row()) {
        $out[$r[0]] = [$r[1], $r[2], $r[3]];
    }

    return $out;
};
$logs = static function (int $uid) use ($admin, $p): array {
    $out = [];
    $res = $admin->query("SELECT s_action, s_data, s_who, fk_i_who_id FROM {$p}t_log WHERE s_section = 'user' AND fk_i_id = $uid AND s_action LIKE 'role_%' ORDER BY s_action, s_data");
    while ($r = $res->fetch_row()) {
        $out[] = [$r[0], $r[1], $r[2], (int) $r[3]];
    }

    return $out;
};
// The error code a call is refused with, or '' when it is not.
$refusedWith = static function (callable $call): string {
    try {
        $call();
    } catch (ForbiddenException $e) {
        return 'forbidden';
    } catch (InvalidException $e) {
        return $e->errors()[0]['code'] ?? 'invalid';
    }

    return '';
};
$at = static fn (string $date): int => (int) strtotime($date);

harness_section('ask');
$ann    = seed_user($admin, 'ann', 'ann@example.test');
$events = [];
$service()->ask($ann, 'teacher', "  I teach maths.\n", Actor::user($ann));
pin('an asked row with the trimmed note', ['teacher' => ['asked', 'I teach maths.', '2026-12-01 10:00:00']], $rows($ann));
pin('RoleRequested fires once for a confirmed account', [['requested', $ann, 'teacher', 'I teach maths.']], $events);
pin('one log line by the user', [['role_ask', 'teacher', 'user', $ann]], $logs($ann));
check('an asked role is not held', !$policy()->holds($ann, 'teacher'));
$events = [];
pin('asking again is refused as waiting', 'waiting', $refusedWith(static fn () => $service()->ask($ann, 'teacher', 'again', Actor::user($ann))));
pin('and leaves one row as it was', ['teacher' => ['asked', 'I teach maths.', '2026-12-01 10:00:00']], $rows($ann));
pin('and fires nothing', [], $events);

$bob = seed_user($admin, 'bob', 'bob@example.test');
pin('a 501-character note is refused', 'too_long', $refusedWith(static fn () => $service()->ask($bob, 'teacher', str_repeat('é', 501), Actor::user($bob))));
pin('and writes nothing', [], $rows($bob));
$service()->ask($bob, 'teacher', str_repeat('é', 500), Actor::user($bob));
pin('500 characters is kept whole', 500, mb_strlen((string) $rows($bob)['teacher'][1]));
pin('an empty note is stored as none', null, (static function () use ($service, $rows, $admin): ?string {
    $u = seed_user($admin, 'quiet', 'quiet@example.test');
    $service()->ask($u, 'teacher', '   ', Actor::user($u));

    return $rows($u)['teacher'][1];
})());

$cat = seed_user($admin, 'cat', 'cat@example.test');
pin('an unknown role is refused', 'not_offered', $refusedWith(static fn () => $service()->ask($cat, 'pilot', '', Actor::user($cat))));
pin('an open role cannot be asked for', 'not_offered', $refusedWith(static fn () => $service()->ask($cat, 'employer', '', Actor::user($cat))));
role_kit_mode('teacher', RoleSettings::ADMIN);
pin('a role in admin mode is refused', 'not_offered', $refusedWith(static fn () => $service()->ask($cat, 'teacher', '', Actor::user($cat))));
role_kit_mode('teacher', RoleSettings::ASK);
pin('none of these wrote a row', [], $rows($cat));
$service()->give($cat, 'teacher', $boss);
pin('a held role is refused', 'held', $refusedWith(static fn () => $service()->ask($cat, 'teacher', '', Actor::user($cat))));
pin('and stays held', 'held', $rows($cat)['teacher'][0]);

harness_section('acting for someone else');
$dan = seed_user($admin, 'dan', 'dan@example.test');
role_kit_mode('employer', RoleSettings::OPEN);
$service()->ask($dan, 'teacher', 'mine', Actor::user($dan));
foreach ([
    'another user' => Actor::user($ann),
    'a guest'      => Actor::guest(),
    'an admin'     => $boss,
] as $who => $actor) {
    pin("$who cannot ask for dan", 'forbidden', $refusedWith(static fn () => $service()->ask($dan, 'employer', '', $actor)));
    pin("$who cannot cancel dan's request", 'forbidden', $refusedWith(static fn () => $service()->cancel($dan, 'teacher', $actor)));
    pin("$who cannot take an open role for dan", 'forbidden', $refusedWith(static fn () => $service()->takeOpen($dan, 'employer', $actor)));
}
pin('dan still has only his request', ['teacher' => ['asked', 'mine', '2026-12-01 10:00:00']], $rows($dan));

harness_section('open');
$eve    = seed_user($admin, 'eve', 'eve@example.test');
$events = [];
pin('takeOpen on an open role is true', true, $service()->takeOpen($eve, 'employer', Actor::user($eve)));
check('holds() at once', $policy()->holds($eve, 'employer'));
pin('it fires UserRoleChanged', [['changed', $eve, 'employer', true, 0]], $events);
pin('and logs role_open', [['role_open', 'employer', 'user', $eve]], $logs($eve));
pin('taking it again is false', false, $service()->takeOpen($eve, 'employer', Actor::user($eve)));
pin('an ask role cannot be taken', 'not_offered', $refusedWith(static fn () => $service()->takeOpen($eve, 'teacher', Actor::user($eve))));
role_kit_mode('employer', RoleSettings::ADMIN);
$fay = seed_user($admin, 'fay', 'fay@example.test');
pin('an admin role cannot be taken', 'not_offered', $refusedWith(static fn () => $service()->takeOpen($fay, 'employer', Actor::user($fay))));
pin('an unknown role cannot be taken', 'not_offered', $refusedWith(static fn () => $service()->takeOpen($fay, 'pilot', Actor::user($fay))));
pin('none of these wrote a row', [], $rows($fay));
role_kit_mode('employer', RoleSettings::ASK);
$service()->ask($fay, 'employer', 'hire', Actor::user($fay));
role_kit_mode('employer', RoleSettings::OPEN);
$events = [];
pin('takeOpen over an asked row works', true, $service()->takeOpen($fay, 'employer', Actor::user($fay)));
pin('the row is held with no note', ['held', null], array_slice($rows($fay)['employer'], 0, 2));
pin('the request ends as cancelled, then the role is held', [['decided', $fay, 'employer', 'cancelled', '', 0], ['changed', $fay, 'employer', true, 0]], $events);

harness_section('cancel');
$gus = seed_user($admin, 'gus', 'gus@example.test');
$service()->ask($gus, 'teacher', 'x', Actor::user($gus));
$events = [];
pin('cancel removes an asked row', true, $service()->cancel($gus, 'teacher', Actor::user($gus)));
pin('the row is gone', [], $rows($gus));
pin('it fires a cancelled decision', [['decided', $gus, 'teacher', 'cancelled', '', 0]], $events);
check('and logs role_cancel', in_array(['role_cancel', 'teacher', 'user', $gus], $logs($gus), true));
pin('cancel with no request is false', false, $service()->cancel($gus, 'teacher', Actor::user($gus)));
pin('cancel does not remove a held row', false, $service()->cancel($eve, 'employer', Actor::user($eve)));
pin('it stays held', 'held', $rows($eve)['employer'][0]);
$service()->ask($gus, 'teacher', 'x', Actor::user($gus));
$service()->refuse($gus, 'teacher', 'no', $boss);
pin('cancel does not remove a refused row', false, $service()->cancel($gus, 'teacher', Actor::user($gus)));
pin('it stays refused', 'refused', $rows($gus)['teacher'][0]);

harness_section('approve and refuse');
$hal = seed_user($admin, 'hal', 'hal@example.test');
$ivy = seed_user($admin, 'ivy', 'ivy@example.test');
$service()->ask($hal, 'teacher', 'hal note', Actor::user($hal));
$service()->ask($ivy, 'teacher', 'ivy note', Actor::user($ivy));
foreach ([
    'a moderator' => Actor::admin($mod),
    'the user'    => Actor::user($hal),
    'a guest'     => Actor::guest(),
    'admin rights with no admin' => Actor::admin(0),
] as $who => $actor) {
    pin("$who cannot approve", 'forbidden', $refusedWith(static fn () => $service()->approve($hal, 'teacher', $actor)));
    pin("$who cannot refuse", 'forbidden', $refusedWith(static fn () => $service()->refuse($hal, 'teacher', 'no', $actor)));
}
pin('nothing changed', 'asked', $rows($hal)['teacher'][0]);
$events = [];
$time   = $at('2026-12-05 08:00:00');
pin('a full admin approves', true, $service()->approve($hal, 'teacher', $boss));
check('approve gives holds()', $policy()->holds($hal, 'teacher'));
pin('the row is held, note cleared', ['held', null, '2026-12-05 08:00:00'], $rows($hal)['teacher']);
pin('approved, then held, with the admin', [['decided', $hal, 'teacher', 'approved', '', $full], ['changed', $hal, 'teacher', true, $full]], $events);
check('logged role_approve by the admin', in_array(['role_approve', 'teacher', 'admin', $full], $logs($hal), true));
$events = [];
pin('approving twice is false', false, $service()->approve($hal, 'teacher', $boss));
pin('and fires nothing more', [], $events);
pin('a role nobody registered cannot be approved', 'unknown', $refusedWith(static fn () => $service()->approve($ivy, 'pilot', $boss)));

pin('a full admin refuses', true, $service()->refuse($ivy, 'teacher', '  Not now.  ', $boss));
pin('the row is refused with the reason and date', ['refused', 'Not now.', '2026-12-05 08:00:00'], $rows($ivy)['teacher']);
check('a refused role is not held', !$policy()->holds($ivy, 'teacher'));
pin('the decision carries the reason and admin', [['decided', $ivy, 'teacher', 'refused', 'Not now.', $full]], $events);
check('logged role_refuse', in_array(['role_refuse', 'teacher', 'admin', $full], $logs($ivy), true));
pin('refusing again is false', false, $service()->refuse($ivy, 'teacher', '', $boss));
pin('a 501-character reason is refused', 'too_long', (static function () use ($service, $admin, $boss, $refusedWith): string {
    $u = seed_user($admin, 'long', 'long@example.test');
    $service()->ask($u, 'teacher', '', Actor::user($u));

    return $refusedWith(static fn () => $service()->refuse($u, 'teacher', str_repeat('x', 501), $boss));
})());
$jon = seed_user($admin, 'jon', 'jon@example.test');
$service()->ask($jon, 'teacher', 'x', Actor::user($jon));
$service()->refuse($jon, 'teacher', '', $boss);
pin('an empty reason is stored as none', null, $rows($jon)['teacher'][1]);

harness_section('the wait after a refusal');
$time = $at('2026-12-05 08:00:00') + 29 * 86400;
pin('29 days later is too soon', 'too_soon', $refusedWith(static fn () => $service()->ask($ivy, 'teacher', 'again', Actor::user($ivy))));
pin('mayAsk says so', 'too_soon', $policy()->mayAsk($ivy, 'teacher'));
pin('the refusal stays', ['refused', 'Not now.'], array_slice($rows($ivy)['teacher'], 0, 2));
$time = $at('2026-12-05 08:00:00') + 31 * 86400;
pin('31 days later mayAsk is clear', '', $policy()->mayAsk($ivy, 'teacher'));
$events = [];
$service()->ask($ivy, 'teacher', 'again', Actor::user($ivy));
pin('31 days later the ask works and clears the old reason', ['asked', 'again', date('Y-m-d H:i:s', $time)], $rows($ivy)['teacher']);
pin('and is announced', [['requested', $ivy, 'teacher', 'again']], $events);

harness_section('ticking a request on the edit page');
$time = $at('2026-12-10 10:00:00');
$kim  = seed_user($admin, 'kim', 'kim@example.test');
$service()->ask($kim, 'teacher', 'k', Actor::user($kim));
$events = [];
pin('setHeld gives the asked role', ['given' => ['teacher'], 'taken' => []], $service()->setHeld($kim, ['teacher'], $boss));
pin('as one approval and one change', [['decided', $kim, 'teacher', 'approved', '', $full], ['changed', $kim, 'teacher', true, $full]], $events);
check('logged once, as role_approve', in_array(['role_approve', 'teacher', 'admin', $full], $logs($kim), true));
pin('with no other log line', 2, count($logs($kim)));
$lee = seed_user($admin, 'lee', 'lee@example.test');
$service()->ask($lee, 'teacher', 'l', Actor::user($lee));
$events = [];
pin('give on an asked row', true, $service()->give($lee, 'teacher', $boss));
pin('is one approval and one change', [['decided', $lee, 'teacher', 'approved', '', $full], ['changed', $lee, 'teacher', true, $full]], $events);
$events = [];
$service()->give($jon, 'teacher', $boss);
pin('give on a refused row fires no decision', [['changed', $jon, 'teacher', true, $full]], $events);
$events = [];
$service()->setHeld($gus, ['teacher'], $boss);
pin('setHeld on a refused row fires no decision', [['changed', $gus, 'teacher', true, $full]], $events);

harness_section('races');
$max = seed_user($admin, 'max', 'max@example.test');
$onTick = static function () use ($admin, $p, $max): void {
    $admin->query("INSERT INTO {$p}t_user_role (fk_i_user_id, s_role, s_state, dt_date) VALUES ($max, 'teacher', 'held', NOW())");
};
$events = [];
pin('an ask racing a give is refused', 'changed', $refusedWith(static fn () => $service()->ask($max, 'teacher', 'late', Actor::user($max))));
pin('and the row stays held', ['held', null], array_slice($rows($max)['teacher'], 0, 2));
pin('with no event', [], $events);
$ned = seed_user($admin, 'ned', 'ned@example.test');
$service()->ask($ned, 'teacher', 'n', Actor::user($ned));
$events = [];
$service()->approve($ned, 'teacher', $boss);
$service()->approve($ned, 'teacher', $boss);
$service()->give($ned, 'teacher', $boss);
pin('approve twice and a give fire one decision', 1, count(array_filter($events, static fn (array $e): bool => $e[0] === 'decided')));

harness_section('sign-up and confirmation');
$events = [];
$ola    = seed_user($admin, 'ola', 'ola@example.test', 0);
$service()->atSignUp($ola, 'teacher', 'from sign-up');
pin('a sign-up request is written', ['asked', 'from sign-up'], array_slice($rows($ola)['teacher'], 0, 2));
pin('but not announced before the account is confirmed', [], $events);
role_kit_mode('employer', RoleSettings::ASK);
$service()->ask($ola, 'employer', 'second', Actor::user($ola));
pin('nor is a second request', [], $events);
$service()->accountStateChanged($ola);
pin('accountActive on a still unconfirmed account fires nothing', [], $events);
$admin->query("UPDATE {$p}t_user SET b_active = 1 WHERE pk_i_id = $ola");
$service()->accountStateChanged($ola);
pin('once confirmed, one event per waiting request', [['requested', $ola, 'employer', 'second'], ['requested', $ola, 'teacher', 'from sign-up']], $events);
$events = [];
$service()->accountStateChanged($ola);
pin('a second accountActive fires none', [], $events);
role_kit_mode('employer', RoleSettings::OPEN);

$pat = seed_user($admin, 'pat', 'pat@example.test');
$service()->atSignUp($pat, 'teacher', '');
pin('a confirmed sign-up is announced at once', [['requested', $pat, 'teacher', '']], $events);
$events = [];
$service()->accountStateChanged($pat);
pin('and accountActive adds nothing', [], $events);

$quin = seed_user($admin, 'quin', 'quin@example.test', 0);
$service()->atSignUp($quin, 'employer', 'ignored');
pin('an open role at sign-up is held, the note dropped', ['held', null], array_slice($rows($quin)['employer'], 0, 2));
check('but not held until the account is confirmed', !$policy()->holds($quin, 'employer'));
$admin->query("UPDATE {$p}t_user SET b_active = 1 WHERE pk_i_id = $quin");
$policy()->forget($quin);
check('then it is', $policy()->holds($quin, 'employer'));

$rae = seed_user($admin, 'rae', 'rae@example.test');
role_kit_mode('teacher', RoleSettings::ADMIN);
$service()->atSignUp($rae, 'teacher', 'x');
$service()->atSignUp($rae, 'pilot', 'x');
pin('an admin-mode or unknown role at sign-up writes nothing', [], $rows($rae));
role_kit_mode('teacher', RoleSettings::ASK);
pin('a 501-character sign-up note is refused', 'too_long', $refusedWith(static fn () => $service()->atSignUp($rae, 'teacher', str_repeat('x', 501))));
pin('and writes nothing', [], $rows($rae));

harness_section('a rolled-back write fires nothing');
$sam    = seed_user($admin, 'sam', 'sam@example.test');
$events = [];
try {
    mindstellar\database\Db::transaction(static function () use ($service, $sam): void {
        $service()->atSignUp($sam, 'teacher', 'x');

        throw new RuntimeException('the sign-up failed');
    });
} catch (RuntimeException $e) {
}
pin('no row', [], $rows($sam));
pin('no event', [], $events);

harness_section('views');
$time = $at('2026-12-20 10:00:00');
pin('forSignUp lists ask and open roles', [
    ['id' => 'teacher', 'label' => 'Teacher', 'about' => 'Post and sell your own courses.', 'mode' => 'ask', 'note_hint' => 'What you teach and for how long.'],
    ['id' => 'employer', 'label' => 'Employer', 'about' => 'Post jobs.', 'mode' => 'open', 'note_hint' => ''],
], $policy()->forSignUp());
role_kit_mode('employer', RoleSettings::ADMIN);
pin('a role in admin mode is not offered', ['teacher'], array_column($policy()->forSignUp(), 'id'));

$states = static fn (int $uid): array => array_column($policy()->forAccount($uid), 'state', 'id');
$tom    = seed_user($admin, 'tom', 'tom@example.test');
pin('no row: an ask role can be asked, an admin role is left out', ['teacher' => 'can_ask'], $states($tom));
role_kit_mode('employer', RoleSettings::OPEN);
pin('an open role can be taken', ['teacher' => 'can_ask', 'employer' => 'can_take'], $states($tom));
pin('waiting', 'asked', $states($ann)['teacher']);
pin('held', 'held', $states($hal)['teacher']);
$view = array_column($policy()->forAccount($ivy), null, 'id')['teacher'];
pin('an asked row carries its note and date', ['asked', 'again', '2027-01-05 08:00:00', ''], [$view['state'], $view['note'], $view['date'], $view['again']]);
$uma = seed_user($admin, 'uma', 'uma@example.test');
$service()->ask($uma, 'teacher', '', Actor::user($uma));
$service()->refuse($uma, 'teacher', 'Show us a course outline.', $boss);
$view = array_column($policy()->forAccount($uma), null, 'id')['teacher'];
pin('refused: reason, date and ask-again date', ['refused', 'Show us a course outline.', '2026-12-20 10:00:00', '2027-01-19 10:00:00'], [$view['state'], $view['note'], $view['date'], $view['again']]);
pin('a new refusal is in the waiting period', [false, true], [$view['ask_again'] ?? null, $view['ask_wait'] ?? null]);
$time = $at('2027-01-19 10:00:00');
$view = array_column($policy()->forAccount($uma), null, 'id')['teacher'];
pin('the retry opens at the end of the wait', [true, false], [$view['ask_again'] ?? null, $view['ask_wait'] ?? null]);
$time = $at('2026-12-20 10:00:00');
pin('account retry flags cost one role read', 1, harness_query_count(static fn () => $policy()->forAccount($uma)));
pin('the plugin link and labels come along', ['https://example.test/teach', 'Go to Teaching', 'What you teach and for how long.', 'Teacher', 'Post and sell your own courses.'], [$view['link'], $view['link_label'], $view['note_hint'], $view['label'], $view['about']]);
role_kit_mode('teacher', RoleSettings::ADMIN);
pin('a held role in admin mode still shows', 'held', $states($hal)['teacher']);
pin('a waiting request in admin mode still shows', 'asked', $states($ann)['teacher']);
role_kit_mode('teacher', RoleSettings::ASK);
role_kit_mode('employer', RoleSettings::OPEN);
pin('in open mode a refusal shows as can be taken', 'can_take', (static function () use ($service, $admin, $boss, $states): string {
    $u = seed_user($admin, 'vic', 'vic@example.test');
    role_kit_mode('employer', RoleSettings::ASK);
    $service()->ask($u, 'employer', '', Actor::user($u));
    $service()->refuse($u, 'employer', 'no', $boss);
    role_kit_mode('employer', RoleSettings::OPEN);

    return $states($u)['employer'];
})());
pin('admin badges and requests cost one role read', 1, harness_query_count(static fn () => $policy()->forEditor($ann)));
pin('the editor includes pending requests', $policy()->requestsOf($ann), $policy()->forEditor($ann)['requests'] ?? null);
pin('requestsOf lists waiting requests of registered roles', [['role' => 'teacher', 'label' => 'Teacher', 'note' => 'I teach maths.', 'date' => '2026-12-01 10:00:00']], $policy()->requestsOf($ann));
pin('requestsOf of a held role is empty', [], $policy()->requestsOf($hal));
role_kit_unload();
pin('a role whose plugin is off is left out of the account', [], $policy()->forAccount($hal));
pin('and of the requests', [], $policy()->requestsOf($ann));
pin('and cannot be asked for', 'not_offered', $policy()->mayAsk($tom, 'teacher'));

harness_section('a listener that throws');
$throwing = false;
foreach ([RoleRequested::class, RoleRequestDecided::class] as $class) {
    $d->listen($class, static function () use (&$throwing): void {
        if ($throwing) {
            throw new RuntimeException('a plugin listener failed');
        }
    });
}
$val = seed_user($admin, 'val', 'val@example.test', 0);
$service()->atSignUp($val, 'teacher', 'x');
$admin->query("UPDATE {$p}t_user SET b_active = 1 WHERE pk_i_id = $val");
$throwing = true;
$thrown   = static function (callable $call): string {
    try {
        $call();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    return '';
};
pin('outside a transaction the confirmation still reads as done', '', $thrown(static fn () => $service()->accountStateChanged($val)));
pin('inside one the cancel still reads as done', '', $thrown(static fn () => $service()->cancel($val, 'teacher', Actor::user($val))));
pin('and the row is gone', [], $rows($val));
$throwing = false;

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
