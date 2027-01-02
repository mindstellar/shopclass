<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\admin\ui;

use Field as FieldModel;
use FieldForm;
use FieldGroup;
use mindstellar\fields\FieldTypeRegistry;
use mindstellar\form\FormRegistry;
use mindstellar\form\FormSettings;

/**
 * The Preview tab: a form's fields as the post-a-listing page shows them, saved values only.
 * A custom form uses core's own field output; a built-in form is drawn from its field list.
 * The markup comes from the Forms screen's helpers (fields/ui.php).
 */
final class FormPreview
{
    public function __construct()
    {
        if (!function_exists('cfields_ui_preview')) {
            osc_current_admin_theme_path('fields/ui.php');
        }
    }

    /** A custom form's fields in their saved order. $on is the id of the field to outline. */
    public function custom(int $formId, string $on = ''): string
    {
        $form = FieldGroup::getInstance()->findByPrimaryKey($formId);
        if (!$form) {
            return $this->missing();
        }
        $html = '';
        foreach (FieldModel::getInstance()->findByGroup($formId) as $field) {
            $html .= cfields_ui_pv_field(array(
                'label'       => (string) $field['s_name'],
                'controlHtml' => $this->control($field),
                'help'        => $this->ruleLines($field),
                'req'         => !empty($field['b_required']),
                'half'        => FieldTypeRegistry::fieldWidth($field) === 'half',
                'on'          => (string) $field['pk_i_id'] === $on,
                'key'         => (string) $field['pk_i_id'],
            ));
        }

        return $this->page((string) $form['s_name'], $html);
    }

    /** A built-in form's fields in their saved order, without the ones switched off. $on is the name of the field to outline. */
    public function builtin(string $id, string $on = ''): string
    {
        $spec = FormRegistry::getInstance()->get($id);
        if ($spec === null) {
            return $this->missing();
        }
        $settings = new FormSettings();
        $locale   = osc_current_admin_locale();
        $html     = '';
        $slot     = $spec['slot'] ?? array('name' => '', 'label' => '');
        foreach (array_merge(...array_values($settings->layout($id))) as $name) {
            if ($name === $slot['name']) {
                $html .= cfields_ui_pv_field(array('label' => $slot['label'], 'help' => __('The fields of your own forms show here.'), 'key' => $name));
                continue;
            }
            $field = $settings->describe($id, $name, $locale);
            if ($field['mode'] === 'off') {
                continue;
            }
            $html .= cfields_ui_pv_field(array(
                'label'       => (string) $field['label'],
                'controlHtml' => $this->plainControl((string) ($spec['fields'][$name]['control'] ?? ''), (string) ($field['placeholder'] ?? '')),
                'help'        => (string) $field['help'],
                'req'         => $field['mode'] === 'required',
                'half'        => $field['width'] === 'half',
                'on'          => $name === $on,
                'key'         => $name,
            ));
        }

        return $this->page((string) $spec['title'], $html);
    }

    private function page(string $title, string $fieldsHtml): string
    {
        return $fieldsHtml === ''
            ? cfields_ui_quiet(__('No fields yet.'))
            : cfields_ui_preview($title, $fieldsHtml, __('How the post-a-listing page shows this form. Your theme sets the final look.'));
    }

    private function missing(): string
    {
        return cfields_ui_quiet(__('This form could not be found. Reload and try again.'));
    }

    /**
     * One custom field's empty control as the post form prints it, never with request or session values. The preview
     * prints the label, so the control's own empty one and its script are dropped.
     */
    private function control(array $field): string
    {
        $field['s_name']       = '';
        $field['s_value']      = '';
        $field['fk_i_item_id'] = 0;
        ob_start();
        FieldForm::meta($field, false, true);

        return (string) preg_replace(array('#<script\b.*?</script>#is', '#<label\b[^>]*></label>#'), '', (string) ob_get_clean());
    }

    /** An empty control for a built-in field: textarea, file, or a text box. */
    private function plainControl(string $kind, string $placeholder): string
    {
        $hint = $placeholder === '' ? '' : ' placeholder="' . osc_esc_html($placeholder) . '"';

        return match ($kind) {
            'textarea' => '<textarea class="form-control form-control-sm" rows="3"' . $hint . '></textarea>',
            'file'     => '<input type="file" class="form-control form-control-sm">',
            default    => '<input type="text" class="form-control form-control-sm"' . $hint . '>',
        };
    }

    /** What the field's show and required rules say, for example "Shown only when Transmission is Automatic". */
    private function ruleLines(array $field): string
    {
        $lines = array();
        foreach (array_keys(RuleText::sentences()) as $rule) {
            $cond = $field['rules'][$rule] ?? null;
            if (is_array($cond) && isset($cond['field'])) {
                $other   = FieldModel::getInstance()->findBySlug((string) $cond['field']);
                $lines[] = RuleText::line($rule, $cond, (string) ($other['s_name'] ?? $cond['field']));
            }
        }

        return implode(' · ', $lines);
    }
}
