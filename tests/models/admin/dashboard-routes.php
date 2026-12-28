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
 * The dashboard through the real controllers: the page draws the same markup and numbers as the fixed
 * dashboard did, and the two ajax routes save and draw only what the signed-in admin may see.
 *
 * Usage:  php tests/models/admin/dashboard-routes.php
 *         php tests/run-models.php dashboard-routes
 */

defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
// The status of an answer can only be set while nothing was printed.
ob_start();
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\admin\AdminNotices;
use mindstellar\admin\dashboard\DashboardLayout;
use mindstellar\admin\dashboard\DashboardWidget;
use mindstellar\admin\dashboard\event\DashboardWidgetsCollecting;
use mindstellar\admin\review\ReviewQueue;
use mindstellar\admin\stats\event\StatSeriesCollecting;
use mindstellar\admin\stats\StatSeries;
use mindstellar\migration\MigrationRunner;
use mindstellar\model\KeyValue;

$admin = api_admin_boot('osc_models_dashboard_routes');
scratchdb_pin_site_mode($admin, 'classifieds');
$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_currency($admin);
seed_country($admin);
foreach (['version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'language' => 'en_US', 'currency' => 'USD'] as $k => $v) {
    osc_set_preference($k, $v);
}
require_once __DIR__ . '/../../lib/admin-shell.php';
$boss  = api_admin_seed_admin($admin, 'boss');
$other = api_admin_seed_admin($admin, 'other');
$mod   = api_admin_seed_admin($admin, 'mod', true);
test_sign_in_admin($boss);
$ledger = MigrationRunner::forCore();
$ledger->ensureLedger();
$ledger->baseline();

$cars = seed_category($admin, 'Cars');
$sue  = seed_user($admin, 'sue', 'sue@example.test');
$ago  = static fn (int $days, string $time): string => (new DateTimeImmutable('today'))->modify('-' . $days . ' days')->format('Y-m-d') . ' ' . $time;
foreach ([$ago(0, '00:00:00'), $ago(3, '12:00:00'), $ago(3, '23:59:59'), $ago(10, '00:00:00'), $ago(11, '23:59:59'), $ago(13, '10:00:00')] as $i => $when) {
    $id = seed_item($admin, $cars, $sue, 'Listing ' . $i);
    $admin->query("UPDATE {$p}t_item SET dt_pub_date = '$when' WHERE pk_i_id = $id");
}
$admin->query("UPDATE {$p}t_user SET dt_reg_date = '" . $ago(4, '08:00:00') . "'");
seed_comment($admin, $id, ['b_active' => 0]);

$throw = false;
osc_add_hook('admin_dashboard_widgets', static function (DashboardWidgetsCollecting $event) use (&$throw): void {
    $event->add(new DashboardWidget('kit.secret', 'Secret', static function (): void {
        echo 'secret body';
    }));
    $event->add(new DashboardWidget('kit.items', 'Items', static function () use (&$throw): void {
        if ($throw) {
            throw new RuntimeException('kit broke at /srv/private');
        }
        echo "items body \xff";
    }, capability: 'moderator', page: 'items', async: true));
});
osc_add_hook('admin_stat_series', static function (StatSeriesCollecting $event): void {
    $event->add(new StatSeries('kit.revenue', 'Revenue', static fn (string $from, string $to): array => []));
});

/** The state a new request starts with. */
$fresh = static function (): void {
    scratchdb_forget_cache();
    foreach ([View::class, ReviewQueue::class, AdminNotices::class, Category::class, AdminToolbar::class] as $class) {
        test_instance($class, null);
    }
};
$page = static function (int $who, ?callable $before = null) use ($fresh): string {
    $fresh();
    test_sign_in_admin($who);
    if ($before !== null) {
        $before();
    }

    return test_admin_request(static fn () => (new CAdminMain())->doModel(), '', '')['html'];
};
/** One ajax request: its JSON with the HTTP status in `status`. */
$ajax = static function (int $who, string $action, array $post = [], array $query = [], ?string $method = null) use ($fresh): array {
    $fresh();
    test_sign_in_admin($who);
    $answer = test_admin_request(static fn () => (new CAdminAjax())->doModel(), 'ajax', $action, $post, $query, true, $method);

    return ['status' => $answer['status']] + (array) json_decode($answer['html'], true);
};
$save   = static fn (int $who, array $rows): array => $ajax($who, 'dashboard_save', ['layout' => json_encode($rows)]);
$chart  = static fn (int $who, array $choice): array => $ajax($who, 'dashboard_save', ['chart' => json_encode($choice)]);
$widget = static fn (int $who, string $id): array => $ajax($who, 'dashboard_widget', [], ['id' => $id]);
$row    = static fn (string $id, string $size = 'medium', bool $hidden = false): array => ['id' => $id, 'size' => $size, 'hidden' => $hidden];
$stored = static fn (int $who): ?string => (new KeyValue())->get(DashboardLayout::GROUP, (string) $who)['value'] ?? null;
$board  = static fn (): array => array_column(__get('dashboard')['widgets'], null, 'id');
$ids    = static fn (array $answer): array => array_column($answer['widgets'] ?? [], 'id');

harness_section('the page is the one from before');
// Free space changes when another program writes to the disk, so both pages show this size.
$GLOBALS['dashFreeDisk'] = '12.5 GB';
$old    = static fn (): string => squeeze(html_of(static fn () => require __DIR__ . '/../../lib/legacy-dashboard.php'));
/** The new page without the plugin's widgets and the script that loads them, with the fixed free space. */
$plain = static function (string $html): string {
    $html = (string) preg_replace('#<script src="[^"]*js/dashboard\.js[^"]*" defer></script>#', '', $html);

    return (string) preg_replace('#(' . __('Free disk space') . '(?:\s|<[^>]*>)*)[1-9][\d.,]* [KMGT]?B#', '${1}' . $GLOBALS['dashFreeDisk'], $html);
};
$kit = static function (string $html): string {
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
    $xpath = new DOMXPath($dom);
    foreach (iterator_to_array($xpath->query('//*[starts-with(@id, "dash-widget-kit-")]')) as $node) {
        $node->parentNode->removeChild($node);
    }

    return squeeze((string) $dom->saveHTML());
};
$html = $page($boss);
pin('classifieds, with a comment waiting', $kit($old()), $kit($plain($html)));
// The space is read before and after the page, until no other program changed it in between.
$free = static fn (): string => \mindstellar\utility\Formatting::bytes((int) disk_free_space(osc_uploads_path()));
$same = $html;
for ($try = 0; $try < 20; $try++) {
    $before = $free();
    $same   = $page($boss);
    if ($before === $free()) {
        break;
    }
}
check('System status shows the free disk space', (bool) preg_match('#' . __('Free disk space') . '(?:\s|<[^>]*>)*' . preg_quote($before, '#') . '\s*<#', $same), $before);
$html = $page($boss);
check('the comment tile is flagged', str_contains($html, 'dash-stat-flag'));
$was = static function (string $method): array {
    $days = [];
    for ($k = 10; $k >= 0; $k--) {
        $days[date('Y-m-d', strtotime("today -$k days"))] = 0;
    }
    foreach (Stats::getInstance()->$method(date('Y-m-d 00:00:00', strtotime('today -10 days')), 'day') as $r) {
        $days[$r['d_date']] = (int) $r['num'];
    }

    return $days;
};
pin('item_stats has the same days and numbers', $was('new_items_count'), __get('item_stats'));
pin('user_stats too', $was('new_users_count'), __get('user_stats'));
pin('...four listings in the 11 days', 4, array_sum(__get('item_stats')));
pin('the old variables are still there', [1, 6, 1, 0, null], [(int) __get('numUsers'), (int) __get('numItems'), __get('numPendingComments'), __get('numReportedItems'), __get('toShip') ?: null]);

osc_set_preference('site_mode', 'shop');
osc_reset_preferences();
$order = seed_order($sue, [], ['paid' => 'settle']);
$html  = $page($boss);
pin('a shop with an order to ship', $kit($old()), $kit($plain($html)));
check('...and To ship counts it', (__get('toShip')['count'] ?? 0) === 1 && str_contains($html, 'dash-to-ship'));
osc_set_preference('site_mode', 'classifieds');
osc_reset_preferences();

harness_section('requests that are refused');
pin('GET on save is 405', [405, 0], array_values(array_intersect_key($ajax($boss, 'dashboard_save', [], ['reset' => '1']), ['status' => 1, 'ok' => 1])));
pin('POST on the widget is 405', 405, $ajax($boss, 'dashboard_widget', ['id' => 'system'])['status']);
pin('nothing to save is 400', 400, $ajax($boss, 'dashboard_save', ['x' => '1'])['status']);
pin('two things at once is 400', 400, $ajax($boss, 'dashboard_save', ['reset' => '1', 'layout' => '[]'])['status']);
foreach (['broken' => '[{', 'an object' => '{"id":"system"}', 'too deep' => '[[[[1]]]]', 'a word' => '"x"'] as $what => $json) {
    pin("a layout that is $what is 400", 400, $ajax($boss, 'dashboard_save', ['layout' => $json])['status']);
}
pin('an array is not JSON', 400, $ajax($boss, 'dashboard_save', ['layout' => [['id' => 'system']]])['status']);
pin('nothing was saved', null, $stored($boss));

harness_section('save the layout');
$r = $save($boss, [$row('system', 'wide'), $row('kit.secret', 'small', true), $row('totals')]);
pin('the answer is the new list', [200, 1, ['attention', 'system', 'kit.secret', 'totals', 'activity', 'categories', 'kit.items']], [$r['status'], $r['ok'], $ids($r)]);
$page($boss);
pin('the next page has that order', $ids($r), array_keys($board()));
pin('a hidden widget is not drawn', ['later', '', true], [$board()['kit.secret']['state'], $board()['kit.secret']['html'], $board()['kit.secret']['hidden']]);
$first = $row('attention', 'wide');
$bad   = $save($boss, [$row('totals'), $row('attention', 'small', true), ['id' => 'system', 'size' => 'huge', 'hidden' => false], $row('no.such'), 5, $row('totals', 'small')]);
pin('attention stays first, wide and visible after a bad save', $first, $bad['widgets'][0]);
pin('...and unknown ids, sizes and repeats are dropped', ['attention', 'totals'], array_column(json_decode((string) $stored($boss), true)['layout'], 'id'));
(new KeyValue())->set(DashboardLayout::GROUP, (string) $boss, '{"layout":[{"id":"system","size":"small","hidden":false},{"id":"attention","size":"small","hidden":true}]}');
pin('a hand-made row cannot move it either', $first, $save($boss, [$row('system')])['widgets'][0]);
$page($boss);
pin('...nor on the page', ['attention', 'wide', false, true], [array_key_first($board()), $board()['attention']['size'], $board()['attention']['hidden'], $board()['attention']['pinned']]);
$mine = $stored($boss);
$r    = $ajax($other, 'dashboard_save', ['layout' => json_encode([$row('system')]), 'admin' => (string) $boss, 'id' => (string) $boss], ['admin' => (string) $boss, 'adminId' => (string) $boss]);
pin('another admin\'s id in the request changes nothing of theirs', [200, $mine], [$r['status'], $stored($boss)]);
check('...the sender\'s own row is written', $stored($other) !== null);

harness_section('the chart');
$r = $chart($boss, ['series' => 'users', 'range' => '30', 'compare' => false]);
check('the answer has the new activity body', $r['status'] === 200 && str_contains((string) $r['html'], 'placeholder-listing'));
$choice = static fn (int $who): array => json_decode((string) $stored($who), true)['chart'];
pin('the choice is saved', ['series' => 'users', 'range' => '30', 'from' => '', 'to' => '', 'compare' => false], $choice($boss));
$today  = date('Y-m-d');
$before = $stored($boss);
foreach ([
    'no start date'     => ['from', '', $today],
    'a day that is not' => ['from', '2026-02-30', $today],
    'an end in future'  => ['to', $today, date('Y-m-d', strtotime('tomorrow'))],
    'start after end'   => ['from', $today, date('Y-m-d', strtotime('yesterday'))],
    'a year 0000'       => ['from', '0000-01-01', '0000-01-02'],
    'over 366 days'     => ['from', date('Y-m-d', strtotime('today -366 days')), $today],
    'a list as a date'  => ['to', $today, ['x']],
] as $what => [$field, $from, $to]) {
    $r = $chart($boss, ['series' => 'users', 'range' => 'custom', 'from' => $from, 'to' => $to]);
    check("$what is 400 on $field with a message", $r['status'] === 400 && $r['ok'] === 0 && $r['field'] === $field && $r['error'] !== '', (string) json_encode($r));
}
pin('an unknown series is 400', [400, 'series'], [($r = $chart($boss, ['series' => 'no.such', 'range' => '7']))['status'], $r['field']]);
pin('nothing of those was saved', $before, $stored($boss));
$from = date('Y-m-d', strtotime('today -365 days'));
pin('366 days pass', [200, $from], [$chart($boss, ['series' => 'kit.revenue', 'range' => 'custom', 'from' => $from, 'to' => $today])['status'], $choice($boss)['from']]);
$kept = $choice($boss);
$r    = $ajax($boss, 'dashboard_save', ['reset' => '1']);
pin('reset gives the default order', ['attention', 'totals', 'activity', 'categories', 'system', 'kit.secret', 'kit.items'], $ids($r));
pin('...and keeps the chart choice', $kept, $choice($boss));

harness_section('one widget');
pin('an admin gets the body', [200, 1, 'kit.secret', 'secret body'], array_values($widget($boss, 'kit.secret')));
pin('a stray byte does not empty the answer', "items body \u{fffd}", $widget($boss, 'kit.items')['html'] ?? null);
foreach (['attention', 'totals', 'activity', 'categories', 'system'] as $id) {
    pin("$id is drawn", 200, $widget($boss, $id)['status']);
}
$throw = true;
$log   = ini_set('error_log', '/dev/null');
$r     = $widget($boss, 'kit.items');
ini_set('error_log', (string) $log);
$throw = false;
check('a failing widget is 500, without its message', $r['status'] === 500 && $r['ok'] === 0 && !str_contains((string) json_encode($r), 'srv'));

harness_section('moderators');
$gone = $widget($mod, 'no.such');
pin('a missing widget is 404', [404, 0], [$gone['status'], $gone['ok']]);
foreach (['kit.secret', 'system', 'to_ship'] as $id) {
    pin("$id looks just as missing", $gone, $widget($mod, $id));
}
pin('a widget for their page is drawn', 200, $widget($mod, 'kit.items')['status']);
$r = $save($mod, [$row('kit.secret'), $row('system'), $row('kit.items', 'small')]);
pin('posting admin widgets adds none', ['attention', 'kit.items', 'totals', 'activity', 'categories'], $ids($r));
$html = $page($mod);
pin('nor on the page', $ids($r), array_keys($board()));
check('no system facts, secret or users total in the page', !str_contains($html, 'dash-system-card') && !str_contains($html, 'secret') && !str_contains($html, 'page=users"'));
pin('an admins-only series is refused as an unknown one', $chart($mod, ['series' => 'no.such', 'range' => '7']), $chart($mod, ['series' => 'kit.revenue', 'range' => '7']));
pin('a series they may see is saved', 200, $chart($mod, ['series' => 'users', 'range' => '7'])['status']);

harness_section('access taken away later');
$less = static fn (array $pages): array => array_values(array_diff($pages, ['items', 'stats']));
osc_add_filter('moderator_access', $less);
$page($mod);
pin('the widgets are gone on the next load', ['attention', 'totals'], array_keys($board()));
pin('...and other themes get no chart numbers', [[], []], [__get('item_stats'), __get('user_stats')]);
pin('...and on the widget route', [$gone, $gone, $gone], [$widget($mod, 'kit.items'), $widget($mod, 'activity'), $widget($mod, 'categories')]);
$before = $stored($mod);
pin('the chart cannot be saved', [404, $before], [$chart($mod, ['series' => 'listings', 'range' => '7'])['status'], $stored($mod)]);
osc_remove_filter('moderator_access', $less);
$page($mod);
check('given back, the saved size is still there', ($board()['kit.items']['size'] ?? '') === 'small');

ob_end_flush();
exit(harness_result());
