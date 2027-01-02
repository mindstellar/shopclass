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
 * The guest fields of a theme's checkout form, printed by osc_billing_guest_checkout_fields().
 * assets/osclass/guest-checkout.js reads the words and the post address from data-* on each piece.
 *
 * @var string $guestPart    '' for every piece, else 'signin', 'email' or 'notice'
 * @var string $guestReturn  where Sign in and Create an account come back to
 * @var string $guestCaptcha the security check's widget, '' with no provider
 */

require_once dirname(__DIR__, 2) . '/page-fn.php';
osc_gui_print_style();

$guestWords = array(
    'url'       => (string) osc_core_url('billing_guest_checkout'),
    'email-bad' => _m('Enter a valid e-mail address.'),
    'captcha'   => _m('Complete the security check, then place your order.'),
    'failed'    => _m('We could not place your order. Please try again.'),
    'offline'   => _m('You are offline. Check your connection and try again.'),
    'slow'      => _m('Too many tries. Wait a minute and try again.'),
    'bank-off'  => _m('Not available: this e-mail has an unpaid bank transfer order.'),
);
$guestData = '';
foreach ($guestWords as $guestName => $guestWord) {
    $guestData .= ' data-' . $guestName . '="' . osc_esc_html($guestWord) . '"';
}
$guestShows = static fn (string $piece): bool => $guestPart === '' || $guestPart === $piece;
$guestLogin = osc_user_login_url($guestReturn);
?>
<div class="osc-guest-checkout" data-guest-checkout<?php echo $guestData; ?>>
    <?php if ($guestShows('signin')) { ?>
        <p class="osc-guest-checkout-signin"><span><?php echo osc_esc_html(_m('Have an account? Sign in for a faster checkout.')); ?></span><a href="<?php echo osc_esc_html($guestLogin); ?>"><?php echo osc_esc_html(_m('Sign in')); ?></a></p>
    <?php } ?>
    <?php if ($guestShows('email')) { ?>
        <div class="osc-guest-checkout-email">
            <label class="osc-guest-checkout-label" for="osc-guest-checkout-email"><?php echo osc_esc_html(_m('E-mail')); ?></label>
            <input class="oe-input" id="osc-guest-checkout-email" type="email" name="email" value="" autocomplete="email" required data-guest-email aria-describedby="osc-guest-checkout-email-help osc-guest-checkout-email-err">
            <span class="osc-guest-checkout-help" id="osc-guest-checkout-email-help" data-guest-email-help><?php echo osc_esc_html(_m('Your order updates and a link to this order go here. No account needed.')); ?></span>
            <span class="osc-guest-checkout-err" id="osc-guest-checkout-email-err" data-guest-email-err hidden></span>
        </div>
    <?php } ?>
    <?php if ($guestShows('notice')) { ?>
        <div class="osc-guest-checkout-notice" data-guest-account role="status" hidden>
            <b data-guest-account-text></b>
            <p><?php echo osc_esc_html(_m('Sign in or create an account to get these items. Your cart stays as it is.')); ?></p>
            <div class="oe-actions">
                <a class="oe-btn" href="<?php echo osc_esc_html($guestLogin); ?>"><?php echo osc_esc_html(_m('Sign in')); ?></a>
                <a class="oe-btn oe-secondary" href="<?php echo osc_esc_html(osc_register_account_url($guestReturn)); ?>"><?php echo osc_esc_html(_m('Create an account')); ?></a>
            </div>
        </div>
        <?php if (trim($guestCaptcha) !== '') { ?>
            <div class="osc-guest-checkout-captcha" data-guest-captcha>
                <span class="osc-guest-checkout-captcha-label"><?php echo osc_esc_html(_m('Security check')); ?></span>
                <?php echo $guestCaptcha; ?>
            </div>
        <?php } ?>
    <?php } ?>
</div>
