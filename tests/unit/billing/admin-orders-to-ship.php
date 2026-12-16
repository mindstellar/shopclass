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
 * Orders waiting to ship: the count (paid goods orders and unpaid cash on delivery ones, not
 * credit packages, shipped or cancelled), its short cache cleared when an order moves, the
 * badge on the Billing and Orders menu entries (hidden at zero), and the dashboard card
 * listing the oldest first.
 * Usage: php tests/unit/billing/admin-orders-to-ship.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/admin-billing.php';

use mindstellar\billing\Billing;
use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;

$admin = admin_billing_site('osc_admin_orders_to_ship');
$p     = DB_TABLE_PREFIX;
$tom   = seed_user($admin, 'tom', 'tom@example.test');

$m     = static fn (float $units): int => (int) round($units * 1000000);
$goods = static function (string $gateway, float $units = 10) use ($m, $tom): Order {
    return OrderStore::create($tom, $gateway, $m($units), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee']);
};

/** The sidebar entries Billing and Orders, as the menu holds them, drawn in a new request. */
$menu = static function (): array {
    test_instance(\mindstellar\admin\review\ReviewQueue::class, new \mindstellar\admin\review\ReviewQueue());
    $m = new AdminMenu();
    $m->init();
    $all = $m->get_array_menu();

    $paths = [];
    foreach ($m->settingsLocations() as $loc) {
        $paths = array_merge($paths, $loc['path']);
    }

    return array(
        $all['billing'][0] ?? '',
        $all['billing']['sub']['billing_orders'][0] ?? '',
        $all['billing']['sub']['billing_orders'][1] ?? '',
        (int) ($all['billing']['count'] ?? 0),
        (int) ($all['billing']['sub']['billing_orders']['count'] ?? 0),
        $paths,
    );
};

harness_section('the count');
pin('nothing waits at first', 0, OrderStore::toShipCount());
$paid = $goods('offline');
Billing::markPaid($paid, null);
$cod  = $goods('cod');
$bank = $goods('offline');
$pack = OrderStore::create($tom, 'offline', $m(5), 'USD', 5);
Billing::markPaid($pack, null);
$sent = $goods('offline');
Billing::markPaid($sent, null);
OrderStore::ship($sent->getId(), 'DHL', 'JD1', '');
$gone = $goods('cod');
OrderStore::cancel($gone->getId());
pin('paid goods and unpaid cash on delivery count; a pending bank order, a credit package, a shipped and a cancelled one do not', 2, OrderStore::toShipCount());
pin('the same orders the To ship list counts', OrderStore::searchCount(OrderStore::TO_SHIP), OrderStore::toShipCount());

harness_section('an order with nothing to ship');
$course = OrderStore::create($tom, 'offline', $m(10), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Course', '_ships' => false]);
Billing::markPaid($course, null);
pin('a paid order of non-shipping items is not counted to ship', 2, OrderStore::toShipCount());
pin('and is not on the To ship list', false, in_array($course->getId(), array_map(static fn (Order $o): int => $o->getId(), OrderStore::search(OrderStore::TO_SHIP)), true));
pin('the admin cannot ship it', false, OrderStore::find($course->getId())->canShip());

harness_section('the cache');
OrderStore::toShipCount();
$admin->query("UPDATE {$p}t_billing_order SET s_status = 'shipped' WHERE pk_i_id = " . $paid->getId());
pin('the count is kept', 2, OrderStore::toShipCount());
$admin->query("UPDATE {$p}t_billing_order SET s_status = 'paid' WHERE pk_i_id = " . $paid->getId());
OrderStore::ship($paid->getId(), 'DHL', 'JD2', '');
pin('shipping drops it, so the next count is fresh', 1, OrderStore::toShipCount());
Billing::markPaid($bank, null);
pin('paying an order adds it at once', 2, OrderStore::toShipCount());

harness_section('the menu badge');
osc_set_preference('site_mode', 'classifieds');
scratchdb_forget_cache();
osc_reset_preferences();
[$billing, $orders, $url, $nBilling, $nOrders] = $menu();
pin('classifieds mode: no badge is computed', [0, 0], [$nBilling, $nOrders]);
osc_set_preference('site_mode', 'shop');
scratchdb_forget_cache();
osc_reset_preferences();
[$billing, $orders, $url, $nBilling, $nOrders, $paths] = $menu();
pin('Billing and Orders carry the number in their own slot', [2, 2], [$nBilling, $nOrders]);
check('the titles and the settings paths hold no markup', !str_contains($billing . $orders, '<') && !str_contains(implode('', $paths), '<'));
check('Orders opens the To ship list', str_contains($url, 'toShip=1'));
foreach ([$bank, $cod] as $o) {
    $o->getGateway() === 'cod' ? OrderStore::ship($o->getId(), 'DHL', 'JD3', '') : OrderStore::ship($o->getId(), 'DHL', 'JD4', '');
}
pin('nothing waits now', 0, OrderStore::toShipCount());
[$billing, $orders, $url, $nBilling, $nOrders] = $menu();
check('at zero there is no badge and Orders opens the plain list', $nBilling === 0 && $nOrders === 0 && !str_contains($url, 'toShip'));
osc_set_preference('site_mode', 'classifieds');
scratchdb_forget_cache();
osc_reset_preferences();

harness_section('credits in the menu');
$credits = static function (): array {
    $m = new AdminMenu();
    $m->init();
    $sub = $m->get_array_menu()['billing']['sub'] ?? [];

    return [isset($sub['billing_orders']), isset($sub['billing_packages']), isset($sub['billing_credits'])];
};
pin('classifieds: Orders, Packages and Credits', [true, true, true], $credits());

harness_section('the dashboard card');
osc_set_preference('site_mode', 'shop');
scratchdb_forget_cache();
osc_reset_preferences();
pin('shop mode: Orders stays, Packages and Credits are hidden', [true, false, false], $credits());
$first  = $goods('offline', 11);
$second = $goods('offline', 12);
$third  = $goods('offline', 13);
foreach ([$third, $first, $second] as $i => $o) {
    Billing::markPaid($o, null);
    $admin->query("UPDATE {$p}t_billing_order SET dt_date = '2026-01-0" . ($i + 1) . " 10:00:00' WHERE pk_i_id = " . $o->getId());
}
pin('the oldest come first, each with its buyer', [[$third->getId(), 'tom'], [$first->getId(), 'tom'], [$second->getId(), 'tom']], array_map(static fn (array $row): array => [$row['order']->getId(), $row['buyer']], OrderStore::oldestToShip(5)));
pin('and the list is capped', 2, count(OrderStore::oldestToShip(2)));

harness_section('billing stored off');
osc_set_preference(Billing::PREF_ENABLED, '0', Billing::PREF_GROUP, 'BOOLEAN');
scratchdb_forget_cache();
osc_reset_preferences();
$entries = static function (): array {
    $m = new AdminMenu();
    $m->init();
    $all = $m->get_array_menu();

    return [isset($all['billing']), isset($all['billing']['sub']['billing_orders'])];
};
pin('a shop still shows Billing and Orders', [true, true, true], [osc_billing_enabled(), ...$entries()]);
osc_set_preference('site_mode', 'classifieds');
scratchdb_forget_cache();
osc_reset_preferences();
pin('a classifieds site hides them', [false, false, false], [osc_billing_enabled(), ...$entries()]);
osc_set_preference(Billing::PREF_ENABLED, '1', Billing::PREF_GROUP, 'BOOLEAN');
scratchdb_forget_cache();
osc_reset_preferences();
exit(harness_result());
