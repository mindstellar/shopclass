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
 * Price, Photos and Location set to Required in Listing basics: each refuses a listing without
 * it on create and edit through ListingService.
 *
 * Usage:  php tests/models/form/required-location.php       (standalone, own scratch database)
 *         php tests/run-models.php required-location   (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

$rlRoot = test_temp_dir('required-fields');

use mindstellar\auth\Actor;
use mindstellar\exception\InvalidException;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingService;

$admin = api_admin_boot('osc_models_required_location');
scratchdb_pin_site_mode($admin, 'classifieds');

$p   = DB_TABLE_PREFIX;
$en  = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$texas  = seed_region($admin, 'US', 'Texas');
$austin = seed_city($admin, $texas, 'Austin', 'US');
$cat    = seed_category($admin, 'Cars', null, $en);
scratchdb_forget_cache();
(new ReflectionProperty(Category::class, 'instance'))->setValue(null, null);

$setPref = static function (array $values): void {
    foreach ($values as $k => $v) {
        Preference::getInstance()->replace($k, $v);
    }
    scratchdb_forget_cache();
    osc_reset_preferences();
};
// A site that never saved these keys: no row, and nothing left in the loaded copy.
$dropPref = static function (string ...$keys) use ($admin, $p): void {
    foreach ($keys as $key) {
        $admin->query("DELETE FROM {$p}t_preference WHERE s_name = '" . $admin->real_escape_string($key) . "'");
        Preference::getInstance()->set($key, null);
    }
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$setPref([
    'moderate_items' => '-1', 'logged_user_item_validation' => '0', 'items_wait_time' => '0', 'reg_user_post' => '0', 'selectable_parent_categories' => '1',
    'language' => 'en_US', 'title_character_length' => '100', 'description_character_length' => '5000',
    'enableField#f_price@items' => '1', 'enableField#images@items' => '1', 'numImages@items' => '4', 'maxSizeKb' => '2048',
    'allowedExt' => 'png,gif,jpg,jpeg,webp', 'dimNormal' => '640x480', 'dimPreview' => '480x340', 'dimThumbnail' => '240x200',
]);
$_SERVER['REMOTE_ADDR'] = '192.0.2.81';

$service = new ListingService();
$form    = static fn (array $place): array => $place + array(
    'catId'        => (string) $cat,
    'countryId'    => '', 'country' => '', 'regionId' => '', 'region' => '', 'cityId' => '', 'city' => '',
    'title'        => array('en_US' => 'Red hatchback'),
    'description'  => array('en_US' => 'A small red car, one owner, full service history.'),
    'price'        => '1500',
    'contactName'  => 'Gary',
    'contactEmail' => 'gary@example.test',
);
// The errors of a save on the pointers checked here as pointer => message, or 'saved'.
$outcome = static function (callable $save): mixed {
    try {
        $save();
    } catch (InvalidException $e) {
        $hits = array();
        foreach ($e->errors() as $err) {
            if (in_array($err['pointer'], array('/country', '/region', '/city', '/price', '/photos'), true)) {
                $hits[$err['pointer']] = $err['message'];
            }
        }

        return $hits === array() ? 'other refusal: ' . $e->getMessage() : $hits;
    }

    return 'saved';
};
$guest  = Actor::guest('192.0.2.81');
$add    = static fn (array $place, ?Actor $actor = null): mixed => $outcome(static fn () => $service->create(ListingInput::fromArray($form($place), $actor ?? $guest, true), $actor ?? $guest));
$listed = $service->create(ListingInput::fromArray($form(array('countryId' => 'US', 'regionId' => (string) $texas, 'cityId' => (string) $austin)), Actor::admin(1, '192.0.2.81'), true), Actor::admin(1, '192.0.2.81'))->id();
$edit   = static fn (array $place): mixed => $outcome(static fn () => $service->update(ListingInput::fromArray(array('id' => (string) $listed) + $form($place), Actor::admin(1, '192.0.2.81'), false), Actor::admin(1, '192.0.2.81'), false, false));

$none    = array();
$country = array('countryId' => 'US');
$region  = array('countryId' => 'US', 'regionId' => (string) $texas);
$city    = array('countryId' => 'US', 'regionId' => (string) $texas, 'cityId' => (string) $austin);
$typed   = array('countryId' => 'US', 'regionId' => (string) $texas, 'city' => 'Smalltown');

harness_section('default: not required');
$admin->query("DELETE FROM {$p}t_preference WHERE s_name = 'item_required_location'");
scratchdb_forget_cache();
osc_reset_preferences();
pin('a site with no row reads none', 'none', osc_item_required_location());
pin('a listing with no location is saved', 'saved', $add($none));
pin('so is an edit that clears it', 'saved', $edit($none));
$setPref(array('item_required_location' => 'planet'));
pin('an unknown value reads none', 'none', osc_item_required_location());

harness_section('country');
$setPref(array('item_required_location' => 'country'));
pin('create without a country is refused', array('/country' => 'Choose a country.'), $add($none));
pin('edit without a country is refused', array('/country' => 'Choose a country.'), $edit($none));
pin('a country is enough', 'saved', $add($country));
pin('a typed country name counts', 'saved', $add(array('country' => 'Freedonia')));

harness_section('country and region');
$setPref(array('item_required_location' => 'region'));
pin('create without a region is refused', array('/region' => 'Choose a region.'), $add($country));
pin('edit without a region is refused', array('/region' => 'Choose a region.'), $edit($country));
pin('nothing names both places', array('/country' => 'Choose a country.', '/region' => 'Choose a region.'), $add($none));
pin('a region is enough', 'saved', $add($region));

harness_section('country, region and city');
$setPref(array('item_required_location' => 'city'));
pin('create without a city is refused', array('/city' => 'Choose a city.'), $add($region));
pin('edit without a city is refused', array('/city' => 'Choose a city.'), $edit($region));
pin('a city from the list is saved', 'saved', $add($city));
pin('a typed city is saved', 'saved', $add($typed));
pin('and kept on edit', 'saved', $edit($typed));
pin('an admin is held to it too', array('/city' => 'Choose a city.'), $add($region, Actor::admin(1, '192.0.2.81')));

harness_section('form markers');
pin('city asks for all three', array(true, true, true), array(osc_item_location_required('country'), osc_item_location_required('region'), osc_item_location_required('city')));
$setPref(array('item_required_location' => 'country'));
pin('country asks for the country only', array(true, false, false), array(osc_item_location_required('country'), osc_item_location_required('region'), osc_item_location_required('city')));
ob_start();
osc_admin_location_picker(array('countries' => array(array('pk_c_code' => 'US', 's_name' => 'United States')), 'required' => array('country')));
$html = (string) ob_get_clean();
pin('the admin picker marks the country only', 1, substr_count($html, 'osc-field-required'));
ob_start();
osc_admin_photo_grid(array('min' => 2));
$grid = (string) ob_get_clean();
pin('the admin photo grid marks a minimum and names it', array(1, 1), array(substr_count($grid, 'osc-field-required'), substr_count($grid, 'Add at least 2 photos.')));
ob_start();
osc_admin_photo_grid(array());
pin('and marks nothing without one', 0, substr_count((string) ob_get_clean(), 'osc-field-required'));

harness_section('price');
$setPref(array('item_required_location' => 'none', 'enableField#f_price@items' => '1', 'item_price_required' => '1'));
pin('a required price reads required', true, osc_item_price_required());
pin('create without a price is refused', array('/price' => 'Add a price.'), $add(array('price' => '')));
pin('edit without a price is refused', array('/price' => 'Add a price.'), $edit(array('price' => '')));
pin('a price of 0 counts', 'saved', $add(array('price' => '0')));
$zero = (int) $admin->query("SELECT MAX(pk_i_id) FROM {$p}t_item")->fetch_row()[0];
pin('and is stored as 0, which shows as Free', '0', $admin->query("SELECT i_price FROM {$p}t_item WHERE pk_i_id = $zero")->fetch_row()[0]);
pin('text that is no number is refused as that, not as missing', array('/price' => 'Price must be a number.'), $add(array('price' => 'ask me')));
$free = seed_category($admin, 'Giveaways', null, $en);
$admin->query("UPDATE {$p}t_category SET b_price_enabled = 0 WHERE pk_i_id = $free");
scratchdb_forget_cache();
(new ReflectionProperty(Category::class, 'instance'))->setValue(null, null);
pin('a category that takes no price asks for none', 'saved', $add(array('price' => '', 'catId' => (string) $free)));
$setPref(array('item_price_required' => '0'));
pin('optional saves without a price', 'saved', $add(array('price' => '')));
$notNumber = array('/price' => 'Price must be a number.');
pin('optional still refuses text that is no number', array_fill(0, 3, $notNumber), array_map(static fn (string $text) => $add(array('price' => $text)), array('ask me', '5 EUR', '1.2.3')));
pin('...but not in a category that takes no price', 'saved', $add(array('price' => 'ask me', 'catId' => (string) $free)));
$stored = static fn () => $admin->query("SELECT i_price FROM {$p}t_item ORDER BY pk_i_id DESC LIMIT 1")->fetch_row()[0];
$typed  = static fn (string $text) => array($add(array('price' => $text)), $stored());
$marks  = static function (string $thousands, string $decimal) use ($admin, $p): void {
    $admin->query("UPDATE {$p}t_locale SET s_thousands_sep = '$thousands', s_dec_point = '$decimal'");
    scratchdb_forget_cache();
    View::getInstance()->_erase('locales');
};
foreach (array(array(',', '.', ' 1234.5 '), array(',', '.', '1,234.50'), array('.', ',', '1.234,50'), array(' ', ',', '1 234,50')) as [$thousands, $decimal, $text]) {
    $marks($thousands, $decimal);
    pin('a price typed as "' . $text . '" is read', array('saved', '1234500000'), $typed($text));
}
$marks(',', '.');
pin('and so is 1e3', array('saved', '1000000000'), $typed('1e3'));
pin('an edit with a bad price is refused', $notNumber, $edit(array('price' => 'ask me')));
$mend = static fn (array $item): array => array('price' => 5000000) + $item;
foreach (array('item_prepare_data', 'item_add_prepare_data') as $filter) {
    osc_add_filter($filter, $mend);
    pin('a price a plugin mends in ' . $filter . ' is saved', array('saved', '5000000'), $typed('ask me'));
    osc_remove_filter($filter, $mend);
}
$setPref(array('enableField#f_price@items' => '0', 'item_price_required' => '1'));
pin('prices off require none, whatever the flag', array(false, 'saved'), array(osc_item_price_required(), $add(array('price' => ''))));
pin('and do not check one that is sent', 'saved', $add(array('price' => 'ask me')));
$setPref(array('enableField#f_price@items' => '1'));
$dropPref('item_price_required');
pin('a site with no flag reads optional', false, osc_item_price_required());

harness_section('photos');
$jpeg = $rlRoot . 'car.jpg';
$img  = imagecreatetruecolor(64, 48);
imagefilledrectangle($img, 0, 0, 63, 47, imagecolorallocate($img, 200, 30, 30));
imagejpeg($img, $jpeg, 80);
$photo  = static function () use ($jpeg, $rlRoot): string {
    $copy = $rlRoot . 'up-' . bin2hex(random_bytes(4)) . '.jpg';
    copy($jpeg, $copy);

    return $copy;
};
$adminActor = Actor::admin(1, '192.0.2.81');
$withPhotos = static fn (int $n): array => array('photos' => $n > 0 ? array_map(static fn (): string => $photo(), range(1, $n)) : array());
$post       = static fn (int $n): mixed => $outcome(static fn () => $service->create(ListingInput::fromArray($form($withPhotos($n)), $adminActor, true), $adminActor));
$photosOf   = static fn (int $id): int => mindstellar\listing\PhotoService::count($id);

$setPref(array('item_photos_min' => '0'));
pin('minimum 0 needs no photo', array(0, 'saved'), array(osc_item_photos_min(), $post(0)));
$setPref(array('item_photos_min' => '1'));
pin('minimum 1 refuses none', array('/photos' => 'Add at least 1 photo.'), $post(0));
pin('and takes one', 'saved', $post(1));
$setPref(array('item_photos_min' => '2'));
pin('minimum 2 refuses one', array('/photos' => 'Add at least 2 photos.'), $post(1));
$two = $service->create(ListingInput::fromArray($form($withPhotos(2)), $adminActor, true), $adminActor)->id();
pin('and takes two', 2, $photosOf($two));
$editPhotos = static fn (int $n): mixed => $outcome(static fn () => $service->update(ListingInput::fromArray(array('id' => (string) $two) + $form($withPhotos($n)), $adminActor, false), $adminActor, false, false));
pin('an edit keeping both needs no upload', 'saved', $editPhotos(0));
$gone = (int) mindstellar\listing\PhotoStore::ofItems(array($two))[0]['pk_i_id'];
pin('a photo is removed', true, (new mindstellar\listing\PhotoService())->delete($gone, $two, $adminActor));
pin('then an edit with one left is refused', array('/photos' => 'Add at least 2 photos.'), $editPhotos(0));
pin('and one new upload makes it two again', array('saved', 2), array($editPhotos(1), $photosOf($two)));
$private = static fn (array $form): mixed => $outcome(static fn () => $service->create(ListingInput::withPrivatePhotos(ListingInput::fromArray($form, $adminActor, true), 1), $adminActor));
pin('a photo the caller keeps private counts toward the minimum', 'saved', $private($form($withPhotos(1))));
pin('but not without one the listing gets', array('/photos' => 'Add at least 2 photos.'), $private($form($withPhotos(0))));
pin('a form field of the same name counts for nothing', array('/photos' => 'Add at least 2 photos.'), $outcome(static fn () => $service->create(ListingInput::fromArray($form(array('privatePhotos' => '5')), $adminActor, true), $adminActor)));
$setPref(array('enableField#images@items' => '0'));
pin('photos off ask for none, whatever the minimum', array(0, 'saved'), array(osc_item_photos_min(), $post(0)));
$setPref(array('enableField#images@items' => '1', 'item_photos_min' => '0'));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
