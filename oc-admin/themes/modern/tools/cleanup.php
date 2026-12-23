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

$running     = \mindstellar\job\CleanupJobs::isRunning();
$history     = View::getInstance()->_get('cleanup_history') ?: array();
$sampleText  = osc_mode_text(
    __('Deletes the sample listings the installer added, with their photos, fields and field groups. Your own listings lose what they hold in those fields. Categories stay.'),
    __('Deletes the sample products the installer added, with their photos, fields and field groups. Your own products lose what they hold in those fields. Categories stay.')
);

osc_admin_page(array(
    'section' => __('Tools'),
    'title'   => __('Cleanup'),
    'docs'    => 'use/backups-and-maintenance/#cleanup',
    'help'    => __('Remove stale content in bulk — expired, unactivated, spam, blocked and '
                    . 'reported listings, and unactivated users. Choose what to clean and how old '
                    . 'it must be, then run it now or let the daily task handle it.'),
    'heading' => __('Cleanup'),
    'buttons' => array(array(
        'label'   => __('Run cleanup now'),
        'icon'    => 'bi-trash3',
        'variant' => 'outline-danger',
        'attrs'   => array('data-osc-dialog-open' => '#cleanup-run-dialog'),
    )),
));
osc_current_admin_theme_path('parts/header.php');
osc_admin_body_open(); ?>

    <p class="text-muted">
        <?php if ($running) {
            osc_admin_status('active', __('Running'));
            echo ' ';
            _e('Cleanup is running in the background. Reload this page to see the counts go down.');
        } else { ?>
            <?php if ($history !== array()) {
                printf(__('Enabled rules run once a day. The last cleanup finished %s.'), osc_admin_when($history[0]['dt_date']));
            } else {
                _e('Enabled rules run once a day.');
            }
        } ?>
    </p>

    <?php $form = __get('cleanup_form');
    osc_admin_settings_form($form['id'], $form); ?>

    <?php if (__get('sample_present')) { ?>
        <?php osc_admin_section(__('Sample data'), array('intro' => $sampleText)); ?>
        <div><button type="button" class="btn btn-sm btn-outline-danger" data-osc-dialog-open="#sample-remove-dialog"><?php _e('Remove sample data'); ?></button></div>
        <?php osc_admin_section_close(); ?>
    <?php } ?>

    <?php osc_admin_section(__('Recent cleanups')); ?>
    <?php if ($history === array()) { ?>
        <?php osc_admin_empty(array('title' => __('Nothing has been cleaned up yet.'))); ?>
    <?php } else { ?>
        <?php
        $tableRows = array();
        foreach ($history as $entry) {
            $tableRows[] = array(
                'when'    => array('html' => osc_admin_when($entry['dt_date']), 'class' => 'text-nowrap'),
                'details' => (string) $entry['s_data'],
            );
        }
        osc_admin_table(array(
            'when'    => __('When'),
            'details' => __('Details'),
        ), $tableRows, array('attrs' => array('style' => 'min-width:30rem')));
        ?>
    <?php } ?>
    <?php osc_admin_section_close(); ?>
<?php osc_admin_body_close(); ?>

    <?php osc_admin_confirm_dialog(array(
            'id'      => 'cleanup-run-dialog',
            'method'  => 'post',
            'fields'  => array('page' => 'tools', 'action' => 'cleanup_run'),
            'title'   => __('Run cleanup now?'),
            'text'    => __("This permanently deletes the matching listings, users and profile pictures for every enabled rule. It runs in the background. This can't be undone."),
            'confirm' => __('Delete matching items'),
        )); ?>
    <?php if (__get('sample_present')) {
        osc_admin_confirm_dialog(array(
            'id'      => 'sample-remove-dialog',
            'method'  => 'post',
            'fields'  => array('page' => 'items', 'action' => 'remove_sample'),
            'title'   => __('Remove sample data?'),
            'text'    => $sampleText . ' ' . __("This can't be undone."),
            'confirm' => __('Remove sample data'),
        ));
    } ?>
<?php osc_current_admin_theme_path('parts/footer.php'); ?>
