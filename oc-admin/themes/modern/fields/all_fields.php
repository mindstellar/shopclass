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
osc_register_script('admin-forms-add', osc_asset_url_versioned(osc_current_admin_theme_js_url('forms-add.js')), array('admin-forms'));
osc_register_script('admin-forms-fields', osc_asset_url_versioned(osc_current_admin_theme_js_url('forms-fields.js')), array('admin-forms-add'));
osc_enqueue_script('admin-forms-fields');

$fields   = (array) __get('fields');
$forms    = (array) __get('groups');
$catNames = (array) __get('category_names');

osc_admin_page(array(
    'section' => __('Forms'),
    'heading' => __('Manage forms'),
    'title'   => __('Manage forms'),
));

$byField  = cfields_forms_by_field($forms);
$rows     = array();
$unplaced = array();
$filters  = 0;
foreach ($fields as $f) {
    $id      = (int) $f['pk_i_id'];
    $inForms = $byField[$id] ?? array();
    $filter  = !empty($f['b_searchable']);
    $rows[]  = array('id' => $id, 'name' => (string) $f['s_name'], 'type' => \mindstellar\fields\FieldTypeRegistry::label(osc_field_resolve_type($f)), 'forms' => $inForms, 'filter' => $filter, 'position' => (int) ($f['i_position'] ?? 0));
    if ($inForms === array()) {
        $unplaced[] = (string) $f['s_name'];
    }
    $filters += $filter ? 1 : 0;
}
$total   = count($rows);
$numbers = array('total' => $total, 'placed' => $total - count($unplaced), 'unplaced' => count($unplaced), 'filters' => $filters);
// An element with one of the numbers in its text. The script fills in a new number from data-fb-text.
$counted = static function (string $tag, string $key, callable $text, array $attrs = array()) use ($numbers): string {
    $attrs += array('data-fb-count' => $key, 'data-fb-text' => json_encode(\mindstellar\admin\AdminText::pluralForms($text), JSON_UNESCAPED_UNICODE));

    return '<' . $tag . cfields_ui_attrs($attrs) . '>' . osc_esc_html(sprintf($text($numbers[$key]), $numbers[$key])) . '</' . $tag . '>';
};
$summary = '<p class="fb-summary">' . implode(' · ', array(
    $counted('span', 'total', static fn (int $n): string => _n('%d field', '%d fields', $n)),
    $counted('span', 'placed', static fn (): string => __('%d in a form')),
    $counted('span', 'unplaced', static fn (): string => __('%d in no form')),
    $counted('span', 'filters', static fn (int $n): string => _n('%d search filter', '%d search filters', $n)),
)) . '</p>' . cfields_ui_sec(
    __('Not in any form'),
    '<div data-fb-unplaced' . ($unplaced === array() ? ' hidden' : '') . '>' . cfields_ui_quiet(__('These show on no listing.')) . cfields_ui_chips($unplaced) . '</div>'
        . '<div data-fb-all-placed' . ($unplaced === array() ? '' : ' hidden') . '>' . cfields_ui_quiet(__('Every field is in a form.')) . '</div>'
);

$config   = cfields_config($fields, $forms, $catNames);
$builtins = \mindstellar\form\FormRegistry::getInstance()->all();

osc_current_admin_theme_path('parts/header.php');
osc_admin_body_open(array('id' => 'forms-page', 'class' => 'forms-page'));
cfields_page_head('fields', count($builtins) + count($forms), $total);
?>

    <div class="fb-layout">
        <?php cfields_nav(cfields_form_nav_items($builtins, $forms, $catNames), 'fields', $total); ?>

        <div class="fb-main">
            <div class="fb-fields-tools">
                <label class="fb-search"><span class="visually-hidden"><?php _e('Find a field'); ?></span>
                    <?php echo cfields_ui_icon('bi-search'); ?>
                    <input type="search" class="form-control form-control-sm" id="fb-fields-search" autocomplete="off" placeholder="<?php echo osc_esc_html(__('Find a field')); ?>">
                </label>
                <select id="fb-fields-show" class="form-select form-select-sm" aria-label="<?php echo osc_esc_html(__('Show')); ?>">
                    <?php echo $counted('option', 'total', static fn (): string => __('All fields (%d)'), array('value' => 'all'))
                        . $counted('option', 'unplaced', static fn (): string => __('In no form (%d)'), array('value' => 'none'))
                        . $counted('option', 'filters', static fn (): string => __('Search filters (%d)'), array('value' => 'filter')); ?>
                </select>
            </div>
            <?php echo cfields_ui_fields_table($rows); ?>
            <p class="fb-quiet" id="fb-fields-none"<?php echo $total > 0 ? ' hidden' : ''; ?>><?php echo osc_esc_html(__('No fields yet.')); ?></p>
            <p class="fb-quiet" id="fb-fields-empty" hidden><?php echo osc_esc_html(__('Nothing matches.')); ?></p>
        </div>

        <aside class="fb-pane" id="fb-pane" aria-labelledby="fb-pane-title">
            <?php echo cfields_ui_pane_head(__('All fields'), __('Every field you have made'), false)
                . cfields_ui_pane_panels($summary, false); ?>
        </aside>
    </div>

    <template id="fb-tpl-field"><?php echo cfields_ui_fields_table(array(array('id' => '__id__', 'name' => '__name__', 'type' => '__type__', 'forms' => array(), 'filter' => false, 'position' => 0))); ?></template>
    <template id="fb-tpl-pop"><?php echo cfields_ui_pop(false); ?></template>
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
