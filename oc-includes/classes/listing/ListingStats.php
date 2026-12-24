<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\listing;

use mindstellar\category\CategoryStore;
use mindstellar\database\Db;
use mindstellar\user\UserStore;

/**
 * The listing totals kept per user, category, country, region and city, moved as a listing
 * goes live, stops being live, or changes owner, category or place.
 *
 * Inside a transaction the updates wait for the commit and are dropped on a rollback. They
 * touch rows shared by every listing, so holding them in the transaction would make
 * concurrent posts fail on MariaDB 11.6+ and lengthen the lock.
 */
final class ListingStats
{
    /** @var int[]|null the categories to recount when together() ends; null outside it */
    private static ?array $together = null;

    private function __construct()
    {
    }

    /**
     * Count one listing in. Fires `item_increase_stat` unless $announce is false.
     *
     * @param array<string,mixed> $item     fk_i_user_id, fk_i_category_id and the location ids
     * @param bool                $announce whether to fire the hook
     */
    public static function increase(array $item, bool $announce = true): void
    {
        Db::afterCommit(static function () use ($item, $announce): void {
            self::applyIncrease($item, $announce);
        });
    }

    private static function applyIncrease(array $item, bool $announce): void
    {
        self::shift(array(), $item);
        if ($announce) {
            osc_run_hook('item_increase_stat', $item);
        }
    }

    /**
     * Count one listing out. Fires `item_decrease_stat` unless $announce is false.
     *
     * @param array<string,mixed>|mixed $item     a t_item row joined with its location ids
     * @param bool                      $announce whether to fire the hook
     */
    public static function decrease($item, bool $announce = true): void
    {
        Db::afterCommit(static function () use ($item, $announce): void {
            self::applyDecrease($item, $announce);
        });
    }

    private static function applyDecrease($item, bool $announce): void
    {
        self::shift(is_array($item) ? $item : array(), array());
        if ($announce) {
            osc_run_hook('item_decrease_stat', $item);
        }
    }

    /**
     * Move the totals after an edit: out of where the listing was live, into where it is live now.
     * Fires no hook.
     *
     * @param array<string,mixed> $before the t_item row before the edit, with its location ids
     * @param array<string,mixed> $after  the same row as saved
     */
    public static function move(array $before, array $after): void
    {
        $from = ListingStatus::isLive($before) ? $before : array();
        $to   = ListingStatus::isLive($after) ? $after : array();
        Db::afterCommit(static function () use ($from, $to): void {
            self::shift($from, $to);
        });
    }

    /**
     * Run $work, and do the recounts it asks for with recountCategories() once, at its end.
     *
     * @template T
     *
     * @param callable():T $work
     *
     * @return T
     */
    public static function together(callable $work): mixed
    {
        if (self::$together !== null) {
            return $work();
        }
        self::$together = array();
        try {
            return $work();
        } finally {
            $ids            = self::$together;
            self::$together = null;
            try {
                self::recountCategories($ids);
            } catch (\Throwable $e) {
                // The changes are saved, so this is only logged.
                error_log('ListingStats: the totals were not recounted: ' . $e->getMessage());
            }
        }
    }

    /**
     * Count again what the listings of these categories count in, after they were switched on or
     * off together: their owners, their places, and the categories with their parents.
     *
     * @param int[] $categoryIds
     */
    public static function recountCategories(array $categoryIds): void
    {
        $categoryIds = array_values(array_unique(array_map('intval', $categoryIds)));
        if (self::$together !== null) {
            self::$together = array_merge(self::$together, $categoryIds);

            return;
        }
        if ($categoryIds === array()) {
            return;
        }
        Db::afterCommit(static function () use ($categoryIds): void {
            UserStore::recountInCategories($categoryIds);
            foreach (array(ListingCountStore::countries(), ListingCountStore::regions(), ListingCountStore::cities()) as $places) {
                $places->recountInCategories($categoryIds);
            }
            self::recountCategoryTotals($categoryIds);
        });
    }

    /**
     * Set the totals of these categories and of their parents: the live listings in each and below it.
     *
     * @param int[] $categoryIds
     */
    private static function recountCategoryTotals(array $categoryIds): void
    {
        $tree  = CategoryStore::tree();
        $count = array();
        foreach ($categoryIds as $id) {
            $count += array_fill_keys(array_merge(array($id), $tree->ancestors($id)), 0);
        }
        $below = array();
        foreach (array_keys($count) as $id) {
            $below[$id] = $tree->subtree($id) ?: array($id);
        }
        $own = ListingStore::liveByCategory(array_values(array_unique(array_merge(...array_values($below)))));
        foreach ($below as $id => $ids) {
            $count[$id] = array_sum(array_intersect_key($own, array_flip($ids)));
        }
        foreach (array_chunk($count, 500, true) as $chunk) {
            ListingCountStore::categories()->set($chunk);
        }
    }

    /**
     * Take one listing out of the totals of $from and put it in those of $to; an empty row is no place.
     *
     * @param array<string,mixed> $from
     * @param array<string,mixed> $to
     */
    private static function shift(array $from, array $to): void
    {
        foreach (array(
            'fk_i_user_id'      => \User::getInstance(),
            'fk_i_category_id'  => \CategoryStats::getInstance(),
            'fk_c_country_code' => \CountryStats::getInstance(),
            'fk_i_region_id'    => \RegionStats::getInstance(),
            'fk_i_city_id'      => \CityStats::getInstance(),
        ) as $column => $totals) {
            $old = (string) ($from[$column] ?? '');
            $new = (string) ($to[$column] ?? '');
            if ($old === $new) {
                continue;
            }
            if ($old !== '') {
                $totals->decreaseNumItems($old);
            }
            if ($new !== '') {
                $totals->increaseNumItems($new);
            }
        }
    }
}
