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
 * Plugin series on `admin_stat_series`: an old-style callback and a typed listener both add one,
 * bad ones are left out, access and mode apply to them, and a series can be read through the catalogue.
 *
 * Usage:  php tests/unit/admin/stat-hooks.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\admin\stats\event\StatSeriesCollecting;
use mindstellar\admin\stats\StatCatalogue;
use mindstellar\admin\stats\StatSeries;
use mindstellar\boot\CoreServices;

osc_set_preference('site_mode', 'classifieds');
$make = static fn (string $id, array $more = []): StatSeries => new StatSeries(...array_merge([
    'id' => $id, 'label' => 'S ' . $id, 'daily' => static fn (string $from, string $to): array => [$to => 5],
], $more));

CoreServices::dispatcher()->listen(StatSeriesCollecting::class, static function (StatSeriesCollecting $e) use ($make): void {
    $e->add($make('stripe.revenue', ['unit' => 'money', 'currency' => 'USD']));
    $e->add($make('stripe.revenue'));
    $e->add($make('orders'));
    $e->add($make('shop.only', ['modes' => ['shop']]));
    $e->add($make('mod.series', ['capability' => 'moderator']));
});
osc_add_hook('admin_stat_series', static function (StatSeriesCollecting $e) use ($make): void {
    $e->add($make('old.style'));
});

harness_section('plugin series');
$cat = new StatCatalogue();
$all = array_keys($cat->all());
check('the typed listener and the old hook both add a series', in_array('stripe.revenue', $all, true) && in_array('old.style', $all, true));
pin('a repeated id and a core id are left out, a shop-only series is not offered in classifieds', ['listings', 'users', 'stripe.revenue', 'mod.series', 'old.style'], $all);
pin('the first one with an id wins', 'money', $cat->all()['stripe.revenue']->unit);
pin('a moderator sees only the series that ask for moderators', ['listings', 'users', 'mod.series'], array_keys($cat->allowed(true)));
pin('a full admin sees them all', $all, array_keys($cat->allowed(false)));

harness_section('reading');
$choice = ['series' => 'old.style', 'range' => '7', 'from' => '', 'to' => '', 'compare' => true];
$report = $cat->report($cat->find('old.style', false), $choice);
pin('the report has the plugin numbers', [5, 0], [$report->total, $report->previous->total]);
pin('and 7 days', 7, count($report->days));
$gone = $cat->resolve(array_merge($choice, ['series' => 'stripe.nope']), true);
pin('a saved plugin series that is gone falls back for a moderator', 'listings', $gone['series']);

harness_section('a failing plugin');
osc_add_hook('admin_stat_series', static function (): void {
    throw new RuntimeException('plugin broke');
});
osc_add_hook('admin_stat_series', static function (StatSeriesCollecting $e) use ($make): void {
    $e->add($make('after.throw'));
});
$again = array_keys((new StatCatalogue())->all());
check('the others still show', in_array('stripe.revenue', $again, true) && in_array('old.style', $again, true));
check('and one added after the throwing callback', in_array('after.throw', $again, true));

exit(harness_result());
