<?php if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2014 Osclass (original work, licensed under the Apache License 2.0)
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. The original
 * Osclass code it derives from was licensed under the Apache License 2.0.
 * See LICENSE (GPL-3.0) and LICENSE-APACHE (Apache-2.0).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

$maintenance = file_exists(osc_base_path() . '.maintenance');

/**
 * Filter callback for `render-wrapper`: the CSS class the page wrapper renders with.
 *
 * @return string
 */
function render_offset()
{
    return 'row-offset';
}


osc_admin_page(array(
    'section' => __('Tools'),
    'heading' => __('Maintenance'),
    'title'   => __('Maintenance'),
    'docs'    => 'use/backups-and-maintenance/#maintenance-mode',
    'help'    => __('Put a banner on the site while you work, or take the public site down with HTTP 503. Signed-in admins always stay in.'),
));

osc_current_admin_theme_path('parts/header.php');
osc_admin_body_open(array('id' => 'backup-setting')); ?>
        <?php osc_admin_action_section(array(
    'intro'     => __('While maintenance mode is on, signed-in admins can still use the site. Everyone else either sees the banner below, or an HTTP 503 page if the public site is blocked.'),
    'body_html' => \mindstellar\admin\ui\Form::callout(
        $maintenance ? 'danger' : 'success',
        sprintf(__('Maintenance mode is: <strong>%s</strong>'), ($maintenance ? __('ON') : __('OFF'))),
        array('html' => true, 'block' => false)
    ),
    'actions'   => array(
        array(
            'label'   => $maintenance ? __('Disable maintenance mode') : __('Enable maintenance mode'),
            'variant' => 'primary',
            'url'     => osc_admin_base_url(true) . '?page=tools&action=maintenance&mode='
                . ($maintenance ? 'off' : 'on') . '&' . osc_csrf_token_url(),
        ),
    ),
)); ?>

        <?php osc_admin_section(__('Visitors')); ?>
        <?php $form = __get('maintenance_form');
        osc_admin_settings_form($form['id'], $form); ?>
        <?php osc_admin_section_close(); ?>
<?php osc_admin_body_close(); ?>
<?php osc_current_admin_theme_path('parts/footer.php'); ?>
