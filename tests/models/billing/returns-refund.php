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
 * Refunding a return: one credit note for the returned units with their tax and no delivery, the
 * return marked refunded in the note's own transaction, stock, a typed amount, gateways that pay,
 * wait, refuse or fail, returns that are not accepted, and full refunds of an order with an open return.
 *
 * Usage:  php tests/models/billing/returns-refund.php       (standalone, own scratch database)
 *         php tests/run-models.php returns-refund          (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

use mindstellar\billing\Billing;
use mindstellar\billing\CallbackResult;
use mindstellar\billing\CheckoutIntent;
use mindstellar\billing\Document;
use mindstellar\billing\DocumentStore;
use mindstellar\billing\event\DocumentComposing;
use mindstellar\billing\event\DocumentIssued;
use mindstellar\billing\event\ReturnDecided;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderStock;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PartialRefundableGateway;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnIndex;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\Returns;
use mindstellar\billing\Shipments;
use mindstellar\boot\CoreServices;
use mindstellar\currency\Money;
use mindstellar\listing\VariantStore;
use mindstellar\model\KeyValue;
use mindstellar\testgateway\TestGateway;

if (api_admin_isolated(__FILE__)) {
    return;
}

$admin = api_admin_boot('osc_models_returns_refund');
scratchdb_pin_site_mode($admin, 'shop');
$p      = DB_TABLE_PREFIX;
$locale = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Goods', null, $locale);
$sue = seed_user($admin, 'sue', 'sue@example.test');
foreach (['language' => 'en_US', 'currency' => 'USD', 'billing_currency' => 'USD', 'billing_receipt_email' => '0', ReturnPolicy::DAYS_PREF => '14'] as $k => $v) {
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

/** A gateway double that refunds parts; each test sets its answer. */
final class ReturnPayGateway implements PartialRefundableGateway
{
    /** @var callable(Order,int,string):CallbackResult|null */
    public $answer = null;

    public int $calls = 0;

    public function getId(): string
    {
        return 'returnpay';
    }

    public function getName(): string
    {
        return 'Return pay';
    }

    public function getSupportedCurrencies(): array
    {
        return ['USD'];
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function createCheckout(Order $order): CheckoutIntent
    {
        return CheckoutIntent::redirect('https://example.test/pay');
    }

    public function handleCallback(array $request): CallbackResult
    {
        return CallbackResult::ignored();
    }

    public function refund(Order $order): CallbackResult
    {
        return CallbackResult::refunded($order->getId(), 'full_' . $order->getId());
    }

    public function refundPart(Order $order, int $amount, string $key): CallbackResult
    {
        $this->calls++;

        return ($this->answer)($order, $amount, $key);
    }
}
$gw = new ReturnPayGateway();
PaymentGatewayRegistry::getInstance()->register($gw);

$m     = static fn (float $units): int => (int) round($units * 1_000_000);
$tee   = seed_item($admin, $cat, $sue, 'Tee', 10.0);
$mug   = seed_item($admin, $cat, $sue, 'Mug', 5.0);
$vTee  = VariantStore::saveDefault($tee, ['i_stock' => 100]);
$vMug  = VariantStore::saveDefault($mug, ['i_stock' => 100]);
$stock = static fn (int $variant): int => (int) $admin->query("SELECT i_stock FROM {$p}t_item_variant WHERE pk_i_id = $variant")->fetch_row()[0];

/** Three tees at 10.00, a mug at 5.00, delivery 5.00 and tax 4.00: 44.00, paid, shipped, stock taken. */
$order = static function (string $gateway = 'offline') use ($sue, $m, $tee, $mug, $vTee, $vMug): Order {
    $o = OrderStore::create($sue, $gateway, $m(44), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee × 3, Mug']);
    OrderLineStore::add($o->getId(), [
        ['kind' => 'item', 'item_id' => $tee, 'variant_id' => $vTee, 'title' => 'Tee', 'qty' => 3, 'unit' => $m(10), 'amount' => $m(30)],
        ['kind' => 'item', 'item_id' => $mug, 'variant_id' => $vMug, 'title' => 'Mug', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
        ['kind' => 'shipping', 'title' => 'Standard delivery', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
        ['kind' => 'tax', 'title' => 'VAT 10%', 'qty' => 1, 'unit' => $m(4), 'amount' => $m(4), 'meta' => ['id' => 'vat']],
    ]);
    OrderStock::take($o->getId());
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
$fresh = static fn (Order $o): Order => OrderStore::find($o->getId());
$notes = static fn (Order $o): array => array_values(array_filter(DocumentStore::forOrder($o->getId()), static fn (Document $d): bool => $d->isCreditNote()));
$ret   = static fn (Order $o, int $n = 1) => $fresh($o)->returns()[$n - 1] ?? null;
/** A shipped order whose return 1 asks for $units of each line title, accepted unless $accept is false. */
$asked = static function (array $units, string $gateway = 'offline', bool $accept = true, string $note = '') use ($order, $line, $fresh): Order {
    $o     = $order($gateway);
    $lines = [];
    foreach ($units as $title => $qty) {
        $lines[$line($o, $title)] = $qty;
    }
    seed_return($o, $lines, 'damaged', $note);
    if ($accept) {
        Returns::accept($fresh($o), 1, 7);
    }

    return $fresh($o);
};
$kv      = new KeyValue();
$refunds = 0;
osc_add_hook('billing_order_refunded', static function () use (&$refunds): void {
    $refunds++;
});
$seenAtIssue = [];
CoreServices::dispatcher()->listen(DocumentIssued::class, static function (DocumentIssued $e) use (&$seenAtIssue): void {
    if ($e->type() === Document::CREDIT_NOTE) {
        $seenAtIssue[] = (OrderStore::find($e->orderId())?->returns()[0] ?? null)?->state;
    }
});
$decided = [];
CoreServices::dispatcher()->listen(ReturnDecided::class, static function (ReturnDecided $e) use (&$decided): void {
    $decided[] = $e->state();
});

harness_section('a refund makes one credit note for the returned units with their tax, no delivery');
$a       = $asked(['Tee' => 1], 'offline', true, 'Too small');
$teeA    = $line($a, 'Tee');
$teeAt   = $stock($vTee);
$decided = [];
$r       = Returns::refund($a, 1, 0, [$teeA => 1], 'Return 1: Damaged or faulty', false, false, 7);
pin('it is refunded', CallbackResult::OUTCOME_REFUNDED, $r->getOutcome());
$n = $notes($a);
pin('one note of 10.00 × 44/40', [1, $m(11)], [count($n), $n[0]->total ?? null]);
pin('its lines are the tee and its tax, no delivery', ['item', 'tax'], array_map(static fn (array $l): string => $l['kind'], $n[0]->data['lines'] ?? []));
pin('the reason is on it', 'Return 1: Damaged or faulty', $n[0]->data['refund']['reason'] ?? null);
pin('the return is refunded and names the note', ['refunded', $n[0]->id ?? -1], [$ret($a)?->state, $ret($a)?->documentId]);
pin('the refund step names the admin', ['admin', 7], [$ret($a)?->step('refunded')['by'] ?? null, $ret($a)?->step('refunded')['id'] ?? null]);
pin('it keeps its units, reason and note', [[$teeA => 1], 'damaged', 'Too small'], [$ret($a)?->lines, $ret($a)?->reason, $ret($a)?->note]);
pin('the return was already refunded when the note was announced', ['refunded'], $seenAtIssue);
pin('the open row is gone, the done row says refunded', [null, 'refunded'], [$kv->get(ReturnIndex::OPEN_GROUP, (string) $a->getId()), $kv->get(ReturnIndex::DONE_GROUP, (string) $a->getId())['state'] ?? null]);
pin('ReturnDecided fired once', ['refunded'], $decided);
pin('restock off leaves stock as it was', $teeAt, $stock($vTee));
pin('the order stays shipped', Order::STATUS_SHIPPED, $fresh($a)->getStatus());
$again = Returns::refund($fresh($a), 1, 0, [$teeA => 1], 'x', false, false, 7);
pin('a second refund is ignored and says why', [CallbackResult::OUTCOME_IGNORED, 'This return is already refunded'], [$again->getOutcome(), $again->getMessage()]);
pin('still one note', 1, count($notes($a)));

harness_section('restock on puts the units back; a typed amount is used');
$b     = $asked(['Tee' => 2]);
$teeAt = $stock($vTee);
Returns::refund($b, 1, $m(15), [$line($b, 'Tee') => 2], 'Return 1', true, false, 7);
pin('two tees back in stock', $teeAt + 2, $stock($vTee));
pin('the note is the typed 15.00', $m(15), $notes($b)[0]->total ?? null);

harness_section('an amount above what is left is refused and the return stays accepted');
$c = $asked(['Mug' => 1]);
$r = Returns::refund($c, 1, $m(45), [$line($c, 'Mug') => 1], 'x', false, false, 7);
pin('refused, by the amount check', [CallbackResult::OUTCOME_IGNORED, 'At most ' . Money::format($m(44), 'USD') . ' is left to refund'], [$r->getOutcome(), $r->getMessage()]);
pin('no note, still accepted, still open', [0, 'accepted', 'accepted'], [count($notes($c)), $ret($c)?->state, $kv->get(ReturnIndex::OPEN_GROUP, (string) $c->getId())['state'] ?? null]);

harness_section('a return refunds only its own units');
$own  = $asked(['Tee' => 1]);
$only = 'Only the units of this return can be refunded with it';
$r    = Returns::refund($own, 1, 0, [$line($own, 'Mug') => 1], 'x', false, false, 7);
pin('a line outside the return is refused, no note, still accepted', [CallbackResult::OUTCOME_IGNORED, $only, 0, 'accepted'], [$r->getOutcome(), $r->getMessage(), count($notes($own)), $ret($own)?->state]);
$r = Returns::refund($fresh($own), 1, 0, [$line($own, 'Tee') => 2], 'x', false, false, 7);
pin('more units than returned too', [CallbackResult::OUTCOME_IGNORED, $only, 0], [$r->getOutcome(), $r->getMessage(), count($notes($own))]);
$r = Returns::refund($fresh($own), 1, 0, [], 'x', false, false, 7);
$back = DocumentStore::refundedQty($own->getId());
pin('no units takes the return\'s own: one tee with its tax', [CallbackResult::OUTCOME_REFUNDED, $m(11), 1, 0], [$r->getOutcome(), $notes($own)[0]->total ?? null, $back[$line($own, 'Tee')] ?? 0, $back[$line($own, 'Mug')] ?? 0]);

harness_section('through the test gateway the provider ref is on the note');
$t = $asked(['Tee' => 1], TestGateway::ID);
$r = Returns::refund($t, 1, 0, [$line($t, 'Tee') => 1], 'Return 1', false, true, 7);
pin('refunded', CallbackResult::OUTCOME_REFUNDED, $r->getOutcome());
check('the note carries the provider ref', str_starts_with((string) ($notes($t)[0]->data['refund']['provider_ref'] ?? ''), 'test_refund_'));
pin('and the return names it', $notes($t)[0]->id ?? -1, $ret($t)?->documentId);

harness_section('a pending answer closes the return too; a refusal or an error leaves it');
$gw->answer = static fn (Order $o, int $amount, string $key): CallbackResult => CallbackResult::refundPending($o->getId(), 'processing', 're_' . md5($key));
$pend       = $asked(['Tee' => 1], 'returnpay');
$r          = Returns::refund($pend, 1, 0, [$line($pend, 'Tee') => 1], 'x', false, true, 7);
pin('pending, refunded, with its note', [CallbackResult::OUTCOME_PENDING, 'refunded', 1], [$r->getOutcome(), $ret($pend)?->state, count($notes($pend))]);
$gw->answer = static fn (Order $o): CallbackResult => CallbackResult::ignored('card closed');
$no         = $asked(['Tee' => 1], 'returnpay');
$r          = Returns::refund($no, 1, 0, [$line($no, 'Tee') => 1], 'x', false, true, 7);
pin('a refusal is passed on, the return stays accepted, no note', ['card closed', 'accepted', 0], [$r->getMessage(), $ret($no)?->state, count($notes($no))]);
$gw->answer = static function (): CallbackResult {
    throw new RuntimeException('network down');
};
$r = Returns::refund($fresh($no), 1, 0, [$line($no, 'Tee') => 1], 'x', false, true, 7);
pin('an error too', [CallbackResult::OUTCOME_IGNORED, 'accepted', 0], [$r->getOutcome(), $ret($no)?->state, count($notes($no))]);

harness_section('the note and the state are one transaction');
$x       = $asked(['Tee' => 1]);
$beforeN = (int) $admin->query("SELECT COUNT(*) FROM {$p}t_billing_document WHERE s_type = 'credit_note'")->fetch_row()[0];
$r       = Billing::refundPart($x, 0, [$line($x, 'Tee') => 1], 'x', true, false, static function (Document $note): void {
    throw new RuntimeException('the return could not be written');
});
pin('a throw in $onNote refunds nothing', CallbackResult::OUTCOME_IGNORED, $r->getOutcome());
pin('no credit note row exists', $beforeN, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_billing_document WHERE s_type = 'credit_note'")->fetch_row()[0]);
pin('the stock and the return are as they were', [[$line($x, 'Tee') => 3, $line($x, 'Mug') => 1], 'accepted'], [OrderStock::held($fresh($x)), $ret($x)?->state]);

harness_section('a return that is not accepted moves no money');
$gw->answer = static fn (Order $o): CallbackResult => CallbackResult::refunded($o->getId(), 're_ok');
foreach (['requested', 'refused', 'withdrawn'] as $state) {
    $o = $asked(['Tee' => 1], 'returnpay', false);
    match ($state) {
        'refused'   => Returns::refuse($o, 1, 'No.', 7),
        'withdrawn' => Returns::withdraw($o, 1),
        default     => null,
    };
    $gw->calls = 0;
    $r         = Returns::refund($fresh($o), 1, 0, [$line($o, 'Tee') => 1], 'x', false, true, 7);
    pin("$state: ignored, no note, no gateway call", [CallbackResult::OUTCOME_IGNORED, 0, 0, $state], [$r->getOutcome(), count($notes($o)), $gw->calls, $ret($o)?->state]);
}
pin('an unknown return', CallbackResult::OUTCOME_IGNORED, Returns::refund($fresh($o), 5, 0, [], 'x', false, false, 7)->getOutcome());

harness_section('a full refund of an order with an open return closes it as refunded');
foreach ([true, false] as $accept) {
    $f = $asked(['Tee' => 1], 'offline', $accept);
    check('the webhook refund settles it', Billing::refund($f));
    $last = $notes($f)[count($notes($f)) - 1] ?? null;
    pin(($accept ? 'accepted' : 'requested') . ': refunded with the closing note, by the system', ['refunded', $last?->id, 'system'], [$ret($f)?->state, $ret($f)?->documentId, $ret($f)?->step('refunded')['by'] ?? null]);
    pin('and leaves the open index', null, $kv->get(ReturnIndex::OPEN_GROUP, (string) $f->getId()));
}
foreach ([true, false] as $accept) {
    $plain = $asked(['Tee' => 1], 'offline', $accept);
    Billing::refundPart($plain, $m(5.5), [], 'Delivery', false, false);
    $r    = Billing::refundPart($fresh($plain), 0, [$line($plain, 'Tee') => 3, $line($plain, 'Mug') => 1], 'The rest', false, false);
    $last = $notes($plain)[count($notes($plain)) - 1] ?? null;
    pin(($accept ? 'accepted' : 'requested') . ': a plain part refund that closes the order closes the return, by the system', [Order::STATUS_REFUNDED, 'refunded', $last?->id, 'system', null], [
        $fresh($plain)->getStatus(), $ret($plain)?->state, $ret($plain)?->documentId, $ret($plain)?->step('refunded')['by'] ?? null, $kv->get(ReturnIndex::OPEN_GROUP, (string) $plain->getId()),
    ]);
}
$cleared = $asked(['Tee' => 1], 'offline', false);
Returns::withdraw($cleared, 1);
Billing::refund($fresh($cleared));
pin('a closed return stays as it was', 'withdrawn', $ret($cleared)?->state);

harness_section('the last unit refunded through a return closes the order as before');
$refunds = 0;
$e       = $order();
Billing::refundPart($e, $m(5.5), [], 'Delivery', false, false);
Billing::refundPart($fresh($e), 0, [$line($e, 'Mug') => 1], 'Mug', false, false);
Billing::refundPart($fresh($e), 0, [$line($e, 'Tee') => 2], 'Tees', false, false);
seed_return($fresh($e), [$line($e, 'Tee') => 1], 'other', '');
Returns::accept($fresh($e), 1, 7);
$r = Returns::refund($fresh($e), 1, 0, [$line($e, 'Tee') => 1], 'Return 1', false, false, 7);
pin('refunded, the order closes, the hook ran once', [CallbackResult::OUTCOME_REFUNDED, Order::STATUS_REFUNDED, 1], [$r->getOutcome(), $fresh($e)->getStatus(), $refunds]);
pin('the notes reach the paid amount', $m(44), DocumentStore::refundedTotal($e->getId()));
pin('the return names the last note', $notes($e)[3]->id ?? -1, $ret($e)?->documentId);

harness_section('the note is stored only while the return is still accepted');
$moved = $asked(['Tee' => 1]);
$flip  = static function (DocumentComposing $e) use ($moved): void {
    if ($e->order()->getId() !== $moved->getId() || $e->type() !== Document::CREDIT_NOTE) {
        return;
    }
    OrderStore::withMeta($moved->getId(), static function (array $meta): array {
        $meta[OrderStore::RETURNS][0]['state'] = 'refused';

        return $meta;
    });
};
CoreServices::dispatcher()->listen(DocumentComposing::class, $flip);
$r = Returns::refund($fresh($moved), 1, 0, [], 'Return 1', false, false, 7);
CoreServices::dispatcher()->remove(DocumentComposing::class, $flip);
pin('a return refused between the check and the note: no note, the return stays refused', [CallbackResult::OUTCOME_IGNORED, 0, 'refused'], [$r->getOutcome(), count($notes($moved)), $ret($moved)?->state]);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
