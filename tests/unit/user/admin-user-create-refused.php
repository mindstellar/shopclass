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
 * Admin Add user: a refused save goes back to the Add user form with what was typed kept,
 * and the message names the rule.
 * DB-backed. Usage: php tests/unit/user/admin-user-create-refused.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

$admin = scratchdb_session('osc_admin_user_create_refused');
osc_set_preference('version', OSCLASS_VERSION);
osc_set_preference('username_blacklist', 'admin,user');
test_sign_in_admin(seed_admin($admin, 'ada'));

/** @return array{messages:array,redirect:string} */
function drive(array $fields): array
{
    return test_admin_request(static function (): void {
        (new class () extends CAdminUsers {
            use StopsAtRedirect;
        })->doModel();
    }, 'users', 'create_post', $fields);
}

$base = 'http://localhost/oc-admin/index.php?page=users';

harness_section('a reserved username');
$r = drive(['s_name' => 'Sam', 's_username' => 'admin', 's_email' => 'sam@example.test', 's_password' => 'longenough1', 's_password2' => 'longenough1']);
pin('goes back to the Add user form', $base . '&action=create', $r['redirect']);
check('the message says the name is reserved', str_contains(json_encode($r['messages']), 'That username is reserved. Choose another.'));
pin('the typed username is kept', 'admin', Session::getInstance()->_getForm('user_s_username'));
pin('and the typed name', 'Sam', Session::getInstance()->_getForm('user_s_name'));

exit(harness_result());
