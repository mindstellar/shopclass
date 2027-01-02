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
 * A user's request for a role starts to wait for an answer: they asked with a confirmed account, or the
 * account they asked with at sign-up was confirmed. Fired after the row is committed; no old-style hook name.
 */
final class RoleRequested extends Event
{
    public function __construct(
        private int $userId,
        private string $roleId,
        private string $note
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

    public function note(): string
    {
        return $this->note;
    }
}
