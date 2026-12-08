<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\admin\ajax;

use Category;
use FieldGroup;
use mindstellar\admin\ui\FormPreview;
use mindstellar\form\builder\FormService;
use mindstellar\form\FormRegistry;
use mindstellar\form\FormSettings;
use mindstellar\model\FormSubmission;
use mindstellar\utility\AjaxResponse;
use Params;

/**
 * The form builder: field groups (forms), their field lists and their submissions.
 */
final class FormBuilderAjax extends AjaxHandler
{
    /** Create a form (field group) from the name and categories picked in the New form dialog. */
    public function addGroup(): void
    {
        $name = trim(Params::getParamString('group_name'));
        if ($name === '') {
            AjaxResponse::json(array('error' => 1, 'msg' => __('Give the form a name.')));

            return;
        }
        $newId = FieldGroup::getInstance()->insertGroup($name);
        if ($newId) {
            $this->saveCategories((int) $newId);
            AjaxResponse::json(array('error' => 0, 'group_id' => $newId, 'group_name' => $name));
        } else {
            AjaxResponse::json(array('error' => 1, 'msg' => __('Form could not be created')));
        }
    }

    public function groupPost(): void
    {
        $groupManager = FieldGroup::getInstance();
        $groupId      = Params::getParamInt('id');
        $name         = trim((string) Params::getParam('group_name'));
        $error        = 0;
        if ($groupId <= 0 || $name === '') {
            $error = 1;
        } else {
            $slugParam = trim((string) Params::getParam('group_slug'));
            $existing  = $groupManager->findByPrimaryKey($groupId);
            $slug      = $slugParam !== '' ? $slugParam : (isset($existing['s_slug']) ? $existing['s_slug'] : '');
            // regenerate a unique slug only when it is empty or being changed
            if ($slug === '' || (isset($existing['s_slug']) && $slug !== $existing['s_slug'])) {
                $slug = $groupManager->uniqueSlug($slug !== '' ? $slug : $name);
            }
            $res = $groupManager->update(
                array('s_name' => $name, 's_slug' => $slug),
                array('pk_i_id' => $groupId)
            );
            if (is_bool($res) && !$res) {
                $error = 1;
            }
            $this->saveCategories($groupId);
            // "Available as a block" flag, read by the core.form picker
            $groupManager->setMeta($groupId, 'placeable', Params::getParam('group_placeable') == '1' ? 1 : '');
        }
        if ($error) {
            AjaxResponse::json(array('error' => __('The group could not be saved. Reload and try again.')));
        } else {
            AjaxResponse::json(array('ok' => __('Saved'), 'group_id' => $groupId, 'text' => $name));
        }
    }

    /** Replaces a form's categories with the categories[] posted. */
    private function saveCategories(int $groupId): void
    {
        $groupManager = FieldGroup::getInstance();
        $groupManager->cleanCategoriesFromGroup($groupId);
        $categories = Params::getParamArray('categories');
        if ($categories !== array()) {
            $groupManager->insertCategories($groupId, $categories);
        }
    }

    public function deleteGroup(): void
    {
        // A row count, not "did not throw": an id that matched nothing reports 0, and
        // calling that a success left the deleted form in the list until a reload.
        $res = FieldGroup::getInstance()->deleteByPrimaryKey(Params::getParamInt('id'));
        if ($res > 0) {
            AjaxResponse::json(array('ok' => __('The field group has been deleted')));
        } else {
            AjaxResponse::json(array('error' => __('It could not be deleted. Reload and try again.')));
        }
    }

    public function groupIframe(): void
    {
        $groupId  = Params::getParamInt('id');
        $selected = FieldGroup::getInstance()->categories($groupId);
        $this->controller->_exportVariableToView('selected', $selected);
        $this->controller->_exportVariableToView('group', FieldGroup::getInstance()->findByPrimaryKey($groupId));
        $this->controller->_exportVariableToView('categories', Category::getInstance()->toTreeAll());
        $this->controller->doView('fields/group_iframe.php');
    }

    /** The builder posts a form's whole ordered field list after each drag. */
    public function setFields(): void
    {
        $formId = Params::getParamInt('form_id');
        $ids    = json_decode((string) Params::getParam('fields'), true);
        if ($formId <= 0 || !is_array($ids)) {
            AjaxResponse::json(array('error' => __('Invalid request')));

            return;
        }
        if ((new FormService())->setFormFields($formId, $ids)) {
            AjaxResponse::json(array('ok' => __('Saved')));
        } else {
            AjaxResponse::json(array('error' => __('The form could not be saved. Reload and try again.')));
        }
    }

    /** The edit panel for one built-in field of a system form. */
    public function builtinField(): void
    {
        $builtin = Params::getParamString('builtin');
        $name    = Params::getParamString('field');
        $field   = FormRegistry::getInstance()->field($builtin, $name);
        if ($field === null) {
            echo '<p class="fb-quiet">' . osc_esc_html(__('This field could not be found. Reload and try again.')) . '</p>';

            return;
        }
        $this->controller->_exportVariableToView('builtin_id', $builtin);
        $this->controller->_exportVariableToView('builtin_field', $field);
        $settings = new FormSettings();
        $this->controller->_exportVariableToView('builtin_saved', $settings->saved($builtin, $name));
        $this->controller->_exportVariableToView('builtin_rules', $settings->rules($builtin, $name));
        $this->controller->doView('fields/builtin_field.php');
    }

    /** Saves the words and the show-this-field choice from that panel in one write; a refused rule saves nothing. */
    public function builtinFieldPost(): void
    {
        $builtin  = Params::getParamString('builtin');
        $name     = Params::getParamString('field');
        $settings = new FormSettings();
        // An empty width or class resets it; a rule not sent, or any other left empty, keeps its saved value.
        $rules = array();
        foreach (array_keys($settings->rules($builtin, $name)) as $rule) {
            $value = Params::getParamString($rule);
            if ($value !== '' || (in_array($rule, array('width', 'class'), true) && Params::existParam($rule))) {
                $rules[$rule] = $value;
            }
        }
        $refusal = $settings->saveRules($builtin, $name, $rules, Params::getParamArray('words'));
        if ($refusal !== null) {
            AjaxResponse::json(array('error' => $refusal));

            return;
        }
        if (!function_exists('cfields_ui_row')) {
            osc_current_admin_theme_path('fields/ui.php');
        }
        AjaxResponse::json(array('ok' => __('Saved'), 'chip' => cfields_ui_builtin_row($builtin, $name)));
    }

    /** The builder posts the built-in fields' whole order after a move. */
    public function builtinOrder(): void
    {
        $names   = json_decode(Params::getParamString('order'), true);
        $refusal = is_array($names) && $names === array_filter($names, 'is_string')
            ? (new FormSettings())->saveOrder(Params::getParamString('builtin'), $names)
            : __('Invalid request');
        AjaxResponse::json($refusal === null ? array('ok' => __('Saved')) : array('error' => $refusal));
    }

    /** The Preview tab of a custom form (form) or a built-in form (builtin); on is the field to outline. */
    public function preview(): void
    {
        $builtin = Params::getParamString('builtin');
        $on      = Params::getParamString('on');
        $preview = new FormPreview();
        echo $builtin !== '' ? $preview->builtin($builtin, $on) : $preview->custom(Params::getParamInt('form'), $on);
    }

    /** Gathers fields that sit on categories but in no form into forms. Reversible. */
    public function migrateLooseFields(): void
    {
        $result = (new FormService())->migrateLooseFields();
        if ($result['forms'] === 0) {
            AjaxResponse::json(array('ok' => __('There were no fields to move.')));
        } else {
            AjaxResponse::json(array('ok' => sprintf(
                __('Moved %1$d fields into %2$d forms.'),
                $result['fields'],
                $result['forms']
            )));
        }
    }

    public function submissionStatus(): void
    {
        $ok = (new FormSubmission())->setStatus(Params::getParamInt('id'), (string) Params::getParam('status'));
        AjaxResponse::json($ok ? array('ok' => __('Saved')) : array('error' => __('The change could not be saved. Reload and try again.')));
    }

    public function submissionDelete(): void
    {
        $ok = (new FormSubmission())->delete(Params::getParamInt('id'));
        AjaxResponse::json($ok ? array('ok' => __('The submission has been deleted')) : array('error' => __('It could not be deleted. Reload and try again.')));
    }

    public function submissionsPurge(): void
    {
        $res = (new FormSubmission())->deleteByForm(Params::getParamInt('form_id'));
        AjaxResponse::json($res !== false ? array('ok' => __('All submissions for this form have been deleted')) : array('error' => __('It could not be deleted. Reload and try again.')));
    }
}
