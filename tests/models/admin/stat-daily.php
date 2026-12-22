<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * New listings and users per day against seeded rows: the first and last second of a day, the
 * day before and after, days with none, a failed query, and a series that reads them.
 *
 * Usage:  php tests/models/admin/stat-daily.php       (standalone, own scratch database)
 *         php tests/run-models.php stat-daily   (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';

use mindstellar\admin\stats\StatRange;
use mindstellar\admin\stats\StatReader;
use mindstellar\admin\stats\StatSeries;
use mindstellar\admin\StatsQuery;
use mindstellar\currency\Money;

$admin = scratchdb_session('osc_models_stat_daily');
$p     = DB_TABLE_PREFIX;
$en    = seed_locale($admin);
$cat   = seed_category($admin, 'Cars', null, $en);
$sue   = seed_user($admin, 'sue', 'sue@example.test');

$listing = static function (string $at) use ($admin, $cat, $sue, $p): void {
    $id = seed_item($admin, $cat, $sue, 'A car', 10);
    $admin->query("UPDATE {$p}t_item SET dt_pub_date = '$at' WHERE pk_i_id = $id");
};
$user = static function (string $at) use ($admin, $p): void {
    static $n = 0;
    $id = seed_user($admin, 'u' . ++$n, 'u' . $n . '@example.test');
    $admin->query("UPDATE {$p}t_user SET dt_reg_date = '$at' WHERE pk_i_id = $id");
};
$admin->query("UPDATE {$p}t_item SET dt_pub_date = '2019-01-01 00:00:00'");
$admin->query("UPDATE {$p}t_user SET dt_reg_date = '2019-01-01 00:00:00'");

foreach (['2020-03-09 23:59:59', '2020-03-10 00:00:00', '2020-03-10 00:00:00', '2020-03-10 23:59:59', '2020-03-11 00:00:00', '2020-03-13 12:00:00'] as $at) {
    $listing($at);
    $user($at);
}

harness_section('rows land on the right day');
$q = new StatsQuery();
pin('listings: the first and last second belong to their own day', ['2020-03-10' => 3, '2020-03-11' => 1], $q->perDay('listings', '2020-03-10', '2020-03-11'));
pin('users: the same', ['2020-03-10' => 3, '2020-03-11' => 1], $q->perDay('users', '2020-03-10', '2020-03-11'));
pin('the day before the range is left out', ['2020-03-09' => 1, '2020-03-10' => 3, '2020-03-11' => 1, '2020-03-13' => 1], $q->perDay('listings', '2020-03-09', '2020-03-13'));
pin('one day alone', ['2020-03-09' => 1], $q->perDay('listings', '2020-03-09', '2020-03-09'));
pin('days with none are left out', [], $q->perDay('listings', '2020-03-12', '2020-03-12'));
pin('the types are whole numbers', true, array_reduce($q->perDay('users', '2020-03-09', '2020-03-13'), static fn ($ok, $n) => $ok && is_int($n), true));

harness_section('refused and failed');
pin('an unknown name is refused', null, $q->perDay('orders', '2020-03-10', '2020-03-11'));
pin('a bad date is refused', null, $q->perDay('listings', '2020-03-10; DROP', '2020-03-11'));
pin('an end before the start is refused', null, $q->perDay('listings', '2020-03-11', '2020-03-10'));
$admin->query("RENAME TABLE {$p}t_user TO {$p}t_user_away");
$failed = null;
try {
    $q->perDay('users', '2020-03-10', '2020-03-11');
} catch (\mindstellar\database\DbException $e) {
    $failed = $e;
}
$admin->query("RENAME TABLE {$p}t_user_away TO {$p}t_user");
check('a failed query throws, not an empty list', $failed !== null);

harness_section('as a series');
$series = new StatSeries('listings', 'New listings', static fn (string $from, string $to): ?array => $q->perDay('listings', $from, $to));
$report = (new StatReader())->read($series, StatRange::custom('2020-03-10', '2020-03-14', '2020-03-14'), true);
pin('the report days', ['2020-03-10' => 3, '2020-03-11' => 1, '2020-03-12' => 0, '2020-03-13' => 1, '2020-03-14' => 0], $report->days);
pin('the total and the period before', [5, 1], [$report->total, $report->previous->total]);
check('both are complete', $report->complete && $report->previous->complete);

harness_section('money text');
$money = new \mindstellar\admin\stats\StatReport('2020-03-10', '2020-03-10', ['2020-03-10' => 12_500_000], 'money', 'USD');
pin('money is formatted in the currency', Money::format(12_500_000, 'USD'), $money->format($money->total));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
