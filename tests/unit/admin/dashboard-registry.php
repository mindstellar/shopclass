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
 * The dashboard registry: plugin widgets from the old hook and the typed event, widgets that are
 * left out, widgets that fail, hidden and async widgets not running on page load, and who sees what.
 * Core widgets draw a theme part, here from a throwaway admin theme.
 *
 * Usage:  php tests/unit/admin/dashboard-registry.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/fake-key-value.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/temp-dir.php';

use mindstellar\admin\dashboard\Dashboard;
use mindstellar\admin\dashboard\DashboardLayout;
use mindstellar\admin\dashboard\DashboardWidget;
use mindstellar\admin\dashboard\event\DashboardWidgetsCollecting;
use mindstellar\boot\CoreServices;

$theme = 'zz-dash-registry-' . substr(md5((string) getmypid()), 0, 8);
$real  = realpath(osc_admin_base_path() . 'themes') . '/';
register_shutdown_function(static function () use ($real, $theme): void {
    test_remove_dir($real . $theme);
});
mkdir($real . $theme . '/dashboard', 0777, true);
foreach (['attention', 'totals', 'to-ship', 'activity', 'categories', 'system'] as $part) {
    file_put_contents($real . $theme . '/dashboard/' . $part . '.php', '<?php echo "' . $part . ':" . $widget["id"] . ":" . $widget["size"] . ":" . $widget["title"];');
}
osc_set_preference('admin_theme', $theme);
AdminThemes::getInstance()->setCurrentTheme($theme);

$ran      = [];
$register = static function (DashboardWidget ...$widgets): void {
    CoreServices::dispatcher()->listen(DashboardWidgetsCollecting::class, static function (DashboardWidgetsCollecting $e) use ($widgets): void {
        foreach ($widgets as $w) {
            $e->add($w);
        }
    });
};
$plugin = static function (string $id, array $more = []) use (&$ran): DashboardWidget {
    return new DashboardWidget(...array_merge([
        'id'     => $id,
        'title'  => 'T ' . $id,
        'render' => static function () use ($id, &$ran): void {
            $ran[] = $id;
            echo 'body of ' . $id;
        },
    ], $more));
};
$byId = static fn (array $board): array => array_column($board['widgets'], null, 'id');
$ids  = static fn (array $board): array => array_column($board['widgets'], 'id');

harness_section('a typed listener and an old-style callback');
$register($plugin('stripe.today'));
osc_add_hook('admin_dashboard_widgets', static function (DashboardWidgetsCollecting $e) use ($plugin): void {
    $e->add($plugin('shipper.queue', ['size' => 'small']));
});
$board = (new Dashboard())->board(1, false);
$w     = $byId($board);
check('the typed listener added its widget', isset($w['stripe.today']));
check('the old hook added its widget', isset($w['shipper.queue']));
pin('a plugin widget comes after the core ones', ['stripe.today', 'shipper.queue'], array_slice($ids($board), -2));
pin('a plugin widget is drawn by its callback', ['ready', 'body of stripe.today'], [$w['stripe.today']['state'], $w['stripe.today']['html']]);
pin('the theme gets the title as plain text', 'T stripe.today', $w['stripe.today']['title']);
pin('the board has the sizes and urls', ['small', 'medium', 'wide'], $board['sizes']);
check('the urls point at the two routes', str_contains($board['save_url'], 'action=dashboard_save') && str_ends_with($board['widget_url'], 'action=dashboard_widget'));

harness_section('widgets that are left out');
$register(
    $plugin('Bad Id'),
    $plugin('stripe.today'),
    $plugin('system'),
    $plugin('attention'),
    $plugin('x.size', ['size' => 'huge']),
    $plugin('x.cap', ['capability' => 'owner']),
    $plugin('x.sign', ['sign' => 'fa-star']),
    $plugin('x.title', ['title' => '  '])
);
$list = $ids((new Dashboard())->board(1, false));
pin('a bad id, a repeated id, a core id, a bad size, capability or sign are left out', 1, count(array_keys($list, 'stripe.today', true)));
foreach (['Bad Id', 'x.size', 'x.cap', 'x.sign', 'x.title'] as $bad) {
    check('"' . $bad . '" is not listed', !in_array($bad, $list, true));
}
pin('core ids are not taken over', 1, count(array_keys($list, 'system', true)));
$sys = $byId((new Dashboard())->board(1, false))['system'];
pin('system is still core\'s', 'system:system:small:System status', $sys['html']);

harness_section('a callback that throws');
osc_add_hook('admin_dashboard_widgets', static function (): void {
    throw new RuntimeException('old plugin broke');
});
$register($plugin('after.throw'));
check('a widget added after a throwing callback still shows', in_array('after.throw', $ids((new Dashboard())->board(1, false)), true));

harness_section('a failing widget');
$register($plugin('boom.one', ['render' => static function (): void {
    ob_start();
    echo 'half';
    throw new RuntimeException('boom');
}]));
$level = ob_get_level();
$board = (new Dashboard())->board(1, false);
$w     = $byId($board);
pin('the failing widget gives the error state and no markup', ['error', ''], [$w['boom.one']['state'], $w['boom.one']['html']]);
pin('the buffers it opened are closed', $level, ob_get_level());
pin('the other widgets are drawn', ['ready', 'ready'], [$w['stripe.today']['state'], $w['system']['state']]);
$threw = false;
try {
    (new Dashboard())->render('boom.one', 1, false);
} catch (RuntimeException) {
    $threw = true;
}
check('render() lets a failure through, with the buffers closed', $threw && ob_get_level() === $level);

harness_section('hidden and async widgets');
$ran = [];
$register($plugin('lazy.one', ['async' => true]));
(new DashboardLayout())->save(1, [['id' => 'stripe.today', 'size' => 'medium', 'hidden' => true]], (new Dashboard())->available(1, false));
$board = (new Dashboard())->board(1, false);
$w     = $byId($board);
pin('a hidden and an async widget are later, with no markup', [['later', ''], ['later', '']], [[$w['stripe.today']['state'], $w['stripe.today']['html']], [$w['lazy.one']['state'], $w['lazy.one']['html']]]);
check('their callbacks did not run', !in_array('stripe.today', $ran, true) && !in_array('lazy.one', $ran, true));
pin('the widget route body runs the callback, hidden or not', 'body of stripe.today', (new Dashboard())->render('stripe.today', 1, false));
pin('and async too', 'body of lazy.one', (new Dashboard())->render('lazy.one', 1, false));
pin('the saved size reaches a core part', 'system:system:small:System status', (new Dashboard())->render('system', 1, false));
(new DashboardLayout())->save(1, [['id' => 'system', 'size' => 'wide', 'hidden' => false]], (new Dashboard())->available(1, false));
pin('a saved size is passed to a core part', 'system:system:wide:System status', $byId((new Dashboard())->board(1, false))['system']['html']);

harness_section('who sees what');
$register($plugin('mod.ok', ['capability' => 'moderator']));
$mod = $ids((new Dashboard())->board(2, true));
check('a moderator gets no plugin widget by default', !in_array('stripe.today', $mod, true) && !in_array('lazy.one', $mod, true));
check('a moderator gets a plugin widget that asks for moderators', in_array('mod.ok', $mod, true));
check('a moderator has no system and no to_ship', !in_array('system', $mod, true) && !in_array('to_ship', $mod, true));
check('a moderator has attention first', ($mod[0] ?? '') === 'attention');
pin('a moderator cannot render an admin widget; it looks missing', null, (new Dashboard())->render('stripe.today', 2, true));
pin('and cannot render system', null, (new Dashboard())->render('system', 2, true));
pin('an unknown id looks the same', null, (new Dashboard())->render('no.such', 2, true));
$admin = $ids((new Dashboard())->board(1, false));
check('a full admin has attention, system and the plugin ones', in_array('attention', $admin, true) && in_array('system', $admin, true) && in_array('stripe.today', $admin, true));
check('a full admin has no to_ship in classifieds', osc_is_shop_mode() || !in_array('to_ship', $admin, true));

exit(harness_result());
