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
 * For tests that need user roles: role_kit_load() registers `teacher` (public, plugin "LMS", posts products,
 * with a link and a note hint) and `employer` (not public, plugin "Jobs") through the real hook,
 * role_kit_unload() is the plugins being off. Both start the registry afresh. role_kit_mode() sets how users
 * get a role. Load it after boot.php.
 */

use mindstellar\boot\CoreServices;
use mindstellar\container\Container;
use mindstellar\event\DispatcherInterface;
use mindstellar\user\role\RoleSettings;
use mindstellar\user\role\UserRoles;

/**
 * The hook callback the kit adds, so unloading removes the same one.
 */
function role_kit_callback(): Closure
{
    static $callback = null;

    return $callback ??= static function (): void {
        osc_register_user_role('teacher', array(
            'label'          => fn () => 'Teacher',
            'about'          => fn () => 'Post and sell your own courses.',
            'plugin'         => 'LMS',
            'public'         => true,
            'posts_products' => true,
            'link'           => fn () => 'https://example.test/teach',
            'link_label'     => 'Go to Teaching',
            'note_hint'      => 'What you teach and for how long.',
        ));
        osc_register_user_role('employer', array(
            'label'  => fn () => 'Employer',
            'about'  => fn () => 'Post jobs.',
            'plugin' => 'Jobs',
        ));
    };
}

/**
 * A new registry, and new role services on it, so the next read fires the hook again.
 */
function role_kit_reset(): UserRoles
{
    CoreServices::dispatcher();
    $c = Container::root();
    CoreServices::registerRoles($c);
    // Tests load no plugins, so the registry is told they are loaded.
    $c->set(UserRoles::class, static fn (Container $c): UserRoles => new UserRoles($c->get(DispatcherInterface::class), static fn (): bool => true));

    return $c->get(UserRoles::class);
}

function role_kit_load(): UserRoles
{
    osc_remove_hook(UserRoles::HOOK, role_kit_callback());
    osc_add_hook(UserRoles::HOOK, role_kit_callback());

    return role_kit_reset();
}

function role_kit_unload(): UserRoles
{
    osc_remove_hook(UserRoles::HOOK, role_kit_callback());

    return role_kit_reset();
}

/**
 * Set how users get a role: RoleSettings::ADMIN, ASK or OPEN.
 */
function role_kit_mode(string $roleId, string $mode): void
{
    osc_set_preference('mode_' . $roleId, $mode, RoleSettings::SECTION, 'STRING');
}
