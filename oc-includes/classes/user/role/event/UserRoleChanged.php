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

use mindstellar\event\Event;

/**
 * An admin gave a user a role, or took it away. Fired after the row is written. Plugins listen on the
 * dispatcher; it has no old-style hook name.
 */
final class UserRoleChanged extends Event
{
    public function __construct(
        private int $userId,
        private string $roleId,
        private bool $held,
        private int $adminId
    ) {
    }

    public function userId(): int
    {
        return $this->userId;
    }

    public function roleId(): string
    {
        return $this->roleId;
    }

    /**
     * True when the role was given, false when it was taken.
     */
    public function held(): bool
    {
        return $this->held;
    }

    public function adminId(): int
    {
        return $this->adminId;
    }
}
