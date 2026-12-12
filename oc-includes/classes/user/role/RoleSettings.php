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

namespace mindstellar\user\role;

/**
 * How users get each role, stored as preference `mode_<role id>` in section `user_roles`.
 */
final class RoleSettings
{
    public const SECTION = 'user_roles';

    /** Only an admin gives the role. */
    public const ADMIN = 'admin';

    /** Users ask and an admin approves. */
    public const ASK = 'ask';

    /** Anyone may take it. */
    public const OPEN = 'open';

    public const MODES = [self::ADMIN, self::ASK, self::OPEN];

    public function __construct(private UserRoles $roles)
    {
    }

    /**
     * The stored mode; a missing or unknown value is ADMIN.
     */
    public function mode(string $roleId): string
    {
        $stored = (string) osc_get_preference(self::name($roleId), self::SECTION);

        return in_array($stored, self::MODES, true) ? $stored : self::ADMIN;
    }

    /**
     * Store the modes of registered roles; other ids and values are dropped.
     *
     * @param array<string,string> $modes role id => mode
     */
    public function save(array $modes): void
    {
        foreach ($modes as $roleId => $mode) {
            if (!is_string($roleId) || !is_string($mode) || !$this->roles->has($roleId) || !in_array($mode, self::MODES, true)) {
                continue;
            }
            osc_set_preference(self::name($roleId), $mode, self::SECTION, 'STRING');
        }
    }

    private static function name(string $roleId): string
    {
        return 'mode_' . $roleId;
    }
}
