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
 * Router for PHP's built-in server: starts a PHP session (do=session) or writes the sign-in cookie
 * container (do=container), so a test can read the Set-Cookie lines that go out.
 */

require_once __DIR__ . '/boot.php';

ini_set('session.save_path', sys_get_temp_dir());

if (($_GET['do'] ?? '') === 'session') {
    Session::getInstance()->session_start();
    Session::getInstance()->_set('userId', 10);
}
if (($_GET['do'] ?? '') === 'container') {
    $jar = Cookie::getInstance();
    $jar->push('oc_userId', '10');
    $jar->push('oc_userSecret', 'signed');
    $jar->set();
}
