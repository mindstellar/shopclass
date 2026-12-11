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
 * A return on the admin order page: the panel draws each state with the note and answer escaped,
 * Accept, Refuse and Refund work and are refused without a token, by GET, in demo and for a
 * moderator, the refund dialog is the part refund's fields filled for the asked units, and the
 * history lists each step with the return's credit note once.
 * Usage: php tests/unit/billing/admin-returns.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/admin-billing.php';

use mindstellar\billing\Billing;
use mindstellar\billing\CallbackResult;
use mindstellar\billing\CheckoutIntent;
use mindstellar\billing\Document;
use mindstellar\billing\DocumentStore;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PartialRefundableGateway;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\Returns;
use mindstellar\billing\Shipments;

/** A gateway that sends part refunds back and always agrees. */
final class AdminReturnGateway implements PartialRefundableGateway
{
    public int $calls = 0;

    public function getId(): string
    {
        return 'adminreturn';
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
        return CallbackResult::refunded($order->getId(), 'full');
    }

    public function refundPart(Order $order, int $amount, string $key): CallbackResult
    {
        $this->calls++;

        return CallbackResult::refunded($order->getId(), 'part_' . $key);
    }
}

$admin = admin_billing_site('osc_admin_returns', 'shop', [ReturnPolicy::DAYS_PREF => '14', 'billing_receipt_email' => '0', 'rewriteEnabled' => '0']);
$p     = DB_TABLE_PREFIX;
$tom   = seed_user($admin, 'tom', 'tom@example.test');
$moder = seed_admin($admin, 'mod', ['b_moderator' => 1]);
$ada   = (int) $admin->query("SELECT pk_i_id FROM {$p}t_admin WHERE s_username = 'ada'")->fetch_row()[0];
Receipts::$mailer = static fn (array $params): bool => true;
$gw = new AdminReturnGateway();
PaymentGatewayRegistry::getInstance()->register($gw);

$m = static fn (float $units): int => (int) round($units * 1_000_000);
/** Three tees at 10.00, a mug at 5.00, delivery 5.00, tax 4.00: 44.00, paid and shipped. */
$make = static function (string $gateway = 'offline') use ($m, $tom): Order {
    $o = OrderStore::create($tom, $gateway, $m(44), 'USD', 0, [
        '_kind'  => Order::KIND_GOODS,
        '_label' => 'Tee × 3, Mug',
        '_buyer' => ['email' => 'tom@example.test', 'name' => 'Tom', 'phone' => ''],
    ]);
    OrderLineStore::add($o->getId(), [
        ['kind' => 'item', 'item_id' => 1, 'variant_id' => 1, 'title' => 'Tee', 'sku' => 'TEE-1', 'qty' => 3, 'unit' => $m(10), 'amount' => $m(30)],
        ['kind' => 'item', 'item_id' => 2, 'variant_id' => 2, 'title' => 'Mug', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
        ['kind' => 'shipping', 'title' => 'Standard delivery', 'qty' => 1, 'unit' => $m(5), 'amount' => $m(5)],
        ['kind' => 'tax', 'title' => 'VAT 10%', 'qty' => 1, 'unit' => $m(4), 'amount' => $m(4), 'meta' => ['id' => 'vat']],
    ]);
    Billing::markPaid($o, 'ref-' . $o->getId());
    Shipments::add($o->getId(), null, 'Post', 'T1', '');

    return OrderStore::find($o->getId());
};
$tee   = static function (Order $o): int {
    foreach (OrderLineStore::itemLines($o->getId()) as $l) {
        if ($l['title'] === 'Tee') {
            return (int) $l['id'];
        }
    }

    return 0;
};
$fresh = static fn (Order $o): Order => OrderStore::find($o->getId());
$state = static fn (Order $o): ?string => $fresh($o)->returns()[0]?->state;
$notes = static fn (Order $o): array => array_values(array_filter(DocumentStore::forOrder($o->getId()), static fn (Document $d): bool => $d->isCreditNote()));
$say   = static fn (array $page): string => implode(' ', $page['messages']);
$page  = static fn (Order $o): string => drive('order', [], ['id' => $o->getId()])['html'];
$post  = static fn (string $action, Order $o, array $more = [], bool $token = true, ?string $method = null): array => drive($action, ['id' => $o->getId(), 'n' => 1] + $more, [], $token, $method);
$asked = static function (int $units = 1, string $gateway = 'offline', string $note = '') use ($make, $tee): Order {
    $o = $make($gateway);
    seed_return($o, [$tee($o) => $units], 'damaged', $note);

    return OrderStore::find($o->getId());
};

harness_section('a return that waits');
$a    = $asked(1, 'offline', '<b>chipped</b> & "rim"');
$html = $page($a);
check('the panel is there, waiting for the admin', str_contains($html, 'Return request') && str_contains($html, 'Waiting for you') && str_contains($html, 'Damaged or faulty'));
check('the buyer\'s note is escaped', str_contains($html, '&lt;b&gt;chipped&lt;/b&gt; &amp; &quot;rim&quot;') && !str_contains($html, '<b>chipped'));
check('the asked units show against what was bought', str_contains($html, '1 of 3') && str_contains($html, 'TEE-1'));
check('it offers Accept and Refuse, and no refund yet', str_contains($html, 'value="order_return_accept"') && str_contains($html, 'value="order_return_refuse"') && !str_contains($html, 'order-return-refund-dialog') && !str_contains($html, 'To refund'));
check('the Refuse answer box starts hidden and the answer is required', (bool) preg_match('#id="return-refuse-box"[^>]*\bhidden\b#', $html) && (bool) preg_match('#<textarea[^>]*name="answer"[^>]*required#', $html));
check('the panel comes before the order summary', strpos($html, 'Return request') < strpos($html, 'billing-detail-summary'));

harness_section('Accept');
$page1 = $post('order_return_accept', $a, [], false);
pin('without the CSRF token nothing moves', 'requested', $state($a));
$page1 = $post('order_return_accept', $a, [], true, 'GET');
pin('by GET nothing moves', 'requested', $state($a));
test_sign_in_admin($moder, true);
$post('order_return_accept', $a);
pin('a moderator cannot accept', 'requested', $state($a));
test_sign_in_admin($ada);
$page1 = $post('order_return_accept', $a);
pin('the admin accepts', ['accepted', 'admin', $ada, true], [$state($a), $fresh($a)->returns()[0]->step('accepted')['by'], $fresh($a)->returns()[0]->step('accepted')['id'], str_contains($say($page1), 'is accepted')]);
$page1 = $post('order_return_accept', $a);
check('a second Accept says it was answered and changes nothing', str_contains($say($page1), 'warning:') && $state($a) === 'accepted', $say($page1));

harness_section('an accepted return');
$html = $page($a);
check('the panel says Accepted and lists what the refund would be', str_contains($html, 'Accepted') && str_contains($html, 'return-money') && str_contains($html, 'To refund'));
$money = preg_match('#<dl class="return-money">(.*?)</dl>#s', $html, $found) ? $found[1] : '';
check('it is the units with their tax: 10.00 and 1.00 tax, delivery shown struck out', str_contains($money, '1 × Tee') && str_contains($money, '11.00') && str_contains($money, 'VAT 10%') && str_contains($money, 'Delivery, not refunded') && str_contains($money, 'is-off'), $money);
check('the total is the composer\'s 11.00', (bool) preg_match('#is-total">To refund</dt><dd class="is-total">[^<]*11\.00#', $money), $money);
check('Refund and Refuse are both offered', str_contains($html, 'data-osc-dialog-open="#order-return-refund-dialog"') && str_contains($html, 'data-osc-toggle="#return-refuse-box"') && !str_contains($html, 'value="order_return_accept"'));
$dialogOf = static fn (string $html): string => preg_match('#<dialog id="order-return-refund-dialog".*?</dialog>#s', $html, $found) ? $found[0] : '';
$dialog   = $dialogOf($html);
check('the return refund dialog was found', $dialog !== '');
check('the dialog is there with the return\'s number', str_contains($dialog, 'value="order_return_refund"') && (bool) preg_match('#name="n"\s+value="1"#', $dialog));
check('the amount is filled with 11.00 and the tee units with 1', (bool) preg_match('#id="return-refund-amount"[^>]*value="11\.00"#', $dialog) && (bool) preg_match('#id="return-refund-qty-' . $tee($a) . '"[^>]*value="1"#', $dialog), $dialog);
check('changing a unit count clears the amount', str_contains($dialog, 'data-osc-clears="#return-refund-amount"'));
check('the reason names the return', str_contains($dialog, 'value="Return 1: Damaged or faulty"'));
check('"put back in stock" is not ticked', (bool) preg_match('#<input[^>]*id="return-refund-restock"#', $dialog) && !preg_match('#<input[^>]*id="return-refund-restock"[^>]*checked#', $dialog), $dialog);
check('a bank transfer order has no "send through" box, and says nothing is sent', !str_contains($dialog, 'return-refund-via') && str_contains($dialog, 'Nothing is sent to the payment provider'));
check('the part refund dialog keeps its own ids and an empty amount', str_contains($html, 'id="refund-part-amount"') && !preg_match('#id="refund-part-amount"[^>]*value="[^"]+"#', $html) && !preg_match('#id="refund-part-qty-' . $tee($a) . '"[^>]*value="1"#', $html));

harness_section('the part refund dialog\'s restock default is as before');
$unshipped = OrderStore::create($tom, 'offline', $m(10), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee', '_buyer' => ['email' => 'tom@example.test', 'name' => 'Tom', 'phone' => '']]);
OrderLineStore::add($unshipped->getId(), [['kind' => 'item', 'item_id' => 1, 'variant_id' => 1, 'title' => 'Tee', 'qty' => 1, 'unit' => $m(10), 'amount' => $m(10)]]);
Billing::markPaid($unshipped, 'ref-u');
$unHtml = $page($unshipped);
check('an order with nothing shipped has restock ticked in the part dialog', (bool) preg_match('#<input[^>]*id="refund-part-restock"[^>]*checked#', $unHtml));
check('and no return dialog', !str_contains($unHtml, 'order-return-refund-dialog') && !str_contains($unHtml, 'Return request'));

harness_section('a gateway order');
$g     = $asked(1, 'adminreturn');
$post('order_return_accept', $g);
$gDialog = $dialogOf($page($g));
check('the "send the money back through" box is there, ticked', (bool) preg_match('#<input[^>]*id="return-refund-via"[^>]*checked#', $gDialog) && str_contains($gDialog, 'Send the money back through Return pay'));

harness_section('Refuse');
$r = $asked(1, 'offline', 'note');
$page1 = $post('order_return_refuse', $r, ['answer' => 'No thanks'], false);
pin('without the token nothing moves, though the answer is good', 'requested', $state($r));
$page1 = $post('order_return_refuse', $r, ['answer' => 'No thanks'], true, 'GET');
pin('by GET nothing moves', 'requested', $state($r));
test_sign_in_admin($moder, true);
$post('order_return_refuse', $r, ['answer' => 'No thanks']);
pin('a moderator cannot refuse', 'requested', $state($r));
test_sign_in_admin($ada);
$page1 = $post('order_return_refuse', $r, ['answer' => '   ']);
pin('with no answer the return stays and the page says why', ['requested', true], [$state($r), str_contains($say($page1), 'Write an answer for the buyer')]);
$page1 = $post('order_return_refuse', $r, ['answer' => 'Sold as seconds.']);
pin('with an answer it is refused, by the admin, and it is kept', ['refused', 'Sold as seconds.', 'admin'], [$state($r), $fresh($r)->returns()[0]->answer, $fresh($r)->returns()[0]->step('refused')['by']]);
$html = $page($r);
check('the panel shows Refused and the answer', str_contains($html, 'Refused') && str_contains($html, 'Your answer') && str_contains($html, 'Sold as seconds.'));
$markup = $asked(1);
Returns::refuse($markup, 1, '<i>Sold</i> & "so"', $ada);
$html = $page($markup);
check('an answer with markup is escaped', str_contains($html, '&lt;i&gt;Sold&lt;/i&gt; &amp; &quot;so&quot;') && !str_contains($html, '<i>Sold</i>'));
check('a closed return offers nothing to press', !str_contains($html, 'value="order_return_refuse"') && !str_contains($html, 'order-return-refund-dialog'));
check('a closed return panel follows the order summary', strpos($html, 'Return request') > strpos($html, 'billing-detail-summary'));
$acc = $asked(1);
$post('order_return_accept', $acc);
$page1 = $post('order_return_refuse', $acc, ['answer' => 'The goods never came back']);
pin('an accepted return can be refused too', ['refused', 0], [$state($acc), count($notes($acc))]);

harness_section('Refund');
$f = $asked(1, 'offline');
$post('order_return_accept', $f);
$fid = $tee($f);
$fields = ['amount' => '11.00', 'qty' => [$fid => '1'], 'reason' => 'Return 1: Damaged or faulty'];
$post('order_return_refund', $f, $fields, false);
pin('without the token no note is made', [0, 'accepted'], [count($notes($f)), $state($f)]);
$post('order_return_refund', $f, $fields, true, 'GET');
pin('by GET no note is made', [0, 'accepted'], [count($notes($f)), $state($f)]);
test_sign_in_admin($moder, true);
$post('order_return_refund', $f, $fields);
pin('a moderator cannot refund', [0, 'accepted'], [count($notes($f)), $state($f)]);
test_sign_in_admin($ada);
$page1 = $post('order_return_refund', $f, $fields);
$n     = $notes($f);
pin('the admin refunds: one credit note of 11.00, the return refunded and naming it', [1, $m(11), 'refunded', $n[0]->id ?? 0], [count($n), $n[0]->total ?? 0, $state($f), $fresh($f)->returns()[0]->documentId]);
check('the page says so', str_contains($say($page1), 'Return 1 of order #' . $f->getId() . ' is refunded'), $say($page1));
$html = $page($f);
check('it shows Refunded with the credit note linked', str_contains($html, 'Refunded') && str_contains($html, 'Credit note') && str_contains($html, DocumentStore::forOrder($f->getId())[1]->number ?? $n[0]->number));
check('the order is partly refunded and open for no more of this return', !str_contains($html, 'order-return-refund-dialog'));
$page1 = $post('order_return_refund', $f, $fields);
pin('a second Refund post says it is already refunded and makes no second note', [1, true], [count($notes($f)), str_contains($say($page1), 'already refunded')]);

harness_section('a refund on a gateway order goes through the gateway');
$gw->calls = 0;
$gr = $asked(1, 'adminreturn');
$post('order_return_accept', $gr);
$post('order_return_refund', $gr, ['amount' => '11.00', 'qty' => [$tee($gr) => '1'], 'reason' => 'Return 1: x', 'via' => '1']);
pin('the gateway was asked once and the return is refunded', [1, 'refunded'], [$gw->calls, $state($gr)]);

harness_section('the typed amount and units are used');
$t = $asked(2);
$post('order_return_accept', $t);
$page1 = $post('order_return_refund', $t, ['amount' => '12.50', 'qty' => [$tee($t) => '2'], 'reason' => 'x']);
$n = $notes($t);
pin('a typed amount makes the note', [1, $m(12.5)], [count($n), $n[0]->total ?? 0]);
$bad = $asked(1);
$post('order_return_accept', $bad);
$page1 = $post('order_return_refund', $bad, ['amount' => '999.00', 'qty' => [$tee($bad) => '1'], 'reason' => 'x']);
pin('an amount above what is left is refused and the return stays accepted', [0, 'accepted', true], [count($notes($bad)), $state($bad), str_contains($say($page1), 'The refund was not made')]);
$page1 = $post('order_return_refund', $bad, ['amount' => 'abc', 'qty' => [$tee($bad) => '1']]);
pin('a word for an amount is refused', [0, 'accepted'], [count($notes($bad)), $state($bad)]);
$post('order_return_refund', $bad, ['qty' => [$tee($bad) => '1'], 'reason' => 'x']);
pin('an empty amount takes the units\' value', [1, $m(11)], [count($notes($bad)), $notes($bad)[0]->total ?? 0]);

harness_section('restock');
$stockOrder = $asked(1);
$post('order_return_accept', $stockOrder);
$page1 = $post('order_return_refund', $stockOrder, ['amount' => '11.00', 'qty' => [$tee($stockOrder) => '1'], 'reason' => 'x']);
pin('the post with restock unticked records nothing put back', [], $notes($stockOrder)[0]->data['refund']['restocked'] ?? null);

harness_section('history');
$html = $page($f);
$hist = preg_match('#<h3>History.*?(<table.*?</table>)#s', $html, $found) ? $found[1] : '';
check('it lists asked, accepted and refunded', str_contains($hist, 'Return 1 asked: 1 × Tee') && str_contains($hist, 'Return 1 accepted') && str_contains($hist, 'Return 1 refunded: 11.00 USD'), $hist);
$num = $notes($f)[0]->number;
pin('the return\'s credit note is named once in History, not again as a plain refund line', 1, substr_count($hist, $num));
check('who did each step is named', str_contains($hist, 'The buyer') && str_contains($hist, 'Ada'));
$html = $page($r);
check('a refused return\'s history says refused', str_contains($html, 'Return 1 refused'));
$plain = $make();
$post('order_refund_part', $plain, ['amount' => '3.00', 'reason' => 'goodwill']);
check('a plain part refund still lists as "Refunded"', str_contains($page($plain), 'Refunded 3.00 USD'));

harness_section('an order that is gone');
$page1 = drive('order_return_accept', ['id' => 999999, 'n' => 1]);
check('a missing order is told so', str_contains($say($page1), 'no longer exists'));

harness_section('a refund preview that cannot be drawn');
$broken = $asked(1);
$post('order_return_accept', $broken);
$throw = static function (\mindstellar\billing\event\DocumentComposing $e): void {
    throw new RuntimeException('plugin bug');
};
\mindstellar\boot\CoreServices::dispatcher()->listen(\mindstellar\billing\event\DocumentComposing::class, $throw);
$html = $page($broken);
\mindstellar\boot\CoreServices::dispatcher()->remove(\mindstellar\billing\event\DocumentComposing::class, $throw);
check('the panel says the preview is unavailable, with no amount and no Refund', str_contains($html, 'The refund preview is unavailable') && !str_contains($html, 'return-money') && !str_contains($html, 'order-return-refund-dialog'));

harness_section('demo');
$d = $asked(1);
$dp = $make();
define('DEMO', true);
$page1 = $post('order_return_accept', $d);
pin('a demo site refuses Accept', ['requested', true], [$state($d), str_contains($say($page1), \mindstellar\security\Demo::message())]);
$page1 = $post('order_refund_part', $dp, ['amount' => '3.00', 'reason' => 'goodwill']);
pin('and a plain part refund', [0, true], [count($notes($dp)), str_contains($say($page1), \mindstellar\security\Demo::message())]);

exit(harness_result());
