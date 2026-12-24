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
 * Two finishes of one account link at once leave one account, and each guest order of that e-mail
 * joins it once. The test holds the e-mail's row while two child processes finish, then lets them go.
 * A finish also waits for a guest listing of that e-mail that another request changes.
 *
 * Usage:  php tests/models/billing/guest-claim-race.php       (standalone, own scratch database)
 *         php tests/run-models.php guest-claim-race   (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/race.php';
require_once __DIR__ . '/../../lib/scratchdb.php';

use mindstellar\billing\Buyer;
use mindstellar\billing\GoodsCheckout;
use mindstellar\billing\GuestAccount;
use mindstellar\billing\OrderStore;
use mindstellar\listing\VariantStore;

// The child side: finish the account for one order and print what it did, or "threw".
if (($_SERVER['argv'][2] ?? '') === '--claim-child') {
    [, $database, , $orderId] = $_SERVER['argv'] + array_fill(0, 4, '');
    $child = scratchdb_bootstrap($database);
    $child->select_db($database);
    api_admin_env();
    test_record_mail();
    try {
        echo GuestAccount::finish(OrderStore::find((int) $orderId))['result'] . "\n";
    } catch (Throwable $e) {
        echo 'threw ' . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
    exit(0);
}

if (api_admin_isolated(__FILE__)) {
    return;
}

$dbName = scratchdb_name('osc_models_guest_claim_race');
$admin  = api_admin_boot($dbName);
scratchdb_pin_site_mode($admin, 'shop');
$p = DB_TABLE_PREFIX;

$locale = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Goods', null, $locale);
$sue = seed_user($admin, 'sue', 'sue@example.test');
foreach ([
    'language'                  => 'en_US',
    'currency'                  => 'USD',
    'billing_currency'          => 'USD',
    'billing_cod_enabled'       => '1',
    'billing_guest_checkout'    => '1',
    'enabled_users'             => '1',
    'enabled_user_registration' => '1',
] as $k => $v) {
    osc_set_preference($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
test_record_mail();

$tee     = VariantStore::saveDefault(seed_item($admin, $cat, $sue, 'Tee', 10.0), ['i_stock' => 100]);
$address = ['name' => 'Gail Guest', 'phone' => '5550100', 'line1' => '1 Main St', 'line2' => '', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US'];
$orders  = [];
foreach (['198.51.100.1', '198.51.100.2'] as $ip) {
    $orders[] = (new GoodsCheckout())->placeGuest(Buyer::guest('race@example.com'), $ip, [['variant' => $tee, 'qty' => 1]], $address, 'standard', 'cod')['order'];
}

harness_section('two finishes at once');
$key = hash('sha256', 'race@example.com');
[$waiting, $out] = race(
    $admin,
    "SELECT s_value FROM {$p}t_key_value WHERE s_group = 'guest_orders' AND s_key = '$key' FOR UPDATE",
    $dbName,
    [[__FILE__, ['--claim-child', $orders[0]->getId()]], [__FILE__, ['--claim-child', $orders[1]->getId()]]],
    "%INSERT INTO {$p}t_key_value%"
);
$out = array_map('trim', $out);
sort($out);
pin('both waited on the e-mail\'s row', 2, $waiting);
pin('one made the account; the other, signed out, is asked to sign in to it', [GuestAccount::CREATED, GuestAccount::SIGN_IN], $out);
pin('one account has the e-mail', 1, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_user WHERE s_email = 'race@example.com'")->fetch_row()[0]);
$id = (int) $admin->query("SELECT pk_i_id FROM {$p}t_user WHERE s_email = 'race@example.com'")->fetch_row()[0];
foreach ($orders as $i => $order) {
    $joins = array_filter(OrderStore::find($order->getId())->history(), static fn (array $entry): bool => $entry['from'] === $entry['to']);
    pin('order ' . ($i + 1) . ' joined it once', [$id, 1], [OrderStore::find($order->getId())->getUserId(), count($joins)]);
}

harness_section('a finish while the e-mail\'s guest listing changes');
$order   = (new GoodsCheckout())->placeGuest(Buyer::guest('lister@example.com'), '198.51.100.3', [['variant' => $tee, 'qty' => 1]], $address, 'standard', 'cod')['order'];
$listing = seed_item($admin, $cat, null, 'Guest mug', 5.0);
$admin->query("UPDATE {$p}t_item SET s_contact_email = 'lister@example.com' WHERE pk_i_id = $listing");
[$waiting, $out] = race($admin, "UPDATE {$p}t_item SET s_ip = '10.0.0.3' WHERE pk_i_id = $listing", $dbName, [[__FILE__, ['--claim-child', $order->getId()]]], "%{$p}t_item%s_contact_email%FOR UPDATE%");
pin('it waited on the listing and made the account', [1, GuestAccount::CREATED], [$waiting, trim($out[0])]);
pin('which has the listing', 'lister@example.com', $admin->query("SELECT u.s_email FROM {$p}t_item i JOIN {$p}t_user u ON u.pk_i_id = i.fk_i_user_id WHERE i.pk_i_id = $listing")->fetch_row()[0] ?? null);

exit(harness_result());
