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
 * Which forms hold a field: the lookup behind the "Also in ..." line, the Add field menu and All fields.
 *
 * Usage:  php tests/unit/form/form-membership.php
 */

declare(strict_types=1);

define('ABS_PATH', dirname(__DIR__, 3) . '/');
define('OC_ADMIN', true);

require_once ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once ABS_PATH . 'oc-admin/themes/modern/fields/parts.php';

$byField = cfields_forms_by_field(array(
    array('pk_i_id' => 10, 's_name' => 'Vehicles', 'field_ids' => array(1, '2')),
    array('pk_i_id' => '11', 's_name' => 'Boats', 'field_ids' => array(1)),
    array('pk_i_id' => 12, 's_name' => 'Empty', 'field_ids' => array()),
));

harness_section('forms of a field');
pin('a shared field is in both forms, in screen order', array(10 => 'Vehicles', 11 => 'Boats'), $byField[1]);
pin('a field in one form', array(10 => 'Vehicles'), $byField[2]);
pin('a field in no form is left out', array(1, 2), array_keys($byField));

exit(harness_result());
