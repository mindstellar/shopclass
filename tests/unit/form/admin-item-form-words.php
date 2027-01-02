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
 * The admin listing form shows the words saved for the built-in fields: labels, help and
 * placeholders, in classifieds and shop mode, escaped, and today's wording when none are saved.
 * DB-backed: the words are a real setting, and items/frm.php is drawn by tests/lib/editor-screens.php.
 *
 * Usage: php tests/unit/form/admin-item-form-words.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/editor-screens.php';

define('WORDS_DB', scratchdb_name('osc_admin_item_form_words'));
editor_database(WORDS_DB);

$names = array('title', 'description', 'price', 'photos', 'location', 'contact_name', 'contact_email', 'contact_phone');
$words = array();
foreach ($names as $name) {
    $words[$name] = array('en_US' => array('label' => "L-$name", 'help' => "H-$name <script>x</script>", 'placeholder' => "P-$name"));
}
$saved = (string) json_encode(array('v' => 1, 'fields' => array_map(static fn ($w) => array('locale' => $w), $words)));

$draw = static function (string $screen, string $json): string {
    osc_set_preference('form_listing', $json);

    return editor_screen(WORDS_DB, $screen);
};

foreach (array('item-add' => 'classifieds', 'item-add-shop' => 'shop') as $screen => $mode) {
    harness_section($mode . ' with words');
    $html = $draw($screen, $saved);
    foreach ($names as $name) {
        check("$name label shown", str_contains($html, ">L-$name<") || str_contains($html, ">L-$name "));
        // The location help is drawn by the place field, not by this form.
        check("$name help shown escaped", $name === 'location' || str_contains($html, "H-$name &lt;script&gt;x&lt;/script&gt;"));
    }
    foreach (array_diff($names, array('photos', 'description', 'location')) as $name) {
        check("$name placeholder shown", str_contains($html, 'placeholder="P-' . $name . '"'));
    }
    check('no raw script from a word', !str_contains($html, '<script>x</script>'));
    check('the saved title placeholder is used', str_contains($html, 'placeholder="P-title"'));
}

harness_section('no words');
$plain = $draw('item-add', '');
check('no saved word leaks', !str_contains($plain, 'H-title') && !str_contains($plain, 'P-title'));
check('the fields are still drawn', str_contains($plain, 'name="contactPhone"') && str_contains($plain, 'name="price"'));

harness_section('Off fields');
$off = (string) json_encode(array('v' => 1, 'fields' => array('contact_name' => array('mode' => 'off'), 'contact_phone' => array('mode' => 'off'))));
$required = (string) json_encode(array('v' => 1, 'fields' => array('contact_phone' => array('mode' => 'required'), 'contact_name' => array('mode' => 'required'))));
foreach (array('item-add' => 'add', 'item-add-shop' => 'add in shop mode') as $screen => $label) {
    $html = $draw($screen, $off);
    check("$label: Off name is not drawn", !str_contains($html, 'name="contactName"'));
    check("$label: Off phone is not drawn", !str_contains($html, 'name="contactPhone"'));
    check("$label: the e-mail box stays", str_contains($html, 'name="contactEmail"'));
}
$html = $draw('item-edit', $off);
check('edit: a stored phone shows read-only', (bool) preg_match('/<input[^>]*name="contactPhone"[^>]*readonly/', $html) && str_contains($html, '555-0100'));
check('edit: a stored name shows read-only', (bool) preg_match('/<input[^>]*name="contactName"[^>]*readonly/', $html));
check('edit: nothing Off, nothing read-only', !preg_match('/<input[^>]*name="contactPhone"[^>]*readonly/', $draw('item-edit', '')));
check('a Required phone is marked', (bool) preg_match('/<input[^>]*name="contactPhone"[^>]*required/', $draw('item-add', $required)));
check('a Required name is marked while no owner is picked', (bool) preg_match('/<input[^>]*name="contactName"[^>]*required/', $draw('item-add', $required)));
check('an Optional name is not', !preg_match('/<input[^>]*name="contactName"[^>]*required/', $draw('item-add', '')));

exit(harness_result());
