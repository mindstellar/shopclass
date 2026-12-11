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
 * Returns through the API, end to end through Kernel::handle(): `return_policy` and `returns` on an order,
 * asking and withdrawing on the account and guest routes, who may ask, the 409s and 422 pointers,
 * and the query count of a page of orders.
 * Usage: php tests/models/api/api-returns.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/mail-recorder.php';

use mindstellar\api\Response;
use mindstellar\apikey\ApiKeys;
use mindstellar\apikey\KeyOwner;
use mindstellar\apikey\Scopes;
use mindstellar\billing\Billing;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderLink;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\Returns;
use mindstellar\billing\Shipments;
use mindstellar\model\ApiCredential;
use mindstellar\testgateway\TestGateway;
use mindstellar\utility\SystemClock;

$admin = api_admin_boot('osc_models_api_returns');
scratchdb_pin_site_mode($admin, 'shop');
seed_locale($admin);
seed_currency($admin);
foreach (['enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'billing_enabled' => '1', 'billing_currency' => 'USD', 'billing_receipt_email' => '0', 'rewriteEnabled' => '0', ReturnPolicy::DAYS_PREF => '14', ReturnPolicy::NOTE_PREF => 'Post it to <b>1 Dock Rd</b>'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
test_record_mail();
Receipts::$mailer = static fn (array $params): bool => true;
require_once dirname(__DIR__, 3) . '/oc-content/plugins/test-gateway/index.php';
osc_set_preference('enabled', '1', TestGateway::PAGE, 'BOOLEAN');
osc_reset_preferences();
PaymentGatewayRegistry::getInstance()->register(new TestGateway());

$tom     = seed_user($admin, 'tom', 'tom@example.test');
$ann     = seed_user($admin, 'ann', 'ann@example.test');
$keys    = new ApiKeys(new ApiCredential(), new Scopes(), new SystemClock());
$tomKey  = $keys->create('key', 'tom', [Scopes::PUBLIC_READ, 'orders:read', 'orders:write'], KeyOwner::user($tom))->token();
$tomRead = $keys->create('key', 'tom read', [Scopes::PUBLIC_READ, 'orders:read'], KeyOwner::user($tom))->token();
$public  = $keys->create('public', 'site', [Scopes::PUBLIC_READ], KeyOwner::admin(api_admin_seed_admin($admin, 'boss')))->token();
$call    = api_admin_caller();

$m = static fn (float $units): int => (int) round($units * 1_000_000);
/** A paid, shipped order of three tees and a mug with its invoice, for $user (0 is a guest). */
$order = static function (int $user, string $gateway = 'offline') use ($m): Order {
    $o = OrderStore::create($user, $gateway, $m(44), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee × 3, Mug', '_buyer' => ['email' => 'gail@example.test', 'name' => 'Gail']]);
    OrderLineStore::add($o->getId(), [
        ['kind' => 'item', 'item_id' => 1, 'title' => 'Tee', 'qty' => 3, 'unit' => $m(10), 'amount' => $m(30)],
        ['kind' => 'item', 'item_id' => 2, 'title' => 'Mug', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
        ['kind' => 'shipping', 'title' => 'Standard delivery', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
        ['kind' => 'tax', 'title' => 'VAT 10%', 'qty' => 1, 'unit' => $m(4), 'amount' => $m(4), 'meta' => ['id' => 'vat']],
    ]);
    Billing::markPaid($o, 'ref-' . $o->getId());
    Shipments::add($o->getId(), null, 'Post', 'T1', '');

    return OrderStore::find($o->getId());
};
$line = static function (Order $o, string $title): int {
    foreach (OrderLineStore::itemLines($o->getId()) as $l) {
        if ($l['title'] === $title) {
            return $l['id'];
        }
    }

    return 0;
};
$fresh   = static fn (Order $o): Order => OrderStore::find($o->getId());
$pref    = static function (string $key, string $value): void {
    osc_set_preference($key, $value);
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$ask     = static fn (Order $o, array $body, ?string $token): Response => $call('POST', 'account/orders/' . $o->getId() . '/returns', $body, $token);
$askAs   = static fn (Order $o, array $body): Response => $call('POST', 'guest/orders/' . $o->getId() . '/returns', $body);
$refusal = static fn (Response $r): array => [$r->status(), array_diff_key($r->body(), ['instance' => true])];
$pointers = static fn (Response $r): array => [$r->status(), array_map(static fn (array $e): string => $e['pointer'] . ':' . $e['code'], (array) ($r->body()['errors'] ?? []))];

harness_section('an order says whether it may be returned');
$a   = $order($tom);
$tee = $line($a, 'Tee');
$mug = $line($a, 'Mug');
$got = $call('GET', 'account/orders/' . $a->getId(), null, $tomKey);
pin('it matches the schema', [], api_admin_schema_errors('OrderDocument', $got));
$data = $got->body()['data'] ?? [];
pin('allowed, with every shipped unit', [true, [['line_id' => $tee, 'title' => 'Tee', 'qty' => 3], ['line_id' => $mug, 'title' => 'Mug', 'qty' => 1]], []], [$data['return_policy']['allowed'] ?? null, $data['return_policy']['lines'] ?? null, $data['returns'] ?? null]);
pin('until is the end of the window', ReturnPolicy::of($fresh($a))->until(), strtotime((string) ($data['return_policy']['until'] ?? '')));
$pref(ReturnPolicy::DAYS_PREF, '0');
$off = $call('GET', 'account/orders/' . $a->getId(), null, $tomKey)->body()['data'] ?? [];
pin('with days 0: not allowed, no window, no lines, no returns', [['allowed' => false, 'until' => null, 'lines' => []], []], [$off['return_policy'] ?? null, $off['returns'] ?? null]);
pin('and asking is a 409', 409, $ask($a, ['lines' => [['line_id' => $tee, 'qty' => 1]], 'reason' => 'damaged'], $tomKey)->status());
$pref(ReturnPolicy::DAYS_PREF, '14');

harness_section('POST account/orders/{id}/returns');
$other = $order($ann);
pin('another user\'s order is a 404 and nothing is stored', [404, []], [$ask($other, ['lines' => [['line_id' => $line($other, 'Tee'), 'qty' => 1]], 'reason' => 'damaged'], $tomKey)->status(), $fresh($other)->returns()]);
$scope = $ask($a, ['lines' => [['line_id' => $tee, 'qty' => 1]], 'reason' => 'damaged'], $tomRead);
pin('orders:read cannot ask', [403, []], [$scope->status(), $fresh($a)->returns()]);
pin('no line', [422, ['/lines:minItems']], $pointers($ask($a, ['lines' => [], 'reason' => 'damaged'], $tomKey)));
pin('0 units', [422, ['/lines/0/qty:minimum']], $pointers($ask($a, ['lines' => [['line_id' => $tee, 'qty' => 0]], 'reason' => 'damaged'], $tomKey)));
pin('more units than shipped', [422, ['/lines/0/qty:maximum']], $pointers($ask($a, ['lines' => [['line_id' => $tee, 'qty' => 4]], 'reason' => 'damaged'], $tomKey)));
pin('a line of another order', [422, ['/lines/1/line_id:unknown']], $pointers($ask($a, ['lines' => [['line_id' => $tee, 'qty' => 1], ['line_id' => $line($other, 'Tee'), 'qty' => 1]], 'reason' => 'damaged'], $tomKey)));
pin('a line twice', [422, ['/lines/1/line_id:invalid']], $pointers($ask($a, ['lines' => [['line_id' => $tee, 'qty' => 1], ['line_id' => $tee, 'qty' => 1]], 'reason' => 'damaged'], $tomKey)));
pin('an unknown reason', [422, ['/reason:enum']], $pointers($ask($a, ['lines' => [['line_id' => $tee, 'qty' => 1]], 'reason' => 'bored'], $tomKey)));
pin('a 501-character note', [422, ['/note:maxLength']], $pointers($ask($a, ['lines' => [['line_id' => $tee, 'qty' => 1]], 'reason' => 'damaged', 'note' => str_repeat('a', 501)], $tomKey)));
pin('none of these stored anything', [], $fresh($a)->returns());
$asked = $ask($a, ['lines' => [['line_id' => $tee, 'qty' => 2]], 'reason' => 'damaged', 'note' => "Torn.\nBoth."], $tomKey);
pin('a good request is a 201 that matches the schema', [201, []], [$asked->status(), api_admin_schema_errors('OrderDocument', $asked)]);
$ret = $asked->body()['data']['returns'][0] ?? [];
pin('the answer holds the return', [1, 'requested', 'damaged', 'Damaged or faulty', "Torn.\nBoth.", null, [['line_id' => $tee, 'title' => 'Tee', 'qty' => 2]], null, null, true], [
    $ret['n'] ?? null, $ret['state'] ?? null, $ret['reason'] ?? null, $ret['reason_label'] ?? null, $ret['note'] ?? null, array_key_exists('answer', $ret) ? $ret['answer'] : 'x', $ret['lines'] ?? null, array_key_exists('instructions', $ret) ? $ret['instructions'] : 'x', array_key_exists('refund', $ret) ? $ret['refund'] : 'x', $ret['can_withdraw'] ?? null,
]);
pin('and no new return may be asked', false, $asked->body()['data']['return_policy']['allowed'] ?? null);
pin('it is stored', [1, 'requested', [$tee => 2]], [$fresh($a)->returns()[0]->n ?? null, $fresh($a)->returns()[0]->state ?? null, $fresh($a)->returns()[0]->lines ?? null]);
pin('a second request is a 409', [409, 1], [$ask($a, ['lines' => [['line_id' => $mug, 'qty' => 1]], 'reason' => 'other'], $tomKey)->status(), count($fresh($a)->returns())]);

harness_section('withdraw');
$withdraw = static fn (Order $o, int $n, ?string $token): Response => $call('POST', 'account/orders/' . $o->getId() . '/returns/' . $n . '/withdraw', null, $token);
pin('another user cannot withdraw it', [404, 'requested'], [$withdraw($a, 1, $keys->create('key', 'ann', [Scopes::PUBLIC_READ, 'orders:write'], KeyOwner::user($ann))->token())->status(), $fresh($a)->returns()[0]->state ?? null]);
pin('an unknown return is a 404', 404, $withdraw($a, 9, $tomKey)->status());
$back = $withdraw($a, 1, $tomKey);
pin('the owner withdraws it', [200, 'withdrawn', false, true], [$back->status(), $back->body()['data']['returns'][0]['state'] ?? null, $back->body()['data']['returns'][0]['can_withdraw'] ?? null, $back->body()['data']['return_policy']['allowed'] ?? null]);
$ask($a, ['lines' => [['line_id' => $tee, 'qty' => 1]], 'reason' => 'wrong_item'], $tomKey);
Returns::accept($fresh($a), 2, 7);
$late = $withdraw($a, 2, $tomKey);
pin('a late withdraw, after Accept, is a 409 and the return stays accepted', [409, 'accepted'], [$late->status(), $fresh($a)->returns()[1]->state ?? null]);
$accepted = $call('GET', 'account/orders/' . $a->getId(), null, $tomKey)->body()['data']['returns'][1] ?? [];
pin('an accepted return carries the shop\'s instructions as plain text', ['Post it to <b>1 Dock Rd</b>', false], [$accepted['instructions'] ?? null, $accepted['can_withdraw'] ?? null]);

harness_section('a refunded return names its credit note');
$t = $order($tom, TestGateway::ID);
seed_return($t, [$line($t, 'Mug') => 1], 'damaged', '');
Returns::accept($fresh($t), 1, 7);
Returns::refund($fresh($t), 1, 0, [$line($t, 'Mug') => 1], 'Return 1', false, true, 7);
$refunded = $call('GET', 'account/orders/' . $t->getId(), null, $tomKey);
$r        = $refunded->body()['data']['returns'][0] ?? [];
$note     = $fresh($t)->returns()[0]->documentId ?? 0;
pin('refunded, with the note\'s number, total and page', ['refunded', true, '5.50', true], [
    $r['state'] ?? null,
    ($r['refund']['number'] ?? '') !== '' && $r['refund']['number'] === ($refunded->body()['data']['documents'][1]['number'] ?? null),
    $r['refund']['amount']['amount'] ?? null,
    str_contains((string) ($r['refund']['url'] ?? ''), 'id=' . $note),
]);
pin('it matches the schema', [], api_admin_schema_errors('OrderDocument', $refunded));

harness_section('guest/orders/{id}/returns');
$g    = $order(0);
$gTee = $line($g, 'Tee');
$key  = OrderLink::key($g);
$missing = $refusal($call('GET', 'guest/orders/' . PHP_INT_MAX, null, $public, [], ['key' => $key]));
$read = $call('GET', 'guest/orders/' . $g->getId(), null, $public, [], ['key' => $key]);
pin('the guest read has return and returns', [true, []], [$read->body()['data']['return_policy']['allowed'] ?? null, $read->body()['data']['returns'] ?? null]);
$body = ['lines' => [['line_id' => $gTee, 'qty' => 1]], 'reason' => 'not_as_described'];
pin('no key: the same 404, nothing stored', [$missing, []], [$refusal($askAs($g, $body)), $fresh($g)->returns()]);
pin('a bad key: the same', [$missing, []], [$refusal($askAs($g, $body + ['key' => substr($key, 0, -2) . 'xx'])), $fresh($g)->returns()]);
pin('another order\'s key: the same', [$missing, []], [$refusal($askAs($g, $body + ['key' => OrderLink::key($order(0))])), $fresh($g)->returns()]);
pin('a signed-in user\'s token without the key: the same', [$missing, []], [$refusal($call('POST', 'guest/orders/' . $g->getId() . '/returns', $body, $tomKey)), $fresh($g)->returns()]);
$gAsk = $askAs($g, $body + ['key' => $key]);
pin('the key asks, privately', [201, [], 'private, no-store', 'no-referrer'], [$gAsk->status(), api_admin_schema_errors('OrderDocument', $gAsk), $gAsk->header('Cache-Control'), $gAsk->header('Referrer-Policy')]);
pin('the buyer step has id 0', [['requested', 'buyer', 0]], array_map(static fn (array $s): array => [$s['state'], $s['by'], $s['id']], $fresh($g)->returns()[0]->steps ?? []));
pin('a second request is a 409', 409, $askAs($g, $body + ['key' => $key])->status());
$g2 = $order(0);
pin('422 pointers come back as on the account route', [422, ['/lines/0/qty:maximum']], $pointers($askAs($g2, ['lines' => [['line_id' => $line($g2, 'Tee'), 'qty' => 9]], 'reason' => 'damaged', 'key' => OrderLink::key($g2)])));
$gWithdraw = static fn (Order $o, ?array $b): Response => $call('POST', 'guest/orders/' . $o->getId() . '/returns/1/withdraw', $b);
pin('withdraw without the key: the 404', [$missing, 'requested'], [$refusal($gWithdraw($g, [])), $fresh($g)->returns()[0]->state ?? null]);
$gBack = $gWithdraw($g, ['key' => $key]);
pin('with it: withdrawn, privately', [200, 'withdrawn', 'private, no-store'], [$gBack->status(), $gBack->body()['data']['returns'][0]['state'] ?? null, $gBack->header('Cache-Control')]);
pin('again: 409', 409, $gWithdraw($g, ['key' => $key])->status());

harness_section('returns switched off with a return open');
$still = $order($tom);
seed_return($still, [$line($still, 'Tee') => 1], 'damaged', '');
$pref(ReturnPolicy::DAYS_PREF, '0');
$open = $call('GET', 'account/orders/' . $still->getId(), null, $tomKey)->body()['data'] ?? [];
pin('the open return is still listed, with Withdraw, and no new one is allowed', [false, ['requested'], true], [$open['return_policy']['allowed'] ?? null, array_column($open['returns'] ?? [], 'state'), $open['returns'][0]['can_withdraw'] ?? null]);
pin('and the buyer can withdraw it', 200, $call('POST', 'account/orders/' . $still->getId() . '/returns/1/withdraw', [], $tomKey)->status());
$pref(ReturnPolicy::DAYS_PREF, '14');

harness_section('a page of orders costs no more queries with returns on');
for ($i = 0; $i < 23; $i++) {
    $order($tom);
}
$count = static fn (): int => harness_query_count(static fn () => $call('GET', 'account/orders', null, $tomKey, [], ['limit' => '25']));
$count();
$on = $count();
$pref(ReturnPolicy::DAYS_PREF, '0');
$count();
$offCount = $count();
$pref(ReturnPolicy::DAYS_PREF, '14');
pin('the same number of queries for 25 orders', $offCount, $on);
pin('the page holds 25 orders with their returns', 25, count(array_filter($call('GET', 'account/orders', null, $tomKey, [], ['limit' => '25'])->body()['data'] ?? [], static fn (array $o): bool => isset($o['returns']))));

exit(harness_result());
