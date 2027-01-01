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
 * The words an admin types for a built-in listing field: capped, plain text, only for
 * enabled locales and supported words; other fields survive a save; the printer reads them
 * back with their fallbacks; the five legacy settings are never touched.
 * Usage: php tests/models/form/form-settings.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\fields\FieldTypeRegistry;
use mindstellar\form\FormRegistry;
use mindstellar\form\FormSettings;
use mindstellar\listing\form\ListingForm;
use mindstellar\listing\form\ListingFormPrinter;
use mindstellar\utility\Sanitize;

$admin = api_admin_boot('osc_models_form_store');

$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_locale($admin, 'fr_FR', 'French');
seed_locale($admin, 'de_DE', 'German');
$admin->query("UPDATE {$p}t_locale SET b_enabled = 0 WHERE pk_c_code = 'de_DE'");
scratchdb_forget_cache();
osc_reset_preferences();
osc_set_preference('language', 'en_US');
osc_set_preference('item_price_required', '1');
osc_set_preference('enableField#f_price@items', '1');
osc_set_preference('enableField#images@items', '1');
osc_set_preference('item_required_location', 'city');
osc_set_preference('item_contact_name_required', '1');
$legacy = static fn (): array => array_map(
    'osc_get_preference',
    array('enableField#f_price@items', 'enableField#images@items', 'item_price_required', 'item_required_location', 'item_contact_name_required')
);
$before = $legacy();

harness_section('before init');
// The CLI job worker and cron fire no init, so the form is not declared there.
osc_set_preference('form_listing', '{"v":1,"fields":{"contact_phone":{"mode":"required"},"contact_name":{"mode":"off"},"price":{"mode":"bogus"}}}');
pin('a saved mode answers before the form is declared', array('required', 'off', 'optional'), array(
    ListingForm::mode('contact_phone'), ListingForm::mode('contact_name'), ListingForm::mode('price'),
));
osc_set_preference('form_listing', '');

ListingForm::declare();
$store = new FormSettings();

harness_section('declared');
pin(
    'the listing form has the ten fields in order',
    array('title', 'description', 'price', 'photos', 'location', 'city_area', 'address', 'contact_name', 'contact_email', 'contact_phone'),
    array_keys(FormRegistry::getInstance()->get('listing')['fields'])
);
pin('photos take no placeholder', array('label', 'help'), FormRegistry::getInstance()->field('listing', 'photos')['words']);
ListingForm::declare();
pin('declaring twice is harmless', 1, count(array_filter(array_keys(FormRegistry::getInstance()->all()), static fn ($id) => $id === 'listing')));

harness_section('declaration');
$decl = FormRegistry::getInstance()->get('listing');
$bad  = array();
foreach ($decl['fields'] as $name => $f) {
    $rules = array(
        'name'    => preg_match('/^[a-z0-9_]{1,40}$/', $name) === 1,
        'label'   => $f['label'] !== '',
        'group'   => isset($decl['groups'][$f['group']]),
        'words'   => array_diff($f['words'], FormRegistry::WORDS) === array(),
        'modes'   => $f['modes'] !== array() && array_diff($f['modes'], FormRegistry::MODES) === array(),
        'default' => in_array($f['default'], $f['modes'], true),
        'levels'  => !isset($f['levels']) || $f['levels'] !== array(),
        'min'     => !isset($f['min']) || (is_int($f['min']) && $f['min'] >= 1),
        'width'   => FieldTypeRegistry::width($f['width'], '') !== '',
        'class'   => !isset($f['class']) || Sanitize::classNames($f['class']) === $f['class'],
        'sub'     => !isset($f['sub']) || is_callable($f['sub']),
        'legacy'  => !isset($f['legacy']) || is_callable($f['legacy']),
    );
    if (in_array(false, $rules, true)) {
        $bad[$name] = array_keys($rules, false, true);
    }
}
pin('every declared listing field is well formed', array(), $bad);

harness_section('save');
check('a save succeeds', null === $store->saveRules('listing', 'description', array(), array(
    'en_US' => array('label' => 'About it', 'help' => "Say what it is,\n  and its condition.", 'placeholder' => 'e.g. blue bike'),
    'fr_FR' => array('help' => 'Dites ce que c\'est.'),
)));
pin('words read back', array('label' => 'About it', 'help' => 'Say what it is, and its condition.', 'placeholder' => 'e.g. blue bike'), $store->words('listing', 'description', 'en_US'));
pin('the row is in the same request cache', true, str_contains((string) osc_get_preference('form_listing'), 'About it'));
pin('help falls back to the site language', 'Say what it is, and its condition.', $store->words('listing', 'description', 'es_ES')['help']);
pin('label falls back to the site language too', 'About it', $store->words('listing', 'description', 'fr_FR')['label']);
pin('another locale keeps its own help', "Dites ce que c'est.", $store->words('listing', 'description', 'fr_FR')['help']);

harness_section('clean');
$store->saveRules('listing', 'title', array(), array('en_US' => array(
    'label' => '<script>alert(1)</script>Name',
    'help' => str_repeat('h', 400),
    'placeholder' => str_repeat('é', 150),
)));
$title = $store->words('listing', 'title', 'en_US');
pin('tags are stripped with what they held', 'Name', $title['label']);
$store->saveRules('listing', 'title', array(), array('en_US' => array('label' => '&lt;img src=x onerror=alert(1)&gt;Hi')));
pin('typed entities never turn into a tag', 'Hi', $store->words('listing', 'title', 'en_US')['label']);
$store->saveRules('listing', 'title', array(), array('en_US' => array('label' => 'Tom & Jerry <b>5</b> > 3', 'help' => 'It\'s "fine"')));
pin('plain text is kept as typed, not pre-escaped', array('Tom & Jerry 5 > 3', 'It\'s "fine"'), array($store->words('listing', 'title', 'en_US')['label'], $store->words('listing', 'title', 'en_US')['help']));
pin('help is capped at 300', 300, mb_strlen($title['help']));
pin('placeholder is capped at 100 characters', 100, mb_strlen($title['placeholder']));
$store->saveRules('listing', 'title', array(), array('en_US' => array('label' => str_repeat('l', 150))));
pin('label is capped at 100', 100, mb_strlen($store->words('listing', 'title', 'en_US')['label']));
$store->saveRules('listing', 'photos', array(), array('en_US' => array('label' => 'Pictures', 'placeholder' => 'nope')));
pin('a word the field does not support is dropped', array('Pictures', ''), array($store->words('listing', 'photos', 'en_US')['label'], $store->words('listing', 'photos', 'en_US')['placeholder']));
$store->saveRules('listing', 'price', array(), array('de_DE' => array('help' => 'disabled locale'), 'xx_XX' => array('help' => 'unknown locale')));
pin('locales that are not enabled are dropped', array('', ''), array($store->words('listing', 'price', 'de_DE')['help'], $store->words('listing', 'price', 'xx_XX')['help']));
pin('an undeclared field is refused', 'This field does not exist.', $store->saveRules('listing', 'nope', array(), array('en_US' => array('label' => 'x'))));
pin('an undeclared form is refused', 'This field does not exist.', $store->saveRules('nope', 'title', array(), array('en_US' => array('label' => 'x'))));
pin('other fields survive a later save', 'About it', $store->words('listing', 'description', 'en_US')['label']);
$json = json_decode((string) osc_get_preference('form_listing'), true);
pin('the row is versioned and holds only fields with words', array(1, array('description', 'title', 'photos')), array($json['v'], array_keys($json['fields'])));
$store->saveRules('listing', 'title', array(), array());
pin('saving nothing clears the field', array('', true), array($store->words('listing', 'title', 'en_US')['label'], !isset(json_decode((string) osc_get_preference('form_listing'), true)['fields']['title'])));

harness_section('words on the page');
pin('help in the page language', 'Say what it is, and its condition.', ListingFormPrinter::words('description')['help']);
pin('placeholder in the page language', 'e.g. blue bike', ListingFormPrinter::words('description')['placeholder']);
pin('label override beats the caller default', 'About it', ListingFormPrinter::label('description', 'Text'));
pin('no override: the caller default', 'Text', ListingFormPrinter::label('price', 'Text'));
pin('no override, no default: the declared label', 'Price', ListingFormPrinter::label('price'));
pin('the store label is the override, else the declared one', array('About it', 'Price'), array($store->label('listing', 'description', 'en_US'), $store->label('listing', 'price', 'en_US')));
pin('nothing saved: empty help', '', ListingFormPrinter::words('location')['help']);

harness_section('legacy settings');
pin('saving words leaves the five old settings alone', $before, $legacy());

harness_section('modes');
pin('no mode saved: the old keys (price is Required there), else the declared default', array('required', 'required', 'optional', 'required'), array(
    ListingForm::mode('title'), ListingForm::mode('price'), ListingForm::mode('contact_phone'), ListingForm::mode('contact_email'),
));
pin('an unknown field reads optional', 'optional', ListingForm::mode('nope'));
pin('a valid mode is saved', null, $store->saveRules('listing', 'price', array('mode' => 'required')));
pin('and read back for the listing form', 'required', ListingForm::mode('price'));
$store->saveRules('listing', 'price', array(), array('en_US' => array('help' => 'In rupees')));
pin('saving words keeps the mode', array('required', 'In rupees'), array($store->mode('listing', 'price'), $store->words('listing', 'price', 'en_US')['help']));
$store->saveRules('listing', 'price', array('mode' => 'off'));
pin('saving a mode keeps the words', 'In rupees', $store->words('listing', 'price', 'en_US')['help']);
$store->saveRules('listing', 'contact_phone', array(), array());
pin('clearing words never drops a rule', 'off', $store->mode('listing', 'price'));

harness_section('the location level');
osc_set_preference('form_listing', '');
pin('Required with no level saved asks for the city, and so does the old key', array(null, 'city', 'city'), array(
    $store->saveRules('listing', 'location', array('mode' => 'required')),
    $store->rules('listing', 'location')['level'],
    osc_item_required_location(),
));
$store->saveRules('listing', 'location', array('mode' => 'optional'));
$store->saveRules('listing', 'price', array('mode' => 'off'));

harness_section('refusals');
$row = (string) osc_get_preference('form_listing');
foreach (array(
    'Off on title'            => array('title', array('mode' => 'off')),
    'Optional on description' => array('description', array('mode' => 'optional')),
    'Off on e-mail'           => array('contact_email', array('mode' => 'off')),
    'Optional on e-mail'      => array('contact_email', array('mode' => 'optional')),
    'Off on location'         => array('location', array('mode' => 'off')),
    'a mode that is no mode'  => array('price', array('mode' => 'hidden')),
    'a bad level'             => array('location', array('level' => 'street')),
    'a level on price'        => array('price', array('level' => 'city')),
    'min below 1'             => array('photos', array('min' => 0)),
    'min above 100'           => array('photos', array('min' => 101)),
    'min that is not a number' => array('photos', array('min' => 'many')),
    'a min on location'       => array('location', array('min' => 2)),
    'an undeclared field'     => array('nope', array('mode' => 'off')),
) as $label => [$field, $rules]) {
    check($label . ' is refused', $store->saveRules('listing', $field, $rules) !== null);
}
pin('a refusal saves nothing', $row, (string) osc_get_preference('form_listing'));
pin('a good mode with a bad level saves nothing', array(true, $row), array(
    $store->saveRules('listing', 'location', array('mode' => 'required', 'level' => 'street')) !== null,
    (string) osc_get_preference('form_listing'),
));
pin('level and min are kept', array(null, null, 'region', 4), array(
    $store->saveRules('listing', 'location', array('mode' => 'required', 'level' => 'region')),
    $store->saveRules('listing', 'photos', array('mode' => 'required', 'min' => '4')),
    $store->rules('listing', 'location')['level'],
    $store->rules('listing', 'photos')['min'],
));

harness_section('order');
$declared = array('title', 'description', 'price', 'photos', 'location', 'city_area', 'address', 'contact_name', 'contact_email', 'contact_phone');
osc_set_preference('form_listing', '');
pin('no saved order is the declared order', $declared, $store->order('listing'));
pin('saving a good order reads back', array(null, array('description', 'title', 'photos', 'price', 'location', 'city_area', 'address', 'contact_phone', 'contact_name', 'contact_email')), array(
    $store->saveOrder('listing', array('description', 'title', 'photos', 'price', 'location', 'city_area', 'address', 'contact_phone', 'contact_name', 'contact_email')),
    $store->order('listing'),
));
osc_set_preference('form_listing', '{"v":1,"order":["gone","price","title"]}');
pin('a stale name is dropped and a missing one goes last', array('price', 'title', 'description', 'photos', 'location', 'city_area', 'address', 'contact_name', 'contact_email', 'contact_phone'), $store->order('listing'));
osc_set_preference('form_listing', '{"v":1,"order":["contact_phone","title","location","price","contact_name"]}');
pin('a saved order that mixes groups is read group by group, each in its saved order', array(
    'general'  => array('title', 'price', 'description', 'photos'),
    'location' => array('location', 'city_area', 'address'),
    'contact'  => array('contact_phone', 'contact_name', 'contact_email'),
), $store->orderByGroup('listing'));
$row = (string) osc_get_preference('form_listing');
foreach (array(
    'a missing name'    => array_slice($declared, 1),
    'an unknown name'   => array_merge(array_slice($declared, 1), array('nope')),
    'a repeated name'   => array_merge(array_slice($declared, 1), array('price')),
    'a name swapped for another of its group' => array('title', 'title', 'price', 'photos', 'location', 'city_area', 'address', 'contact_name', 'contact_email', 'contact_phone'),
    'nothing'           => array(),
    'a move across groups' => array('location', 'description', 'price', 'photos', 'title', 'city_area', 'address', 'contact_name', 'contact_email', 'contact_phone'),
) as $label => $names) {
    check($label . ' is refused', $store->saveOrder('listing', $names) !== null);
}
pin('a refused order saves nothing', $row, (string) osc_get_preference('form_listing'));

osc_set_preference('form_listing', '');
/** The layout as one line: each group's names, groups parted by |. */
$layout = static fn (): string => implode(' | ', array_map(static fn (array $names): string => implode(',', $names), $store->layout('listing')));
$place  = array('location', 'city_area', 'address');
$who    = array('contact_name', 'contact_email', 'contact_phone');
pin('own fields come after Description until they are moved', 'title,description,own_fields,price,photos | location,city_area,address | contact_name,contact_email,contact_phone', $layout());
$store->saveOrder('listing', array('description', 'title', 'price', 'photos', ...$place, ...$who));
pin('an order saved before own fields could move keeps them after Description', 'description,own_fields,title,price,photos | location,city_area,address | contact_name,contact_email,contact_phone', $layout());
pin('whole groups can change places, and own fields can sit in any of them', array(null, 'contact_name,own_fields,contact_email,contact_phone | location,city_area,address | title,description,price,photos'), array(
    $store->saveOrder('listing', array('contact_name', 'own_fields', 'contact_email', 'contact_phone', ...$place, 'title', 'description', 'price', 'photos')), $layout(),
));
pin('the plain field order follows the groups and leaves own fields out', array('contact_name', 'contact_email', 'contact_phone', 'location', 'city_area', 'address', 'title', 'description', 'price', 'photos'), $store->order('listing'));
$store->saveOrder('listing', array('own_fields', 'title', 'description', 'price', 'photos', ...$place, ...$who));
pin('own fields can come first', 'own_fields,title,description,price,photos | location,city_area,address | contact_name,contact_email,contact_phone', $layout());
$store->saveOrder('listing', array('title', 'description', 'price', 'photos', ...$place, ...$who, ...array('own_fields')));
pin('and last', 'title,description,price,photos | location,city_area,address | contact_name,contact_email,contact_phone,own_fields', $layout());
$row = (string) osc_get_preference('form_listing');
pin('own fields twice, or a group in two pieces, is refused and saves nothing', array(true, true, $row), array(
    $store->saveOrder('listing', array('own_fields', 'title', 'description', 'own_fields', 'price', 'photos', ...$place, ...$who)) !== null,
    $store->saveOrder('listing', array('title', 'description', ...$place, 'price', 'photos', ...$who)) !== null,
    (string) osc_get_preference('form_listing'),
));
\mindstellar\form\FormRegistry::getInstance()->register('noslot', array('title' => 'No slot', 'groups' => array('main' => 'Main'), 'fields' => array(array('name' => 'nick', 'label' => 'Nick', 'group' => 'main', 'modes' => array('required'), 'default' => 'required'))));
pin('a form with no place for own fields refuses an empty name', array(true, null), array($store->saveOrder('noslot', array('nick', '')) !== null, $store->saveOrder('noslot', array('nick'))));
osc_set_preference('form_listing', '{"v":1,"order":["title","own_fields"],"groups":["gone",7,"contact"]}');
pin('a stale group is dropped and a missing one goes last', array('contact', 'general', 'location'), array_keys($store->layout('listing')));
$store->saveRules('listing', 'price', array('mode' => 'off'), array('en_US' => array('label' => 'Cost')));
$store->saveOrder('listing', array('description', 'title', 'price', 'photos', 'location', 'city_area', 'address', 'contact_name', 'contact_email', 'contact_phone'));
pin('saving the order keeps words, modes and the old keys', array('Cost', 'off', '0'), array($store->label('listing', 'price', 'en_US'), $store->mode('listing', 'price'), osc_get_preference('enableField#f_price@items')));
$store->saveRules('listing', 'price', array('mode' => 'optional'));
pin('saving words or a mode keeps the order', array('description', 'title'), array_slice($store->order('listing'), 0, 2));
osc_set_preference('form_listing', '');

harness_section('width and class');
osc_set_preference('form_listing', '');
$store->saveRules('listing', 'title', array('mode' => 'required'), array('en_US' => array('label' => 'Headline')));
pin('declared width and no class by default', array('full', 'half', ''), array($store->rules('listing', 'title')['width'], $store->rules('listing', 'price')['width'], $store->rules('listing', 'price')['class']));
pin('a saved width overrides', null, $store->saveRules('listing', 'price', array('width' => 'full')));
pin('and reads back', 'full', $store->rules('listing', 'price')['width']);
$store->saveRules('listing', 'price', array('width' => ''));
pin('empty goes back to the declared width', array('half', false), array($store->rules('listing', 'price')['width'], str_contains((string) osc_get_preference('form_listing'), '"width"')));
$before = (string) osc_get_preference('form_listing');
pin('a bad width is refused and saves nothing', array(true, $before), array($store->saveRules('listing', 'price', array('width' => 'wide', 'mode' => 'required')) !== null, (string) osc_get_preference('form_listing')));
$store->saveRules('listing', 'price', array('class' => 'big "x" onclick=y <b>'));
pin('a class is cleaned on save', array('big', false), array($store->rules('listing', 'price')['class'], str_contains((string) osc_get_preference('form_listing'), 'onclick')));
$store->saveRules('listing', 'price', array('class' => ''));
pin('empty clears the class', '', $store->rules('listing', 'price')['class']);
$store->saveRules('listing', 'price', array('mode' => 'required', 'width' => 'full', 'class' => 'k'));
$store->saveOrder('listing', array('description', 'title', 'price', 'photos', 'location', 'city_area', 'address', 'contact_name', 'contact_email', 'contact_phone'));
pin('saving the width keeps words, mode, order and the old keys', array('Headline', 'required', 'description', '1'), array($store->label('listing', 'title', 'en_US'), $store->mode('listing', 'price'), $store->order('listing')[0], osc_get_preference('item_price_required')));
osc_set_preference('form_listing', '');

exit(harness_result());
