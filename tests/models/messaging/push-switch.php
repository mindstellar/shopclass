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
 * The browser-notifications switch: shipped off, on the users settings screen, added by migration 0087,
 * and the HTTPS line of System info.
 * Usage: php tests/models/messaging/push-switch.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\admin\form\UserSettingsScreen;
use mindstellar\database\Connection;
use mindstellar\settings\SettingsPageRegistry;

$admin = api_admin_boot('osc_models_push_switch');
$conn  = Connection::getInstance();
$p     = DB_TABLE_PREFIX;

$switch = static function () use ($admin, $p): ?string {
    $row = $admin->query("SELECT s_value FROM {$p}t_preference WHERE s_name = 'enabled_push'")->fetch_row();

    return $row ? (string) $row[0] : null;
};
$migrate = static function () use ($conn) {
    (require ABS_PATH . 'oc-includes/osclass/installer/migrations/0087_push.php')->up($conn);
};

harness_section('fresh install');
$conn->executeScript(scratchdb_install_sql());
pin('basic_data.sql ships the switch off', '0', $switch());

harness_section('migration 0087');
$admin->query("DELETE FROM {$p}t_preference WHERE s_name = 'enabled_push'");
pin('an upgraded site has no row', null, $switch());
$migrate();
pin('the migration adds it off', '0', $switch());
$admin->query("UPDATE {$p}t_preference SET s_value = '1' WHERE s_name = 'enabled_push'");
$migrate();
pin('a re-run leaves a switch turned on', '1', $switch());

harness_section('settings screen');
$fields = SettingsPageRegistry::getInstance()->fields(UserSettingsScreen::register());
check('the users page has the checkbox id enabled_push', isset($fields['enabled_push']) && ($fields['enabled_push']['id'] ?? '') === 'enabled_push');
check('with the HTTPS hint', str_contains((string) ($fields['enabled_push']['help'] ?? ''), 'Needs HTTPS'));

harness_section('System info');
foreach (array('https://shop.example/' => true, 'http://shop.example/' => false, 'http://localhost/' => true) as $url => $secure) {
    $site = static fn (): string => $url;
    osc_add_filter('base_url', $site);
    pin("System info checks HTTPS for $url with the rule osc_push_enabled() uses", $secure, \mindstellar\admin\SystemEnvironment::read(false, true)['push']['https']);
    osc_remove_filter('base_url', $site);
}

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
