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
 * An order with no account (user 0) goes through paid, part shipped, shipped, delivered, part
 * refunded, refunded and cancelled with no error, no wallet or entitlement row, and every mail to
 * the e-mail the order keeps. Also the Buyer value and where an order's e-mail and name come from.
 * Usage: php tests/unit/billing/billing-guest-lifecycle.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/pay-gateway.php';

use mindstellar\billing\Billing;
use mindstellar\billing\Buyer;
use mindstellar\billing\CallbackResult;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderStock;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Receipts;
use mindstellar\billing\Shipments;
use mindstellar\exception\InvalidException;
use mindstellar\listing\VariantStore;
use mindstellar\security\BanRuleStore;

$admin = api_admin_boot('osc_billing_guest_lifecycle');
$p     = DB_TABLE_PREFIX;

$locale = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Goods', null, $locale);
$sue = seed_user($admin, 'sue', 'sue@example.test');
$tom = seed_user($admin, 'tom', 'tom@example.test');
foreach (['enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'billing_enabled' => '1', 'billing_currency' => 'USD', 'contactEmail' => 'owner@shop.test', 'billing_offline_enabled' => '1', 'billing_receipt_email' => '1'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
test_record_mail();
PaymentGatewayRegistry::getInstance()->register(new TestPayGateway());

$m      = static fn (float $units): int => (int) round($units * 1_000_000);
$tee    = seed_item($admin, $cat, $sue, 'Tee', 10.0);
$vTee   = VariantStore::saveDefault($tee, ['i_stock' => 10]);
$stock  = static fn (): int => (int) $admin->query("SELECT i_stock FROM {$p}t_item_variant WHERE pk_i_id = $vTee")->fetch_row()[0];
$guest  = ['email' => 'gail@example.test', 'name' => 'Gail', 'phone' => '5550100'];
$fresh  = static fn (Order $o): Order => OrderStore::find($o->getId());
$mails  = static function (): array {
    $out = TestMailer::$sent;
    TestMailer::$sent = [];

    return $out;
};
/** Who the buyer mails went to; the shop owner's copies are left out. */
$to     = static fn (array $sent): array => array_values(array_unique(array_diff(array_column($sent, 'to'), ['owner@shop.test'])));
$count  = static fn (string $table, string $where): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}{$table} WHERE {$where}")->fetch_row()[0];

/** A goods order of three tees at 10.00 and delivery at 5.00, stock taken, as checkout writes it. */
$make = static function (int $userId, string $gateway, ?array $buyer) use ($m, $tee, $vTee): Order {
    $meta = ['_kind' => Order::KIND_GOODS, '_label' => 'Tee × 3', '_shipping' => ['method' => 'standard', 'label' => 'Standard delivery'],
        '_address' => ['name' => 'Gail', 'phone' => '5550100', 'line1' => '1 Main St', 'line2' => '', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US']];
    if ($buyer !== null) {
        $meta['_buyer'] = $buyer;
    }
    $o = OrderStore::create($userId, $gateway, $m(35), 'USD', 0, $meta);
    OrderLineStore::add($o->getId(), [
        ['kind' => 'item', 'item_id' => $tee, 'variant_id' => $vTee, 'title' => 'Tee', 'qty' => 3, 'unit' => $m(10), 'amount' => $m(30)],
        ['kind' => 'shipping', 'title' => 'Standard delivery', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
    ]);
    OrderStock::take($o->getId());

    return OrderStore::find($o->getId());
};

$errors = [];
set_error_handler(static function (int $no, string $text, string $file, int $line) use (&$errors): bool {
    $errors[] = $text . ' at ' . basename($file) . ':' . $line;

    return true;
});

harness_section('a guest order from paid to refunded');
$order = $make(0, 'fake', $guest);
$at    = $stock();
pin('it is a guest order', [0, true], [$order->getUserId(), $order->isGuest()]);
pin('it is paid', true, Billing::markPaid($order, 'ext-1'));
$sent = $mails();
pin('the paid mails go to the e-mail the order keeps', ['gail@example.test'], $to($sent));
check('the receipt greets the buyer by the kept name', str_contains(implode('', array_column($sent, 'body')), 'Gail'));
$line = (int) OrderLineStore::itemLines($order->getId())[0]['id'];
pin('one tee ships', 1, Shipments::add($order->getId(), [$line => 1], 'DHL', 'P1', ''));
pin('the part shipped mail goes to it', ['gail@example.test'], $to($mails()));
pin('the rest ships', 2, Shipments::add($order->getId(), null, 'DHL', 'P2', ''));
pin('the order is shipped and its mail goes to it', [Order::STATUS_SHIPPED, ['gail@example.test']], [$fresh($order)->getStatus(), $to($mails())]);
pin('it is delivered', true, Billing::deliver($fresh($order)));
pin('the delivered mail goes to it', ['gail@example.test'], $to($mails()));
$r = Billing::refundPart($fresh($order), 0, [$line => 1], 'Too small', true, false);
pin('one tee is refunded and back in stock', [CallbackResult::OUTCOME_REFUNDED, $at + 1], [$r->getOutcome(), $stock()]);
pin('the part refund mail goes to it', ['gail@example.test'], $to($mails()));
pin('the rest is refunded', [true, Order::STATUS_REFUNDED], [Billing::refund($fresh($order)), $fresh($order)->getStatus()]);
pin('the refund mail goes to it', ['gail@example.test'], $to($mails()));
pin('the receipt names the kept e-mail and name', ['gail@example.test', 'Gail', 'Gail'], array_values(array_intersect_key(Receipts::vars($fresh($order)), array_flip(['email', 'name', 'greet']))));

harness_section('a guest order cancelled');
$bank = $make(0, 'offline', $guest);
$at   = $stock();
pin('a pending bank transfer order cancels', [true, Order::STATUS_CANCELLED, $at + 3], [OrderStore::cancel($bank->getId()), $fresh($bank)->getStatus(), $stock()]);
pin('the cancel mail goes to it', ['gail@example.test'], $to($mails()));

harness_section('nothing is written for user 0');
pin('no wallet, ledger or entitlement row', [0, 0, 0], [
    $count('t_billing_wallet', 'fk_i_user_id = 0'),
    $count('t_billing_ledger', 'fk_i_user_id = 0'),
    $count('t_user_entitlement', 'fk_i_user_id = 0'),
]);
restore_error_handler();
pin('and no PHP warning or notice', [], $errors);

harness_section('where an order\'s e-mail and name come from');
$moved = $make($tom, 'offline', ['email' => 'tom.old@example.test', 'name' => 'Tom Then', 'phone' => '']);
pin('the e-mail and name kept at placement win over the account\'s', ['tom.old@example.test', 'Tom Then'], [$moved->buyerEmail(), $moved->buyerName()]);
OrderStore::cancel($moved->getId());
pin('its mails go to the kept e-mail', ['tom.old@example.test'], $to($mails()));
$old = $make($tom, 'offline', null);
pin('an order with none kept reads the account', ['tom@example.test', 'tom'], [$old->buyerEmail(), $old->buyerName()]);
$blank = $make($tom, 'offline', ['email' => '', 'name' => '', 'phone' => '']);
pin('so does one kept empty', ['tom@example.test', 'tom'], [$blank->buyerEmail(), $blank->buyerName()]);
$none = $make(0, 'offline', null);
pin('a user-0 order with none kept has none', ['', '', true], [$none->buyerEmail(), $none->buyerName(), $none->isGuest()]);
pin('a user-0 credits order is not a guest order', false, OrderStore::create(0, 'offline', $m(1), 'USD', 10, [])->isGuest());
pin('an account order is not a guest order', false, $old->isGuest());

harness_section('the buyer');
$g = Buyer::guest('  Anna@Example.COM ', ' Anna ', ' 555 ');
pin('a guest: user 0, the e-mail trimmed and lower-cased', [0, true, 'anna@example.com', 'Anna', '555'], [$g->userId, $g->isGuest(), $g->email, $g->name, $g->phone]);
pin('its order meta', ['email' => 'anna@example.com', 'name' => 'Anna', 'phone' => '555'], $g->meta());
$u = Buyer::ofUser(User::getInstance()->findByPrimaryKey($tom));
pin('a user', [$tom, false, 'tom@example.test'], [$u->userId, $u->isGuest(), $u->email]);
$refused = static function (string $email): ?array {
    try {
        Buyer::guest($email);

        return null;
    } catch (InvalidException $e) {
        return array_map(static fn (array $x): array => [$x['pointer'], $x['code']], $e->errors());
    }
};
pin('an empty e-mail is refused at /contact/email', [['/contact/email', 'invalid']], $refused('  '));
pin('a malformed one', [['/contact/email', 'invalid']], $refused('anna@'));
pin('one over 100 characters', [['/contact/email', 'invalid']], $refused(str_repeat('a', 89) . '@example.com'));
pin('100 characters pass', 100, strlen(Buyer::guest(str_repeat('a', 88) . '@example.com')->email));
BanRuleStore::add('spam', '', 'spam@example.test', 'all', null);
BanRuleStore::forget();
pin('a banned one, in any letter case', [['/contact/email', 'banned']], $refused('Spam@Example.test'));

exit(harness_result());
