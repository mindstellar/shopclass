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
 * Field types carry a default form width: full or half.
 *
 * Usage:  php tests/unit/form/field-type-width.php
 */

if (!defined('ABS_PATH')) {
    define('ABS_PATH', dirname(__DIR__, 3) . DIRECTORY_SEPARATOR);
}

require_once dirname(__DIR__, 3) . '/oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hFields.php';

use mindstellar\fields\FieldTypeRegistry;

$registry = FieldTypeRegistry::getInstance();

$expected = array(
    'TEXT' => 'half', 'NUMBER' => 'half', 'DATE' => 'half', 'DROPDOWN' => 'half', 'RADIO' => 'half',
    'CHECKBOX' => 'half', 'EMAIL' => 'half', 'PHONE' => 'half', 'AUTOCOMPLETE' => 'half',
    'TEXTAREA' => 'full', 'URL' => 'full', 'DATEINTERVAL' => 'full',
);
foreach ($expected as $id => $width) {
    pin($id . ' is ' . $width, $width, $registry->get($id)['width'] ?? null);
}

$registry->register('test.plain', array('label' => 'Plain'));
pin('no width means full', 'full', $registry->get('test.plain')['width']);

$registry->register('test.half', array('label' => 'Half', 'width' => 'half'));
pin('a declared half is kept', 'half', $registry->get('test.half')['width']);

$registry->register('test.wide', array('label' => 'Wide', 'width' => 'wide'));
pin('an unknown width falls back to full', 'full', $registry->get('test.wide')['width']);

exit(harness_result());
