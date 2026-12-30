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
 * ?page=ajax&action=runhook: a visitor fires a plugin's public hook, never its admin one.
 *
 * DB-free.  Usage: php tests/public-ajax-hooks.php
 */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_NOTICE);

define('ABS_PATH', dirname(__DIR__) . '/');
define('OSC_DEBUG', false);

require ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/lib/harness.php';

function osc_run_hook($hook, ...$args)
{
    $GLOBALS['fired'][] = $hook;
}
function osc_is_admin_user_logged_in()
{
    return $GLOBALS['admin'];
}
require_once __DIR__ . '/lib/stubs.php';

// The constructor needs a full request, so only the action runs.
$page = (new ReflectionClass(CWebAjax::class))->newInstanceWithoutConstructor();
$run  = new ReflectionMethod(CWebAjax::class, 'runHook');
if (PHP_VERSION_ID < 80100) {
    $run->setAccessible(true);
}
$ask  = static function (string $hook, bool $admin = false) use ($page, $run): array {
    $GLOBALS['fired'] = array();
    $GLOBALS['admin'] = $admin;
    $_GET = $_REQUEST = array('hook' => $hook);
    Params::init();
    ob_start();
    $run->invoke($page);
    ob_end_clean();

    return $GLOBALS['fired'];
};

pin('a visitor fires a public hook', array('ajax_ping'), $ask('ping'));
pin('a visitor cannot fire an admin hook', array(), $ask('admin_ping'));
pin('nor in capitals', array(), $ask('ADMIN_ping'));
pin('an admin can', array('ajax_admin_ping'), $ask('admin_ping', true));

define('OSC_ADMIN_IP_ALLOW', '203.0.113.7');
$_SERVER['REMOTE_ADDR'] = '198.51.100.1';
pin('not from an address outside the admin allow list', array(), $ask('admin_ping', true));
pin('...where a public hook still runs', array('ajax_ping'), $ask('ping', true));
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
pin('from a listed address it runs', array('ajax_admin_ping'), $ask('admin_ping', true));

exit(harness_result());
