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

use Field;
use FieldGroup;
use mindstellar\exception\RefusedException;
use mindstellar\fields\FieldQuery;
use mindstellar\fields\FieldService;
use mindstellar\fields\FieldSlug;
use mindstellar\fields\FieldTypeRegistry;
use mindstellar\form\builder\FormService;
use mindstellar\utility\AjaxResponse;
use Params;
use RuntimeException;

/**
 * The custom field editor: the edit frame, save, add, delete and order.
 */
final class FieldAjax extends AjaxHandler
{
    private const CHOICE_TYPES = array('DROPDOWN', 'RADIO');

    public function editIframe(): void
    {
        $fieldId = Params::getParamInt('id');
        $this->controller->_exportVariableToView('field', Field::getInstance()->findByPrimaryKey($fieldId));
        // Sibling fields feed the rule and cascade pickers.
        $this->controller->_exportVariableToView('allFields', Field::getInstance()->listAll());
        // The form the field was opened from, for its Remove button.
        $this->controller->_exportVariableToView('form', FieldGroup::getInstance()->findByPrimaryKey(Params::getParamInt('form')) ?: null);
        // The editor warns when a save changes the field in more than one form.
        $this->controller->_exportVariableToView('form_count', (new FormService())->formCountForField($fieldId));
        $this->controller->doView('fields/iframe.php');
    }

    public function editPost(): void
    {
        $error      = 0;
        $searchable = FieldQuery::searchable(Params::getParam('field_searchable') == '1', Params::getParam(FieldQuery::HIDDEN) === '1');
        // Builder mode edits the field definition only; form membership and category
        // placement are absent from its post and must not be cleared here.
        $builderMode  = Params::getParam('builder') == '1';
        $fieldService = FieldService::make(osc_language());

        $problem = self::problem();
        if ($problem !== '') {
            $error   = 1;
            $message = $problem;
        } elseif (!$fieldService->nameTaken(Params::getParamString('s_name'), Params::getParamInt('id'))) {
            // remove categories from a field (definition-only saves keep them)
            if (!$builderMode) {
                Field::getInstance()->cleanCategoriesFromField(Params::getParamInt('id'));
            }
            // @phpstan-ignore equal.alwaysTrue (kept as a guard for the steps below)
            if ($error == 0) {
                $slug = FieldSlug::unique(
                    Params::getParam('field_slug') != '' ? Params::getParam('field_slug') : Params::getParam('s_name'),
                    Params::getParamInt('id')
                );
                // prepare multi locale data
                $currentAdminLocale = osc_current_admin_locale();
                $aMetaNames         = Params::getParamArray('meta_s_name');
                $metaLocale         = array();
                foreach ($aMetaNames as $k => $v) {
                    if (!empty($v)) {
                        $metaLocale[$k] = array(
                            's_name' => trim($v),
                        );
                    }
                }

                // The name shown in lists: the site language's, else the admin's, else any typed.
                $fieldName = trim((string) (($aMetaNames[osc_language()] ?? '') ?: ($aMetaNames[$currentAdminLocale] ?? '')
                    ?: current(array_filter($aMetaNames))));

                $metaOptions = in_array(Params::getParam('field_type'), self::CHOICE_TYPES, true) ? Params::getParamString('s_options') : '';

                // trim all csv options
                if (!empty($metaOptions)) {
                    $tmpValues = explode(',', $metaOptions);
                    foreach ($tmpValues as $k => $v) {
                        $tmpValues[$k] = trim($v);
                    }
                    $metaOptions = implode(',', $tmpValues);
                    unset($tmpValues);
                }

                // A registry type (e.g. EMAIL) stores as a primitive: e_type holds the
                // primitive and a non-primitive type keeps its real id in s_meta['type'].
                $chosenType   = Params::getParam('field_type');
                $storageType  = osc_field_type_storage($chosenType);
                $realTypeMeta = in_array($chosenType, FieldTypeRegistry::STORAGE_PRIMITIVES, true)
                    ? '' : $chosenType;

                // Group membership is only touched by the single-group editor, not builder mode.
                $updateData = array(
                    's_name'       => $fieldName,
                    'e_type'       => $storageType,
                    's_slug'       => $slug,
                    'b_required'   => Params::getParam('field_required') == '1' ? 1 : 0,
                    'b_searchable' => $searchable,
                    's_options'    => $metaOptions,
                );
                if (!$builderMode) {
                    $groupId = Params::getParamInt('field_group');
                    $updateData['fk_i_group_id'] = $groupId > 0 ? $groupId : null;
                }
                $res = Field::getInstance()->update($updateData, array('pk_i_id' => Params::getParamInt('id')));
                // Keep the link table in sync with the single-group editor; the builder
                // manages links by drag and drop.
                if (!$builderMode) {
                    FieldGroup::getInstance()->setFieldSingleGroup(Params::getParamInt('id'), $groupId);
                }
                Field::getInstance()->updateJsonMeta(Params::getParamInt('id'), 'type', $realTypeMeta);
                Field::getInstance()->updateJsonMeta(Params::getParamInt('id'), 'b_new_tab', Params::getParam('b_new_tab'));
                Field::getInstance()->updateJsonMeta(Params::getParamInt('id'), FieldQuery::HIDDEN, Params::getParam(FieldQuery::HIDDEN) === '1' ? 1 : '');
                Field::getInstance()->updateJsonMeta(Params::getParamInt('id'), 'locale', $metaLocale);
                foreach (FieldTypeRegistry::layoutRules(Params::getParamString('width'), Params::getParamString('class')) as $key => $value) {
                    Field::getInstance()->updateJsonMeta(Params::getParamInt('id'), $key, $value);
                }
                self::persistConfig(Params::getParamInt('id'), $chosenType);
                if (is_bool($res) && !$res) {
                    $error = 1;
                }
            }
            // builder mode does not manage per-field categories
            if ($error == 0 && !$builderMode) {
                $aCategories = Params::getParam('categories');
                if (is_array($aCategories) && count($aCategories) > 0) {
                    $res = Field::getInstance()->insertCategories(Params::getParamInt('id'), $aCategories);
                    if (!$res) {
                        $error = 1;
                    }
                }
            }
            if ($error == 1) {
                $message = __('The change could not be saved. Reload and try again.');
            }
        } else {
            $error   = 1;
            $message = __('Sorry, you already have a field with that name');
        }

        if ($error) {
            $result = array('error' => $message);
        } else {
            $typeSpec = osc_field_type($chosenType);
            $typeLabel = $typeSpec !== null ? __($typeSpec['label']) : $chosenType;
            if (!function_exists('cfields_ui_row')) {
                osc_current_admin_theme_path('fields/ui.php');
            }
            $result = array(
                'ok'         => __('Saved'),
                'text'       => $fieldName,
                'field_id'   => Params::getParam('id'),
                'type_label' => $typeLabel,
                'filter'     => $searchable === 1,
                'row'        => cfields_ui_row(array(
                    'id'   => Params::getParamInt('id'),
                    'name' => $fieldName,
                    'type' => $typeLabel,
                    'mode' => Params::getParam('field_required') == '1' ? 'required' : 'optional',
                )),
            );
        }

        AjaxResponse::json($result);
    }

    /** What stops a save: no name, or a choice field with no options. Empty when the post is fine. */
    private static function problem(): string
    {
        $names = array_filter(array_map('trim', array_map('strval', Params::getParamArray('meta_s_name'))));
        if ($names === array()) {
            return __('Name for default locale is required.');
        }
        if (in_array(Params::getParam('field_type'), self::CHOICE_TYPES, true) && trim(Params::getParamString('s_options')) === '') {
            return __('Options are required.');
        }

        return '';
    }

    public function delete(): void
    {
        try {
            FieldService::make(osc_language())->delete(Params::getParamInt('id'));
            $result = array('ok' => __('The custom field has been deleted'));
        } catch (RefusedException | RuntimeException $e) {
            $result = array('error' => __('It could not be deleted. Reload and try again.'));
        }

        AjaxResponse::json($result);
    }

    /**
     * Create a field from the name and type typed in the add dialog, so no placeholder row
     * is written. The slug comes from the name.
     */
    public function add(): void
    {
        $name = trim(Params::getParamString('s_name'));
        if ($name === '') {
            AjaxResponse::json(array('error' => 1, 'msg' => __('Give the field a name.')));

            return;
        }
        if (FieldService::make(osc_language())->nameTaken($name, 0)) {
            AjaxResponse::json(array('error' => 1, 'msg' => __('Sorry, you already have a field with that name')));

            return;
        }
        $type = Params::getParamString('field_type');
        $spec = osc_field_type($type);
        if ($spec === null) {
            AjaxResponse::json(array('error' => 1, 'msg' => __('Unknown field type')));

            return;
        }
        $fieldId = Field::getInstance()->insertField($name, osc_field_type_storage($type), FieldSlug::unique($name), 0, '', array());
        if (!$fieldId) {
            AjaxResponse::json(array('error' => 1, 'msg' => __('Field could not be added')));

            return;
        }
        $field = Field::getInstance();
        if (!in_array($type, FieldTypeRegistry::STORAGE_PRIMITIVES, true)) {
            $field->updateJsonMeta($fieldId, 'type', $type);
        }
        $field->updateJsonMeta($fieldId, 'locale', array(osc_language() => array('s_name' => $name)));
        AjaxResponse::json(array(
            'error'      => 0,
            'field_id'   => $fieldId,
            'field_name' => $name,
            'field_type' => $type,
            'type_label' => __($spec['label']),
        ));
    }

    /**
     * Save the one rule the editor shows. A field with both rules shows required_when; rule_other names
     * the hidden one, which is kept.
     */
    private static function persistRule(Field $field, int $fieldId): void
    {
        $saved  = $field->getJsonMetaValue('rules', null, $fieldId);
        $other  = Params::getParamString('rule_other');
        $rules  = is_array($saved) && in_array($other, array('show_when', 'required_when'), true) && isset($saved[$other]) ? array($other => $saved[$other]) : array();
        $action = Params::getParamString('rule_action');
        $target = Params::getParamString('rule_field');
        $op     = Params::getParamString('rule_op');
        if (in_array($action, array('show_when', 'required_when'), true) && preg_match('/^[a-z0-9_-]+$/', $target)) {
            $cond = array('field' => $target, 'op' => in_array($op, array('eq', 'neq', 'filled', 'gt', 'lt'), true) ? $op : 'eq');
            if ($cond['op'] !== 'filled') {
                $cond['value'] = Params::getParamString('rule_value');
            }
            $rules[$action] = $cond;
        }
        $field->updateJsonMeta($fieldId, 'rules', $rules !== array() ? $rules : '');
    }

    /**
     * Save a field's per-type config (placeholder, help text, bounds, rules, ...) into its
     * s_meta. Only keys the type declares are read; an empty value clears the key.
     *
     * @param string $typeId the chosen, possibly non-primitive, field type id
     */
    private static function persistConfig(int $fieldId, mixed $typeId): void
    {
        $spec = osc_field_type($typeId);
        if ($spec === null || empty($spec['config'])) {
            return;
        }
        $field = Field::getInstance();
        foreach ($spec['config'] as $key) {
            // b_new_tab has its own checkbox, saved by the caller.
            if ($key === 'b_new_tab') {
                continue;
            }
            $value = Params::getParam('cfg_' . $key);
            // numeric config keys stay numeric; everything else is a trimmed string.
            if (in_array($key, array('min', 'max', 'step', 'rows', 'maxlength'), true)) {
                // @phpstan-ignore binaryOp.invalid (a numeric string is expected here)
                $value = ($value === '' || $value === null) ? '' : $value + 0;
            } elseif (is_string($value)) {
                $value = trim($value);
            }
            $field->updateJsonMeta($fieldId, $key, $value);
        }

        if (Params::existParam('rule_action')) {
            self::persistRule($field, $fieldId);
        }

        // Cascading options: cfg_cascade_map holds one "Parent: opt, opt" line per parent
        // value, parsed into a { parentValue: [opts] } map.
        $cascadeParent = trim((string) Params::getParam('cfg_cascade_parent'));
        // cascade_parent is a field slug; anything not slug-shaped could reach rendered markup.
        if ($cascadeParent !== '' && !preg_match('/^[a-z0-9_-]+$/', $cascadeParent)) {
            $cascadeParent = '';
        }
        $cascadeText = (string) Params::getParam('cfg_cascade_map');
        if ($cascadeParent !== '' && trim($cascadeText) !== '') {
            $map = array();
            foreach (preg_split('/\r\n|\r|\n/', $cascadeText) as $line) {
                $line = trim($line);
                if ($line === '' || strpos($line, ':') === false) {
                    continue;
                }
                list($key, $vals) = explode(':', $line, 2);
                $key  = trim($key);
                $opts = array_values(array_filter(
                    array_map('trim', explode(',', $vals)),
                    static function ($v) {
                        return $v !== '';
                    }
                ));
                if ($key !== '' && $opts) {
                    $map[$key] = $opts;
                }
            }
            $field->updateJsonMeta($fieldId, 'cascade_parent', $map ? $cascadeParent : '');
            $field->updateJsonMeta($fieldId, 'cascade_map', $map ?: '');
        } else {
            $field->updateJsonMeta($fieldId, 'cascade_parent', '');
            $field->updateJsonMeta($fieldId, 'cascade_map', '');
        }
    }
}
