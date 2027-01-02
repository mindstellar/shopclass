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

use mindstellar\model\KeyValue;

/**
 * The site's review counts, kept as one t_key_value row so an admin page reads one row instead
 * of running a count per kind. One request at a time rebuilds it, behind a lock.
 */
final class ReviewCounts
{
    public const GROUP = 'review';
    public const KEY   = 'counts';
    public const LOCK  = 'counts:lock';

    /** Seconds a snapshot stays fresh. */
    public const FRESH = 60;

    /** Seconds a rebuild may hold the lock before another request takes it over. */
    public const LOCK_FOR = 30;

    /** Seconds the row is kept, so a busy lock still has numbers to show. */
    public const KEEP = 86400;

    private const STALE = 'stale';

    private const BUILDING = 'building';

    public function __construct(private KeyValue $store = new KeyValue())
    {
    }

    /**
     * The counts of $kinds: the snapshot while fresh, else a rebuild. A request that loses the
     * lock gets the old numbers, or zeros when there are none.
     *
     * @param ReviewKind[] $kinds the kinds kept in the snapshot
     *
     * @return array<string,int>
     * @throws \mindstellar\database\DbException
     */
    public function read(array $kinds, ?int $now = null): array
    {
        $now  = $now ?? time();
        $row  = $this->store->get(self::GROUP, self::KEY, $now);
        $kept = $row === null ? null : self::decode($row['value']);
        if ($kept !== null && $row['state'] === null && ($row['updated'] ?? $row['created']) > $now - self::FRESH
            && array_diff_key(self::ids($kinds), $kept) === []) {
            return self::pick($kinds, $kept);
        }
        if (!$this->store->claim(self::GROUP, self::LOCK, $now + self::LOCK_FOR, 'locked', null, $now, $now - self::LOCK_FOR)) {
            return self::pick($kinds, $kept ?? []);
        }
        try {
            // A change marked during the rebuild turns BUILDING to stale, and the write below then skips.
            $this->store->set(self::GROUP, self::KEY, $row['value'] ?? null, $now + self::KEEP, self::BUILDING, $now);
            $counts = [];
            foreach ($kinds as $kind) {
                $counts[$kind->id] = max(0, $kind->count());
            }
            $this->store->update(self::GROUP, self::KEY, (string) json_encode($counts), null, self::BUILDING, $now);
        } finally {
            $this->store->delete(self::GROUP, self::LOCK);
        }

        return $counts;
    }

    /**
     * Make the next read rebuild, and a rebuild under way not save. One UPDATE; nothing to do
     * when there is no snapshot yet.
     *
     * @throws \mindstellar\database\DbException
     */
    public function markStale(): void
    {
        $this->store->updateState(self::GROUP, self::KEY, self::STALE);
    }

    /**
     * @param ReviewKind[] $kinds
     *
     * @return array<string,int>
     */
    private static function ids(array $kinds): array
    {
        $ids = [];
        foreach ($kinds as $kind) {
            $ids[$kind->id] = 0;
        }

        return $ids;
    }

    /**
     * @param ReviewKind[]       $kinds
     * @param array<string,int>  $kept
     *
     * @return array<string,int>
     */
    private static function pick(array $kinds, array $kept): array
    {
        $out = [];
        foreach ($kinds as $kind) {
            $out[$kind->id] = (int) ($kept[$kind->id] ?? 0);
        }

        return $out;
    }

    /** @return array<string,int>|null */
    private static function decode(?string $value): ?array
    {
        $data = $value === null ? null : json_decode($value, true);
        if (!is_array($data)) {
            return null;
        }
        $out = [];
        foreach ($data as $id => $n) {
            if (is_string($id) && is_int($n)) {
                $out[$id] = $n;
            }
        }

        return $out;
    }
}
