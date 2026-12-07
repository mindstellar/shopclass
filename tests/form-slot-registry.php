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
 * What a form slot declaration must contain: a bad id, a duplicate slot or field, an
 * unknown word and a callable that is not callable are all refused; a good spec is kept
 * as declared. DB-free.
 *
 * Usage:  php tests/form-slot-registry.php
 */

if (!defined('ABS_PATH')) {
    define('ABS_PATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);
}

require_once __DIR__ . '/lib/harness.php';
require_once ABS_PATH . 'oc-includes/classes/core/base/Registry.php';
require_once ABS_PATH . 'oc-includes/classes/core/form/slot/FormSlotRegistry.php';
require_once ABS_PATH . 'oc-includes/classes/core/utility/Sanitize.php';
require_once ABS_PATH . 'oc-includes/classes/listing/fields/FieldTypeRegistry.php';

use mindstellar\form\slot\FormSlotRegistry;

$registry = FormSlotRegistry::getInstance();
$spec     = static fn (array $fields): array => array(
    'title'  => 'Basics',
    'groups' => array('main' => 'Main'),
    'fields' => array_map(static fn (array $f): array => $f + array('group' => 'main', 'modes' => array('required', 'optional'), 'default' => 'optional'), $fields),
);
$refused  = static function (string $id, array $spec) use ($registry): bool {
    try {
        $registry->register($id, $spec);
    } catch (InvalidArgumentException) {
        return true;
    }

    return false;
};

harness_section('refused');
check('a bad slot id', $refused('Bad Id', $spec(array(array('name' => 'a', 'label' => 'A')))));
check('no title', $refused('s1', array('fields' => array(array('name' => 'a', 'label' => 'A')))));
check('no fields', $refused('s2', $spec(array())));
check('a bad field name', $refused('s3', $spec(array(array('name' => 'A b', 'label' => 'A')))));
check('a field without a label', $refused('s4', $spec(array(array('name' => 'a')))));
check('a duplicate field', $refused('s5', $spec(array(array('name' => 'a', 'label' => 'A'), array('name' => 'a', 'label' => 'B')))));
check('an unknown word', $refused('s6', $spec(array(array('name' => 'a', 'label' => 'A', 'words' => array('label', 'colour'))))));
check('a legacy that is not callable', $refused('s7', $spec(array(array('name' => 'a', 'label' => 'A', 'legacy' => 'no_such_function_here')))));
check('no modes', $refused('s9', $spec(array(array('name' => 'a', 'label' => 'A', 'modes' => array())))));
check('an unknown mode', $refused('s10', $spec(array(array('name' => 'a', 'label' => 'A', 'modes' => array('required', 'hidden'))))));
check('a default outside the modes', $refused('s11', $spec(array(array('name' => 'a', 'label' => 'A', 'modes' => array('required'), 'default' => 'off')))));
check('empty levels', $refused('s12', $spec(array(array('name' => 'a', 'label' => 'A', 'levels' => array())))));
check('a min below 1', $refused('s13', $spec(array(array('name' => 'a', 'label' => 'A', 'min' => 0)))));
check('a field with no group', $refused('s14', $spec(array(array('name' => 'a', 'label' => 'A', 'group' => null)))));
check('a field in an undeclared group', $refused('s15', $spec(array(array('name' => 'a', 'label' => 'A', 'group' => 'side')))));
check('a sub that is not callable', $refused('s8', $spec(array(array('name' => 'a', 'label' => 'A', 'sub' => 5)))));
check('a bad width', $refused('s16', $spec(array(array('name' => 'a', 'label' => 'A', 'width' => 'wide')))));
check('a class that is not clean', $refused('s17', $spec(array(array('name' => 'a', 'label' => 'A', 'class' => 'big "x" onclick=y')))));
pin('nothing refused was kept', null, $registry->get('s5'));

harness_section('kept');
$registry->register('ok', $spec(array(
    array('name' => 'title', 'label' => 'Title', 'words' => array('label', 'help'), 'modes' => array('required'), 'default' => 'required'),
    array('name' => 'price', 'label' => 'Price'),
)));
pin('the slot is kept', 'Basics', $registry->get('ok')['title'] ?? null);
pin('a field is found by name', 'Title', $registry->field('ok', 'title')['label'] ?? null);
pin('its default mode is kept', 'required', $registry->field('ok', 'title')['default']);
pin('a field with no words gets none', array(), $registry->field('ok', 'price')['words']);
pin('no width declared means full', 'full', $registry->field('ok', 'price')['width']);
$registry->register('wide', $spec(array(array('name' => 'a', 'label' => 'A', 'width' => 'half', 'class' => 'one two'))));
pin('a declared width and class are kept', array('half', 'one two'), array($registry->field('wide', 'a')['width'], $registry->field('wide', 'a')['class']));
pin('an undeclared field is null', null, $registry->field('ok', 'nope'));
pin('an undeclared slot is null', null, $registry->field('nope', 'title'));
check('the same slot twice is refused', $refused('ok', $spec(array(array('name' => 'a', 'label' => 'A')))));

exit(harness_result());
