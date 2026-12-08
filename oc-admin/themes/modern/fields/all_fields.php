<?php if (!defined('OC_ADMIN')) {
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

// Forms > All fields: every custom field in one table, with the forms that hold it. A name opens the field editor in the side pane.
require_once __DIR__ . '/parts.php';

osc_register_script('admin-forms', osc_asset_url_versioned(osc_current_admin_theme_js_url('forms.js')), array('admin-osc'));
osc_register_script('admin-forms-fields', osc_asset_url_versioned(osc_current_admin_theme_js_url('forms-fields.js')), array('admin-forms'));
osc_enqueue_script('admin-forms-fields');

$fields   = (array) __get('fields');
$forms    = (array) __get('groups');
$catNames = (array) __get('category_names');

osc_admin_page(array(
    'section' => __('Forms'),
    'heading' => __('Manage forms'),
    'title'   => __('Manage forms'),
));

$membership = new \mindstellar\form\builder\FormMembership($forms);
$rows       = array();
$unplaced   = array();
$filters    = 0;
foreach ($fields as $f) {
    $id      = (int) $f['pk_i_id'];
    $inForms = $membership->namesOf($id);
    $filter  = !empty($f['b_searchable']);
    $rows[]  = array('id' => $id, 'name' => (string) $f['s_name'], 'type' => cfields_type_label(osc_field_resolve_type($f)), 'forms' => $inForms, 'filter' => $filter);
    if ($inForms === array()) {
        $unplaced[] = (string) $f['s_name'];
    }
    $filters += $filter ? 1 : 0;
}
$total   = count($rows);
$counts  = implode(' · ', array(
    sprintf(_n('%d field', '%d fields', $total), $total),
    sprintf(__('%d in a form'), $total - count($unplaced)),
    sprintf(__('%d in no form'), count($unplaced)),
    sprintf(_n('%d search filter', '%d search filters', $filters), $filters),
));
$summary = '<p class="fb-summary">' . osc_esc_html($counts) . '</p>'
    . cfields_ui_sec(
        __('Not in any form'),
        $unplaced === array() ? cfields_ui_quiet(__('Every field is in a form.')) : cfields_ui_quiet(__('These show on no listing.')) . cfields_ui_chips($unplaced)
    );

$config = cfields_config($fields, $membership, $catNames);
$slots  = \mindstellar\form\slot\FormSlotRegistry::getInstance()->all();

osc_current_admin_theme_path('parts/header.php');
osc_admin_body_open(array('id' => 'forms-page', 'class' => 'forms-page'));
cfields_page_head('fields', count($slots) + count($forms), $total);
?>

    <div class="fb-layout">
        <?php cfields_nav(cfields_form_nav_items($slots, $forms, $catNames), 'fields', $total); ?>

        <div class="fb-main">
            <div class="fb-fields-tools">
                <label class="fb-search"><span class="visually-hidden"><?php _e('Find a field'); ?></span>
                    <?php echo cfields_ui_icon('bi-search'); ?>
                    <input type="search" class="form-control form-control-sm" id="fb-fields-search" autocomplete="off" placeholder="<?php echo osc_esc_html(__('Find a field')); ?>">
                </label>
                <?php echo cfields_ui_select('fb-fields-show', '', array(
                    'all'    => sprintf(__('All fields (%d)'), $total),
                    'none'   => sprintf(__('In no form (%d)'), count($unplaced)),
                    'filter' => sprintf(__('Search filters (%d)'), $filters),
                ), 'all', array('aria-label' => __('Show'))); ?>
            </div>
            <?php echo $total === 0 ? cfields_ui_quiet(__('No fields yet.')) : cfields_ui_fields_table($rows); ?>
            <p class="fb-quiet" id="fb-fields-empty" hidden><?php echo osc_esc_html(__('Nothing matches.')); ?></p>
        </div>

        <aside class="fb-pane" id="fb-pane" aria-labelledby="fb-pane-title">
            <?php echo cfields_ui_pane_head(__('All fields'), __('Every field you have made'), false)
                . cfields_ui_pane_panels($summary, false); ?>
        </aside>
    </div>

    <script type="application/json" id="fb-config"><?php echo json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?></script>
    <div id="cf-live" class="visually-hidden" role="status" aria-live="polite"></div>
    <?php osc_admin_body_close();
osc_admin_confirm_dialog(array(
    'id'         => 'deleteModal',
    'form'       => false,
    'attrs'      => array('data-field-id' => ''),
    'title'      => __('Delete field'),
    'text'       => __('This deletes the field definition and removes it from every form. Continue?'),
    'confirm'    => __('Delete'),
    'confirm_id' => 'deleteSubmit',
));
osc_admin_confirm_dialog(array(
    'id'         => 'discardModal',
    'form'       => false,
    'tone'       => 'plain',
    'title'      => __('Discard your changes?'),
    'cancel'     => __('Keep editing'),
    'confirm'    => __('Discard'),
    'confirm_id' => 'discardSubmit',
));
osc_current_admin_theme_path('parts/footer.php'); ?>
