<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The settings form as it was drawn before the admin theme's form parts: core printed the
 * markup itself through the osc_admin_* helpers. The reference the parts are compared with; do not edit it.
 */

use mindstellar\admin\form\store\StoreFactory;
use mindstellar\admin\ui\Form;
use mindstellar\admin\ui\PageState;
use mindstellar\settings\SettingsImage;

/**
 * @param array<string,mixed> $page
 * @param array<string,mixed> $values
 * @param array<string,mixed> $opts
 */
function legacy_settings_form(array $page, array $values, array $opts = array()): void
{
    if (!isset($page['id'], $page['groups'])) {
        return;
    }

    $route = isset($opts['route']) && is_array($opts['route'])
        ? $opts['route']
        : array('page' => 'settings', 'action' => 'custom_post', 'id' => $page['id']);

    osc_admin_form_open(array(
        'url'    => $opts['url'] ?? null,
        'name'   => $opts['name'] ?? null,
        'upload' => !empty($opts['upload']) || legacy_settings_has_image($page),
        'page'   => $route['page'] ?? null,
        'action' => $route['action'] ?? null,
        'fields' => array_diff_key($route, array('page' => true, 'action' => true)),
        'stack'  => true,
    ));

    foreach ($page['groups'] as $index => $group) {
        legacy_settings_open_group($group, $index, ($opts['titles'] ?? true) !== false);

        foreach ($group['fields'] as $field) {
            legacy_settings_field($field, $page, $values);
        }

        osc_run_hook('settings_page_after_group', $page['id'], $group, $index);

        osc_admin_section_close();
    }

    osc_admin_form_close($opts['actions'] ?? array(), array('dirty' => true));
}

/** @param array<string,mixed> $group */
function legacy_settings_open_group(array $group, int $index, bool $titled): void
{
    $title  = $group['title'];
    $anchor = $title !== '' ? Form::anchor($title) : '';

    if ($index === 0 && $title === PageState::headerTitle()) {
        $titled = false;
    }

    if ($titled && $title !== '' && !PageState::titled()) {
        osc_admin_section('', array('id' => $anchor));
        osc_admin_page_head($title);
        if ($group['intro'] !== '') {
            echo '<p class="form-intro osc-section-intro">' . osc_esc_html($group['intro']) . '</p>';
        }

        return;
    }

    osc_admin_section($titled ? $title : '', array('id' => $anchor, 'intro' => $group['intro']));
}

/** @param array<string,mixed> $page */
function legacy_settings_has_image(array $page): bool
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
 * @param array<string,mixed> $field
 * @param array<string,mixed> $page
 * @param array<string,mixed> $values
 */
function legacy_settings_field(array $field, array $page, array $values): void
{
    $pageId = $page['id'];
    $name   = $field['name'];
    if ($field['type'] === 'custom') {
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
            $field['stored'] = StoreFactory::forPage($page)->isStored($name, $field);
        }
        $locales = osc_settings_field_locales($field);
        if ($locales !== array()) {
            $field['locales'] = $locales;
        }
    }

    $filtered = osc_apply_filter('admin_form_render_field', $field, $pageId, $values);

    osc_admin_field(is_array($filtered) ? $filtered : $field);
}

/* file end: ./tests/lib/legacy-settings-form.php */
