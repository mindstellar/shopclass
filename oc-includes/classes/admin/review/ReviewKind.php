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

namespace mindstellar\admin\review;

/**
 * One kind of thing that waits for the admin: what to call it, where it is dealt with and how
 * to count it.
 */
final readonly class ReviewKind
{
    public const WARNING = 'warning';
    public const INFO    = 'info';

    /**
     * @param \Closure(int):string  $text    the bell line for a count
     * @param string                $link    admin URL part, such as `?page=items&waiting=1`
     * @param string                $page    the admin `page` it opens, for moderator access
     * @param string                $source  the admin section named on its bell row
     * @param \Closure():int        $count   runs only when the counts are rebuilt
     * @param bool                  $live    counted on each read instead of kept in the snapshot
     */
    public function __construct(
        public string $id,
        private \Closure $text,
        public string $link,
        public string $menu,
        public string $submenu,
        public string $page,
        public string $source,
        public string $type,
        private \Closure $count,
        public bool $live = false
    ) {
    }

    /** The bell line for $n waiting, such as "3 listings wait for approval". */
    public function text(int $n): string
    {
        return ($this->text)($n);
    }

    /**
     * @throws \mindstellar\database\DbException
     */
    public function count(): int
    {
        return (int) ($this->count)();
    }
}
