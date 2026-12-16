<?php
if (!defined('ABS_PATH')) {
    exit('Direct access is not allowed.');
}

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\billing\DocumentPage;
use mindstellar\billing\DocumentStore;
use mindstellar\billing\gateway\CashOnDeliveryGateway;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\OrderLink;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\ReturnRequest;
use mindstellar\billing\ReturnView;

/**
 * Core's page for a guest order, for themes with no guest order page: what was bought, where it
 * goes, its invoice, and pay or cancel while the order allows. The controller checked the key.
 */

require_once dirname(__DIR__) . '/page-fn.php';

$order = __get('guestOrder');
if (!$order instanceof Order) {
    return;
}
$key       = (string) __get('guestOrderKey');
$details   = Receipts::details($order);
$documents = DocumentStore::forOrder($order->getId());
$howToPay  = PaymentGatewayRegistry::getInstance()->instructions($order);
$status    = $order->shownStatus();
$word      = [
    Order::STATUS_PENDING    => _m('Pending'),
    Order::STATUS_PAID       => _m('Paid'),
    Order::STATUS_FAILED     => _m('Failed'),
    Order::STATUS_REFUNDED   => _m('Refunded'),
    Order::STATUS_CANCELLED  => _m('Cancelled'),
    Order::STATUS_PROCESSING => _m('Processing'),
    Order::STATUS_SHIPPED    => _m('Shipped'),
    Order::STATUS_DELIVERED  => _m('Delivered'),
][$status] ?? $status;
if ($order->isPending()) {
    $word = $order->getGateway() === CashOnDeliveryGateway::ID ? _m('Pay on delivery') : _m('Awaiting payment');
}
$rows   = [];
$taxes  = [];
foreach ($details['lines'] as $line) {
    if (!empty($line['included'])) {
        $taxes[] = sprintf(_m('Includes %1$s %2$s'), $line['title'], $line['unit']);
    } else {
        $rows[] = $line;
    }
}
// Only the place goes on the address line, not the phone.
$phone    = trim((string) ($order->fulfilment()['address']['phone'] ?? ''));
$delivery = array_values(array_filter($details['address'], static fn (string $part): bool => $part !== $phone));
$checkoutHtml = (string) __get('checkoutHtml');
$returnRule   = ReturnPolicy::shown($order) ? ReturnPolicy::of($order, $documents) : null;
$returnClosed = $returnRule !== null && !$returnRule->allowed() && $returnRule->until() !== null && time() > $returnRule->until();
$returnShown  = !in_array($order->newestReturn()?->state, [null, ReturnRequest::WITHDRAWN], true);
// pay=1 comes from checkout when the gateway draws its own form: Pay now is pressed for the guest.
$autoPay = Params::getParamString('pay') === '1' && $checkoutHtml === '' && $order->canPayAgain();
// Cancel takes two presses: the first comes back with cancel=1 and asks to confirm.
$askCancel = Params::getParamString('cancel') === '1' && $order->buyerMayCancel();
/** A pay or cancel post from this page: the order, its key and a CSRF token. */
$post = static function (string $action, string $label, string $class) use ($order, $key, $autoPay): void {
    ?>
    <form class="oe-inline-form nocsrf" method="post" action="<?php echo osc_esc_html(osc_base_url(true)); ?>"<?php echo $autoPay && $action === 'guest_pay' ? ' data-osc-autopay' : ''; ?>><?php echo \mindstellar\language\RequestLocale::formField(); ?>
        <?php echo osc_csrf_token_form(); ?>
        <input type="hidden" name="page" value="billing">
        <input type="hidden" name="action" value="<?php echo osc_esc_html($action); ?>">
        <input type="hidden" name="id" value="<?php echo (int) $order->getId(); ?>">
        <input type="hidden" name="key" value="<?php echo osc_esc_html($key); ?>">
        <button type="submit" class="<?php echo osc_esc_html($class); ?>"><?php echo osc_esc_html($label); ?></button>
    </form>
    <?php
};
?>
<div class="oe-guest">
    <?php osc_show_flash_message(); ?>
    <?php if (__get('guestPlaced') === true) { ?>
        <p class="oe-thanks" role="status"><span aria-hidden="true">&#10003;</span> <?php echo osc_esc_html(_m('Thank you, your order is placed.')); ?></p>
    <?php } ?>
    <p class="oe-sent"><?php echo osc_esc_html(sprintf(_m('We sent the order details to %s, with a link back to this page.'), $order->buyerEmail())); ?></p>
    <?php if ($checkoutHtml !== '') {
        echo $checkoutHtml;
    } ?>

    <section class="oe-panel">
        <dl class="oe-facts">
            <div><dt><?php echo osc_esc_html(_m('Placed')); ?></dt><dd><?php echo osc_esc_html(osc_format_date($order->getDate())); ?></dd></div>
            <div><dt><?php echo osc_esc_html(_m('Payment method')); ?></dt><dd><?php echo osc_esc_html(osc_billing_gateway_name($order->getGateway())); ?></dd></div>
            <div><dt><?php echo osc_esc_html(_m('Status')); ?></dt><dd><span class="oe-badge <?php echo osc_esc_html($status); ?>"><?php echo osc_esc_html($word); ?></span></dd></div>
        </dl>
        <div class="oe-scroll">
        <table class="oe-table">
            <thead><tr>
                <th scope="col"><?php echo osc_esc_html(_m('Item')); ?></th>
                <th scope="col" class="oe-num"><?php echo osc_esc_html(_m('Qty')); ?></th>
                <th scope="col" class="oe-num"><?php echo osc_esc_html(_m('Amount')); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $line) {
                $item = $line['kind'] === OrderLineStore::KIND_ITEM; ?>
                <tr>
                    <td><?php echo osc_esc_html($line['title']);
                    if ($item && $line['options'] !== '') { ?><br><span class="oe-muted"><?php echo osc_esc_html($line['options']); ?></span><?php } ?></td>
                    <td class="oe-num"><?php echo $item ? osc_esc_html($line['qty']) : ''; ?></td>
                    <td class="oe-num"><?php echo osc_esc_html($line['amount']); ?></td>
                </tr>
            <?php } ?>
            </tbody>
            <tfoot><tr><td><?php echo osc_esc_html(_m('Total')); ?></td><td></td><td class="oe-num"><?php echo osc_esc_html($details['total']); ?></td></tr></tfoot>
        </table>
        </div>
        <?php foreach ($taxes as $tax) { ?>
            <p class="oe-muted"><?php echo osc_esc_html($tax); ?></p>
        <?php } ?>
        <?php if ($delivery !== []) { ?>
            <p class="oe-addr"><b><?php echo osc_esc_html(_m('Delivery address')); ?></b><?php echo osc_esc_html(implode(', ', $delivery)); ?></p>
        <?php } ?>
        <?php if ($details['note'] !== '') { ?>
            <p class="oe-addr"><b><?php echo osc_esc_html(_m('Note')); ?></b><?php echo nl2br(osc_esc_html($details['note'])); ?></p>
        <?php } ?>
        <?php if ($howToPay !== null && $order->isPending()) { ?>
            <p class="oe-addr"><b><?php echo osc_esc_html(_m('How to pay')); ?></b><?php echo nl2br(osc_esc_html($howToPay)); ?></p>
        <?php } ?>
        <?php if ($documents !== [] || $order->canPayAgain() || $order->buyerMayCancel()) { ?>
            <div class="oe-actions" id="osc-cancel">
                <?php if ($order->canPayAgain()) {
                    $post('guest_pay', _m('Pay now'), 'oe-btn');
                } ?>
                <?php foreach ($documents as $document) { ?>
                    <a class="oe-btn oe-secondary" href="<?php echo osc_esc_html(DocumentPage::url($document, $order)); ?>"><?php
                        echo osc_esc_html($document->isCreditNote() ? sprintf(_m('Credit note %s'), $document->number) : _m('Invoice')); ?></a>
                <?php } ?>
                <?php if ($askCancel) {
                    $post('guest_cancel', _m('Yes, cancel the order'), 'oe-btn oe-secondary'); ?>
                    <a class="oe-btn oe-secondary" href="<?php echo osc_esc_html(OrderLink::page($order, $key)); ?>"><?php echo osc_esc_html(_m('Keep the order')); ?></a>
                <?php } elseif ($order->buyerMayCancel()) { ?>
                    <a class="oe-btn oe-secondary" href="<?php echo osc_esc_html(OrderLink::withQuery(OrderLink::page($order, $key), 'cancel=1') . '#osc-cancel'); ?>"><?php echo osc_esc_html(_m('Cancel order')); ?></a>
                <?php } ?>
            </div>
        <?php } ?>
    </section>

    <?php if ($returnRule !== null && ($returnShown || $returnRule->allowed() || $returnClosed)) { ?>
        <section class="oe-panel oe-return-panel">
            <?php osc_billing_return_status($order->getId()); ?>
            <?php if ($returnRule->allowed() && Params::getParamString('return') === '1') {
                osc_billing_return_form($order->getId());
            } elseif ($returnRule->allowed()) { ?>
                <p class="ret-window"><?php echo osc_esc_html(sprintf(_m('You can ask to return items until %s.'), ReturnView::date((int) $returnRule->until()))); ?></p>
                <a class="oe-btn" href="<?php echo osc_esc_html(OrderLink::withQuery(OrderLink::page($order, $key), 'return=1') . '#osc-return'); ?>"><?php echo osc_esc_html(_m('Ask to return')); ?></a>
            <?php } elseif ($returnClosed) { ?>
                <p class="ret-window"><?php echo osc_esc_html(sprintf(_m('Returns for this order closed on %s.'), ReturnView::date((int) $returnRule->until()))); ?></p>
            <?php } ?>
        </section>
    <?php } ?>

    <?php osc_billing_guest_account_offer($order->getId()); ?>

    <p class="oe-private"><?php echo osc_esc_html(_m('Anyone with the link to this page can see this order. Do not share it.')); ?></p>
</div>
<?php if ($autoPay) { ?>
    <script>(function(f){if(f){f.submit();}})(document.querySelector("form[data-osc-autopay]"));</script>
<?php }
