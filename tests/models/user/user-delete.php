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
 * Deleting an account: a GET only draws the confirm form, even with an id and secret in the
 * address; the POST checks the CSRF token first, then the current password, and only then
 * deletes. The link themes print carries no id or secret.
 *
 * Usage:  php tests/models/user/user-delete.php      (standalone, own scratch database)
 *         php tests/run-models.php user-delete  (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

// A controller redirect exits once an earlier file swapped the shared session or defined IS_AJAX.
if (api_admin_isolated(__FILE__)) {
    return;
}

$admin = scratchdb_session('osc_models_user_delete');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
WebThemes::init();

$uma  = seed_user($admin, 'uma', 'uma@example.test');
$hash = $admin->real_escape_string(osc_hash_password('right-password'));
$admin->query("UPDATE {$p}t_user SET s_password = '$hash', s_secret = 'the-secret' WHERE pk_i_id = $uma");
$exists = static fn (): bool => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_user WHERE pk_i_id = $uma")->fetch_row()[0] === 1;
$row    = static fn (): array => $admin->query("SELECT * FROM {$p}t_user WHERE pk_i_id = $uma")->fetch_assoc();

Preference::getInstance()->set('enabled_users', '1');
$_SERVER['REMOTE_ADDR'] = '203.0.113.79';
test_sign_in_user($row());

/** One request to the account page as Uma: what came of it, and whether her row is still there. */
$send = static function (string $method, string $action, array $fields = array(), ?bool $token = null) use ($exists): array {
    $get  = array('page' => 'user', 'action' => $action) + ($method === 'GET' ? $fields : array());
    $sent = test_public_request(static fn () => (new class () extends CWebUser {
        use StopsAtRedirect;
    })->doModel(), $get, $method === 'POST' ? $fields : null, $token === null ? 'none' : ($token ? 'good' : 'bad'));

    return $sent + array('kept' => $exists());
};

harness_section('GET does not delete');

$get = $send('GET', 'delete', array('id' => (string) $uma, 'secret' => 'the-secret'));
check('GET delete with an id and secret keeps the account', $get['kept'] && $get['redirect'] === '');
check('...and draws the confirm form that posts delete_post', str_contains($get['html'], 'name="action" value="delete_post"')
    && str_contains($get['html'], 'name="password"'), substr($get['html'], 0, 300));

harness_section('POST delete_post');

$csrf    = 'error:' . _m('Invalid CSRF token.');
$refused = 'error:' . _m("Current password doesn't match");
$r = $send('POST', 'delete_post', array('password' => 'right-password'), false);
pin('without a good token it is refused, even with the right password', array(array($csrf), true), array($r['messages'], $r['kept']));
$r = $send('POST', 'delete_post', array('password' => 'wrong'), false);
pin('with a bad token and a wrong password the token is the refusal', array(array($csrf), true), array($r['messages'], $r['kept']));
$r = $send('POST', 'delete_post', array('password' => 'wrong'), true);
pin('a wrong password is refused and keeps the account', array(array($refused), true, osc_user_delete_url()), array($r['messages'], $r['kept'], $r['redirect']));
$r = $send('POST', 'delete_post', array(), true);
pin('no password is refused too', array(array('warning:' . _m('Password cannot be blank')), true), array($r['messages'], $r['kept']));
$r = $send('POST', 'delete_post', array('password' => 'right-password'), true);
pin('the right password with the token deletes the account', false, $r['kept']);

harness_section('the link and the route');

test_sign_in_user(array('pk_i_id' => (string) $uma));
$url = osc_user_delete_url();
pin('osc_user_delete_url() is the user_delete route', osc_core_url('user_delete'), $url);
check('...with no id or secret in it', !str_contains($url, 'secret') && !str_contains($url, 'id='), $url);
$route = \mindstellar\routing\CoreRoutes::all()['user_delete'] ?? array();
check('the route exists', $route !== array());
pin('the route points at the GET confirm action', 'delete', $route['to']['action'] ?? null);
pin('the route carries no parameters at all', array(), $route['params'] ?? array());
test_sign_in_user(null);
pin('a visitor gets no delete link', '', osc_user_delete_url());

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
