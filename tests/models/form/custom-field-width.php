<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * A custom field's Width and CSS class: saved by the editor, printed on the post form's wrapper.
 *
 * Usage:  php tests/models/form/custom-field-width.php     (standalone, own scratch database)
 *         php tests/run-models.php custom-field-width (as part of the suite)
 */

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\admin\ajax\FieldAjax;

$admin = api_admin_boot('osc_models_custom_field_width');
$p     = DB_TABLE_PREFIX;

require_once ABS_PATH . 'oc-includes/osclass/helpers/hFields.php';

$locale = seed_locale($admin);
Preference::getInstance()->set('language', $locale);
scratchdb_forget_cache();
osc_reset_preferences();
if (!function_exists('osc_current_admin_theme_path')) {
    function osc_current_admin_theme_path($file = '')
    {
        require_once ABS_PATH . 'oc-admin/themes/modern/' . $file;
    }
}
if (!function_exists('osc_enqueue_script')) {
    function osc_enqueue_script($id)
    {
    }
}
if (!function_exists('osc_enqueue_style')) {
    function osc_enqueue_style($id)
    {
    }
}

$catId  = seed_category($admin, 'Tools');
$itemId = seed_item($admin, $catId);

/** Save a field through the editor with the given posted values. */
$save = static function (int $id, string $type, array $post) use ($locale): void {
    foreach (['width', 'class', 'field_type', 'id', 's_name'] as $k) {
        Params::setParam($k, '');
    }
    Params::setParam('id', (string) $id);
    Params::setParam('builder', '1');
    Params::setParam('s_name', 'Field ' . $id);
    Params::setParam('field_type', $type);
    Params::setParam('meta_s_name', array($locale => 'Field ' . $id));
    foreach ($post as $k => $v) {
        Params::setParam($k, $v);
    }
    $handler = (new ReflectionClass(FieldAjax::class))->newInstanceWithoutConstructor();
    ob_start();
    $handler->editPost();
    ob_end_clean();
};
$meta = static fn (int $id): array => json_decode((string) $admin->query("SELECT s_meta FROM {$p}t_meta_fields WHERE pk_i_id = $id")->fetch_row()[0], true) ?: array();
$wrapper = static function (int $id) use ($catId, $itemId): string {
    ob_start();
    FieldForm::renderFieldList(Field::getInstance()->findByCategoryItem($catId, $itemId));
    $html = (string) ob_get_clean();

    return preg_match('#<div class="(meta[^"]*)"><label[^>]*>Field ' . $id . '</label>#', $html, $m) ? $m[1] : $html;
};

$text = seed_meta_field($admin, 'Model', 'TEXT', $catId, 'f' . 1);
$area = seed_meta_field($admin, 'Notes', 'TEXTAREA', $catId, 'f' . 2);

harness_section('save');
$save($text, 'TEXT', ['width' => 'half', 'class' => 'big "x" onclick=y <b> tall', 'cfg_rules' => '']);
$m = $meta($text);
pin('width and a cleaned class are stored', ['half', 'big tall'], [$m['width'] ?? null, $m['class'] ?? null]);
$save($text, 'TEXT', ['width' => 'wide', 'class' => '']);
$m = $meta($text);
pin('a bad width is saved as Auto and an empty class removes it', [false, false], [isset($m['width']), isset($m['class'])]);

$rules = ['show_when' => ['field' => 'x', 'op' => 'filled']];
$admin->query("UPDATE {$p}t_meta_fields SET s_meta = '" . $admin->real_escape_string((string) json_encode(['rules' => $rules, 'cascade_parent' => 'x'])) . "' WHERE pk_i_id = $text");
$save($text, 'TEXT', ['width' => 'full', 'cfg_rules' => json_encode($rules)]);
$m = $meta($text);
pin('width saved beside other keys', 'full', $m['width'] ?? null);
pin('locale is still saved', true, isset($m['locale']));

harness_section('the post form wrapper');
$save($text, 'TEXT', []);
$save($area, 'TEXTAREA', []);
pin('TEXT is half by its type', 'meta oe-item-field oe-item-field--half', $wrapper($text));
pin('TEXTAREA is full by its type', 'meta oe-item-field oe-item-field--full', $wrapper($area));
$save($text, 'TEXT', ['width' => 'full', 'class' => 'wide-box']);
pin('saved width and class win', 'meta oe-item-field oe-item-field--full wide-box', $wrapper($text));

harness_section('a name typed only in another language');
$save($text, 'TEXT', ['meta_s_name' => [$locale => '', 'de_DE' => 'Modell'], 'width' => 'half']);
pin('saving keeps a name and the post form label', array('Modell', 1), array(
    $admin->query("SELECT s_name FROM {$p}t_meta_fields WHERE pk_i_id = $text")->fetch_row()[0],
    preg_match('#<label[^>]*>Modell</label>#', (function () use ($catId, $itemId): string {
        ob_start();
        FieldForm::renderFieldList(Field::getInstance()->findByCategoryItem($catId, $itemId));

        return (string) ob_get_clean();
    })()),
));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
