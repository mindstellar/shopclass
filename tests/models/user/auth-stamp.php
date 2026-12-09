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
 * Sign out of all devices: the i_auth_stamp column on users and admins, read from the row the
 * identity code loads anyway. A copied web cookie, an admin session and an admin remember-me
 * cookie keep working after a normal sign-out elsewhere, and all stop once the stamp goes up.
 * A stamp of 0 signs as before, so cookies from before the column existed still work. Logout
 * drops the session cookie, and the account and admin buttons need the CSRF token and the
 * password.
 *
 * Usage:  php tests/models/user/auth-stamp.php        (standalone, own scratch database)
 *         php tests/run-models.php auth-stamp    (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

// Held until the end, so the sessions this test starts are not refused for output already sent.
ob_start();

require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

$admin = scratchdb_session('osc_models_auth_stamp');

use mindstellar\auth\AuthStamp;
use mindstellar\auth\SignOut;
use mindstellar\security\AdminTwoFactor;
use mindstellar\security\RememberMe;

$p   = DB_TABLE_PREFIX;
$uma = seed_user($admin, 'uma', 'uma@example.test');
$admin->query("UPDATE {$p}t_user SET s_password = '" . $admin->real_escape_string(password_hash('pass', PASSWORD_BCRYPT, array('cost' => BCRYPT_COST))) . "' WHERE pk_i_id = $uma");
$admin->query("INSERT INTO {$p}t_admin (pk_i_id, s_name, s_username, s_password, s_email) VALUES (9, 'Boss', 'boss', '"
    . $admin->real_escape_string(password_hash('pass', PASSWORD_BCRYPT, array('cost' => BCRYPT_COST))) . "', 'boss@example.test')");
Preference::getInstance()->set('enabled_users', '1');
scratchdb_forget_cache();

$userRow  = static fn (): array => $admin->query("SELECT * FROM {$p}t_user WHERE pk_i_id = $uma")->fetch_assoc();
$adminRow = static fn (): array => $admin->query("SELECT * FROM {$p}t_admin WHERE pk_i_id = 9")->fetch_assoc();
// A new request: no identity resolved yet, no cached admin row.
$request = static function (): void {
    View::getInstance()->_erase('_loggedUser');
    $session = Session::getInstance();
    foreach (array('userId', 'adminId', 'adminStamp') as $key) {
        $session->_dropEphemeral($key);
        $session->_drop($key);
    }
    $cookie = Cookie::getInstance();
    foreach (array('oc_userId', 'oc_userSecret', 'oc_adminId', 'oc_adminSecret') as $name) {
        $cookie->pop($name);
    }
    $cache = new ReflectionProperty(Admin::class, 'cachedAdmin');
    $cache->setAccessible(true);
    $cache->setValue(Admin::getInstance(), array());
};
$webUser = static function (string $id, string $secret) use ($request): ?int {
    $request();
    Cookie::getInstance()->push('oc_userId', $id);
    Cookie::getInstance()->push('oc_userSecret', $secret);
    $user = osc_resolve_web_user();

    return isset($user['pk_i_id']) ? (int) $user['pk_i_id'] : null;
};

harness_section('the column');
pin('users and admins start at stamp 0', array('0', '0'), array($userRow()['i_auth_stamp'] ?? null, $adminRow()['i_auth_stamp'] ?? null));
check('the Admin model reads it', array_key_exists('i_auth_stamp', (array) Admin::getInstance()->findByPrimaryKey(9)));
$migration = require ABS_PATH . 'oc-includes/osclass/installer/migrations/0062_auth_stamp.php';
$admin->query("ALTER TABLE {$p}t_admin DROP COLUMN i_auth_stamp");
$beforeUpgrade = new Admin();
pin('before the upgrade adds it, an admin row still loads, without it', array(false, 'boss'), array(
    in_array('i_auth_stamp', $beforeUpgrade->getFields(), true), $beforeUpgrade->findByPrimaryKey(9)['s_username'] ?? null,
));
$migration->up(\mindstellar\database\Connection::getInstance());
$migration->up(\mindstellar\database\Connection::getInstance());
pin('the migration adds it back and can run twice', '0', $adminRow()['i_auth_stamp'] ?? null);

harness_section('a web sign-in cookie');
$row    = $userRow();
$legacy = (string) (time() + 3600);
$legacy .= '.' . hash_hmac('sha256', implode('|', array('1', 'web', (string) $uma, $legacy, $row['s_password'])), \mindstellar\security\SigningKey::get());
pin('a cookie signed before the stamp existed still works', $uma, $webUser((string) $uma, $legacy));
$copied = RememberMe::issue('web', $uma, $row['s_password'], 3600, AuthStamp::of($row));
pin('a copied cookie works', $uma, $webUser((string) $uma, $copied));
$mine = RememberMe::issue('web', $uma, $row['s_password'], 3600, AuthStamp::of($row));
$webUser((string) $uma, $mine);
(new class () extends WebSecBaseModel {
    public function __construct()
    {
    }
})->logout();
pin('a normal sign-out in one browser leaves the copy working', $uma, $webUser((string) $uma, $copied));
scratchdb_forget_cache();
osc_language(); // every page has read it by now
$queries = harness_query_count(static fn () => $webUser((string) $uma, $copied));
pin('reading the stamp costs no query: the user row and its descriptions, as before', 2, $queries);
$request();
Session::getInstance()->_setEphemeral('userId', (string) $uma);
pin('a session-only sign-in from before the cookie still works while the stamp is 0', $uma, (int) (osc_resolve_web_user()['pk_i_id'] ?? 0));

$webUser((string) $uma, $copied);
check('fixture: the row is cached', osc_resolve_web_user() !== null);
pin('signing out of all devices raises the stamp', array(true, 1), array(SignOut::everywhereUser($uma), AuthStamp::of($userRow())));
pin('the copied cookie is dead at once, cached row or not', null, $webUser((string) $uma, $copied));
pin('so is the legacy cookie', null, $webUser((string) $uma, $legacy));
$request();
Session::getInstance()->_setEphemeral('userId', (string) $uma);
pin('and the session-only sign-in', null, osc_resolve_web_user());
pin('a new sign-in works', $uma, $webUser((string) $uma, RememberMe::issue('web', $uma, $userRow()['s_password'], 3600, AuthStamp::of($userRow()))));
pin('an unknown user is not bumped', false, SignOut::everywhereUser(999999));
pin('only SignOut raises a stamp: AuthStamp has no public way to', [[], false], [
    array_values(array_filter(get_class_methods(AuthStamp::class), static fn (string $m): bool => stripos($m, 'bump') !== false)),
    (new ReflectionMethod(SignOut::class, 'bump'))->isPublic(),
]);

harness_section('an admin session and remember-me cookie');
$session = Session::getInstance();
$signIn  = static function () use ($request, $session, $adminRow): void {
    $request();
    $session->_set('adminId', '9');
    $session->_set('adminStamp', AuthStamp::of($adminRow()));
};
$signIn();
pin('a signed-in admin session counts', true, osc_is_admin_user_logged_in());
$remember = RememberMe::issue('admin', 9, AdminTwoFactor::rememberBinding($adminRow()), 3600, AuthStamp::of($adminRow()));
$byCookie = static function () use ($request, $remember): bool {
    $request();
    Cookie::getInstance()->push('oc_adminId', '9');
    Cookie::getInstance()->push('oc_adminSecret', $remember);

    return osc_is_admin_user_logged_in();
};
pin('so does a copied remember-me cookie', true, $byCookie());
pin('which records the stamp in the session it starts', 0, (int) $session->_get('adminStamp'));
$queries = harness_query_count(static function () use ($request, $session): void {
    $request();
    $session->_set('adminId', '9');
    osc_is_admin_user_logged_in();
});
pin('checking the admin session costs one query, as before', 1, $queries);
$request();
$session->_set('adminId', '9');
$session->_drop('adminStamp');
pin('a session from before the stamp existed still counts while it is 0', true, osc_is_admin_user_logged_in());

pin('signing the admin out of all devices raises the stamp', array(true, 1), array(SignOut::everywhereAdmin(9), AuthStamp::of($adminRow())));
$request();
$session->_set('adminId', '9');
$session->_set('adminStamp', 0);
pin('an older admin session no longer counts', false, osc_is_admin_user_logged_in());
pin('nor does the copied remember-me cookie', false, $byCookie());
$signIn();
pin('a new sign-in counts', true, osc_is_admin_user_logged_in());

harness_section('logout ends the session');
$_COOKIE['osclass'] = session_id();
$session->_set('flash', 'x');
(new class () extends AdminSecBaseModel {
    public function __construct()
    {
    }
})->logout();
pin('admin logout destroys the session and drops its cookie for the rest of the request', array(PHP_SESSION_NONE, false, ''), array(
    session_status(), isset($_COOKIE['osclass']), $session->_get('adminId'),
));
$session->_set('later', 1);
check('a later write starts a new session', session_status() === PHP_SESSION_ACTIVE && $session->_get('later') === 1);
$session->session_end();

// The CLI keeps no headers, so a page served by `php -S` ends a session the browser names.
$web  = test_temp_dir('auth-stamp-web');
file_put_contents($web . 'end.php', '<?php require ' . var_export(realpath(__DIR__ . '/../../lib/boot.php'), true) . '; Session::getInstance()->session_end();');
$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr((string) stream_socket_get_name($sock, false), strrpos((string) stream_socket_get_name($sock, false), ':') + 1);
fclose($sock);
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $web], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1); $i++) {
    usleep(30000);
}
$curl = curl_init('http://127.0.0.1:' . $port . '/end.php');
curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIE => 'osclass=' . str_repeat('a', 32), CURLOPT_TIMEOUT => 10]);
preg_match_all('/^Set-Cookie:\s*osclass=([^\r\n]*)/mi', (string) curl_exec($curl), $set);
proc_terminate($server);
proc_close($server);
$last = (string) end($set[1]);
check('session_end() expires the cookie in the browser', preg_match('/^(deleted)?;/', $last) === 1 && preg_match('/Max-Age=0|expires=[^;]*1970/i', $last) === 1, $last);

$_COOKIE['osclass'] = session_id();
$session->_set('flash', 'x');
$_GET = $_REQUEST = ['page' => 'main', 'action' => 'logout'];
Params::init();
test_request(static fn () => (new class () extends CWebMain {
    use StopsAtRedirect;
})->doModel(), 'pubMessages');
$ended = [session_status(), isset($_COOKIE['osclass'])];
test_sign_in_user($userRow());
$_COOKIE['osclass'] = session_id();
$session->_set('flash', 'x');
(new class () extends WebSecBaseModel {
    public function __construct()
    {
    }
})->logout();
pin('the web logout link and the account logout both end it', [[PHP_SESSION_NONE, false], [PHP_SESSION_NONE, false]], [$ended, [session_status(), isset($_COOKIE['osclass'])]]);

harness_section('the buttons');
/** One post: the flash messages of both sides and where it went. */
$post = static function (callable $run, string $page, string $action, array $fields, bool $token = true): array {
    Session::getInstance()->_dropMessage('admin');
    $sent = test_public_request($run, ['page' => $page, 'action' => $action], $fields, $token ? 'good' : 'bad');

    return [array_merge($sent['messages'], array_map(static fn (array $m): string => $m['type'] . ':' . $m['msg'], Session::getInstance()->_getMessage('admin') ?: [])), $sent['redirect']];
};
$account = static fn () => (new class () extends CWebUser {
    use StopsAtRedirect;
})->doModel();
$admins  = static fn () => (new class () extends CAdminAdmins {
    use StopsAtRedirect;
})->doModel();
$users   = static fn () => (new class () extends CAdminUsers {
    use StopsAtRedirect;
})->doModel();
$csrf = 'error:' . _m('Invalid CSRF token.');
$hooked = [];
osc_add_hook(SignOut::USER_HOOK, static function ($id) use (&$hooked): void {
    $hooked[] = (int) $id;
});

test_sign_in_user($userRow());
$stamp = AuthStamp::of($userRow());
[, $went] = $post($account, 'user', 'sign_out_all_post', ['password' => 'pass']);
check('and signs out through SignOut, this browser too', [osc_user_login_url(), $stamp + 1, [$uma], false] === [$went, AuthStamp::of($userRow()), $hooked, osc_is_web_user_logged_in()]);

test_sign_in_user($userRow());
$_GET = ['page' => 'user', 'action' => 'change_password'];
Params::init();
View::getInstance()->_exportVariableToView('user', $userRow());
require_once ABS_PATH . 'oc-includes/osclass/gui/page-fn.php';
$html = (new \mindstellar\security\Csrf())->replaceForms(html_of(static fn () => require ABS_PATH . 'oc-includes/osclass/gui/account/user-signin-content.php'));
$form = preg_match('~<form[^>]*>(?:(?!</form>).)*name="action" value="sign_out_all_post"(?:(?!</form>).)*</form>~s', $html, $m) === 1 ? $m[0] : '';
check('the account form asks for the password and is not exempt from the CSRF token', str_contains($form, 'name="password"') && preg_match('/name=[\'"]CSRFToken[\'"]/', $form) === 1, $form);
test_sign_in_user(null);

$adminStamp = static fn (): int => AuthStamp::of($adminRow());
// The admin screens send an older stored version to the upgrade page.
Preference::getInstance()->set('version', OSCLASS_VERSION);
test_sign_in_admin(9);
$stamp = $adminStamp();
$refusedCsrf = $post($admins, 'admins', 'sign_out_all', ['password' => 'wrong', 'code' => '000000'], false);
$afterCsrf   = $adminStamp();
[$messages, $went] = $post($admins, 'admins', 'sign_out_all', ['password' => 'wrong', 'code' => '000000']);
pin('the admin button checks the CSRF token, then the password and code', [[$csrf], $stamp, true, $stamp], [
    $refusedCsrf[0], $afterCsrf, $messages !== [] && !in_array($csrf, $messages, true) && str_ends_with($went, 'action=edit#sign-out-all'), $adminStamp(),
]);

$stamp = AuthStamp::of($userRow());
$refused = $post($users, 'users', 'sign_out_all', ['id' => [$uma]], false);
$userStampAfterRefusal = AuthStamp::of($userRow());
$post($users, 'users', 'sign_out_all', ['id' => [$uma]]);
pin('the Users screen action checks the CSRF token', [[$csrf], $stamp, $stamp + 1], [$refused[0], $userStampAfterRefusal, AuthStamp::of($userRow())]);

// Last, as DEMO stays defined: a demo site refuses before it checks the token.
test_sign_in_admin(9);
$stamp = $adminStamp();
define('DEMO', true);
$demo = $post($admins, 'admins', 'sign_out_all', ['password' => 'wrong', 'code' => '000000'], false);
pin('on a demo site the admin button is refused first, and nothing changes', [['warning:' . \mindstellar\security\Demo::message()], $stamp], [$demo[0], $adminStamp()]);
test_sign_in_admin(0);
$_GET = $_POST = $_REQUEST = [];
Params::init();

$result = harness_result();
ob_end_flush();
exit($result);
