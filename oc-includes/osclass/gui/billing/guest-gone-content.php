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
 * What a guest order link shows when it opens nothing: a wrong or old key, a missing order, or one
 * that joined an account. The same for each, so the page tells nothing about the order.
 */
?>
<div class="oe-guest">
    <p><?php echo osc_esc_html(_m('This order now belongs to an account, or the link is too old. Sign in to see it. If you never made an account, ask us and we will send a new link.')); ?></p>
    <div class="oe-actions">
        <a class="oe-btn oe-primary" href="<?php echo osc_esc_html(osc_user_login_url()); ?>"><?php echo osc_esc_html(_m('Sign in')); ?></a>
        <a class="oe-btn oe-secondary" href="<?php echo osc_esc_html(osc_contact_url()); ?>"><?php echo osc_esc_html(_m('Contact us')); ?></a>
    </div>
</div>
