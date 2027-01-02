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
 * Alerts on the account menu: a shopper gets it only while following a product (a saved search
 * does not count, nor an unsubscribed alert), and a failed read throws; a classifieds user always gets it.
 * Usage: php tests/unit/user/account-nav-alerts.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

$admin = api_admin_boot('osc_account_nav_alerts');
seed_locale($admin);
$uid = seed_user($admin, 'sam', 'sam@example.test');
test_sign_in_user(User::getInstance()->findByPrimaryKey($uid));

$mode = static function (string $mode): void {
    osc_set_preference('site_mode', $mode);
    osc_reset_preferences();
};
$hasAlerts = static fn (): bool => in_array('opt_alerts', array_column(osc_account_nav_items(), 'class'), true);

harness_section('shop, a shopper');
$mode('shop');
check('not following anything: no Alerts', !$hasAlerts());
Alerts::getInstance()->createAlert($uid, 'sam@example.test', '{"search":1}', 'secret1', 'DAILY');
check('a saved search does not count', !$hasAlerts());
$product = Alerts::getInstance()->createAlert($uid, 'sam@example.test', '{"product":1}', 'secret2', Alerts::PRODUCT);
check('following a product: Alerts', $hasAlerts());
Alerts::getInstance()->unsub((int) $product);
check('unsubscribed again: no Alerts', !$hasAlerts());
$p = DB_TABLE_PREFIX;
$admin->query("RENAME TABLE {$p}t_alerts TO {$p}t_alerts_gone");
try {
    $hasAlerts();
    $thrown = 'nothing';
} catch (\mindstellar\database\DbException $e) {
    $thrown = 'DbException';
} finally {
    $admin->query("RENAME TABLE {$p}t_alerts_gone TO {$p}t_alerts");
}
pin('an alerts read that fails is an error, not a quiet "no alerts"', 'DbException', $thrown);

harness_section('classifieds');
$mode('classifieds');
$other = seed_user($admin, 'kim', 'kim@example.test');
test_sign_in_user(User::getInstance()->findByPrimaryKey($other));
check('a user with no alerts still gets Alerts', $hasAlerts());

exit(harness_result());
