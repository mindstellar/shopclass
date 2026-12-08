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
 * The admin shell: the login wrapper tells a phone to use its own width, building the menu
 * with an order to ship leaves the admin theme's helpers to the theme, and a save button
 * keeps a visible focus ring.
 * Usage: php tests/unit/admin/admin-login-page.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\billing\Billing;
use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;

$admin = api_admin_boot('osc_admin_login_page');

seed_locale($admin);
seed_currency($admin);
$tom = seed_user($admin, 'tom', 'tom@example.test');
foreach (['enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'billing_enabled' => '1', 'billing_currency' => 'USD', 'site_mode' => 'shop', 'osclass_installed' => '1', 'version' => OSCLASS_VERSION, 'admin_theme' => 'modern'] as $k => $v) {
    osc_set_preference($k, $v);
}

harness_section('the menu leaves the theme helpers alone');
$order = OrderStore::create($tom, 'cod', 10000000, 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee']);
Billing::markPaid($order, null);
$menu = new AdminMenu();
$menu->init();
pin('one order waits', 1, $menu->get_array_menu()['billing']['count'] ?? 0);

// A real start of the admin on the same database: which file came first.
$site  = 'DB_HOST=' . DB_HOST . ':' . ini_get('mysqli.default_port') . ' DB_NAME=' . DB_NAME . ' DB_USER=' . DB_USER . ' DB_PASSWORD=' . escapeshellarg(DB_PASSWORD) . ' OSC_CLI_URL=http://localhost/';
$start = 'define("OC_ADMIN", true); define("ABS_PATH", $argv[1]); require ABS_PATH . "oc-load.php";'
    . ' echo AdminMenu::getInstance()->get_array_menu()["billing"]["count"] ?? 0;'
    . ' foreach (get_included_files() as $file) { echo preg_match("~/(modern/functions|hAdminUi)\\.php$~", $file, $m) ? " " . $m[1] : ""; }';
$loaded = (string) shell_exec($site . ' ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($start) . ' ' . escapeshellarg(ABS_PATH) . ' 2>&1');
pin('building the menu does not load the core page head', '1 modern/functions hAdminUi', $loaded);

harness_section('the login wrapper');
$_GET = ['page' => 'login'];
Params::init();
$html = test_request(static fn () => (new CAdminLogin())->doModel())['html'];
check('the sign-in form is in it', str_contains($html, 'type="password"'), $html);
check('the login page has a viewport meta', str_contains($html, '<meta name="viewport" content="width=device-width, initial-scale=1">'));

harness_section('the save button focus ring');
$scss = file_get_contents(ABS_PATH . 'oc-admin/themes/modern/scss/ui-elements.scss');
preg_match('/\n\.btn-submit \{(.*?)\n\}/s', $scss, $block);
check('.btn-submit sets its focus ring colour', str_contains($block[1] ?? '', 'btn-focus-shadow-rgb'));
harness_section('the core page head');
ob_start();
osc_admin_page_head('Stats', [], ['actions_html' => static function () {
    echo '<b>range</b>';
}]);
check('the core fallback prints a screen\'s own controls', str_contains(ob_get_clean(), '<b>range</b>'));
exit(harness_result());
