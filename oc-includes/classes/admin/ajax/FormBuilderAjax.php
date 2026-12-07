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
use mindstellar\form\builder\FormService;
use mindstellar\form\slot\FormSlotRegistry;
use mindstellar\form\slot\FormSlotStore;
use mindstellar\model\FormSubmission;
use mindstellar\utility\AjaxResponse;
use Params;

/**
 * The form builder: field groups (forms), their field lists and their submissions.
 */
final class FormBuilderAjax extends AjaxHandler
{
    /** Create a form (field group) with the name typed in the add dialog. */
    public function addGroup(): void
    {
        $name = trim(Params::getParamString('group_name'));
        if ($name === '') {
            AjaxResponse::json(array('error' => 1, 'msg' => __('Give the form a name.')));

            return;
        }
        $newId = FieldGroup::getInstance()->insertGroup($name);
        if ($newId) {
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
            // rewrite the group's category assignments
            $groupManager->cleanCategoriesFromGroup($groupId);
            $aCategories = Params::getParam('categories');
            if (is_array($aCategories) && count($aCategories) > 0) {
                $groupManager->insertCategories($groupId, $aCategories);
            }
            // "Available as a block" flag, read by the core.form picker
            $groupManager->setMeta($groupId, 'placeable', Params::getParam('group_placeable') == '1' ? 1 : '');
        }
        if ($error) {
            AjaxResponse::json(array('error' => __('The group could not be saved. Reload and try again.')));
        } else {
            AjaxResponse::json(array('ok' => __('Saved'), 'group_id' => $groupId, 'text' => $name));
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
    public function slotField(): void
    {
        $slot  = Params::getParamString('slot');
        $name  = Params::getParamString('field');
        $field = FormSlotRegistry::getInstance()->field($slot, $name);
        if ($field === null) {
            echo '<p class="cf-editor-loading">' . osc_esc_html(__('This field could not be found. Reload and try again.')) . '</p>';

            return;
        }
        $this->controller->_exportVariableToView('slot_id', $slot);
        $this->controller->_exportVariableToView('slot_field', $field);
        $store = new FormSlotStore();
        $this->controller->_exportVariableToView('slot_saved', $store->saved($slot, $name));
        $this->controller->_exportVariableToView('slot_rules', $store->rules($slot, $name));
        $this->controller->doView('fields/slot_field.php');
    }

    /** Saves the words and the show-this-field choice from that panel in one write; a refused rule saves nothing. */
    public function slotFieldPost(): void
    {
        $slot  = Params::getParamString('slot');
        $name  = Params::getParamString('field');
        $store = new FormSlotStore();
        $rules = array_filter(
            array(
                'mode'        => Params::getParamString('mode'),
                'level'       => Params::getParamString('level'),
                'place_style' => Params::getParamString('place_style'),
                'from_list'   => Params::getParamString('from_list'),
            ),
            static fn (string $value): bool => $value !== ''
        ) + array('width' => Params::getParamString('width'), 'class' => Params::getParamString('class'));
        $refusal = $store->saveRules($slot, $name, $rules, Params::getParamArray('words'));
        if ($refusal !== null) {
            AjaxResponse::json(array('error' => $refusal));

            return;
        }
        $this->controller->_exportVariableToView('slot_id', $slot);
        $this->controller->_exportVariableToView('slot_field', FormSlotRegistry::getInstance()->field($slot, $name));
        ob_start();
        osc_current_admin_theme_path('fields/slot_chip.php');
        AjaxResponse::json(array('ok' => __('Saved'), 'chip' => (string) ob_get_clean()));
    }

    /** The builder posts the built-in fields' whole order after a move. */
    public function slotOrder(): void
    {
        $names   = json_decode(Params::getParamString('order'), true);
        $refusal = is_array($names) && $names === array_filter($names, 'is_string')
            ? (new FormSlotStore())->saveOrder(Params::getParamString('slot'), $names)
            : __('Invalid request');
        AjaxResponse::json($refusal === null ? array('ok' => __('Saved')) : array('error' => $refusal));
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
