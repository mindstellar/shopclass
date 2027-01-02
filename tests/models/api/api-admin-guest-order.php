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
 * The API order carries `buyer`: the e-mail and name the order was placed with, and whether it is a
 * guest order. A guest sees it with the order key, an account holder on their own orders.
 * Usage: php tests/models/api/api-admin-guest-order.php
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
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderLink;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\model\ApiCredential;
use mindstellar\utility\SystemClock;

$admin = api_admin_boot('osc_models_api_admin_guest_order');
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

$guest   = $make(0, 'offline');
$account = $make($tom, 'offline');
$buyer   = static fn (Response $r): mixed => $r->body()['data']['buyer'] ?? null;

pin('a guest order read with its key has the typed buyer', ['email' => 'gail@example.test', 'name' => 'Gail', 'guest' => true], $buyer($call('GET', 'guest/orders/' . $guest->getId(), null, $public, [], ['key' => OrderLink::key($guest)])));
pin('it matches the schema', [], api_admin_schema_errors('OrderDocument', $call('GET', 'guest/orders/' . $guest->getId(), null, $public, [], ['key' => OrderLink::key($guest)])));
pin('an account order has the buyer with guest false', ['email' => 'gail@example.test', 'name' => 'Gail', 'guest' => false], $buyer($call('GET', 'account/orders/' . $account->getId(), null, $tomKey)));
pin('the account list has it too', [false], array_map(static fn (array $o): bool => $o['buyer']['guest'], $call('GET', 'account/orders', null, $tomKey)->body()['data']));

exit(harness_result());
