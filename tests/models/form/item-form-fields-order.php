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
 * (the edit hook on the edit page), and skips name and e-mail for a signed-in poster.
 * Usage: php tests/models/form/item-form-fields-order.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\form\FormSettings;

$admin = api_admin_boot('osc_models_item_form_fields_order');

$p = DB_TABLE_PREFIX;
seed_locale($admin);
scratchdb_forget_cache();
osc_reset_preferences();
osc_set_preference('language', 'en_US');
osc_set_preference('enableField#f_price@items', '1');
osc_set_preference('enableField#images@items', '1');
\mindstellar\listing\form\ListingForm::declare();
$store = new FormSettings();
View::getInstance()->_exportVariableToView('item', array());
View::getInstance()->_exportVariableToView('resources', array());

$capture = static function (array $args = array()): string {
    ob_start();
    osc_item_form_fields($args);

    return (string) ob_get_clean();
};
/** Position of each field's wrapper in the output, in the order printed. */
$printed = static function (string $html): array {
    preg_match_all('/oe-item-field oe-item-field--([a-z_]+)/', $html, $m);

    return $m[1];
};
/** The printed order of just these fields, from the whole form. */
$only = static fn (array $names): array => array_values(array_intersect($printed($capture()), $names));

harness_section('order');
$names = array('title', 'description', 'price', 'photos', 'contact_name', 'contact_email', 'contact_phone');
pin('no saved order: declared order', $names, $only($names));
pin('a saved order is followed', null, $store->saveOrder('listing', array('description', 'title', 'photos', 'price', 'address', 'location', 'city_area', 'contact_phone', 'contact_name', 'contact_email')));
pin('general fields follow it', array('description', 'title', 'photos', 'price'), $only(array('title', 'description', 'price', 'photos')));
pin('and so do the contact fields', array('contact_phone', 'contact_name', 'contact_email'), $only(array('contact_name', 'contact_email', 'contact_phone')));

pin('location sits where the order puts it', array('description', 'title', 'photos', 'price', 'address', 'location', 'city_area', 'contact_phone', 'contact_name', 'contact_email'), $printed($capture()));
$store->saveRules('listing', 'location', array('mode' => 'required', 'level' => 'city'));
osc_set_preference('item_place_style', 'fields');
$place = (string) strstr($capture(array('class' => 'sf-field', 'hint_class' => 'h', 'req_class' => 'r', 'label_class' => 'not-for-place')), 'oe-item-field--location');
$place = substr($place, 0, (int) strpos($place, 'oe-item-field--city_area'));
osc_set_preference('item_place_style', '');
$store->saveRules('listing', 'location', array('mode' => 'optional', 'level' => 'city'));
pin('the place field gets the class on itself and its parts, hint_class and req_class', array(1, 2, 1, 2, false), array(
    substr_count($place, 'class="oe-place oe-place--fields sf-field"'), substr_count($place, 'class="oe-place__part sf-field"'),
    substr_count($place, 'class="oe-place__hint h"'), substr_count($place, 'class="oe-place__req r"'), str_contains($place, 'not-for-place'),
));
osc_set_preference('enableField#f_price@items', '0');
pin('price turned off in the site settings is not printed', array('title'), $only(array('title', 'price')));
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
$out   = $capture();
pin('fires once', 1, $count($out));
pin('right after Description, before Price', true, strpos($out, 'id="descriptionen_US"') < strpos($out, 'var catPriceEnabled') && strpos($out, 'var catPriceEnabled') < strpos($out, 'id="price"'));
$out = $capture();
pin('with Description first in the order it still comes right after it', true, $count($out) === 1 && strpos($out, 'var catPriceEnabled') > strpos($out, 'id="descriptionen_US"') && strpos($out, 'id="titleen_US"') > strpos($out, 'var catPriceEnabled'));

harness_section('moved groups and own fields');
$rest = array('title', 'description', 'price', 'photos');
$place = array('location', 'city_area', 'address');
$who = array('contact_name', 'contact_email', 'contact_phone');
/** Where the own fields print: the group around them, or "alone" between two groups, and what stands before them. */
$own = static function () use ($capture, $count, $printed): array {
    $out  = $capture();
    $head = substr($out, 0, (int) strpos($out, 'var catPriceEnabled'));
    $open = strrpos($head, '<fieldset');
    $in   = $open !== false && $open >= (int) strrpos($head, '</fieldset>');
    preg_match_all('/oe-item-form__group--([a-z]+)/', $head, $m);

    return array($count($out), $in ? end($m[1]) : 'alone', array_slice($printed($head), -1)[0] ?? '');
};
$store->saveOrder('listing', array(...$place, ...$rest, ...$who));
pin('the groups print in their saved order', array('location', 'general', 'contact'), array_column($groups($capture()), 0));
foreach (array(
    'inside a group they print in its fieldset' => array(array('contact_name', 'own_fields', 'contact_email', 'contact_phone', ...$place, ...$rest), array(1, 'contact', 'contact_name')),
    'after Photos they stay in General information' => array(array(...$rest, ...array('own_fields'), ...$place, ...$who), array(1, 'general', 'photos')),
    'after Address they print between the two groups' => array(array(...$rest, ...$place, ...array('own_fields'), ...$who), array(1, 'alone', 'address')),
    'at the end they print after the last group' => array(array(...$rest, ...$place, ...$who, ...array('own_fields')), array(1, 'alone', 'contact_phone')),
    'first, before a Location group, they print above it' => array(array('own_fields', ...$place, ...$rest, ...$who), array(1, 'alone', '')),
) as $label => [$names, $want]) {
    $store->saveOrder('listing', $names);
    pin($label, $want, $own());
}
$store->saveOrder('listing', array(...$rest, ...$place, 'contact_name', 'contact_email', 'own_fields', 'contact_phone'));
$store->saveRules('listing', 'contact_phone', array('mode' => 'off'));
View::getInstance()->_exportVariableToView('_loggedUser', array('pk_i_id' => 5, 'b_enabled' => 1, 'b_active' => 1, 's_name' => 'Ann', 's_email' => 'ann@example.test'));
pin('a signed-in poster with no contact group still gets them', array(1, 'alone', 'address'), $own());
View::getInstance()->_exportVariableToView('_loggedUser', array());
$store->saveRules('listing', 'contact_phone', array('mode' => 'optional'));
$store->saveOrder('listing', array('description', 'title', 'photos', 'price', 'address', 'location', 'city_area', 'contact_phone', 'contact_name', 'contact_email'));

harness_section('edit page');
$page = static function (string $action): void {
    $_GET                   = array('page' => 'item', 'action' => $action);
    $_SERVER['REQUEST_URI'] = '/index.php?' . http_build_query($_GET);
    Params::init();
    Rewrite::getInstance()->init();
};
$page('item_edit');
$row = array(
    'pk_i_id' => 7, 's_contact_name' => 'Ann Edit', 's_contact_email' => 'ann@edit.test', 's_contact_phone' => '555-0101',
    'i_price' => '1234500000', 'fk_c_currency_code' => 'USD',
    'locale'  => array('en_US' => array('s_title' => 'Old bike', 's_description' => 'Red & fast</textarea><b>x</b>')),
);
View::getInstance()->_exportVariableToView('item', array('s_contact_phone' => '000') + $row);
$out = $capture(array('item' => $row));
pin('the edit hook fires once, not the post one', array(1, true, false), array($count($out), str_contains($out, "'item_edit'"), str_contains($out, "'item_form'")));
check('the row passed as item fills the controls', str_contains($out, 'value="Old bike"') && str_contains($out, 'value="555-0101"'));
check('the price is in whole units with its decimals', str_contains($out, 'value="1234.50"'));
check('the description is escaped inside its box', str_contains($out, 'Red &amp; fast&lt;/textarea&gt;&lt;b&gt;x&lt;/b&gt;</textarea>'));
$page('item_add');
View::getInstance()->_exportVariableToView('item', array());

harness_section('signed-in poster');
View::getInstance()->_exportVariableToView('_loggedUser', array('pk_i_id' => 5, 'b_enabled' => 1, 'b_active' => 1, 's_name' => 'Ann', 's_email' => 'ann@example.test'));
pin('name and e-mail are skipped, phone stays', array('contact_phone'), $only(array('contact_name', 'contact_email', 'contact_phone')));
View::getInstance()->_exportVariableToView('_loggedUser', array());

exit(harness_result());
