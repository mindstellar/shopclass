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
 * The account menu filter in shop mode: no public profile entry, and "Your orders" once for every
 * signed-in user; classifieds mode keeps the list untouched. Who sees an entry by `audience` is
 * pinned in account-nav.php. DB-free: the menu already holds Addresses, so the address book is not read.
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
    ['name' => 'Sign out', 'url' => 'o', 'class' => 'opt_logout'],
    ['name' => 'Wishlist', 'url' => 'w', 'class' => 'opt_wishlist'],
    ['name' => 'Orders (Aisle)', 'url' => 'ao', 'class' => 'opt_billing_orders'],
    ['name' => 'Credits', 'url' => 'c', 'class' => 'opt_billing_wallet'],
    ['name' => 'Buy credits', 'url' => 'b', 'class' => 'opt_billing_buy'],
    ['name' => 'API access', 'url' => 'k', 'class' => 'opt_api_access'],
    ['name' => 'No class', 'url' => 'n'],
    ['name' => 'Addresses', 'url' => 'ad', 'class' => 'opt_addresses'],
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
$addresses = end($menu);
$noOrders = array_values(array_filter($menu, static fn ($e) => ($e['class'] ?? '') !== 'opt_billing_orders'));
$twice    = array_merge($menu, [['name' => 'Orders (core)', 'url' => 'co', 'class' => 'opt_billing_orders']]);

harness_section('Shop mode, signed-in user');
$out = $run([], $menu);
pin('legacy entries hide seller pages for shoppers', [
    'opt_dashboard', 'opt_alerts', 'opt_account', 'opt_signin', 'opt_logout', 'opt_wishlist', 'opt_billing_orders', '', 'opt_addresses',
], $classes($out));
$explicit = $run([], [['name' => 'Shop offers', 'url' => 'shop', 'class' => 'opt_items', 'audience' => 'all'], $addresses]);
check('an explicit audience takes priority over a legacy class', in_array('opt_items', $classes($explicit), true));
check('an admin can still see listings', in_array('opt_items', $classes($run(['admin' => true], $menu)), true));
pin('the theme\'s own Your orders is kept', 'Orders (Aisle)', $out[array_search('opt_billing_orders', $classes($out), true)]['name']);
$out = $run([], $noOrders);
pin('core adds Your orders when nobody did', 'opt_billing_orders', end($out)['class']);
pin('...with its url, order and icon', [osc_billing_orders_url(), 30, 'receipt'], [end($out)['url'], end($out)['order'] ?? null, end($out)['icon'] ?? null]);
check('...for everyone who sees it', !isset(end($out)['audience']));
$out = $run(['admin' => true], $noOrders);
check('an admin session gets it too', in_array('opt_billing_orders', $classes($out), true));
$out = $run([], $menu);
pin('core adds no second Your orders', 1, count(array_filter($out, static fn ($e) => ($e['class'] ?? '') === 'opt_billing_orders')));
$out = $run(['billing' => false], $noOrders);
check('a shop sells whatever the billing setting says, so it adds Your orders', in_array('opt_billing_orders', $classes($out), true));

harness_section('Everyone else');
pin('a guest in shop mode loses only the public profile entry and gets no Your orders', $classes($run(['user' => false], $noOrders)),
    array_values(array_filter($classes($noOrders), static fn ($c) => $c !== 'opt_publicprofile')));
pin('classifieds mode keeps every entry', $classes($menu), $classes($run(['mode' => 'classifieds'], $menu)));
pin('classifieds mode keeps two entries that share a class', count($twice), count($run(['mode' => 'classifieds'], $twice)));
pin('an entry that is not an array is kept', 'x', $run([], ['x', $addresses])[0]);

exit(harness_result());

/* file end: ./tests/unit/user/shopper-menu.php */
