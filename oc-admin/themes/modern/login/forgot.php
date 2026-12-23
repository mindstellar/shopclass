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
    <?php _e('Please enter your username or email address'); ?>.<br/>
    <?php _e('You will receive a link to set a new password by email.'); ?>
</div>
<form id="recoverform" name="recoverform" action="<?php echo osc_esc_html($login['action']); ?>" method="post">
    <input type="hidden" name="page" value="login"/>
    <input type="hidden" name="action" value="recover_post"/>
    <div class="form-floating mb-3">
        <input type="text" name="email" class="form-control" id="user_email" value="" size="20" tabindex="10"
               placeholder="<?php echo osc_esc_html(__('Email')); ?>" autofocus>
        <label for="user_email"><?php _e('Email'); ?></label>
    </div>
    <?php if ($login['captcha']) { ?>
        <?php osc_show_captcha(); ?>
    <?php } ?>
    <?php osc_run_hook('admin_forgot_password_form'); ?>
    <button class="w-100 btn btn-lg btn-primary" type="submit" name="submit" id="submit"><?php
        echo osc_esc_html(__('Get new password')); ?></button>
    <div class="mt-5 mb-3"><a href="<?php echo osc_esc_html($login['site_url']); ?>"
                              title="<?php echo osc_esc_html(sprintf(__('Back to %s'), $login['site_name'])); ?>">
            <i class="text-dark bi bi-arrow-left"></i> <?php echo osc_esc_html(sprintf(__('Back to %s'), $login['site_name'])); ?></a>
    </div>
</form>
<p id="nav">
    <a title="<?php echo osc_esc_html(__('Sign in')); ?>" href="<?php echo osc_esc_html($login['sign_in_url']); ?>"><?php _e('Sign in'); ?></a>
</p>
