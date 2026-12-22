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
 * Modern's dashboard built from a widget board draws the same markup as the old fixed-variable
 * dashboard for a full admin; plugin widgets follow in the grid, and later and failed widgets
 * get their placeholders.
 *
 * Usage: php tests/unit/admin/dashboard-modern.php
 */

declare(strict_types=1);

use mindstellar\admin\AdminNotice;
use mindstellar\admin\AdminNoticeView;
use mindstellar\billing\Order;

error_reporting(E_ALL & ~E_DEPRECATED);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/admin-shell.php';
require_once ABS_PATH . 'oc-includes/classes/admin/ui/Field.php';
require_once ABS_PATH . 'oc-admin/themes/modern/parts/ui.php';

test_sign_in_admin(1);

// The currency table is read through this cache, so the test needs no database.
\mindstellar\cache\CacheGroup::remember('currency', 'all', static fn (): array => array(
    'USD' => array('pk_c_code' => 'USD', 's_name' => 'US Dollar', 's_description' => '$', 'i_decimals' => '2', 'b_enabled' => '1'),
));

$modern = ABS_PATH . 'oc-admin/themes/modern/';

/** A core part's markup, as core would put it in a widget's `html`. */
function dash_part(string $file, array $widget): string
{
    return html_of(static function () use ($file, $widget) {
        require ABS_PATH . 'oc-admin/themes/modern/dashboard/' . $file . '.php';
    });
}

function dash_widget(string $id, string $title, string $part, array $data, array $over = array()): array
{
    $w = array('id' => $id, 'title' => $title, 'sign' => 'bi-grid', 'size' => 'medium', 'hidden' => false, 'pinned' => false, 'state' => 'ready', 'data' => $data);

    return $over + array('html' => $part === '' ? '' : dash_part($part, $w)) + $w;
}

/** Sets the old view variables and the board for one scenario. */
function dash_scene(bool $shop, bool $notices, bool $orders): array
{
    osc_set_preference('site_mode', $shop ? 'shop' : 'classifieds');
    $base  = osc_admin_base_url(true);
    $tree  = array(array('pk_i_id' => 1, 's_name' => 'Cars <b>', 'i_num_items' => 5, 'categories' => array(
        array('pk_i_id' => 2, 's_name' => 'Vans', 'i_num_items' => 2),
    )));
    $items = array('2026-12-12' => 1, '2026-12-13' => 3);
    $users = array('2026-12-12' => 0, '2026-12-13' => 2);
    $list  = $notices ? array(AdminNotice::fromArray(array('id' => 'n1', 'type' => 'info', 'level' => 'critical', 'text' => 'Disk <b>full</b>', 'link' => '?page=tools', 'since' => time() - 7200))) : array();
    $att   = (new AdminNoticeView($list))->attention();
    $toShip = null;
    if ($shop && $orders) {
        $o      = new Order(7, 1, 'cod', null, 1500000, 'USD', 0, 'processing', array(), '2026-12-01 10:00:00');
        $toShip = array('count' => 3, 'orders' => array(array('order' => $o, 'buyer' => 'Sam <i>')));
    } elseif ($shop) {
        $toShip = array('count' => 0, 'orders' => array());
    }
    $freeDisk = function_exists('disk_free_space') ? @disk_free_space(osc_uploads_path()) : false;
    $system   = array(
        array('label' => __('ShopClass version'), 'value' => OSCLASS_VERSION),
        array('label' => __('PHP version'), 'value' => PHP_VERSION),
        array('label' => __('Free disk space'), 'value' => is_numeric($freeDisk) && $freeDisk > 0 ? \mindstellar\utility\Formatting::bytes((int) $freeDisk) : '—'),
        array('label' => __('Max upload size'), 'value' => ini_get('upload_max_filesize') ?: '—'),
        array('label' => __('Memory limit'), 'value' => ini_get('memory_limit') ?: '—'),
    );
    $view = View::getInstance();
    foreach (array('numItemsPerCategory' => $tree, 'numItems' => 1234, 'numUsers' => 56, 'numPendingComments' => 2,
        'numReportedItems' => 0, 'aFeatured' => null, 'toShip' => $toShip, 'attention' => $att,
        'item_stats' => $items, 'user_stats' => $users) as $k => $v) {
        $view->_exportVariableToView($k, $v);
    }
    $rows = array(
        array('id' => 'listings', 'label' => osc_mode_text(__('Listings'), __('Products')), 'url' => $base . '?page=items', 'all' => 1234, 'report' => null, 'flag' => false),
        array('id' => 'users', 'label' => __('Users'), 'url' => $base . '?page=users', 'all' => 56, 'report' => null, 'flag' => false),
        array('id' => 'comments', 'label' => __('Comments to moderate'), 'url' => $base . '?page=comments', 'all' => 2, 'report' => null, 'flag' => true),
        array('id' => 'reported', 'label' => osc_mode_text(__('Reported listings'), __('Reported products')), 'url' => $base . '?page=items&action=items_reported&sort=spam', 'all' => 0, 'report' => null, 'flag' => false),
    );
    $widgets = array(dash_widget('attention', __('Needs attention'), 'attention', array('review' => array(), 'notices' => $att), array('size' => 'wide', 'pinned' => true)));
    $widgets[] = dash_widget('totals', __('Totals'), 'totals', array('rows' => $rows), array('size' => 'wide'));
    if ($toShip !== null) {
        $widgets[] = dash_widget('to_ship', __('To ship'), 'to-ship', array('count' => $toShip['count'], 'orders' => $toShip['orders'], 'url' => $base . '?page=billing&toShip=1'));
    }
    $widgets[] = dash_widget('system', __('System status'), 'system', array('rows' => $system), array('size' => 'small'));
    $widgets[] = dash_widget('activity', __('Statistics'), 'activity', array());
    $widgets[] = dash_widget('categories', osc_mode_text(__('Listings by category'), __('Products by category')), 'categories', array('tree' => $tree));

    return array('widgets' => $widgets, 'sizes' => array('small', 'medium', 'wide'), 'save_url' => 'save', 'widget_url' => $base . '?page=ajax&action=dashboard_widget', 'system' => $system);
}

function dash_new(array $board): string
{
    View::getInstance()->_exportVariableToView('dashboard', $board);

    return html_of(static function () {
        require ABS_PATH . 'oc-admin/themes/modern/main/index.php';
    });
}

function dash_old(): string
{
    return html_of(static function () {
        require ABS_PATH . 'tests/lib/legacy-dashboard.php';
    });
}

harness_section('same markup as before');
foreach (array(false, true) as $shop) {
    foreach (array(false, true) as $notices) {
        foreach ($shop ? array(false, true) : array(false) as $orders) {
            $label = ($shop ? 'shop' : 'classifieds') . ($notices ? ', notices' : ', no notices') . ($orders ? ', orders' : '');
            $board = dash_scene($shop, $notices, $orders);
            $old   = dash_old();
            $new   = dash_new($board);
            check("old and new match: $label", squeeze($old) === squeeze($new));
            if (squeeze($old) !== squeeze($new)) {
                $a = squeeze($old);
                $b = squeeze($new);
                $i = 0;
                while ($i < min(strlen($a), strlen($b)) && $a[$i] === $b[$i]) {
                    $i++;
                }
                echo '  old: ...' . substr($a, max(0, $i - 40), 120) . "\n  new: ..." . substr($b, max(0, $i - 40), 120) . "\n";
            }
        }
    }
}

harness_section('every dash class and id is still there');
$board = dash_scene(true, true, true);
$old   = dash_old();
$new   = dash_new($board);
preg_match_all('/\b(dash-[a-z-]+|placeholder-listing|widget-box-stats(?:-listings)?)\b/', $old, $m);
$missing = array_filter(array_unique($m[1]), static fn (string $c): bool => !str_contains($new, $c));
pin('no dash class or id went missing', array(), array_values($missing));

harness_section('plugin widgets');
$board = dash_scene(false, false, false);
$board['widgets'][] = dash_widget('stripe.today', 'Pay <script>x</script>', '', array(), array('html' => '<p class="mine">Hello</p>'));
$html = dash_new($board);
check('plugin title is escaped', str_contains($html, 'Pay &lt;script&gt;x&lt;/script&gt;') && !str_contains($html, '<script>x'));
check('plugin body is printed as given', str_contains($html, '<p class="mine">Hello</p>'));
check('plugin widget is a panel with its own id', str_contains($html, 'id="dash-widget-stripe-today"'));
check('plugin widget comes after System status', strpos($html, 'dash-widget-stripe-today') > strpos($html, 'dash-system-card'));
check('plugin widget is inside the grid', strpos($html, 'dash-widget-stripe-today') > strpos($html, 'dash-cards'));
check('nothing to load, so no dashboard script', !str_contains($html, 'dashboard.js'));

harness_section('later and failed widgets');
$board = dash_scene(false, false, false);
$board['widgets'][] = dash_widget('stripe.later', 'Later', '', array(), array('state' => 'later'));
$board['widgets'][] = dash_widget('stripe.broken', 'Broken', '', array(), array('state' => 'error'));
$html = dash_new($board);
check('later widget has a placeholder with its fetch url', str_contains($html, 'data-dash-widget="stripe.later"') && str_contains($html, 'data-dash-url="' . osc_esc_html($board['widget_url'] . '&id=stripe.later') . '"'));
check('later widget shows loading, error hidden', (bool) preg_match('/data-dash-state="later"[^>]*>\s*<p class="dash-widget-loading">.*?<div class="dash-widget-error" hidden>/s', $html));
check('failed widget offers Try again with loading hidden', (bool) preg_match('/data-dash-state="error"[^>]*>\s*<p class="dash-widget-loading" hidden>.*?<div class="dash-widget-error">.*?data-dash-retry/s', $html));
check('the dashboard script is added', str_contains($html, 'dashboard.js'));

harness_section('what moderators get');
$board = dash_scene(false, false, false);
$board['widgets'] = array_values(array_filter($board['widgets'], static fn (array $w): bool => in_array($w['id'], array('attention', 'totals', 'categories'), true)));
$html = dash_new($board);
check('no System status panel when the board has none', !str_contains($html, 'dash-system-card') && !str_contains($html, 'dash-to-ship'));
check('listed panels still draw', str_contains($html, 'dash-category-card'));
check('the chart script stays off without the activity widget', !str_contains($html, 'placeholder-listing'));

exit(harness_result());
