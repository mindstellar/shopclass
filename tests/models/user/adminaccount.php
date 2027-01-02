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
 * AdminPassword::rehash() and issueReset() and AdminStore::delete(), the writes the admin
 * sign-in, recovery and Admins screens make.
 *
 * Usage:  php tests/models/user/adminaccount.php      (standalone, own scratch database)
 *         php tests/run-models.php adminaccount  (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\auth\AdminPassword;
use mindstellar\auth\AdminStore;
use mindstellar\auth\AuthStamp;
use mindstellar\security\ActionToken;
use mindstellar\security\SignedPayload;

$admin = scratchdb_session('osc_models_adminaccount');
$table = DB_TABLE_PREFIX . 't_admin';

$admin->query("INSERT INTO $table (pk_i_id, s_name, s_username, s_password, s_email, s_secret) VALUES (5, 'A', 'alpha', 'old', 'a@example.test', 'none')");
$row = static fn (int $id = 5): ?array => $admin->query("SELECT * FROM $table WHERE pk_i_id = $id")->fetch_assoc();

harness_section('Rehash on sign-in');

$stamp = AuthStamp::of($row());
$hash  = AdminPassword::rehash(5, 'right-password');
check('the returned hash matches the password', osc_verify_password('right-password', $hash));
pin('the stored hash is the returned one', $hash, $row()['s_password']);
pin('the admin is not signed out elsewhere', $stamp, AuthStamp::of($row()));
check('an unknown admin still gets a hash', osc_verify_password('x', AdminPassword::rehash(999999, 'x')));

harness_section('Password reset code');

$code = AdminPassword::issueReset(5);
pin('only its fingerprint is stored', ActionToken::hash($code), $row()['s_secret']);
pin('the password is left alone', $hash, $row()['s_password']);
pin('the admin is not signed out elsewhere', $stamp, AuthStamp::of($row()));
pin('the link finds the admin', '5', (string) (AdminPassword::findByReset(5, $code)['pk_i_id'] ?? ''));
pin('not another admin', false, AdminPassword::findByReset(6, $code));
$old = SignedPayload::pack('admin-reset', ['c' => 'x'], AdminPassword::RESET_TTL, 0, time() - AdminPassword::RESET_TTL - 5);
$admin->query("UPDATE $table SET s_secret = '" . ActionToken::hash($old) . "' WHERE pk_i_id = 5");
pin('a link more than a day old finds nobody', false, AdminPassword::findByReset(5, $old));
$admin->query("UPDATE $table SET s_secret = '" . ActionToken::hash('plain') . "' WHERE pk_i_id = 5");
pin('nor does a code with no date', false, AdminPassword::findByReset(5, 'plain'));
check('a second request replaces the code', AdminPassword::issueReset(5) !== $code && $row()['s_secret'] !== ActionToken::hash($code));
$code = AdminPassword::issueReset(5);
AdminPassword::set(5, 'changed-elsewhere');
pin('a password change ends the link', false, AdminPassword::findByReset(5, $code));
$code = AdminPassword::issueReset(5);
$admin->query("UPDATE $table SET s_email = 'moved@example.test' WHERE pk_i_id = 5");
pin('so does a new e-mail address', false, AdminPassword::findByReset(5, $code));

harness_section('Delete');

$admin->query("INSERT INTO $table (pk_i_id, s_name, s_username, s_password, s_email) VALUES (6, 'B', 'beta', 'x', 'b@example.test'), (7, 'C', 'gamma', 'x', 'c@example.test')");
pin('an empty list is false, as deleteBatch() returned', false, AdminStore::delete([]));
pin('a nested array is refused, never cast to id 1', false, AdminStore::delete([['x']]));
pin('an unknown id deletes nothing', 0, AdminStore::delete(['999']));
pin('string ids from the request delete those rows', 2, AdminStore::delete(['6', '7']));
pin('...and only those', [true, null, null], [$row(5) !== null, $row(6), $row(7)]);

$admin->query("INSERT INTO $table (pk_i_id, s_name, s_username, s_password, s_email) VALUES (1, 'R', 'root', 'x', 'r@example.test'), (8, 'D', 'delta', 'x', 'd@example.test')");
// The admin screens send an older stored version to the upgrade page.
Preference::getInstance()->set('version', OSCLASS_VERSION);
test_sign_in_admin(5);
$screen = static fn (array $ids): array => test_admin_request(static fn () => (new class () extends CAdminAdmins {
    use StopsAtRedirect;
})->doModel(), 'admins', 'delete', ['id' => $ids])['messages'];
pin('the Admins screen deletes through AdminStore::delete()', [['error:' . _m("The admin couldn't be deleted")], true, ['ok:' . _m('Admin deleted')], null], [
    $screen([['x']]), $row(1) !== null, $screen(['8']), $row(8),
]);
test_sign_in_admin(0);
$_GET = $_POST = $_REQUEST = [];
Params::init();
$login = (string) file_get_contents(ABS_PATH . 'oc-includes/osclass/classes/controller/admin/CAdminLogin.php');
check('the sign-in screen writes t_admin only through the auth module', !str_contains($login, 'Admin::getInstance()->update('));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
