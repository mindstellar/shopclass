<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * ?page=ajax&action=runhook: a visitor fires a plugin's public hook, never its admin one.
 *
 * DB-free.  Usage: php tests/unit/admin/public-ajax-hooks.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

$fired = array();
foreach (array('ajax_ping', 'ajax_admin_ping', 'ajax_ADMIN_ping') as $hook) {
    osc_add_hook($hook, static function () use ($hook, &$fired): void {
        $fired[] = $hook;
    });
}
// The constructor needs a full request, so only the action runs.
$page = (new ReflectionClass(CWebAjax::class))->newInstanceWithoutConstructor();
$run  = new ReflectionMethod(CWebAjax::class, 'runHook');
$ask  = static function (string $hook, bool $admin = false) use (&$fired, $page, $run): array {
    $fired = array();
    $_GET  = array('hook' => $hook);
    Params::init();
    test_sign_in_admin($admin ? 1 : 0);
    ob_start();
    $run->invoke($page);
    ob_end_clean();

    return $fired;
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
