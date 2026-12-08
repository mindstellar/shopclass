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
 * The listing slot and the five old settings never disagree: every mode, level and
 * minimum saved through the slot leaves the old preferences and the old helpers answering
 * what Listings > Settings stored for the same choice. A row with no mode reads the defaults.
 * Usage: php tests/models/form-slot-legacy-keys.php
 */

require_once __DIR__ . '/../lib/harness.php';
require_once __DIR__ . '/../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\form\slot\FormSlotStore;

$admin = api_admin_boot('osc_models_form_slot_legacy_keys');
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSettings.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hAdminUi.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hPlugins.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hWidgets.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hFields.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hForms.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hItems.php';

osc_set_preference('language', 'en_US');
_osc_form_slot_listing_declare();
$store = new FormSlotStore();

/** The old preferences and helper answers, in one list. */
$old = static fn (): array => array(
    'keys'    => array_map(
        'osc_get_preference',
        array('enableField#f_price@items', 'item_price_required', 'enableField#images@items', 'item_photos_min', 'item_required_location', 'item_contact_name_required')
    ),
    'helpers' => array(
        osc_price_enabled_at_items(), osc_item_price_required(),
        osc_images_enabled_at_items(), osc_item_photos_min(),
        osc_item_required_location(), osc_item_location_required('region'), osc_item_location_required('city'),
        osc_item_contact_name_required(),
    ),
);

harness_section('price');
foreach (array('off' => array('0', '0', false, false), 'optional' => array('1', '0', true, false), 'required' => array('1', '1', true, true)) as $mode => [$on, $req, $helperOn, $helperReq]) {
    $store->saveRules('listing', 'price', array('mode' => $mode));
    $now = $old();
    pin("price $mode: keys", array($on, $req), array($now['keys'][0], $now['keys'][1]));
    pin("price $mode: helpers", array($helperOn, $helperReq), array($now['helpers'][0], $now['helpers'][1]));
}

harness_section('photos');
foreach (array('off', 'optional', 'required') as $mode) {
    foreach (array(1, 3) as $min) {
        $store->saveRules('listing', 'photos', array('mode' => $mode, 'min' => $min));
        $now = $old();
        $want = $mode === 'required' ? $min : 0;
        pin("photos $mode, min $min: keys", array($mode === 'off' ? '0' : '1', (string) $want), array($now['keys'][2], $now['keys'][3]));
        pin("photos $mode, min $min: helpers", array($mode !== 'off', $want), array($now['helpers'][2], $now['helpers'][3]));
    }
}
$store->saveRules('listing', 'photos', array('min' => 5));
pin('a min saved while Required reaches the old key', '5', osc_get_preference('item_photos_min'));
$store->saveRules('listing', 'photos', array('mode' => 'optional'));
pin('turning Required off zeroes the old minimum, the slot keeps it', array('0', 5), array(osc_get_preference('item_photos_min'), $store->rules('listing', 'photos')['min']));

harness_section('location');
$store->saveRules('listing', 'location', array('mode' => 'optional', 'level' => 'region'));
pin('optional is none, whatever the level', array('none', false, false), array(osc_get_preference('item_required_location'), $old()['helpers'][5], $old()['helpers'][6]));
foreach (array('country' => array(false, false), 'region' => array(true, false), 'city' => array(true, true)) as $level => [$region, $city]) {
    $store->saveRules('listing', 'location', array('mode' => 'required', 'level' => $level));
    $now = $old();
    pin("required $level: key", $level, $now['keys'][4]);
    pin("required $level: helpers", array($level, $region, $city), array($now['helpers'][4], $now['helpers'][5], $now['helpers'][6]));
}

harness_section('place style and only places from the list');
osc_set_preference('item_place_style', 'dropdown');
osc_set_preference('item_place_from_list', '1');
osc_set_preference('form_slot_listing', '');
pin('with no saved copy the rules read the old keys', array('dropdown', '1'), array($store->rules('listing', 'location')['place_style'], $store->rules('listing', 'location')['from_list']));
foreach (array(array('fields', '0'), array('single', '1'), array('dropdown', '0')) as [$style, $list]) {
    $store->saveRules('listing', 'location', array('mode' => 'optional', 'place_style' => $style, 'from_list' => $list));
    pin("style $style, list $list: old keys", array($style, $list), array(osc_get_preference('item_place_style'), osc_get_preference('item_place_from_list')));
    pin("style $style, list $list: helpers", array($style, $list === '1'), array(osc_item_place_style(), osc_item_place_from_list()));
    pin("style $style, list $list: slot copy", array($style, $list), array($store->saved('listing', 'location')['place_style'], $store->saved('listing', 'location')['from_list']));
}
pin('a style that does not exist is refused and nothing is written', array(true, 'dropdown'), array($store->saveRules('listing', 'location', array('place_style' => 'grid')) !== null, osc_get_preference('item_place_style')));
pin('another field cannot carry them', true, $store->saveRules('listing', 'price', array('place_style' => 'fields')) !== null);
$store->saveRules('listing', 'location', array('place_style' => 'fields'));
pin('the post form reads the saved style', 'fields', osc_item_place_style());

harness_section('contact name');
foreach (array('required' => array('1', true), 'optional' => array('0', false), 'off' => array('0', false)) as $mode => [$key, $helper]) {
    $store->saveRules('listing', 'contact_name', array('mode' => $mode));
    pin("name $mode", array($key, $helper), array(osc_get_preference('item_contact_name_required'), osc_item_contact_name_required()));
}

harness_section('words never write the old keys');
$store->saveRules('listing', 'price', array('mode' => 'required'));
$before = $old();
$store->saveRules('listing', 'price', array(), array('en_US' => array('label' => 'Cost')));
$store->saveRules('listing', 'title', array(), array('en_US' => array('label' => 'Name it')));
pin('saving words leaves the old keys and helpers as they were', $before, $old());

harness_section('defaults');
osc_set_preference('form_slot_listing', '');
pin('no row: a field with old keys reads them (price is Required there), the rest their declared default', array('required', 'required', 'required', 'optional', 'optional', 'optional', 'required', 'optional'), array_map(
    static fn (string $name): string => osc_item_form_mode($name),
    array('title', 'description', 'price', 'photos', 'location', 'contact_name', 'contact_email', 'contact_phone')
));
osc_set_preference('form_slot_listing', (string) json_encode(array('v' => 1, 'fields' => array('price' => array('locale' => array('en_US' => array('help' => 'x')))))));
pin('a row with words but no mode reads the old keys', 'required', osc_item_form_mode('price'));
osc_set_preference('form_slot_listing', (string) json_encode(array('v' => 1, 'fields' => array('title' => array('mode' => 'off'), 'price' => array('mode' => 'weird')))));
pin('a saved mode the field does not allow reads the default', array('required', 'optional'), array(osc_item_form_mode('title'), osc_item_form_mode('price')));

harness_section('the slot is the only reader');
osc_set_preference('form_slot_listing', '');
$store->saveRules('listing', 'price', array('mode' => 'optional'));
$store->saveRules('listing', 'photos', array('mode' => 'optional'));
$store->saveRules('listing', 'location', array('mode' => 'optional', 'place_style' => 'single', 'from_list' => '0'));
$store->saveRules('listing', 'contact_name', array('mode' => 'optional'));
foreach (array('enableField#f_price@items' => '0', 'item_price_required' => '1', 'enableField#images@items' => '0', 'item_photos_min' => '4', 'item_required_location' => 'city', 'item_place_style' => 'dropdown', 'item_place_from_list' => '1', 'item_contact_name_required' => '1') as $key => $value) {
    osc_set_preference($key, $value);
}
pin('an old key written by hand changes no helper once the slot holds the rule', array(true, false, true, 0, 'none', 'single', false, false), array(
    osc_price_enabled_at_items(), osc_item_price_required(), osc_images_enabled_at_items(), osc_item_photos_min(),
    osc_item_required_location(), osc_item_place_style(), osc_item_place_from_list(), osc_item_contact_name_required(),
));
pin('nor the post form rules', array(true, false, true, false), array(
    \mindstellar\form\slot\ListingSlot::asked('price'), \mindstellar\form\slot\ListingSlot::required('price'),
    \mindstellar\form\slot\ListingSlot::asked('photos'), \mindstellar\form\slot\ListingSlot::contactNameRequired(false),
));
$store->saveRules('listing', 'contact_name', array('mode' => 'required'));
pin('a required name is asked only of a listing with no owner', array(true, false), array(
    \mindstellar\form\slot\ListingSlot::contactNameRequired(false), \mindstellar\form\slot\ListingSlot::contactNameRequired(true),
));

exit(harness_result());
