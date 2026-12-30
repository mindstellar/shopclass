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
$action = new ReflectionProperty(CWebAjax::class, 'action');
if (PHP_VERSION_ID < 80100) {
    $action->setAccessible(true);
}
$action->setValue($page, 'runhook');
$run  = new ReflectionMethod(CWebAjax::class, 'doModel');
$ask  = static function (string $hook, bool $admin = false) use ($page, $run): array {
    $GLOBALS['fired'] = array();
    $GLOBALS['admin'] = $admin;
    $_GET = $_REQUEST = array('hook' => $hook);
    Params::init();
    ob_start();
    $run->invoke($page);
    ob_end_clean();

    return array_values(array_diff($GLOBALS['fired'], array('init_ajax')));
};

pin('a visitor fires a public hook', array('ajax_ping'), $ask('ping'));
pin('a visitor cannot fire an admin hook', array(), $ask('admin_ping'));
pin('nor in capitals', array(), $ask('ADMIN_ping'));
pin('an admin can', array('ajax_admin_ping'), $ask('admin_ping', true));

exit(harness_result());
