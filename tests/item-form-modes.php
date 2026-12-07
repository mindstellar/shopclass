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
 * An Off built-in listing field prints nothing from the post form's methods; Required adds the
 * browser's `required` to the phone box. With every field at its default the output is the
 * baseline of tests/fixtures/item-form-baseline/.
 *
 * DB-free.  Usage: php tests/item-form-modes.php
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
function osc_item_id(): int
{
    return 2;
}
function osc_item_secret(): string
{
    return 's';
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
    'price'         => static fn () => ItemForm::price_input_text(),
    'contact_name'  => static fn () => ItemForm::contact_name_text(),
    'contact_phone' => static fn () => ItemForm::contact_phone_text(),
    'photos'        => static fn () => ItemForm::photos(array(array('pk_i_id' => 1, 'fk_i_item_id' => 2, 's_name' => 'a', 's_path' => 'p/', 's_extension' => 'jpg'))),
    'ajax_photos'   => static fn () => ItemForm::ajax_photos(),
);
$fixtures = __DIR__ . '/fixtures/item-form-baseline/';

harness_section('Off prints nothing');
foreach ($forms as $name => $draw) {
    check($name . ' prints something when Optional', $capture($draw) !== '');
    $GLOBALS['modes'] = array(str_replace('ajax_', '', $name) => 'off');
    check($name . ' prints nothing when Off', $capture($draw) === '');
    $GLOBALS['modes'] = array();
}
$GLOBALS['modes'] = array('contact_phone' => 'off');
check('Off phone leaves the name alone', $capture($forms['contact_name']) !== '');
$GLOBALS['modes'] = array();

harness_section('defaults are the baseline');
foreach (array('price', 'contact_name', 'contact_phone') as $name) {
    check($name . ' is byte-identical', $capture($forms[$name]) === file_get_contents($fixtures . $name . '.html'));
}

harness_section('Required');
$GLOBALS['modes'] = array('contact_phone' => 'required');
check('a required phone asks the browser', str_contains($capture($forms['contact_phone']), 'required="required"'));
$GLOBALS['modes'] = array();
check('an optional phone does not ask', !str_contains($capture($forms['contact_phone']), 'required'));

exit(harness_result());
