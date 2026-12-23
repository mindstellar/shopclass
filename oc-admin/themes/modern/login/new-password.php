<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
if (!defined('ABS_PATH')) {
    exit('ABS_PATH is not loaded. Direct access is not allowed.');
}
/** @var array<string, mixed> $login */

?>
<div class="alert alert-info">
    <?php _e('Type your new password'); ?>.
</div>
<form id="newpasswordform" action="<?php echo osc_esc_html($login['action']); ?>" method="post">
    <input type="hidden" name="page" value="login"/>
    <input type="hidden" name="action" value="forgot_post"/>
    <input type="hidden" name="adminId" value="<?php echo osc_esc_html((string) $login['admin_id']); ?>"/>
    <input type="hidden" name="code" value="<?php echo osc_esc_html($login['code']); ?>"/>
    <div class="form-floating mb-3">
        <input id="new_password" type="password" name="new_password" class="form-control"
               placeholder="<?php echo osc_esc_html(__('New password')); ?>"
               autocomplete="off" autofocus>
        <label for="new_password"><?php _e('New password'); ?></label>
    </div>
    <div class="form-floating mb-3">
        <input id="new_password2" type="password" name="new_password2" class="form-control"
               placeholder="<?php echo osc_esc_html(__('Repeat new password')); ?>"
               autocomplete="off">
        <label for="new_password2"><?php _e('Repeat new password'); ?></label>
    </div>
    <?php osc_run_hook('admin_forgot_form'); ?>
    <button class="w-100 btn btn-lg btn-primary" type="submit" name="submit"
            id="submit"><?php echo osc_esc_html(__('Change password')); ?></button>
    <div class="mt-5 mb-3"><a href="<?php echo osc_esc_html($login['site_url']); ?>"
                              title="<?php echo osc_esc_html(sprintf(__('Back to %s'), $login['site_name'])); ?>">
            <i class="text-dark bi bi-arrow-left"></i> <?php echo osc_esc_html(sprintf(__('Back to %s'), $login['site_name'])); ?></a>
    </div>
</form>
<p id="nav">
    <a title="<?php echo osc_esc_html(__('Sign in')); ?>" href="<?php echo osc_esc_html($login['sign_in_url']); ?>"><?php _e('Sign in'); ?></a>
</p>
