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
 * The order.return_requested and order.return_updated webhooks: ids, state, reason and lines,
 * queued after the commit, never the e-mail, note or answer.
 * Usage: php tests/models/api/api-webhooks-returns.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/api-doubles.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\api\schema\OpenApi;
use mindstellar\api\serializer\EventData;
use mindstellar\billing\Billing;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderStore;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\Returns;
use mindstellar\billing\Shipments;
use mindstellar\container\Container;
use mindstellar\database\Db;
use mindstellar\security\AddressGuard;
use mindstellar\utility\SystemClock;
use mindstellar\webhook\Delivery;
use mindstellar\webhook\Dispatcher;
use mindstellar\webhook\Events;
use mindstellar\webhook\WebhookEndpointStore;
use mindstellar\webhook\WebhookService;
use mindstellar\webhook\WebhookServices;

$admin = api_admin_boot('osc_models_api_webhooks_returns');
scratchdb_pin_site_mode($admin, 'shop');
$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_currency($admin);
$sue = seed_user($admin, 'sue', 'sue@example.test');
foreach (['language' => 'en_US', 'currency' => 'USD', 'billing_currency' => 'USD', 'billing_receipt_email' => '0', ReturnPolicy::DAYS_PREF => '14'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
test_record_mail();

harness_reset_container();
// The reset drops the listeners the API boot added to the old container.
EventData::listen();

$m = static fn (float $units): int => (int) round($units * 1_000_000);
$order = static function () use ($sue, $m): Order {
    $o = OrderStore::create($sue, 'offline', $m(44), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee × 3, Mug', '_buyer' => ['email' => 'buyer@example.test', 'name' => 'Buyer']]);
    OrderLineStore::add($o->getId(), [
        ['kind' => 'item', 'item_id' => 1, 'title' => 'Tee', 'sku' => 'TEE-1', 'qty' => 3, 'unit' => $m(10), 'amount' => $m(30)],
        ['kind' => 'item', 'item_id' => 2, 'title' => 'Mug', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
        ['kind' => 'shipping', 'title' => 'Standard delivery', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
        ['kind' => 'tax', 'title' => 'VAT 10%', 'qty' => 1, 'unit' => $m(4), 'amount' => $m(4), 'meta' => ['id' => 'vat']],
    ]);
    Billing::markPaid($o, 'ref-' . $o->getId());
    Shipments::add($o->getId(), null, 'Post', 'T1', '');

    return OrderStore::find($o->getId());
};
$line  = static function (Order $o, string $title): int {
    foreach (OrderLineStore::itemLines($o->getId()) as $l) {
        if ($l['title'] === $title) {
            return $l['id'];
        }
    }

    return 0;
};
$fresh     = static fn (Order $o): Order => OrderStore::find($o->getId());
$jobs      = static fn (): array => osc_db_stringify_rows(osc_db_table($p . 't_job_queue')->where('s_type', Delivery::TYPE)->orderBy('pk_i_id')->get());
$clearJobs = static function () use ($admin, $p): void {
    $admin->query("DELETE FROM {$p}t_job_queue");
};
$data = static fn (array $row): array => json_decode(json_decode($row['s_payload'], true)['body'], true);

$store   = new WebhookEndpointStore();
$clock   = new SystemClock();
$manager = new WebhookService(
    $store,
    Events::fromHooks(),
    new AddressGuard(static fn (string $host): array => ['93.184.216.34'], false),
    new Dispatcher($store, Events::fromHooks(), $clock, 'osc_job_enqueue'),
    $clock
);
$clearJobs();
WebhookServices::reset();

$a    = $order();
$tee  = $line($a, 'Tee');
$mug  = $line($a, 'Mug');
$note = 'Secret note text';

harness_section('nobody subscribed');
seed_return($a, [$tee => 2], 'damaged', $note);
pin('a request queues nothing', 0, count($jobs()));
Returns::withdraw($fresh($a), 1);

harness_section('a request');
[$ep] = $manager->create('https://hooks.example/ret', ['order.return_requested', 'order.return_updated'], '', true, 1);
WebhookServices::reset();
$b = $order();
$clearJobs();
seed_return($b, [$line($b, 'Tee') => 2, $line($b, 'Mug') => 1], 'damaged', $note);
$rows = $jobs();
pin('one job', 1, count($rows));
$body = $data($rows[0]);
pin('of type order.return_requested', 'order.return_requested', $body['type'] ?? null);
$return = $fresh($b)->returns()[0];
pin('the data holds ids, state, reason, times and lines', [
    'order'  => ['id' => $b->getId(), 'number' => Receipts::number($b)],
    'return' => [
        'n'          => 1,
        'state'      => 'requested',
        'reason'     => 'damaged',
        'asked_at'   => \mindstellar\api\serializer\Format::time($return->askedAt()),
        'decided_at' => null,
        'lines'      => [
            ['line_id' => $line($b, 'Tee'), 'title' => 'Tee', 'sku' => 'TEE-1', 'qty' => 2],
            ['line_id' => $line($b, 'Mug'), 'title' => 'Mug', 'sku' => null, 'qty' => 1],
        ],
    ],
], $body['data'] ?? null);
foreach (['buyer@example.test', 'Buyer', $note] as $secret) {
    pin('"' . $secret . '" is nowhere in the job', false, str_contains((string) $rows[0]['s_payload'], $secret));
}

harness_section('decisions');
foreach ([
    'accept'   => static fn () => Returns::accept($fresh($b), 1, 7),
    'refuse'   => static fn () => Returns::refuse($fresh($b), 1, 'Secret answer text', 7),
] as $name => $move) {
    if ($name === 'refuse') {
        $b = $order();
        seed_return($b, [$line($b, 'Mug') => 1], 'other', '');
    }
    $clearJobs();
    $move();
    $rows = $jobs();
    pin("$name queues one job", 1, count($rows));
    $body = $data($rows[0]);
    $want = $name === 'accept' ? 'accepted' : 'refused';
    pin("order.return_updated, state $want, decided_at set", ['order.return_updated', $want, true], [$body['type'] ?? null, $body['data']['return']['state'] ?? null, ($body['data']['return']['decided_at'] ?? null) !== null]);
    pin('no answer in the job', false, str_contains((string) $rows[0]['s_payload'], 'Secret answer'));
}
$c = $order();
seed_return($c, [$line($c, 'Tee') => 1], 'other', '');
$clearJobs();
Returns::withdraw($fresh($c), 1);
pin('a withdrawn return is decided too', ['withdrawn'], array_map(static fn (array $r): string => $data($r)['data']['return']['state'], $jobs()));
$d = $order();
seed_return($d, [$line($d, 'Tee') => 1], 'other', '');
Returns::accept($fresh($d), 1, 7);
$clearJobs();
Returns::refund($fresh($d), 1, 0, [$line($d, 'Tee') => 1], 'Return 1', false, false, 7);
pin('a refund is decided with the state refunded', ['refunded'], array_map(static fn (array $r): string => $data($r)['data']['return']['state'], $jobs()));

harness_section('queued after the commit; a rollback sends nothing');
$e = $order();
$clearJobs();
$inside = null;
Db::transaction(static function () use ($e, $line, $jobs, &$inside): void {
    seed_return($e, [$line($e, 'Tee') => 1], 'other', '');
    $inside = count($jobs());
});
pin('nothing queued inside the transaction, one after', [0, 1], [$inside, count($jobs())]);
$f = $order();
$clearJobs();
try {
    Db::transaction(static function () use ($f, $line): void {
        seed_return($f, [$line($f, 'Tee') => 1], 'other', '');
        throw new RuntimeException('rolled back');
    });
} catch (RuntimeException) {
}
pin('a rolled-back request queues nothing', 0, count($jobs()));

harness_section('an endpoint takes only what it subscribed to');
$manager->update($ep->id(), null, ['order.return_updated'], null, null);
WebhookServices::reset();
$g = $order();
$clearJobs();
seed_return($g, [$line($g, 'Tee') => 1], 'other', '');
pin('a request is not sent to it', 0, count($jobs()));
Returns::accept($fresh($g), 1, 7);
pin('a decision is', 1, count($jobs()));
$store->delete($ep->id());

harness_section('OpenAPI');
$doc = OpenApi::core()->build();
foreach (['order.return_requested', 'order.return_updated'] as $type) {
    $ref = $doc['webhooks'][$type]['post']['requestBody']['content']['application/json']['schema']['allOf'][1]['properties']['data']['$ref'] ?? '';
    pin($type . ' is described with its schema', '#/components/schemas/WebhookOrderReturn', $ref);
}
pin('the schema holds the order and the return, no personal text', ['order', 'return'], array_keys($doc['components']['schemas']['WebhookOrderReturn']['properties'] ?? []));
pin('the return has no note or answer', [], array_values(array_intersect(['note', 'answer', 'email'], array_keys($doc['components']['schemas']['WebhookOrderReturn']['properties']['return']['properties'] ?? []))));

exit(harness_result());
