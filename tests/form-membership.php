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
 * Which forms hold a field: the lookups behind the "Also in ..." line and the Add field menu.
 *
 * Usage:  php tests/form-membership.php
 */

declare(strict_types=1);

define('ABS_PATH', dirname(__DIR__) . '/');

require_once ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/lib/harness.php';

use mindstellar\form\builder\FormMembership;

$forms = array(
    array('pk_i_id' => 10, 's_name' => 'Vehicles', 'field_ids' => array(1, '2')),
    array('pk_i_id' => 11, 's_name' => 'Boats', 'field_ids' => array(1)),
    array('pk_i_id' => 12, 's_name' => 'Empty', 'field_ids' => array()),
);
$m = new FormMembership($forms);

harness_section('forms of a field');
pin('a shared field is in both forms, in screen order', array(10, 11), $m->formsOf(1));
pin('a field in one form', array(10), $m->formsOf(2));
pin('a field in no form', array(), $m->formsOf(3));
pin('form names by id', array(10 => 'Vehicles', 11 => 'Boats', 12 => 'Empty'), $m->names());
pin('names of the forms holding a field', array('Vehicles', 'Boats'), $m->namesOf(1));
pin('names leave out the form being shown', array('Boats'), $m->namesOf(1, 10));
pin('a field in only the form being shown has none', array(), $m->namesOf(2, 10));

exit(harness_result());
