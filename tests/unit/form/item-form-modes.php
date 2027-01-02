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
 * browser's `required` to the phone box.
 *
 * DB-free.  Usage: php tests/unit/form/item-form-modes.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

View::getInstance()->_exportVariableToView('item', array(
    'pk_i_id'         => '2',
    's_secret'        => 's',
    's_contact_name'  => 'Ann',
    's_contact_email' => 'ann@example.test',
    's_contact_phone' => '555',
    'i_price'         => null,
));
View::getInstance()->_exportVariableToView('resources', array());

/** Save the listing form with these modes, as field => mode; the others stay Optional. */
$modes = static function (array $modes): void {
    $fields = array_map(static fn (string $mode): array => array('mode' => $mode), $modes + array('price' => 'optional', 'photos' => 'optional'));
    osc_set_preference('form_listing', (string) json_encode(array('v' => 1, 'fields' => $fields)));
};
$modes(array());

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

harness_section('Off prints nothing');
foreach ($forms as $name => $draw) {
    check($name . ' prints something when Optional', $capture($draw) !== '');
    $modes(array(str_replace('ajax_', '', $name) => 'off'));
    check($name . ' prints nothing when Off', $capture($draw) === '');
    $modes(array());
}
$modes(array('contact_phone' => 'off'));
check('Off phone leaves the name alone', $capture($forms['contact_name']) !== '');
$modes(array());

harness_section('Required');
$modes(array('contact_phone' => 'required'));
check('a required phone asks the browser', str_contains($capture($forms['contact_phone']), 'required="required"'));
$modes(array());
check('an optional phone does not ask', !str_contains($capture($forms['contact_phone']), 'required'));

exit(harness_result());
