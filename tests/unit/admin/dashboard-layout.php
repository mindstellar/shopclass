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
 * The saved dashboard layout and chart choice (on an in-memory key-value store), widget checks, and the
 * moderator access rule.
 *
 * Usage:  php tests/unit/admin/dashboard-layout.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/fake-key-value.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\admin\dashboard\DashboardLayout;
use mindstellar\admin\dashboard\DashboardWidget;
use mindstellar\admin\ModeratorAccess;
use mindstellar\model\KeyValue;

$avail = ['attention' => 'wide', 'totals' => 'wide', 'activity' => 'medium', 'categories' => 'medium', 'stripe.today' => 'small'];
$row   = static fn (string $id, string $size = 'medium', bool $hidden = false): array => ['id' => $id, 'size' => $size, 'hidden' => $hidden];
$ids   = static fn (array $rows): array => array_column($rows, 'id');
$put   = static function (int $admin, string $json): void {
    (new KeyValue())->set(DashboardLayout::GROUP, (string) $admin, $json);
};
$layout = static fn (): DashboardLayout => new DashboardLayout();

harness_section('default order');
pin('nothing saved gives the default order and sizes', [$row('attention', 'wide'), $row('totals', 'wide'), $row('activity'), $row('categories'), $row('stripe.today', 'small')], $layout()->arrange(1, $avail));

harness_section('attention is pinned');
$posted = [$row('categories', 'small', true), $row('attention', 'small', true), $row('totals')];
$out    = $layout()->save(1, $posted, $avail);
pin('a save puts attention first, wide and visible', $row('attention', 'wide'), $out[0]);
pin('the rest follow in the posted order, then new widgets', ['attention', 'categories', 'totals', 'activity', 'stripe.today'], $ids($out));
pin('the hidden flag and size of others are kept', $row('categories', 'small', true), $out[1]);
$put(2, json_encode(['layout' => [$row('totals'), $row('attention', 'small', true)]]));
pin('a hand-made row cannot move or hide attention', $row('attention', 'wide'), $layout()->arrange(2, $avail)[0]);
pin('and attention is listed once', 1, count(array_keys($ids($layout()->arrange(2, $avail)), 'attention', true)));

harness_section('widgets that come and go');
$put(3, json_encode(['layout' => [$row('stripe.today', 'wide', true), $row('totals', 'small')]]));
$without = ['attention' => 'wide', 'totals' => 'wide', 'activity' => 'medium'];
pin('a row for a missing plugin is skipped', ['attention', 'totals', 'activity'], $ids($layout()->arrange(3, $without)));
$layout()->save(3, [$row('activity', 'wide'), $row('totals')], $without);
pin('a save keeps that row, after the posted ones', ['attention', 'activity', 'totals', 'stripe.today'], $ids(json_decode(KeyValue::$rows[DashboardLayout::GROUP]['3']['value'], true)['layout']));
pin('with the plugin back, it returns with its size and visibility', $row('stripe.today', 'wide', true), $layout()->arrange(3, $avail)[3] ?? null);
$out = $layout()->arrange(3, $avail + ['new_one' => 'small']);
pin('a widget not in the row follows, visible, in its default size', $row('new_one', 'small'), end($out));

harness_section('bad rows');
$many = ['attention' => 'wide'];
for ($i = 0; $i < 130; $i++) {
    $many['w' . $i] = 'small';
}
$posted = [$row('totals'), $row('totals', 'small'), $row('nope'), $row('activity', 'huge'), 'junk', ['id' => 5], $row('Bad Id')];
foreach (array_keys($many) as $id) {
    $posted[] = $row($id);
}
$out = $layout()->save(4, $posted, $many + ['totals' => 'wide', 'activity' => 'medium']);
pin('a repeated, unknown, badly sized or malformed row is dropped', 1, count(array_keys($ids($out), 'totals', true)));
check('an unknown id is not kept', !in_array('nope', $ids(json_decode(KeyValue::$rows[DashboardLayout::GROUP]['4']['value'], true)['layout']), true));
pin('no more than 100 rows are saved', DashboardLayout::MAX_ROWS, count(json_decode(KeyValue::$rows[DashboardLayout::GROUP]['4']['value'], true)['layout']));
$put(5, json_encode(['layout' => array_map(static fn (int $i): array => $row('w' . $i), range(149, 0))]));
pin('a row read from storage is cut at 100: the rest follow in default order', array_merge(array_map(static fn (int $i): string => 'w' . $i, range(129, 50)), array_map(static fn (int $i): string => 'w' . $i, range(0, 49))), array_slice($ids($layout()->arrange(5, $many)), 1));
$put(6, '{broken');
pin('broken JSON reads as the default layout', ['attention', 'totals', 'activity', 'categories', 'stripe.today'], $ids($layout()->arrange(6, $avail)));
$put(7, json_encode(['layout' => 'x', 'chart' => 'y']));
pin('wrong types read as the default layout', ['attention', 'totals', 'activity', 'categories', 'stripe.today'], $ids($layout()->arrange(7, $avail)));

harness_section('reset and more than one admin');
$layout()->save(8, [$row('categories', 'small', true)], $avail);
$layout()->saveChart(8, DashboardLayout::checkChart(['series' => 'users', 'range' => '30', 'compare' => false])['chart']);
$layout()->reset(8);
pin('reset gives the default order', ['attention', 'totals', 'activity', 'categories', 'stripe.today'], $ids($layout()->arrange(8, $avail)));
pin('reset keeps the chart choice', ['series' => 'users', 'range' => '30', 'from' => '', 'to' => '', 'compare' => false], $layout()->chart(8));
$before = KeyValue::$rows[DashboardLayout::GROUP]['1']['value'];
$layout()->save(9, [$row('activity', 'small')], $avail);
pin('one admin saving leaves another admin alone', $before, KeyValue::$rows[DashboardLayout::GROUP]['1']['value']);
$layout()->forget(9);
check('forget removes that admin only', !isset(KeyValue::$rows[DashboardLayout::GROUP]['9']) && isset(KeyValue::$rows[DashboardLayout::GROUP]['1']));

harness_section('chart choice');
osc_set_preference('site_mode', 'classifieds');
pin('the default chart in classifieds', ['series' => 'listings', 'range' => '7', 'from' => '', 'to' => '', 'compare' => true], $layout()->chart(100));
osc_set_preference('site_mode', 'shop');
pin('the default chart in a shop', 'sales', $layout()->chart(101)['series']);
osc_set_preference('site_mode', 'classifieds');
$ok = DashboardLayout::checkChart(['series' => 'stripe.revenue', 'range' => 'custom', 'from' => '2026-02-01', 'to' => '2026-03-01', 'compare' => 1]);
pin('a custom range passes', ['series' => 'stripe.revenue', 'range' => 'custom', 'from' => '2026-02-01', 'to' => '2026-03-01', 'compare' => true], $ok['chart']);
pin('a number range passes and drops the dates', ['7', '', ''], array_values(array_intersect_key(DashboardLayout::checkChart(['series' => 'users', 'range' => 7, 'from' => 'x'])['chart'], ['range' => 1, 'from' => 1, 'to' => 1])));
foreach ([
    'a date that is not real' => [['series' => 'users', 'range' => 'custom', 'from' => '2026-02-30', 'to' => '2026-03-01'], 'from'],
    'a missing end date' => [['series' => 'users', 'range' => 'custom', 'from' => '2026-02-01'], 'to'],
    'an end before the start' => [['series' => 'users', 'range' => 'custom', 'from' => '2026-03-02', 'to' => '2026-03-01'], 'from'],
    'an unknown range' => [['series' => 'users', 'range' => '14'], 'range'],
    'a bad series id' => [['series' => 'a b', 'range' => '7'], 'series'],
    'a text compare flag' => [['series' => 'users', 'range' => '7', 'compare' => 'yes'], 'compare'],
] as $label => [$in, $field]) {
    $r = DashboardLayout::checkChart($in);
    pin($label . ' is refused on ' . $field, [null, $field], [$r['chart'], $r['field']]);
}
$before = KeyValue::$rows[DashboardLayout::GROUP]['8']['value'];
DashboardLayout::checkChart(['series' => 'users', 'range' => '14']);
pin('a refused choice saves nothing', $before, KeyValue::$rows[DashboardLayout::GROUP]['8']['value']);
$put(10, json_encode(['chart' => ['series' => 'users', 'range' => '14']]));
pin('a broken saved chart reads as the default', '7', $layout()->chart(10)['range']);

harness_section('widget checks');
$w = static fn (array $over = []): DashboardWidget => new DashboardWidget(...($over + ['id' => 'stripe.today', 'title' => 'T', 'render' => static function (): void {
}]));
pin('a good plugin widget', null, $w()->pluginProblem());
foreach (['totals' => 'a core id', 'stripe' => 'no dot', 'Stripe.today' => 'capitals', str_repeat('a', 70) . '.b' => 'too long'] as $id => $why) {
    check($why . ' is refused', $w(['id' => (string) $id])->pluginProblem() !== null);
}
check('an unknown size is refused', $w(['size' => 'huge'])->pluginProblem() !== null);
check('an unknown capability is refused', $w(['capability' => 'owner'])->pluginProblem() !== null);
check('a sign that is not a bi- class is refused', $w(['sign' => 'fa-home'])->pluginProblem() !== null);
pin('core ids pass the shape check', null, $w(['id' => 'totals'])->shapeProblem());

harness_section('access rule');
pin('an administrator may use anything', [true, true], [ModeratorAccess::may('administrator', 'billing', false), ModeratorAccess::may('moderator', 'billing', false)]);
pin('a moderator may not use an administrator thing', false, ModeratorAccess::may('administrator', '', true));
pin('a moderator thing with no page is open', true, ModeratorAccess::may('moderator', '', true));
pin('a moderator thing on an open page', [true, false], [ModeratorAccess::may('moderator', 'stats', true), ModeratorAccess::may('moderator', 'billing', true)]);
$open = static fn (array $pages): array => array_merge($pages, ['billing']);
osc_add_filter('moderator_access', $open);
pin('the moderator_access filter opens a page', true, ModeratorAccess::may('moderator', 'billing', true));
osc_remove_filter('moderator_access', $open);
$drop = static fn (array $pages): array => array_values(array_diff($pages, ['stats']));
osc_add_filter('moderator_access', $drop);
pin('and closes one', false, ModeratorAccess::may('moderator', 'stats', true));
osc_remove_filter('moderator_access', $drop);

exit(harness_result());
