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
 * The account menu for a shopper: seller entries gone, "Your orders" once, plugin entries kept;
 * an admin session and classifieds mode keep the list untouched. DB-free.
 * Usage: php tests/unit/user/shopper-menu.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

// What the nav and core's billing/API listeners give, plus Aisle's entries.
$menu = [
    ['name' => 'Dashboard', 'url' => 'd', 'class' => 'opt_dashboard'],
    ['name' => 'Your listings', 'url' => 'i', 'class' => 'opt_items'],
    ['name' => 'Alerts', 'url' => 'a', 'class' => 'opt_alerts'],
    ['name' => 'Public profile', 'url' => 'p', 'class' => 'opt_publicprofile'],
    ['name' => 'Profile', 'url' => 'pr', 'class' => 'opt_account'],
    ['name' => 'Sign-in details', 'url' => 's', 'class' => 'opt_signin'],
    ['name' => 'Log out', 'url' => 'o', 'class' => 'opt_logout'],
    ['name' => 'Wishlist', 'url' => 'w', 'class' => 'opt_wishlist'],
    ['name' => 'Orders (Aisle)', 'url' => 'ao', 'class' => 'opt_billing_orders'],
    ['name' => 'Credits', 'url' => 'c', 'class' => 'opt_billing_wallet'],
    ['name' => 'Buy credits', 'url' => 'b', 'class' => 'opt_billing_buy'],
    ['name' => 'API access', 'url' => 'k', 'class' => 'opt_api_access'],
    ['name' => 'No class', 'url' => 'n'],
];
$classes = static fn (array $list): array => array_map(static fn ($e) => $e['class'] ?? '', $list);
$run     = static function (array $state, array $list): array {
    $state += array('mode' => 'shop', 'user' => true, 'admin' => false, 'billing' => true);
    osc_set_preference('site_mode', $state['mode']);
    osc_set_preference('billing_enabled', $state['billing'] ? '1' : '0', 'billing');
    osc_reset_preferences();
    test_sign_in_user($state['user'] ? array('pk_i_id' => '5') : null);
    test_sign_in_admin($state['admin'] ? 1 : 0);

    return osc_apply_filter('user_menu_filter', $list);
};
$noOrders = array_values(array_filter($menu, static fn ($e) => ($e['class'] ?? '') !== 'opt_billing_orders'));
$twice    = array_merge($menu, [['name' => 'Orders (core)', 'url' => 'co', 'class' => 'opt_billing_orders']]);

harness_section('Shop mode, signed-in user');
$out = $run([], $menu);
pin(
    'the five seller entries are gone; Alerts, for followed products, and the rest are kept in order',
    ['opt_dashboard', 'opt_alerts', 'opt_account', 'opt_signin', 'opt_logout', 'opt_wishlist', 'opt_billing_orders', '', 'opt_addresses'],
    $classes($out)
);
pin('Aisle\'s own Your orders is kept', 'Orders (Aisle)', $out[6]['name']);
$out = $run([], $noOrders);
pin('core adds Your orders when nobody did', 'opt_billing_orders', end($out)['class']);
pin('...with its url', osc_billing_orders_url(), end($out)['url']);
$out = $run([], $menu);
pin('core adds no second Your orders', 1, count(array_filter($out, static fn ($e) => ($e['class'] ?? '') === 'opt_billing_orders')));
$out = $run(['billing' => false], $noOrders);
check('a shop sells whatever the billing setting says, so it adds Your orders', in_array('opt_billing_orders', $classes($out), true));

// Core's API and billing entries come from listeners like this one, which run before the shopper filter.
$late = static fn (array $options): array => array_merge($options, [['name' => 'API access', 'url' => 'k', 'class' => 'opt_api_access']]);
osc_add_filter('user_menu_filter', $late);
pin('a seller entry that another listener adds is gone too', ['opt_dashboard', 'opt_addresses', 'opt_billing_orders'], $classes($run([], [$menu[0]])));
osc_remove_filter('user_menu_filter', $late);

harness_section('Everyone else');
$noProfile = array_values(array_filter($classes($menu), static fn ($c) => $c !== 'opt_publicprofile'));
pin('an admin session in shop mode loses only the public profile entry, and core adds the address book', array_merge($noProfile, ['opt_addresses']), $classes($run(['admin' => true], $menu)));
pin('classifieds mode keeps every entry', $classes($menu), $classes($run(['mode' => 'classifieds'], $menu)));
pin('a guest in shop mode loses only the public profile entry', $noProfile, $classes($run(['user' => false], $menu)));
pin('classifieds mode keeps two entries that share a class', count($twice), count($run(['mode' => 'classifieds'], $twice)));
pin('an entry that is not an array is kept', 'x', $run([], ['x'])[0]);

exit(harness_result());

/* file end: ./tests/unit/user/shopper-menu.php */
