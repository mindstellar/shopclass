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

use InvalidArgumentException;

/**
 * A role a plugin registers. The label and the "what you get" line are read when shown, so they follow the locale.
 */
final class UserRole
{
    public const ID_PATTERN = '/^[a-z][a-z0-9_]{1,31}$/';

    private \Closure $label;

    private \Closure $about;

    /**
     * @param \Closure():string $label
     * @param \Closure():string $about
     *
     * @throws InvalidArgumentException on a bad id
     */
    public function __construct(
        public readonly string $id,
        \Closure $label,
        \Closure $about,
        public readonly string $plugin = '',
        public readonly bool $public = false
    ) {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException('A role id is 2 to 32 letters, digits or underscores, starting with a letter: "' . $id . '"');
        }
        $this->label = $label;
        $this->about = $about;
    }

    public function label(): string
    {
        return (string) ($this->label)();
    }

    public function about(): string
    {
        return (string) ($this->about)();
    }
}
