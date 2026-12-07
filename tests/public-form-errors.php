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
 * A refused public form marks each wrong field with its own line: osc_keep_form() keeps the
 * messages by pointer, the form classes print aria-invalid and a .oe-field-error line, and
 * the listing validator tells an empty title from a short one.
 *
 * DB-free.  Usage: php tests/public-form-errors.php
 */

define('ABS_PATH', dirname(__DIR__) . '/');

require ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/lib/harness.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSanitize.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hUtils.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hValidate.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hLocale.php';

use mindstellar\exception\InvalidException;
use mindstellar\listing\ListingValidator;

if (!function_exists('_m')) {
    function _m($key)
    {
        return $key;
    }
}
foreach (array('osc_item_form_help', 'osc_item_form_placeholder') as $wordsFn) {
    if (!function_exists($wordsFn)) {
        eval('function ' . $wordsFn . '(string $name): string { return \'\'; }');
    }
}
if (!function_exists('osc_item_form_mode')) {
    function osc_item_form_mode(string $name): string
    {
        return 'optional';
    }
}
if (!function_exists('osc_add_flash_error_message')) {
    function osc_add_flash_error_message($msg)
    {
        $GLOBALS['flashed'][] = $msg;
    }
}
if (!function_exists('osc_logged_user_name')) {
    function osc_logged_user_name()
    {
        return '';
    }
}
if (!function_exists('osc_logged_user_email')) {
    function osc_logged_user_email()
    {
        return '';
    }
}
if (!function_exists('osc_item_price_required')) {
    function osc_item_price_required(): bool
    {
        return false;
    }
}
if (!function_exists('osc_item_photos_min')) {
    function osc_item_photos_min(): int
    {
        return 0;
    }
}
if (!function_exists('osc_item_required_location')) {
    function osc_item_required_location(): string
    {
        return 'none';
    }
}
if (!function_exists('osc_get_preference')) {
    function osc_get_preference($key, $section = 'osclass')
    {
        return '';
    }
}
if (!function_exists('osc_item_place_from_list')) {
    function osc_item_place_from_list(): bool
    {
        return (bool) ($GLOBALS['placeFromList'] ?? false);
    }
}
if (!function_exists('osc_max_characters_per_title')) {
    function osc_max_characters_per_title()
    {
        return 100;
    }
}

if (!function_exists('osc_max_characters_per_description')) {
    function osc_max_characters_per_description()
    {
        return 5000;
    }
}
if (!function_exists('osc_max_size_kb')) {
    function osc_max_size_kb()
    {
        return 2048;
    }
}
if (!function_exists('__')) {
    function __($key)
    {
        return $key;
    }
}
if (!function_exists('osc_selectable_parent_categories')) {
    function osc_selectable_parent_categories()
    {
        return true;
    }
}
if (!function_exists('_osc_location_list')) {
    function _osc_location_list($rows, $type)
    {
        return $rows;
    }
}
harness_section('the helpers exist');
$missing = array_filter(array('osc_keep_form', 'osc_form_error', 'osc_form_errors', 'osc_form_error_line'), static fn (string $fn): bool => !function_exists($fn));
foreach (array('osc_keep_form', 'osc_form_error', 'osc_form_errors', 'osc_form_error_line') as $fn) {
    check($fn . '() is defined', !in_array($fn, $missing, true));
}
if ($missing !== array()) {
    exit(harness_result());
}

$session = Session::getInstance();
$render  = static function (callable $draw): string {
    ob_start();
    $draw();

    return (string) ob_get_clean();
};

harness_section('osc_keep_form keeps a message per field');
pin('nothing kept, nothing marked', array('', array()), array(osc_form_error('/yourName'), osc_form_errors()));
$html = $render(static fn () => ContactForm::your_name());
pin('a fine field has no aria-invalid and no line', 0, substr_count($html, 'aria-invalid') + substr_count($html, 'oe-field-error'));

$GLOBALS['flashed'] = array();
osc_keep_form(array('yourName' => ''), 'Check the fields marked below.', array('/yourName' => 'Enter your name', '/yourEmail' => 'Enter a valid e-mail address'));
pin('the message is by pointer', 'Enter your name', osc_form_error('/yourName'));
pin('all of them', array('/yourName', '/yourEmail'), array_keys(osc_form_errors()));
pin('one flash line', array('Check the fields marked below.'), $GLOBALS['flashed']);

harness_section('the form classes mark the field');
$html = $render(static fn () => ContactForm::your_name());
pin('aria-invalid', 1, substr_count($html, 'aria-invalid="true"'));
pin('aria-describedby points at the line', 1, substr_count($html, 'aria-describedby="yourName-error"'));
pin('the line follows the input', 1, substr_count($html, '<p class="oe-field-error" id="yourName-error">Enter your name</p>'));
$html = $render(static fn () => ContactForm::your_email());
pin('the e-mail field too', 1, substr_count($html, 'id="yourEmail-error">Enter a valid e-mail address</p>'));
$html = $render(static fn () => ContactForm::your_message());
pin('a field with no error stays plain', 0, substr_count($html, 'aria-invalid') + substr_count($html, 'oe-field-error'));

$session->_setForm('form_errors', array('/title/en_US' => 'Add a title (English).', '/price' => '<b>Price</b>'));
$html = $render(static fn () => ItemForm::title_input('title', 'en_US'));
pin('the title input is marked', 1, substr_count($html, 'aria-invalid="true"'));
pin('with its own line', 1, substr_count($html, 'id="titleen_US-error">Add a title (English).</p>'));
$html = $render(static fn () => ItemForm::title_input('title', 'de_DE'));
pin('another language box stays plain', 0, substr_count($html, 'aria-invalid') + substr_count($html, 'oe-field-error'));
$html = $render(static fn () => ItemForm::description_textarea('description', 'en_US'));
pin('a description with no error is plain', 0, substr_count($html, 'aria-invalid'));
$html = $render(static fn () => ItemForm::price_input_text(array('i_price' => null)));
pin('the message is escaped', 1, substr_count($html, '&lt;b&gt;Price&lt;/b&gt;</p>'));

harness_section('every wired control is marked with its own line');
$session->_setForm('form_errors', array(
    '/description/en_US' => 'Add a description.', '/category_id' => 'Pick a category.', '/country' => 'Pick a country.',
    '/region' => 'Pick a region.', '/city' => 'Pick a city.', '/message' => 'Write a message',
));
$marked = static function (string $html, string $id, string $message): array {
    return array(
        substr_count($html, 'aria-invalid="true"'),
        substr_count($html, 'aria-describedby="' . $id . '-error"'),
        substr_count($html, '<p class="oe-field-error" id="' . $id . '-error">' . $message . '</p>'),
    );
};
$controls = array(
    'the description'    => array(static fn () => ItemForm::description_textarea('description', 'en_US'), 'descriptionen_US', 'Add a description.'),
    'the category'       => array(static fn () => ItemForm::category_select(array(array('pk_i_id' => 1, 's_name' => 'Cars')), array('pk_i_id' => 0)), 'catId', 'Pick a category.'),
    'the country'        => array(static fn () => ItemForm::country_select(array(array('pk_c_code' => 'ES', 's_name' => 'Spain')), array('pk_i_id' => 0)), 'countryId', 'Pick a country.'),
    'the region'         => array(static fn () => ItemForm::region_select(array(array('pk_i_id' => 1, 's_name' => 'Madrid')), array('pk_i_id' => 0)), 'regionId', 'Pick a region.'),
    'the city'           => array(static fn () => ItemForm::city_select(array(array('pk_i_id' => 1, 's_name' => 'Madrid')), array('pk_i_id' => 0)), 'cityId', 'Pick a city.'),
    'a generic textarea' => array(static fn () => ContactForm::your_message(), 'message', 'Write a message'),
);
foreach ($controls as $label => [$draw, $id, $message]) {
    pin($label . ': aria-invalid, aria-describedby and its line', array(1, 1, 1), $marked($render($draw), $id, $message));
}

harness_section('each form name points at the validator field');
$pointers = array(
    'catId' => '/category_id', 'countryId' => '/country', 'countryName' => '/country', 'regionId' => '/region',
    'regionName' => '/region', 'cityId' => '/city', 'cityName' => '/city', 'cityArea' => '/city_area',
    'contactName' => '/contact_name', 'contactEmail' => '/contact_email', 'contactPhone' => '/contact_phone',
    'title[en_US]' => '/title/en_US', 'description[de_DE]' => '/description/de_DE', 'yourName' => '/yourName',
);
$found = array();
foreach (array_keys($pointers) as $name) {
    $found[$name] = Form::errorPointer($name);
}
pin('every mapped name', $pointers, $found);
$marked = array_filter(array_merge(array_values($pointers), array('/title', '/price', '/currency', '/address', '/zip', '/yourEmail', '/phoneNumber', '/message', '/friendName', '/friendEmail')), static fn (string $p): bool => Form::marksPointer($p));
pin('each one a form prints is marked', 24, count($marked));
pin('photos are not', false, Form::marksPointer('/photos'));

harness_section('an InvalidException gives the map and the line');
$e = InvalidException::all(array(
    ListingValidator::entry('/title', 'required', 'Add a title (English).'),
    ListingValidator::entry('/title', 'too_long', 'Title too long (English).'),
    ListingValidator::entry('/price', 'invalid', 'Price must be a number.'),
));
pin('first message per pointer', array('/title' => 'Add a title (English).', '/price' => 'Price must be a number.'), $e->byPointer());
pin('several fields: one pointer line', 'Check the fields marked below.', osc_form_error_line($e->byPointer()));
pin('one field: its message', 'Price must be a number.', osc_form_error_line(array('/price' => "Price must be a number.\n")));
pin(
    'a field no form marks keeps its message in the line',
    'Check the fields marked below. Too many photos.',
    osc_form_error_line(array('/title' => 'Add a title.', '/photos' => 'Too many photos.'))
);
pin(
    'nothing marked: every message',
    'Too many photos. Pick a size.',
    osc_form_error_line(array('/photos' => 'Too many photos.', '/product/options' => 'Pick a size.'))
);

harness_section('the listing controller keeps the refused fields');
$session->_setForm('form_errors', array());
$refusalLine = new ReflectionMethod('CWebItem', 'refusalLine');
$refusalLine->setAccessible(true);
defined('OSC_DEBUG') || define('OSC_DEBUG', false);
$controller = (new ReflectionClass('CWebItem'))->newInstanceWithoutConstructor();
$line       = $refusalLine->invoke($controller, InvalidException::all(array(
    ListingValidator::entry('/title', 'required', 'Add a title.'),
    ListingValidator::entry('/price', 'invalid', 'Price must be a number.'),
)));
pin('an InvalidException keeps one message per field for the form', array('/title' => 'Add a title.', '/price' => 'Price must be a number.'), $session->_getForm('form_errors'));
pin('and tops the form with the pointer line', 'Check the fields marked below.', $line);
$session->_setForm('form_errors', array());
pin('another refusal is its own message', 'Not now.', $refusalLine->invoke($controller, new \mindstellar\exception\RefusedException('Not now.')));
pin('and marks no field', array(), $session->_getForm('form_errors'));
check('send to a friend hands its field messages to osc_keep_form', str_contains(harness_method_source(ABS_PATH . 'oc-includes/osclass/classes/controller/CWebItem.php', 'sendFriendPost'), 'osc_keep_form(array(), osc_form_error_line($errors), $errors)'));
check('the contact form hands its field messages to osc_keep_form', str_contains(harness_method_source(ABS_PATH . 'oc-includes/osclass/classes/controller/CWebItem.php', 'contactPost'), 'osc_keep_form($contactValues, $error, $errors)'));

harness_section('ListingValidator words an empty title and a short one apart');
$data = array(
    'photos' => array(), 'title' => array('en_US' => ''), 'description' => array('en_US' => 'A long enough text'),
    'catId' => 0, 'price' => null, 'countryName' => 'Spain', 'regionName' => 'Madrid', 'cityName' => 'Madrid',
    'cityArea' => '', 'address' => '', 'contactPhone' => '',
);
$title = static function (array $data): array {
    $found = array();
    foreach ((new ListingValidator())->common($data) as $error) {
        if ($error['pointer'] === '/title/en_US') {
            $found[] = array($error['code'], $error['message']);
        }
    }

    return $found;
};
$found = $title($data);
pin('an empty title is required', 'required', $found[0][0] ?? '');
pin('and asks for one', true, str_starts_with($found[0][1] ?? '', 'Add a title'));
$data['title']['en_US'] = '!!!';
$found                  = $title($data);
pin('typed but no letter or number is too short', 'too_short', $found[0][0] ?? '');
$data['title']['en_US'] = '';
$data['description']['en_US'] = '';
$codes = array();
foreach ((new ListingValidator())->common($data) as $error) {
    if ($error['pointer'] === '/description/en_US') {
        $codes[] = $error['code'];
    }
}
pin('an empty description is required', array('required'), $codes);

harness_section('only places from the list');
$placeData = array(
    'photos' => array(), 'title' => array('en_US' => 'A red car'), 'description' => array('en_US' => 'A long enough text'),
    'catId' => 0, 'price' => null, 'countryId' => null, 'countryName' => '', 'regionId' => null, 'regionName' => '',
    'cityId' => null, 'cityName' => '', 'cityArea' => '', 'address' => '', 'contactPhone' => '',
);
$placeErrors = static function (array $place, bool $checkPlace = true) use ($placeData): array {
    $found   = array();
    $notices = array();
    foreach ((new ListingValidator())->common($place + $placeData, $notices, $checkPlace) as $error) {
        if (in_array($error['pointer'], array('/country', '/region', '/city'), true)) {
            $found[] = array($error['pointer'], $error['code'], $error['message']);
        }
    }

    return $found;
};
$typedCity = array('countryId' => 'ES', 'countryName' => 'Spain', 'regionId' => 4, 'regionName' => 'Madrid', 'cityName' => 'Smalltown');
$GLOBALS['placeFromList'] = false;
pin('off: a typed city is taken', array(), $placeErrors($typedCity));
$GLOBALS['placeFromList'] = true;
pin('on: a typed city is refused once, on /city', array(array('/city', 'not_listed', 'Pick your location from the list.')), $placeErrors($typedCity));
pin('a typed city alone points at the city', array(array('/city', 'not_listed', 'Pick your location from the list.')), $placeErrors(array('cityName' => 'Smalltown')));
pin('a typed region with no city points at the region', array(array('/region', 'not_listed', 'Pick your location from the list.')), $placeErrors(array('countryId' => 'ES', 'countryName' => 'Spain', 'regionName' => 'Nowhere')));
pin('nothing given with nothing required is taken', array(), $placeErrors(array()));
pin('a save that keeps its place is not checked', array(), $placeErrors($typedCity, false));
pin('a typed country above nothing else points at the country', array(array('/country', 'not_listed', 'Pick your location from the list.')), $placeErrors(array('countryName' => 'Atlantis')));
pin('an import names the typed place', array(array('/city', 'not_listed', 'Smalltown is not one of the site’s places.')), array_map(
    static fn (array $e): array => array($e['pointer'], $e['code'], $e['message']),
    ListingValidator::unlistedPlace($typedCity, 'none', true)
));
$both = static fn (array $place, string $level): array => array_map(
    static fn (array $e): array => array($e['pointer'], $e['code'], $e['message']),
    array_merge(ListingValidator::missingPlaces($place, $level), ListingValidator::unlistedPlace($place, $level))
);
pin('a required city left empty asks for a city only', array(array('/city', 'required', 'Choose a city.')), $both(array('countryId' => 'ES', 'regionId' => 4), 'city'));
pin('an empty region above a typed city counts as the city', array(array('/city', 'not_listed', 'Pick your location from the list.')), $both(array('countryId' => 'ES', 'cityName' => 'Smalltown'), 'country'));
$GLOBALS['placeFromList'] = false;

exit(harness_result());
