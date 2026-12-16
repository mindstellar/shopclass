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

use mindstellar\billing\GuestAccount;

/**
 * The page the account mail links to. It asks for one press, since a mail scanner opening the
 * link must change nothing.
 */

$token = (string) __get('guestClaimToken');
$done  = (string) __get('guestClaimDone');
?>
<div class="oe-guest">
    <?php if ($done === GuestAccount::JOINED) { ?>
        <p><?php echo osc_esc_html(_m('The orders placed with this e-mail are now in your account. Sign in to see them.')); ?></p>
        <div class="oe-actions">
            <a class="oe-btn oe-primary" href="<?php echo osc_esc_html(osc_user_login_url()); ?>"><?php echo osc_esc_html(_m('Sign in')); ?></a>
        </div>
    <?php } elseif ($done === GuestAccount::NONE) { ?>
        <p><?php echo osc_esc_html(_m('The account for this e-mail is not active, you are signed in to another account, or new accounts are closed. Your order stays on its page. Contact us if you need help.')); ?></p>
        <div class="oe-actions">
            <a class="oe-btn oe-secondary" href="<?php echo osc_esc_html(osc_contact_url()); ?>"><?php echo osc_esc_html(_m('Contact us')); ?></a>
        </div>
    <?php } else { ?>
        <p><?php echo osc_esc_html(_m('Press the button to finish. A new account goes on to set its password; an account you already have gets this e-mail\'s orders once you sign in to it.')); ?></p>
        <form class="nocsrf" method="post" action="<?php echo osc_esc_html(osc_base_url(true)); ?>"><?php echo \mindstellar\language\RequestLocale::formField(); ?>
            <?php echo osc_csrf_token_form(); ?>
            <input type="hidden" name="page" value="billing">
            <input type="hidden" name="action" value="guest_claim">
            <input type="hidden" name="t" value="<?php echo osc_esc_html($token); ?>">
            <div class="oe-actions">
                <button type="submit" class="oe-btn"><?php echo osc_esc_html(_m('Finish your account')); ?></button>
            </div>
        </form>
    <?php } ?>
</div>
