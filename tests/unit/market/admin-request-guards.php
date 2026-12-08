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
 * The plugins screen escapes the error value it puts in the install-error frame, and the
 * error_plugin and status_alerts actions refuse a request without a CSRF token. The view is
 * rendered and the controllers are driven; nothing here reads source text.
 *
 * DB-free.  Usage: php tests/unit/market/admin-request-guards.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

// The toolbar counts comments in the database.
osc_remove_hook('init_admin', '_osc_admin_toolbar_init');
test_sign_in_admin(1);

$token = test_csrf_fields();
$plugins = static fn (): CAdminPlugins => new class () extends CAdminPlugins {
    use StopsAtRedirect;
};
$users = static fn (): CAdminUsers => new class () extends CAdminUsers {
    use StopsAtRedirect;
};

/** Run one admin request; returns what test_request() does. */
$drive = static function (callable $controller, array $query): array {
    $_GET = $query;
    Params::init();

    return test_request(static fn () => $controller()->doModel());
};
$home    = 'http://localhost/oc-admin/index.php';
$refused = array('html' => '', 'redirect' => $home, 'messages' => array('error:Probable invalid request.'));

mkdir(osc_plugins_path() . 'demo');
file_put_contents(osc_plugins_path() . 'demo/README.md', 'not code');

harness_section('plugin install error frame');
// Only the view: the controller also reads the market catalogue.
$_GET = array('page' => 'plugins', 'error' => 'demo/x.php" onload="alert(1)');
Params::init();
View::getInstance()->_exportVariableToView('bulk_options', array());
$page = test_request(static fn () => osc_current_admin_theme_path('plugins/index.php'))['html'];
check('the frame is drawn', strpos($page, 'action=error_plugin') !== false);
check('the error value is encoded into the address', strpos($page, 'plugin=demo%2Fx.php') !== false);
check('...and cannot close the attribute', strpos($page, 'onload="alert') === false);
check('the frame address carries the CSRF token', strpos($page, 'action=error_plugin&amp;' . osc_csrf_token_url() . '&amp;plugin=') !== false);

harness_section('error_plugin');
$query = array('page' => 'plugins', 'action' => 'error_plugin');
pin('without a token it is refused', $refused, $drive($plugins, $query + array('plugin' => 'demo/index.php')));
$done = $drive($plugins, $query + $token + array('plugin' => 'demo/README.md'));
pin('with a token, a non-.php file is refused', $home . '?page=plugins', $done['redirect']);
pin('...with a message', array('error:Invalid plugin file'), $done['messages']);
pin('a path out of the plugins folder is refused', $home . '?page=plugins', $drive($plugins, $query + $token + array('plugin' => '../../index.php'))['redirect']);

harness_section('status_alerts');
$query = array('page' => 'users', 'action' => 'status_alerts', 'status' => '1');
pin('without a token it is refused', $refused, $drive($users, $query + array('alert_id' => array('1'))));
$done = $drive($users, $query + $token + array('alert_id' => '1'));
pin('with a token it goes on to read the request', $home . '?page=users&action=alerts', $done['redirect']);
pin('...and refuses an id that is not a list', array("error:Alert id isn't in the correct format"), $done['messages']);

harness_section('who may ask');
test_sign_in_admin(2, moderator: true);
$done = $drive($plugins, array('page' => 'plugins'));
pin('a moderator is sent away from the plugins', array('http://localhost/oc-admin/', array("error:You don't have enough permissions")), array($done['redirect'], $done['messages']));
test_sign_in_admin(0);
pin('a visitor is sent to the login page', $home . '?page=login', $drive($users, $query)['redirect']);

exit(harness_result());
