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
 * A guest places an order with cash on delivery and with bank transfer: user 0, the buyer as
 * typed, stock taken, the id listed under the e-mail, the placed hook and mail. What a guest is
 * refused, one unpaid bank transfer order per e-mail in any letter case, the request id that
 * answers a repeat with the first order, and the gateways the cart quote lists to a guest.
 *
 * Usage:  php tests/models/billing/guest-checkout.php       (standalone, own scratch database)
 *         php tests/run-models.php guest-checkout   (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/pay-gateway.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\apikey\ApiKeys;
use mindstellar\apikey\KeyOwner;
use mindstellar\apikey\PageTokens;
use mindstellar\apikey\Scopes;
use mindstellar\billing\Billing;
use mindstellar\billing\Buyer;
use mindstellar\billing\GoodsCheckout;
use mindstellar\billing\GuestOrders;
use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Receipts;
use mindstellar\exception\InvalidException;
use mindstellar\listing\VariantStore;
use mindstellar\model\ApiCredential;
use mindstellar\security\BanRuleStore;
use mindstellar\utility\SystemClock;

$admin = api_admin_boot('osc_models_guest_checkout');
scratchdb_pin_site_mode($admin, 'shop');
$p = DB_TABLE_PREFIX;

$locale = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Goods', null, $locale);
$sue = seed_user($admin, 'sue', 'sue@example.test');
$tom = seed_user($admin, 'tom', 'tom@example.test');
$set = static function (array $values): void {
    foreach ($values as $k => $v) {
        osc_set_preference($k, $v);
    }
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$set([
    'enabled_users'                => '1',
    'language'                     => 'en_US',
    'currency'                     => 'USD',
    'billing_currency'             => 'USD',
    'contactEmail'                 => 'owner@shop.test',
    'billing_offline_enabled'      => '1',
    'billing_offline_instructions' => 'Pay to account 123',
    'billing_cod_enabled'          => '1',
    'billing_open_hold_orders'     => '5',
    'billing_guest_checkout'       => '1',
    'api_enabled'                  => '1',
]);
test_record_mail();
PaymentGatewayRegistry::getInstance()->register(new TestPayGateway('card', 'Card'));

$tee   = VariantStore::saveDefault(seed_item($admin, $cat, $sue, 'Tee', 10.0), ['i_stock' => 100]);
$guide = VariantStore::saveDefault(seed_item($admin, $cat, $sue, 'Guide', 0.0), ['i_stock' => 10]);
$stock = static fn (int $variant): int => (int) $admin->query("SELECT i_stock FROM {$p}t_item_variant WHERE pk_i_id = $variant")->fetch_row()[0];
$rows  = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_billing_order")->fetch_row()[0];
$address = ['name' => 'Gail Guest', 'phone' => '5550100', 'line1' => '1 Main St', 'line2' => '', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US'];

$ip      = 0;
$checkout = new GoodsCheckout();
/** Place one tee for $email; the limits have their own test, so their counts are emptied first. */
$place = static function (string $email, string $gateway, array $over = [], string $requestId = '', ?string $from = null) use ($checkout, $tee, $address, $admin, $p, &$ip): array {
    $ip++;
    $admin->query("DELETE FROM {$p}t_rate_counter");

    return $checkout->placeGuest(
        Buyer::guest($email, $over['name'] ?? '', $over['phone'] ?? ''),
        $from ?? '198.51.100.' . $ip,
        $over['lines'] ?? [['variant' => $tee, 'qty' => 1]],
        ($over['address'] ?? []) + $address,
        'standard',
        $gateway,
        '',
        null,
        [],
        $requestId
    );
};
/** The error codes of a refused placement, by pointer; [] when it was placed. */
$refused = static function (callable $fn): array {
    try {
        $fn();
    } catch (InvalidException $e) {
        return array_column($e->errors(), 'code', 'pointer');
    }

    return [];
};
$placedHook = [];
osc_add_hook('billing_order_placed', static function ($orderId, $userId) use (&$placedHook): void {
    $placedHook[] = [(int) $orderId, (int) $userId];
});

harness_section('a guest places an order');
TestMailer::$sent = [];
$before = $stock($tee);
$cod    = $place('Gail@Example.com', 'cod', ['name' => 'Gail', 'phone' => '5550111'])['order'];
$fresh  = OrderStore::find($cod->getId());
pin('a cash on delivery order with no account', [0, 'cod', Order::STATUS_PENDING], [$fresh->getUserId(), $fresh->getGateway(), $fresh->getStatus()]);
pin('keeps the buyer as typed, the e-mail lower-cased', ['email' => 'gail@example.com', 'name' => 'Gail', 'phone' => '5550111'], $fresh->meta('_buyer'));
pin('takes its stock', $before - 1, $stock($tee));
pin('is listed under the e-mail', [$cod->getId()], GuestOrders::idsFor('gail@example.com'));
pin('fires billing_order_placed with user 0', [[$cod->getId(), 0]], $placedHook);
pin('and sends the placed mail to the typed e-mail and the owner', ['gail@example.com', 'owner@shop.test'], array_column(TestMailer::$sent, 'to'));

TestMailer::$sent = [];
$placedHook = [];
$bank  = $place('gail@example.com', 'offline')['order'];
$fresh = OrderStore::find($bank->getId());
pin('a bank transfer order the same way', [0, 'offline', Order::STATUS_PENDING], [$fresh->getUserId(), $fresh->getGateway(), $fresh->getStatus()]);
pin('with no name or phone given, the address gives them', ['email' => 'gail@example.com', 'name' => 'Gail Guest', 'phone' => '5550100'], $fresh->meta('_buyer'));
pin('newest first in the e-mail list', [$bank->getId(), $cod->getId()], GuestOrders::idsFor('GAIL@example.com'));
pin('placed hook and mail as before', [[[$bank->getId(), 0]], ['gail@example.com', 'owner@shop.test']], [$placedHook, array_column(TestMailer::$sent, 'to')]);

harness_section('one unpaid bank transfer order per e-mail');
$count  = $rows();
$before = $stock($tee);
try {
    $place('GAIL@EXAMPLE.COM', 'offline');
    $error = null;
} catch (InvalidException $e) {
    $error = $e->errors()[0] ?? null;
}
pin('a second one in another letter case is refused', ['/gateway', 'too_many_open'], [$error['pointer'] ?? null, $error['code'] ?? null]);
check('and names the first order', str_contains((string) ($error['message'] ?? ''), Receipts::number($bank)), (string) ($error['message'] ?? ''));
pin('nothing is written and no stock taken', [$count, $before], [$rows(), $stock($tee)]);
pin('cash on delivery is not limited', [], $refused(static fn () => $place('gail@example.com', 'cod')));
pin('a signed-in buyer\'s own limit stays as set', [], $refused(static fn () => $checkout->place($tom, [['variant' => $tee, 'qty' => 1]], $address, 'standard', 'offline')));
OrderStore::cancel($bank->getId());
$second = $place('gail@example.com', 'offline')['order'];
pin('once the first is cancelled a new one is placed', [0, 'offline'], [$second->getUserId(), $second->getGateway()]);
Billing::markPaid(OrderStore::find($second->getId()), 'bank-1');
pin('and once that one is paid, another', 'offline', $place('gail@example.com', 'offline')['order']->getGateway());

harness_section('what a guest is refused');
$count  = $rows();
$before = $stock($tee);
pin('an address from the address book', ['/address/id' => 'unknown'], $refused(static fn () => $place('ann@example.com', 'cod', ['address' => ['id' => 'a1']])));
pin('saving the address', ['/address/save' => 'unknown'], $refused(static fn () => $place('ann@example.com', 'cod', ['address' => ['save' => true]])));
pin('a gateway that does not serve guests', ['/gateway' => 'unavailable'], $refused(static fn () => $place('ann@example.com', 'card')));
$guideStock = $stock($guide);
pin('a cart that costs 0', ['/lines' => 'account_needed'], $refused(static fn () => $place('ann@example.com', 'cod', ['lines' => [['variant' => $guide, 'qty' => 1]]])));
pin('none of them wrote an order or took stock', [$count, $before, $guideStock], [$rows(), $stock($tee), $stock($guide)]);
pin('a malformed e-mail', ['/contact/email' => 'invalid'], $refused(static fn () => Buyer::guest('not-an-email')));
BanRuleStore::add('spam', '', 'bot@spam.test', 'all', null);
BanRuleStore::forget();
pin('a banned e-mail', ['/contact/email' => 'banned'], $refused(static fn () => Buyer::guest('bot@spam.test')));
$set(['billing_guest_checkout' => '0']);
pin('the setting off', ['' => 'guest_off'], $refused(static fn () => $place('ann@example.com', 'cod')));
$set(['billing_guest_checkout' => '1', 'site_mode' => 'classifieds']);
pin('a classifieds site', ['' => 'guest_off'], $refused(static fn () => $place('ann@example.com', 'offline')));
$set(['site_mode' => 'shop']);
pin('still nothing written', $count, $rows());

harness_section('a repeat with the same request id');
TestMailer::$sent = [];
$count = $rows();
$firstPlaced = $place('rita@example.com', 'cod', [], 'req-1-3f9c2a7b8d4e');
$first       = $firstPlaced['order'];
$again = $place('Rita@Example.com', 'cod', [], 'req-1-3f9c2a7b8d4e');
pin('answers the first order', $first->getId(), $again['order']->getId());
pin('one order row and one placed mail', [$count + 1, 1], [$rows(), count(array_filter(TestMailer::$sent, static fn (array $m): bool => $m['to'] === 'rita@example.com'))]);
pin('and the same way to go on', [$firstPlaced['next']->getKind(), $firstPlaced['next']->getPayload()], [$again['next']->getKind(), $again['next']->getPayload()]);
$other = $place('ruth@example.com', 'cod', [], 'req-1-3f9c2a7b8d4e')['order'];
check('the same id with another e-mail places a new order', $other->getId() !== $first->getId());
pin('which is listed under its own e-mail only', [[$first->getId()], [$other->getId()]], [GuestOrders::idsFor('rita@example.com'), GuestOrders::idsFor('ruth@example.com')]);
$plain = $place('rita@example.com', 'cod')['order'];
check('no request id is never a repeat', $plain->getId() !== $first->getId());

harness_section('the gateways the cart quote lists');
$call  = api_admin_caller();
$page  = ['Origin' => 'http://localhost', 'X-Shopclass-Token' => (new PageTokens())->issueGuest()->token()];
$query = ['lines' => $tee . ':1', 'country' => 'US', 'state' => 'TX'];
$ids   = static fn ($r): array => array_column($r->body()['data']['gateways'] ?? [], 'id');
$guestIds = $ids($call('GET', 'cart/quote', null, null, $page, $query));
sort($guestIds);
pin('a caller with no user gets the guest gateways only', ['cod', 'offline'], $guestIds);
$tomKey  = (new ApiKeys(new ApiCredential(), new Scopes(), new SystemClock()))->create('key', 'tom', ['listings:read', 'orders:write'], KeyOwner::user($tom))->token();
$userIds = $ids($call('GET', 'cart/quote', null, $tomKey, [], $query));
sort($userIds);
pin('a signed-in buyer gets every gateway, as before', ['card', 'cod', 'offline'], $userIds);
$set(['billing_guest_checkout' => '0']);
$offIds = $ids($call('GET', 'cart/quote', null, null, $page, $query));
sort($offIds);
pin('with guest checkout off a guest gets every gateway, as before, since they sign in to pay', ['card', 'cod', 'offline'], $offIds);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
