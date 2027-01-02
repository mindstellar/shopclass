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
 * ReturnPolicy: which orders may be returned, the window from delivery or the last parcel, and the
 * units left per line once credit notes are counted.
 * Usage: php tests/unit/billing/return-policy.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

use mindstellar\billing\Billing;
use mindstellar\billing\Document;
use mindstellar\billing\DocumentStore;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderStore;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\Shipments;

$admin = api_admin_boot('osc_billing_return_policy');
scratchdb_pin_site_mode($admin, 'shop');
seed_locale($admin);
seed_currency($admin);
$sue = seed_user($admin, 'sue', 'sue@example.test');
foreach (['language' => 'en_US', 'currency' => 'USD', 'billing_currency' => 'USD', 'billing_receipt_email' => '0', 'billing_cod_enabled' => '1', ReturnPolicy::DAYS_PREF => '14'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
test_record_mail();
Receipts::$mailer = static fn (array $params): bool => true;

$m = static fn (float $units): int => (int) round($units * 1_000_000);

/** Three tees at 10.00 and a mug at 5.00 with delivery and tax: 44.00. Paid unless $paid is false. */
$order = static function (string $gateway = 'offline', bool $paid = true) use ($sue, $m): Order {
    $o = OrderStore::create($sue, $gateway, $m(44), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee × 3, Mug']);
    OrderLineStore::add($o->getId(), [
        ['kind' => 'item', 'item_id' => 1, 'title' => 'Tee', 'qty' => 3, 'unit' => $m(10), 'amount' => $m(30)],
        ['kind' => 'item', 'item_id' => 2, 'title' => 'Mug', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
        ['kind' => 'shipping', 'title' => 'Standard delivery', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
        ['kind' => 'tax', 'title' => 'VAT 10%', 'qty' => 1, 'unit' => $m(4), 'amount' => $m(4), 'meta' => ['id' => 'vat']],
    ]);
    if ($paid) {
        Billing::markPaid($o, 'ref-' . $o->getId());
    }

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
$fresh = static fn (Order $o): Order => OrderStore::find($o->getId());
/** Ship everything, then date the parcels and the delivery as given. */
$shipped = static function (Order $o, array $parcelDates = [], ?string $deliveredAt = null) use ($fresh): Order {
    Shipments::add($o->getId(), null, 'Post', 'T1', '');
    if ($deliveredAt !== null) {
        Billing::deliver($fresh($o));
    }
    OrderStore::withMeta($o->getId(), static function (array $meta) use ($parcelDates, $deliveredAt): array {
        foreach ($parcelDates as $i => $at) {
            $meta['_shipments'][$i]['at'] = $at;
        }
        if ($deliveredAt !== null) {
            $meta['_shipping']['delivered_at'] = $deliveredAt;
        }

        return $meta;
    });

    return $fresh($o);
};
$policy = static fn (Order $o, ?int $now = null): ReturnPolicy => ReturnPolicy::of($o, null, $now);
$day    = static fn (string $date): int => (int) strtotime($date);

harness_section('returns are off at 0 days, on classifieds sites, and for credit orders');
$a = $shipped($order());
check('a shipped order may be returned with 14 days', $policy($a)->allowed(), $policy($a)->why());
Preference::getInstance()->set(ReturnPolicy::DAYS_PREF, '0');
check('0 days: returns are off', !ReturnPolicy::enabled() && !$policy($a)->allowed());
pin('with nothing to return', [], $policy($a)->lines());
Preference::getInstance()->set(ReturnPolicy::DAYS_PREF, '14');
scratchdb_pin_site_mode($admin, 'classifieds');
check('a classifieds site takes no returns', !ReturnPolicy::enabled() && !$policy($a)->allowed());
scratchdb_pin_site_mode($admin, 'shop');
$credits = OrderStore::create($sue, 'offline', $m(5), 'USD', 100);
Billing::markPaid($credits);
check('a credits order cannot be returned', !$policy($fresh($credits))->allowed());

harness_section('only paid orders that shipped');
check('a pending order', !$policy($order('offline', false))->allowed());
check('a paid order not shipped', !$policy($order())->allowed());
$cod = $order('cod', false);
Shipments::add($cod->getId(), null, 'Post', 'C1', '');
pin('cash on delivery, shipped', Order::STATUS_SHIPPED, $fresh($cod)->getStatus());
check('and not collected yet cannot be returned', !$policy($fresh($cod))->allowed());
Billing::deliver($fresh($cod));
check('once delivered and collected it can', $policy($fresh($cod))->allowed(), $policy($fresh($cod))->why());
$noInvoice = OrderStore::create($sue, 'offline', $m(10), 'USD', 0, ['_kind' => Order::KIND_GOODS]);
OrderLineStore::add($noInvoice->getId(), [['kind' => 'item', 'item_id' => 1, 'title' => 'Tee', 'qty' => 1, 'unit' => $m(10), 'amount' => $m(10)]]);
OrderStore::settle($noInvoice->getId(), Order::STATUS_PAID, 'old');
$noInvoice = $shipped($noInvoice);
pin('an order with no invoice ships', Order::STATUS_SHIPPED, $noInvoice->getStatus());
check('but cannot be returned', !$policy($noInvoice)->allowed());
$refunded = $shipped($order());
Billing::refund($refunded);
check('a refunded order cannot be returned', !$policy($fresh($refunded))->allowed());

harness_section('the window runs from the last parcel of a shipped order');
$s = $order();
Shipments::add($s->getId(), [$line($s, 'Tee') => 3], 'Post', 'P1', '');
Shipments::add($s->getId(), [$line($s, 'Mug') => 1], 'Post', 'P2', '');
$s = $shipped($fresh($s), ['2026-03-01 10:00:00', '2026-03-05 18:30:00']);
pin('shipped in two parcels', Order::STATUS_SHIPPED, $s->getStatus());
pin('it ends at the end of the 14th day after the last parcel', $day('2026-03-19 23:59:59'), $policy($s)->until());
check('open on that last second', $policy($s, $day('2026-03-19 23:59:59'))->allowed());
check('closed a second later', !$policy($s, $day('2026-03-20 00:00:00'))->allowed());

harness_section('a delivered order counts from its delivery');
$d = $shipped($order(), ['2026-04-01 09:00:00'], '2026-04-03 15:00:00');
pin('delivered', Order::STATUS_DELIVERED, $d->getStatus());
pin('until the end of the 14th day after delivery', $day('2026-04-17 23:59:59'), $policy($d)->until());
check('open on the last day', $policy($d, $day('2026-04-17 08:00:00'))->allowed());
check('closed the day after', !$policy($d, $day('2026-04-18 08:00:00'))->allowed());
check('and it says why', $policy($d, $day('2026-04-18 08:00:00'))->why() !== '');

harness_section('one open return, and ten in all');
$o = $shipped($order());
seed_return($o, [$line($o, 'Tee') => 1], 'damaged', '');
check('an open return blocks another', !$policy($fresh($o))->allowed());
$ten = $shipped($order());
OrderStore::withMeta($ten->getId(), static function (array $meta): array {
    for ($n = 1; $n <= 10; $n++) {
        $meta['_returns'][] = ['n' => $n, 'state' => 'withdrawn', 'lines' => [], 'reason' => 'other', 'note' => '', 'answer' => '', 'document_id' => null, 'steps' => []];
    }

    return $meta;
});
check('an order with ten returns takes no eleventh', !$policy($fresh($ten))->allowed());
OrderStore::withMeta($ten->getId(), static function (array $meta): array {
    array_pop($meta['_returns']);

    return $meta;
});
check('with nine it takes a tenth', $policy($fresh($ten))->allowed());

harness_section('units are shipped less refunded, per line');
$u   = $shipped($order());
$tee = $line($u, 'Tee');
$mug = $line($u, 'Mug');
pin('every shipped unit', [$tee => 3, $mug => 1], $policy($u)->lines());
Billing::refundPart($u, 0, [$tee => 1, $mug => 1], 'Broken', false, false);
pin('a refunded unit is left out, a fully refunded line too', [$tee => 2], $policy($fresh($u))->lines());
$docs = DocumentStore::forOrder($u->getId());
pin('documents already loaded give the same answer', [$tee => 2], ReturnPolicy::of($fresh($u), $docs)->lines());
$stray = new Document(PHP_INT_MAX, Document::CREDIT_NOTE, 'CN-OTHER', date('Y-m-d H:i:s'), $u->getId() + 1000, $m(20), 'USD', ['lines' => [['line_id' => $tee, 'qty' => 2]]]);
pin('another order\'s credit note naming the same line id changes nothing', [$tee => 2], ReturnPolicy::of($fresh($u), array_merge($docs, [$stray]))->lines());
Billing::refundPart($fresh($u), 0, [$tee => 2], 'Rest', false, false);
check('nothing left to return', !$policy($fresh($u))->allowed() && $policy($fresh($u))->lines() === []);

exit(harness_result());
