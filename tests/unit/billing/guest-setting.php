<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The guest checkout setting: a fresh install has it on, migration 0100 adds it off to an updated
 * site and keeps a stored value, the Shop settings checkbox saves it, and it counts only in a shop.
 * Usage: php tests/unit/billing/guest-setting.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/settings-kit.php';

use mindstellar\admin\form\BillingSettingsScreen;
use mindstellar\billing\GuestOrders;
use mindstellar\database\Connection;
use mindstellar\settings\SettingsPageRegistry;

$admin = api_admin_boot('osc_guest_setting');
scratchdb_pin_site_mode($admin, 'shop');
$p = DB_TABLE_PREFIX;

$stored = static fn (): array => $admin->query("SELECT s_value, e_type FROM {$p}t_preference WHERE s_section = 'osclass' AND s_name = 'billing_guest_checkout'")->fetch_all(MYSQLI_NUM);

Connection::getInstance()->executeScript(scratchdb_install_sql());
seed_locale($admin);
osc_set_preference('language', 'en_US');
osc_reset_preferences();

harness_section('install and update');
pin('a fresh install has guest checkout on', [['1', 'BOOLEAN']], $stored());

$mig = require ABS_PATH . 'oc-includes/osclass/installer/migrations/0100_guest_checkout.php';
$admin->query("DELETE FROM {$p}t_preference WHERE s_section = 'osclass' AND s_name = 'billing_guest_checkout'");
$mig->up(Connection::getInstance());
pin('an updated site without the row gets it off', [['0', 'BOOLEAN']], $stored());
$mig->up(Connection::getInstance());
pin('a second run changes nothing', [['0', 'BOOLEAN']], $stored());
$admin->query("UPDATE {$p}t_preference SET s_value = '1' WHERE s_section = 'osclass' AND s_name = 'billing_guest_checkout'");
$mig->up(Connection::getInstance());
pin('a value the owner saved is kept', [['1', 'BOOLEAN']], $stored());

harness_section('the Shop settings checkbox');
$register = static function (): array {
    $registry = SettingsPageRegistry::getInstance();
    $entries  = new ReflectionProperty($registry, 'entries');
    $all      = $entries->getValue($registry);
    unset($all[BillingSettingsScreen::PAGE_SHOP]);
    $entries->setValue($registry, $all);
    BillingSettingsScreen::registerShop();

    return $registry->fields(BillingSettingsScreen::PAGE_SHOP);
};
$fields = $register();
$field  = $fields[GuestOrders::PREF] ?? [];
pin('the Shop tab has the checkbox', ['checkbox', 'Let shoppers check out without an account'], [$field['type'] ?? null, $field['label'] ?? null]);
check('with no captcha set up, its help names the captcha screen', str_contains((string) ($field['help'] ?? ''), osc_admin_captcha_settings_path()), (string) ($field['help'] ?? ''));

$save = static function (bool $on): void {
    settings_request(['billing_hold_days' => '7', 'billing_card_hold_minutes' => '15', 'billing_open_hold_orders' => '3'] + ($on ? [GuestOrders::PREF => '1'] : []));
    $result = osc_settings_save(BillingSettingsScreen::PAGE_SHOP);
    pin('the save of ' . ($on ? 'on' : 'off') . ' has no errors', [], $result['errors']);
    osc_reset_preferences();
};
$save(false);
pin('unticked saves off', [['0', 'BOOLEAN']], $stored());
pin('and guests may not order', false, GuestOrders::enabled());
$save(true);
pin('ticked saves on', '1', $stored()[0][0] ?? null);
pin('and guests may order in a shop', true, GuestOrders::enabled());

osc_set_preference('site_mode', 'classifieds');
osc_reset_preferences();
pin('a classifieds site takes no guest orders with it on', false, GuestOrders::enabled());
pin('and has no checkbox', false, isset($register()[GuestOrders::PREF]));

exit(harness_result());
