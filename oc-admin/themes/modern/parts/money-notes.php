<?php if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The money warnings the Currencies screen and the payment methods tab share, from the
 * `money_gaps` view variable (CurrencyService::moneyGaps()).
 */

$gaps  = (array) __get('money_gaps');
$admin = osc_admin_base_url(true);
$notes = array();
if (!empty($gaps['unpaid'])) {
    $code = (string) $gaps['unpaid'];
    if (osc_is_shop_mode()) {
        $text = !empty($gaps['manual'])
            ? __('No online payment method takes %s. Shoppers can pay by bank transfer or cash on delivery only.')
            : __('No online payment method takes %s. Shoppers cannot pay.');
    } else {
        $text = !empty($gaps['manual'])
            ? __('No online payment method takes %s. Sellers can pay by bank transfer only.')
            : __('No online payment method takes %s. Sellers cannot pay.');
    }
    $notes[] = array(sprintf($text, $code), $admin . '?page=settings&action=billing&tab=methods', __('Payment methods'));
}
foreach ((array) ($gaps['outside'] ?? array()) as $code => $count) {
    $notes[] = array(
        sprintf(_n('%1$d product is priced in %2$s, not the site currency. A cart cannot mix currencies.', '%1$d products are priced in %2$s, not the site currency. A cart cannot mix currencies.', (int) $count), (int) $count, (string) $code),
        $admin . '?page=items&currency=' . rawurlencode((string) $code),
        sprintf(_n('Show the product', 'Show the %d products', (int) $count), (int) $count),
    );
}
if ($notes !== array()) { ?>
    <div class="money-notes">
    <?php foreach ($notes as [$text, $link, $label]) { ?>
        <div class="money-note is-warn" role="note">
            <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
            <div><p><?php echo osc_esc_html($text); ?> <a href="<?php echo osc_esc_html($link); ?>"><?php echo osc_esc_html($label); ?></a></p></div>
        </div>
    <?php } ?>
    </div>
<?php }
