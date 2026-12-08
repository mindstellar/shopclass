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
 * The sidebar prints no notice dot beside a section or a sub-item; the bell carries every notice.
 *
 * Usage: php tests/unit/admin/admin-menu-marks.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

$tools = ['Tools', 'http://localhost/oc-admin/?page=tools', 'tools', 'administrator', 'bi bi-wrench', 'sub' => [
    ['Backup', 'http://localhost/oc-admin/?page=tools&action=backup', 'tools_backup', 'administrator'],
    ['Maintenance', 'http://localhost/oc-admin/?page=tools&action=maintenance', 'tools_maintenance', 'administrator'],
]];
$users = ['Users', 'http://localhost/oc-admin/?page=users', 'users', 'moderator', 'bi bi-people'];

test_sign_in_admin(1);
$menu = new AdminMenu();
$call = new ReflectionMethod($menu, 'renderMenu');
$html = $call->invoke($menu, 'tools', $tools, '', '') . $call->invoke($menu, 'users', $users, '', '');

harness_section('no sidebar dot');
check('the menu renders its rows', strpos($html, 'Backup') !== false && strpos($html, 'Users') !== false);
check('no notice dot is printed', strpos($html, 'osc-dot') === false && strpos($html, 'data-osc-mark') === false);

exit(harness_result());
