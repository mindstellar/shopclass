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
 * Declaring a built-in form: a bad id and a duplicate form are refused, a good spec is kept
 * with its defaults filled in. DB-free.
 *
 * Usage:  php tests/unit/form/form-registry.php
 */

if (!defined('ABS_PATH')) {
    define('ABS_PATH', dirname(__DIR__, 3) . DIRECTORY_SEPARATOR);
}

require_once __DIR__ . '/../../lib/harness.php';
require_once ABS_PATH . 'oc-includes/classes/core/base/Registry.php';
require_once ABS_PATH . 'oc-includes/classes/core/form/FormRegistry.php';
require_once ABS_PATH . 'oc-includes/classes/listing/fields/FieldTypeRegistry.php';

use mindstellar\form\FormRegistry;

$registry = FormRegistry::getInstance();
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
check('a bad form id', $refused('Bad Id', $spec(array(array('name' => 'a', 'label' => 'A')))));
pin('nothing refused was kept', null, $registry->get('Bad Id'));

harness_section('kept');
$registry->register('ok', $spec(array(
    array('name' => 'title', 'label' => 'Title', 'words' => array('label', 'help'), 'modes' => array('required'), 'default' => 'required'),
    array('name' => 'price', 'label' => 'Price'),
)));
pin('the form is kept', 'Basics', $registry->get('ok')['title'] ?? null);
pin('a field is found by name', 'Title', $registry->field('ok', 'title')['label'] ?? null);
pin('its default mode is kept', 'required', $registry->field('ok', 'title')['default']);
pin('a field with no words gets none', array(), $registry->field('ok', 'price')['words']);
pin('no width declared means full', 'full', $registry->field('ok', 'price')['width']);
$registry->register('wide', $spec(array(array('name' => 'a', 'label' => 'A', 'width' => 'half', 'class' => 'one two'))));
pin('a declared width and class are kept', array('half', 'one two'), array($registry->field('wide', 'a')['width'], $registry->field('wide', 'a')['class']));
pin('an undeclared field is null', null, $registry->field('ok', 'nope'));
pin('an undeclared form is null', null, $registry->field('nope', 'title'));
check('the same form twice is refused', $refused('ok', $spec(array(array('name' => 'a', 'label' => 'A')))));

exit(harness_result());
