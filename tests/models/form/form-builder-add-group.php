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
 * The New form dialog: one add_group post creates the form with its categories, the form editor
 * saves the same categories[] back, and the dialog and the editor print the same tree.
 * Usage: php tests/models/form/form-builder-add-group.php
 */

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\admin\ajax\FormBuilderAjax;

$admin  = api_admin_boot('osc_models_form_builder_add_group');
$p      = DB_TABLE_PREFIX;
$locale = seed_locale($admin);
foreach (array('language' => $locale) as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
if (!function_exists('osc_add_flash_ok_message')) {
    function osc_add_flash_ok_message($msg, $section = 'pubMessages')
    {
    }
}
$cars  = seed_category($admin, 'Cars', null, $locale);
$boats = seed_category($admin, 'Boats', null, $locale);
$vans  = seed_category($admin, 'Vans', null, $locale);

/** Runs a handler with the posted values and returns what it answered. */
$call = static function (string $method, array $post): array {
    foreach (array('id', 'group_name', 'group_slug', 'categories') as $k) {
        Params::setParam($k, null);
    }
    foreach ($post as $k => $v) {
        Params::setParam($k, $v);
    }
    $handler = (new ReflectionClass(FormBuilderAjax::class))->newInstanceWithoutConstructor();
    ob_start();
    $handler->$method();

    return json_decode((string) ob_get_clean(), true);
};
$cats  = static function (int $group) use ($admin, $p): array {
    $ids = array();
    $res = $admin->query("SELECT fk_i_category_id FROM {$p}t_meta_group_categories WHERE fk_i_group_id = $group");
    while ($row = $res->fetch_row()) {
        $ids[] = (int) $row[0];
    }
    sort($ids);

    return $ids;
};
$count = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_meta_group")->fetch_row()[0];

harness_section('add_group with categories');
$r  = $call('addGroup', array('group_name' => 'Boat details', 'categories' => array((string) $boats, (string) $vans)));
$id = (int) ($r['group_id'] ?? 0);
pin('created', 0, $r['error'] ?? null);
pin('the form is shown on both categories', array($boats, $vans), $cats($id));
pin('the reply names the form', 'Boat details', $r['group_name'] ?? null);

$r = $call('addGroup', array('group_name' => 'No categories'));
pin('a form with no categories is made, shown nowhere', array(0, array()), array($r['error'] ?? null, $cats((int) ($r['group_id'] ?? 0))));

$before = $count();
$r      = $call('addGroup', array('group_name' => '  ', 'categories' => array((string) $cars)));
pin('an empty name saves nothing', array(1, $before), array($r['error'] ?? null, $count()));
pin('and no category link is left', 0, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_meta_group_categories WHERE fk_i_category_id = $cars")->fetch_row()[0]);

harness_section('the form editor saves the same categories');
$r = $call('groupPost', array('id' => (string) $id, 'group_name' => 'Boat details', 'categories' => array((string) $cars)));
pin('saved', 'Saved', $r['ok'] ?? null);
pin('the categories are replaced, not added to', array($cars), $cats($id));
$r = $call('groupPost', array('id' => (string) $id, 'group_name' => 'Boat details'));
pin('none ticked clears them', array(), $cats($id));

harness_section('one tree for the dialog and the editor');
foreach (array('hSettings', 'hAdminUi', 'hPlugins', 'hWidgets', 'hFields', 'hForms', 'hItems') as $helper) {
    require_once ABS_PATH . 'oc-includes/osclass/helpers/' . $helper . '.php';
}
if (!function_exists('osc_admin_base_url')) {
    function osc_admin_base_url($index = false)
    {
        return 'http://test.example/oc-admin/' . ($index ? 'index.php' : '');
    }
}
require_once ABS_PATH . 'oc-admin/themes/modern/fields/ui.php';
$tree = array(
    array('pk_i_id' => 5, 's_name' => 'Cars <b>', 'categories' => array(array('pk_i_id' => 7, 's_name' => 'Vans', 'categories' => array()))),
    array('pk_i_id' => 6, 's_name' => 'Boats', 'categories' => array()),
);
$html = cfields_ui_cat_field($tree, array(7));
$doc  = new DOMDocument();
@$doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
$x = new DOMXPath($doc);
pin('every category is a categories[] box', array('5', '7', '6'), array_map(static fn (DOMNode $n): string => $n->getAttribute('value'), iterator_to_array($x->query('//input[@name="categories[]"]'))));
pin('the saved ones are ticked', array('7'), array_map(static fn (DOMNode $n): string => $n->getAttribute('value'), iterator_to_array($x->query('//input[@name="categories[]"][@checked]'))));
pin('the count line reads 1 of 3', '1 of 3 selected', trim($x->query('//*[@data-fb-tree-count]')->item(0)->textContent));
check('a name is escaped', str_contains($html, 'Cars &lt;b&gt;') && !str_contains($html, 'Cars <b>'), $html);
pin('the field is a labelled group', 'Show it on these categories', $x->query('//*[@role="group"]')->item(0)->getAttribute('aria-label'));

exit(harness_result());
