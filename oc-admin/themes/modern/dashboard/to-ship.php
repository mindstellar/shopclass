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

/** @var array<string,mixed> $widget */
/** Dashboard body: orders to ship. `$widget['data']` has `orders` (`order` and `buyer`) and `url`. */
$data   = is_array($widget['data'] ?? null) ? $widget['data'] : array();
$orders = is_array($data['orders'] ?? null) ? $data['orders'] : array();
$url    = (string) ($data['url'] ?? osc_admin_base_url(true) . '?page=billing&toShip=1');
if ($orders === array()) {
    osc_admin_empty(array('title' => __('Nothing to ship.')));

    return;
}
?>
<ul class="dash-system">
    <?php foreach ($orders as ['order' => $order, 'buyer' => $buyer]) { ?>
        <li class="dash-system-row dash-ship-row">
            <a href="<?php echo osc_esc_html(osc_admin_billing_order_url($order->getId())); ?>"><?php echo osc_esc_html(\mindstellar\billing\Receipts::number($order)); ?></a>
            <span class="dash-system-label"><?php echo osc_esc_html($buyer); ?></span>
            <span class="dash-system-value"><?php echo osc_esc_html(osc_admin_money($order->getAmount(), $order->getCurrency())); ?></span>
            <span class="dash-ship-age"><?php echo osc_esc_html(osc_admin_duration(time() - (int) strtotime($order->getDate()))); ?></span>
        </li>
    <?php } ?>
</ul>
<a href="<?php echo osc_esc_html($url); ?>" class="btn btn-sm btn-dim"><?php _e('See all'); ?></a>
