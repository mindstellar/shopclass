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
 * "Your orders" is current on the order page route the active theme names in `order_url`, with no
 * menu filter in the theme, and only on that route. DB-free.
 * Usage: php tests/unit/user/account-nav-order-route.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\user\AccountNav;

osc_set_preference('site_mode', 'classifieds');
osc_reset_preferences();
test_sign_in_user(array('pk_i_id' => '7'));

osc_add_filter('user_menu_filter', static fn ($items) => array_merge($items, array(
    array('name' => 'Your orders', 'url' => '/orders', 'class' => 'opt_billing_orders'),
)));

$dir = osc_themes_path() . 'navroute/';
@mkdir($dir, 0777, true);
register_shutdown_function(static function () use ($dir): void {
    @unlink($dir . 'shopclass.json');
    @rmdir($dir);
});

/** The class of the current entry when the theme's manifest is $json and the page's route is $route. */
$current = static function (array $json, string $route) use ($dir): string {
    file_put_contents($dir . 'shopclass.json', json_encode($json));
    osc_set_preference('theme', 'navroute');
    osc_reset_preferences();
    $_GET     = $route === '' ? [] : ['route' => $route];
    $_REQUEST = $_GET;
    Params::init();
    foreach ((new AccountNav())->items() as $item) {
        if (!empty($item['current'])) {
            return (string) $item['class'];
        }
    }

    return '';
};

harness_section('the theme names its order route');
$json = ['order_url' => 'index.php?page=custom&route=x-order&id={id}', 'order_url_friendly' => 'orders/{id}'];
pin('on that route, Your orders is current', 'opt_billing_orders', $current($json, 'x-order'));
pin('on another route, it is not', '', $current($json, 'x-other'));
pin('with no route, it is not', '', $current($json, ''));

harness_section('the theme names none');
pin('an order_url with no route adds nothing', '', $current(['order_url' => 'orders/{id}'], 'x-order'));
pin('no order_url adds nothing', '', $current([], 'x-order'));

exit(harness_result());
