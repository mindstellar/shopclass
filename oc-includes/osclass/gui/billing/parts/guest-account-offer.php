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

/**
 * The "Create an account" block of a guest order page, printed by osc_billing_guest_account_offer():
 * a plain post that mails the buyer a link, then "Check your e-mail" with "Send it again".
 *
 * @var \mindstellar\billing\Order $offerOrder
 * @var string                     $offerKey
 * @var bool                       $offerSent
 */

/** The account post: the order, its key and a CSRF token. */
$offerForm = static function (string $label, string $class) use ($offerOrder, $offerKey): void {
    ?>
    <form class="oe-inline-form osc-claim-form nocsrf" method="post" action="<?php echo osc_esc_html(osc_base_url(true)); ?>"><?php echo \mindstellar\language\RequestLocale::formField(); ?>
        <?php echo osc_csrf_token_form(); ?>
        <input type="hidden" name="page" value="billing">
        <input type="hidden" name="action" value="guest_account">
        <input type="hidden" name="id" value="<?php echo (int) $offerOrder->getId(); ?>">
        <input type="hidden" name="key" value="<?php echo osc_esc_html($offerKey); ?>">
        <button type="submit" class="<?php echo osc_esc_html($class); ?>"><?php echo osc_esc_html($label); ?></button>
    </form>
    <?php
};
/** A check mark in the text colour the theme gives it. */
$offerCheck = static function (string $class): void {
    ?><svg class="<?php echo osc_esc_html($class); ?>" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m5 12 5 5 9-10"/></svg><?php
};
?>
<?php if ($offerSent) { ?>
    <section class="oe-panel osc-claim sent" role="status">
        <?php $offerCheck('osc-claim-ico'); ?>
        <h2><?php echo osc_esc_html(_m('Check your e-mail')); ?></h2>
        <p><?php echo osc_esc_html(sprintf(_m('We sent a link to %s. Open it within 24 hours to finish. Your order stays on this page either way.'), $offerOrder->buyerEmail())); ?></p>
        <?php $offerForm(_m('Send it again'), 'oe-link-btn osc-claim-again'); ?>
    </section>
<?php } else { ?>
    <section class="oe-panel osc-claim" aria-labelledby="osc-claim-h">
        <h2 id="osc-claim-h"><?php echo osc_esc_html(_m('Create an account')); ?></h2>
        <p><?php echo osc_esc_html(_m('Keep this order and your next ones in one place. We e-mail you a link to set a password. If you already have an account, the same link adds this order to it.')); ?></p>
        <ul class="osc-claim-list">
            <li><?php $offerCheck('osc-claim-tick'); ?><?php echo osc_esc_html(_m('See every order and its tracking')); ?></li>
            <li><?php $offerCheck('osc-claim-tick'); ?><?php echo osc_esc_html(_m('Check out faster with your saved address')); ?></li>
        </ul>
        <?php $offerForm(_m('Create an account'), 'oe-btn osc-claim-btn'); ?>
    </section>
<?php } ?>
