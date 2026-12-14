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
 * What the admin listing form says when a save is refused: no false "needs a title" line for
 * a language when another one has a title, one plain line when none has, and locale names
 * instead of codes.
 *
 * DB-free.  Usage: php tests/listing-admin-errors.php
 */

define('ABS_PATH', dirname(__DIR__) . '/');

define('OSC_DEBUG', false); // the controller's destructor reads it

require ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/lib/harness.php';
require_once __DIR__ . '/lib/stubs.php';

function _m($text)
{
    return $text;
}

foreach (array('hLocale', 'hValidate') as $helper) {
    require_once ABS_PATH . 'oc-includes/osclass/helpers/' . $helper . '.php';
}

use mindstellar\listing\ListingValidator;

View::getInstance()->_exportVariableToView('locales', array(
    array('pk_c_code' => 'en_US', 's_name' => 'English'),
    array('pk_c_code' => 'hi_IN', 's_name' => 'Hindi (India)'),
));

$summary = static function (array $title, array $refused): array {
    $controller = (new ReflectionClass(CAdminItems::class))->newInstanceWithoutConstructor();
    $method     = new ReflectionMethod($controller, 'itemErrors');

    return $method->invoke($controller, $refused, array('title' => $title));
};

harness_section('a title in one language');
$errors = $summary(array('en_US' => 'Red car', 'hi_IN' => ''), array(ListingValidator::entry('/contact_email', 'invalid', 'Email invalid.')));
pin('no title line for the empty language', array('Email invalid.'), array_values($errors));

harness_section('no title anywhere');
$errors = $summary(array('en_US' => '', 'hi_IN' => ''), array(
    ListingValidator::entry('/title', 'required', 'Add a title (English).'),
    ListingValidator::entry('/title', 'too_short', 'Title too short (Hindi (India)).'),
));
pin('one summary line', 'Add a title in at least one language.', $errors['title']['summary'] ?? null);
pin('the validator\'s own lines are not listed twice', array('title'), array_keys($errors));

harness_section('the field each line names');
$errors = $summary(array('en_US' => ''), array(
    ListingValidator::entry('/title', 'required', 'Add a title (English).'),
    ListingValidator::entry('/description', 'too_short', 'Description too short (English).'),
    ListingValidator::entry('/city', 'too_short', 'City too short.'),
    ListingValidator::entry('/city', 'too_long', 'City too short.'),
));
pin('the form is told the field of each listed line, in order', array('/description', '/city', '/city'), View::getInstance()->_get('editorErrorFields'));
pin('beside the lines it lists', array('Description too short (English).', 'City too short.', 'City too short.'), array_values(array_filter($errors, 'is_int', ARRAY_FILTER_USE_KEY)));

harness_section('the listing form names a language only when there are several');
function osc_max_characters_per_title()
{
    return 100;
}
function osc_max_characters_per_description()
{
    return 5000;
}
function osc_max_size_kb()
{
    return 2048;
}
function osc_item_photos_min(): int
{
    return 0;
}
function osc_item_price_required(): bool
{
    return false;
}
function osc_item_required_location(): string
{
    return 'none';
}
function osc_item_place_from_list(): bool
{
    return false;
}
$messages = static function (array $locales): array {
    View::getInstance()->_exportVariableToView('locales', $locales);
    $code    = $locales[0]['pk_c_code'];
    $notices = array();
    $found   = array();
    $data    = array(
        'photos' => array(), 'title' => array($code => ''), 'description' => array($code => ''),
        'catId' => 0, 'price' => null, 'countryName' => '', 'regionName' => '', 'cityName' => '',
        'cityArea' => '', 'address' => '', 'contactPhone' => '',
    );
    foreach ((new ListingValidator())->common($data, $notices, false) as $error) {
        if (str_starts_with($error['pointer'], '/title/') || str_starts_with($error['pointer'], '/description/')) {
            $found[] = $error['message'];
        }
    }

    return $found;
};
$uk    = array('pk_c_code' => 'en_GB', 's_name' => 'English (United Kingdom)');
$hindi = array('pk_c_code' => 'hi_IN', 's_name' => 'Hindi (India)');
pin('one language: no name', array('Add a title.', 'Add a description.'), $messages(array($uk)));
pin('two languages: each is named', array('Add a title (English (United Kingdom)).', 'Add a description (English (United Kingdom)).'), $messages(array($uk, $hindi)));
View::getInstance()->_exportVariableToView('locales', array($uk));
$errors = $summary(array('en_GB' => ''), array(ListingValidator::entry('/title/en_GB', 'required', 'Add a title.')));
pin('one language: the admin form shows the plain line', array('Add a title.'), array_values($errors));
View::getInstance()->_exportVariableToView('locales', array(
    array('pk_c_code' => 'en_US', 's_name' => 'English'),
    $hindi,
));

harness_section('locale names');
pin('a locale is named, not coded', 'Hindi (India)', osc_locale_name_of('hi_IN'));
pin('an unknown one keeps its code', 'xx_XX', osc_locale_name_of('xx_XX'));

exit(harness_result());
