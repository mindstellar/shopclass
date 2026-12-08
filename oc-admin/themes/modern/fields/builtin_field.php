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

// The editor for one built-in field of any registered form. The pane's JS posts it to form_builtin_field_post.
require_once __DIR__ . '/ui.php';

use mindstellar\admin\ui\Field;
use mindstellar\form\FormRegistry;
use mindstellar\form\FormSettings;

$builtinId = (string) __get('builtin_id');
$field     = (array) __get('builtin_field');
$saved     = (array) __get('builtin_saved');
$rules     = (array) __get('builtin_rules');
$modes     = FormRegistry::modeWords();
$name      = (string) $field['name'];
$label     = (new FormSettings())->label($builtinId, $name, osc_current_admin_locale());
$form      = FormRegistry::getInstance()->get($builtinId);
// A shop has no post form for the listing fields, so its layout choices are left out.
$postForm = $builtinId !== 'listing' || !osc_is_shop_mode();

$locales = Field::siteLocales();
$open    = Field::openLocaleOf($locales);
$picker  = array();
foreach ($locales as $locale) {
    $code          = (string) $locale['pk_c_code'];
    $picker[$code] = array((string) $locale['s_name'], array_filter((array) ($saved['locale'][$code] ?? array()), static fn ($text): bool => (string) $text !== '') !== array());
}

$words = array(
    'label'       => array(__('Label'), sprintf(__('Leave empty to use the default: %s'), $field['label'])),
    'help'        => array(__('Help text'), __('One short line shown under the field.')),
    'placeholder' => array(__('Placeholder'), __('An example shown inside the empty box.')),
);

// Basics
if (count($field['modes']) > 1) {
    $options = array();
    foreach ($field['modes'] as $mode) {
        $options[$mode] = $modes[$mode][0];
    }
    $basics = cfields_ui_field(__('Show this field'), cfields_ui_segmented('mode', $options, (string) $rules['mode'], __('Show this field'), CFIELDS_UI_MODE_ICONS), $modes[$rules['mode']][1]);
} else {
    $basics = cfields_ui_field(__('Show this field'), '', __('This field is always asked, so it cannot be turned off.'));
}
$when = ' data-fb-when="required"' . ($rules['mode'] === 'required' ? '' : ' hidden');
if (isset($rules['level'])) {
    $basics .= '<div' . $when . '>' . cfields_ui_field(__('Ask for'), cfields_ui_select('fb_level', 'level', $field['levels'], (string) $rules['level']), '', 'fb_level') . '</div>';
}
if (isset($rules['min'])) {
    $basics .= '<p class="fb-hint"' . $when . '>' . sprintf(
        osc_esc_html(__('At least %1$d, set in %2$s.')),
        (int) $rules['min'],
        '<a href="' . osc_esc_html(osc_admin_base_url(true) . '?page=items&action=settings') . '">' . osc_esc_html(__('Listings → Settings')) . '</a>'
    ) . '</p>';
}
if ($postForm && $builtinId === 'listing' && $name === 'contact_phone') {
    $basics .= '<p class="fb-hint"' . $when . '>' . osc_esc_html(__('Your theme must show a phone box. With an old theme that has none, posters cannot send the form.')) . '</p>';
}
if (isset($rules['place_style']) && $postForm) {
    $placeStyle = '<div class="fb-choices" role="radiogroup" aria-label="' . osc_esc_html(__('Location field')) . '">';
    foreach (array(
        'single'   => __('One box that suggests places'),
        'fields'   => __('Separate country, region and city boxes'),
        'dropdown' => __('Dropdown lists'),
    ) as $value => $text) {
        $placeStyle .= '<label class="fb-choice"><input type="radio" name="place_style" value="' . osc_esc_html($value) . '"'
            . ($value === (string) $rules['place_style'] ? ' checked' : '') . '><span><b>' . osc_esc_html($text) . '</b></span></label>';
    }
    $placeStyle .= '</div>';
    $basics .= cfields_ui_field(
        __('Location field'),
        $placeStyle,
        __('How the post and edit forms ask for the place. The admin form always uses one box.')
    );
}
if (isset($rules['from_list'])) {
    $basics .= '<input type="hidden" name="from_list" value="0">'
        . cfields_ui_check('from_list', __('Only accept places from the list'), $rules['from_list'] === '1', __('Refuse a place typed by hand. Posters must pick their town or city from the suggestions, which the admin form has and themes that print the place field show.'));
}
$body = cfields_ui_sec(__('Basics'), $basics);

// Words posters see
if (array_intersect(array_keys($words), $field['words']) !== array()) {
    $inputs = '';
    foreach ($locales as $locale) {
        $code    = (string) $locale['pk_c_code'];
        $inputs .= '<div data-fb-locale="' . osc_esc_html($code) . '"' . ($code === $open ? '' : ' hidden') . '>';
        foreach ($words as $word => [$text, $hint]) {
            if (in_array($word, $field['words'], true)) {
                $id      = 'fb_' . $word . '_' . $code;
                $inputs .= cfields_ui_field($text, cfields_ui_input($id, 'words[' . $code . '][' . $word . ']', (string) ($saved['locale'][$code][$word] ?? '')), $hint, $id);
            }
        }
        $inputs .= '</div>';
    }
    $body .= cfields_ui_sec(__('Words posters see'), $inputs, count($picker) > 1 ? cfields_ui_lang($picker, $open) : '');
}

// Layout and code
if ($postForm) {
    $widthSaved = (string) ($saved['width'] ?? '');
    $widthAuto  = sprintf(/* translators: %s is Full or Half */ __('Auto (%s)'), $field['width'] === 'half' ? __('Half') : __('Full'));
    $cssClass   = (string) $rules['class'];
    $body      .= cfields_ui_fold(__('Layout and code'), cfields_ui_layout_value($widthSaved, $cssClass), cfields_ui_width_class($widthSaved, $widthAuto, $cssClass));
}

echo '<form class="fb-form" data-fb-editor="builtinField">'
    . '<input type="hidden" name="builtin" value="' . osc_esc_html($builtinId) . '">'
    . '<input type="hidden" name="field" value="' . osc_esc_html($name) . '">'
    . cfields_ui_pane($label, sprintf(__('Built-in field · %s'), (string) ($form['title'] ?? $builtinId)), $body)
    . '</form>';
