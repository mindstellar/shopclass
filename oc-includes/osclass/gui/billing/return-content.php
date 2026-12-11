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
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\ReturnView;

/**
 * Core's return page for one of the buyer's orders: the return's status, then the form or why
 * there is none. Registered as the 'billing/return' render target; CWebBilling checked the owner.
 */

require_once dirname(__DIR__) . '/page-fn.php';

$returnPage = __get('returnOrder');
if (!$returnPage instanceof Order) {
    return;
}
$returnRule = ReturnPolicy::of($returnPage);
?>
<div class="oe-account">
<div class="oe-account-main">
<div class="oe-bill">
    <?php osc_show_flash_message(); ?>
    <?php osc_gui_panel_open('', 'oe-bill-card oe-return-panel', '', 'div'); ?>
        <p class="oe-muted"><?php echo osc_esc_html(sprintf(_m('Order %1$s, placed %2$s'), Receipts::number($returnPage), osc_format_date($returnPage->getDate()))); ?></p>
        <?php osc_billing_return_status($returnPage->getId()); ?>
        <?php if ($returnRule->allowed()) {
            osc_billing_return_form($returnPage->getId());
        } elseif ($returnRule->until() !== null && time() > $returnRule->until()) { ?>
            <p class="ret-window"><?php echo osc_esc_html(sprintf(_m('Returns for this order closed on %s.'), ReturnView::date((int) $returnRule->until()))); ?></p>
        <?php } elseif ($returnPage->openReturn() === null) { ?>
            <p class="ret-window"><?php echo osc_esc_html($returnRule->why()); ?></p>
        <?php } ?>
    <?php osc_gui_panel_close('div'); ?>
    <p class="oe-muted oe-bill-sub"><a href="<?php echo osc_esc_html(osc_billing_orders_url()); ?>"><?php echo osc_esc_html(_m('All your orders')); ?></a></p>
</div>
</div>

<?php require ABS_PATH . 'oc-includes/osclass/gui/account/nav.php'; ?>
</div>
