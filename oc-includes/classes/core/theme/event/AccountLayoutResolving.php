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

namespace mindstellar\theme\event;

use mindstellar\event\Bridged;
use mindstellar\event\Event;

/** The account layout before core applies context and page overrides. */
final class AccountLayoutResolving extends Event implements Bridged
{
    public function __construct(private readonly string $page, private array $options)
    {
    }

    /** The account or billing page key, such as user-signin or billing-orders. */
    public function page(): string
    {
        return $this->page;
    }

    /** Theme settings with changes from earlier listeners. */
    public function options(): array
    {
        return $this->options;
    }

    /** Replace the settings before core applies context and page overrides. */
    public function setOptions(array $options): void
    {
        $this->options = $options;
    }

    public static function legacyNames(): array
    {
        return ['account_layout'];
    }

    public function applyLegacy(string $name, callable $fn): void
    {
        $options = $fn($this->options, $this->page);
        if (is_array($options)) {
            $this->options = $options;
        }
    }
}
