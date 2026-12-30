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
 * A new password, set by the user or by an admin, ends an open reset link.
 *
 * Usage:  php tests/models/password-change.php      (standalone, own scratch database)
 *         php tests/run-models.php password-change  (as part of the suite)
 */

if (!function_exists('_m')) {
    function _m($text)
    {
        return $text;
    }
}

require_once __DIR__ . '/../lib/scratchdb.php';
require_once __DIR__ . '/../lib/harness.php';

$admin = scratchdb_session('osc_models_password_change');
require_once __DIR__ . '/../lib/action-standins.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hMessages.php';
if (!defined('OSC_DEBUG')) {
    define('OSC_DEBUG', false);
}
if (!function_exists('osc_user_profile_url')) {
    function osc_user_profile_url()
    {
        return WEB_PATH;
    }
}

$p    = DB_TABLE_PREFIX;
$uma  = seed_user($admin, 'uma', 'uma@example.test');
$hash = $admin->real_escape_string(osc_hash_password('right-password'));
$admin->query("UPDATE {$p}t_user SET s_password = '$hash', b_active = 1, b_enabled = 1 WHERE pk_i_id = $uma");
$stored = static fn (): array => $admin->query("SELECT s_password, s_pass_code FROM {$p}t_user WHERE pk_i_id = $uma")->fetch_assoc();
$opens  = static fn (string $code): bool => (bool) User::newInstance()->findByIdPasswordSecret($uma, $code);
$_SESSION = $_SESSION ?? array();
Session::newInstance()->_set('userId', (string) $uma);

harness_section('The user changes the password');
$code = User::newInstance()->issuePassCode($uma, User::PASS_CODE_RESET);
pin('the link works first', true, $opens($code));
$csrf = new \mindstellar\Csrf();
$_SERVER['REMOTE_ADDR'] = '203.0.113.79';
$_POST = $_REQUEST = array(
    'CSRFName'  => $csrf->getCsrfTokenName(), 'CSRFToken' => $csrf->getCsrfTokenValue(),
    'password'  => 'right-password', 'new_password' => 'new-password', 'new_password2' => 'new-password',
);
Params::init();
$page = new class () extends CWebUser {
    public function __construct()
    {
        $this->action = 'change_password_post';
    }

    public function redirectTo($url, $code = null)
    {
        throw new RuntimeException('redirect');
    }
};
try {
    $page->doModel();
} catch (RuntimeException $e) {
}
pin('the new password is stored', true, osc_verify_password('new-password', $stored()['s_password']));
pin('the link no longer works', false, $opens($code));

harness_section('An admin sets the password');
$code  = User::newInstance()->issuePassCode($uma, User::PASS_CODE_RESET);
$_POST = $_REQUEST = array('s_name' => 'Uma', 's_email' => 'uma@example.test', 's_username' => 'uma', 's_password' => 'admin-password', 's_password2' => 'admin-password');
Params::init();
$input = (new UserActions(true))->prepareData(false);
User::newInstance()->update($input, array('pk_i_id' => $uma));
pin('the new password is stored', true, osc_verify_password('admin-password', $stored()['s_password']));
pin('the link no longer works', false, $opens($code));

$code = User::newInstance()->issuePassCode($uma, User::PASS_CODE_RESET);
unset($_POST['s_password'], $_POST['s_password2'], $_REQUEST['s_password'], $_REQUEST['s_password2']);
Params::init();
User::newInstance()->update((new UserActions(true))->prepareData(false), array('pk_i_id' => $uma));
pin('a save without a new password keeps the link', true, $opens($code));

harness_section('An admin changes the e-mail');
$save = static function (string $email) use ($uma): void {
    $_POST = $_REQUEST = array('s_name' => 'Uma', 's_email' => $email, 's_username' => 'uma', 'b_active' => '1', 'b_enabled' => '1');
    Params::init();
    (new UserActions(true))->edit($uma);
};
$save('uma@example.test');
pin('the same address keeps the link', true, $opens($code));
$save('uma-moved@example.test');
pin('a new address ends it', false, $opens($code));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
