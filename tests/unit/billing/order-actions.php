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
 * Pay again and cancel by the buyer, through the API and the web cancel: the same move, the same
 * history entry, the same answers and texts, and the same refusals for an order that may not move.
 * Usage: php tests/unit/billing/order-actions.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/pay-gateway.php';

use mindstellar\apikey\ApiKeys;
use mindstellar\apikey\KeyOwner;
use mindstellar\apikey\Scopes;
use mindstellar\billing\Billing;
use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Receipts;

$admin = api_admin_boot('osc_billing_order_actions');
test_record_mail();
$p = DB_TABLE_PREFIX;

seed_locale($admin);
seed_currency($admin);
foreach (['enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'billing_enabled' => '1', 'billing_currency' => 'USD', 'rewriteEnabled' => '0', 'billing_offline_enabled' => '1', 'billing_cod_enabled' => '1'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();

$gateway = new TestPayGateway();
PaymentGatewayRegistry::getInstance()->register($gateway);
$tom = seed_user($admin, 'tom', 'tom@example.test');

$keys   = new ApiKeys(new \mindstellar\model\ApiCredential(), new Scopes(), new \mindstellar\utility\SystemClock());
$tomKey = $keys->create('key', 'tom', ['orders:write'], KeyOwner::user($tom))->token();
$call   = api_admin_caller();

$goods   = static fn (string $gw): Order => OrderStore::create($tom, $gw, 9_000_000, 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee']);
$fresh   = static fn (Order $o): Order => OrderStore::find($o->getId());
/** The order's history without the times. */
$history = static fn (Order $o): array => array_map(static fn (array $h): array => [$h['from'], $h['to'], $h['by'], $h['id']], OrderStore::find($o->getId())->history());
$jobs    = static fn (Order $o): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_type = '" . Billing::JOB_CARD_HOLD . "' AND s_unique = '" . $o->getId() . "'")->fetch_row()[0];
$detail  = static fn ($r): array => [$r->status(), $r->body()['code'] ?? null, $r->body()['detail'] ?? null];

/** The web cancel as the signed-in buyer. */
$webCancel = static function (Order $o) use ($tom): array {
    test_sign_in_user(User::getInstance()->findByPrimaryKey($tom));
    $_GET  = ['page' => 'billing', 'action' => 'cancel'];
    $_POST = ['id' => (string) $o->getId()] + test_csrf_fields();
    $_REQUEST = $_POST + $_GET;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    Params::init();

    return test_request(static function (): void {
        $page = new class () extends CWebBilling {
            use StopsAtRedirect;
        };
        $page->doModel();
    }, 'pubMessages');
};

harness_section('pay again through the API');
$card  = $goods('fake');
$calls = $gateway->calls;
$r     = $call('POST', 'account/orders/' . $card->getId() . '/pay', null, $tomKey);
pin('the gateway is asked once and the buyer is sent to it', [200, $calls + 1, 'redirect', 'https://pay.example.test/' . $card->getId()], [$r->status(), $gateway->calls, $r->body()['next']['kind'] ?? null, $r->body()['next']['payload'] ?? null]);
pin('the answer is the order, still pending', [$card->getId(), 'pending'], [$r->body()['data']['id'] ?? null, $r->body()['data']['status'] ?? null]);
pin('the stock hold is moved later and its job queued once', [true, 1], [(int) $fresh($card)->meta(Billing::CARD_HOLD_UNTIL, 0) > time(), $jobs($card)]);
pin('no history entry: nothing moved', [], $history($card));
$gateway->throws = true;
pin('a gateway that gives no checkout is a 409 with its text', [409, 'conflict', 'That payment method is not available right now.'], $detail($call('POST', 'account/orders/' . $card->getId() . '/pay', null, $tomKey)));
$gateway->throws = false;
pin('and the order stays pending', 'pending', $fresh($card)->getStatus());
$bank  = $goods('offline');
$calls = $gateway->calls;
pin('a bank transfer order is not paid again', [409, 'conflict', 'Only a pending card order can be paid again.'], $detail($call('POST', 'account/orders/' . $bank->getId() . '/pay', null, $tomKey)));
pin('no hold is queued for it and no gateway asked', [0, $calls], [$jobs($bank), $gateway->calls]);
$paid = $goods('fake');
Billing::markPaid($paid, 'ref-p');
pin('a paid order is not paid again', [409, 'conflict', 'Only a pending card order can be paid again.'], $detail($call('POST', 'account/orders/' . $paid->getId() . '/pay', null, $tomKey)));
$credits = OrderStore::create($tom, 'fake', 1_000_000, 'USD', 10, []);
pin('nor a credits order', [409, 'conflict', 'Only a pending card order can be paid again.'], $detail($call('POST', 'account/orders/' . $credits->getId() . '/pay', null, $tomKey)));

harness_section('cancel: the API and the web do the same');
$viaApi = $goods('offline');
$viaWeb = $goods('offline');
$r      = $call('POST', 'account/orders/' . $viaApi->getId() . '/cancel', null, $tomKey);
pin('the API cancels and answers the order', [200, 'cancelled', $viaApi->getId()], [$r->status(), $r->body()['data']['status'] ?? null, $r->body()['data']['id'] ?? null]);
$w = $webCancel($viaWeb);
pin('the web cancels and says so', ['cancelled', ['ok:Order ' . Receipts::number($viaWeb) . ' is cancelled'], osc_billing_orders_url()], [$fresh($viaWeb)->getStatus(), $w['messages'], $w['redirect']]);
pin('both moves are recorded as the buyer', [[['pending', 'cancelled', 'buyer', $tom]], [['pending', 'cancelled', 'buyer', $tom]]], [$history($viaApi), $history($viaWeb)]);
$cod = $goods('cod');
pin('a cash on delivery order cancels too', [200, 'cancelled'], [$call('POST', 'account/orders/' . $cod->getId() . '/cancel', null, $tomKey)->status(), $fresh($cod)->getStatus()]);

harness_section('cancel: what may not move');
$text = 'Only a pending bank transfer or cash on delivery order can be cancelled.';
$web  = 'warning:Only an unpaid bank transfer or cash on delivery order can be cancelled';
pin('twice: the API is a 409 with its text', [409, 'conflict', $text], $detail($call('POST', 'account/orders/' . $viaApi->getId() . '/cancel', null, $tomKey)));
pin('twice: the web warns', [[$web], 'cancelled'], [$webCancel($viaWeb)['messages'], $fresh($viaWeb)->getStatus()]);
$card2 = $goods('fake');
pin('a pending card order: the API is a 409', [409, 'conflict', $text, 'pending'], array_merge($detail($call('POST', 'account/orders/' . $card2->getId() . '/cancel', null, $tomKey)), [$fresh($card2)->getStatus()]));
pin('a pending card order: the web warns', [[$web], 'pending'], [$webCancel($card2)['messages'], $fresh($card2)->getStatus()]);
pin('a paid order: the API is a 409', [409, 'conflict', $text, 'paid'], array_merge($detail($call('POST', 'account/orders/' . $paid->getId() . '/cancel', null, $tomKey)), [$fresh($paid)->getStatus()]));
pin('a paid order: the web warns', [[$web], 'paid'], [$webCancel($paid)['messages'], $fresh($paid)->getStatus()]);
pin('no history entry for a refused cancel', [], $history($card2));

test_sign_in_user(null);
$_SERVER['REQUEST_METHOD'] = 'GET';
exit(harness_result());
