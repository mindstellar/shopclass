<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The names of the custom field types: core's are translated when shown, a plugin's are left as given.
 *
 * Usage:  php tests/unit/form/field-type-label.php
 */

declare(strict_types=1);

define('ABS_PATH', dirname(__DIR__, 3) . '/');

require_once ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../lib/harness.php';

/** The translation, or the text itself while no language is loaded. */
function __($text)
{
    return ($GLOBALS['loaded'] ?? false) ? 'fr:' . $text : $text;
}

require_once ABS_PATH . 'oc-includes/osclass/helpers/hFields.php';

use mindstellar\fields\FieldTypeRegistry;

$GLOBALS['loaded'] = true;

harness_section('names');
$plain = array_filter(array_keys(osc_field_types()), static fn (string $id): bool => !str_starts_with(FieldTypeRegistry::label($id), 'fr:'));
pin('every core type is translated, though it registers before a language loads', array(), $plain);
pin('a core type shows its own name', 'fr:Radio buttons', FieldTypeRegistry::label('RADIO'));
osc_register_field_type('acme.swatch', array('label' => 'Swatch'));
pin('a plugin type keeps the name it gave', 'Swatch', FieldTypeRegistry::label('acme.swatch'));
pin('a type that is not registered shows its id', 'gone.type', FieldTypeRegistry::label('gone.type'));

exit(harness_result());
