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

namespace mindstellar\listing\event;

use mindstellar\event\Event;

/** A disabled listing is about to be enabled. The first veto keeps it disabled. */
final class ListingEnabling extends Event
{
    private ?string $reason = null;

    public function __construct(private readonly int $itemId)
    {
    }

    public function itemId(): int
    {
        return $this->itemId;
    }

    /** A plain-text message the admin can act on. */
    public function veto(string $reason): void
    {
        $this->reason ??= $reason;
        $this->stopPropagation();
    }

    public function reason(): ?string
    {
        return $this->reason;
    }
}
