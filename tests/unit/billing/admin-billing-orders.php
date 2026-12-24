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
 * The admin order screen for goods orders: it lists lines, address and buyer, shows the
 * oversold pill with the short lines, and ships, delivers and cancels. Each post checks
 * the CSRF token before it touches an order and refuses the wrong status; a tracking link has to be https; the
 * "To ship" list shows paid goods orders only; titles are escaped on the page.
 * Usage: php tests/unit/billing/admin-billing-orders.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/admin-billing.php';

use mindstellar\billing\Billing;
use mindstellar\billing\Fulfilment;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderStore;

$admin = admin_billing_site('osc_admin_billing_orders', 'shop');
$p     = DB_TABLE_PREFIX;
$tom   = seed_user($admin, 'tom', 'tom@example.test');

$m       = static fn (float $units): int => (int) round($units * 1000000);
$address = ['name' => 'Tom', 'phone' => '5550100', 'line1' => '1 Main St', 'line2' => '', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US'];
$make    = static function (string $gateway = 'offline', string $title = 'Tee') use ($m, $tom, $address): Order {
    $order = OrderStore::create($tom, $gateway, $m(1447), 'USD', 0, [
        '_kind'     => Order::KIND_GOODS,
        '_label'    => $title . ' × 2',
        '_address'  => $address,
        '_shipping' => ['method' => 'standard', 'label' => 'Standard delivery'],
        '_buyer'    => ['email' => 'tom@example.test', 'name' => 'Tom', 'phone' => '5550100'],
    ]);
    OrderLineStore::add($order->getId(), [
        ['kind' => 'item', 'item_id' => 1, 'variant_id' => 1, 'title' => $title, 'options' => ['Size' => 'M'], 'sku' => 'TEE-M', 'qty' => 2, 'unit' => $m(699), 'amount' => $m(1398)],
        ['kind' => 'shipping', 'title' => 'Standard delivery', 'amount' => $m(49)],
    ]);

    return $order;
};
$status = static fn (int $id): string => OrderStore::find($id)->getStatus();

harness_section('the order page');
$order = $make('offline', 'Tee <script>x</script>');
$id    = $order->getId();
$page  = drive('order', [], ['id' => $id]);
$html  = $page['html'];
foreach (['TEE-M', 'Size: M', 'Standard delivery', '1 Main St', 'Austin', 'tom@example.test', '5550100'] as $word) {
    check("shows $word", str_contains($html, $word));
}
check('a seller title is escaped', str_contains($html, 'Tee &lt;script&gt;x&lt;/script&gt;') && !str_contains($html, '<script>x'));
check('a pending goods order offers mark paid and cancel, not shipping', str_contains($html, 'value="order_paid"') && str_contains($html, 'order-cancel-dialog') && str_contains($html, 'order_cancel') && !str_contains($html, 'value="order_ship"'));
check('no credit ledger for goods', !str_contains($html, 'Credit movements'));
check('no oversold pill yet', !str_contains($html, 'Oversold'));
$taxed = $make('offline');
OrderLineStore::add($taxed->getId(), [['kind' => 'tax', 'title' => 'CGST 9%', 'unit' => $m(82.22), 'amount' => 0, 'meta' => ['included' => true]]]);
check('an included tax line shows its tax, marked included', str_contains(drive('order', [], ['id' => $taxed->getId()])['html'], '82.22') && str_contains(drive('order', [], ['id' => $taxed->getId()])['html'], '(included)'));

harness_section('cancel');
$page = drive('order_cancel', ['id' => $id]);
pin('cancels the pending order', ['cancelled', true], [$status($id), str_contains(implode(' ', $page['messages']), 'is cancelled')]);
$page = drive('order_cancel', ['id' => $id]);
pin('not twice', ['cancelled', true], [$status($id), str_contains(implode(' ', $page['messages']), 'warning:')]);
pin('a missing order is not found', true, str_contains(implode(' ', drive('order_cancel', ['id' => 999999])['messages']), 'no longer exists'));
$cr = OrderStore::create($tom, 'offline', $m(1), 'USD', 5);
$page = drive('order', [], ['id' => $cr->getId()]);
check('a pending credits order offers cancel too', str_contains($page['html'], 'order-cancel-dialog') && !str_contains($page['html'], 'Stock held'));
$page = drive('order_cancel', ['id' => $cr->getId()]);
pin('and it cancels', ['cancelled', true], [$status($cr->getId()), str_contains(implode(' ', $page['messages']), 'is cancelled')]);

$lo   = OrderStore::create($tom, 'offline', $m(3), 'USD', 0, ['_kind' => Order::KIND_LISTING, '_label' => 'Listing fee']);
$page = drive('order', [], ['id' => $lo->getId()]);
check('a pending listing-fee order offers cancel', str_contains($page['html'], 'order-cancel-dialog') && str_contains($page['html'], 'order_cancel'));
$page = drive('order_cancel', ['id' => $lo->getId()]);
pin('and it cancels', ['cancelled', true], [$status($lo->getId()), str_contains(implode(' ', $page['messages']), 'is cancelled')]);

harness_section('an order that cost 0');
$free = $make(Order::NO_PAYMENT);
$admin->query('UPDATE ' . DB_TABLE_PREFIX . 't_billing_order SET i_amount = 0 WHERE pk_i_id = ' . $free->getId());
$free = OrderStore::find($free->getId());
Billing::markPaid($free);
$page = drive('order', [], ['id' => $free->getId()])['html'];
check('says no payment was needed, with no reference or plugin warning', str_contains($page, 'No payment needed') && !str_contains($page, 'None yet') && !str_contains($page, 'plugin not active') && !str_contains($page, 'payment plugin is not'));
check('offers shipping and cancelling, not a refund', str_contains($page, 'value="order_shipment"') && str_contains($page, 'Cancel order #' . $free->getId() . '?') && !str_contains($page, 'Record a refund'));
check('the button and the dialog say Cancel order', preg_match('/<button[^>]*data-osc-dialog-open="#order-refund-dialog"[^>]*>\s*Cancel order\s*<\/button>/', $page) === 1 && preg_match('/id="order-refund-dialog".*>\s*Cancel order\s*<\/button>/s', $page) === 1);
$page = drive('', [], ['gateway' => Order::NO_PAYMENT])['html'];
check('the orders list names and filters it', substr_count($page, 'No payment needed') >= 2 && preg_match('/<option value="none"[^>]*selected/', $page) === 1);
$done = drive('order_refund', ['id' => $free->getId()]);
pin('cancelling closes it and says so', ['refunded', true], [$status($free->getId()), str_contains(implode(' ', $done['messages']), 'is cancelled')]);
$page = drive('order', [], ['id' => $free->getId()])['html'];
check('its page and history say Cancelled, never Refunded', str_contains($page, 'Paid to Cancelled') && !str_contains($page, 'Refunded'));
$page = drive('', [], ['gateway' => Order::NO_PAYMENT])['html'];
check('so does its row in the list', preg_match('/<tbody.*Cancelled.*<\/tbody>/s', $page) === 1 && preg_match('/<tbody.*Refunded.*<\/tbody>/s', $page) === 0);

harness_section('ship');
$paid = $make('offline');
$pid  = $paid->getId();
$page = drive('order_ship', ['id' => $pid, 'carrier' => 'DHL']);
pin('a pending order cannot ship', ['pending', true], [$status($pid), str_contains(implode(' ', $page['messages']), 'Only a paid order')]);
Billing::markPaid(OrderStore::find($pid), null);
$page = drive('order', [], ['id' => $pid]);
check('a paid goods order offers shipping with the three fields', str_contains($page['html'], 'value="order_shipment"') && str_contains($page['html'], 'name="carrier"') && str_contains($page['html'], 'name="tracking"') && str_contains($page['html'], 'name="trackingUrl"'));
check('without a carrier list the carrier box offers no suggestions', !str_contains($page['html'], '<datalist'));
$carriers = static fn (array $names): array => array_merge($names, ['Blue Dart', 'A&B "Express"']);
osc_add_filter('admin_billing_carriers', $carriers);
$page = drive('order', [], ['id' => $pid]);
osc_remove_filter('admin_billing_carriers', $carriers);
check('the carrier box suggests the carriers a plugin lists, escaped', str_contains($page['html'], 'list="order-carriers"') && str_contains($page['html'], '<datalist id="order-carriers"><option value="Blue Dart"></option><option value="A&amp;B &quot;Express&quot;"></option></datalist>'));
foreach (['http://track.test/1', 'javascript:alert(1)', 'ftp://x.test/1', 'https://a.test/"x"'] as $bad) {
    $page = drive('order_ship', ['id' => $pid, 'carrier' => 'DHL', 'trackingUrl' => $bad]);
    pin("the link $bad is refused", ['paid', true], [$status($pid), str_contains($page['html'], 'full https:// address')]);
}
$page = drive('order_ship', ['id' => $pid, 'carrier' => 'DHL', 'tracking' => 'JD01', 'trackingUrl' => 'http://bad.test']);
check('a refused link keeps the carrier and number, and names the link', str_contains($page['html'], 'value="DHL"') && str_contains($page['html'], 'value="JD01"') && str_contains($page['html'], 'value="http://bad.test"') && str_contains($page['html'], 'aria-invalid="true"') && $page['redirect'] === '');
$page = drive('order_ship', ['id' => $pid, 'carrier' => "DHL\n", 'tracking' => 'JD01', 'trackingUrl' => 'https://track.test/JD01']);
$ful  = OrderStore::find($pid)->fulfilment();
pin('a good one ships', ['shipped', 'DHL', 'JD01', 'https://track.test/JD01'], [$status($pid), $ful['carrier'], $ful['tracking'], $ful['tracking_url']]);
$page = drive('order', [], ['id' => $pid]);
check('the page shows the tracking link and offers delivery', str_contains($page['html'], 'href="https://track.test/JD01"') && str_contains($page['html'], 'value="order_delivered"') && !str_contains($page['html'], 'value="order_ship"'));
pin('shipping twice does nothing', 'shipped', (static function () use ($pid, $status) {
    drive('order_ship', ['id' => $pid, 'carrier' => 'Other']);

    return $status($pid);
})());
pin('and keeps the first carrier', 'DHL', OrderStore::find($pid)->fulfilment()['carrier']);

harness_section('deliver');
$page = drive('order_delivered', ['id' => $pid]);
pin('delivers a shipped order', 'delivered', $status($pid));
$page = drive('order_delivered', ['id' => $pid]);
pin('not twice', true, str_contains(implode(' ', $page['messages']), 'Only a shipped order'));
$fresh = $make();
$page  = drive('order_delivered', ['id' => $fresh->getId()]);
pin('and not from pending', 'pending', $status($fresh->getId()));

harness_section('cash on delivery');
$cod  = $make('cod');
$cid  = $cod->getId();
$page = drive('order', [], ['id' => $cid]);
check('a pending cash on delivery order offers shipping', str_contains($page['html'], 'value="order_shipment"'));
$list = drive('orders', [], ['toShip' => 1]);
check('and is in To ship', str_contains($list['html'], 'id=' . $cid . '"') || str_contains($list['html'], 'id=' . $cid . '&'));
drive('order_ship', ['id' => $cid, 'carrier' => 'DHL']);
$page = drive('order', [], ['id' => $cid]);
pin('it ships unpaid, and can still be cancelled as a refused parcel', ['shipped', true, true], [$status($cid), str_contains($page['html'], 'collected the cash'), str_contains($page['html'], 'order-cancel-dialog')]);
drive('order_delivered', ['id' => $cid]);
pin('delivered, it is paid', ['delivered', true], [$status($cid), OrderStore::find($cid)->isPaid()]);

harness_section('the token');
foreach (['order_ship' => 'paid', 'order_tracking' => 'shipped', 'order_delivered' => 'shipped', 'order_cancel' => 'pending'] as $action => $state) {
    $target = $make('offline', 'Token')->getId();
    if ($state !== 'pending') {
        Billing::markPaid(OrderStore::find($target), null);
    }
    if ($state === 'shipped') {
        drive('order_ship', ['id' => $target, 'carrier' => 'DHL', 'tracking' => 'OLD1']);
    }
    $before = OrderStore::find($target);
    $page   = drive($action, ['id' => $target, 'carrier' => 'UPS', 'tracking' => 'X1'], [], false);
    pin("$action without a token is refused and the $state order stays as it was", [$state, ['error:Probable invalid request.'], true], [$before->getStatus(), $page['messages'], OrderStore::find($target) == $before]);
}

harness_section('oversold');
$short = $make('fake');
$lines = OrderLineStore::ofOrder($short->getId());
$meta  = $short->getMeta();
$meta['_short'] = [(string) $lines[0]['id'] => 1];
$admin->query("UPDATE {$p}t_billing_order SET s_meta = '" . $admin->real_escape_string(json_encode($meta)) . "' WHERE pk_i_id = " . $short->getId());
$page = drive('order', [], ['id' => $short->getId()]);
check('the pill and the short line show', str_contains($page['html'], 'Oversold') && str_contains($page['html'], 'Tee (1 short)'));

harness_section('the list');
$toShip = $make('fake', 'Ship me');
Billing::markPaid(OrderStore::find($toShip->getId()), 'ext-s');
$credits = OrderStore::create($tom, 'fake', $m(5), 'USD', 50);
Billing::markPaid($credits, 'ext-c');
$page = drive('index', [], []);
check('the full list shows goods labels', str_contains($page['html'], 'Ship me × 2') && str_contains($page['html'], 'To ship'));
$admin->query("UPDATE {$p}t_user SET s_name = 'Tom Lee', s_username = '" . (int) $tom . "' WHERE pk_i_id = " . (int) $tom);
scratchdb_forget_cache();
$page = drive('index', [], ['toShip' => '1']);
check('the list names the buyer, not the number-only username', str_contains($page['html'], '>Tom Lee</a>'));
check('a list of goods orders only has no Credits column', !str_contains($page['html'], '>Credits</th>'));
check('the full list, with a credit order, keeps it', str_contains(drive('index', [], [])['html'], '>Credits</th>'));
check('To ship lists paid goods orders only', str_contains($page['html'], 'Ship me × 2') && !str_contains($page['html'], 'billing-order-link" href="http://localhost/oc-admin/index.php?page=billing&amp;action=order&amp;id=' . $credits->getId() . '"') && !str_contains($page['html'], 'Tee × 2'));
scratchdb_pin_site_mode($admin, 'classifieds');
$page = drive('index', [], ['toShip' => '1']);
check('a classifieds site has no To ship button and ignores the filter', !str_contains($page['html'], 'To ship') && str_contains($page['html'], 'Ship me'));
scratchdb_pin_site_mode($admin, 'shop');
$page = drive('index', [], ['status' => 'shipped']);
check('shipped and delivered are filters', str_contains($page['html'], 'value="shipped"') && str_contains($page['html'], 'value="delivered"'));

harness_section('the summary');
$sum = OrderStore::summary(['status' => 'shipped', 'goods' => false]);
pin('a shipped filter reports no paid or pending', [0, 0], [$sum['paid'], $sum['pending']]);
$sum = OrderStore::summary(['status' => '']);
check('no filter still counts both', $sum['paid'] >= 1 && $sum['count'] >= $sum['paid']);
pin('a count the list already has is not read again', [$sum['count'], 999], [OrderStore::summary(['status' => ''], $sum['count'])['count'], OrderStore::summary(['status' => ''], 999)['count']]);
$each = static fn (array $filters): array => array_combine(Order::STATUSES, array_map(
    static fn (string $status): int => OrderStore::searchCount(['status' => $status] + $filters),
    Order::STATUSES
));
$all = $each([]);
check('the orders so far cover several statuses, and leave some empty', count(array_filter($all)) >= 3 && in_array(0, $all, true));
pin('every status has its count, zeros too', $all, OrderStore::summary(['status' => ''])['statuses']);
pin('an open status does not change them', $all, OrderStore::summary(['status' => 'shipped'])['statuses']);
pin('nor does To ship', $all, OrderStore::summary(OrderStore::TO_SHIP)['statuses']);
OrderStore::create($tom, 'bank', $m(7), 'USD', 0);
$bank = OrderStore::summary(['status' => 'paid', 'gateway' => 'bank'])['statuses'];
pin('the payment method narrows them', [$each(['gateway' => 'bank']), 1], [$bank, array_sum($bank)]);
$one = OrderStore::summary(['q' => '#' . $toShip->getId()])['statuses'];
pin('the search narrows them', [1, 1], [$one['paid'], array_sum($one)]);
$page = drive('index', [], ['status' => 'shipped']);
check('the shipped list shows one count, not paid and awaiting', str_contains($page['html'], 'billing-summary') && !str_contains($page['html'], 'awaiting payment'));
$page = drive('index', [], []);
check('the full list shows all three', str_contains($page['html'], 'awaiting payment'));

harness_section('a listing order');
$cat  = seed_category($admin);
$item = seed_item($admin, $cat, $tom, 'Red car');
$admin->query("UPDATE {$p}t_item SET b_enabled = 0, b_active = 0, dt_first_pub_date = NULL WHERE pk_i_id = {$item}");
$lo = OrderStore::create($tom, 'fake', $m(3), 'USD', 3, ['_kind' => Order::KIND_LISTING, '_item' => $item, '_label' => 'Listing: Red car']);
$page = drive('order', [], ['id' => $lo->getId()]);
check('shows the label and the editor link', str_contains($page['html'], 'Listing: Red car') && str_contains($page['html'], 'action=item_edit&amp;id=' . $item));
check('no warning before a failure', !str_contains($page['html'], 'could not be published'));
OrderStore::notePublishFailed($lo->getId(), 'bad <b>reason</b>');
$page = drive('order', [], ['id' => $lo->getId()]);
check('an unknown reason reads as an error, never the raw note', str_contains($page['html'], 'could not be published: an error stopped it') && !str_contains($page['html'], 'reason'));
OrderStore::notePublishFailed($lo->getId(), 'insufficient_credits');
$page = drive('order', [], ['id' => $lo->getId()]);
check('a known reason reads in words, not as its code', str_contains($page['html'], 'the price went up before the payment arrived') && !str_contains($page['html'], 'insufficient_credits'));
$page = drive('index', [], []);
check('the list shows the label and the unpublished word', str_contains($page['html'], 'Listing: Red car') && str_contains($page['html'], 'listing not published'));
$admin->query("UPDATE {$p}t_item SET b_enabled = 1, b_active = 1, dt_first_pub_date = NOW() WHERE pk_i_id = {$item}");
$page = drive('order', [], ['id' => $lo->getId()]);
check('live later reads as published later', str_contains($page['html'], 'It was published later'));
$page = drive('index', [], []);
check('the list drops the unpublished word once live', !str_contains($page['html'], 'listing not published'));
$page = drive('order', [], ['id' => $credits->getId()]);
check('a credits order shows none of it', !str_contains($page['html'], 'Listing: ') && !str_contains($page['html'], 'could not be published'));

harness_section('gateway refund pending');
final class PendingRefundGateway implements \mindstellar\billing\RefundableGateway
{
    public ?\mindstellar\billing\CallbackResult $answer = null;

    public function getId(): string
    {
        return 'pendingpay';
    }

    public function getName(): string
    {
        return 'Pending pay';
    }

    public function getSupportedCurrencies(): array
    {
        return array('USD');
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function createCheckout(Order $order): \mindstellar\billing\CheckoutIntent
    {
        return \mindstellar\billing\CheckoutIntent::redirect('https://example.test/pay');
    }

    public function handleCallback(array $request): \mindstellar\billing\CallbackResult
    {
        return \mindstellar\billing\CallbackResult::ignored();
    }

    public function refund(Order $order): \mindstellar\billing\CallbackResult
    {
        return $this->answer;
    }
}
$pg = new PendingRefundGateway();
\mindstellar\billing\PaymentGatewayRegistry::getInstance()->register($pg);
$_SERVER['REQUEST_METHOD'] = 'POST';
$refundAnswer = static function (callable $answer) use ($pg, $make, $status): array {
    $o = $make('pendingpay');
    Billing::markPaid(OrderStore::find($o->getId()), 'ext_' . $o->getId());
    $pg->answer = $answer($o->getId());
    $page = drive('order_refund_gateway', ['id' => $o->getId()]);

    return [implode(' | ', $page['messages']), $status($o->getId())];
};
[$flash, $st] = $refundAnswer(static fn (int $id) => \mindstellar\billing\CallbackResult::refundPending($id, 'Razorpay is processing it.'));
pin('a pending refund shows an info flash with the provider note', 'info:The refund was sent. Razorpay is processing it.', $flash);
pin('and leaves the order paid', 'paid', $st);
[$flash] = $refundAnswer(static fn (int $id) => \mindstellar\billing\CallbackResult::refundPending($id));
check('without a note it uses the core words', str_starts_with($flash, 'info:The refund was sent. The order changes to refunded'));
[$flash] = $refundAnswer(static fn (int $id) => \mindstellar\billing\CallbackResult::ignored('card expired'));
pin('a refusal is still an error', 'error:The refund was not made: card expired', $flash);

harness_section('refund flashes');
$goodsPaid = $make('offline');
Billing::markPaid(OrderStore::find($goodsPaid->getId()), null);
$page = drive('order_refund', ['id' => $goodsPaid->getId()]);
$flash = implode(' ', $page['messages']);
check('a goods refund does not mention credits', str_contains($flash, 'is recorded as refunded') && !str_contains($flash, 'credits'));
$creditsPaid = OrderStore::create($tom, 'fake', $m(5), 'USD', 50);
Billing::markPaid($creditsPaid, 'ext-r');
$page = drive('order_refund', ['id' => $creditsPaid->getId()]);
check('a credits refund still does', str_contains(implode(' ', $page['messages']), 'credits have been taken back'));

harness_section('tracking after shipping');
$tr = $make('fake');
Billing::markPaid(OrderStore::find($tr->getId()), 'ext-t');
$page = drive('order', [], ['id' => $tr->getId()]);
check('a paid order asks before shipping with empty boxes', str_contains($page['html'], 'data-osc-confirm-empty="#order-ship-dialog"') && str_contains($page['html'], 'id="order-ship-dialog"') && str_contains($page['html'], 'Ship order #' . $tr->getId() . ' without a tracking number?'));
drive('order_ship', ['id' => $tr->getId(), 'carrier' => 'DHL', 'tracking' => 'OLD1']);
$page = drive('order', [], ['id' => $tr->getId()]);
check('a shipped order has an Edit tracking form with the stored values', str_contains($page['html'], 'value="order_shipment_tracking"') && str_contains($page['html'], 'value="OLD1"') && !str_contains($page['html'], 'order-ship-dialog'));
$page = drive('order_tracking', ['id' => $tr->getId(), 'carrier' => 'UPS', 'tracking' => 'NEW2', 'trackingUrl' => 'https://ups.test/NEW2']);
$ful = OrderStore::find($tr->getId())->fulfilment();
pin('the tracking is corrected and the status stays', ['shipped', 'UPS', 'NEW2', 'https://ups.test/NEW2'], [$status($tr->getId()), $ful['carrier'], $ful['tracking'], $ful['tracking_url']]);
check('the shipped date is kept', $ful['shipped_at'] !== null);
$page = drive('order_tracking', ['id' => $tr->getId(), 'carrier' => 'UPS', 'trackingUrl' => 'http://x.test']);
pin('a bad link is refused', 'NEW2', OrderStore::find($tr->getId())->fulfilment()['tracking']);
$unshipped = $make('fake');
pin('an unshipped order cannot take tracking', false, OrderStore::setTracking($unshipped->getId(), 'DHL', 'X', ''));

harness_section('the order list');
$list = drive('', [], [])['html'];
check('the payment method filter names each gateway', (bool) preg_match('#<option value="offline"\s*>\s*Bank transfer\s*</option>#', $list));

harness_section('search, partly refunded, history');
$ann = seed_user($admin, 'annabel', 'annabel@example.test');
$annOrder = OrderStore::create($ann, 'offline', $m(7), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Mug']);
$ids = static fn (string $q): array => array_map(static fn (Order $o): int => $o->getId(), OrderStore::search(['q' => $q], 50));
pin('search finds an order by number, with or without #', [[$annOrder->getId()], [$annOrder->getId()]], [$ids((string) $annOrder->getId()), $ids('#' . $annOrder->getId())]);
pin('search finds a buyer by e-mail start and by username', [[$annOrder->getId()], [$annOrder->getId()]], [$ids('annabel@ex'), $ids('annab')]);
pin('search with no match finds nothing, and a % is not a wildcard', [[], []], [$ids('zzzz'), $ids('%')]);
check('the list page searches and keeps the box filled', str_contains(drive('', [], ['q' => 'annabel@'])['html'], 'value="annabel@"'));
$bogus = drive('', [], ['status' => 'nonsense'])['html'];
check('a bogus status shows every order and the status filter reads Any', str_contains($bogus, '#' . $annOrder->getId()) && !preg_match('#<option value="nonsense"#', $bogus));

Billing::markPaid($annOrder, null);
check('a fully paid order is not marked partly refunded', !str_contains(drive('', [], [])['html'], 'Partly refunded'));
\mindstellar\billing\DocumentStore::insert(\mindstellar\billing\Document::CREDIT_NOTE, OrderStore::find($annOrder->getId()), $m(2), []);
check('a part refund shows on the list', str_contains(drive('', [], [])['html'], 'Partly refunded'));
$detail = drive('order', [], ['id' => $annOrder->getId()])['html'];
check('and as a row in the order history', str_contains($detail, 'Refunded 2.00 USD'));
$fresh = OrderStore::create($ann, 'offline', $m(7), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Mug']);
$freshPage = drive('order', [], ['id' => $fresh->getId()])['html'];
check('a new order does not claim history was not kept', !str_contains($freshPage, 'No history kept before 7.1') && str_contains($freshPage, 'Nothing has changed yet.'));
check('the part refund amount box starts empty', !preg_match('#id="refund-part-amount"[^>]*value="[^"]+"#', $detail));
pin('the refused-amount message uses the admin money format', 'At most 5.00 USD is left to refund', (function () use ($annOrder, $m) {
    return Billing::refundPart(OrderStore::find($annOrder->getId()), $m(500), [], '', false, false)->getMessage();
})());

harness_section('fulfilment steps');
$ff = $make();
check('a plain order has no fulfilment panel', !str_contains(drive('order', [], ['id' => $ff->getId()])['html'], 'order-fulfilment'));
Fulfilment::register('course', static function (): void {
}, 'Course <access>');
OrderStore::withMeta($ff->getId(), static fn (array $meta): array => $meta + [OrderStore::FULFILMENT => [
    'course' => ['state' => Fulfilment::FAILED, 'at' => '2026-12-22 10:00:00', 'job' => 4242, 'error' => 'RuntimeException'],
    'badge'  => ['state' => Fulfilment::DONE, 'at' => '2026-12-22 10:00:00'],
]]);
OrderStore::settle($ff->getId(), Order::STATUS_PAID, 'ff-ref');
$html = drive('order', [], ['id' => $ff->getId()])['html'];
check('the panel lists each step, the label escaped', str_contains($html, 'order-fulfilment') && str_contains($html, 'Course &lt;access&gt;') && str_contains($html, '>badge<'));
check('a failed step offers Try again on this order', preg_match('~name="action" value="order_fulfil_retry".*?name="id" value="' . $ff->getId() . '".*?name="step" value="course"~s', $html) === 1);
pin('a done step offers nothing', 1, substr_count($html, 'value="order_fulfil_retry"'));
$page = drive('order_fulfil_retry', ['id' => $ff->getId(), 'step' => 'course']);
pin('Try again queues the step and comes back to the order', [true, true, Fulfilment::WAITING], [str_contains($page['redirect'], 'action=order&id=' . $ff->getId()), str_contains(implode(' ', $page['messages']), 'Queued again'), Fulfilment::states(OrderStore::find($ff->getId()))['course']['state'] ?? null]);
check('a second click queues nothing more', str_contains(implode(' ', drive('order_fulfil_retry', ['id' => $ff->getId(), 'step' => 'course'])['messages']), 'Nothing to queue again'));
OrderStore::refund($ff->getId());
OrderStore::withMeta($ff->getId(), static fn (array $meta): array => array_replace_recursive($meta, [OrderStore::FULFILMENT => ['course' => ['state' => Fulfilment::FAILED]]]));
$html = drive('order', [], ['id' => $ff->getId()])['html'];
check('a failed step with no undo offers nothing once refunded, and is not called Not taken back', !str_contains($html, 'value="order_fulfil_retry"') && !str_contains($html, 'Not taken back'));
Fulfilment::register('course', static function (): void {
}, 'Course', static function (): void {
});
$html = drive('order', [], ['id' => $ff->getId()])['html'];
check('with an undo it reads Not taken back and offers Try again', str_contains($html, 'Not taken back') && str_contains($html, 'value="order_fulfil_retry"'));
check('with the plugin on there is no hint to switch it on', !str_contains($html, 'Switch the plugin on'));
Fulfilment::forget('course');
$html = drive('order', [], ['id' => $ff->getId()])['html'];
check('with the plugin off it says to switch it on, with no button', str_contains($html, 'Switch the plugin on to try again.') && !str_contains($html, 'value="order_fulfil_retry"'));

harness_section('the buyer\'s display name');
pin('the full name first', 'Asha Rao', \mindstellar\user\UserStore::displayName(array('s_name' => 'Asha Rao', 's_username' => '10')));
pin('the username when the name is blank', 'asha', \mindstellar\user\UserStore::displayName(array('s_name' => '  ', 's_username' => 'asha')));

harness_section('a deleted buyer');
$gone      = seed_user($admin, 'gone', 'gone@example.test');
$goneOrder = OrderStore::create($gone, 'offline', $m(7), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Lamp', '_buyer' => ['email' => 'gone@example.test', 'name' => 'Gina <b>Gone</b>', 'phone' => '']]);
$bare      = OrderStore::create($gone, 'offline', $m(7), 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Lamp']);
$admin->query("DELETE FROM {$p}t_user WHERE pk_i_id = " . (int) $gone);
scratchdb_forget_cache();
$list = drive('', [], [])['html'];
check('the list shows the name kept on the order, marked deleted', str_contains($list, 'Gina &lt;b&gt;Gone&lt;/b&gt; (deleted)'));
check('an order with no kept name still says Deleted user', str_contains($list, 'Deleted user'));

harness_section('the order stage view names the two refund actions');
AdminThemes::getInstance()->declare(['features' => ['order-stages', 'record-rows', 'folded-columns']]);
$payment = $make('pendingpay');
Billing::markPaid($payment, 'ext_' . $payment->getId());
$detail = drive('order', [], ['id' => $payment->getId()])['html'];
check('sending money goes to the gateway confirmation', str_contains($detail, 'data-osc-dialog-open="#order-refund-gateway-dialog">Send refund'));
check('recording money goes to the manual confirmation', str_contains($detail, 'data-osc-dialog-open="#order-refund-dialog">Record a refund'));

$dialogs = test_html_xpath($detail);
foreach (['order-refund-dialog' => 'order_refund', 'order-refund-gateway-dialog' => 'order_refund_gateway'] as $id => $action) {
    $form = "//dialog[@id='$id']//form[@method='post' and .//input[@name='action' and @value='$action']"
        . " and .//input[@name='id' and @value='{$payment->getId()}'] and .//input[@name='page' and @value='billing']]";
    pin("$id posts $action for this order", 1.0, $dialogs->evaluate("count($form)"));
}

exit(harness_result());
