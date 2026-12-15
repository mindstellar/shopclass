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
     * @param bool                  $adminsOnly  only full admins see it, in the bell and by mail; always on for a plugin's kind
     * @param array{0:string,1:string}|null $mailPref  [section, name] of the switch that lets it mail; null never mails
     * @param (\Closure():string)|null      $mailLabel  the mail's kind name; the source name when null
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
        public bool $live = false,
        public bool $adminsOnly = false,
        public ?array $mailPref = null,
        private ?\Closure $mailLabel = null
    ) {
    }

    /** The bell line for $n waiting, such as "3 new or edited listings wait for approval". */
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

    /** The kind's name in a mail. */
    public function mailLabel(): string
    {
        return $this->mailLabel === null ? $this->source : (string) ($this->mailLabel)();
    }

    /**
     * The kind as a plugin's: full admins only, and a text or count that throws gives an empty line or 0
     * and a log line, so one plugin cannot break the bell or the other counts.
     */
    public function forPlugin(): self
    {
        $id   = $this->id;
        $text = $this->text;
        $count = $this->count;

        return new self(
            id: $id,
            text: static function (int $n) use ($id, $text): string {
                try {
                    return (string) $text($n);
                } catch (\Throwable $e) {
                    error_log('ReviewKind ' . $id . ' text: ' . $e->getMessage());

                    return $id;
                }
            },
            link: $this->link,
            menu: $this->menu,
            submenu: $this->submenu,
            page: $this->page,
            source: $this->source,
            type: $this->type,
            count: static function () use ($id, $count): int {
                try {
                    return (int) $count();
                } catch (\Throwable $e) {
                    error_log('ReviewKind ' . $id . ' count: ' . $e->getMessage());

                    return 0;
                }
            },
            live: $this->live,
            adminsOnly: true,
            mailPref: $this->mailPref,
            mailLabel: $this->mailLabel
        );
    }
}
