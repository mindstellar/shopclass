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
 * saved the output is byte-identical to the fixtures in tests/fixtures/item-form-baseline/.
 *
 * DB-free.  Usage: php tests/item-form-slot-words.php   (add --record to rewrite the fixtures)
 */

error_reporting(E_ALL & ~E_DEPRECATED);

define('ABS_PATH', dirname(__DIR__) . '/');

require_once ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/lib/harness.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSanitize.php';
require_once __DIR__ . '/lib/stubs.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hFields.php';

$GLOBALS['words']  = array();
$GLOBALS['modes']  = array();
$GLOBALS['errors'] = array();

function osc_item_form_label(string $name, string $default = ''): string
{
    return $GLOBALS['words'][$name]['label'] ?? $default;
}
function osc_item_form_help(string $name): string
{
    return $GLOBALS['words'][$name]['help'] ?? '';
}
function osc_item_form_placeholder(string $name): string
{
    return $GLOBALS['words'][$name]['placeholder'] ?? '';
}
function osc_item_form_mode(string $name): string
{
    return $GLOBALS['modes'][$name] ?? 'optional';
}
function osc_form_error(string $pointer): string
{
    return $GLOBALS['errors'][$pointer] ?? '';
}
function osc_item(): array
{
    return array('s_contact_name' => 'Ann', 's_contact_email' => 'ann@example.test', 's_contact_phone' => '555', 'i_price' => null);
}
function osc_max_characters_per_title(): int
{
    return 80;
}
function osc_is_edit_page(): bool
{
    return false;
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
function osc_get_locales(): array
{
    return array(array('pk_c_code' => 'en_US', 's_name' => 'English'));
}
class Session
{
    public static function getInstance(): self
    {
        return new self();
    }

    public function _getForm($key)
    {
        return '';
    }
}

function _e($text)
{
    echo $text;
}
function osc_get_preference($name)
{
    return '';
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
function osc_get_item_resources(): array
{
    return array();
}
function osc_allowed_extension(): string
{
    return 'jpg,png';
}
function osc_max_size_kb(): int
{
    return 1024;
}
function osc_item_user_id()
{
    return 0;
}
function osc_max_images_for_user($id): int
{
    return 5;
}
function osc_base_url($raw = false)
{
    return 'https://example.test/';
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
$fixtures = __DIR__ . '/fixtures/item-form-baseline/';

if (in_array('--record', $argv, true)) {
    foreach ($forms as $name => $draw) {
        file_put_contents($fixtures . $name . '.html', $capture($draw));
    }
    $GLOBALS['modes']['contact_name'] = 'required';
    file_put_contents($fixtures . 'contact_name_required.html', $capture($forms['contact_name']));
    $GLOBALS['errors']['/title/en_US'] = 'Too short';
    file_put_contents($fixtures . 'title_refused.html', $capture($forms['title']));
    echo "recorded\n";
    exit(0);
}

harness_section('nothing saved: output is unchanged');
foreach ($forms as $name => $draw) {
    check($name . ' is byte-identical', $capture($draw) === file_get_contents($fixtures . $name . '.html'));
}
$GLOBALS['modes']['contact_name'] = 'required';
check('a required name is byte-identical', $capture($forms['contact_name']) === file_get_contents($fixtures . 'contact_name_required.html'));
unset($GLOBALS['modes']['contact_name']);
$GLOBALS['errors']['/title/en_US'] = 'Too short';
check('a refused title is byte-identical', $capture($forms['title']) === file_get_contents($fixtures . 'title_refused.html'));
$GLOBALS['errors'] = array();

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
    $GLOBALS['words'] = array($field => array('help' => 'Help ' . $evil, 'placeholder' => 'Hint ' . $evil));
    $out = $capture($forms[$field]);
    check($field . ': placeholder printed, escaped', str_contains($out, 'placeholder="Hint &lt;script&gt;alert(1)&lt;/script&gt;"'));
    check($field . ': help line follows the control and is escaped', str_contains($out, '<p class="form-text osc-field-help" id="' . $id . '-help">Help &lt;script&gt;alert(1)&lt;/script&gt;</p>'));
    check($field . ': control points at the help', str_contains($out, 'aria-describedby="' . $id . '-help"'));
    check($field . ': no raw script', !str_contains($out, '<script'));
}

$GLOBALS['modes']['contact_name'] = 'required';
$GLOBALS['words']        = array('contact_name' => array('help' => 'Your full name', 'placeholder' => 'Ann Lee'));
$out                     = $capture($forms['contact_name']);
check('a required name gets its placeholder, help line and link', str_contains($out, 'required="required"') && str_contains($out, 'placeholder="Ann Lee"')
    && str_contains($out, 'id="contactName-help">Your full name</p>') && str_contains($out, 'aria-describedby="contactName-help"'));
unset($GLOBALS['modes']['contact_name']);

harness_section('help and a refused submit');
$GLOBALS['words'] = array('title' => array('help' => 'Short and plain'));
$GLOBALS['errors']['/title/en_US'] = 'Too short';
$out = $capture($forms['title']);
check('both ids are listed', str_contains($out, 'aria-describedby="titleen_US-help titleen_US-error"'));
check('the error line is still printed before the help', strpos($out, 'id="titleen_US-error"') < strpos($out, 'id="titleen_US-help"'));

harness_section('the combined title and description form');
$GLOBALS['errors'] = array();
$GLOBALS['words']  = array('description' => array('help' => 'Say what it is'), 'title' => array('placeholder' => 'Red bike'));
$out = $capture($forms['title_description']);
check('title placeholder reaches the legacy markup', str_contains($out, 'placeholder="Red bike"'));
check('description help reaches the legacy markup', str_contains($out, 'id="descriptionen_US-help">Say what it is</p>'));

harness_section('photos');
$GLOBALS['words'] = array();
$bare             = $capture(static fn () => ItemForm::ajax_photos());
check('no help, no help line and no link', !str_contains($bare, 'osc-uploader-help') && !str_contains($bare, 'aria-describedby'));
$GLOBALS['words'] = array('photos' => array('help' => 'First photo is the cover ' . $evil));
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
