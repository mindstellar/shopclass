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
 * The admin listing form's Location: with 'place' the picker draws one place field in place of the
 * country, region and city controls, filled from the listing or a refused save, with the refusal
 * under it. Without 'place' it draws the old controls.
 *
 * Usage: php tests/unit/location/admin-item-form-place.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once ABS_PATH . 'oc-includes/classes/admin/ui/Field.php';
require_once ABS_PATH . 'oc-includes/classes/admin/ui/Picker.php';

$admin = scratchdb_session('osc_admin_item_form_place');
seed_locale($admin);
osc_set_preference('language', 'en_US');
(new \mindstellar\form\FormSettings())->saveRules('listing', 'location', array('mode' => 'required', 'level' => 'city'));
View::getInstance()->_exportVariableToView('countries', array(array('pk_c_code' => 'IN', 's_name' => 'India')));

/** What a refused save kept of the form, and nothing else. */
$stash = static function (array $values): void {
    test_instance(Session::class, null);
    foreach ($values as $key => $value) {
        Session::getInstance()->_setForm($key, $value);
    }
};

$dom = static function (string $html): DOMXPath {
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);

    return new DOMXPath($doc);
};
$attr = static fn (DOMXPath $x, string $q, string $name): ?string => $x->query($q)->item(0)?->attributes?->getNamedItem($name)?->nodeValue;
$draw = static function (array $opts) use ($dom): DOMXPath {
    ob_start();
    osc_admin_location_picker($opts + array('detail' => 'none'));

    return $dom(ob_get_clean());
};
$listing = array('fk_i_city_id' => 7, 's_city' => 'Mumbai', 'fk_i_region_id' => 3, 's_region' => 'Maharashtra', 'fk_c_country_code' => 'IN');

harness_section('place field in the admin form');
$x = $draw(array('place' => true, 'item' => $listing, 'required' => array('city')));
pin('one place input shows the listing\'s place', array(1, 'Mumbai, Maharashtra'), array(
    $x->query('//input[contains(@class,"oe-place__input")]')->length,
    $attr($x, '//input[contains(@class,"oe-place__input")]', 'value'),
));
pin('the hidden ids carry the listing\'s place', array('7', '3', 'IN'), array(
    $attr($x, '//input[@name="cityId"]', 'value'),
    $attr($x, '//input[@name="regionId"]', 'value'),
    $attr($x, '//input[@name="countryId"]', 'value'),
));
pin('no country select and no region text box', array(0, 0), array(
    $x->query('//select')->length,
    $x->query('//input[@id="region"][@type="text"]')->length,
));
pin('the old ids stay, for plugins that look them up', array('oe-place__input', 'cityId', 'regionId', 'countryId', 'region', 'country'), array(
    $attr($x, '//input[@id="city"]', 'class'),
    ...array_map(static fn (string $id): ?string => $attr($x, '//input[@type="hidden"][@id="' . $id . '"]', 'name'), array('cityId', 'regionId', 'countryId', 'region', 'country')),
));
pin('the field is marked required when the site asks for a place', 1, $x->query('//span[contains(@class,"oe-place__req")]')->length);
pin('the field takes the admin field class', true, str_contains((string) $attr($x, '//div[@data-osc-place]', 'class'), 'osc-field'));

osc_set_preference('item_place_style', 'dropdown');
try {
    $drawn = \mindstellar\location\PlaceField::prepare(array('account' => false, 'saved' => false))[0]['style'];
} catch (Throwable $e) {
    $drawn = 'dropdown (needs the lists)';
}
pin('the admin form is one box even when the site setting is dropdown', 'single', $drawn);
osc_set_preference('item_place_style', 'single');

harness_section('refused save');
$x = $draw(array('place' => true, 'errors' => array('city' => 'Pick your location from the list.')));
pin('the refusal shows under the field and marks the input', array('Pick your location from the list.', null, 'true'), array(
    trim($x->query('//p[@id="city-error"]')->item(0)->textContent),
    $attr($x, '//p[@id="city-error"]', 'hidden'),
    $attr($x, '//input[contains(@class,"oe-place__input")]', 'aria-invalid'),
));
$x = $draw(array('place' => true, 'errors' => array('region' => 'Choose a region.')));
pin('a region refusal lands on the same field', 'Choose a region.', trim($x->query('//p[@id="city-error"]')->item(0)->textContent));
$stash(array('city' => 'Bombay', 'cityId' => ''));
$x = $draw(array('place' => true, 'item' => $listing));
pin('what was typed in a refused form beats the listing', 'Bombay', $attr($x, '//input[contains(@class,"oe-place__input")]', 'value'));
$stash(array('city' => 'Pune, Maharashtra', 'cityId' => '9', 'regionId' => '4', 'countryId' => 'IN'));
$x = $draw(array('place' => true, 'item' => $listing, 'errors' => array('city' => 'Pick your location from the list.')));
pin('a refused save re-shows the typed text, the error and the picked ids', array('Pune, Maharashtra', '9', '4', 'IN', 'Pick your location from the list.'), array(
    $attr($x, '//input[contains(@class,"oe-place__input")]', 'value'),
    $attr($x, '//input[@name="cityId"]', 'value'),
    $attr($x, '//input[@name="regionId"]', 'value'),
    $attr($x, '//input[@name="countryId"]', 'value'),
    trim($x->query('//p[@id="city-error"]')->item(0)->textContent),
));
$stash(array());

harness_section('without place');
$x = $draw(array('countries' => array(array('pk_c_code' => 'IN', 's_name' => 'India')), 'value' => array('city' => 'Pune')));
pin('the old country select, region and city boxes are drawn', array(1, 1, 1, 0), array(
    $x->query('//select[@id="countryId"]')->length,
    $x->query('//input[@id="region"]')->length,
    $x->query('//input[@id="city"]')->length,
    $x->query('//input[contains(@class,"oe-place__input")]')->length,
));

exit(harness_result());

/* file end: ./tests/unit/location/admin-item-form-place.php */
