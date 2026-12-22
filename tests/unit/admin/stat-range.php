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
 * The days a dashboard series covers: the last 7, 30 or 90 days, a custom range with its limits,
 * and the range just before, over a clock change too.
 *
 * DB-free.  Usage:  php tests/unit/admin/stat-range.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\admin\stats\StatRange;

$bad = static function (callable $f): bool {
    try {
        $f();
    } catch (InvalidArgumentException) {
        return true;
    }

    return false;
};

harness_section('the last days');
$r = StatRange::last(7, '2026-12-22');
pin('7 days end today and include it', ['2026-12-16', '2026-12-22', 7], [$r->from, $r->to, count($r->days())]);
$p = $r->previous();
pin('the 7 days before do not overlap', ['2026-12-09', '2026-12-15', 7], [$p->from, $p->to, $p->count()]);
pin('no date is in both', [], array_values(array_intersect($r->days(), $p->days())));
pin('30 and 90 days', [30, 90], [StatRange::last(30)->count(), StatRange::last(90)->count()]);
check('another length is refused', $bad(static fn () => StatRange::last(8)));
pin('the days run oldest first', '2026-12-16', $r->days()[0]);

harness_section('a clock change');
foreach (['Europe/London' => ['2026-03-25', '2026-04-02'], 'America/New_York' => ['2026-10-30', '2026-11-04'], 'Australia/Lord_Howe' => ['2026-04-01', '2026-04-08']] as $zone => [$from, $to]) {
    date_default_timezone_set($zone);
    $c    = StatRange::custom($from, $to, '2026-12-22');
    $days = $c->days();
    pin($zone . ': every date once', count(array_unique($days)), count($days));
    pin($zone . ': the count is the calendar distance', (int) ((strtotime($to . ' UTC') - strtotime($from . ' UTC')) / 86400) + 1, count($days));
    $prev = $c->previous();
    pin($zone . ': the range before ends the day before', gmdate('Y-m-d', strtotime($from . ' UTC -1 day')), $prev->to);
    pin($zone . ': and has as many days', count($days), $prev->count());
}
date_default_timezone_set('UTC');

harness_section('a custom range');
$c = StatRange::custom('2026-01-01', '2026-01-01', '2026-12-22');
pin('one day is allowed', 1, $c->count());
$c = StatRange::custom('2025-12-22', '2026-12-22', '2026-12-22');
pin('366 days pass', 366, $c->count());
check('367 days fail', $bad(static fn () => StatRange::custom('2025-12-21', '2026-12-22', '2026-12-22')));
pin('and name the from field', 'from', StatRange::problem('2025-12-21', '2026-12-22', '2026-12-22')['field']);
check('a future end fails', $bad(static fn () => StatRange::custom('2026-12-20', '2026-12-23', '2026-12-22')));
pin('and names the to field', 'to', StatRange::problem('2026-12-20', '2026-12-23', '2026-12-22')['field']);
check('from after to fails', $bad(static fn () => StatRange::custom('2026-12-20', '2026-12-19', '2026-12-22')));
pin('today is allowed as the end', null, StatRange::problem('2026-12-22', '2026-12-22', '2026-12-22'));
foreach (['2026-02-30', '2026-2-3', 'tomorrow', '', '2026-13-01', '2026-12-22 10:00'] as $text) {
    pin('"' . $text . '" is not a date', 'from', StatRange::problem($text, '2026-12-22', '2026-12-22')['field'] ?? null);
}
pin('a bad end date names to', 'to', StatRange::problem('2026-12-01', '2026-02-30', '2026-12-22')['field']);
pin('a year before 1970 is refused, with compare it would not parse', 'from', StatRange::problem('0000-01-01', '0000-01-02', '2026-12-22')['field']);
pin('1970 is the first allowed year', null, StatRange::problem('1970-01-01', '1970-01-02', '2026-12-22'));
pin('a leap day is real', 2, StatRange::custom('2028-02-28', '2028-02-29', '2028-03-01')->count());

exit(harness_result());
