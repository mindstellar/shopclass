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
 * Who may see an order and act on it, through every door: the rule itself, the API order routes,
 * the receipt and document pages and the web cancel. An admin sees, the owner sees and acts, and
 * nobody else does; an order with user 0 never belongs to a signed-out visitor or a guest token.
 * Usage: php tests/unit/billing/order-access.php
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
use mindstellar\billing\Document;
use mindstellar\billing\DocumentPage;
use mindstellar\billing\DocumentStore;
use mindstellar\billing\Order;
use mindstellar\billing\OrderAccess;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Receipts;

$admin = api_admin_boot('osc_billing_order_access');
test_record_mail();
$p = DB_TABLE_PREFIX;

seed_locale($admin);
seed_currency($admin);
foreach (['enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'billing_enabled' => '1', 'billing_currency' => 'USD', 'rewriteEnabled' => '0', 'billing_offline_enabled' => '1'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();

$gateway = new TestPayGateway();
PaymentGatewayRegistry::getInstance()->register($gateway);

$tom = seed_user($admin, 'tom', 'tom@example.test');
$ann = seed_user($admin, 'ann', 'ann@example.test');

$keys   = new ApiKeys(new \mindstellar\model\ApiCredential(), new Scopes(), new \mindstellar\utility\SystemClock());
$key    = static fn (int $user): string => $keys->create('key', 'k' . $user, ['orders:write'], KeyOwner::user($user))->token();
$tomKey = $key($tom);
$annKey = $key($ann);
$call   = api_admin_caller();
$guest  = ['Origin' => 'http://localhost', 'X-Shopclass-Token' => (new \mindstellar\apikey\PageTokens())->issueGuest()->token()];

$goods  = static fn (int $userId, string $gw): Order => OrderStore::create($userId, $gw, 9_000_000, 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee', '_buyer' => ['email' => 'gail@example.test', 'name' => 'Gail', 'phone' => '']]);
$paid   = static function (int $userId) use ($goods): Order {
    $o = $goods($userId, 'offline');
    Billing::markPaid($o, 'ref-' . $o->getId());

    return OrderStore::find($o->getId());
};
$status = static fn (Order $o): string => OrderStore::find($o->getId())->getStatus();

harness_section('the rule');
$mine  = $goods($tom, 'offline');
$guest0 = $goods(0, 'offline');
$rule  = static function (Order $o, int $userId, bool $isAdmin): array {
    $a = OrderAccess::of($o, $userId, $isAdmin);

    return [$a->canView(), $a->canAct()];
};
pin('an account order: the owner sees and acts', [true, true], $rule($mine, $tom, false));
pin('an account order: an admin sees and does not act', [true, false], $rule($mine, 0, true));
pin('an account order: another user neither', [false, false], $rule($mine, $ann, false));
pin('an account order: nobody neither', [false, false], $rule($mine, 0, false));
pin('a user-0 order: an admin sees and does not act', [true, false], $rule($guest0, 0, true));
pin('a user-0 order: a signed-out visitor (user 0) neither sees nor acts', [false, false], $rule($guest0, 0, false));
pin('a user-0 order: a signed-in user neither', [false, false], $rule($guest0, $tom, false));
pin('a negative id is nobody too', [false, false], $rule($guest0, -1, false));

harness_section('listing and counting by user 0');
$before = (int) $admin->query("SELECT COUNT(*) FROM {$p}t_billing_order WHERE fk_i_user_id = 0")->fetch_row()[0];
pin('user-0 orders are in the table', true, $before >= 1);
pin('forUser(0) lists none of them', [], OrderStore::forUser(0));
pin('nor from an id', [], OrderStore::forUser(0, 25, 0, PHP_INT_MAX));
pin('countForUser(0) counts none', 0, OrderStore::countForUser(0, Order::STATUSES));
pin('the owner still lists their own', [$mine->getId()], array_map(static fn (Order $o): int => $o->getId(), OrderStore::forUser($tom)));
pin('GET account/orders lists only the caller\'s', [$mine->getId()], array_column($call('GET', 'account/orders', null, $tomKey)->body()['data'], 'id'));

harness_section('the API order routes');
$cardMine = $goods($tom, 'fake');
$card0    = $goods(0, 'fake');
$bank0    = $goods(0, 'offline');
$code     = static fn (string $method, string $path, ?string $token, array $headers = []): string => api_admin_code($call($method, $path, null, $token, $headers));
pin('GET: the owner reads their order', 200, $call('GET', 'account/orders/' . $cardMine->getId(), null, $tomKey)->status());
pin('GET: another user gets a 404', '404 not_found', $code('GET', 'account/orders/' . $cardMine->getId(), $annKey));
pin('GET: nobody is refused', '401 unauthorized', $code('GET', 'account/orders/' . $cardMine->getId(), null));
foreach (['GET' => '', 'POST' => '/pay'] as $method => $tail) {
    pin($method . ' account/orders/{id}' . $tail . ' on a user-0 order: a user gets a 404', '404 not_found', $code($method, 'account/orders/' . $card0->getId() . $tail, $tomKey));
    pin('... nobody is refused', '401 unauthorized', $code($method, 'account/orders/' . $card0->getId() . $tail, null));
    pin('... a guest page token is refused', true, $call($method, 'account/orders/' . $card0->getId() . $tail, null, null, $guest)->status() >= 400);
}
$calls = $gateway->calls;
pin('pay: another user gets a 404 and the gateway is not asked', ['404 not_found', $calls], [$code('POST', 'account/orders/' . $cardMine->getId() . '/pay', $annKey), $gateway->calls]);
pin('pay: the owner pays again', [200, $calls + 1], [$call('POST', 'account/orders/' . $cardMine->getId() . '/pay', null, $tomKey)->status(), $gateway->calls]);
pin('cancel on a user-0 order: a user gets a 404', ['404 not_found', 'pending'], [$code('POST', 'account/orders/' . $bank0->getId() . '/cancel', $tomKey), $status($bank0)]);
pin('... nobody is refused', ['401 unauthorized', 'pending'], [$code('POST', 'account/orders/' . $bank0->getId() . '/cancel', null), $status($bank0)]);
pin('... a guest page token is refused', [true, 'pending'], [$call('POST', 'account/orders/' . $bank0->getId() . '/cancel', null, null, $guest)->status() >= 400, $status($bank0)]);
pin('cancel: another user gets a 404', ['404 not_found', 'pending'], [$code('POST', 'account/orders/' . $mine->getId() . '/cancel', $annKey), $status($mine)]);

/** Run one buyer page of CWebBilling as $userId (0: signed out). */
$web = static function (int $userId, string $action, int $id, bool $post = false): array {
    test_sign_in_user($userId > 0 ? User::getInstance()->findByPrimaryKey($userId) : null);
    $_GET  = ['page' => 'billing', 'action' => $action, 'id' => (string) $id];
    $_POST = $post ? ['id' => (string) $id] + test_csrf_fields() : [];
    $_REQUEST = $_POST + $_GET;
    $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
    Params::init();

    return test_request(static function (): void {
        $page = new class () extends CWebBilling {
            use StopsAtRedirect;
        };
        $page->doModel();
    }, 'pubMessages');
};
$shown = static fn (array $r): string => $r['redirect'] === '' ? 'shown' : ($r['redirect'] === '404' ? '404' : ($r['redirect'] === osc_user_login_url() ? 'login' : $r['redirect']));

harness_section('the receipt page');
$paidMine = $paid($tom);
$paid0    = $paid(0);
pin('the owner opens their receipt', 'shown', $shown($web($tom, 'receipt', $paidMine->getId())));
pin('another user gets a 404', '404', $shown($web($ann, 'receipt', $paidMine->getId())));
pin('nobody goes to sign in', 'login', $shown($web(0, 'receipt', $paidMine->getId())));
pin('a user-0 order: a user gets a 404', '404', $shown($web($tom, 'receipt', $paid0->getId())));
pin('a user-0 order: nobody goes to sign in', 'login', $shown($web(0, 'receipt', $paid0->getId())));
pin('the rule: a signed-out visitor never opens a user-0 receipt', false, Receipts::canView($paid0, 0, false));
pin('the rule: an admin opens both', [true, true], [Receipts::canView($paidMine, 0, true), Receipts::canView($paid0, 0, true)]);
pin('the rule: no receipt for an unpaid order, even for an admin', false, Receipts::canView($mine, 0, true));

harness_section('the document page');
$doc = static fn (Order $o): Document => DocumentStore::insert(Document::INVOICE, $o, 9_000_000, ['order' => ['id' => $o->getId()], 'lines' => [], 'totals' => ['total' => 9_000_000, 'total_text' => '$9.00']], date('Y-m-d H:i:s'));
$docMine = $doc($paidMine);
$doc0    = $doc($paid0);
pin('the owner opens their invoice', 'shown', $shown($web($tom, 'document', $docMine->id)));
pin('another user gets a 404', '404', $shown($web($ann, 'document', $docMine->id)));
pin('nobody goes to sign in', 'login', $shown($web(0, 'document', $docMine->id)));
pin('a user-0 order\'s invoice: a user gets a 404', '404', $shown($web($tom, 'document', $doc0->id)));
pin('the rule: a signed-out visitor never opens a user-0 order\'s invoice', false, DocumentPage::canView($doc0, 0, false));
pin('the rule: an admin opens both', [true, true], [DocumentPage::canView($docMine, 0, true), DocumentPage::canView($doc0, 0, true)]);

harness_section('the web cancel');
$r = $web($ann, 'cancel', $mine->getId(), true);
pin('another user cannot cancel it', ['pending', 'error:That order no longer exists'], [$status($mine), $r['messages'][0] ?? '']);
$r = $web($tom, 'cancel', $bank0->getId(), true);
pin('a user cannot cancel a user-0 order', ['pending', 'error:That order no longer exists'], [$status($bank0), $r['messages'][0] ?? '']);
$r = $web(0, 'cancel', $bank0->getId(), true);
pin('nobody goes to sign in and nothing changes', ['login', 'pending'], [$shown($r), $status($bank0)]);
$r = $web($tom, 'cancel', $mine->getId(), true);
pin('the owner cancels', ['cancelled', 'ok:Order ' . Receipts::number($mine) . ' is cancelled'], [$status($mine), $r['messages'][0] ?? '']);

test_sign_in_user(null);
$_SERVER['REQUEST_METHOD'] = 'GET';
exit(harness_result());
