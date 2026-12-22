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
 * Dashboard body: the listings and users chart. The chart script is the page's; this prints its box
 * and the links. `$widget['data']['links']` is a list of `{label, url}`; the two statistics pages are the default.
 */

/** @var array<string,mixed> $widget */
$links = $widget['data']['links'] ?? null;
if (!is_array($links) || $links === array()) {
    $links = array(
        array('label' => osc_mode_text(__('Listing statistics'), __('Product statistics')), 'url' => osc_admin_base_url(true) . '?page=stats&action=items'),
        array('label' => __('User statistics'), 'url' => osc_admin_base_url(true) . '?page=stats&action=users'),
    );
}
?>
<div id="widget-box-stats-listings" class="widget-box-stats">
    <div id="placeholder-listing" class="graph-placeholder" height="120"></div>
    <?php foreach ($links as $link) { ?>
    <a href="<?php echo osc_esc_html((string) $link['url']); ?>" class="btn btn-sm btn-dim"><?php echo osc_esc_html((string) $link['label']); ?></a>
    <?php } ?>
</div>
