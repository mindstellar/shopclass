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

use mindstellar\admin\ui\Field;

$slotId = (string) __get('slot_id');
$field  = (array) __get('slot_field');
$saved  = (array) __get('slot_saved');
$rules  = (array) __get('slot_rules');
$modes  = \mindstellar\form\slot\FormSlotRegistry::modeWords();

$rows = array(
    'label'       => array(__('Label'), 'input'),
    'help'        => array(__('Help text'), 'textarea'),
    'placeholder' => array(__('Placeholder'), 'input'),
);

$tabs = Field::localeTabs('lbm_', static function (array $locale) use ($rows, $field, $saved): void {
    $code = (string) $locale['pk_c_code'];
    foreach ($rows as $word => [$label, $tag]) {
        if (!in_array($word, $field['words'], true)) {
            continue;
        }
        $id    = osc_esc_html('lb_' . $word . '_' . $code);
        $name  = osc_esc_html('words[' . $code . '][' . $word . ']');
        $value = osc_esc_html((string) ($saved['locale'][$code][$word] ?? ''));
        $hint  = match ($word) {
            'label'       => sprintf(osc_esc_html(__('Leave empty to use the default: %s')), '<span>' . osc_esc_html($field['label']) . '</span>'),
            'help'        => osc_esc_html(__('One short line shown under the field.')),
            'placeholder' => osc_esc_html(__('An example shown inside the empty box.')),
        };
        osc_admin_form_row_open($label, array('for' => 'lb_' . $word . '_' . $code));
        echo $tag === 'textarea'
            ? '<textarea id="' . $id . '" name="' . $name . '" class="form-control form-control-sm" rows="2" aria-describedby="' . $id . '_hint">' . $value . '</textarea>'
            : '<input type="text" id="' . $id . '" name="' . $name . '" value="' . $value . '" class="form-control form-control-sm" aria-describedby="' . $id . '_hint">';
        echo '<p class="help-inline" id="' . $id . '_hint">' . $hint . '</p>';
        osc_admin_form_row_close();
    }
}, array('class' => 'ui-osc-tabs osc-tab mt-1 lb-tabs'));
?>
<div class="card custom-field-frame lb-editor">
    <div class="form-horizontal">
        <form class="lb-form">
            <input type="hidden" name="slot" value="<?php echo osc_esc_html($slotId); ?>">
            <input type="hidden" name="field" value="<?php echo osc_esc_html((string) $field['name']); ?>">
            <h3 class="card-header"><?php echo osc_esc_html(sprintf(__('Edit %s'), $field['label'])); ?></h3>
            <fieldset>
                <div class="card-body">
                    <p class="cf-editor-note">
                        <i class="bi bi-lock-fill" aria-hidden="true"></i>
                        <span><?php _e('Built in. Every listing has this field, on every category.'); ?> <?php _e('You can change its words.'); ?></span>
                    </p>
                    <?php echo $tabs; ?>
                    <div class="form-row lb-show-row"<?php echo count($field['modes']) > 1 ? ' role="radiogroup" aria-labelledby="lb_show_label"' : ''; ?>>
                        <div class="form-label" id="lb_show_label"><?php _e('Show this field'); ?></div>
                        <div class="form-controls lb-show">
                            <?php if (count($field['modes']) < 2) { ?>
                                <p class="help-inline"><?php _e('Every listing needs this field, so it cannot be turned off.'); ?></p>
                            <?php } else {
                                foreach ($field['modes'] as $mode) { ?>
                                    <label><input type="radio" name="mode" value="<?php echo osc_esc_html($mode); ?>" class="form-check-input"<?php echo $rules['mode'] === $mode ? ' checked' : ''; ?>>
                                        <?php echo osc_esc_html($modes[$mode][0]); ?> <span class="lb-show-hint"><?php echo osc_esc_html($modes[$mode][1]); ?></span></label>
                                <?php }
                            } ?>
                            <?php if (isset($rules['level'])) { ?>
                                <div class="lb-rule" data-lb-when="required"<?php echo $rules['mode'] === 'required' ? '' : ' hidden'; ?>>
                                    <label for="lb_level"><?php _e('Ask for'); ?></label>
                                    <select id="lb_level" name="level" class="form-select form-select-sm">
                                        <?php foreach ($field['levels'] as $value => $text) { ?>
                                            <option value="<?php echo $value; ?>"<?php echo $rules['level'] === $value ? ' selected' : ''; ?>><?php echo osc_esc_html($text); ?></option>
                                        <?php } ?>
                                    </select>
                                </div>
                            <?php } ?>
                            <?php if (isset($rules['min'])) { ?>
                                <p class="help-inline lb-rule" data-lb-when="required"<?php echo $rules['mode'] === 'required' ? '' : ' hidden'; ?>>
                                    <?php printf(
                                        osc_esc_html(__('At least %1$d, set in %2$s.')),
                                        (int) $rules['min'],
                                        '<a href="' . osc_esc_html(osc_admin_base_url(true) . '?page=items&action=settings') . '">' . osc_esc_html(__('Listings → Settings')) . '</a>'
                                    ); ?>
                                </p>
                            <?php } ?>
                        </div>
                    </div>
                    <?php if (isset($rules['place_style'])) {
                        osc_admin_form_row_open(__('Location field'), array('for' => 'lb_place_style'));
                        osc_admin_select(array(
                            'row'      => false,
                            'id'       => 'lb_place_style',
                            'name'     => 'place_style',
                            'selected' => $rules['place_style'],
                            'options'  => array(
                                'single'   => __('One box that suggests places'),
                                'fields'   => __('Separate country, region and city boxes'),
                                'dropdown' => __('Dropdown lists'),
                            ),
                        ));
                        echo '<p class="help-inline">' . osc_esc_html(__('How the post and edit forms ask for the place. The admin form always uses one box.')) . '</p>';
                        osc_admin_form_row_close();
                        osc_admin_form_row_open(__('Only places from the list'));
                        echo '<input type="hidden" name="from_list" value="0">'
                            . '<label><input type="checkbox" name="from_list" value="1" class="form-check-input"' . ($rules['from_list'] === '1' ? ' checked' : '') . '> '
                            . osc_esc_html(__('Only places from the list')) . '</label>'
                            . '<p class="help-inline">' . osc_esc_html(__('Refuse a place typed by hand. Posters must pick their town or city from the suggestions, which the admin form has and themes that print the place field show.')) . '</p>';
                        osc_admin_form_row_close();
                    } ?>
                    <?php
                    $widthSaved = (string) ($saved['width'] ?? '');
                    $widthAuto  = sprintf(/* translators: %s is Full or Half */ __('Auto (%s)'), $field['width'] === 'half' ? __('Half') : __('Full'));
                    $cssClass   = (string) $rules['class'];
                    require __DIR__ . '/width_class.php';
                    ?>
                </div>
                <div class="card-footer form-actions">
                    <button type="submit" class="btn btn-submit"><?php _e('Save changes'); ?></button>
                    <button type="button" class="btn btn-dim" data-lb-cancel><?php _e('Cancel'); ?></button>
                </div>
            </fieldset>
        </form>
    </div>
</div>
<script>
    (function () {
        if (typeof oscInitTabs === 'function') { oscInitTabs(document); }
        var form = document.querySelector('.lb-editor .lb-form');
        if (!form) { return; }
        form.addEventListener('change', function () {
            var picked = form.querySelector('input[name="mode"]:checked');
            form.querySelectorAll('[data-lb-when]').forEach(function (row) { row.hidden = !picked || picked.value !== row.dataset.lbWhen; });
        });
        form.querySelector('[data-lb-cancel]').addEventListener('click', function () { window.cfCloseDrawer(); });
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            window.cfPostPanel(form, BASE + '?page=ajax&action=form_slot_field_post&' + CSRF, function (ret) {
                var chip = document.querySelector('.field-chip[data-builtin="' + CSS.escape(form.elements.field.value) + '"]');
                if (chip) {
                    chip.insertAdjacentHTML('afterend', ret.chip);
                    var fresh = chip.nextElementSibling;
                    chip.remove();
                    fresh.querySelector('.chip-edit').focus();
                }
                cfAnnounce(ret.ok);
            });
        });
    })();
</script>
