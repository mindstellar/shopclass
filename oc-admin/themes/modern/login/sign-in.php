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
<form name="loginform" id="loginform" action="<?php echo osc_esc_html($login['action']); ?>" method="post">
    <input type="hidden" name="page" value="login"/>
    <input type="hidden" name="action" value="login_post"/>
    <div class="form-floating mb-3">
        <input type="text" name="user" class="form-control" id="user_login"
               value="<?php echo $login['demo'] ? 'admin' : ''; ?>" size="20" placeholder="Enter your username">
        <label for="user_login"><?php _e('Username'); ?></label>
    </div>
    <div class="form-floating mb-3">
        <input type="password" name="password" id="user_pass" class="form-control" placeholder="Password"
               value="<?php echo $login['demo'] ? 'admin' : ''; ?>" size="20" autocomplete="off">
        <label for="user_pass"><?php _e('Password'); ?></label>
    </div>
    <?php osc_run_hook('login_admin_form'); ?>
    <?php if (count($login['locales']) > 1) { ?>
        <div class="form-floating mb-3">
            <select class="form-select" name="locale" id="user_language">
                <?php foreach ($login['locales'] as $code => $name) { ?>
                    <option value="<?php echo osc_esc_html($code); ?>"<?php
                    echo (string) $code === $login['locale'] ? ' selected="selected"' : ''; ?>><?php echo osc_esc_html($name); ?></option>
                <?php } ?>
            </select>
            <label for="user_language"><i class="bi bi-globe"></i> <?php _e('Choose Language'); ?></label>
        </div>
    <?php } else { ?>
        <input type="hidden" name="locale" value="<?php echo osc_esc_html((string) array_key_first($login['locales'])); ?>"/>
    <?php } ?>
    <div class="checkbox mb-3">
        <label>
            <input name="remember" type="checkbox" id="remember" value="1"> <?php _e('Remember me'); ?>
        </label>
    </div>
    <div class="mb-3">
        <a href="<?php echo osc_esc_html($login['recover_url']); ?>"
           title="<?php echo osc_esc_html(__('Forgot your password?')); ?>"><?php _e('Forgot your password?'); ?></a>
    </div>
    <?php osc_run_hook('admin_login_form'); ?>
    <?php if ($login['captcha']) { ?>
        <div class="mb-3">
            <?php osc_show_captcha('admin_login'); ?>
        </div>
    <?php } ?>
    <button class="w-100 btn btn-lg btn-primary" type="submit" name="submit"
            id="submit"><?php echo osc_esc_html(__('Sign in')); ?></button>
    <div class="mt-5 mb-3"><a href="<?php echo osc_esc_html($login['site_url']); ?>"
                              title="<?php echo osc_esc_html(sprintf(__('Back to %s'), $login['site_name'])); ?>">
            <i class="text-dark bi bi-arrow-left"></i> <?php echo osc_esc_html(sprintf(__('Back to %s'), $login['site_name'])); ?></a>
    </div>
</form>
