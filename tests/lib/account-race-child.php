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
 * One account write for tests/unit/user/account-race.php. Prints "ok", or "threw" and the error;
 * "if-match" prints the status of the API's answer.
 *
 * Usage:  php tests/lib/account-race-child.php <database> <profile|edit-block|edit-activate|if-match|disable|delete|confirm> <user id>
 */

require_once __DIR__ . '/boot.php';
require_once __DIR__ . '/scratchdb.php';
require_once __DIR__ . '/api-admin-kit.php';

[, $database, $action, $userId] = $argv;
$admin = scratchdb_bootstrap($database);
$admin->select_db($database);
api_admin_env();
foreach (['enabled_users' => '1', 'language' => 'en_US'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
$_COOKIE['oc_userLocale'] = 'en_US';

use mindstellar\auth\Actor;
use mindstellar\user\AccountService;

$service = new AccountService();
$staff   = Actor::admin(1);
try {
    switch ($action) {
        case 'profile':
            $service->update((int) $userId, ['s_name' => 'Renamed', 's_username' => 'renamed', 's_email' => 'sue@example.test'], $staff);
            break;
        case 'edit-block':
            $service->update((int) $userId, ['s_name' => 'Kim', 's_username' => 'kim', 's_email' => 'kim@example.test', 'b_active' => 1], $staff);
            break;
        case 'edit-activate':
            $service->update((int) $userId, ['s_name' => 'Max', 's_username' => 'max', 's_email' => 'max@example.test', 'b_enabled' => 1, 'b_active' => 1], $staff);
            break;
        case 'if-match':
            $call = api_admin_caller();
            $key  = api_admin_key(1);
            $etag = (string) $call('GET', 'admin/users/' . $userId, null, $key)->header('ETag');
            echo $call('PATCH', 'admin/users/' . $userId, ['blocked' => true], $key, ['If-Match' => $etag])->status() . "\n";
            exit(0);
        case 'disable':
            $service->disable((int) $userId, $staff);
            break;
        case 'delete':
            $service->delete((int) $userId, $staff);
            break;
        case 'confirm':
            $service->confirm((int) $userId, 'code');
            break;
    }
    echo "ok\n";
} catch (Throwable $e) {
    echo 'threw ' . get_class($e) . ': ' . $e->getMessage() . "\n";
}
