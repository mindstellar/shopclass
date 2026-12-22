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
 * The series a site offers by mode and viewer, the fallback for a saved series that is gone, and the
 * range a saved choice gives.
 *
 * Usage:  php tests/unit/admin/stat-catalogue.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\admin\stats\StatCatalogue;

$ids  = static fn (array $series): array => array_keys($series);
$mode = static function (string $mode): void {
    osc_set_preference('site_mode', $mode);
    osc_set_preference('billing_enabled', '1', 'billing');
};
$choice = static fn (string $series, string $range = '7', string $from = '', string $to = ''): array => [
    'series' => $series, 'range' => $range, 'from' => $from, 'to' => $to, 'compare' => true,
];

harness_section('classifieds');
$mode('classifieds');
$cat = new StatCatalogue();
pin('orders and sales are not offered', ['listings', 'users'], $ids($cat->all()));
pin('a moderator may see the two that need the stats page', ['listings', 'users'], $ids($cat->allowed(true)));
pin('listing series is a count', ['count', 'moderator', 'stats'], [$cat->all()['listings']->unit, $cat->all()['listings']->capability, $cat->all()['listings']->page]);
pin('a series that is not there is not found', null, $cat->find('sales', false));

harness_section('shop');
$mode('shop');
$cat = new StatCatalogue();
pin('orders and sales are offered', ['listings', 'users', 'orders', 'sales'], $ids($cat->all()));
pin('sales is money in the shop currency', ['money', osc_billing_currency()], [$cat->all()['sales']->unit, $cat->all()['sales']->currency]);
pin('orders is a count', 'count', $cat->all()['orders']->unit);
pin('a moderator cannot see orders and sales, as billing is not their page', ['listings', 'users'], $ids($cat->allowed(true)));
pin('a full admin sees all four', ['listings', 'users', 'orders', 'sales'], $ids($cat->allowed(false)));
pin('a full admin finds sales', 'sales', $cat->find('sales', false)?->id);
pin('a moderator does not find it', null, $cat->find('sales', true));

harness_section('the saved choice');
pin('a saved series that is allowed stays', 'orders', $cat->resolve($choice('orders'), false)['series']);
pin('a saved series that is gone gives the first allowed one', 'listings', $cat->resolve($choice('gone.series'), false)['series']);
pin('a saved series the viewer may not see gives the first allowed one', 'listings', $cat->resolve($choice('sales'), true)['series']);
pin('the other fields are kept', ['30', true], [$cat->resolve($choice('listings', '30'), false)['range'], $cat->resolve($choice('listings', '30'), false)['compare']]);

harness_section('the range');
$r = $cat->range($choice('listings', '30'));
pin('30 days is 30 days ending today', [30, date('Y-m-d')], [$r->count(), $r->to]);
$r = $cat->range($choice('listings', 'custom', '2026-01-01', '2026-01-10'));
pin('a custom range is kept', ['2026-01-01', '2026-01-10'], [$r->from, $r->to]);
$r = $cat->range($choice('listings', 'custom', '2026-01-10', '2026-01-01'));
pin('a broken custom range gives 7 days', 7, $r->count());
$r = $cat->range($choice('listings', 'custom', date('Y-m-d', strtotime('+3 days')), date('Y-m-d', strtotime('+4 days'))));
pin('a custom range in the future gives 7 days', 7, $r->count());
pin('an odd range gives 7 days', 7, $cat->range($choice('listings', '12'))->count());

exit(harness_result());
