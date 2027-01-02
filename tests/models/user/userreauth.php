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
 * Reauth, the password check on the account's change-password and sign-out-all forms: a
 * wrong password is refused and counted under the sign-in form's limit, enough failures block
 * even the right password until the window ends, and a password sent as an array is a clean
 * refusal, not an error.
 *
 * Usage:  php tests/models/user/userreauth.php      (standalone, own scratch database)
 *         php tests/run-models.php userreauth  (as part of the suite)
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

use mindstellar\auth\Reauth;
use mindstellar\security\LoginThrottle;
use mindstellar\security\UserReauth;

$admin    = scratchdb_session('osc_models_userreauth');
$p        = DB_TABLE_PREFIX;
$attempts = $p . 't_login_attempt';

$uma  = seed_user($admin, 'uma', 'uma@example.test');
$hash = $admin->real_escape_string(osc_hash_password('right-password'));
$admin->query("UPDATE {$p}t_user SET s_password = '$hash' WHERE pk_i_id = $uma");
$row = static fn (): array => $admin->query("SELECT * FROM {$p}t_user WHERE pk_i_id = $uma")->fetch_assoc();
$failures = static fn (string $account = 'uma@example.test'): int => (int) $admin->query(
    "SELECT COUNT(*) FROM $attempts WHERE s_context = 'web' AND s_account = '" . $admin->real_escape_string($account) . "'"
)->fetch_row()[0];
$reset = static function () use ($admin, $attempts): void {
    $admin->query("TRUNCATE TABLE $attempts");
};

$_SERVER['REMOTE_ADDR'] = '203.0.113.78';
Params::init();

harness_section('Password');

$reset();
pin('a wrong password is refused', "Current password doesn't match", Reauth::verify($row(), 'wrong'));
pin('...and counted under the sign-in form\'s context and the e-mail', 1, $failures());
check('an empty password is refused', Reauth::verify($row(), '') !== '');
LoginThrottle::recordFailure('web', 'someone-else@example.test');
pin('the right password passes', '', Reauth::verify($row(), 'right-password'));
pin('...and clears this account\'s failures only, not the address\'s', [0, 1], [$failures(), $failures('someone-else@example.test')]);

harness_section('A password sent as an array');

$_POST = ['password' => ['x'], 'new_password' => ['y'], 'new_password2' => 'z'];
Params::init();
$read = Params::getParamString('password', false, false);
pin('reads as an empty string', '', $read);
check('which is a refusal, not an error', Reauth::verify($row(), $read) !== '');
$_POST = [];
Params::init();

harness_section('The two account forms');

Preference::getInstance()->set('enabled_users', '1');
test_sign_in_user($row());
$stamp = static fn (): int => (int) $row()['i_auth_stamp'];
/** One post to the account page as Uma: the flash messages and what changed. */
$post = static function (string $action, array $fields, bool $token = true) use ($row, $stamp, $failures): array {
    $before = $row()['s_password'];
    $sent   = test_public_request(static fn () => (new class () extends CWebUser {
        use StopsAtRedirect;
    })->doModel(), ['page' => 'user', 'action' => $action], $fields, $token ? 'good' : 'bad');

    return [$sent['messages'], $failures(), $row()['s_password'] !== $before, $stamp()];
};
$cases = [
    'change_password_post' => ['new_password' => 'new-password', 'new_password2' => 'new-password'],
    'sign_out_all_post'    => [],
];
$csrf    = 'error:' . _m('Invalid CSRF token.');
$refused = 'error:' . _m("Current password doesn't match");
foreach ($cases as $case => $more) {
    $reset();
    pin("$case checks the CSRF token first", [[$csrf], 0, false, 0], $post($case, ['password' => 'wrong'] + $more, false));
    $reset();
    $blank = $case === 'change_password_post' ? 'warning:' . _m('Password cannot be blank') : $refused;
    [$messages, , $changed, $stamped] = $post($case, ['password' => ['right-password']] + $more);
    pin("$case reads the passwords as strings", [[$blank], false, 0], [$messages, $changed, $stamped]);
    $reset();
    pin("$case checks the password through Reauth", [[$refused], 1, false, 0], $post($case, ['password' => 'wrong'] + $more));
}
$reset();
$blank = [['warning:' . _m('Password cannot be blank')], 0, false, 0];
pin('change_password_post reads the new passwords as strings too', [$blank, $blank], [
    $post('change_password_post', ['password' => 'right-password', 'new_password' => ['new-password'], 'new_password2' => 'new-password']),
    $post('change_password_post', ['password' => 'right-password', 'new_password' => 'new-password', 'new_password2' => ['new-password']]),
]);
test_sign_in_user(null);
$_GET = $_POST = $_REQUEST = [];
Params::init();

harness_section('The limit');

$reset();
$max = osc_login_throttle_max_account();
for ($i = 0; $i < $max; $i++) {
    Reauth::verify($row(), 'wrong');
}
pin("$max failures are counted", $max, $failures());
$blocked = osc_login_throttle_message(LoginThrottle::evaluate('web', 'uma@example.test')['retry_after']);
pin('then the right password is refused with the sign-in form\'s message', $blocked, Reauth::verify($row(), 'right-password'));
pin('...without counting another try', $max, $failures());
pin('the sign-in form is blocked for the account too', LoginThrottle::BLOCKED, LoginThrottle::evaluate('web', 'uma@example.test')['status']);
$admin->query("UPDATE $attempts SET dt_date = DATE_SUB(dt_date, INTERVAL " . (osc_login_throttle_window() + 1) . ' MINUTE)');
pin('once the window ends, the right password passes', '', Reauth::verify($row(), 'right-password'));

$reset();
for ($i = 0; $i < $max; $i++) {
    LoginThrottle::recordFailure('web', 'uma');
}
check('sign-in failures by username use up the same budget', Reauth::verify($row(), 'right-password') !== '');
$reset();

harness_section('The 6.4 class name');

pin('UserReauth::verify() still answers as Reauth', ["Current password doesn't match", ''], [UserReauth::verify($row(), 'wrong'), UserReauth::verify($row(), 'right-password')]);
pin('...with the same context', Reauth::CONTEXT, UserReauth::CONTEXT);

$reset();

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
