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
 * Form::roleBadges(): no badges for no roles, one per label in order, labels escaped.
 *
 * Usage:  php tests/unit/admin/role-badges.php
 */

declare(strict_types=1);

use mindstellar\admin\ui\Form;

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

harness_section('role badges');
check('an empty list prints nothing', Form::roleBadges(array()) === '');

$two = Form::roleBadges(array('Teacher', 'Employer'));
check(
    'two labels give two badges in order',
    $two === '<span class="osc-role-badges"><span class="osc-role-badge">Teacher</span>'
        . '<span class="osc-role-badge">Employer</span></span>',
    $two
);

$hostile = Form::roleBadges(array('<script>alert(1)</script>'));
check('a label with markup is escaped', !str_contains($hostile, '<script>') && str_contains($hostile, '&lt;script&gt;'), $hostile);

exit(harness_result());
