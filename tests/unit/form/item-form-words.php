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
 * The listing post form prints the words an admin saved: placeholder, help line linked with
 * aria-describedby (joined with the error id after a refused submit), escaped. With no words
 * saved the control keeps its name, id and value and gets none of these.
 *
 * DB-free.  Usage: php tests/unit/form/item-form-words.php
 */

error_reporting(E_ALL & ~E_DEPRECATED);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/listing-form-stubs.php';

osc_set_preference('title_character_length', '80');
osc_set_preference('maxSizeKb', '1024');
osc_set_preference('allowedExt', 'jpg,png');
listing_form_setting();
View::getInstance()->_exportVariableToView('item', array('s_contact_name' => 'Ann', 's_contact_email' => 'ann@example.test', 's_contact_phone' => '555', 'i_price' => null));
View::getInstance()->_exportVariableToView('resources', array());

/** The refusal lines the form shows, by pointer. */
function set_errors(array $errors): void
{
    Session::getInstance()->_setForm('form_errors', $errors);
}

$capture = static function (callable $fn): string {
    ob_start();
    $fn();

    return (string) ob_get_clean();
};
$forms = array(
    'title'              => static fn () => ItemForm::title_input('title', 'en_US', 'Bike'),
    'description'        => static fn () => ItemForm::description_textarea('description', 'en_US', 'Red bike'),
    'price'              => static fn () => ItemForm::price_input_text(),
    'contact_name'       => static fn () => ItemForm::contact_name_text(),
    'contact_email'      => static fn () => ItemForm::contact_email_text(),
    'contact_phone'      => static fn () => ItemForm::contact_phone_text(),
    'title_description'  => static fn () => ItemForm::multilanguage_title_description(),
);

harness_section('nothing saved');
foreach (array(
    'title'         => array('title[en_US]', 'titleen_US', 'value="Bike"'),
    'description'   => array('description[en_US]', 'descriptionen_US', '>Red bike</textarea>'),
    'price'         => array('price', 'price', 'value=""'),
    'contact_name'  => array('contactName', 'contactName', 'value="Ann"'),
    'contact_email' => array('contactEmail', 'contactEmail', 'value="ann@example.test"'),
    'contact_phone' => array('contactPhone', 'contactPhone', 'value="555"'),
) as $name => [$post, $id, $value]) {
    $out = $capture($forms[$name]);
    check($name . ': name, id and value', str_contains($out, 'name="' . $post . '"') && str_contains($out, ' id="' . $id . '"') && str_contains($out, $value));
    check($name . ': no placeholder, help or Required', preg_match('/placeholder|osc-field-help|aria-describedby|required/', $out) === 0);
}
check('title: the length limit', str_contains($capture($forms['title']), 'maxlength="80"'));

harness_section('saved words');
$evil = '<script>alert(1)</script>';
foreach (array(
    'title'         => array('titleen_US', $capture($forms['title'])),
    'description'   => array('descriptionen_US', $capture($forms['description'])),
    'price'         => array('price', $capture($forms['price'])),
    'contact_name'  => array('contactName', $capture($forms['contact_name'])),
    'contact_email' => array('contactEmail', $capture($forms['contact_email'])),
    'contact_phone' => array('contactPhone', $capture($forms['contact_phone'])),
) as $field => [$id]) {
    listing_form_setting(array(), array($field => array('help' => 'Help ' . $evil, 'placeholder' => 'Hint ' . $evil)));
    $out = $capture($forms[$field]);
    check($field . ': placeholder printed, escaped', str_contains($out, 'placeholder="Hint &lt;script&gt;alert(1)&lt;/script&gt;"'));
    check($field . ': help line follows the control and is escaped', str_contains($out, '<p class="form-text osc-field-help" id="' . $id . '-help">Help &lt;script&gt;alert(1)&lt;/script&gt;</p>'));
    check($field . ': control points at the help', str_contains($out, 'aria-describedby="' . $id . '-help"'));
    check($field . ': no raw script', !str_contains($out, '<script'));
}

listing_form_setting(array('contact_name' => 'required'), array('contact_name' => array('help' => 'Your full name', 'placeholder' => 'Ann Lee')));
$out = $capture($forms['contact_name']);
check('a required name gets its placeholder, help line and link', str_contains($out, 'required="required" minlength="3" maxlength="35"') && str_contains($out, 'placeholder="Ann Lee"')
    && str_contains($out, 'id="contactName-help">Your full name</p>') && str_contains($out, 'aria-describedby="contactName-help"'));

harness_section('help and a refused submit');
listing_form_setting(array(), array('title' => array('help' => 'Short and plain')));
set_errors(array('/title/en_US' => 'Too short'));
$out = $capture($forms['title']);
check('both ids are listed', str_contains($out, 'aria-describedby="titleen_US-help titleen_US-error"'));
check('the error line is still printed before the help', strpos($out, 'id="titleen_US-error"') < strpos($out, 'id="titleen_US-help"'));

harness_section('the combined title and description form');
set_errors(array());
listing_form_setting(array(), array('description' => array('help' => 'Say what it is'), 'title' => array('placeholder' => 'Red bike')));
$out = $capture($forms['title_description']);
check('title placeholder reaches the legacy markup', str_contains($out, 'placeholder="Red bike"'));
check('description help reaches the legacy markup', str_contains($out, 'id="descriptionen_US-help">Say what it is</p>'));

harness_section('photos');
listing_form_setting();
$bare             = $capture(static fn () => ItemForm::ajax_photos());
check('no help, no help line and no link', !str_contains($bare, 'osc-uploader-help') && !str_contains($bare, 'aria-describedby'));
listing_form_setting(array(), array('photos' => array('help' => 'First photo is the cover ' . $evil)));
$out              = $capture(static fn () => ItemForm::ajax_photos());
check('help prints after the uploader, escaped', str_contains($out, '<p class="form-text osc-field-help" id="osc-uploader-help">First photo is the cover &lt;script&gt;alert(1)&lt;/script&gt;</p>')
    && strpos($out, 'osc-uploader-errors') < strpos($out, 'id="osc-uploader-help"'));
check('the file box points at it', str_contains($out, 'aria-describedby="osc-uploader-help"'));

harness_section('a custom field with help text');
$field = array('pk_i_id' => 7, 's_slug' => 'colour', 's_name' => 'Colour', 'e_type' => 'TEXT', 's_value' => 'red', 'help_text' => 'Pick ' . $evil);
$out   = $capture(static fn () => FieldForm::meta($field, false));
check('the help line has an id', str_contains($out, 'id="meta_colour-help">Pick &lt;script&gt;alert(1)&lt;/script&gt;</p>'));
check('the control points at it', str_contains($out, 'aria-describedby="meta_colour-help"'));
unset($field['help_text']);
$out = $capture(static fn () => FieldForm::meta($field, false));
check('no help, no link', !str_contains($out, 'aria-describedby') && !str_contains($out, '-help'));

exit(harness_result());
