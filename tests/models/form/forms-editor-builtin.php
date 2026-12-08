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
 * The built-in field editor posts back what it shows: render it, send every input it holds to the
 * save, and the same rules and words are stored. Then edit the inputs and the edit is stored.
 * Usage: php tests/models/form/forms-editor-builtin.php
 */

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\admin\ajax\FormBuilderAjax;
use mindstellar\form\FormSettings;

$admin = api_admin_boot('osc_models_forms_builtin');
foreach (array('hSettings', 'hAdminUi', 'hPlugins', 'hWidgets', 'hFields', 'hForms', 'hItems') as $helper) {
    require_once ABS_PATH . 'oc-includes/osclass/helpers/' . $helper . '.php';
}

$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_locale($admin, 'fr_FR', 'French');
seed_locale($admin, 'de_DE', 'German');
$admin->query("UPDATE {$p}t_locale SET b_enabled = 0 WHERE pk_c_code = 'de_DE'");
scratchdb_forget_cache();
osc_reset_preferences();
osc_set_preference('language', 'en_US');
osc_set_preference('admin_language', 'en_US');
\mindstellar\listing\form\ListingForm::declare();

if (!function_exists('osc_admin_base_url')) {
    function osc_admin_base_url($index = false)
    {
        return 'http://test.example/oc-admin/' . ($index ? 'index.php' : '');
    }
}
if (!function_exists('osc_current_admin_theme_path')) {
    function osc_current_admin_theme_path($file = '')
    {
        require ABS_PATH . 'oc-admin/themes/modern/' . $file;
    }
}
if (!function_exists('_e')) {
    function _e($text)
    {
        echo __($text);
    }
}

/** A controller that records the view instead of printing a page. */
final class BuiltinFormRecorder extends CAdminAjax
{
    public string $file = '';

    public function __construct()
    {
    }

    public function _exportVariableToView($key, $value)
    {
        View::getInstance()->_exportVariableToView($key, $value);
    }

    public function doView($file)
    {
        $this->file = $file;
    }
}

$params = static function (array $post): void {
    foreach (array('builtin', 'field', 'words', 'mode', 'level', 'width', 'class', 'place_style', 'from_list') as $k) {
        Params::setParam($k, null);
    }
    foreach ($post as $k => $v) {
        Params::setParam($k, $v);
    }
};
$save = static function (array $post) use ($params): array {
    $params($post);
    ob_start();
    (new FormBuilderAjax(new BuiltinFormRecorder()))->builtinFieldPost();

    return json_decode((string) ob_get_clean(), true) ?? array('unparsed' => true);
};
$panel = static function (array $post) use ($params): string {
    $params($post);
    $rec = new BuiltinFormRecorder();
    (new FormBuilderAjax($rec))->builtinField();
    ob_start();
    include ABS_PATH . 'oc-admin/themes/modern/' . $rec->file;

    return (string) ob_get_clean();
};

/** The name => value pairs a browser would post for the first form in the markup. */
$collect = static function (string $html): array {
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $post = array();
    foreach ((new DOMXPath($doc))->query('//form//input | //form//select | //form//textarea') as $el) {
        $name = $el->getAttribute('name');
        if ($name === '') {
            continue;
        }
        if ($el->nodeName === 'input' && in_array($el->getAttribute('type'), array('radio', 'checkbox'), true) && !$el->hasAttribute('checked')) {
            continue;
        }
        if ($el->nodeName === 'select') {
            $value = '';
            foreach ($el->getElementsByTagName('option') as $o) {
                if ($value === '' || $o->hasAttribute('selected')) {
                    $value = $o->getAttribute('value');
                }
            }
        } else {
            $value = $el->nodeName === 'textarea' ? $el->textContent : $el->getAttribute('value');
        }
        parse_str(urlencode($name) . '=' . urlencode($value), $one);
        $post = array_replace_recursive($post, $one);
    }

    return $post;
};
$state = static fn (string $f): array => array((new FormSettings())->rules('listing', $f), (new FormSettings())->saved('listing', $f)['locale'] ?? array());
$saveFor = static function (string $field) use ($panel, $collect, $save): array {
    $post = $collect($panel(array('builtin' => 'listing', 'field' => $field)));

    return array($post, $save($post));
};

harness_section('round trip');
osc_set_preference('form_listing', '');
$save(array('builtin' => 'listing', 'field' => 'price', 'mode' => 'required', 'width' => 'full', 'class' => 'big', 'words' => array(
    'en_US' => array('label' => 'Cost', 'help' => 'In rupees', 'placeholder' => '0'),
    'fr_FR' => array('help' => 'En roupies'),
)));
$before = $state('price');
[$post, $r] = $saveFor('price');
pin('the rendered form posts back the same rules and words', array(true, $before), array(isset($r['ok']), $state('price')));
pin('it posts every enabled language and no other', array(array('en_US', 'fr_FR'), 'price', 'listing'), array(array_keys($post['words']), $post['field'], $post['builtin']));

osc_set_preference('item_place_style', 'dropdown');
osc_set_preference('item_place_from_list', '1');
osc_set_preference('form_listing', '');
$before = $state('location');
[$post, $r] = $saveFor('location');
// A shop has no post form, so its editor leaves the field style out; the save must still keep the stored one.
$style = osc_is_shop_mode() ? null : 'dropdown';
pin('Location posts back its mode, level and places-from-list box, and its style outside a shop', array(true, $before, $style, '1'), array(isset($r['ok']), $state('location'), $post['place_style'] ?? null, $post['from_list']));

harness_section('edit');
$save(array('builtin' => 'listing', 'field' => 'price', 'words' => array('en_US' => array('label' => 'Cost'))));
[$post] = $saveFor('price');
$post['mode']                      = 'off';
$post['width']                     = 'half';
$post['class']                     = 'small';
$post['words']['fr_FR']['label']   = 'Prix';
$r = $save($post);
pin('an edited form saves what was changed', array(true, 'off', 'half', 'small', 'Prix', 'Cost'), array(
    isset($r['ok']), (new FormSettings())->rules('listing', 'price')['mode'], (new FormSettings())->rules('listing', 'price')['width'],
    (new FormSettings())->rules('listing', 'price')['class'], (new FormSettings())->words('listing', 'price', 'fr_FR')['label'], (new FormSettings())->words('listing', 'price', 'en_US')['label'],
));

exit(harness_result());
