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
 * A cookie never authenticates an API call: WebIdentity::forget() and where the front controller runs it.
 * Usage: php tests/unit/api/api-web-identity.php
 */

define('WEB_PATH', 'http://example.test/');

// A stored session from an older login carries an identity. It is started before any output,
// as a web request would, so the session can really be active.
$sessionDir = sys_get_temp_dir() . '/api-web-identity-' . getmypid();
@mkdir($sessionDir, 0700);
ini_set('session.save_path', $sessionDir);
ini_set('session.use_strict_mode', '0');
$sessionId = 'apitestsession0000000000000001';
file_put_contents($sessionDir . '/sess_' . $sessionId, 'userId|i:10;adminId|i:1;other|s:4:"kept";');
$_COOKIE = ['osclass' => $sessionId];

require_once __DIR__ . '/../../lib/api-boot.php';
require_once __DIR__ . '/../../lib/builtin-server.php';

use mindstellar\api\identity\WebIdentity;

$stored = Session::getInstance();
$stored->session_resume();
$activeBefore = session_status() === PHP_SESSION_ACTIVE;
$idBefore     = $stored->_get('userId');
WebIdentity::forget();
$activeAfter  = session_status() === PHP_SESSION_ACTIVE;
$idAfter      = $stored->_get('userId');
$sessionAfter = $_SESSION;
$stored->session_destroy();
$stored->_set('later', 1);
$idAfterRestart = $stored->_get('userId');
$fileAfter      = (string) file_get_contents($sessionDir . '/sess_' . $sessionId);
array_map('unlink', glob($sessionDir . '/*') ?: []);
@rmdir($sessionDir);

harness_section('an active session');
pin('the stored session was active and named the user', [true, 10], [$activeBefore, $idBefore]);
check('forget() closes it', !$activeAfter);
pin('the user is gone for this request', '', $idAfter);
pin('the admin id is also cleared from $_SESSION, while other keys stay', [false, false, 'kept'], [isset($sessionAfter['userId']), isset($sessionAfter['adminId']), $sessionAfter['other'] ?? null]);
pin('a later destroy and restart does not bring it back', '', $idAfterRestart);
check('the stored session is not rewritten, so the browser stays logged in', str_contains($fileAfter, 'userId|i:10;'));

$_COOKIE = ['oc_userId' => '10', 'oc_userSecret' => 's', 'oc_adminId' => '1', 'oc_adminSecret' => 'a', 'other' => 'kept'];
$session = Session::getInstance();
$session->_setEphemeral('userId', 10);
$session->_setEphemeral('userEmail', 'u@x.test');
$session->_setEphemeral('adminId', 1);
View::getInstance()->_exportVariableToView('_loggedUser', ['pk_i_id' => 10, 'b_enabled' => 1, 'b_active' => 1]);

WebIdentity::forget();

harness_section('forget()');
pin('the user id is gone', '', $session->_get('userId'));
pin('the e-mail is gone', '', $session->_get('userEmail'));
pin('the admin id is gone', '', $session->_get('adminId'));
pin('the identity cookies are gone from this request', [], array_values(array_intersect(array_keys($_COOKIE), WebIdentity::COOKIES)));
pin('other cookies stay', 'kept', $_COOKIE['other'] ?? null);
pin('the logged user reads as nobody, so it is not looked up again', [], View::getInstance()->_get('_loggedUser'));
check('nobody is not a logged-in user', !isset(View::getInstance()->_get('_loggedUser')['b_enabled']));
check('no session was started', session_status() !== PHP_SESSION_ACTIVE);

harness_section('front controller');
$front   = __DIR__ . '/../../lib/front-run-child.php';
$cookies = ['Cookie' => 'oc_userId=10; oc_userSecret=s; oc_adminId=1; oc_adminSecret=a; oc_admin_browsing=junk'];
$setCookie = static fn (array $r): array => array_values(preg_grep('/^Set-Cookie:/i', $r['headers']));
$api   = test_builtin_get($front, 'page=api', $cookies);
$down  = test_builtin_get($front, 'page=api&maintenance=1', $cookies);
$page  = test_builtin_get($front, 'page=acme', $cookies);
$trail = static fn (array $r): string => (string) substr($r['body'], (int) strrpos($r['body'], '}') + 1);
check('page=api forgets the web identity, then serves', str_starts_with($trail($api), '[begin][serve][nobody]'), $trail($api));
check('...before the maintenance check, so a cookie cannot lift it', $down['status'] === 503 && str_starts_with($trail($down), '[begin][maintenance][nobody]'), $trail($down));
pin('an API call under maintenance gets problem+json, and a forged admin cookie does not lift it', [503, 'maintenance', 'Content-Type: application/problem+json; charset=UTF-8'], [
    $down['status'], json_decode(substr($down['body'], 0, (int) strrpos($down['body'], '}') + 1), true)['code'] ?? null, current(preg_grep('/^Content-Type:/i', $down['headers'])),
]);
check('an API call never records last access nor touches the user cookies: the stale browsing cookie is still there', str_contains($trail($api), '[stale-cookie]') && $setCookie($api) === []);
check('a page request does: the stale browsing cookie is cleared and sent back as deleted', count($setCookie($page)) === 1 && str_starts_with($setCookie($page)[0], 'Set-Cookie: oc_admin_browsing=deleted'));
pin('user upkeep runs before the page: the stale browsing cookie is gone when it runs', '[page][end][signed-in]', $page['body']);

harness_section('assume()');
WebIdentity::assume(['pk_i_id' => 7, 's_name' => 'N', 's_email' => 'n@x.test', 's_phone_mobile' => '', 's_phone_land' => '1']);
WebIdentity::assumeAdmin(['pk_i_id' => 2, 's_username' => 'boss']);
pin('assume() and assumeAdmin() set the ids for this request', ['7', '2', 'boss', ['pk_i_id' => 7]], [(string) $session->_get('userId'), (string) $session->_get('adminId'), $session->_get('adminUserName'), array_intersect_key(View::getInstance()->_get('_loggedUser'), ['pk_i_id' => 1])]);
check('assume() stores no cookie', !isset($_COOKIE['oc_userId']));

exit(harness_result());
