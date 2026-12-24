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

namespace mindstellar\moderation;

use mindstellar\database\Db;

/**
 * Listings that wait for the admin: held for approval, hidden by the keyword filter, or reported
 * by visitors. Each rule is written once, for both the count and the admin list.
 */
final class ListingReviewQuery
{
    /** A t_item_stats row (alias s) with a report of any kind. */
    public const ANY_REPORT = 's.i_num_spam > 0 OR s.i_num_bad_classified > 0 OR s.i_num_repeated > 0'
        . ' OR s.i_num_offensive > 0 OR s.i_num_expired > 0';

    private function __construct()
    {
    }

    /**
     * Listings with an approval marker that are still blocked; a marker of a listing waiting for
     * its owner's e-mail (still enabled) is left out.
     *
     * @throws \mindstellar\database\DbException
     */
    public static function waiting(): int
    {
        return (int) Db::scalar(
            'SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . 't_item i WHERE ' . self::waitingSql('i')
        );
    }

    /**
     * Which of these listings are in the approval queue.
     *
     * @param int[] $itemIds
     * @return array<int,true> keyed by listing id
     */
    public static function waitingAmong(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $table = DB_TABLE_PREFIX . 't_item';
        $rows  = Db::table($table)->select('pk_i_id')->whereIn('pk_i_id', $itemIds)
            ->whereRaw(self::waitingSql($table))->get();

        return array_fill_keys(array_column($rows, 'pk_i_id'), true);
    }

    /**
     * The waiting() condition for one t_item row, to add to a listing search.
     *
     * @param string $itemAlias the t_item table name or alias in the outer query, without a dot
     *
     * @throws \InvalidArgumentException on an alias that is not a plain name
     */
    public static function waitingSql(string $itemAlias): string
    {
        self::checkAlias($itemAlias);

        return '(' . $itemAlias . '.b_enabled = 0 AND ' . $itemAlias . '.pk_i_id IN (SELECT CAST(rq_kv.s_key AS UNSIGNED) FROM '
            . DB_TABLE_PREFIX . "t_key_value rq_kv WHERE rq_kv.s_group = '" . ListingApproval::GROUP . "'"
            . ' AND (rq_kv.dt_expires IS NULL OR rq_kv.dt_expires > UTC_TIMESTAMP())))';
    }

    /**
     * Listings the keyword filter hid that are still marked spam and blocked.
     *
     * @throws \mindstellar\database\DbException
     */
    public static function flagged(): int
    {
        return (int) Db::scalar('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . 't_item i WHERE ' . self::flaggedSql('i'));
    }

    /**
     * The flagged() condition for one t_item row, to add to a listing search.
     *
     * @param string $itemAlias the t_item table name or alias in the outer query, without a dot
     *
     * @throws \InvalidArgumentException on an alias that is not a plain name
     */
    public static function flaggedSql(string $itemAlias): string
    {
        self::checkAlias($itemAlias);

        return '(' . $itemAlias . '.b_spam = 1 AND ' . $itemAlias . '.b_enabled = 0 AND ' . $itemAlias . '.pk_i_id IN (SELECT rq_l.fk_i_item_id FROM '
            . DB_TABLE_PREFIX . "t_item_moderation_log rq_l WHERE rq_l.s_source = 'keyword'))";
    }

    /**
     * Listings the Reported listings screen shows (any report counter above 0), less those
     * already marked spam.
     *
     * @throws \mindstellar\database\DbException
     */
    public static function reported(): int
    {
        return (int) Db::scalar(
            'SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . 't_item_stats s'
            . ' JOIN ' . DB_TABLE_PREFIX . 't_item i ON i.pk_i_id = s.fk_i_item_id'
            . ' WHERE (' . self::ANY_REPORT . ') AND i.b_spam = 0'
        );
    }

    private static function checkAlias(string $itemAlias): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $itemAlias) !== 1) {
            throw new \InvalidArgumentException('The item alias is a plain table name or alias.');
        }
    }
}
