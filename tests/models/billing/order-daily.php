<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Orders and sales per day: which orders count, on which day, in which currency, and when the
 * cached answer is dropped.
 *
 * Usage:  php tests/models/billing/order-daily.php   (standalone, own scratch database)
 *         php tests/run-models.php order-daily       (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\billing\Order;
use mindstellar\billing\OrderQuery;
use mindstellar\billing\OrderStore;

$admin = scratchdb_session('osc_models_order_daily');
$p     = DB_TABLE_PREFIX;
$order = static fn (string $status, string $date, int $amount, string $currency = 'USD', int $credits = 0): int => seed_exec(
    $admin,
    "INSERT INTO {$p}t_billing_order (fk_i_user_id, s_gateway, i_amount, s_currency, i_credits, s_status, dt_date) VALUES (1, 'test', ?, ?, ?, ?, ?)",
    'isiss',
    [$amount, $currency, $credits, $status, $date]
);
$read = static function (string $from, string $to, string $currency = 'USD'): ?array {
    scratchdb_forget_cache();

    return OrderQuery::read($from, $to, $currency);
};

harness_section('which orders count');
foreach (Order::STATUSES as $i => $status) {
    $order($status, '2026-03-0' . ($i + 1) . ' 12:00:00', 1000000);
}
$one = ['orders' => 1, 'sales' => 1000000];
pin(
    'paid, processing, shipped and delivered; not pending, failed, refunded or cancelled',
    ['2026-03-02' => $one, '2026-03-03' => $one, '2026-03-07' => $one, '2026-03-08' => $one],
    $read('2026-03-01', '2026-03-31')
);
$order(Order::STATUS_PAID, '2026-04-01 12:00:00', 5000000, 'USD', 10);
pin('an order for credits is not a goods order', [], $read('2026-04-01', '2026-04-01'));

harness_section('the money');
$order(Order::STATUS_PAID, '2026-05-01 10:00:00', 3000000000);
$order(Order::STATUS_PAID, '2026-05-01 11:00:00', 9007199254740993);
$order(Order::STATUS_PAID, '2026-05-01 12:00:00', 7000000, 'EUR');
$order(Order::STATUS_PAID, '2026-05-02 12:00:00', 4000000, 'EUR');
pin(
    'large amounts add up to the micro, and another currency is an order without sales',
    ['2026-05-01' => ['orders' => 3, 'sales' => 9007202254740993], '2026-05-02' => ['orders' => 1, 'sales' => 0]],
    $read('2026-05-01', '2026-05-02')
);
pin(
    'the same days in the other currency',
    ['2026-05-01' => ['orders' => 3, 'sales' => 7000000], '2026-05-02' => ['orders' => 1, 'sales' => 4000000]],
    $read('2026-05-01', '2026-05-02', 'EUR')
);

harness_section('the edges of a day');
foreach (['2026-06-09 23:59:59', '2026-06-10 00:00:00', '2026-06-11 23:59:59', '2026-06-12 00:00:00'] as $date) {
    $order(Order::STATUS_PAID, $date, 1000000);
}
pin('the first and last second are in, the ones next to them out', ['2026-06-10' => $one, '2026-06-11' => $one], $read('2026-06-10', '2026-06-11'));

harness_section('the cached answer');
$today = date('Y-m-d');
$sale  = OrderStore::create(1, 'test', 2000000, 'USD', 0);
$now   = static fn (): ?array => OrderQuery::read($today, $today, 'USD');
scratchdb_forget_cache();
$answers = [];
pin('two series over one range send one query', 1, harness_query_count(static function () use ($now, &$answers): void {
    $answers = [$now(), $now()];
}));
pin('a pending order is not counted, on either read', [[], []], $answers);
$euros = null;
pin('another currency is asked for on its own', 1, harness_query_count(static function () use ($today, &$euros): void {
    $euros = OrderQuery::read($today, $today, 'EUR');
}));
check('paying the order goes through', OrderStore::settle($sale->getId(), Order::STATUS_PAID));
pin('settling it changes the next read', [$today => ['orders' => 1, 'sales' => 2000000]], $now());
check('the refund goes through', OrderStore::refund($sale->getId()));
pin('a full refund takes it out again', [], $now());

harness_section('a failed query');
scratchdb_forget_cache();
$log = ini_set('error_log', '/dev/null');
$admin->query("RENAME TABLE {$p}t_billing_order TO {$p}t_billing_order_away");
try {
    pin('is null, not an empty range', null, $now());
} finally {
    $admin->query("RENAME TABLE {$p}t_billing_order_away TO {$p}t_billing_order");
    ini_set('error_log', (string) $log);
}
pin('and is asked again', [], $now());

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
