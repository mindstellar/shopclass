<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\admin\ui;

use mindstellar\admin\form\store\StoreFactory;
use mindstellar\admin\FormParts;
use mindstellar\admin\ThemeParts;
use mindstellar\settings\SettingsImage;
use mindstellar\settings\SettingsPageRegistry;

/**
 * The form of a declared page: the <form>, its route, every declared field, and the
 * submit row. Body of osc_admin_settings_form().
 *
 * One renderer for every declared page, whichever controller drives it. A screen with
 * chrome of its own -- a section, a title that changes between add and edit, a wrapper
 * the theme styles -- keeps that chrome in its view and calls this for the form, so the
 * two front doors cannot drift into rendering a declared page two different ways.
 *
 * The route is the caller's, because only the caller knows which action it posts to and
 * which row it is editing. Nothing here reads the request.
 *
 * @package mindstellar\admin\ui
 */
final class SettingsForm
{
    /**
     * Draw a declared page's form: route, every field of every group, and the submit row.
     *
     * @param array<string,mixed> $page   normalised page spec
     * @param array<string,mixed> $values values to show, keyed by field name
     * @param array<string,mixed> $opts   'route'   => hidden fields, 'page' and 'action' among
     *                                                 them; defaults to the generic settings
     *                                                 controller's;
     *                                    'actions' => the submit row, as
     *                                                 osc_admin_form_actions() takes it;
     *                                    'name'    => the form's name attribute;
     *                                    'url'     => the form's action attribute;
     *                                    'titles'  => false to skip the group headings, for a
     *                                                 form on a tab that already names it;
     *                                    'upload'  => true to post multipart/form-data,
     *                                                 for a page drawing a file control; a
     *                                                 page with an image field always does
     *
     * @return void
     */
    public static function render(array $page, array $values, array $opts = array())
    {
        if (!isset($page['id'], $page['groups'])) {
            // A page that is not registered has no fields to draw and no route of its own;
            // an empty form would post to whatever the request already said.
            return;
        }

        $pageId = (string)$page['id'];
        $titled = ($opts['titles'] ?? true) !== false;
        $route  = isset($opts['route']) && is_array($opts['route'])
            ? $opts['route']
            : array('page' => 'settings', 'action' => 'custom_post', 'id' => $page['id']);

        $sections = self::sections($page, $titled);
        $errors   = array();

        $linksHtml = FormParts::render(FormParts::SECTION_LINKS, array(
            'page_id'  => $pageId,
            'titled'   => $titled,
            'sections' => $sections,
        ));

        $sectionsHtml = '';
        foreach ($page['groups'] as $index => $group) {
            $plan      = $sections[$index];
            $pageTitle = $plan['show_title'] && !PageState::titled();
            if ($pageTitle) {
                // A theme that skips the page head must not leave a second title to be drawn.
                PageState::markTitled();
            }

            $fieldsHtml = '';
            foreach ($group['fields'] as $field) {
                $fieldsHtml .= self::field($field, $page, $values, $errors);
            }

            // A schema that cannot express something must not force a plugin back to raw
            // HTML for the whole page: this appends to a declared group without owning the
            // page it sits on.
            $afterHtml = ThemeParts::capture(static function () use ($pageId, $group, $index): void {
                osc_run_hook('settings_page_after_group', $pageId, $group, $index);
            });

            $sectionsHtml .= FormParts::render(FormParts::SECTION, array(
                'page_id'       => $pageId,
                'index'         => (int)$index,
                'title'         => $plan['title'],
                'anchor'        => $plan['anchor'],
                'intro'         => (string)$group['intro'],
                'show_title'    => $plan['show_title'],
                'page_title'    => $pageTitle,
                'heading_level' => PageState::headerTitle() !== null ? 2 : 3,
                'field_names'   => $plan['field_names'],
                'fields_html'   => $fieldsHtml,
                'after_html'    => $afterHtml,
            ));
        }

        $errorsHtml = FormParts::render(FormParts::ERRORS, array(
            'page_id'  => $pageId,
            'messages' => SettingsPageRegistry::getInstance()->refusals($pageId),
            'fields'   => $errors,
        ));

        // Every declared page gets the dirty-tracking action row.
        $actionsHtml = FormParts::render(FormParts::ACTIONS, self::actions($opts['actions'] ?? array()));

        $hidden = array_merge(
            array(
                'page'   => $route['page'] ?? \Params::getParam('page'),
                'action' => $route['action'] ?? null,
            ),
            array_diff_key($route, array('page' => true, 'action' => true))
        );
        $hidden = array_map('strval', array_filter($hidden, static fn ($v) => $v !== null && $v !== ''));

        echo FormParts::render(FormParts::PAGE, array(
            'page_id'            => $pageId,
            'url'                => (string)($opts['url'] ?? osc_admin_base_url(true)),
            'method'             => 'post',
            'name'               => (string)($opts['name'] ?? ''),
            'upload'             => !empty($opts['upload']) || self::hasImage($page),
            'hidden'             => $hidden,
            'titled'             => $titled,
            'sections'           => $sections,
            'section_links_html' => $linksHtml,
            'errors_html'        => $errorsHtml,
            'sections_html'      => $sectionsHtml,
            'actions_html'       => $actionsHtml,
        ));
    }

    /**
     * Each group's light entry: its title, anchor, whether a heading is drawn and its field names.
     *
     * @param array<string,mixed> $page
     *
     * @return list<array{index:int,title:string,anchor:string,show_title:bool,field_names:list<string>}>
     */
    private static function sections(array $page, bool $titled): array
    {
        $list = array();
        foreach ($page['groups'] as $index => $group) {
            $title = (string)$group['title'];
            // The header's title row already shows the first group's title.
            $shown = $titled && $title !== '' && !($index === 0 && $title === PageState::headerTitle());
            $list[$index] = array(
                'index'       => (int)$index,
                'title'       => $title,
                'anchor'      => $title !== '' ? Form::anchor($title) : '',
                'show_title'  => $shown,
                'field_names' => array_map(static fn ($f) => (string)$f['name'], $group['fields']),
            );
        }

        return array_values($list);
    }

    /**
     * The submit row as data: one "Save changes" when none are given, the first primary.
     *
     * @param array<int,array<string,mixed>> $given
     *
     * @return array<string,mixed>
     */
    private static function actions(array $given): array
    {
        if ($given === array()) {
            $given = array(array('label' => __('Save changes')));
        }
        $buttons = array();
        foreach (array_values($given) as $i => $action) {
            $buttons[] = array(
                'label'   => (string)($action['label'] ?? ''),
                'type'    => (string)($action['type'] ?? 'submit'),
                'variant' => (string)($action['variant'] ?? ($i === 0 ? 'primary' : 'secondary')),
                'url'     => (string)($action['url'] ?? ''),
                'icon'    => (string)($action['icon'] ?? ''),
                'title'   => (string)($action['title'] ?? ''),
                'class'   => (string)($action['class'] ?? ''),
                'attrs'   => (array)($action['attrs'] ?? array()),
            );
        }

        return array(
            'buttons'    => $buttons,
            'dirty'      => true,
            'dirty_one'  => __('1 unsaved change'),
            'dirty_many' => __('%d unsaved changes'),
            'sticky'     => true,
        );
    }

    /**
     * Whether any field on the page takes a file.
     *
     * @param array<string,mixed> $page normalised page spec
     *
     * @return bool
     */
    private static function hasImage(array $page)
    {
        foreach ($page['groups'] as $group) {
            foreach ($group['fields'] as $field) {
                if (($field['type'] ?? '') === 'image') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * One declared field, carrying the value it should show.
     *
     * @param array<string,mixed> $field
     * @param array<string,mixed> $page   normalised page spec
     * @param array<string,mixed> $values
     * @param list<array<string,mixed>> $errors collects the fields that carry an error
     *
     * @return string the field's row markup
     */
    private static function field(array $field, array $page, array $values, array &$errors): string
    {
        $pageId = $page['id'];
        $name   = $field['name'];
        if ($field['type'] === 'custom') {
            // What a custom field draws is often conditional on the rest of the form, so it
            // gets the same values every declared control is drawn from -- including the
            // submission a rejected save is handing back.
            $field['values'] = $values;
        } elseif ($field['type'] === 'image') {
            $field['value']       = $values[$name] ?? '';
            $field['preview_url'] = SettingsImage::url($field['value'], 'thumbnail');
            $field['remove_name'] = SettingsImage::removeName($name);
        } elseif ($field['type'] === 'checkbox') {
            $field['row_label'] = $field['row_label'] ?? '';
            $field['checked']   = !empty($values[$name]);
        } else {
            $field['value'] = $values[$name] ?? '';
            if ($field['type'] === 'secret' && !empty($field['write_only'])) {
                // The value is never read, so only the store can say whether one is saved.
                $field['stored'] = StoreFactory::forPage($page)->isStored($name, $field);
            }
            // Resolved here, not inside the field: drawing a control must not query
            // anything, and render and store have to expand a translated field over the
            // same list.
            $locales = osc_settings_field_locales($field);
            if ($locales !== array()) {
                $field['locales'] = $locales;
            }
        }

        // A filter over the field spec: a listener can add a hint, retitle a field or mark
        // it readonly. It cannot suppress the control or put a different one in its place
        // -- the field below renders regardless.
        // It is handed no secret, as osc_settings_hook_values() says, and cannot set one.
        $declared   = array_column(array_merge(...array_column($page['groups'], 'fields')), null, 'name');
        $hookValues = osc_settings_hook_values($declared, $values);
        $kept       = array_intersect_key($field, match ($field['type']) {
            'secret' => array('value' => 1),
            'custom' => array('values' => 1),
            default  => array(),
        });
        $field      = array_replace($field, array_map(static fn ($value) => is_array($value) ? $hookValues : '', $kept));
        $filtered   = osc_apply_filter('admin_form_render_field', $field, $pageId, $hookValues);

        $data = (new Field(array_replace(is_array($filtered) ? $filtered : $field, $kept)))->data(true);

        return self::row($data, $errors);
    }

    /**
     * A field's data run through its control part (or the locale tabs) and its row.
     *
     * @param array<string,mixed>       $data
     * @param list<array<string,mixed>> $errors
     */
    private static function row(array $data, array &$errors): string
    {
        if (isset($data['locales'])) {
            foreach ($data['locales'] as $i => $locale) {
                $control = $locale['control'];
                $data['locales'][$i]['control_html'] = FormParts::render(FormParts::fieldPart($control['kind']), $control);
                if ($locale['error'] !== '') {
                    $errors[] = self::errorEntry($control, $data['label'], $locale['code'], $locale['error']);
                }
            }
            $data['control_html'] = FormParts::render(FormParts::TRANSLATED, $data);
        } else {
            $data['control_html'] = FormParts::render(FormParts::fieldPart($data['kind']), $data);
            if ($data['error'] !== '') {
                $errors[] = self::errorEntry($data, $data['label'], '', $data['error']);
            }
        }

        return FormParts::render(FormParts::ROW, $data);
    }

    /**
     * @param array<string,mixed> $control
     *
     * @return array{id:string,error_id:string,label:string,code:string,text:string}
     */
    private static function errorEntry(array $control, string $label, string $code, string $text): array
    {
        return array(
            'id'       => (string)$control['id'],
            'error_id' => (string)$control['error_id'],
            'label'    => $label,
            'code'     => $code,
            'text'     => $text,
        );
    }
}
