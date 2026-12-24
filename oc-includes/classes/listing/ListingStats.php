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

use mindstellar\database\Db;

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
