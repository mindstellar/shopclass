<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\billing;

use DateTimeImmutable;
use mindstellar\base\Model;
use mindstellar\cache\CacheGroup;
use mindstellar\database\DbException;

/**
 * Settled goods orders and their money per day, counted on the day the order was placed.
 * A fully refunded order is not settled; a part refund is not taken off.
 */
final class OrderQuery extends Model
{
    protected const TABLE = 't_billing_order';

    /** OrderStore drops this group on every order write. */
    private const CACHE_GROUP = 'billing_order';
    private const CACHE_TTL   = 300;

    /**
     * Orders and sales for each day from $from to $to, both included; oldest first; a day without orders is left out.
     * An order in another currency counts as an order and adds nothing to sales.
     *
     * @param string $from     YYYY-MM-DD, site time
     * @param string $to       YYYY-MM-DD, site time
     * @param string $currency ISO 4217
     *
     * @return array<string,array{orders:int,sales:int}>|null sales in micros; null when the query failed
     */
    public static function read(string $from, string $to, string $currency): ?array
    {
        return CacheGroup::remember(
            self::CACHE_GROUP,
            'daily|' . $from . '|' . $to . '|' . $currency,
            static fn (): ?array => self::load($from, $to, $currency),
            self::CACHE_TTL
        );
    }

    /**
     * @return array<string,array{orders:int,sales:int}>|null
     */
    private static function load(string $from, string $to, string $currency): ?array
    {
        try {
            $rows = self::table()
                ->selectRaw('DATE(dt_date) AS order_day')
                ->selectRaw('COUNT(*) AS orders')
                ->selectRaw('SUM(IF(s_currency = ?, i_amount, 0)) AS sales', [$currency])
                ->whereIn('s_status', Order::SETTLED)
                ->where('i_credits', 0)
                ->where('dt_date', '>=', $from)
                ->where('dt_date', '<', (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d'))
                ->groupBy('order_day')
                ->get();
        } catch (DbException $e) {
            error_log('Orders per day could not be read: ' . $e->getMessage());

            return null;
        }

        $days = [];
        foreach ($rows as $row) {
            $days[(string) $row['order_day']] = ['orders' => (int) $row['orders'], 'sales' => (int) $row['sales']];
        }
        ksort($days);

        return $days;
    }
}
