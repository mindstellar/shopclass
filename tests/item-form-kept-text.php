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
 * A refused save (say, a description that is too long) sends the poster back to the form.
 * ItemForm::title_input() and description_textarea() fill in what they typed, not the
 * stored listing or an empty box, so they can shorten it.
 *
 * DB-free.  Usage: php tests/item-form-kept-text.php
 */

error_reporting(E_ALL & ~E_DEPRECATED);

define('ABS_PATH', dirname(__DIR__) . '/');

require ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/lib/harness.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSanitize.php';

function osc_apply_filter($name, $value)
{
    return $value;
}

function osc_form_error(string $pointer): string
{
    return '';
}

function osc_max_characters_per_title()
{
    return 100;
}

function osc_is_edit_page()
{
    return true;
}

function osc_item_content_locale()
{
    return 'en_GB';
}

function render(callable $print): string
{
    ob_start();
    $print();

    return (string) ob_get_clean();
}

function field_value(string $html): string
{
    if (preg_match('#<textarea[^>]*>(.*)</textarea>#s', $html, $m)) {
        return $m[1];
    }
    preg_match('#value="([^"]*)"#', $html, $m);

    return $m[1] ?? '';
}

$session = Session::getInstance();

harness_section('nothing kept');
pin('the title shows the stored text', 'Old title', field_value(render(static fn () => ItemForm::title_input('title', 'en_GB', 'Old title'))));
pin('the description shows the stored text', 'Old text', field_value(render(static fn () => ItemForm::description_textarea('description', 'en_GB', 'Old text'))));

harness_section('a refused save kept the posted text');
$session->_setForm('title', array('en_GB' => 'New title & more'));
$session->_setForm('description', array('en_GB' => "Line one\n<b>too long</b>"));
pin('the title shows what was typed', 'New title &amp; more', field_value(render(static fn () => ItemForm::title_input('title', 'en_GB', 'Old title'))));
pin('the description shows what was typed, escaped', "Line one\n&lt;b&gt;too long&lt;/b&gt;", field_value(render(static fn () => ItemForm::description_textarea('description', 'en_GB', 'Old text'))));
pin('a new listing gets it too', 'New title &amp; more', field_value(render(static fn () => ItemForm::title_input('title', 'en_GB', ''))));
pin('another language keeps its own value', 'Ancien', field_value(render(static fn () => ItemForm::title_input('title', 'fr_FR', 'Ancien'))));

harness_section('a kept empty box');
$session->_setForm('title', array('en_GB' => ''));
pin('an empty kept title falls back to the given value', 'Old title', field_value(render(static fn () => ItemForm::title_input('title', 'en_GB', 'Old title'))));

exit(harness_result());
