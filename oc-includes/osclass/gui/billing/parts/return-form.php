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

use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderLink;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\ReturnRequest;
use mindstellar\billing\ReturnView;
use mindstellar\billing\Returns;
use mindstellar\currency\CurrencyService;

/**
 * The "Ask to return" form, printed by osc_billing_return_form(). It works as a plain post; the
 * small script only switches a line's count on while its box is ticked and counts the note.
 *
 * @var \mindstellar\billing\Order        $returnOrder
 * @var \mindstellar\billing\ReturnPolicy $policy
 */

$returnLeft  = $policy->lines();
$returnRows  = array_values(array_filter(OrderLineStore::ofOrder($returnOrder->getId()), static fn (array $line): bool => isset($returnLeft[(int) $line['id']])));
$returnKey   = OrderLink::held($returnOrder);
$returnMoney = CurrencyService::make();
$returnUntil = ReturnView::date((int) $policy->until());
?>
<form class="osc-return nocsrf" id="osc-return" method="post" action="<?php echo osc_esc_html(osc_base_url(true)); ?>" aria-labelledby="osc-return-h"><?php echo \mindstellar\language\RequestLocale::formField(); ?>
    <?php echo osc_csrf_token_form(); ?>
    <input type="hidden" name="page" value="billing">
    <input type="hidden" name="action" value="return_request">
    <input type="hidden" name="id" value="<?php echo (int) $returnOrder->getId(); ?>">
    <?php if ($returnKey !== '') { ?>
        <input type="hidden" name="key" value="<?php echo osc_esc_html($returnKey); ?>">
    <?php } ?>
    <h3 id="osc-return-h"><?php echo osc_esc_html(_m('Ask to return')); ?></h3>
    <p><?php echo osc_esc_html(sprintf(
        $returnOrder->getStatus() === Order::STATUS_DELIVERED
            ? /* translators: %1$s: the last day to ask, %2$d: the shop's return days */ _mn('You can ask until %1$s, %2$d day after delivery.', 'You can ask until %1$s, %2$d days after delivery.', ReturnPolicy::days())
            : /* translators: %1$s: the last day to ask, %2$d: the shop's return days */ _mn('You can ask until %1$s, %2$d day after it was sent.', 'You can ask until %1$s, %2$d days after it was sent.', ReturnPolicy::days()),
        $returnUntil,
        ReturnPolicy::days()
    )); ?></p>
    <fieldset>
        <legend><?php echo osc_esc_html(_m('What do you want to send back?')); ?></legend>
        <?php foreach ($returnRows as $returnLine) {
            $returnId   = (int) $returnLine['id'];
            $returnMax  = $returnLeft[$returnId];
            $returnOpts = is_array($returnLine['options'] ?? null) ? implode(' · ', array_map('strval', $returnLine['options'])) : '';
            $returnUnit = $returnMoney->money((int) $returnLine['unit'], $returnOrder->getCurrency(), false, true);
            $returnUnit = (int) $returnLine['qty'] > 1 ? sprintf(/* translators: %s: the price of one unit */ _m('%s each'), $returnUnit) : $returnUnit; ?>
            <label class="ret-line">
                <input type="checkbox" name="line[<?php echo $returnId; ?>]" value="1"<?php echo count($returnRows) === 1 ? ' checked' : ''; ?>>
                <span><?php echo osc_esc_html((string) $returnLine['title']); ?><small><?php echo osc_esc_html(trim($returnOpts . ($returnOpts === '' ? '' : ' · ') . $returnUnit)); ?></small></span>
                <span class="ret-qty"><select name="qty[<?php echo $returnId; ?>]" aria-label="<?php echo osc_esc_html(sprintf(_m('How many of %s'), (string) $returnLine['title'])); ?>">
                    <?php for ($returnN = 1; $returnN <= $returnMax; $returnN++) { ?>
                        <option value="<?php echo $returnN; ?>"><?php echo $returnN; ?></option>
                    <?php } ?>
                </select> <?php echo osc_esc_html(sprintf(/* translators: after the how-many list; %d: the most units that can be returned */ _m('of %d'), $returnMax)); ?></span>
            </label>
        <?php } ?>
    </fieldset>
    <fieldset>
        <legend><?php echo osc_esc_html(_m('Why?')); ?></legend>
        <div class="reasons">
            <?php foreach (ReturnRequest::reasonLabels() as $returnReason => $returnLabel) { ?>
                <label><input type="radio" name="reason" value="<?php echo osc_esc_html($returnReason); ?>" required><?php echo osc_esc_html($returnLabel); ?></label>
            <?php } ?>
        </div>
    </fieldset>
    <label class="ret-note"><?php echo osc_esc_html(_m('Anything we should know? (optional)')); ?>
        <textarea name="note" maxlength="<?php echo Returns::TEXT_MAX; ?>" rows="3"></textarea>
        <span class="count-line"><span></span><span data-osc-return-count hidden>0 / <?php echo Returns::TEXT_MAX; ?></span></span>
    </label>
    <div class="ret-foot">
        <button type="submit" class="oe-btn"><?php echo osc_esc_html(_m('Send request')); ?></button>
        <a class="oe-btn oe-secondary" href="<?php echo osc_esc_html(osc_billing_order_url($returnOrder->getId())); ?>"><?php echo osc_esc_html(_m('Cancel')); ?></a>
        <p><?php echo osc_esc_html(_m('The shop replies by e-mail. If it accepts, you get the items\' price and tax back. Delivery is not refunded.')); ?></p>
    </div>
</form>
<script src="<?php echo osc_esc_html(osc_asset_url_versioned(osc_assets_url('osclass/return-form.js'))); ?>" defer></script>
