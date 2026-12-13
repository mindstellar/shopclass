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

namespace mindstellar\admin\review\event;

use mindstellar\admin\review\ReviewKind;
use mindstellar\event\Bridged;
use mindstellar\event\Event;

/**
 * Plugins add their own kinds of things that wait for the admin. A callback on `admin_review_kinds` gets this
 * event and calls add(); it returns nothing.
 */
final class ReviewKindsCollecting extends Event implements Bridged
{
    /** @var list<ReviewKind> */
    private array $kinds = [];

    public function add(ReviewKind $kind): void
    {
        $this->kinds[] = $kind;
    }

    /**
     * @return list<ReviewKind>
     */
    public function kinds(): array
    {
        return $this->kinds;
    }

    public static function legacyNames(): array
    {
        return ['admin_review_kinds'];
    }

    public function applyLegacy(string $name, callable $fn): void
    {
        $fn($this);
    }
}
