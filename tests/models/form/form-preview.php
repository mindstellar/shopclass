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
 * The Forms screen's Preview tab: a custom form shows its fields in saved order with core's own
 * controls, a built-in form is drawn from its field list, and only admins can ask for it.
 * Usage: php tests/models/form/form-preview.php
 */

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\admin\ajax\AjaxRegistry;
use mindstellar\admin\ajax\FormBuilderAjax;
use mindstellar\admin\ui\FormPreview;
use mindstellar\form\builder\FormService;
use mindstellar\form\FormSettings;

$admin = api_admin_boot('osc_models_form_preview');
foreach (array('hSettings', 'hAdminUi', 'hPlugins', 'hWidgets', 'hFields', 'hForms', 'hItems') as $helper) {
    require_once ABS_PATH . 'oc-includes/osclass/helpers/' . $helper . '.php';
}
$p  = DB_TABLE_PREFIX;
$en = seed_locale($admin);
Preference::getInstance()->set('language', $en);
scratchdb_forget_cache();
osc_reset_preferences();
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
        require_once ABS_PATH . 'oc-admin/themes/modern/' . $file;
    }
}
if (!function_exists('_n')) {
    function _n($one, $many, $count)
    {
        return $count == 1 ? $one : $many;
    }
}

/** A controller with no request behind it. */
final class FormPreviewController extends CAdminAjax
{
    public function __construct()
    {
    }
}

$dom = static function (string $html): DOMXPath {
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');

    return new DOMXPath($doc);
};
/** The data-fb-pv keys of the fields drawn, in order. */
$keys = static fn (string $html): array => array_map(
    static fn (DOMNode $n): string => $n->attributes->getNamedItem('data-fb-pv')->nodeValue,
    iterator_to_array($dom($html)->query('//div[contains(@class,"fb-pv-field")]'))
);
/** One field's block, as markup. */
$block = static function (string $html, string $key) use ($dom): string {
    $x    = $dom($html);
    $node = $x->query('//div[@data-fb-pv="' . $key . '"]')->item(0);

    return $node === null ? '' : (string) $node->ownerDocument->saveHTML($node);
};
$meta  = static fn (array $m): string => $admin->real_escape_string((string) json_encode($m));

$make  = seed_meta_field($admin, 'Make <b>"x', 'TEXT', null, 'make');
$fuel  = seed_meta_field($admin, 'Fuel', 'DROPDOWN', null, 'fuel');
$gear  = seed_meta_field($admin, 'Gearbox', 'DROPDOWN', null, 'gearbox');
$admin->query("UPDATE {$p}t_meta_fields SET b_required = 1, s_meta = '" . $meta(array('width' => 'full', 'rules' => array('required_when' => array('field' => 'fuel', 'op' => 'neq', 'value' => 'Diesel')))) . "' WHERE pk_i_id = $make");
$admin->query("UPDATE {$p}t_meta_fields SET s_options = 'Petrol,Diesel,Hybrid' WHERE pk_i_id = $fuel");
$admin->query("UPDATE {$p}t_meta_fields SET s_options = 'Automatic,Manual' WHERE pk_i_id = $gear");
$admin->query("UPDATE {$p}t_meta_fields SET s_meta = '" . $meta(array(
    'type'  => 'DROPDOWN',
    'rules' => array('show_when' => array('field' => 'gearbox', 'op' => 'eq', 'value' => 'Automatic')),
    'width' => 'half',
)) . "' WHERE pk_i_id = $fuel");
scratchdb_forget_cache();
$formId = (int) FieldGroup::getInstance()->insertGroup('Vehicle <details>', 'vehicle');
(new FormService())->setFormFields($formId, array($gear, $make, $fuel));
$emptyId = (int) FieldGroup::getInstance()->insertGroup('Empty', 'empty');

harness_section('a custom form');
$html = (new FormPreview())->custom($formId);
$x    = $dom($html);
pin('fields come in the saved order', array((string) $gear, (string) $make, (string) $fuel), $keys($html));
check('the form name is the heading, escaped', str_contains($html, '<h3>Vehicle &lt;details&gt;</h3>'), $html);
check('the preview is inert', $x->query('//div[contains(@class,"fb-preview")][@inert]')->length === 1, $html);
check('the field name is escaped', str_contains($html, 'Make &lt;b&gt;&quot;x') && !str_contains($html, 'Make <b>'), $html);
pin('the star is on the required field only', array(0, 1, 0), array(
    $dom($block($html, (string) $gear))->query('//*[contains(@class,"fb-req")]')->length,
    $dom($block($html, (string) $make))->query('//*[contains(@class,"fb-req")]')->length,
    $dom($block($html, (string) $fuel))->query('//*[contains(@class,"fb-req")]')->length,
));
$fuelHtml = $block($html, (string) $fuel);
check('the dropdown lists its choices', str_contains($fuelHtml, 'Petrol') && str_contains($fuelHtml, 'Diesel') && str_contains($fuelHtml, 'Hybrid'), $fuelHtml);
check('a field with a show rule says so', str_contains($fuelHtml, 'Shown only when Gearbox is Automatic'), $fuelHtml);
check('a rule with another test says that test', str_contains($block($html, (string) $make), 'Required only when Fuel is not Diesel'), $block($html, (string) $make));
check('a field with no rule has no hint', !str_contains($block($html, (string) $gear), 'only when'), $block($html, (string) $gear));
check('width half is carried', str_contains($fuelHtml, 'is-half') && !str_contains($block($html, (string) $make), 'is-half'), $fuelHtml);
check('a field with no saved width follows its type, as on the post form', str_contains($block($html, (string) $gear), 'is-half'), $block($html, (string) $gear));
Params::setParam('meta', array($make => 'Typed in the request'));
Session::getInstance()->_setForm('meta_' . $fuel, 'Diesel');
$saved = (new FormPreview())->custom($formId);
Params::setParam('meta', null);
Session::getInstance()->_setForm('meta_' . $fuel, '');
$fuelSaved = $dom($block($saved, (string) $fuel));
pin('only saved data shows: no request or kept-form value', array(false, 0), array(
    str_contains($saved, 'Typed in the request'), $fuelSaved->query('//option[@selected]')->length,
));
check('no script is printed', !str_contains($html, '<script'), $html);
check('nothing is outlined by default', $x->query('//div[contains(@class,"is-on")]')->length === 0, $html);
$on = $dom((new FormPreview())->custom($formId, (string) $make));
pin('the field in `on` is outlined, and only it', array(1, 'is-on'), array(
    $on->query('//div[contains(@class,"is-on")]')->length,
    $on->query('//div[contains(@class,"is-on")]')->item(0)->attributes->getNamedItem('data-fb-pv')->nodeValue === (string) $make ? 'is-on' : 'wrong',
));
check('a form with no fields prints a quiet line, not a preview', !str_contains((new FormPreview())->custom($emptyId), 'fb-preview') && str_contains((new FormPreview())->custom($emptyId), 'No fields yet.'));
check('a missing form is said so', str_contains((new FormPreview())->custom(999999), 'could not be found'));

harness_section('every kind of field');
$typed = array();
foreach (array('TEXTAREA', 'RADIO', 'CHECKBOX', 'DATE', 'DATEINTERVAL', 'NUMBER') as $type) {
    $typed[$type] = seed_meta_field($admin, ucfirst(strtolower($type)), $type, null, 'kind-' . strtolower($type));
    $admin->query("UPDATE {$p}t_meta_fields SET s_options = 'One,Two' WHERE pk_i_id = " . $typed[$type]);
}
scratchdb_forget_cache();
$kinds = (int) FieldGroup::getInstance()->insertGroup('Kinds', 'kinds');
(new FormService())->setFormFields($kinds, array_values($typed));
$html = (new FormPreview())->custom($kinds);
check('each type draws a control; no script and no empty label', count($keys($html)) === 6 && !str_contains($html, '<script') && !preg_match('#<label[^>]*></label>#', $html), $html);
foreach ($typed as $type => $id) {
    check($type . ' has an input, select or textarea', (bool) preg_match('/<(input|select|textarea)\b/', $block($html, (string) $id)), $block($html, (string) $id));
}

harness_section('a built-in form');
osc_set_preference('form_listing', '');
$store = new FormSettings();
$store->saveRules('listing', 'price', array('mode' => 'required'), array('en_US' => array('label' => 'Cost & more', 'help' => 'In rupees', 'placeholder' => 'e.g. "500"')));
$store->saveRules('listing', 'photos', array('mode' => 'optional'));
$store->saveRules('listing', 'city_area', array('mode' => 'off'));
$html = (new FormPreview())->builtin('listing');
check('Off fields are left out', !in_array('city_area', $keys($html), true) && in_array('address', $keys($html), true), implode(',', $keys($html)));
pin('the others follow the saved order', array_values(array_diff($store->order('listing'), array('city_area'))), $keys($html));
$price = $block($html, 'price');
check('the saved label is used, escaped', str_contains($price, 'Cost &amp; more'), $price);
check('the saved help shows', str_contains($price, 'In rupees'), $price);
pin('the saved placeholder is the box\'s placeholder, escaped', 'e.g. "500"', $dom($price)->query('//input')->item(0)?->getAttribute('placeholder'));
check('Required is starred', str_contains($price, 'fb-req'), $price);
check('Optional is not', !str_contains($block($html, 'address'), 'fb-req'), $block($html, 'address'));
check('description is a textarea and photos a file box', str_contains($block($html, 'description'), '<textarea') && str_contains($block($html, 'photos'), 'type="file"'), $html);
check('the form title heads it', str_contains($html, '<h3>Listing basics</h3>'), $html);
check('`on` outlines a built-in field', str_contains($block((new FormPreview())->builtin('listing', 'title'), 'title'), 'is-on'));
check('an unknown form is said so', str_contains((new FormPreview())->builtin('nope'), 'could not be found'));

harness_section('the ajax action');
$route = AjaxRegistry::route('form_preview');
pin('it is routed to the builder and needs no token (read only)', array(FormBuilderAjax::class, 'preview', false), array($route['handler'] ?? null, $route['method'] ?? null, $route['csrf'] ?? null));
pin('a moderator is refused', false, AjaxRegistry::moderatorMay('form_preview'));
$ask = static function (array $q): string {
    foreach (array('form', 'builtin', 'on') as $k) {
        Params::setParam($k, null);
    }
    foreach ($q as $k => $v) {
        Params::setParam($k, $v);
    }
    ob_start();
    (new FormBuilderAjax(new FormPreviewController()))->preview();

    return (string) ob_get_clean();
};
check('form=<id> answers that form', str_contains($ask(array('form' => (string) $formId)), 'Vehicle &lt;details&gt;'));
check('builtin=<id> answers that built-in form', str_contains($ask(array('builtin' => 'listing', 'on' => 'price')), 'Listing basics'));

exit(harness_result());
