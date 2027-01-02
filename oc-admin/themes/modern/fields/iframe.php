<?php

if (!defined('OC_ADMIN')) {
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

// The editor for one custom field, shown in the Forms screen's side pane. The pane's JS posts it to field_categories_post.
// An element with data-fb-types is shown only for those field types.
require_once __DIR__ . '/ui.php';

use mindstellar\admin\ui\Field as UiField;
use mindstellar\admin\ui\RuleText;
use mindstellar\fields\FieldTypeRegistry;
use mindstellar\form\FormRegistry;

$field      = (array) __get('field');
$allFields  = (array) __get('allFields');
$formCount  = (int) __get('form_count');
$form       = is_array(__get('form')) ? __get('form') : null;
$fieldId    = (int) ($field['pk_i_id'] ?? 0);
$typeId     = osc_field_resolve_type($field);
$modes      = FormRegistry::modeWords();
$required   = !empty($field['b_required']);
$meta       = !empty($field['s_meta']) ? (array) json_decode((string) $field['s_meta'], true) : array();
$cfg        = static fn (string $key): string => isset($field[$key]) && !is_array($field[$key]) ? (string) $field[$key] : '';

// The types that support each setting, so the pane can show only what the chosen type uses.
$typesFor = static function (array $keys): array {
    $types = array();
    foreach (osc_field_types() as $id => $spec) {
        if (array_intersect($keys, $spec['config'])) {
            $types[] = (string) $id;
        }
    }

    return $types;
};
$typed = static function (array $types) use ($typeId): string {
    return ' data-fb-types="' . osc_esc_html(implode(' ', $types)) . '"' . (in_array($typeId, $types, true) ? '' : ' hidden');
};
$configField = static function (string $key, string $label, string $hint = '', string $kind = 'text') use ($cfg, $typesFor, $typed): string {
    $attrs = $kind === 'number' ? array('type' => 'number', 'step' => 'any') : array();

    return cfields_ui_field($label, cfields_ui_input('fb_cfg_' . $key, 'cfg_' . $key, $cfg($key), $attrs), $hint, 'fb_cfg_' . $key, $typed($typesFor(array($key))));
};

// The saved rule and cascade, for the form and for the fold's value line.
$rules      = (array) ($field['rules'] ?? array());
$ruleAction = isset($rules['required_when']) ? 'required_when' : (isset($rules['show_when']) ? 'show_when' : '');
$ruleCond   = (array) ($rules[$ruleAction] ?? array());
$siblings   = array('' => __('Select a field'));
foreach ($allFields as $sibling) {
    if ((int) $sibling['pk_i_id'] !== $fieldId) {
        $siblings[$sibling['s_slug']] = $sibling['s_name'];
    }
}
$ruleLine = __('Always shown');
if ($ruleAction !== '' && isset($siblings[$ruleCond['field'] ?? ''])) {
    $ruleLine = RuleText::line($ruleAction, $ruleCond, (string) $siblings[$ruleCond['field']]);
}
$cascadeText = '';
foreach ((array) ($field['cascade_map'] ?? array()) as $parentValue => $opts) {
    $cascadeText .= $parentValue . ': ' . implode(', ', (array) $opts) . "\n";
}
$choiceTypes = array_keys(array_filter(osc_field_types(), static fn (array $spec): bool => $spec['has_options']));

$locales = UiField::siteLocales();
$open    = UiField::openLocaleOf($locales);
$picker  = array();
foreach ($locales as $locale) {
    $code          = (string) $locale['pk_c_code'];
    $picker[$code] = array((string) $locale['s_name'], ($field['locale'][$code]['s_name'] ?? '') !== '');
}

$body = '';
if ($formCount >= 1) {
    $body .= '<p class="fb-note"><i class="bi bi-info-circle" aria-hidden="true"></i><span>' . osc_esc_html(sprintf(_n(
        'This field is used in %d form. Changes here apply to that form.',
        'This field is used in %d forms. Changes here apply to all of them.',
        $formCount
    ), $formCount)) . '</span></p>';
}

// Basics
$basics = '';
foreach ($locales as $locale) {
    $code    = (string) $locale['pk_c_code'];
    $value   = $field['locale'][$code]['s_name'] ?? ($code === osc_language() ? (string) ($field['s_name'] ?? '') : '');
    $basics .= '<div data-fb-locale="' . osc_esc_html($code) . '"' . ($code === $open ? '' : ' hidden') . '>'
        . cfields_ui_field(__('Name'), cfields_ui_input('fb_name_' . $code, 'meta_s_name[' . $code . ']', (string) $value, array('placeholder' => __('Enter field name'))), '', 'fb_name_' . $code)
        . '</div>';
}
// A field whose plugin is off keeps its type, so the list has it too.
$typeOptions = array();
foreach (array_unique(array_merge(array_keys(osc_field_types()), array($typeId))) as $id) {
    $typeOptions[$id] = FieldTypeRegistry::label((string) $id);
}
$basics .= cfields_ui_field(__('Type'), cfields_ui_select('field_type', 'field_type', $typeOptions, $typeId, array('data-fb-type' => true)), '', 'field_type')
    . cfields_ui_field(
        __('Options'),
        cfields_ui_input('s_options', 's_options', html_entity_decode((string) ($field['s_options'] ?? ''))),
        __('Separate options with commas'),
        's_options',
        $typed($choiceTypes)
    )
    . cfields_ui_field(
        __('Show this field'),
        cfields_ui_segmented('field_required', array('1' => $modes['required'][0], '0' => $modes['optional'][0]), $required ? '1' : '0', __('Show this field'), array('1' => CFIELDS_UI_MODE_ICONS['required'], '0' => CFIELDS_UI_MODE_ICONS['optional'])),
        $modes[$required ? 'required' : 'optional'][1]
    )
    . cfields_ui_check('field_searchable', __('Offer as a search filter'), !empty($field['b_searchable']), __('Visitors can narrow a search by this field. A hidden field cannot be a filter.'))
    . $configField('min', __('Minimum'), '', 'number') . $configField('max', __('Maximum'), '', 'number') . $configField('step', __('Step'), '', 'number')
    . $configField('maxlength', __('Max length'), '', 'number') . $configField('rows', __('Rows'), '', 'number');
$body .= cfields_ui_sec(__('Basics'), $basics, count($picker) > 1 ? cfields_ui_lang($picker, $open) : '');

// Words posters see
$pages = array('' => __('No link'));
foreach (is_array(__get('pages')) ? __get('pages') : array() as $page) {
    $pages[$page['pk_i_id']] = (string) (osc_field($page, 's_title', osc_current_admin_locale()) ?: $page['s_internal_name']);
}
$body .= cfields_ui_sec(
    __('Words posters see'),
    $configField('help_text', __('Help text'), __('One short line shown under the field.'))
        . $configField('placeholder', __('Placeholder'), __('An example shown inside the empty box.'))
        . $configField('default', __('Default value'))
        . cfields_ui_field(__('Link to a page'), cfields_ui_select('fb_cfg_link_page', 'cfg_link_page', $pages, $cfg('link_page')), __('Its title shows as a link under the checkbox, such as your terms.'), 'fb_cfg_link_page', $typed($typesFor(array('link_page'))))
);

// When to show it
$body .= cfields_ui_fold(
    __('When to show it'),
    $ruleLine,
    '<input type="hidden" name="rule_other" value="' . (isset($rules['show_when'], $rules['required_when']) ? 'show_when' : '') . '">'
    . cfields_ui_field(__('Rule'), cfields_ui_select('cf_rule_action', 'rule_action', array('' => __('Always show'), 'show_when' => __('Show only when…'), 'required_when' => __('Required only when…')), $ruleAction), '', 'cf_rule_action')
    . cfields_ui_field(__('Field to check'), cfields_ui_select('cf_rule_field', 'rule_field', $siblings, (string) ($ruleCond['field'] ?? '')), '', 'cf_rule_field')
    . cfields_ui_field(__('Condition'), cfields_ui_select('cf_rule_op', 'rule_op', RuleText::ops(), (string) ($ruleCond['op'] ?? 'eq')), '', 'cf_rule_op')
    . cfields_ui_field(__('Value'), cfields_ui_input('cf_rule_value', 'rule_value', (string) ($ruleCond['value'] ?? '')), __('Not used for “is filled”.'), 'cf_rule_value')
    . cfields_ui_field(
        __('Cascading options'),
        cfields_ui_select('cfg_cascade_parent', 'cfg_cascade_parent', array('' => __('Not cascading')) + array_filter($siblings, static fn ($key): bool => $key !== '', ARRAY_FILTER_USE_KEY), $cfg('cascade_parent')),
        __('Filter this field\'s options by the value of a parent field.'),
        'cfg_cascade_parent',
        $typed($choiceTypes)
    )
    . cfields_ui_field(
        __('Option map'),
        '<textarea id="cfg_cascade_map" name="cfg_cascade_map" class="form-control form-control-sm" rows="4" placeholder="' . osc_esc_html("Toyota: Corolla, Camry, RAV4\nHonda: Civic, Accord") . '">' . osc_esc_html(rtrim($cascadeText)) . '</textarea>',
        __('One line per parent value: "ParentValue: option1, option2".'),
        'cfg_cascade_map',
        $typed($choiceTypes)
    )
);

// Layout and code
$widthSaved = (string) ($field['width'] ?? '');
$cssClass   = (string) ($field['class'] ?? '');
$body      .= cfields_ui_fold(
    __('Layout and code'),
    cfields_ui_layout_value($widthSaved, $cssClass),
    cfields_ui_width_class($widthSaved, __('Auto (from the field type)'), $cssClass)
    . cfields_ui_field(__('Identifier name'), cfields_ui_input('field_slug', 'field_slug', (string) ($field['s_slug'] ?? '')), __('Only alphanumeric characters are allowed [a-z0-9_-]'), 'field_slug')
    . $configField('pattern', __('Pattern (regex)'))
);

// More
$hidden = !empty($meta['b_hidden']);
$body  .= cfields_ui_fold(
    __('More'),
    $hidden ? __('Hidden from visitors') : __('Visible to visitors'),
    cfields_ui_check('b_hidden', __('Hide from visitors'), $hidden, __('The poster and admins still see it.'))
    . '<div' . $typed(array('URL')) . '>' . cfields_ui_check('b_new_tab', __('Tick to open links in new tab'), !empty($meta['b_new_tab'])) . '</div>'
);

// Danger zone
if ($fieldId > 0) {
    $body .= '<div class="fb-danger">';
    if ($form !== null) {
        $body .= cfields_ui_btn('plain', sprintf(__('Remove from %s'), (string) $form['s_name']), array('data-fb-remove-field' => (string) $fieldId, 'data-fb-form-id' => (string) (int) $form['pk_i_id']))
            . '<p>' . osc_esc_html(__('The field stays in your field list and in other forms.')) . '</p>';
    }
    $body .= cfields_ui_btn('danger', __('Delete this field everywhere'), array('data-fb-delete-field' => (string) $fieldId))
        . '<p>' . osc_esc_html(__('Removes it from every form and deletes its saved values.')) . '</p></div>';
}

$sub = $form !== null
    ? sprintf(__('%1$s · in %2$s'), FieldTypeRegistry::label($typeId), (string) $form['s_name'])
    : FieldTypeRegistry::label($typeId) . ($formCount > 0 ? ' · ' . sprintf(_n('in %d form', 'in %d forms', $formCount), $formCount) : '');
echo '<form class="fb-form" data-fb-editor="field" id="nedit_field_form" action="' . osc_esc_html(osc_admin_base_url(true)) . '" method="post">'
    . '<input type="hidden" name="page" value="ajax"><input type="hidden" name="action" value="field_categories_post">'
    . '<input type="hidden" name="builder" value="1"><input type="hidden" name="id" value="' . $fieldId . '">'
    . cfields_ui_pane((string) ($field['s_name'] ?? ''), $sub, $body, $form !== null)
    . '</form>';
