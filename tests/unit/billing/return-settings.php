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
 * The return settings on the Shop tab: they save with no row stored before, the days are kept
 * between 0 and 365, the instructions stay plain text and are cut at 1000 characters, a
 * classifieds site has neither, and with invoices off the help line says returns need them.
 * Usage: php tests/unit/billing/return-settings.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/admin-shell.php';
require_once __DIR__ . '/../../lib/settings-kit.php';

use mindstellar\admin\form\BillingSettingsScreen;
use mindstellar\billing\Invoices;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\Returns;
use mindstellar\database\Connection;
use mindstellar\settings\SettingsPageRegistry;

$admin = api_admin_boot('osc_return_setting');
scratchdb_pin_site_mode($admin, 'shop');
$p = DB_TABLE_PREFIX;

Connection::getInstance()->executeScript(scratchdb_install_sql());
seed_locale($admin);
osc_set_preference('language', 'en_US');
osc_reset_preferences();

$stored = static fn (string $name): array => $admin->query("SELECT s_value FROM {$p}t_preference WHERE s_section = 'osclass' AND s_name = '$name'")->fetch_all(MYSQLI_NUM);
$fields = static function (): array {
    $registry = SettingsPageRegistry::getInstance();
    $entries  = new ReflectionProperty($registry, 'entries');
    $all      = $entries->getValue($registry);
    unset($all[BillingSettingsScreen::PAGE_SHOP]);
    $entries->setValue($registry, $all);
    BillingSettingsScreen::registerShop();

    return $registry->fields(BillingSettingsScreen::PAGE_SHOP);
};
$save = static function (array $values): array {
    settings_request(['billing_hold_days' => '7', 'billing_card_hold_minutes' => '15', 'billing_open_hold_orders' => '3'] + $values);
    $result = osc_settings_save(BillingSettingsScreen::PAGE_SHOP);
    osc_reset_preferences();

    return $result['errors'];
};

harness_section('the fields');
pin('a fresh install has no row for either', [[], []], [$stored(ReturnPolicy::DAYS_PREF), $stored(ReturnPolicy::NOTE_PREF)]);
pin('and returns are off', [0, false], [ReturnPolicy::days(), ReturnPolicy::enabled()]);
$shop = $fields();
pin('the Shop tab has the days as a number and the instructions as a text area', ['number', 'Days to ask for a return', 'textarea', 'Return instructions'], [
    $shop[ReturnPolicy::DAYS_PREF]['type'] ?? null,
    $shop[ReturnPolicy::DAYS_PREF]['label'] ?? null,
    $shop[ReturnPolicy::NOTE_PREF]['type'] ?? null,
    $shop[ReturnPolicy::NOTE_PREF]['label'] ?? null,
]);
check('the days field is 0 to 365 and starts at 0', ($shop[ReturnPolicy::DAYS_PREF]['min'] ?? null) === 0 && ($shop[ReturnPolicy::DAYS_PREF]['max'] ?? null) === 365 && ($shop[ReturnPolicy::DAYS_PREF]['default'] ?? null) === 0);

harness_section('saving with no row stored');
pin('the days save', [[], [['14']]], [$save([ReturnPolicy::DAYS_PREF => '14']), $stored(ReturnPolicy::DAYS_PREF)]);
pin('and turn returns on', [14, true], [ReturnPolicy::days(), ReturnPolicy::enabled()]);
$save([ReturnPolicy::DAYS_PREF => '9999']);
pin('9999 is kept at 365', 365, ReturnPolicy::days());
$save([ReturnPolicy::DAYS_PREF => '-5']);
pin('below zero is kept at 0, which is off', [0, false], [ReturnPolicy::days(), ReturnPolicy::enabled()]);
$save([ReturnPolicy::DAYS_PREF => 'soon']);
pin('a word is 0', 0, ReturnPolicy::days());
$save([ReturnPolicy::DAYS_PREF => '30']);
pin('30 days stay 30', 30, ReturnPolicy::days());

harness_section('the instructions');
$errors = $save([ReturnPolicy::NOTE_PREF => "Send to <b>Unit 4</b> & \"quote\" #1\r\nwithin 7 days"]);
pin('they save with no errors as plain text: tags dropped, & and quotes as typed, plain line breaks', [[], "Send to Unit 4 & \"quote\" #1\nwithin 7 days"], [$errors, Returns::instructions()]);
$save([ReturnPolicy::NOTE_PREF => str_repeat('é', 1200)]);
pin('they are cut at 1000 characters', 1000, mb_strlen(Returns::instructions()));
$save([ReturnPolicy::NOTE_PREF => "A\x00B\x07C"]);
pin('control characters are dropped', 'ABC', Returns::instructions());
$save([ReturnPolicy::NOTE_PREF => 'Pay & wait']);
osc_set_preference(ReturnPolicy::NOTE_PREF, '<b>kept</b> & more');
$page = settings_page_html(BillingSettingsScreen::PAGE_SHOP);
check('the settings page draws a stored value escaped, once', str_contains($page, '&lt;b&gt;kept&lt;/b&gt; &amp; more') && !str_contains($page, '<b>kept</b>') && !str_contains($page, '&amp;amp;'));
check('the instructions box has a length limit', str_contains($page, 'maxlength="1000"'));

harness_section('invoices');
check('with invoices on the help line does not mention them', !str_contains($page, 'Invoices are off'));
osc_set_preference(Invoices::PREF_ON, '0', 'osclass', 'BOOLEAN');
osc_reset_preferences();
$fields();
$page = settings_page_html(BillingSettingsScreen::PAGE_SHOP);
check('with invoices off it says a return needs one', str_contains($page, 'Invoices are off, and a return needs one'));
osc_set_preference(Invoices::PREF_ON, '1', 'osclass', 'BOOLEAN');
osc_reset_preferences();

harness_section('classifieds');
osc_set_preference('site_mode', 'classifieds');
osc_reset_preferences();
$classifieds = $fields();
pin('a classifieds site has neither', [false, false], [isset($classifieds[ReturnPolicy::DAYS_PREF]), isset($classifieds[ReturnPolicy::NOTE_PREF])]);
osc_set_preference('site_mode', 'shop');

exit(harness_result());
