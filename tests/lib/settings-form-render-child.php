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
 * Draws one settings form in its own process (the page title state and the group tabs are once
 * per request), through the form parts or through the old core-printed markup, and prints
 * {"html": ..., "hooks": [...]} as JSON.
 *
 * Usage:  php tests/lib/settings-form-render-child.php <scratch db> <new|legacy> <scenario> <header> <admin id>
 * Scenarios: list | core:<page id>[:notitle] | sitemap | declared | declared-rejected | theme
 * Header:    none | same (the first group's title) | other
 */

define('OC_ADMIN', true);

[, $database, $mode, $scenario, $header] = $argv;

if ($mode === 'legacy') {
    require_once __DIR__ . '/legacy-settings-form.php';
    // Defined before the helpers load, so every caller below draws the old way.
    function osc_admin_settings_form($page, array $opts = array())
    {
        legacy_settings_form(
            is_array($page) ? $page : (array) osc_settings_page($page),
            $opts['values'] ?? array(),
            $opts
        );
    }
}

require_once __DIR__ . '/boot.php';
require_once __DIR__ . '/scratchdb.php';
require_once __DIR__ . '/admin-shell.php';

use mindstellar\admin\form\CoreSettings;
use mindstellar\admin\SettingsSearch;
use mindstellar\admin\ui\PageState;

scratchdb_bootstrap($database)->select_db($database);
osc_set_preference('version', OSCLASS_VERSION);
test_sign_in_admin((int) ($argv[5] ?? 1));

SettingsSearch::registerCore();

if ($scenario === 'list') {
    echo json_encode(array_keys(osc_settings_pages()));

    return;
}

$hooks = array();
osc_add_filter('admin_form_render_field', static function ($field, $pageId) use (&$hooks) {
    $hooks[] = 'filter:' . $pageId . ':' . $field['name'];

    return $field;
});
osc_add_hook('settings_page_after_group', static function ($pageId, $group, $index) use (&$hooks) {
    $hooks[] = 'after:' . $pageId . ':' . $index;
    echo '<p class="after-group">' . osc_esc_html($pageId . ' ' . $index) . '</p>';
});

/** Every field kind, in groups that cover the rest of what a declared page can do. */
function declared_spec(string $id, string $menu): array
{
    $kinds = array(
        array('name' => 'c_text', 'type' => 'text', 'label' => 'Text "quoted" <b>', 'help' => 'A <hint> & more', 'prefix' => 'Before', 'suffix' => 'after', 'required' => true, 'default' => 'dflt'),
        array('name' => 'c_email', 'type' => 'email', 'label' => 'E-mail', 'width' => 'text', 'help' => 'Careful with this', 'help_tone' => 'warning'),
        array('name' => 'c_url', 'type' => 'url', 'label' => 'URL'),
        array('name' => 'c_tel', 'type' => 'tel', 'label' => 'Phone'),
        array('name' => 'c_num', 'type' => 'number', 'label' => 'Number', 'min' => 1, 'max' => 9, 'step' => 2, 'suffix' => 'items'),
        array('name' => 'c_color', 'type' => 'color', 'label' => 'Colour'),
        array('name' => 'c_secret', 'type' => 'secret', 'label' => 'Key', 'write_only' => true),
        array('name' => 'c_secret2', 'type' => 'secret', 'label' => 'Token', 'write_only' => false),
        array('name' => 'c_area', 'type' => 'textarea', 'label' => 'Notes', 'rows' => 3, 'monospace' => true),
        array('name' => 'c_rich', 'type' => 'richtext', 'label' => 'Rich'),
        array('name' => 'c_select', 'type' => 'select', 'label' => 'Choice', 'options' => array('a' => 'Alpha', 'b' => 'Beta "b"', 'c' => 'Gamma')),
        array('name' => 'c_radio', 'type' => 'radio', 'label' => 'Radio', 'options' => array('x' => 'X', 'y' => 'Y'), 'help' => 'Pick one'),
        array('name' => 'c_check', 'type' => 'checkbox', 'label' => 'Switch', 'row_label' => 'Row label', 'help' => 'Checkbox help'),
        array('name' => 'c_hidden', 'type' => 'hidden', 'label' => 'Hidden'),
        array('name' => 'c_image', 'type' => 'image', 'label' => 'Picture'),
        array('name' => 'c_modes', 'type' => 'category_modes', 'label' => 'Categories', 'modes' => array('show' => 'Show', 'hide' => 'Hide')),
        array('name' => 'c_custom', 'type' => 'custom', 'label' => 'Custom', 'render' => static function () {
            $GLOBALS['hooks'][] = 'render:c_custom';
            echo '<span class="custom-out">custom</span>';
        }),
    );
    $more = array(
        array('name' => 'm_master', 'type' => 'select', 'label' => 'Master', 'options' => array('one' => 'One', 'two' => 'Two')),
        array('name' => 'm_dep', 'type' => 'text', 'label' => 'Depends on two', 'depends' => 'm_master', 'depends_value' => 'two'),
        array('name' => 'm_dep_on', 'type' => 'text', 'label' => 'Depends on a switch', 'depends' => 'c_check'),
        array('name' => 'm_tr', 'type' => 'text', 'label' => 'Translated', 'translate' => true, 'help' => 'Per language'),
        array('name' => 'm_tra', 'type' => 'textarea', 'label' => 'Translated area', 'translate' => true),
        array('name' => 'm_norow', 'type' => 'text', 'label' => 'No row', 'row' => false),
        array('name' => 'm_stack', 'type' => 'text', 'label' => 'Stacked', 'layout' => 'stacked', 'disabled' => true, 'attrs' => array('data-x' => 'y', 'readonly' => true)),
    );

    return array(
        'title'  => 'Declared ' . $id,
        'menu'   => $menu,
        'intro'  => 'Page intro',
        'groups' => array(
            array('title' => 'Every kind', 'intro' => 'Group <intro>', 'fields' => $kinds),
            array('title' => '', 'fields' => $more),
            array('title' => 'Second "group"', 'fields' => array(array('name' => 'z_last', 'type' => 'text', 'label' => 'Last'))),
        ),
    );
}

$GLOBALS['hooks'] = &$hooks;

/** @param array<string,mixed> $page */
function set_header(array $page, string $header): void
{
    if ($header === 'same') {
        PageState::setHeaderTitle((string) ($page['groups'][0]['title'] ?? ''));
    } elseif ($header === 'other') {
        PageState::setHeaderTitle('Other title');
    }
}

ob_start();
if (str_starts_with($scenario, 'core:')) {
    [, $id] = explode(':', $scenario) + array(null, '');
    $opts   = CoreSettings::vars($id, 'x_post');
    if (str_ends_with($scenario, ':notitle')) {
        $opts['titles'] = false;
    }
    $page = osc_settings_page($id);
    set_header($page, $header);
    osc_admin_settings_form($id, $opts);
} elseif ($scenario === 'sitemap') {
    foreach (array('sitemap', 'robots') as $name) {
        foreach (array_keys(osc_settings_pages()) as $id) {
            if (str_contains($id, $name)) {
                osc_admin_settings_form($id, CoreSettings::vars($id, 'x_post'));
            }
        }
    }
} else {
    // The declared page through the view core draws for plugin and theme pages.
    $menu = $scenario === 'theme' ? 'appearance' : 'plugins';
    $spec = declared_spec('zz-all', $menu);
    osc_register_settings_page('zz-all', $spec);
    $page   = osc_settings_page('zz-all');
    $values = array(
        'c_text' => 'He said "hi" <i>', 'c_email' => 'a@b.test', 'c_num' => '5', 'c_color' => '#abcdef',
        'c_select' => 'b', 'c_radio' => 'y', 'c_check' => '1', 'c_hidden' => 'h', 'c_area' => "line1\nline2",
        'm_master' => 'two', 'm_tr' => array('en_US' => 'Hello', 'es_ES' => 'Hola "x"'), 'm_tra' => array('en_US' => 'A'),
        'c_secret2' => 'sec"ret',
    );
    if ($scenario === 'declared-rejected') {
        $values['c_text'] = '<script>bad</script>';
        osc_add_filter('admin_form_render_field', static function ($field) {
            if (in_array($field['name'], array('c_text', 'c_num', 'c_select', 'c_email'), true)) {
                $field['error'] = 'Wrong "' . $field['name'] . '" <value>';
            }

            return $field;
        });
    }
    View::newInstance()->_exportVariableToView('settings_page', $page);
    View::newInstance()->_exportVariableToView('settings_values', $values);
    set_header($page, 'none');
    require osc_base_path() . 'oc-includes/osclass/gui/admin/settings-page.php';
}
$html = (string) ob_get_clean();

echo json_encode(array('html' => $html, 'hooks' => $hooks), JSON_INVALID_UTF8_SUBSTITUTE);

/* file end: ./tests/lib/settings-form-render-child.php */
