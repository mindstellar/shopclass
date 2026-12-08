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

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

use mindstellar\admin\form\BillingSettingsScreen;
use mindstellar\admin\form\ItemSettingsScreen;
use mindstellar\admin\form\MainSettingsScreen;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\settings\SettingsPageRegistry;

$admin = api_admin_boot('osc_admin_mode_wording');
$p     = DB_TABLE_PREFIX;

require_once ABS_PATH . 'oc-includes/osclass/helpers/hSanitize.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSettings.php';

seed_locale($admin);
seed_currency($admin);

$setMode = static function (string $mode): void {
    osc_set_preference('site_mode', $mode);
    scratchdb_forget_cache();
    osc_reset_preferences();
};
foreach (['language' => 'en_US', 'currency' => 'USD', 'billing_enabled' => '1', 'billing_currency' => 'USD'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}

if (!defined('OC_ADMIN')) {
    define('OC_ADMIN', true);
}
if (!function_exists('osc_admin_base_url')) {
    function osc_admin_base_url($index = false)
    {
        return 'https://example.test/oc-admin/' . ($index ? 'index.php' : '');
    }
}
if (!function_exists('osc_is_moderator')) {
    function osc_is_moderator()
    {
        return false;
    }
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
check('general settings name the map on listings', str_contains($mainSettings(), 'Map on listings'));

harness_section('shop');
$setMode('shop');
pin('cash on delivery is offered', true, in_array('cod', $gatewayIds(), true));
check('the card hold and open-order limit are settings', in_array('billing_open_hold_orders', $shopFields(), true));
check('reports say products', str_contains($menuLabels(), 'Reported products') && !str_contains($menuLabels(), 'Reported listings'));
check('the menu never says Listings', !str_contains($menuLabels(), '"Listings"'));
$shopSettings = $itemSettings();
check('product settings say products', str_contains($shopSettings, 'Product Settings') && str_contains($shopSettings, 'Images per product'));
check('product settings never say listing', stripos($shopSettings, 'listing') === false);
check('shop mode hides the posting and e-mail confirmation rows', strpos($shopSettings, 'reg_user_post') === false && strpos($shopSettings, 'moderate_items') === false);
$shopMain = $mainSettings();
check('general settings name the map on products', str_contains($shopMain, 'Map on products'));
check('general settings never say listing', stripos($shopMain, 'listing') === false);

harness_section('admin views pick wording by mode');
// Each view keeps its classifieds text and adds a shop variant through osc_mode_text().
foreach (array(
    'settings/index.php' => array('how lists of products are displayed'),
    'items/index.php'    => array('Manage all the products in your shop'),
    'items/frm.php'      => array('The product belongs to', 'Show the e-mail address on the product'),
    'stats/items.php'    => array('new products have been added', 'Product views'),
    'stats/users.php'    => array('%s products per user'),
    'stats/comments.php' => array('comments the products in your shop'),
    'stats/reports.php'  => array('products from your shop have been reported'),
) as $file => $needles) {
    $src = (string) file_get_contents(ABS_PATH . 'oc-admin/themes/modern/' . $file);
    foreach ($needles as $needle) {
        check($file . ' has the shop text: ' . $needle, str_contains($src, $needle));
    }
}

$notes = static function (string $mode) use ($setMode): array {
    $setMode($mode);

    return array(\mindstellar\install\SampleData::note(1), \mindstellar\install\SampleData::note(2));
};
pin('the sample note counts listings on a classifieds site', array('1 sample listing is on this site.', '2 sample listings are on this site.'), $notes('classifieds'));
pin('and products in a shop', array('1 sample product is on this site.', '2 sample products are on this site.'), $notes('shop'));

harness_section('widget sections');
require_once ABS_PATH . 'oc-includes/osclass/helpers/hWidgets.php';
if (class_exists('mindstellar\\theme\\ThemeSupports')) {
    \mindstellar\theme\ThemeSupports::instance()->add('widget_locations', array('footer' => array('label' => 'Footer', 'description' => 'Bottom of every page')));
}
if (!function_exists('osc_theme_supports')) {
    function osc_theme_supports($feature)
    {
        return array('footer' => array('label' => 'Footer', 'description' => 'Bottom of every page'));
    }
}
$admin->query("INSERT INTO {$p}t_widget (s_description, s_location, e_kind, s_content, i_order) VALUES ('old', 'home', 'HTML', '<p>x</p>', 0)");
foreach (array('_e' => 'echo $key;', '_n' => 'return $key;') as $fn => $body) {
    if (!function_exists($fn)) {
        eval('function ' . $fn . '($key, $plural = "", $n = 0) { ' . $body . ' }');
    }
}
foreach (array('osc_enqueue_script', 'osc_enqueue_style', 'osc_current_admin_theme_path', 'osc_register_script') as $fn) {
    if (!function_exists($fn)) {
        eval('function ' . $fn . '() {}');
    }
}
require_once ABS_PATH . 'oc-admin/themes/modern/parts/ui.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hAdminUi.php';
ob_start();
include ABS_PATH . 'oc-admin/themes/modern/appearance/widgets.php';
$drawn = (string) ob_get_clean();
check('a section carries its label', str_contains($drawn, 'data-label="Footer"'));
check('a stored section the theme dropped is named Unused', str_contains($drawn, 'data-label="Unused: home"'));

harness_section('shop dashboard');
foreach (array('numItemsPerCategory' => array(array('pk_i_id' => 1, 's_name' => 'Fashion', 'i_num_items' => 2, 'categories' => array())), 'numItems' => 41, 'numUsers' => 3,
    'numPendingComments' => 0, 'numReportedItems' => 0, 'aFeatured' => array(), 'toShip' => null) as $k => $v) {
    View::newInstance()->_exportVariableToView($k, $v);
}
ob_start();
include ABS_PATH . 'oc-admin/themes/modern/main/index.php';
$dash = (string) ob_get_clean();
check('the dashboard counts products', str_contains($dash, '41</span>') && str_contains($dash, '>Products</span>'));
check('the dashboard names products by category', str_contains($dash, 'Products by category') && str_contains($dash, 'Product statistics'));
check('the dashboard never says listing', stripos(strip_tags($dash), 'listing') === false);

harness_section('form widget');
require_once ABS_PATH . 'oc-includes/osclass/helpers/hWidgets.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hForms.php';
$formWidget = (string) json_encode(osc_widget_types()['core.form'] ?? null);
check('the form widget names the real menu path', str_contains($formWidget, 'Forms \u2192 Manage forms') && !str_contains($formWidget, 'Custom forms'));

exit(harness_result());
