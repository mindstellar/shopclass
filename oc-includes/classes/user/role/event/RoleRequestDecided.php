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
 * A role request ended: an admin approved or refused it, or it was cancelled (by the user, or by taking an
 * open role). Fired after the row is committed; no old-style hook name.
 */
final class RoleRequestDecided extends Event
{
    public const APPROVED = 'approved';

    public const REFUSED = 'refused';

    public const CANCELLED = 'cancelled';

    /**
     * @param string $outcome APPROVED, REFUSED or CANCELLED
     * @param int    $adminId the admin who answered; 0 for a cancel
     */
    public function __construct(
        private int $userId,
        private string $roleId,
        private string $outcome,
        private string $reason,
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

    public function outcome(): string
    {
        return $this->outcome;
    }

    /**
     * The admin's reason for a refusal; '' when none was given.
     */
    public function reason(): string
    {
        return $this->reason;
    }

    public function adminId(): int
    {
        return $this->adminId;
    }
}
