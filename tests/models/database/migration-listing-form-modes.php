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
 * Migration 0096 turns the old Listings > Settings choices into Listing basics modes without
 * changing what the old helpers answer, keeps saved words, and does nothing on a second run.
 * Usage: php tests/models/database/migration-listing-form-modes.php
 */

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\database\Connection;
use mindstellar\form\FormSettings;
use mindstellar\listing\form\ListingForm;

$admin = api_admin_boot('osc_models_migration_listing_form_modes');
foreach (array('hSettings', 'hAdminUi', 'hPlugins', 'hWidgets', 'hFields', 'hForms', 'hItems') as $helper) {
    require_once ABS_PATH . "oc-includes/osclass/helpers/$helper.php";
}
osc_set_preference('language', 'en_US');
ListingForm::declare();

$conn  = Connection::getInstance();
$mig   = require ABS_PATH . 'oc-includes/osclass/installer/migrations/0096_listing_form_modes.php';
$store = new FormSettings();
$prefs = array('enableField#f_price@items', 'item_price_required', 'enableField#images@items', 'item_photos_min', 'item_required_location', 'item_contact_name_required', 'form_listing');

/** Seed the old keys (null = never saved), drop the form row, and return what the old helpers answer before migrating. */
$old = static fn (): array => array(
    osc_price_enabled_at_items(), osc_item_price_required(), osc_images_enabled_at_items(),
    osc_item_photos_min(), osc_item_required_location(), osc_item_contact_name_required(),
);
$reset = static function () use ($admin, $prefs): void {
    $admin->query('DELETE FROM ' . DB_TABLE_PREFIX . "t_preference WHERE s_section = 'osclass' AND s_name IN ('" . implode("','", $prefs) . "')");
    osc_reset_preferences();
    // The preference cache keeps a deleted row; an empty row reads the same to the migration.
    osc_set_preference('form_listing', '');
};
$migrate = static function (array $keys) use ($reset, $conn, $mig, $old): array {
    $reset();
    foreach ($keys + array('enableField#f_price@items' => '1', 'item_price_required' => '0', 'enableField#images@items' => '1', 'item_photos_min' => '0', 'item_required_location' => 'none', 'item_contact_name_required' => '0') as $key => $value) {
        osc_set_preference($key, $value);
    }
    $before = $old();
    $mig->up($conn);
    osc_reset_preferences();

    return $before;
};

harness_section('every old choice keeps its answers');
$cases = array(
    'defaults'        => array(array(), array('optional', 'optional', 'optional', 'optional')),
    'price off'       => array(array('enableField#f_price@items' => '0'), array('off', 'optional', 'optional', 'optional')),
    'price required'  => array(array('enableField#f_price@items' => '1', 'item_price_required' => '1'), array('required', 'optional', 'optional', 'optional')),
    'photos off'      => array(array('enableField#images@items' => '0', 'item_photos_min' => '2'), array('optional', 'off', 'optional', 'optional')),
    'photos min 3'    => array(array('enableField#images@items' => '1', 'item_photos_min' => '3'), array('optional', 'required', 'optional', 'optional')),
    'location region' => array(array('item_required_location' => 'region'), array('optional', 'optional', 'required', 'optional')),
    'location none'   => array(array('item_required_location' => 'none'), array('optional', 'optional', 'optional', 'optional')),
    'name required'   => array(array('item_contact_name_required' => '1'), array('optional', 'optional', 'optional', 'required')),
);
foreach ($cases as $label => [$keys, $want]) {
    $before = $migrate($keys);
    $got    = array_map(static fn (string $field): string => ListingForm::mode($field), array('price', 'photos', 'location', 'contact_name'));
    pin("$label: modes", $want, $got);
    // What the validator reads now, written as the old helpers' answers.
    pin(
        "$label: same answers as the old keys gave",
        $before,
        array(
            $got[0] !== 'off', $got[0] === 'required', $got[1] !== 'off',
            $got[1] === 'required' ? $store->rules('listing', 'photos')['min'] : 0,
            $got[2] === 'required' ? $store->rules('listing', 'location')['level'] : 'none',
            $got[3] === 'required',
        )
    );
}
pin('e-mail and phone keep their declared defaults', array('required', 'optional'), array(ListingForm::mode('contact_email'), ListingForm::mode('contact_phone')));

harness_section('the photo minimum and the level are kept');
$migrate(array('item_photos_min' => '4', 'item_required_location' => 'country'));
pin('min and level', array(4, 'country'), array($store->rules('listing', 'photos')['min'], $store->rules('listing', 'location')['level']));
$migrate(array('item_photos_min' => '150'));
pin('a minimum above 100 is cut to 100', 100, $store->rules('listing', 'photos')['min']);
$migrate(array('enableField#images@items' => '0', 'item_photos_min' => '3'));
pin('photos off keep their minimum for when they are turned back on', array('off', 3), array(ListingForm::mode('photos'), $store->rules('listing', 'photos')['min']));

$migrate(array('item_photos_min' => '3'));
pin('a minimum of 3 is stored as min 3', array('mode' => 'required', 'min' => 3), json_decode((string) osc_get_preference('form_listing'), true)['fields']['photos']);

harness_section('a damaged row');
foreach (array('a text in place of the fields' => array('v' => 1, 'fields' => 'x'), 'a text in place of one field' => array('v' => 1, 'fields' => array('price' => 'x'))) as $label => $damaged) {
    $reset();
    osc_set_preference('form_listing', json_encode($damaged));
    osc_set_preference('enableField#f_price@items', '1');
    osc_set_preference('item_price_required', '1');
    $mig->up($conn);
    osc_reset_preferences();
    pin("$label is replaced", array('mode' => 'required'), $store->saved('listing', 'price'));
}

harness_section('a row that is not JSON');
$reset();
osc_set_preference('form_listing', '{broken');
osc_set_preference('item_contact_name_required', '1');
$mig->up($conn);
osc_reset_preferences();
pin('is left alone', '{broken', osc_get_preference('form_listing'));

harness_section('saved words survive, a set mode is left alone, a re-run changes nothing');
$reset();
osc_set_preference('form_listing', json_encode(array('v' => 1, 'fields' => array(
    'price'       => array('locale' => array('en_US' => array('help' => 'In dollars'))),
    'contact_name' => array('mode' => 'off'),
))));
osc_set_preference('item_contact_name_required', '1');
$mig->up($conn);
osc_reset_preferences();
pin('the words stay', 'In dollars', $store->words('listing', 'price', 'en_US')['help']);
pin('a field with a mode keeps it', 'off', ListingForm::mode('contact_name'));
$before = osc_get_preference('form_listing');
$mig->up($conn);
osc_reset_preferences();
pin('a second run changes nothing', $before, osc_get_preference('form_listing'));

exit(harness_result());
