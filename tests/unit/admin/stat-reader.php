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
 * Reading a series: missing and null days, a provider that returns null or throws, one call for
 * both periods, the five-minute cache, the report totals and the plugin event.
 *
 * DB-free.  Usage:  php tests/unit/admin/stat-reader.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\admin\stats\event\StatSeriesCollecting;
use mindstellar\admin\stats\StatRange;
use mindstellar\admin\stats\StatReader;
use mindstellar\admin\stats\StatSeries;

$calls = [];
$make  = static function (string $id, callable $provider, string $unit = 'count', string $currency = '') use (&$calls): StatSeries {
    return new StatSeries($id, 'Series', static function (string $from, string $to) use ($id, $provider, &$calls): ?array {
        $calls[$id][] = [$from, $to];

        return $provider($from, $to);
    }, $unit, $currency);
};
$range = StatRange::last(7, '2026-12-22');

harness_section('missing, null and bad days');
$s = $make('t_days', static fn (): array => [
    '2026-12-16' => 4, '2026-12-17' => null, '2026-12-18' => '3', '2026-12-19' => -1, '2026-12-20' => 1.5,
    '2026-12-21' => 'x', '2026-12-30' => 99, '2025-01-01' => 5, '2026-12-09' => 2.0,
]);
$report = (new StatReader())->read($s, $range, false);
pin('a day left out is 0', 0, $report->days['2026-12-22']);
pin('a day set to null has no data', null, $report->days['2026-12-17']);
pin('a digit string counts', 3, $report->days['2026-12-18']);
pin('a negative, a fraction and text have no data', [null, null, null], [$report->days['2026-12-19'], $report->days['2026-12-20'], $report->days['2026-12-21']]);
pin('keys outside the range are ignored', ['2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19', '2026-12-20', '2026-12-21', '2026-12-22'], array_keys($report->days));
pin('the total adds the days that have data', 7, $report->total);
check('a null day makes the report incomplete', !$report->complete);
pin('no compare, no previous', null, $report->previous);

harness_section('no data for the range');
$none = (new StatReader())->read($make('t_null', static fn () => null), $range, false);
pin('null: every day has no data', [null], array_values(array_unique($none->days)));
pin('and there is no total', null, $none->total);
check('and it is not complete', !$none->complete);
$boom = (new StatReader())->read($make('t_throw', static function () { throw new RuntimeException('down'); }), $range, false);
pin('a throw: every day has no data', [null], array_values(array_unique($boom->days)));
pin('a whole range is 7 days', 7, count($boom->days));

harness_section('one call, two periods');
$calls = [];
$full  = $make('t_full', static fn (string $from, string $to): array => [$from => 1, $to => 2]);
$both  = (new StatReader())->read($full, $range, true);
pin('compare makes one provider call', 1, count($calls['t_full']));
pin('it covers both periods', ['2026-12-09', '2026-12-22'], $calls['t_full'][0]);
pin('the previous report holds the 7 days before', ['2026-12-09', '2026-12-15'], [$both->previous->from, $both->previous->to]);
pin('the numbers are split by period', [1, 2], [$both->previous->total, $both->total]);
check('both are complete', $both->complete && $both->previous->complete);

harness_section('the cache');
(new StatReader())->read($full, $range, true);
(new StatReader())->read($full, $range, true);
pin('a second read in the same request makes no call', 1, count($calls['t_full']));
$calls = [];
$flaky = $make('t_flaky', static fn () => null);
(new StatReader())->read($flaky, $range, false);
(new StatReader())->read($flaky, $range, false);
pin('a null answer is asked again', 2, count($calls['t_flaky']));
$calls = [];
$money = $make('t_full', static fn (): array => [], 'money', 'USD');
(new StatReader())->read($money, $range, true);
pin('another unit is another cache key', 1, count($calls['t_full']));

harness_section('formatting');
pin('a count has separators', '12,345', $report->format(12345));
pin('null is empty', '', $report->format(null));
$big = (new StatReader())->read($make('t_big', static fn (): array => ['2026-12-22' => 5_000_000_000_000], 'money', 'USD'), $range, false);
pin('a money total over 2^31 micros is exact', 5_000_000_000_000, $big->total);

harness_section('the plugin event');
$event = new StatSeriesCollecting();
$ok    = static fn (string $id, array $more = []): StatSeries => new StatSeries(...array_merge(['id' => $id, 'label' => 'Revenue', 'daily' => static fn () => []], $more));
$event->add($ok('stripe.revenue'));
$event->add($ok('stripe.revenue'));
$event->add($ok('orders'));
$event->add($ok('Bad.Id'));
$event->add($ok('stripe.cash', ['unit' => 'money']));
$event->add($ok('stripe.size', ['capability' => 'owner']));
$event->add($ok('stripe.mode', ['modes' => ['both']]));
pin('only the good, first series is kept', ['stripe.revenue'], array_map(static fn (StatSeries $x): string => $x->id, $event->series()));
pin('core ids, so single words, are core only', null, $ok('orders')->problem());
pin('the event listens on the old hook name', ['admin_stat_series'], StatSeriesCollecting::legacyNames());

exit(harness_result());
