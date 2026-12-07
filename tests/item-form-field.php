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
 * osc_item_form_field() prints one built-in listing field: label (the admin's word, escaped),
 * a Required mark only when Required, the control, its help and error linked by
 * aria-describedby. An Off field prints nothing. The wrapper class and the label's for/id
 * pairing are what themes style and rely on.
 *
 * DB-free.  Usage: php tests/item-form-field.php
 */

error_reporting(E_ALL & ~E_DEPRECATED);

define('ABS_PATH', dirname(__DIR__) . '/');

require_once ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/lib/harness.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSanitize.php';
require_once __DIR__ . '/lib/stubs.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hFields.php';

$GLOBALS['prefs']  = array();
$GLOBALS['errors'] = array();

function osc_get_preference($name)
{
    return $GLOBALS['prefs'][$name] ?? '';
}
function osc_set_preference($name, $value)
{
    $GLOBALS['prefs'][$name] = $value;

    return true;
}
function _e($text)
{
    echo $text;
}
function osc_field($item, $field, $locale)
{
    return $item[$field] ?? '';
}
function osc_get_locales(): array
{
    return array(array('pk_c_code' => 'en_US'));
}
function osc_language(): string
{
    return 'en_US';
}
function osc_current_ui_locale(): string
{
    return 'en_US';
}
function osc_form_error(string $pointer): string
{
    return $GLOBALS['errors'][$pointer] ?? '';
}
function osc_is_edit_page(): bool
{
    return false;
}
function osc_max_characters_per_title(): int
{
    return 80;
}
function osc_current_user_locale(): string
{
    return 'en_US';
}
function osc_is_web_user_logged_in(): bool
{
    return false;
}
function osc_prepare_price($price, $currency = null)
{
    return $price;
}
function osc_get_currencies(): array
{
    return array(array('pk_c_code' => 'USD', 's_description' => 'US Dollar'), array('pk_c_code' => 'EUR', 's_description' => 'Euro'));
}
function osc_keep_original_image(): bool
{
    return false;
}
function osc_normal_dimensions(): string
{
    return '640x480';
}
function osc_enqueue_script($name)
{
}
function osc_enqueue_style($name)
{
}
function osc_allowed_extension(): string
{
    return 'jpg,png';
}
function osc_max_size_kb(): int
{
    return 1024;
}
function osc_max_images_for_user($id): int
{
    return 5;
}
function osc_base_url($raw = false)
{
    return 'https://example.test/';
}
function osc_price_enabled_at_items(): bool
{
    return true;
}
function osc_images_enabled_at_items(): bool
{
    return true;
}
function osc_place_field(array $args = array()): void
{
    echo '<input name="place">';
}
function osc_register_form_slot(string $id, array $spec): void
{
    \mindstellar\form\slot\FormSlotRegistry::getInstance()->register($id, $spec);
}

require_once ABS_PATH . 'oc-includes/osclass/helpers/hItems.php';
_osc_form_slot_listing_declare();
View::getInstance()->_exportVariableToView('item', array(
    's_contact_name' => 'Ann', 's_contact_email' => 'ann@example.test', 's_contact_phone' => '555', 'i_price' => null,
    'locale' => array('en_US' => array('s_title' => 'Bike', 's_description' => 'Red bike')),
));
View::getInstance()->_exportVariableToView('resources', array());

$capture = static function (string $name, array $args = array()): string {
    ob_start();
    osc_item_form_field($name, $args);

    return (string) ob_get_clean();
};
$save = static function (string $name, array $words = array(), array $rules = array()): void {
    $store = new \mindstellar\form\slot\FormSlotStore();
    $store->save('listing', $name, array('en_US' => $words));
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
check('price has a hidden Currency label for the select', str_contains($out, 'for="currency">Currency</label>') && str_contains($out, 'id="currency"'));
$save('price', array(), array('mode' => 'required'));
check('Required price gets the mark', str_contains($capture('price'), 'oe-item-field__req'));
$save('contact_phone', array(), array('mode' => 'required'));
check('Required phone: mark and the browser attribute', str_contains($out = $capture('contact_phone'), 'oe-item-field__req') && str_contains($out, 'required="required"'));
check('e-mail has the show-e-mail checkbox with its label', str_contains($out = $capture('contact_email'), 'name="showEmail"') && str_contains($out, 'for="showEmail"'));
check('photos have a label line and the uploader', str_contains($out = $capture('photos'), '>Photos</p>') && str_contains($out, 'osc-uploader'));

harness_section('args');
$out = $capture('title', array('class' => 'sf-field', 'label_class' => 'lbl', 'req_class' => 'sf-req'));
check('class, label_class and req_class land on their elements', str_contains($out, 'oe-item-field--full sf-field"') && str_contains($out, 'oe-item-field__label lbl"') && str_contains($out, 'oe-item-field__req sf-req"'));
check('an unknown field prints nothing', $capture('nope') === '');

harness_section('words: help, error, label, escaping');
// A row written around the store (an import, a hand edit) must still come out escaped.
$GLOBALS['prefs']['form_slot_listing'] = json_encode(array('v' => 1, 'fields' => array('description' => array('locale' => array('en_US' => array(
    'label' => 'About ' . $evil, 'help' => 'Help ' . $evil, 'placeholder' => 'Hint ' . $evil,
))))));
$GLOBALS['errors']['/description/en_US'] = 'Too short ' . $evil;
$out = $capture('description');
check('label override is printed, escaped', str_contains($out, 'About &lt;script&gt;alert(1)&lt;/script&gt;'));
check('help and error lines are printed, escaped', str_contains($out, 'id="descriptionen_US-help">Help &lt;script&gt;') && str_contains($out, 'id="descriptionen_US-error">Too short &lt;script&gt;'));
check('the control names both in aria-describedby', str_contains($out, 'aria-describedby="descriptionen_US-error descriptionen_US-help"') || str_contains($out, 'aria-describedby="descriptionen_US-help descriptionen_US-error"'));
check('placeholder is escaped', str_contains($out, 'placeholder="Hint &lt;script&gt;'));
check('no raw script anywhere', !str_contains($out, '<script'));
$GLOBALS['errors'] = array();

harness_section('width and CSS class');
check('Title is declared full, Price half', str_contains($capture('title'), 'oe-item-field--full') && str_contains($capture('price'), 'oe-item-field--price oe-item-field--half"'));
check('Location is full and carries its width on the outer div', str_contains($capture('location'), 'oe-item-field--location oe-item-field--full'));
$store = new \mindstellar\form\slot\FormSlotStore();
$store->saveRules('listing', 'title', array('width' => 'half'));
check('a saved Half overrides the declared Full', str_contains($capture('title'), 'oe-item-field--half') && !str_contains($capture('title'), 'oe-item-field--full'));
$store->saveRules('listing', 'title', array('width' => ''));
check('Auto goes back to the declared width', str_contains($capture('title'), 'oe-item-field--full'));
$store->saveRules('listing', 'title', array('class' => 'big "x" onclick=y <b>'));
check('a class is cleaned and printed before the theme class', str_contains($out = $capture('title', array('class' => 'sf')), 'oe-item-field--full big sf"') && !str_contains($out, 'onclick'));
$store->saveRules('listing', 'title', array('class' => ''));
check('an empty class clears it', !str_contains($capture('title'), 'big'));
$GLOBALS['prefs']['form_slot_listing'] = json_encode(array('v' => 1, 'fields' => array('title' => array('class' => 'a" onmouseover="x'))));
check('a class written around the store is escaped on output', str_contains($out = $capture('title'), 'a&quot; onmouseover=&quot;x') && !str_contains($out, '"x'));
unset($GLOBALS['prefs']['form_slot_listing']);

harness_section('Off');
$save('price', array(), array('mode' => 'off'));
$save('contact_phone', array(), array('mode' => 'off'));
check('Off price prints nothing', $capture('price') === '');
check('Off phone prints nothing', $capture('contact_phone') === '');

exit(harness_result());
