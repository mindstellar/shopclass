<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\user\role\event;

use mindstellar\event\Bridged;
use mindstellar\event\Event;
use mindstellar\user\role\UserRole;
use mindstellar\user\role\UserRoles;

/**
 * Plugins add their roles here, once per request, the first time the roles are read. Old callbacks on
 * `register_user_roles` get no arguments and call osc_register_user_role().
 */
final class RolesCollecting extends Event implements Bridged
{
    /** @var array<string,UserRole> */
    private array $roles = [];

    /**
     * Add a role. A second one with the same id is left out and logged.
     */
    public function add(UserRole $role): void
    {
        if (isset($this->roles[$role->id])) {
            error_log('The role "' . $role->id . '" is already registered; the first one is kept.');

            return;
        }
        $this->roles[$role->id] = $role;
    }

    /**
     * @return array<string,UserRole>
     */
    public function roles(): array
    {
        return $this->roles;
    }

    public static function legacyNames(): array
    {
        return [UserRoles::HOOK];
    }

    public function applyLegacy(string $name, callable $fn): void
    {
        $fn();
    }
}
