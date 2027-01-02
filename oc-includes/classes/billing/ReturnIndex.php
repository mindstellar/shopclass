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

use mindstellar\model\KeyValue;

/**
 * The t_key_value index of returns, since order meta cannot be searched: one row per order with an
 * open return, and one per order whose newest return closed in the last year. Returns writes it in
 * the same transaction as the order's meta; the admin Returns tab reads it here.
 */
final class ReturnIndex
{
    /** Group of orders with an open return; the key is the order id, the state the return's. */
    public const OPEN_GROUP = 'order_return_open';

    /** Group of orders whose newest return closed in the last DONE_DAYS. */
    public const DONE_GROUP = 'order_return_done';

    /** listed() filters. */
    public const SHOW = array('open', 'requested', 'accepted', 'all');

    private const DONE_DAYS = 365;

    private function __construct()
    {
    }

    /**
     * Keep the order's row in step with its newest return, in the caller's transaction.
     */
    public static function write(int $orderId, ReturnRequest $return): void
    {
        $kv    = new KeyValue();
        $key   = (string) $orderId;
        $value = (string) json_encode(array('n' => $return->n, 'at' => $return->askedAt()));
        if ($return->isOpen()) {
            $kv->set(self::OPEN_GROUP, $key, $value, null, $return->state);

            return;
        }
        $kv->delete(self::OPEN_GROUP, $key);
        $kv->set(self::DONE_GROUP, $key, $value, time() + self::DONE_DAYS * 86400, $return->state);
    }

    /**
     * Returns for the admin list, newest asked first. A row whose order no longer holds that return
     * is left out; prune() deletes it.
     *
     * @param string $show One of SHOW: open, requested (waiting for the shop), accepted, all
     *
     * @return list<array{order:Order,return:ReturnRequest}>
     */
    public static function listed(string $show, int $limit = 100): array
    {
        if (!in_array($show, self::SHOW, true)) {
            return array();
        }
        $out = array();
        foreach (self::rows($show === 'all' ? array(self::OPEN_GROUP, self::DONE_GROUP) : array(self::OPEN_GROUP)) as $row) {
            if ($row['return'] !== null && (!in_array($show, ReturnRequest::OPEN, true) || $row['return']->state === $show)) {
                $out[] = array('order' => $row['order'], 'return' => $row['return']);
            }
        }
        usort($out, static fn (array $a, array $b): int => array($b['return']->askedAt(), $b['order']->getId()) <=> array($a['return']->askedAt(), $a['order']->getId()));

        return array_slice($out, 0, max(1, $limit));
    }

    /**
     * Delete the rows whose order no longer holds that return in that group, as when the order was
     * deleted; nothing else would ever remove them.
     */
    public static function prune(): void
    {
        $kv = new KeyValue();
        foreach (self::rows(array(self::OPEN_GROUP, self::DONE_GROUP)) as $row) {
            if ($row['return'] === null) {
                $kv->delete($row['group'], $row['key'], $row['state'], $row['value']);
            }
        }
    }

    /**
     * Open returns, in one read.
     *
     * @return array{open:int,requested:int,accepted:int}
     */
    public static function counts(): array
    {
        $counts = array('open' => 0, 'requested' => 0, 'accepted' => 0);
        foreach ((new KeyValue())->group(self::OPEN_GROUP) as $row) {
            $counts['open']++;
            if (isset($counts[(string) $row['state']])) {
                $counts[(string) $row['state']]++;
            }
        }

        return $counts;
    }

    /**
     * Whether any return is open or closed in the last year.
     */
    public static function any(): bool
    {
        $kv = new KeyValue();

        return $kv->group(self::OPEN_GROUP) !== array() || $kv->group(self::DONE_GROUP) !== array();
    }

    /**
     * The rows of $groups with their order and return; the return is null when the order no longer
     * holds it in that group.
     *
     * @param string[] $groups
     *
     * @return list<array{group:string,key:string,state:string|null,value:string|null,order:Order|null,return:ReturnRequest|null}>
     */
    private static function rows(array $groups): array
    {
        $kv   = new KeyValue();
        $rows = array();
        foreach ($groups as $group) {
            foreach ($kv->group($group) as $key => $row) {
                $rows[] = array('group' => $group, 'key' => (string) $key, 'state' => $row['state'], 'value' => $row['value']);
            }
        }
        $orders = OrderStore::findMany(array_map(static fn (array $r): int => (int) $r['key'], $rows));
        foreach ($rows as $i => $row) {
            $value  = json_decode((string) $row['value'], true);
            $order  = $orders[(int) $row['key']] ?? null;
            $return = $order?->returnNumber((int) (is_array($value) ? ($value['n'] ?? 0) : 0));
            $rows[$i] += array('order' => $order, 'return' => $return !== null && $return->isOpen() === ($row['group'] === self::OPEN_GROUP) ? $return : null);
        }

        return $rows;
    }
}
