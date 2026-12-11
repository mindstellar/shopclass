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
use mindstellar\billing\Invoices;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderLink;
use mindstellar\billing\ReturnRequest;
use mindstellar\billing\ReturnView;
use mindstellar\billing\Returns;
use mindstellar\currency\CurrencyService;

/**
 * The status block of an order's newest return, printed by osc_billing_return_status(). Every text
 * a person typed is escaped and keeps its line breaks through CSS.
 *
 * @var \mindstellar\billing\Order $returnOrder
 * @var \mindstellar\billing\ReturnRequest $return
 */

$returnTitles = array();
foreach (OrderLineStore::ofOrder($returnOrder->getId()) as $returnLine) {
    $returnTitles[(int) $returnLine['id']] = (string) $returnLine['title'];
}
$returnWhat = array();
foreach ($return->lines as $returnLineId => $returnQty) {
    $returnWhat[] = sprintf(_m('%1$d × %2$s'), $returnQty, $returnTitles[$returnLineId] ?? _m('Item'));
}
$returnWhat  = implode(', ', $returnWhat);
$returnMoney = static fn (int $micros, string $code): string => CurrencyService::make()->money($micros, $code, false, true);
$returnKind  = array(
    ReturnRequest::REQUESTED => 'wait',
    ReturnRequest::ACCEPTED  => 'ok',
    ReturnRequest::REFUSED   => 'no',
    ReturnRequest::REFUNDED  => 'done',
)[$return->state] ?? 'wait';
$returnIcon = array(
    'wait' => '<path d="M9 14 4 9l5-5"/><path d="M4 9h10a6 6 0 0 1 0 12h-3"/>',
    'ok'   => '<path d="m5 12 5 5 9-10"/>',
    'no'   => '<path d="M6 6l12 12M18 6 6 18"/>',
    'done' => '<path d="m5 12 5 5 9-10"/>',
)[$returnKind];
?>
<div class="osc-return-status <?php echo osc_esc_html($returnKind); ?>" role="status">
    <svg class="ico" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><?php echo $returnIcon; ?></svg>
    <?php if ($return->state === ReturnRequest::REQUESTED) { ?>
        <b><?php echo osc_esc_html(sprintf(_m('Return asked on %s'), ReturnView::date($return->askedAt()))); ?></b>
        <p><?php echo osc_esc_html(sprintf(_m('%1$s · %2$s. We will reply by e-mail.'), $returnWhat, $return->reasonLabel())); ?></p>
        <?php if ($return->note !== '') { ?>
            <p class="note"><?php echo osc_esc_html($return->note); ?></p>
        <?php } ?>
        <div class="acts">
            <form class="oe-inline-form nocsrf" method="post" action="<?php echo osc_esc_html(osc_base_url(true)); ?>">
                <?php echo osc_csrf_token_form(); ?>
                <input type="hidden" name="page" value="billing">
                <input type="hidden" name="action" value="return_withdraw">
                <input type="hidden" name="id" value="<?php echo (int) $returnOrder->getId(); ?>">
                <input type="hidden" name="n" value="<?php echo (int) $return->n; ?>">
                <?php if (OrderLink::held($returnOrder) !== '') { ?>
                    <input type="hidden" name="key" value="<?php echo osc_esc_html(OrderLink::held($returnOrder)); ?>">
                <?php } ?>
                <button type="submit"><?php echo osc_esc_html(_m('Withdraw the request')); ?></button>
            </form>
        </div>
    <?php } elseif ($return->state === ReturnRequest::ACCEPTED) {
        $returnAmount = Invoices::linesAmount($returnOrder->getId(), $return->lines); ?>
        <b><?php echo osc_esc_html(_m('Return accepted')); ?></b>
        <p><?php echo osc_esc_html($returnAmount === null
            ? sprintf(_m('%s. Send it back, and we refund it when it arrives.'), $returnWhat)
            : sprintf(_m('%1$s. Send it back, and we refund %2$s when it arrives.'), $returnWhat, $returnMoney($returnAmount, $returnOrder->getCurrency()))); ?></p>
        <?php if (Returns::instructions() !== '') { ?>
            <p class="note"><?php echo osc_esc_html(Returns::instructions()); ?></p>
        <?php } ?>
    <?php } elseif ($return->state === ReturnRequest::REFUSED) { ?>
        <b><?php echo osc_esc_html(_m('Return not accepted')); ?></b>
        <p><?php echo osc_esc_html(_m('The shop\'s answer:')); ?></p>
        <p class="note"><?php echo osc_esc_html($return->answer); ?></p>
        <div class="acts"><a href="<?php echo osc_esc_html(osc_contact_url()); ?>"><?php echo osc_esc_html(_m('Get help')); ?></a></div>
    <?php } else {
        $returnNote = $return->documentId === null ? null : DocumentStore::find($return->documentId); ?>
        <b><?php echo osc_esc_html($returnNote === null ? _m('Refunded') : sprintf(_m('Refunded %s'), $returnMoney($returnNote->total, $returnNote->currency))); ?></b>
        <p><?php echo osc_esc_html(sprintf(_m('For %1$s, on %2$s. Delivery is not refunded.'), $returnWhat, ReturnView::date((string) ($return->step(ReturnRequest::REFUNDED)['at'] ?? '')))); ?></p>
        <?php if ($returnNote !== null && $returnNote->orderId === $returnOrder->getId()) { ?>
            <div class="acts"><a href="<?php echo osc_esc_html(DocumentPage::url($returnNote, $returnOrder)); ?>"><?php echo osc_esc_html(sprintf(_m('Credit note %s'), $returnNote->number)); ?></a></div>
        <?php } ?>
    <?php } ?>
</div>
