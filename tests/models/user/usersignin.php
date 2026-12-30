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
 * The shared account services the web forms and the API both call: UserSignIn (one sign-in
 * decision, its hooks in order, one limit), AccountService::changePassword()/setPassword() (a
 * new password ends every sign-in) and SignOut (the stamp goes up, then the action runs).
 *
 * Usage:  php tests/models/user/usersignin.php      (standalone, own scratch database)
 *         php tests/run-models.php usersignin  (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/api-doubles.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

// A controller redirect exits once an earlier file swapped the shared session or defined IS_AJAX.
if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\auth\AdminPassword;
use mindstellar\auth\AuthStamp;
use mindstellar\auth\SignIn;
use mindstellar\auth\SignOut;
use mindstellar\exception\BlockedException;
use mindstellar\exception\InvalidException;
use mindstellar\security\LoginThrottle;

$admin = scratchdb_session('osc_models_usersignin');
$p     = DB_TABLE_PREFIX;

$uma  = seed_user($admin, 'uma', 'uma@example.test');
$hash = $admin->real_escape_string(osc_hash_password('right-password'));
$admin->query("UPDATE {$p}t_user SET s_password = '$hash', b_active = 1, b_enabled = 1 WHERE pk_i_id = $uma");
$row   = static fn (): array => $admin->query("SELECT * FROM {$p}t_user WHERE pk_i_id = $uma")->fetch_assoc();
$reset = static function () use ($admin, $p): void {
    $admin->query("TRUNCATE TABLE {$p}t_login_attempt");
    scratchdb_forget_cache();
};

$_SERVER['REMOTE_ADDR'] = '203.0.113.79';
Params::init();
Preference::getInstance()->set('enabled_users', '1');

/** One post to a public or admin page: where it went. */
$send = static function (callable $run, string $page, string $action, array $fields): string {
    $_GET     = ['page' => $page, 'action' => $action];
    $_POST    = $fields + test_csrf_fields();
    $_REQUEST = $_POST + $_GET;
    Params::init();
    $redirect = test_request($run, 'pubMessages')['redirect'];
    $_GET     = $_POST = $_REQUEST = [];
    Params::init();

    return $redirect;
};
$webLogin = static fn (string $account, string $password): string => $send(static fn () => (new class () extends CWebLogin {
    use StopsAtRedirect;
})->doModel(), 'login', 'login_post', ['email' => $account, 'password' => $password]);
$api      = api_admin_caller();
$apiLogin = static fn (string $account, string $password): int => $api('POST', 'auth/token', ['grant_type' => 'password', 'username' => $account, 'password' => $password])->status();
$failureRows = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_login_attempt")->fetch_row()[0];
$signedIn = static function (): int {
    View::getInstance()->_erase('_loggedUser');

    return (int) osc_logged_user_id();
};

$fired = [];
foreach (['before_login', SignOut::USER_HOOK, SignOut::ADMIN_HOOK] as $hook) {
    osc_add_hook($hook, static function (...$args) use (&$fired, $hook): void {
        $fired[] = $hook . ($args === [] ? '' : ':' . implode(',', $args));
    });
}

harness_section('UserSignIn');
$reset();
$fired = [];
$in    = SignIn::attempt('uma@example.test', 'right-password');
pin('the right password signs in, by e-mail', [SignIn::OK, $uma, ['before_login']], [$in->status(), (int) ($in->user()['pk_i_id'] ?? 0), $fired]);
pin('and by username', SignIn::OK, SignIn::attempt('uma', 'right-password')->status());
$fired = [];
$wrong = SignIn::attempt('uma@example.test', 'wrong');
pin('a wrong password is refused before any hook, with no account handed back', [SignIn::WRONG, null, []], [$wrong->status(), $wrong->user(), $fired]);
pin('an unknown account answers the same', SignIn::WRONG, SignIn::attempt('nobody@example.test', 'wrong')->status());
pin('failures are counted in the web sign-in context', 2, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_login_attempt WHERE s_context = 'web'")->fetch_row()[0]);

$reset();
for ($i = 0; $i < 20 && SignIn::attempt('uma@example.test', 'wrong')->status() !== SignIn::BLOCKED; $i++) {
}
$fired   = [];
$blocked = SignIn::attempt('uma@example.test', 'right-password');
pin('enough failures block even the right password, before any hook', [SignIn::BLOCKED, true, []], [$blocked->status(), $blocked->retryAfter() > 0, $fired]);
pin('the web form is blocked for the account too: one budget', LoginThrottle::BLOCKED, LoginThrottle::evaluate('web', 'uma@example.test')['status']);

$reset();
for ($i = 0; $i < 20 && SignIn::attempt('uma', 'wrong')->status() !== SignIn::BLOCKED; $i++) {
}
$max = $i;
pin('failures by username lock the account out by e-mail too, answered as a wrong password', [SignIn::WRONG, SignIn::WRONG], [
    SignIn::attempt('UMA@example.test', 'right-password')->status(), SignIn::attempt('UMA@example.test', 'wrong')->status(),
]);
pin('so a locked username does not tell its e-mail from any other', [LoginThrottle::OK, SignIn::WRONG], [
    LoginThrottle::evaluate('web', 'uma@example.test')['status'], SignIn::attempt('nobody@example.test', 'wrong')->status(),
]);
pin('the name that was typed wrong answers blocked', SignIn::BLOCKED, SignIn::attempt('uma', 'right-password')->status());
$reset();
for ($i = 0; $i < $max; $i++) {
    SignIn::attempt($i % 2 === 0 ? 'uma' : 'uma@example.test', 'wrong');
}
pin('failures split over both names share one budget', [SignIn::WRONG, SignIn::WRONG], [
    SignIn::attempt('uma', 'right-password')->status(), SignIn::attempt('uma@example.test', 'right-password')->status(),
]);
pin('and a solved captcha lifts the account budget, as before', SignIn::OK, SignIn::attempt('uma', 'right-password', true)->status());
$reset();
SignIn::attempt('uma', 'wrong');
pin('a failure by username counts the address once', 1, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_login_attempt WHERE s_ip = '203.0.113.79'")->fetch_row()[0]);

$reset();
SignIn::attempt('someone-else', 'wrong');
SignIn::attempt('uma', 'wrong');
SignIn::attempt('uma', 'right-password');
pin('a success clears the account\'s counters, under both names, but not the address\'s', [0, 1], [
    (int) $admin->query("SELECT COUNT(*) FROM {$p}t_login_attempt WHERE s_account IN ('uma', 'uma@example.test')")->fetch_row()[0],
    (int) $admin->query("SELECT COUNT(*) FROM {$p}t_login_attempt WHERE s_account = 'someone-else'")->fetch_row()[0],
]);
pin('so the address keeps the failure it made against another account', 1, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_login_attempt WHERE s_ip = '203.0.113.79'")->fetch_row()[0]);

$reset();
$admin->query("UPDATE {$p}t_user SET b_active = 0 WHERE pk_i_id = $uma");
scratchdb_forget_cache();
$fired = [];
pin('an unconfirmed account is refused before before_login', [SignIn::INACTIVE, []], [SignIn::attempt('uma', 'right-password')->status(), $fired]);
$reset();
for ($i = 0; $i < 20 && SignIn::attempt('uma@example.test', 'right-password')->status() !== SignIn::BLOCKED; $i++) {
}
$inactiveTries = $i;
$reset();
for ($i = 0; $i < 20 && SignIn::attempt('uma@example.test', 'wrong')->status() !== SignIn::BLOCKED; $i++) {
}
pin('the right password of an unconfirmed account locks it out like a wrong one, after as many tries', [true, $i], [$inactiveTries < 20, $inactiveTries]);
$reset();
$admin->query("UPDATE {$p}t_user SET b_active = 1, b_enabled = 0 WHERE pk_i_id = $uma");
scratchdb_forget_cache();
pin('so is a suspended one', SignIn::DISABLED, SignIn::attempt('uma', 'right-password')->status());
$admin->query("UPDATE {$p}t_user SET b_enabled = 1 WHERE pk_i_id = $uma");
scratchdb_forget_cache();

seed_ban_rule($admin, 'test', '', 'uma@example.test');
scratchdb_forget_cache();
$fired  = [];
$banned = SignIn::attempt('uma', 'right-password');
pin('a banned e-mail is refused before before_login, also when signing in by username', [SignIn::BANNED, 1, []], [$banned->status(), $banned->banned() & 1, $fired]);
$admin->query("DELETE FROM {$p}t_ban_rule");
scratchdb_forget_cache();

$hooked = [];
osc_add_hook('before_validating_login', static function () use (&$hooked): void {
    $hooked[] = 'before_validating_login';
});
osc_add_hook('after_login', static function (array $user, string $redirect) use (&$hooked): void {
    $hooked[] = 'after_login ' . $user['s_username'] . ' ' . $redirect;
});
SignIn::attempt('nobody@example.test', 'wrong');
SignIn::complete(['s_username' => 'uma'], '/dashboard');
pin('attempt() fires before_validating_login once, complete() after_login with the user and where they go', ['before_validating_login', 'after_login uma /dashboard'], $hooked);

$reset();
$hooked = $fired = [];
$webLogin('uma@example.test', 'right-password');
pin('the web form leaves before_validating_login and after_login to SignIn, completing after the attempt', [
    ['before_validating_login', 'after_login uma ' . osc_user_dashboard_url()], ['before_login'], $uma,
], [$hooked, $fired, $signedIn()]);
test_sign_in_user(null);
$hooked = $fired = [];
pin('the API leaves before_validating_login and after_login to SignIn, completing after the attempt', [200, ['before_validating_login', 'after_login uma '], ['before_login']], [
    $apiLogin('uma@example.test', 'right-password'), $hooked, $fired,
]);
test_sign_in_user(null);

foreach (['the web form' => static fn (string $password): bool => $webLogin('uma', $password) === osc_user_dashboard_url(), 'the API' => static fn (string $password): bool => $apiLogin('uma', $password) === 200] as $who => $signIn) {
    $reset();
    $signIn('wrong');
    $counted = $failureRows();
    for ($i = 0; $i < 20 && SignIn::attempt('uma', 'wrong')->status() !== SignIn::BLOCKED; $i++) {
    }
    check("$who checks no password itself", $counted === 1 && !$signIn('right-password'), "failures counted: $counted");
    test_sign_in_user(null);
}
$reset();

// A listener that suspends the account once the password was right.
$suspend = static function () use ($admin, $p, $uma): void {
    $admin->query("UPDATE {$p}t_user SET b_enabled = 0 WHERE pk_i_id = $uma");
};
osc_add_hook('before_login', $suspend);
$hooked = [];
$went   = $webLogin('uma', 'right-password');
osc_remove_hook('before_login', $suspend);
pin('the web form reads the account again, and refuses a blocked one, before it signs in', [osc_user_login_url(), 0, ['before_validating_login']], [$went, $signedIn(), $hooked]);
$admin->query("UPDATE {$p}t_user SET b_enabled = 1 WHERE pk_i_id = $uma");
scratchdb_forget_cache();
$reset();

harness_section('changing the password');
$reset();
try {
    (new \mindstellar\user\AccountService())->changePassword($row(), 'wrong', 'new-password', 'new-password');
    $refused = '';
} catch (InvalidException $e) {
    $refused = $e->pointer();
}
pin('a wrong current password is refused on current_password', '/current_password', $refused);
try {
    (new \mindstellar\user\AccountService())->changePassword($row(), 'right-password', 'new-password', 'other');
    $refused = '';
} catch (InvalidException $e) {
    $refused = $e->pointer();
}
pin('a confirmation that differs is refused, after the current password', '/new_password2', $refused);
$stamp = AuthStamp::of($row());
$fired = [];
(new \mindstellar\user\AccountService())->changePassword($row(), 'right-password', 'new-password', 'new-password');
pin('a change stores the new password, raises the stamp and runs the sign-out action', [true, $stamp + 1, [SignOut::USER_HOOK . ':' . $uma]], [
    osc_verify_password('new-password', $row()['s_password']), AuthStamp::of($row()), $fired,
]);
$fired = [];
\mindstellar\user\AccountService::setPassword($uma, 'right-password');
pin('setting a password (a reset, an admin edit) does the same', [true, $stamp + 2, [SignOut::USER_HOOK . ':' . $uma]], [
    osc_verify_password('right-password', $row()['s_password']), AuthStamp::of($row()), $fired,
]);
$admin->query("UPDATE {$p}t_user SET s_password = '" . $admin->real_escape_string(password_hash('right-password', PASSWORD_BCRYPT, ['cost' => BCRYPT_COST + 1])) . "' WHERE pk_i_id = $uma");
scratchdb_forget_cache();
$fired = [];
SignIn::attempt('uma', 'right-password');
pin('a rehash at sign-in is not a change: no stamp, no sign-out', [$stamp + 2, ['before_login']], [AuthStamp::of($row()), $fired]);
$reset();
for ($i = 0; $i < 20; $i++) {
    try {
        (new \mindstellar\user\AccountService())->changePassword($row(), 'wrong', 'x');
    } catch (InvalidException $e) {
        continue;
    } catch (BlockedException $e) {
        break;
    }
}
pin('enough wrong current passwords block the change', true, isset($e) && $e instanceof BlockedException && $e->retryAfter() > 0);
$reset();
$stamp = AuthStamp::of($row());
test_sign_in_user($row());
$fired = [];
$send(static fn () => (new class () extends CWebUser {
    use StopsAtRedirect;
})->doModel(), 'user', 'change_password_post', ['password' => 'right-password', 'new_password' => 'web-password', 'new_password2' => 'web-password']);
test_sign_in_user(null);
pin('the web change goes through AccountService::changePassword()', [true, $stamp + 1, [SignOut::USER_HOOK . ':' . $uma]], [
    osc_verify_password('web-password', $row()['s_password']), AuthStamp::of($row()), $fired,
]);
$token = (string) ($api('POST', 'auth/token', ['grant_type' => 'password', 'username' => 'uma', 'password' => 'web-password'])->body()['access_token'] ?? '');
$fired = [];
pin('the API change goes through AccountService::changePassword()', [200, true, $stamp + 2, [SignOut::USER_HOOK . ':' . $uma]], [
    $api('POST', 'account/password', ['current_password' => 'web-password', 'new_password' => 'new-password'], $token)->status(),
    osc_verify_password('new-password', $row()['s_password']), AuthStamp::of($row()), $fired,
]);
test_sign_in_user(null);
$code  = User::getInstance()->issuePassCode($uma, User::PASS_CODE_RESET);
$stamp = AuthStamp::of($row());
$fired = [];
pin('a wrong reset code stores nothing and signs no one out', [false, $stamp, []], [\mindstellar\user\AccountService::setPassword($uma, 'reset-password', 'not-the-code'), AuthStamp::of($row()), $fired]);
pin('the right one stores the password, uses the code up and signs out', [true, true, null, $stamp + 1, [SignOut::USER_HOOK . ':' . $uma]], [
    \mindstellar\user\AccountService::setPassword($uma, 'reset-password', $code), osc_verify_password('reset-password', $row()['s_password']), $row()['s_pass_code'], AuthStamp::of($row()), $fired,
]);
pin('so the same link cannot be used twice', [false, $stamp + 1], [\mindstellar\user\AccountService::setPassword($uma, 'other-password', $code), AuthStamp::of($row())]);
$code = User::getInstance()->issuePassCode($uma, User::PASS_CODE_RESET);
\mindstellar\user\AccountService::setPassword($uma, 'reset-password');
pin('a new password set without the link ends the open link', false, \mindstellar\user\AccountService::setPassword($uma, 'late-password', $code));
$failing = static function (): void {
    throw new RuntimeException('listener failed');
};
$code = User::getInstance()->issuePassCode($uma, User::PASS_CODE_RESET);
osc_add_hook(SignOut::USER_HOOK, $failing);
try {
    \mindstellar\user\AccountService::setPassword($uma, 'kept-out', $code);
} catch (RuntimeException $e) {
}
osc_remove_hook(SignOut::USER_HOOK, $failing);
pin('a failing sign-out rolls the reset back: old password, code still valid', [true, false, true], [
    osc_verify_password('reset-password', $row()['s_password']), osc_verify_password('kept-out', $row()['s_password']), $row()['s_pass_code'] !== null,
]);
$code  = User::getInstance()->issuePassCode($uma, User::PASS_CODE_RESET);
$stamp = AuthStamp::of($row());
$fired = [];
$send(static fn () => (new class () extends CWebLogin {
    use StopsAtRedirect;
})->doModel(), 'login', 'forgot_post', ['userId' => $uma, 'code' => $code, 'new_password' => 'form-password', 'new_password2' => 'form-password']);
pin('the reset form stores the password through AccountService::resetPassword() with the code', [true, null, $stamp + 1, [SignOut::USER_HOOK . ':' . $uma]], [
    osc_verify_password('form-password', $row()['s_password']), $row()['s_pass_code'], AuthStamp::of($row()), $fired,
]);

harness_section('asking for a reset link');
$resetMails  = [];
$resetListen = static function ($user, $url) use (&$resetMails): void {
    $resetMails[] = [(int) $user['pk_i_id'], $url];
};
osc_add_hook('hook_email_user_forgot_password', $resetListen);
$accounts = new \mindstellar\user\AccountService();
check('an enabled account is sent a link', $accounts->requestPasswordReset('uma@example.test'));
pin('...once, to that account, with the link its new code makes', [1, $uma, true], [
    count($resetMails), $resetMails[0][0] ?? null, $row()['s_pass_code'] !== null && str_starts_with((string) ($resetMails[0][1] ?? ''), 'http://localhost/index.php?page=login&action=forgot&userId=' . $uma . '&code='),
]);
$admin->query("UPDATE {$p}t_user SET b_enabled = 0 WHERE pk_i_id = $uma");
scratchdb_forget_cache();
pin('a blocked account, or an address with no account, is sent nothing', [false, false, 1], [
    $accounts->requestPasswordReset('uma@example.test'), $accounts->requestPasswordReset('nobody@example.test'), count($resetMails),
]);
$admin->query("UPDATE {$p}t_user SET b_enabled = 1 WHERE pk_i_id = $uma");
scratchdb_forget_cache();
osc_remove_hook('hook_email_user_forgot_password', $resetListen);
\mindstellar\user\AccountInput::keepSignUp(['s_name' => ' Uma <b>', 's_username' => 'Uma Two', 's_email' => ' uma@example.test ', 's_phone_land' => '', 's_phone_mobile' => '555 0100', 's_password' => 'secret']);
pin('a refused sign-up keeps the form as plain text (the form escapes it), and never the password', [' Uma <b>', 'uma@example.test', ''], [
    Session::getInstance()->_getForm('user_s_name'), Session::getInstance()->_getForm('user_s_email'), Session::getInstance()->_getForm('s_password'),
]);
Session::getInstance()->_clearVariables();

harness_section('an admin edit with a new password');
$edit = static function (array $params) use ($uma) {
    foreach ($params + ['s_name' => 'Uma', 's_email' => 'uma@example.test', 's_username' => 'uma'] as $key => $value) {
        Params::setParam($key, $value);
    }

    return (new UserActions(true))->edit($uma);
};
$stamp = AuthStamp::of($row());
$fired = [];
$edit(['s_password' => 'admin-set', 's_password2' => 'admin-set']);
pin('stores the password and signs the user out once', [true, $stamp + 1, [SignOut::USER_HOOK . ':' . $uma]], [
    osc_verify_password('admin-set', $row()['s_password']), AuthStamp::of($row()), array_values(array_filter($fired, static fn ($f) => str_starts_with($f, SignOut::USER_HOOK))),
]);
osc_add_hook(SignOut::USER_HOOK, $failing);
try {
    $edit(['s_password' => 'not-kept', 's_password2' => 'not-kept']);
} catch (RuntimeException $e) {
}
osc_remove_hook(SignOut::USER_HOOK, $failing);
pin('a failing sign-out rolls the new password back with it', [true, $stamp + 1], [osc_verify_password('admin-set', $row()['s_password']), AuthStamp::of($row())]);
$stamp = AuthStamp::of($row());
Params::setParam('s_password', '');
Params::setParam('s_password2', '');
$code = User::getInstance()->issuePassCode($uma, User::PASS_CODE_RESET);
$edit([]);
check('an edit that keeps the e-mail keeps a reset link', !empty(User::getInstance()->findByIdPasswordSecret($uma, $code)));
$edit(['s_email' => 'uma-moved@example.test']);
pin('a new e-mail ends it', [], User::getInstance()->findByIdPasswordSecret($uma, $code));
$edit([]);
$edit([]);
pin('an edit with no password signs no one out', $stamp, AuthStamp::of($row()));
\mindstellar\user\AccountService::setPassword($uma, 'right-password');

harness_section('SignOut');
$link = static function (array $headers): bool {
    $_SERVER = $headers + $_SERVER;
    Params::init();
    $allowed = SignOut::linkAllowed();
    unset($_SERVER['HTTP_SEC_FETCH_SITE'], $_SERVER['HTTP_SEC_FETCH_DEST']);
    Params::init();

    return $allowed;
};
pin('a sign-out link works on the site and in a browser that sends no headers', [true, true], [
    $link(['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_SEC_FETCH_DEST' => 'document']), $link([]),
]);
pin('...not from another site, nor as a picture', [false, false], [
    $link(['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_SEC_FETCH_DEST' => 'document']), $link(['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_SEC_FETCH_DEST' => 'image']),
]);
$fired = [];
$stamp = AuthStamp::of($row());
pin('a user: the stamp goes up, then the action runs with the id', [true, $stamp + 1, [SignOut::USER_HOOK . ':' . $uma]], [SignOut::everywhereUser($uma), AuthStamp::of($row()), $fired]);
$fired = [];
pin('an unknown user is not signed out, and nothing runs', [false, []], [SignOut::everywhereUser(999999), $fired]);
seed_admin($admin, 'boss');
$adminId = (int) $admin->insert_id;
$fired   = [];
pin('an admin the same, with its own action', [true, [SignOut::ADMIN_HOOK . ':' . $adminId]], [SignOut::everywhereAdmin($adminId), $fired]);
$failing = static function (): void {
    throw new RuntimeException('listener failed');
};
osc_add_hook(SignOut::USER_HOOK, $failing);
try {
    SignOut::everywhereUser($uma);
} catch (RuntimeException $e) {
}
osc_remove_hook(SignOut::USER_HOOK, $failing);
pin('a failing listener rolls the stamp back with it', $stamp + 1, AuthStamp::of($row()));

harness_section('an admin\'s new password');
$adminRow = static fn (): array => $admin->query("SELECT * FROM {$p}t_admin WHERE pk_i_id = $adminId")->fetch_assoc();
$stamp    = AuthStamp::of($adminRow());
$fired    = [];
pin('stores the password and the other columns, raises the stamp and runs the sign-out action', [true, true, 'dead', $stamp + 1, [SignOut::ADMIN_HOOK . ':' . $adminId]], [
    AdminPassword::set($adminId, 'admin-new', ['s_secret' => 'dead']), osc_verify_password('admin-new', $adminRow()['s_password']), $adminRow()['s_secret'], AuthStamp::of($adminRow()), $fired,
]);
pin('an unknown admin gets nothing', false, AdminPassword::set(999999, 'x'));
osc_add_hook(SignOut::ADMIN_HOOK, $failing);
try {
    AdminPassword::set($adminId, 'not-kept');
} catch (RuntimeException $e) {
}
osc_remove_hook(SignOut::ADMIN_HOOK, $failing);
pin('a failing sign-out rolls the password back with it', [true, $stamp + 1], [osc_verify_password('admin-new', $adminRow()['s_password']), AuthStamp::of($adminRow())]);
$stamp = AuthStamp::of($adminRow());
$fired = [];
$send(static fn () => (new class () extends CAdminLogin {
    use StopsAtRedirect;
})->doModel(), 'login', 'forgot_post', ['adminId' => $adminId, 'code' => AdminPassword::issueReset($adminId), 'new_password' => 'link-pass', 'new_password2' => 'link-pass']);
$byLink = [osc_verify_password('link-pass', $adminRow()['s_password']), AuthStamp::of($adminRow()) - $stamp, $fired];
$stamp  = AuthStamp::of($adminRow());
$fired  = [];
\mindstellar\cli\Cli::run(['user:reset-password', '--user=boss', '--password=cli-pass']);
$byCli = [osc_verify_password('cli-pass', $adminRow()['s_password']), AuthStamp::of($adminRow()) - $stamp, $fired];
foreach (['the recovery link' => $byLink, 'the CLI user:reset-password' => $byCli] as $who => $seen) {
    pin("$who stores the password through AdminPassword::set()", [true, 1, [SignOut::ADMIN_HOOK . ':' . $adminId]], $seen);
}

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
