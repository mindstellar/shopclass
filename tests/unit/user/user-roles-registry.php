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
 * The user role registry: roles come in through the `register_user_roles` hook (old-style callback or
 * typed listener), bad ids and repeats are refused, labels are read when shown, the hook fires once.
 * DB-free. Usage: php tests/unit/user/user-roles-registry.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/role-kit.php';

use mindstellar\boot\CoreServices;
use mindstellar\container\Container;
use mindstellar\user\role\event\RolesCollecting;
use mindstellar\user\role\UserRole;
use mindstellar\user\role\UserRoles;

ini_set('error_log', '/dev/null');
error_reporting(E_ALL & ~E_DEPRECATED);

harness_section('Nothing registered');
$roles = role_kit_unload();
check('any() is false with no plugin', $roles->any() === false);
pin('all() is empty', [], $roles->all());
check('get() of an unknown id is null', $roles->get('teacher') === null);

harness_section('An old-style callback');
$roles = role_kit_load();
pin('both roles are in, in order', ['teacher', 'employer'], array_keys($roles->all()));
$t = $roles->get('teacher');
check('teacher keeps its spec', $t instanceof UserRole && $t->plugin === 'LMS' && $t->public && $t->label() === 'Teacher');
$e = $roles->get('employer');
check('employer defaults: not public', $e instanceof UserRole && !$e->public);
pin('labels() in registry order', ['teacher' => 'Teacher', 'employer' => 'Employer'], $roles->labels());
check('has() and any()', $roles->has('teacher') && !$roles->has('nobody') && $roles->any());

harness_section('The request and posting keys');
pin('teacher posts products', true, $t->postsProducts);
pin('teacher link', 'https://example.test/teach', $t->link());
pin('teacher link label, given as a string', 'Go to Teaching', $t->linkLabel());
pin('teacher note hint', 'What you teach and for how long.', $t->noteHint());
pin('employer does not post products', false, $e->postsProducts);
pin('no link is empty', '', $e->link());
pin('no link label is "Open"', 'Open', $e->linkLabel());
pin('no hint is empty', '', $e->noteHint());
$truthy = static function (): void {
    osc_register_user_role('poster', array('posts_products' => 1, 'link' => '', 'note_hint' => fn () => 'Hint <b>'));
};
role_kit_unload();
osc_add_hook(UserRoles::HOOK, $truthy);
$poster = role_kit_reset()->get('poster');
check('a truthy posts_products counts', $poster instanceof UserRole && $poster->postsProducts === true);
pin('a hint closure is read as given', 'Hint <b>', $poster->noteHint());
osc_remove_hook(UserRoles::HOOK, $truthy);

harness_section('A typed listener');
role_kit_unload();
$roles = role_kit_reset();
$listener = static function (RolesCollecting $event): void {
    $event->add(new UserRole('tutor', fn () => 'Tutor', fn () => 'Tutors.'));
};
CoreServices::dispatcher()->listen(RolesCollecting::class, $listener);
check('a listener on the event adds a role', $roles->has('tutor'));
CoreServices::dispatcher()->remove(RolesCollecting::class, $listener);

harness_section('A plugin checks registered roles before adding one');
$roles = role_kit_reset();
$hits = 0;
$nested = static function () use ($roles, &$hits): void {
    if (++$hits > 1) {
        return;
    }
    osc_register_user_role('first', ['label' => 'First']);
    if ($roles->has('first')) {
        osc_register_user_role('second', ['label' => 'Second']);
    }
};
osc_add_hook(UserRoles::HOOK, $nested);
pin('a nested read sees the roles added so far', ['first', 'second'], array_keys($roles->all()));
pin('registration ran once', 1, $hits);
osc_remove_hook(UserRoles::HOOK, $nested);

harness_section('Text is read when shown');
$calls = 0;
role_kit_unload();
$cb = static function () use (&$calls): void {
    osc_register_user_role('lazy', array('label' => function () use (&$calls) {
        $calls++;

        return 'Lazy ' . $calls;
    }));
};
osc_add_hook(UserRoles::HOOK, $cb);
$roles = role_kit_reset();
$r     = $roles->get('lazy');
pin('registering runs no label closure', 0, $calls);
pin('first read', 'Lazy 1', $r->label());
pin('second read runs it again', 'Lazy 2', $r->label());
pin('a missing about is empty', '', $r->about());
osc_remove_hook(UserRoles::HOOK, $cb);

harness_section('Bad ids and repeats');
$hits = 0;
$bad  = static function () use (&$hits): void {
    foreach (['Teacher', '1x', str_repeat('a', 33), '', 'a', 'a-b'] as $id) {
        osc_register_user_role($id, array('label' => 'x'));
    }
    osc_register_user_role('dup', array('label' => 'First'));
    osc_register_user_role('dup', array('label' => 'Second'));
    $hits++;
};
osc_add_hook(UserRoles::HOOK, $bad);
$roles = role_kit_reset();
pin('only the good, first one is kept', ['dup'], array_keys($roles->all()));
pin('the second registration does not win', 'First', $roles->get('dup')->label());
osc_remove_hook(UserRoles::HOOK, $bad);
foreach (['Teacher', '1x', str_repeat('a', 33), '', 'a'] as $id) {
    try {
        new UserRole($id, fn () => '', fn () => '');
        check('UserRole refuses "' . $id . '"', false);
    } catch (InvalidArgumentException) {
        check('UserRole refuses "' . $id . '"', true);
    }
}

harness_section('Outside the hook');
$roles = role_kit_unload();
$roles->all();
osc_register_user_role('late', array('label' => 'Late'));
check('the helper after the hook adds nothing', !$roles->has('late'));

harness_section('Once per request');
$runs = 0;
$count = static function () use (&$runs): void {
    $runs++;
};
osc_add_hook(UserRoles::HOOK, $count);
$roles = role_kit_reset();
$roles->all();
$roles->get('x');
$roles->has('y');
$roles->any();
pin('the hook ran once', 1, $runs);
osc_remove_hook(UserRoles::HOOK, $count);

harness_section('Read before the plugins are loaded');
$late   = static function (): void {
    osc_register_user_role('late_plugin', array('label' => 'Late'));
};
$loaded = false;
$runs   = 0;
osc_add_hook(UserRoles::HOOK, $count);
$early = new UserRoles(CoreServices::dispatcher(), static function () use (&$loaded): bool {
    return $loaded;
});
Container::root()->set(UserRoles::class, static fn (): UserRoles => $early);
check('an early read finds nothing', !$early->has('late_plugin'));
osc_add_hook(UserRoles::HOOK, $late);
$loaded = true;
check('a read after the plugin loads finds its role', $early->has('late_plugin'));
$early->all();
pin('then it is kept: the hook ran twice in all', 2, $runs);
osc_remove_hook(UserRoles::HOOK, $late);
osc_remove_hook(UserRoles::HOOK, $count);
role_kit_reset();

harness_section('Not built early');
$runs = 0;
osc_add_hook(UserRoles::HOOK, $count);
$roles = role_kit_reset();
pin('building the registry runs no hook', 0, $runs);
osc_remove_hook(UserRoles::HOOK, $count);

exit(harness_result());
