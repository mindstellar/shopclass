<?php
if (!defined('ABS_PATH')) {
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
 * Account-delete confirm form -- markup only. The heading and the intro belong
 * to whatever wraps this (the theme's chrome, or core's shell), so neither is
 * printed here.
 *
 * CSRF is injected on shutdown for forms that are not marked nocsrf. The POST is
 * delete_post; this GET page does not delete anything.
 *
 * Wrapped in the account layout like every other account page: it is reached
 * from the account nav, and dropping the nav on the one destructive page left
 * the visitor no way back except the browser's own button.
 */
require __DIR__ . '/account/parts/frame-open.php';
?>
        <?php osc_show_flash_message(); ?>
        <?php osc_run_hook('account_page_before', 'user-delete_account'); ?>

        <form class="osc-user-delete-account" action="<?php echo osc_esc_html(osc_base_url(true)); ?>" method="post"><?php echo \mindstellar\language\RequestLocale::formField(); ?>
            <input type="hidden" name="page" value="user" />
            <input type="hidden" name="action" value="delete_post" />
            <?php osc_gui_field('osc-delete-account-password', _m('Password'), '<input class="oe-input" id="osc-delete-account-password" type="password" name="password"'
                . ' autocomplete="current-password" required />'); ?>
            <?php osc_gui_actions(array(
                array('label' => _m('Delete my account'), 'style' => 'danger'),
                array('label' => _m('Cancel'), 'href' => osc_user_profile_url(), 'style' => 'link', 'class' => 'oe-muted'),
            )); ?>
        </form>

        <?php osc_run_hook('account_page_after', 'user-delete_account'); ?>
<?php require __DIR__ . '/account/parts/frame-close.php'; ?>
