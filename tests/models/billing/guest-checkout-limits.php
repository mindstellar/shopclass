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
 * The guest placing limits: 30 tries an hour per address, 10 orders an hour per address and 3 per
 * e-mail in any letter case; a refused placement is not counted, and a counter that cannot be
 * reached refuses.
 *
 * Usage:  php tests/models/billing/guest-checkout-limits.php       (standalone, own scratch database)
 *         php tests/run-models.php guest-checkout-limits   (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/pay-gateway.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\billing\Buyer;
use mindstellar\billing\GoodsCheckout;
use mindstellar\billing\GuestOrders;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\exception\BlockedException;
use mindstellar\exception\InvalidException;
use mindstellar\listing\VariantStore;

$admin = api_admin_boot('osc_models_guest_checkout_limits');
scratchdb_pin_site_mode($admin, 'shop');
$p = DB_TABLE_PREFIX;

$locale = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Goods', null, $locale);
$sue = seed_user($admin, 'sue', 'sue@example.test');
foreach ([
    'language'                     => 'en_US',
    'currency'                     => 'USD',
    'billing_currency'             => 'USD',
    'billing_offline_enabled'      => '1',
    'billing_offline_instructions' => 'Pay to account 123',
    'billing_cod_enabled'          => '1',
    'billing_guest_checkout'       => '1',
] as $k => $v) {
    osc_set_preference($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
test_record_mail();
PaymentGatewayRegistry::getInstance()->register(new TestPayGateway('card', 'Card'));

$tee     = VariantStore::saveDefault(seed_item($admin, $cat, $sue, 'Tee', 10.0), ['i_stock' => 1000]);
$rows    = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_billing_order")->fetch_row()[0];
$address = ['name' => 'Gail Guest', 'phone' => '5550100', 'line1' => '1 Main St', 'line2' => '', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US'];
$fresh   = static fn () => $admin->query("DELETE FROM {$p}t_rate_counter");

$checkout = new GoodsCheckout();
/** 'placed', 'blocked' or the first error code of one cash on delivery placement. */
$place = static function (string $email, string $ip, string $gateway = 'cod') use ($checkout, $tee, $address): string {
    try {
        $checkout->placeGuest(Buyer::guest($email), $ip, [['variant' => $tee, 'qty' => 1]], $address, 'standard', $gateway);

        return 'placed';
    } catch (BlockedException $e) {
        return $e->isRateLimit() && $e->retryAfter() > 0 ? 'blocked' : 'blocked badly';
    } catch (InvalidException $e) {
        return (string) ($e->errors()[0]['code'] ?? '');
    }
};
$attempt = static function (string $ip): string {
    try {
        GuestOrders::attempt($ip);

        return 'ok';
    } catch (BlockedException $e) {
        return $e->isRateLimit() && $e->retryAfter() > 0 ? 'blocked' : 'blocked badly';
    }
};

harness_section('tries per address');
$tries = [];
for ($i = 1; $i <= GuestOrders::ATTEMPTS + 1; $i++) {
    $tries[] = $attempt('203.0.113.1');
}
pin('30 tries pass, the 31st is refused', array_merge(array_fill(0, 30, 'ok'), ['blocked']), $tries);
pin('another address is not', 'ok', $attempt('203.0.113.2'));
pin('an IPv6 /64 is one address', 'ok', $attempt('2001:db8:1:2::1'));
for ($i = 1; $i < GuestOrders::ATTEMPTS; $i++) {
    $attempt('2001:db8:1:2::' . dechex($i + 1));
}
pin('so its 31st try from another host in it is refused', 'blocked', $attempt('2001:db8:1:2::ffff'));

harness_section('orders per address');
$fresh();
$results = [];
for ($i = 1; $i <= GuestOrders::PER_ADDRESS + 1; $i++) {
    $results[] = $place('buyer' . $i . '@example.com', '203.0.113.10');
}
$count = $rows();
pin('10 orders from one address pass, the 11th is refused', array_merge(array_fill(0, 10, 'placed'), ['blocked']), $results);
pin('and writes nothing', $count, $rows());
pin('another address still orders', 'placed', $place('buyer11@example.com', '203.0.113.11'));

harness_section('orders per e-mail');
$fresh();
pin('three for one e-mail in any letter case pass, the 4th is refused', ['placed', 'placed', 'placed', 'blocked'], [
    $place('Anna@Example.com', '203.0.113.20'),
    $place('anna@example.com', '203.0.113.21'),
    $place('ANNA@EXAMPLE.COM', '203.0.113.22'),
    $place('anna@Example.COM', '203.0.113.23'),
]);
pin('another e-mail still orders', 'placed', $place('bob@example.com', '203.0.113.24'));

harness_section('a refused placement is not counted');
$fresh();
pin('a gateway refusal in the middle leaves room for three orders', ['placed', 'unavailable', 'unavailable', 'placed', 'placed', 'blocked'], [
    $place('cara@example.com', '203.0.113.30'),
    $place('cara@example.com', '203.0.113.30', 'card'),
    $place('cara@example.com', '203.0.113.30', 'card'),
    $place('cara@example.com', '203.0.113.30'),
    $place('cara@example.com', '203.0.113.30'),
    $place('cara@example.com', '203.0.113.30'),
]);

harness_section('a counter that cannot be reached refuses');
$fresh();
$count = $rows();
$admin->query("RENAME TABLE {$p}t_rate_counter TO {$p}t_rate_counter_away");
$down = [$attempt('203.0.113.40'), $place('dana@example.com', '203.0.113.40')];
$admin->query("RENAME TABLE {$p}t_rate_counter_away TO {$p}t_rate_counter");
pin('a try and an order are both refused', ['blocked', 'blocked'], $down);
pin('and nothing is written', $count, $rows());
pin('with the counter back they pass', ['ok', 'placed'], [$attempt('203.0.113.40'), $place('dana@example.com', '203.0.113.40')]);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
