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
 * Admin wording and settings by site mode: "Reported products" in shop mode, no goods-only
 * settings on a classifieds site, and widget sections named by label.
 * Usage: php tests/unit/admin/admin-mode-wording.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

use mindstellar\admin\form\BillingSettingsScreen;
use mindstellar\admin\form\CommentSettingsScreen;
use mindstellar\admin\form\ItemSettingsScreen;
use mindstellar\admin\form\MainSettingsScreen;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\settings\SettingsPageRegistry;

// Each admin view declares global functions, so one is drawn per process: this file again with --draw.
if (($argv[1] ?? '') === '--draw') {
    [, , $database, $adminId, $controller, $page, $action] = $argv;
    scratchdb_bootstrap($database)->select_db($database);
    scratchdb_register_services();
    api_admin_env();
    test_sign_in_admin((int) $adminId);
    // The short header leaves out the help box, which the real one fills from the help_box hook.
    $drawn = test_admin_request(static function () use ($controller): void {
        (new $controller())->doModel();
        osc_run_hook('help_box');
    }, $page, $action);
    echo $drawn['html'] . $drawn['redirect'];
    exit($drawn['html'] === '' ? 1 : 0);
}

$admin = api_admin_boot('osc_admin_mode_wording');

seed_locale($admin);
seed_currency($admin);
$adminId = api_admin_seed_admin($admin, 'root');
test_sign_in_admin($adminId);

$setMode = static function (string $mode): void {
    osc_set_preference('site_mode', $mode);
    osc_reset_preferences();
};
foreach (['language' => 'en_US', 'currency' => 'USD', 'billing_enabled' => '1', 'billing_currency' => 'USD', 'admin_theme' => 'modern', 'version' => OSCLASS_VERSION] as $k => $v) {
    osc_set_preference($k, $v);
}

$gatewayIds = static function (): array {
    $registry = (new ReflectionClass(PaymentGatewayRegistry::class))->newInstanceWithoutConstructor();

    return array_keys($registry->all());
};
$shopFields = static function () {
    $registry = SettingsPageRegistry::getInstance();
    $entries  = new ReflectionProperty($registry, 'entries');
    $all      = $entries->getValue($registry);
    unset($all[BillingSettingsScreen::PAGE_SHOP]);
    $entries->setValue($registry, $all);
    BillingSettingsScreen::registerShop();

    return array_keys(SettingsPageRegistry::getInstance()->fields(BillingSettingsScreen::PAGE_SHOP));
};
$itemSettings = static function (): string {
    $registry = SettingsPageRegistry::getInstance();
    $entries  = new ReflectionProperty($registry, 'entries');
    $all      = $entries->getValue($registry);
    unset($all[ItemSettingsScreen::PAGE_ID]);
    $entries->setValue($registry, $all);
    ItemSettingsScreen::register();

    return (string) json_encode(array(osc_settings_page(ItemSettingsScreen::PAGE_ID), $registry->fields(ItemSettingsScreen::PAGE_ID)));
};
$mainSettings = static function (): string {
    $registry = SettingsPageRegistry::getInstance();
    $entries  = new ReflectionProperty($registry, 'entries');
    $all      = $entries->getValue($registry);
    unset($all[MainSettingsScreen::PAGE_ID]);
    $entries->setValue($registry, $all);
    MainSettingsScreen::register();
    $json = (string) json_encode($registry->fields(MainSettingsScreen::PAGE_ID));

    // The site-mode picker describes both modes, so its classifieds line is expected.
    return str_replace('Users sign up and post listings.', '', $json);
};
$commentSettings = static function (): string {
    $registry = SettingsPageRegistry::getInstance();
    $entries  = new ReflectionProperty($registry, 'entries');
    $all      = $entries->getValue($registry);
    unset($all[CommentSettingsScreen::PAGE_ID]);
    $entries->setValue($registry, $all);
    CommentSettingsScreen::register();

    return (string) json_encode($registry->fields(CommentSettingsScreen::PAGE_ID));
};
$menuLabels = static function (): string {
    $menu = new AdminMenu();
    $menu->init();

    return (string) json_encode($menu->get_array_menu());
};

harness_section('classifieds');
$setMode('classifieds');
pin('cash on delivery stays registered for old orders', true, in_array('cod', $gatewayIds(), true));
pin('bank transfer stays', true, in_array('offline', $gatewayIds(), true));
pin('the Orders group has hold days and the prefix only', array('billing_hold_days', 'billing_order_prefix'), $shopFields());
check('reports say listings', str_contains($menuLabels(), 'Reported listings') && !str_contains($menuLabels(), 'Reported products'));
check('statistics name listings', str_contains($menuLabels(), '"Listings"') && !str_contains($menuLabels(), '"Products"'));
check('classifieds keep the posting and e-mail confirmation rows', str_contains($itemSettings(), 'reg_user_post') && str_contains($itemSettings(), 'moderate_items'));
check('listing settings say listings', str_contains($itemSettings(), 'Listing Settings') && !str_contains($itemSettings(), 'Product Settings'));
check('comment settings say listings', str_contains($commentSettings(), 'post comments on listings') && stripos($commentSettings(), 'product') === false);
check('general settings name the map on listings', str_contains($mainSettings(), 'Map on listings'));

harness_section('shop');
$setMode('shop');
pin('cash on delivery is offered', true, in_array('cod', $gatewayIds(), true));
check('the card hold and open-order limit are settings', in_array('billing_open_hold_orders', $shopFields(), true));
check('reports say products', str_contains($menuLabels(), 'Reported products') && !str_contains($menuLabels(), 'Reported listings'));
check('the menu never says Listings', !str_contains($menuLabels(), '"Listings"'));
$shopSettings = $itemSettings();
check('product settings say products', str_contains($shopSettings, 'Product Settings') && str_contains($shopSettings, 'Maximum photos per product'));
check('product settings never say listing', stripos(str_replace(array('listing_type_default', 'listing_type_contact'), '', $shopSettings), 'listing') === false);
check('shop mode hides the posting and e-mail confirmation rows', strpos($shopSettings, 'reg_user_post') === false && strpos($shopSettings, 'moderate_items') === false);
check('comment settings say products', str_contains($commentSettings(), 'post comments on products') && stripos($commentSettings(), 'listing') === false);
$shopMain = $mainSettings();
check('general settings name the map on products', str_contains($shopMain, 'Map on products'));
check('general settings never say listing', stripos(str_replace('notify_review_listings', '', $shopMain), 'listing') === false);

harness_section('admin views pick wording by mode');
// Each view keeps its classifieds text and adds a shop variant through osc_mode_text().
foreach (array(
    'settings/index.php' => array('CAdminSettingsMain', 'settings', '', array('how lists of products are displayed')),
    'settings/comments.php' => array('CAdminSettingsComments', 'settings', 'comments', array("comments on your site's products")),
    'items/index.php'    => array('CAdminItems', 'items', '', array('Manage all the products in your shop')),
    'items/frm.php'      => array('CAdminItems', 'items', 'post', array('The product belongs to', 'Show the email address on the product')),
    'stats/items.php'    => array('CAdminStats', 'stats', 'items', array('new products have been added', 'Product views')),
    'stats/users.php'    => array('CAdminStats', 'stats', 'users', array('0.00 products per user')),
    'stats/comments.php' => array('CAdminStats', 'stats', 'comments', array('comments the products in your shop')),
    'stats/reports.php'  => array('CAdminStats', 'stats', 'reports', array('products from your shop have been reported')),
) as $file => [$controller, $page, $action, $needles]) {
    $html = (string) shell_exec(implode(' ', array_map('escapeshellarg', array(PHP_BINARY, __FILE__, '--draw', DB_NAME, (string) $adminId, $controller, $page, $action))) . ' 2>&1');
    foreach ($needles as $needle) {
        check($file . ' has the shop text: ' . $needle, str_contains($html, $needle), substr($html, -300));
    }
}

$notes = static function (string $mode) use ($setMode): array {
    $setMode($mode);

    return array(\mindstellar\install\SampleData::note(1), \mindstellar\install\SampleData::note(2));
};
pin('the sample note counts listings on a classifieds site', array('1 sample listing is on this site.', '2 sample listings are on this site.'), $notes('classifieds'));
pin('and products in a shop', array('1 sample product is on this site.', '2 sample products are on this site.'), $notes('shop'));

harness_section('widget sections');
osc_add_theme_support('widget_locations', array('footer' => array('label' => 'Footer', 'description' => 'Bottom of every page')));
seed_widget($admin, 'home', 'old', '<p>x</p>');
$drawn = html_of(static fn () => osc_current_admin_theme_path('appearance/widgets.php'));
check('a section carries its label', str_contains($drawn, 'data-label="Footer"'));
check('a stored section the theme dropped is named Unused', str_contains($drawn, 'data-label="Unused: home"'));

harness_section('shop dashboard');
foreach (array('numItemsPerCategory' => array(array('pk_i_id' => 1, 's_name' => 'Fashion', 'i_num_items' => 2, 'categories' => array())), 'numItems' => 41, 'numUsers' => 3,
    'numPendingComments' => 0, 'numReportedItems' => 0, 'aFeatured' => array(), 'toShip' => null) as $k => $v) {
    View::getInstance()->_exportVariableToView($k, $v);
}
$part = static function (string $file, array $widget): string {
    return html_of(static function () use ($file, $widget) {
        require ABS_PATH . 'oc-admin/themes/modern/dashboard/' . $file . '.php';
    });
};
$base = osc_admin_base_url(true);
$tile = array(
    'id' => 'totals', 'title' => 'Totals', 'sign' => 'bi-grid', 'size' => 'wide', 'hidden' => false, 'pinned' => false, 'state' => 'ready',
    'data' => array('rows' => array(array('id' => 'listings', 'label' => osc_mode_text('Listings', 'Products'), 'url' => $base . '?page=items', 'all' => 41, 'report' => null, 'flag' => false))),
);
$cats = array('id' => 'categories', 'title' => osc_mode_text('Listings by category', 'Products by category'), 'sign' => 'bi-grid', 'size' => 'medium', 'hidden' => false, 'pinned' => false, 'state' => 'ready',
    'data' => array('tree' => array(array('pk_i_id' => 1, 's_name' => 'Fashion', 'i_num_items' => 2, 'categories' => array()))));
$stats = array('id' => 'activity', 'title' => 'Statistics', 'sign' => 'bi-grid', 'size' => 'medium', 'hidden' => false, 'pinned' => false, 'state' => 'ready', 'data' => array());
View::getInstance()->_exportVariableToView('dashboard', array(
    'widgets' => array($tile + array('html' => $part('totals', $tile)), $cats + array('html' => $part('categories', $cats)), $stats + array('html' => $part('activity', $stats))),
    'sizes' => array('small', 'medium', 'wide'), 'save_url' => '', 'widget_url' => '',
));
$dash = html_of(static fn () => osc_current_admin_theme_path('main/index.php'));
check('the dashboard counts products', str_contains($dash, '41</span>') && str_contains($dash, '>Products</span>'));
check('the dashboard names products by category', str_contains($dash, 'Products by category') && str_contains($dash, 'Product statistics'));
check('the dashboard never says listing', stripos(strip_tags($dash), 'listing') === false);

harness_section('the dashboard chart without Google Charts');
View::getInstance()->_exportVariableToView('item_stats', array('2026-12-01' => 2));
View::getInstance()->_exportVariableToView('user_stats', array('2026-12-01' => 1));
$chart = html_of(static fn () => chartJs());
preg_match('~<script type="text/javascript">(.*?)</script>~s', $chart, $inline);
$driver = tempnam(sys_get_temp_dir(), 'chart');
file_put_contents($driver, "const vm = require('node:vm');\nconst noop = () => {};\n"
    . "vm.runInNewContext(" . json_encode($inline[1] ?? '') . ", {window: {addEventListener: noop}, document: {documentElement: {}}, MutationObserver: class { observe() {} }, getComputedStyle: () => ({getPropertyValue: () => ''}), setTimeout, clearTimeout});\n");
exec('node ' . escapeshellarg($driver) . ' 2>&1', $nodeOut, $nodeCode);
unlink($driver);
check('the chart script runs when the Google loader is blocked', $inline !== array() && $nodeCode === 0);

harness_section('form widget');
$formWidget = (string) json_encode(osc_widget_types()['core.form'] ?? null);
check('the form widget names the real menu path', str_contains($formWidget, 'Forms \u2192 Manage forms') && !str_contains($formWidget, 'Custom forms'));

exit(harness_result());
