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

require_once __DIR__ . '/parts.php';

osc_enqueue_script('sortablejs');
osc_register_script('admin-forms', osc_asset_url_versioned(osc_current_admin_theme_js_url('forms.js')), array('admin-osc'));
osc_register_script('admin-forms-add', osc_asset_url_versioned(osc_current_admin_theme_js_url('forms-add.js')), array('admin-forms'));
osc_register_script('admin-forms-list', osc_asset_url_versioned(osc_current_admin_theme_js_url('forms-list.js')), array('admin-forms-add', 'sortablejs'));
osc_enqueue_script('admin-forms-list');

$fields    = (array) __get('fields');
$forms     = (array) __get('groups');
$catNames  = (array) __get('category_names');
$looseCats = (array) __get('loose_field_categories');

osc_admin_page(array(
    'section' => __('Forms'),
    'heading' => __('Manage forms'),
    'title'   => __('Manage forms'),
));

// Which forms hold each field, for the "Also in ..." line and the Add field popover.
$fieldsById = array();
foreach ($fields as $f) {
    $fieldsById[(int) $f['pk_i_id']] = $f;
}
$byField = cfields_forms_by_field($forms);

$builtins = \mindstellar\form\FormRegistry::getInstance()->all();
$settings = new \mindstellar\form\FormSettings();

// Per form its summary part, in screen order (built-in forms first).
$summaries = array();
foreach ($builtins as $builtinId => $spec) {
    $required = 0;
    foreach (array_keys($spec['fields']) as $name) {
        $required += $settings->mode($builtinId, $name) === 'required' ? 1 : 0;
    }
    $summaries['builtin-' . $builtinId] = cfields_summary_part((string) $spec['title'], count($spec['fields']), $required, array(ucfirst((string) ($spec['applies'] ?? ''))));
}
$rowsByForm = array();
foreach ($forms as $form) {
    $fid      = (int) $form['pk_i_id'];
    $rowsHtml = '';
    $required = 0;
    foreach ((array) $form['field_ids'] as $fieldId) {
        if (isset($fieldsById[(int) $fieldId])) {
            $rowsHtml .= cfields_field_row($fieldsById[(int) $fieldId], array_diff_key($byField[(int) $fieldId] ?? array(), array($fid => true)));
            $required += empty($fieldsById[(int) $fieldId]['b_required']) ? 0 : 1;
        }
    }
    $rowsByForm[$fid]          = $rowsHtml;
    $summaries['form-' . $fid] = cfields_summary_part((string) $form['s_name'], count($form['field_ids']), $required, cfields_category_names((array) $form['category_ids'], $catNames), (string) $fid);
}

$config = cfields_config($fields, $forms, $catNames);

osc_current_admin_theme_path('parts/header.php');
osc_admin_body_open(array('id' => 'forms-page', 'class' => 'forms-page'));

$looseCount = count($looseCats);
if ($looseCount > 0) {
    osc_admin_callout('info', '<strong>' . osc_esc_html(sprintf(
        _n(
            '%d field from before Forms is attached straight to categories.',
            '%d fields from before Forms are attached straight to categories.',
            $looseCount
        ),
        $looseCount
    )) . '</strong> ' . osc_esc_html(__('They still show on those listings, but you can only manage them once they are in a form. Move them in — grouped by the categories they share — without changing where any of them appears.'))
        . ' <button type="button" class="btn btn-primary btn-sm" id="migrate-legacy-button"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i> '
        . osc_esc_html(__('Move into forms')) . '</button>', array('html' => true, 'id' => 'fb-legacy'));
} ?>

    <?php cfields_page_head('forms', count($builtins) + count($forms), count($fields)); ?>

    <div class="fb-layout">
        <?php cfields_nav(cfields_form_nav_items($builtins, $forms, $catNames, (string) array_key_first($summaries)), 'forms', count($fields)); ?>

        <div class="fb-main">
            <div class="fb-list" id="forms-list">
                <?php include __DIR__ . '/builtin_card.php';
foreach ($forms as $form) {
    echo cfields_form_card($form, $rowsByForm[(int) $form['pk_i_id']], $catNames);
}
if ($forms === array()) {
    echo cfields_ui_quiet(__('No forms yet. Create one to add your own fields.'));
} ?>
            </div>
        </div>

        <aside class="fb-pane" id="fb-pane" aria-labelledby="fb-pane-title">
            <?php echo cfields_ui_pane_head(__('Summary'), __('Click a field to edit it'), false); ?>
            <?php echo cfields_ui_pane_panels('<div data-fb-summary-host>' . ($summaries[array_key_first($summaries)] ?? '') . '</div>'
                . cfields_ui_sec(__('How forms work'), '<ol class="fb-steps"><li>' . osc_esc_html(__('Each form is one section of the post-a-listing page.')) . '</li><li>'
                . osc_esc_html(__('Choose its categories. It shows only when a poster picks one of them.')) . '</li><li>'
                . osc_esc_html(__('A field can sit in several forms. Editing it changes it everywhere.')) . '</li></ol>')); ?>
        </aside>
    </div>

    <?php foreach ($summaries as $key => $html) { ?>
    <template data-fb-summary="<?php echo osc_esc_html($key); ?>"><?php echo $html; ?></template>
    <?php } ?>
    <template data-fb-summary="form-0"><?php echo cfields_summary_part('', 0, 0, array(), '0'); ?></template>
    <?php $blank = array('pk_i_id' => '__id__', 's_name' => '__name__', 'field_ids' => array(), 'category_ids' => array()); ?>
    <template id="fb-tpl-card"><?php echo cfields_form_card($blank, '', array()); ?></template>
    <template id="fb-tpl-nav"><?php echo cfields_ui_nav_item(cfields_form_nav_items(array(), array($blank), array())[0]); ?></template>
    <template id="fb-tpl-row"><?php echo cfields_ui_row(array('id' => '__id__', 'name' => '__name__', 'type' => '__type__', 'mode' => 'optional')); ?></template>
    <template id="fb-tpl-pop"><?php echo cfields_ui_pop(); ?></template>
    <script type="application/json" id="fb-config"><?php echo json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?></script>
    <div id="cf-live" class="visually-hidden" role="status" aria-live="polite"></div>
    <?php osc_admin_body_close(); ?>

    <dialog id="addDialog" class="osc-dialog fb-dialog">
        <form id="addDialogForm" novalidate>
            <div class="osc-dialog-body fb-fields">
                <p class="osc-dialog-title"><span class="osc-dialog-title-text"></span></p>
                <?php echo cfields_ui_field(__('Name'), cfields_ui_input('addDialogName', 'group_name', '', array('maxlength' => '255', 'autocomplete' => 'off', 'class' => 'form-control')), __('Shown as the section heading on the listing form.'), 'addDialogName')
                    . cfields_ui_cat_field((array) __get('category_tree'), array()); ?>
                <p class="text-danger mb-0" id="addDialogError" role="alert" hidden></p>
            </div>
            <div class="osc-dialog-actions">
                <?php echo cfields_ui_btn('cancel', __('Cancel'), array('data-osc-dialog-close' => true)) . cfields_ui_btn('save', __('Create form'), array('type' => 'submit')); ?>
            </div>
        </form>
    </dialog>
    <?php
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
    'id'         => 'deleteGroupModal',
    'form'       => false,
    'attrs'      => array('data-group-id' => ''),
    'title'      => __('Delete form'),
    'text'       => __('Deleting the form keeps its fields but removes the form and its category assignment. Continue?'),
    'confirm'    => __('Delete'),
    'confirm_id' => 'deleteGroupSubmit',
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
