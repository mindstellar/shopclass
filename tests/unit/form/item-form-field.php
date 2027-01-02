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
 * ListingFormPrinter::field() prints one built-in listing field: label (the admin's word, escaped),
 * a Required mark only when Required, the control, its help and error linked by
 * aria-describedby. An Off field prints nothing. The wrapper class and the label's for/id
 * pairing are what themes style and rely on.
 *
 * Usage: php tests/unit/form/item-form-field.php
 */

use mindstellar\listing\form\ListingForm;
use mindstellar\listing\form\ListingFormPrinter;

error_reporting(E_ALL & ~E_DEPRECATED);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';

$admin = scratchdb_session('osc_item_form_field');
seed_locale($admin);
seed_currency($admin, 'USD', 'US Dollar');
seed_currency($admin, 'EUR', 'Euro');
seed_country($admin, 'US', 'United States');
osc_set_preference('language', 'en_US');
osc_set_preference('dateFormat', 'F j, Y');

osc_set_preference('enableField#f_price@items', '1');
osc_set_preference('enableField#images@items', '1');

/** The refusal lines the form shows, by pointer. */
function set_errors(array $errors): void
{
    Session::getInstance()->_setForm('form_errors', $errors);
}

ListingForm::declare();
View::getInstance()->_exportVariableToView('item', array(
    's_contact_name' => 'Ann', 's_contact_email' => 'ann@example.test', 's_contact_phone' => '555', 'i_price' => null,
    'locale' => array('en_US' => array('s_title' => 'Bike', 's_description' => 'Red bike')),
));
View::getInstance()->_exportVariableToView('resources', array());

$capture = static function (string $name, array $args = array()): string {
    ob_start();
    ListingFormPrinter::field($name, $args);

    return (string) ob_get_clean();
};
$save = static function (string $name, array $words = array(), array $rules = array()): void {
    $store = new \mindstellar\form\FormSettings();
    $store->saveRules('listing', $name, array(), array('en_US' => $words));
    if ($rules !== array()) {
        $store->saveRules('listing', $name, $rules);
    }
};
$evil = '<script>alert(1)</script>';

harness_section('label, control and Required mark');
foreach (array('title', 'description', 'price', 'contact_name', 'contact_email', 'contact_phone') as $name) {
    $out = $capture($name);
    check($name . ': the label points at its control', preg_match('/<label class="oe-item-field__label" for="([^"]+)"/', $out, $m) === 1 && str_contains($out, 'id="' . $m[1] . '"'));
}
check('the wrapper names the field and its declared width', str_contains($capture('title'), '<div class="oe-item-field oe-item-field--title oe-item-field--full">'));
check('title is Required: mark and screen-reader text', str_contains($capture('title'), 'aria-hidden="true">*</span><span class="oe-sr-only"> Required</span>'));
$out = $capture('price');
check('an Optional field has no Required mark', !str_contains($out, 'oe-item-field__req') && !str_contains($out, 'Required'));
$envMode = osc_is_shop_mode() ? 'shop' : 'classifieds';
scratchdb_pin_site_mode($admin, 'classifieds');
$out = $capture('price');
check('price has a hidden Currency label for the select', str_contains($out, 'for="currency">Currency</label>') && str_contains($out, 'id="currency"'));
scratchdb_pin_site_mode($admin, 'shop');
$out = $capture('price');
check('a shop has one currency: hidden, no select and no label', !str_contains($out, '<select') && !str_contains($out, 'for="currency"') && str_contains($out, 'type="hidden"'));
scratchdb_pin_site_mode($admin, $envMode);
$save('price', array(), array('mode' => 'required'));
check('Required price gets the mark', str_contains($capture('price'), 'oe-item-field__req'));
$save('contact_phone', array(), array('mode' => 'required'));
check('Required phone: mark and the browser attribute', str_contains($out = $capture('contact_phone'), 'oe-item-field__req') && str_contains($out, 'required="required"'));
check('e-mail has the show-e-mail checkbox with its label', str_contains($out = $capture('contact_email'), 'name="showEmail"') && str_contains($out, 'for="showEmail"'));
check('photos have a label line and the uploader', str_contains($out = $capture('photos'), '>Photos</p>') && str_contains($out, 'osc-uploader'));

harness_section('a saved price');
$item = View::getInstance()->_get('item');
View::getInstance()->_exportVariableToView('item', array('i_price' => 12500000, 'fk_c_currency_code' => 'USD'));
preg_match('/<input[^>]*id="price"[^>]*>/', $capture('price'), $box);
pin('the price box shows a saved price as typed', true, str_contains($box[0] ?? '', 'value="12.50"'));
View::getInstance()->_exportVariableToView('item', $item);

harness_section('args');
$out = $capture('title', array('class' => 'sf-field', 'label_class' => 'lbl', 'req_class' => 'sf-req'));
check('class, label_class and req_class land on their elements', str_contains($out, 'oe-item-field--full sf-field"') && str_contains($out, 'oe-item-field__label lbl"') && str_contains($out, 'oe-item-field__req sf-req"'));
check('an unknown field prints nothing', $capture('nope') === '');

harness_section('words: help, error, label, escaping');
// A row written around the store (an import, a hand edit) must still come out escaped.
osc_set_preference('form_listing', json_encode(array('v' => 1, 'fields' => array('description' => array('locale' => array('en_US' => array(
    'label' => 'About ' . $evil, 'help' => 'Help ' . $evil, 'placeholder' => 'Hint ' . $evil,
)))))));
set_errors(array('/description/en_US' => 'Too short ' . $evil));
$out = $capture('description');
check('label override is printed, escaped', str_contains($out, 'About &lt;script&gt;alert(1)&lt;/script&gt;'));
check('help and error lines are printed, escaped', str_contains($out, 'id="descriptionen_US-help">Help &lt;script&gt;') && str_contains($out, 'id="descriptionen_US-error">Too short &lt;script&gt;'));
check('the control names both in aria-describedby', str_contains($out, 'aria-describedby="descriptionen_US-error descriptionen_US-help"') || str_contains($out, 'aria-describedby="descriptionen_US-help descriptionen_US-error"'));
check('placeholder is escaped', str_contains($out, 'placeholder="Hint &lt;script&gt;'));
check('no raw script anywhere', !str_contains($out, '<script'));
set_errors(array());

harness_section('width and CSS class');
check('Title is declared full, Price half', str_contains($capture('title'), 'oe-item-field--full') && str_contains($capture('price'), 'oe-item-field--price oe-item-field--half"'));
check('Location is full and carries its width on the outer div', str_contains($capture('location'), 'oe-item-field--location oe-item-field--full'));
$store = new \mindstellar\form\FormSettings();
$store->saveRules('listing', 'title', array('width' => 'half'));
check('a saved Half overrides the declared Full', str_contains($capture('title'), 'oe-item-field--half') && !str_contains($capture('title'), 'oe-item-field--full'));
$store->saveRules('listing', 'title', array('width' => ''));
check('Auto goes back to the declared width', str_contains($capture('title'), 'oe-item-field--full'));
$store->saveRules('listing', 'title', array('class' => 'big "x" onclick=y <b>'));
check('a class is cleaned and printed before the theme class', str_contains($out = $capture('title', array('class' => 'sf')), 'oe-item-field--full big sf"') && !str_contains($out, 'onclick'));
$store->saveRules('listing', 'title', array('class' => ''));
check('an empty class clears it', !str_contains($capture('title'), 'big'));
osc_set_preference('form_listing', json_encode(array('v' => 1, 'fields' => array('title' => array('class' => 'a" onmouseover="x')))));
check('a class written around the store is escaped on output', str_contains($out = $capture('title'), 'a&quot; onmouseover=&quot;x') && !str_contains($out, '"x'));
osc_set_preference('form_listing', '');

harness_section('settings');
check('osc_set_preference answers true and keeps the section apart', osc_set_preference('probe', '1', 'plugin') === true && osc_get_preference('probe', 'plugin') === '1' && osc_get_preference('probe') === '');

harness_section('Off');
$save('price', array(), array('mode' => 'off'));
$save('contact_phone', array(), array('mode' => 'off'));
check('Off price prints nothing', $capture('price') === '');
check('Off phone prints nothing', $capture('contact_phone') === '');

exit(harness_result());
