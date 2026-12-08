<?php

if (!defined('ABS_PATH')) {
    exit('ABS_PATH is not loaded. Direct access is not allowed.');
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

use mindstellar\admin\ListPaging;

/**
 * Class CAdminCFields
 */
class CAdminCFields extends AdminSecBaseModel
{
    /** Page sizes offered on the submissions browser. */
    public const PER_PAGE_OPTIONS = array(10, 25, 50, 100, 250, 500);

    //specific for this class
    private Field $fieldManager;

    /**
     * Take the field manager for this request.
     */
    public function __construct()
    {
        parent::__construct();

        //specific things for this class
        $this->fieldManager = Field::getInstance();
        osc_run_hook('init_admin_fields');
    }

    //Business Layer...

    /**
     * Show the submissions browser, or the forms builder with its field palette,
     * categories and legacy loose-field warnings.
     *
     * @return void
     */
    public function doModel()
    {
        parent::doModel();

        //specific things for this class
        switch ($this->action) {
            case 'submissions':
                $this->submissionsView();
                break;
            case 'fields':
                [$forms, $categoryNames] = $this->formsWithCategories(Category::getInstance()->toTreeAll(), new \mindstellar\form\builder\FormService());
                $this->_exportVariableToView('fields', $this->fieldManager->listAll());
                $this->_exportVariableToView('groups', $forms);
                $this->_exportVariableToView('category_names', $categoryNames);
                $this->doView('fields/all_fields.php');
                break;
            default:
                $categories = Category::getInstance()->toTreeAll();
                $selected   = array();
                foreach ($categories as $c) {
                    $selected[] = $c['pk_i_id'];
                    foreach ($c['categories'] as $cc) {
                        $selected[] = $cc['pk_i_id'];
                    }
                }
                $this->_exportVariableToView('categories', $categories);
                $this->_exportVariableToView('default_selected', $selected);

                // Field palette (all definitions) + forms with their ordered field ids,
                // for the two-pane drag-and-drop builder.
                $allFields = $this->fieldManager->listAll();
                $service   = new \mindstellar\form\builder\FormService();
                [$forms, $categoryNames] = $this->formsWithCategories($categories, $service);

                // Legacy "loose" fields: created before the forms builder, assigned
                // straight to categories (t_meta_categories) and never placed in a
                // form. They still render on those listings via the loose branch of
                // findByCategoryItem, but the form-centric builder gives no sign of
                // that — so surface, per such field, the categories it is attached to.
                // A field that lives in a form ignores its loose rows (the resolver's
                // NOT EXISTS guard), so those are deliberately excluded here.
                $placedIds     = $service->placedFieldIds();
                $placedLookup  = array_fill_keys(array_map('intval', $placedIds), true);
                $looseCategories = array();
                foreach ($allFields as $field) {
                    $fid = (int)$field['pk_i_id'];
                    if (isset($placedLookup[$fid])) {
                        continue;
                    }
                    $names = array();
                    foreach ($this->fieldManager->categories($fid) as $cid) {
                        if (isset($categoryNames[(int)$cid])) {
                            $names[] = $categoryNames[(int)$cid];
                        }
                    }
                    if (!empty($names)) {
                        $looseCategories[$fid] = $names;
                    }
                }

                $this->_exportVariableToView('fields', $allFields);
                $this->_exportVariableToView('groups', $forms);
                $this->_exportVariableToView('category_names', $categoryNames);
                $this->_exportVariableToView('category_tree', $categories);
                $this->_exportVariableToView('placed_field_ids', $placedIds);
                $this->_exportVariableToView('loose_field_categories', $looseCategories);
                $this->doView('fields/index.php');
                break;
        }
    }

    /**
     * Every form with its ordered field ids and category ids, and a flat id => name map of the categories.
     * A form with no categories renders on no listing, so the screen warns about it.
     *
     * @return array{0: array, 1: array<int,string>} forms, category names
     */
    private function formsWithCategories(array $categories, \mindstellar\form\builder\FormService $service): array
    {
        $groupModel = FieldGroup::getInstance();
        $forms      = $groupModel->listAll();
        foreach ($forms as &$form) {
            $form['field_ids']    = $service->formFieldIds((int)$form['pk_i_id']);
            $form['category_ids'] = $groupModel->categories((int)$form['pk_i_id']);
        }
        unset($form);

        $names   = array();
        $flatten = static function ($nodes) use (&$flatten, &$names) {
            foreach ((array)$nodes as $node) {
                $names[(int)$node['pk_i_id']] = $node['s_name'];
                if (!empty($node['categories'])) {
                    $flatten($node['categories']);
                }
            }
        };
        $flatten($categories);

        return array($forms, $names);
    }

    //hopefully generic...

    /**
     * Form submissions browser: pick a form, filter by status, view entries.
     *
     * @return void
     */
    private function submissionsView()
    {
        $submissionModel = new \mindstellar\model\FormSubmission();
        $forms           = \mindstellar\model\FormSubmission::formsForFilter(FieldGroup::getInstance()->listAll());

        // Which form to show — the requested one, else the first with entries, else
        // the first form.
        $formId = Params::getParamInt('form_id');
        if ($formId <= 0) {
            foreach ($forms as $f) {
                if ($submissionModel->countByForm((int)$f['pk_i_id']) > 0) {
                    $formId = (int)$f['pk_i_id'];
                    break;
                }
            }
            if ($formId <= 0 && !empty($forms)) {
                $formId = (int)$forms[0]['pk_i_id'];
            }
        }

        $status = Params::getParam('status');
        if (!\mindstellar\model\FormSubmission::isValidStatus($status)) {
            $status = null;
        }

        $perPage = ListPaging::length(25);
        $page    = ListPaging::page();

        $submissions  = array();
        $statusCounts = array();
        $formFields   = array();
        $total        = 0;
        if ($formId > 0) {
            $total = $submissionModel->countByForm($formId, $status);
            $submissions  = $submissionModel->listByForm($formId, $status, $perPage, ListPaging::start($page, $perPage));
            $pastEnd      = ListPaging::pastEndUrl(count($submissions), $total, $perPage, $page);
            if ($pastEnd !== null) {
                $this->redirectTo($pastEnd);
            }
            $statusCounts = $submissionModel->statusCounts($formId);
            $formFields   = Field::getInstance()->findByGroup($formId);
            // attach each submission's values
            foreach ($submissions as &$s) {
                $s['values'] = $submissionModel->valuesFor((int)$s['pk_i_id']);
            }
            unset($s);
        }

        // per-form total counts for the form switcher
        foreach ($forms as &$f) {
            $f['submission_count'] = $submissionModel->countByForm((int)$f['pk_i_id']);
        }
        unset($f);

        $this->_exportVariableToView('forms', $forms);
        $this->_exportVariableToView('current_form_id', $formId);
        $this->_exportVariableToView('current_status', $status);
        $this->_exportVariableToView('status_counts', $statusCounts);
        $this->_exportVariableToView('submissions_total', $total);
        $this->_exportVariableToView('submissions_per_page', $perPage);
        $this->_exportVariableToView('submissions_page', $page);
        $this->_exportVariableToView('submissions_per_page_options', self::PER_PAGE_OPTIONS);
        $this->_exportVariableToView('form_fields', $formFields);
        $this->_exportVariableToView('submissions', $submissions);
        $this->doView('fields/submissions.php');
    }

}

/* file end: ./oc-admin/CAdminCFields.php */
