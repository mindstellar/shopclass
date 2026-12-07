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
 * osc_item_form_fields() prints each group in a fieldset with its legend (none for an empty group),
 * the built-in fields in the saved order, runs the custom-field hook once right after Description
 * (the edit hook on the edit page; not at all when Description is not asked for), and skips name
 * and e-mail for a signed-in poster.
 * Usage: php tests/models/item-form-fields-order.php
 */

require_once __DIR__ . '/../lib/harness.php';
require_once __DIR__ . '/../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\form\slot\FormSlotStore;

$admin = api_admin_boot('osc_models_item_form_fields_order');
foreach (array('hSettings', 'hAdminUi', 'hPlugins', 'hWidgets', 'hFields', 'hForms', 'hItems') as $helper) {
    require_once ABS_PATH . 'oc-includes/osclass/helpers/' . $helper . '.php';
}
function osc_is_edit_page()
{
    return !empty($GLOBALS['edit_page']);
}

foreach (array(
    'osc_get_currencies'            => 'return array();',
    'osc_current_user_locale'       => "return 'en_US';",
    'osc_current_ui_locale'         => "return 'en_US';",
    'osc_max_characters_per_title'  => 'return 80;',
    'osc_prepare_price'             => 'return $price;',
    'osc_form_error'                => "return '';",
    'osc_place_field'               => '$GLOBALS["place"] = $args[0]; echo "[place]";',
    '_e'                            => 'echo $args[0];',
    'osc_enqueue_script'            => '',
    'osc_enqueue_style'             => '',
    'osc_keep_original_image'       => 'return false;',
    'osc_normal_dimensions'         => "return '640x480';",
    'osc_allowed_extension'         => "return 'jpg,png';",
    'osc_max_size_kb'               => 'return 1024;',
    'osc_max_images_for_user'       => 'return 5;',
) as $name => $body) {
    if (!function_exists($name)) {
        eval('function ' . $name . '(...$args) { ' . $body . ' }');
    }
}

$p = DB_TABLE_PREFIX;
seed_locale($admin);
scratchdb_forget_cache();
osc_reset_preferences();
osc_set_preference('language', 'en_US');
osc_set_preference('enableField#f_price@items', '1');
osc_set_preference('enableField#images@items', '1');
_osc_form_slot_listing_declare();
$store = new FormSlotStore();
View::getInstance()->_exportVariableToView('item', array());
View::getInstance()->_exportVariableToView('resources', array());

$capture = static function (array $names = array(), array $args = array()): string {
    ob_start();
    osc_item_form_fields($names, $args);

    return (string) ob_get_clean();
};
/** Position of each field's wrapper in the output, in the order printed. */
$printed = static function (string $html): array {
    preg_match_all('/oe-item-field oe-item-field--([a-z_]+)/', $html, $m);

    return $m[1];
};

harness_section('order');
$names = array('title', 'description', 'price', 'photos', 'contact_name', 'contact_email', 'contact_phone');
pin('no saved order: declared order', $names, $printed($capture($names)));
pin('only the asked-for fields', array('contact_name', 'contact_phone'), $printed($capture(array('contact_phone', 'contact_name'))));
pin('a saved order is followed', null, $store->saveOrder('listing', array('description', 'title', 'photos', 'price', 'address', 'location', 'city_area', 'contact_phone', 'contact_name', 'contact_email')));
pin('general fields follow it', array('description', 'title', 'photos', 'price'), $printed($capture(array('title', 'description', 'price', 'photos'))));
pin('and so do the contact fields', array('contact_phone', 'contact_name', 'contact_email'), $printed($capture(array('contact_name', 'contact_email', 'contact_phone'))));

pin('location sits where the order puts it', array('description', 'title', 'photos', 'price', 'address', 'location', 'city_area', 'contact_phone', 'contact_name', 'contact_email'), $printed($capture()));
$capture(array('location'), array('class' => 'sf-field', 'hint_class' => 'h', 'req_class' => 'r', 'label_class' => 'not-for-place'));
pin('the place field gets the class on itself and its parts, hint_class and req_class', array('class' => 'sf-field', 'part_class' => 'sf-field', 'hint_class' => 'h', 'req_class' => 'r'), $GLOBALS['place']);
osc_set_preference('enableField#f_price@items', '0');
pin('price turned off in the site settings is not printed', array('title'), $printed($capture(array('title', 'price'))));
osc_set_preference('enableField#f_price@items', '1');

harness_section('one call: groups');
/** Each fieldset's group, its legend and the fields inside it, in the order printed. */
$groups = static function (string $html) use ($printed): array {
    preg_match_all('#<fieldset class="oe-item-form__group oe-item-form__group--([a-z]+)"><legend class="oe-item-form__legend">([^<]*)</legend>(.*?)</fieldset>#s', $html, $m, PREG_SET_ORDER);

    return array_map(static fn (array $g): array => array($g[1], $g[2], $printed($g[3])), $m);
};
$out = $capture();
pin('three fieldsets with their legends, in the declared group order, each holding its fields in the saved order', array(
    array('general', 'General information', array('description', 'title', 'photos', 'price')),
    array('location', 'Listing location', array('address', 'location', 'city_area')),
    array('contact', 'Your contact information', array('contact_phone', 'contact_name', 'contact_email')),
), $groups($out));
pin('nothing prints outside the fieldsets', 3, substr_count($out, '</fieldset>'));
check('custom fields stay inside the general group, right after Description', strpos($out, 'var catPriceEnabled') > strpos($out, 'id="descriptionen_US"') && strpos($out, 'var catPriceEnabled') < strpos($out, 'oe-item-form__group--location'));
pin('a list of names prints no fieldset', 0, substr_count($capture(array('title', 'contact_phone')), '<fieldset'));
check('widths still print: Price and City area half by default', str_contains($out, 'oe-item-field oe-item-field--price oe-item-field--half') && str_contains($out, 'oe-item-field oe-item-field--city_area oe-item-field--half'));
$store->saveRules('listing', 'address', array('width' => 'full'), array('en_US' => array('label' => 'Street', 'help' => 'Only buyers who ask see it.', 'placeholder' => 'Main St 1')));
$out = $capture();
check('Address takes its saved width, label, help and placeholder', str_contains($out, 'oe-item-field oe-item-field--address oe-item-field--full')
    && str_contains($out, '<label class="oe-item-field__label" for="address">Street</label>')
    && str_contains($out, 'placeholder="Main St 1"') && str_contains($out, 'Only buyers who ask see it.</p>'));
check('City area is labelled for its box, which keeps its hidden id', str_contains($out, 'for="cityArea">City area</label>') && str_contains($out, 'id="cityArea"') && str_contains($out, 'name="cityAreaId"'));

$store->saveRules('listing', 'city_area', array('mode' => 'off'));
$store->saveRules('listing', 'address', array('mode' => 'off'));
$out = $capture();
pin('Off city area and address are not printed; location keeps its group', array('location'), $groups($out)[1][2]);
ob_start();
ItemForm::city_area_text(array());
ItemForm::address_text(array());
pin('their ItemForm boxes print nothing when Off', '', ob_get_clean());
pin('Required is not a mode they take', true, $store->saveRules('listing', 'address', array('mode' => 'required')) !== null);
$store->saveRules('listing', 'city_area', array('mode' => 'optional'));
$store->saveRules('listing', 'address', array('mode' => 'optional'));

View::getInstance()->_exportVariableToView('_loggedUser', array('pk_i_id' => 5, 'b_enabled' => 1, 'b_active' => 1, 's_name' => 'Ann', 's_email' => 'ann@example.test'));
pin('a signed-in poster still gets the contact group for the phone', 'contact', $groups($capture())[2][0] ?? '');
$store->saveRules('listing', 'contact_phone', array('mode' => 'off'));
$out = $capture();
pin('with the phone Off a signed-in poster gets no contact group, legend and all', array(array('general', 'location'), false), array(array_column($groups($out), 0), str_contains($out, 'Your contact information')));
$store->saveRules('listing', 'contact_phone', array('mode' => 'optional'));
View::getInstance()->_exportVariableToView('_loggedUser', array());

harness_section('the custom-field hook');
$count = static fn (string $html): int => substr_count($html, 'var catPriceEnabled');
$out   = $capture(array('title', 'description', 'price'));
pin('fires once', 1, $count($out));
pin('right after Description, before Price', true, strpos($out, 'id="descriptionen_US"') < strpos($out, 'var catPriceEnabled') && strpos($out, 'var catPriceEnabled') < strpos($out, 'id="price"'));
$out = $capture(array('description', 'title'));
pin('with Description first in the order it still comes right after it', true, $count($out) === 1 && strpos($out, 'var catPriceEnabled') > strpos($out, 'id="descriptionen_US"') && strpos($out, 'id="titleen_US"') > strpos($out, 'var catPriceEnabled'));
pin('not at all when Description is not asked for', 0, $count($capture(array('title', 'price'))));
pin('the whole form runs it once too', 1, $count($capture()));

harness_section('edit page');
$GLOBALS['edit_page'] = true;
$row = array(
    'pk_i_id' => 7, 's_contact_name' => 'Ann Edit', 's_contact_email' => 'ann@edit.test', 's_contact_phone' => '555-0101',
    'locale'  => array('en_US' => array('s_title' => 'Old bike', 's_description' => 'Red & fast</textarea><b>x</b>')),
);
View::getInstance()->_exportVariableToView('item', array('s_contact_phone' => '000') + $row);
$out = $capture(array('title', 'description', 'contact_phone'), array('item' => $row));
pin('the edit hook fires once, not the post one', array(1, true, false), array($count($out), str_contains($out, "'item_edit'"), str_contains($out, "'item_form'")));
check('the row passed as item fills the controls', str_contains($out, 'value="Old bike"') && str_contains($out, 'value="555-0101"'));
check('the description is escaped inside its box', str_contains($out, 'Red &amp; fast&lt;/textarea&gt;&lt;b&gt;x&lt;/b&gt;</textarea>'));
$GLOBALS['edit_page'] = false;
View::getInstance()->_exportVariableToView('item', array());

harness_section('signed-in poster');
View::getInstance()->_exportVariableToView('_loggedUser', array('pk_i_id' => 5, 'b_enabled' => 1, 'b_active' => 1, 's_name' => 'Ann', 's_email' => 'ann@example.test'));
pin('name and e-mail are skipped, phone stays', array('contact_phone'), $printed($capture(array('contact_name', 'contact_email', 'contact_phone'))));
View::getInstance()->_exportVariableToView('_loggedUser', array());

exit(harness_result());
