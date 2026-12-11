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
 * `GET guest/orders/{id}`, `POST guest/orders/{id}/pay` and `/cancel` end to end through
 * Kernel::handle(): the order key opens a guest order, and every refusal is the same 404.
 * Usage: php tests/models/api/api-guest-orders.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/pay-gateway.php';

use mindstellar\api\ratelimit\RateLimiter;
use mindstellar\api\Response;
use mindstellar\apikey\ApiKeys;
use mindstellar\apikey\KeyOwner;
use mindstellar\apikey\PageTokens;
use mindstellar\apikey\Scopes;
use mindstellar\billing\Billing;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderLink;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\model\ApiCredential;
use mindstellar\utility\SystemClock;

$admin = api_admin_boot('osc_models_api_guest_orders');
$p     = DB_TABLE_PREFIX;

seed_locale($admin);
seed_currency($admin);
foreach (['enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'billing_enabled' => '1', 'billing_currency' => 'USD', 'billing_offline_enabled' => '1', 'rewriteEnabled' => '0'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
test_record_mail();
$gateway = new TestPayGateway();
PaymentGatewayRegistry::getInstance()->register($gateway);

$tom    = seed_user($admin, 'tom', 'tom@example.test');
$keys   = new ApiKeys(new ApiCredential(), new Scopes(), new SystemClock());
$tomKey = $keys->create('key', 'tom', [Scopes::PUBLIC_READ, 'orders:read', 'orders:write'], KeyOwner::user($tom))->token();
$public = $keys->create('public', 'site', [Scopes::PUBLIC_READ], KeyOwner::admin(api_admin_seed_admin($admin, 'boss')))->token();
$page   = ['Origin' => 'http://localhost', PageTokens::HEADER => (new PageTokens())->issueGuest()->token()];

/** Counts the per-order pay bucket in memory, so its limit can be reached; the general buckets never fill. */
$counts  = [];
$limiter = static function () use (&$counts): RateLimiter {
    return new RateLimiter(static function (string $bucket, string $key) use (&$counts): int {
        return $bucket === 'api_guest_pay' ? $counts[$key] = ($counts[$key] ?? 0) + 1 : 1;
    }, new SystemClock());
};
$call = api_admin_caller(null, $limiter);

$make = static function (int $userId, string $gateway): Order {
    $o = OrderStore::create($userId, $gateway, 9_000_000, 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee', '_buyer' => ['email' => 'gail@example.test', 'name' => 'Gail', 'phone' => '']]);
    OrderLineStore::add($o->getId(), [['kind' => 'item', 'item_id' => 1, 'variant_id' => 1, 'title' => 'Tee', 'qty' => 1, 'unit' => 9_000_000, 'amount' => 9_000_000]]);

    return OrderStore::find($o->getId());
};
$status = static fn (Order $o): string => OrderStore::find($o->getId())->getStatus();
/** GET guest/orders/{id} with $key; $as is a token or a header set. */
$read = static fn (int $id, ?string $key, string|array|null $as = null): Response => $call('GET', 'guest/orders/' . $id, null, is_string($as) ? $as : null, is_array($as) ? $as : [], $key === null ? [] : ['key' => $key]);
$post = static fn (int $id, string $action, ?array $body, ?string $token = null): Response => $call('POST', 'guest/orders/' . $id . '/' . $action, $body, $token);
/** What a 404 says, so every refusal can be compared with it. */
$refusal = static fn (Response $r): array => [$r->status(), array_diff_key($r->body(), ['instance' => true])];

$guest = $make(0, 'offline');
$other = $make(0, 'offline');
$mine  = $make($tom, 'offline');
$key   = OrderLink::key($guest);

harness_section('GET guest/orders/{id}');
$ok = $read($guest->getId(), $key, $public);
pin('the key opens the order', [200, $guest->getId()], [$ok->status(), $ok->body()['data']['id'] ?? null]);
pin('it matches the schema', [], api_admin_schema_errors('OrderDocument', $ok));
pin('the answer is never stored or passed on', ['private, no-store', 'no-referrer', 'noindex'], [$ok->header('Cache-Control'), $ok->header('Referrer-Policy'), $ok->header('X-Robots-Tag')]);
pin('a guest page token opens it too', 200, $read($guest->getId(), $key, $page)->status());
$missing = $refusal($read(PHP_INT_MAX, $key, $public));
pin('a missing order is a 404', 404, $missing[0]);
pin('no key: the same 404', $missing, $refusal($read($guest->getId(), null, $public)));
pin('an empty key: the same', $missing, $refusal($read($guest->getId(), '', $public)));
pin('a bad key: the same', $missing, $refusal($read($guest->getId(), substr($key, 0, -2) . 'xx', $public)));
pin('another guest order\'s key: the same', $missing, $refusal($read($guest->getId(), OrderLink::key($other), $public)));
pin('an account order\'s id with a guest key: the same', $missing, $refusal($read($mine->getId(), $key, $public)));
pin('the owner\'s own token on the guest route for an account order: the same', $missing, $refusal($read($mine->getId(), null, $tomKey)));
pin('a signed-in user\'s token without the key: the same', $missing, $refusal($read($guest->getId(), null, $tomKey)));
pin('with it, the key opens the order as for anyone', 200, $read($guest->getId(), $key, $tomKey)->status());

harness_section('its documents carry the key');
$paid = $make(0, 'fake');
Billing::markPaid($paid, 'ext-1');
$docs = $read($paid->getId(), OrderLink::key($paid), $public)->body()['data']['documents'] ?? [];
pin('the paid order has its invoice', 1, count($docs));
parse_str((string) parse_url((string) ($docs[0]['url'] ?? ''), PHP_URL_QUERY), $q);
pin('the invoice link is the guest document page with a key that opens the order', ['guest_document', true], [$q['action'] ?? '', OrderLink::opens($paid, (string) ($q['key'] ?? ''))]);
$admin->query("UPDATE {$p}t_billing_order SET fk_i_user_id = {$tom} WHERE pk_i_id = {$paid->getId()}");
pin('once the order joins an account its key is a 404', $missing, $refusal($read($paid->getId(), OrderLink::key($paid), $public)));
pin('and the owner reads it on the account route, with no key in its links', [200, false], (static function () use ($call, $paid, $tomKey): array {
    $r = $call('GET', 'account/orders/' . $paid->getId(), null, $tomKey);

    return [$r->status(), str_contains((string) json_encode($r->body()), 'key=')];
})());

harness_section('POST guest/orders/{id}/cancel');
pin('no key: the 404, and the order stays', [$missing, 'pending'], [$refusal($post($guest->getId(), 'cancel', [])), $status($guest)]);
pin('no body: the same', [$missing, 'pending'], [$refusal($post($guest->getId(), 'cancel', null)), $status($guest)]);
pin('a bad key: the same', [$missing, 'pending'], [$refusal($post($guest->getId(), 'cancel', ['key' => OrderLink::key($other)])), $status($guest)]);
pin('the owner\'s token without the key on the guest route: the same', [$missing, 'pending'], [$refusal($post($mine->getId(), 'cancel', [], $tomKey)), $status($mine)]);
$cancelled = $post($guest->getId(), 'cancel', ['key' => $key]);
pin('the key cancels it', [200, 'cancelled', 'cancelled'], [$cancelled->status(), $cancelled->body()['data']['status'] ?? null, $status($guest)]);
pin('the answer is not stored either', 'private, no-store', $cancelled->header('Cache-Control'));
$last = (array) (OrderStore::find($guest->getId())->history());
$last = end($last);
pin('the history names the buyer', 'buyer', is_array($last) ? ($last['by'] ?? null) : null);
pin('again: 409, nothing else changes', 409, $post($guest->getId(), 'cancel', ['key' => $key])->status());

harness_section('POST guest/orders/{id}/pay');
$card   = $make(0, 'fake');
$cardKey = OrderLink::key($card);
$calls  = $gateway->calls;
pin('no key: the 404, and the gateway is not asked', [$missing, $calls], [$refusal($post($card->getId(), 'pay', [])), $gateway->calls]);
pin('a bad key: the same', [$missing, $calls], [$refusal($post($card->getId(), 'pay', ['key' => $key])), $gateway->calls]);
$paying = $post($card->getId(), 'pay', ['key' => $cardKey]);
pin('the key starts paying again', [200, $calls + 1], [$paying->status(), $gateway->calls]);
pin('it matches the schema', [], api_admin_schema_errors('OrderPlaced', $paying));
pin('a bank transfer order cannot be paid again', 409, $post($other->getId(), 'pay', ['key' => OrderLink::key($other)])->status());
for ($i = 1; $i < 20; $i++) {
    $post($card->getId(), 'pay', ['key' => $cardKey]);
}
$calls = $gateway->calls;
$full  = $post($card->getId(), 'pay', ['key' => $cardKey]);
pin('the 21st payment in an hour for the order is refused and the gateway is not asked', [429, $calls], [$full->status(), $gateway->calls]);
$card2 = $make(0, 'fake');
pin('another order has its own count', 200, $post($card2->getId(), 'pay', ['key' => OrderLink::key($card2)])->status());
$admin->query("UPDATE {$p}t_billing_order SET fk_i_user_id = {$tom} WHERE pk_i_id = {$card2->getId()}");
pin('a claimed order is a 404 on pay', $missing, $refusal($post($card2->getId(), 'pay', ['key' => OrderLink::key($card)])));
$bank = $make(0, 'offline');
$bankKey = OrderLink::key($bank);
$admin->query("UPDATE {$p}t_billing_order SET fk_i_user_id = {$tom} WHERE pk_i_id = {$bank->getId()}");
pin('and on cancel, with the key made before the claim; the order stays', [$missing, 'pending'], [$refusal($post($bank->getId(), 'cancel', ['key' => $bankKey])), $status($bank)]);

harness_section('GET site');
$site = static function (array $prefs) use ($call, $public): mixed {
    foreach ($prefs as $k => $v) {
        osc_set_preference($k, $v);
    }
    scratchdb_forget_cache();
    osc_reset_preferences();

    return $call('GET', '', null, $public)->body()['data']['guest_checkout'] ?? null;
};
$mode = osc_site_mode();
pin('guest_checkout is on in a shop with billing and the setting on', true, $site(['site_mode' => 'shop', 'billing_guest_checkout' => '1']));
pin('off with the setting off', false, $site(['billing_guest_checkout' => '0']));
pin('off on a classifieds site', false, $site(['site_mode' => 'classifieds', 'billing_guest_checkout' => '1']));
$site(['site_mode' => $mode]);

exit(harness_result());
