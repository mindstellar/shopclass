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
 * Guest orders placed at once: two bank transfer orders for one e-mail leave one, two orders both
 * stay listed under the e-mail, two with the same request id leave one order, and two one short of
 * the e-mail's or the address's hourly limit leave one. Each race holds the e-mail's or the
 * address's row while two child processes place, then lets them go.
 *
 * Usage:  php tests/models/billing/guest-checkout-race.php       (standalone, own scratch database)
 *         php tests/run-models.php guest-checkout-race   (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/race.php';
require_once __DIR__ . '/../../lib/scratchdb.php';

use mindstellar\billing\Buyer;
use mindstellar\billing\GoodsCheckout;
use mindstellar\billing\GuestOrders;
use mindstellar\exception\InvalidException;
use mindstellar\listing\VariantStore;
use mindstellar\security\AddressBucket;

$address = ['name' => 'Gail Guest', 'phone' => '5550100', 'line1' => '1 Main St', 'line2' => '', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US'];

// The child side: place one guest order and print "placed <id>", "refused <code>" or "threw".
if (($_SERVER['argv'][2] ?? '') === '--guest-child') {
    [, $database, , $variant, $email, $ip, $gateway, $requestId] = $_SERVER['argv'] + array_fill(0, 8, '');
    $child = scratchdb_bootstrap($database);
    $child->select_db($database);
    api_admin_env();
    test_record_mail();
    try {
        $placed = (new GoodsCheckout())->placeGuest(Buyer::guest($email), $ip, [['variant' => (int) $variant, 'qty' => 1]], $address, 'standard', $gateway, '', null, [], $requestId);
        echo 'placed ' . $placed['order']->getId() . "\n";
    } catch (InvalidException $e) {
        echo 'refused ' . ($e->errors()[0]['code'] ?? '') . "\n";
    } catch (Throwable $e) {
        echo 'threw ' . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
    exit(0);
}

if (api_admin_isolated(__FILE__)) {
    return;
}

$dbName = scratchdb_name('osc_models_guest_checkout_race');
$admin  = api_admin_boot($dbName);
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

$tee   = VariantStore::saveDefault(seed_item($admin, $cat, $sue, 'Tee', 10.0), ['i_stock' => 100]);
$self  = __FILE__;
// The e-mail is read in PHP: MySQL 5.7 has no JSON_VALUE().
$count = static fn (string $email): int => count(array_filter(
    $admin->query("SELECT s_meta FROM {$p}t_billing_order WHERE fk_i_user_id = 0")->fetch_all(),
    static fn (array $row): bool => (json_decode((string) $row[0], true)['_buyer']['email'] ?? null) === $email
));

/**
 * Place a first order for $email, so its row exists, then hold that row while two children place.
 *
 * @param list<array{0:string,1:string}> $runs gateway and request id of each child
 *
 * @return array{0:int,1:list<string>,2:int} children that waited, what each printed, the first order's id
 */
$race = static function (string $email, array $runs) use ($admin, $p, $dbName, $self, $tee, $address): array {
    $first = (new GoodsCheckout())->placeGuest(Buyer::guest($email), '198.51.100.1', [['variant' => $tee, 'qty' => 1]], $address, 'standard', 'cod')['order']->getId();
    $children = [];
    foreach ($runs as $i => [$gateway, $requestId]) {
        $children[] = [$self, ['--guest-child', $tee, $email, '198.51.100.' . ($i + 10), $gateway, $requestId]];
    }
    $key = hash('sha256', $email);
    [$waiting, $out] = race(
        $admin,
        "SELECT s_value FROM {$p}t_key_value WHERE s_group = 'guest_orders' AND s_key = '$key' FOR UPDATE",
        $dbName,
        $children,
        "%INSERT INTO {$p}t_key_value%"
    );

    return [$waiting, array_map('trim', $out), $first];
};

harness_section('two bank transfer orders for one e-mail at once');
[$waiting, $out, $first] = $race('bank@example.com', [['offline', ''], ['offline', '']]);
pin('both waited on the e-mail\'s row', 2, $waiting);
sort($out);
pin('one is placed and one refused', ['placed', 'refused too_many_open'], [explode(' ', $out[0])[0], $out[1]]);
pin('so the e-mail holds one bank transfer order', [1, 2], [GuestOrders::openHolds('bank@example.com')['count'], $count('bank@example.com')]);

harness_section('two orders for one e-mail at once');
[$waiting, $out, $first] = $race('both@example.com', [['cod', ''], ['cod', '']]);
pin('both waited', 2, $waiting);
$ids = array_map(static fn (string $line): int => (int) explode(' ', $line)[1], $out);
pin('both are placed', ['placed', 'placed'], array_map(static fn (string $line): string => explode(' ', $line)[0], $out));
$listed = GuestOrders::idsFor('both@example.com');
sort($listed);
$all = array_merge([$first], $ids);
sort($all);
pin('and the e-mail lists all three orders', $all, $listed);

harness_section('two placements with one request id at once');
[$waiting, $out, $first] = $race('twice@example.com', [['cod', 'same-request-7c41e9a2'], ['cod', 'same-request-7c41e9a2']]);
pin('both waited', 2, $waiting);
pin('both answer one order', 1, count(array_unique($out)));
check('which is a placed order', str_starts_with($out[0], 'placed '), $out[0]);
pin('one order besides the first', 2, $count('twice@example.com'));

harness_section('two orders at once for an e-mail one short of its hourly limit');
(new GoodsCheckout())->placeGuest(Buyer::guest('limit@example.com'), '198.51.100.2', [['variant' => $tee, 'qty' => 1]], $address, 'standard', 'cod');
[$waiting, $out] = $race('limit@example.com', [['cod', ''], ['cod', '']]);
pin('both waited', 2, $waiting);
sort($out);
pin('one is placed and one refused by the limit', ['placed', 'threw mindstellar\\exception\\BlockedException'], [explode(' ', $out[0])[0], explode(':', $out[1])[0]]);
pin('so the e-mail holds the limit, not one more', GuestOrders::PER_EMAIL, $count('limit@example.com'));

harness_section('two orders at once from an address one short of its hourly limit');
$ip = '198.51.100.50';
for ($i = 1; $i < GuestOrders::PER_ADDRESS; $i++) {
    (new GoodsCheckout())->placeGuest(Buyer::guest("addr$i@example.com"), $ip, [['variant' => $tee, 'qty' => 1]], $address, 'standard', 'cod');
}
$bucket = hash('sha256', AddressBucket::of($ip));
[$waiting, $out] = race(
    $admin,
    "SELECT s_value FROM {$p}t_key_value WHERE s_group = 'guest_orders_address' AND s_key = '$bucket' FOR UPDATE",
    $dbName,
    [[$self, ['--guest-child', $tee, 'addr-a@example.com', $ip, 'cod', '']], [$self, ['--guest-child', $tee, 'addr-b@example.com', $ip, 'cod', '']]],
    "%INSERT INTO {$p}t_key_value%"
);
pin('both waited on the address\'s row', 2, $waiting);
$out = array_map('trim', $out);
sort($out);
pin('one is placed and one refused by the limit', ['placed', 'threw mindstellar\\exception\\BlockedException'], [explode(' ', $out[0])[0], explode(':', $out[1])[0]]);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
