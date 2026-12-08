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
 * One Pages or Appearance request of a signed-in admin that carries no CSRF token, in its own process
 * because the real check ends the request. Prints what the page answered.
 *
 * Usage:  php tests/lib/page-blocks-refused-child.php <scratch db> <admin id> <pages|appearance> <action> [<page or widget id>]
 */

define('OC_ADMIN', true);
require_once __DIR__ . '/boot.php';
require_once __DIR__ . '/scratchdb.php';
require_once __DIR__ . '/stops-at-redirect.php';

[, $database, $adminId, $screen, $action] = $argv;
scratchdb_bootstrap($database)->select_db($database);
osc_set_preference('version', OSCLASS_VERSION);
test_sign_in_admin((int) $adminId);

$_GET  = array('page' => $screen, 'action' => $action, 'id' => $argv[5] ?? '');
$_POST = array('locations' => array());
Params::init();
(new ($screen === 'pages' ? CAdminPages::class : CAdminAppearance::class)())->doModel();

/* file end: ./tests/lib/page-blocks-refused-child.php */
