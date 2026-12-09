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
 * System info > Database through the real Tools screen: Repair runs only when something is
 * fixable and no update waits, the old Tools addresses still answer, a restore replaces the
 * tables it brings, and the menu lists only the screens that are left.
 *
 * Usage:  php tests/models/database/admin-database-tab.php
 *         php tests/run-models.php admin-database-tab
 */

// The runner has OC_ADMIN already, and starts this file in a process of its own.
defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

$admin = api_admin_boot('osc_models_admin_database_tab');
$p     = DB_TABLE_PREFIX;
foreach (array('version' => OSCLASS_VERSION, 'admin_theme' => 'modern') as $key => $value) {
    Preference::getInstance()->replace($key, $value);
}
scratchdb_forget_cache();
osc_reset_preferences();
\mindstellar\migration\MigrationRunner::forCore()->baseline();
require_once __DIR__ . '/../../lib/admin-shell.php';
osc_remove_hook('init_admin', '_osc_admin_toolbar_init');
test_sign_in_admin(api_admin_seed_admin($admin, 'boss'));

/** One request to the Tools screen. */
$tools = static function (string $action, array $post = array(), array $query = array()): array {
    return test_admin_request(static fn () => (new class () extends CAdminTools {
        use StopsAtRedirect;
    })->doModel(), 'tools', $action, $post, $query);
};
$database = '?page=tools&action=system-info&tab=database';

harness_section('Repair');
$res = $tools('system-info', array('repair' => '1'), array('tab' => 'database'));
pin('with nothing to fix it does not run, and says so', array($database, array('info:Nothing needs repairing.')), array(
    substr($res['redirect'], (int) strpos($res['redirect'], '?')),
    $res['messages'],
));
$admin->query("DELETE FROM {$p}t_migration ORDER BY s_migration DESC LIMIT 1");
$admin->query("ALTER TABLE {$p}t_country DROP INDEX idx_s_name");
$res = $tools('system-info', array('repair' => '1'), array('tab' => 'database'));
pin('with an update waiting it does not run, and asks for the update first', array($database, array('error:An update is waiting. Run it first: it fixes most of these safely.')), array(
    substr($res['redirect'], (int) strpos($res['redirect'], '?')),
    $res['messages'],
));
$index = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = '{$p}t_country' AND index_name = 'idx_s_name'")->fetch_row()[0];
pin('...and the missing index stays missing', 0, $index());
\mindstellar\migration\MigrationRunner::forCore()->baseline();
$res = $tools('system-info', array('repair' => '1'), array('tab' => 'database'));
check('with nothing waiting it runs, and the index is back', $res['redirect'] === '' && $index() === 1, $res['redirect'] . ' ' . implode(' ', $res['messages']));

harness_section('Old URLs');
pin('database lands on the System info Database tab', $database, substr($tools('database')['redirect'], (int) strpos($tools('database')['redirect'], '?')));
pin('import lands on the Backup and restore page', '?page=tools&action=backup#restore', substr($tools('import')['redirect'], (int) strpos($tools('import')['redirect'], '?')));
foreach (array('upgrade' => 'Upgrade Shopclass', 'backup' => 'Backup and restore') as $action => $title) {
    $res = $tools($action);
    check("action=$action still draws $title", $res['redirect'] === '' && str_starts_with(trim(strip_tags($res['html'])), $title), $res['redirect']);
}

harness_section('Restore');
$admin->query("CREATE TABLE {$p}t_restore_me (id INT PRIMARY KEY)");
$admin->query("INSERT INTO {$p}t_restore_me VALUES (1), (2)");
$dump = fopen('php://memory', 'w+');
fwrite($dump, "CREATE TABLE `{$p}t_restore_me` (id INT PRIMARY KEY);\nINSERT INTO `{$p}t_restore_me` VALUES (7);\n");
rewind($dump);
try {
    \mindstellar\backup\BackupJobs::load(\mindstellar\database\Connection::getInstance(), $dump, static function (): void {
    });
    $error = '';
} catch (RuntimeException $e) {
    $error = $e->getMessage();
}
pin('a restore replaces a table that is there already', array('', array('7')), array($error, array_column($admin->query("SELECT id FROM {$p}t_restore_me")->fetch_all(), 0)));
$admin->query("DROP TABLE {$p}t_restore_me");

harness_section('The Tools menu');
$menu = new AdminMenu();
$menu->init();
$ids = array();
array_walk_recursive($menu->get_array_menu(), static function ($value) use (&$ids): void {
    if (is_string($value) && str_starts_with($value, 'tools_')) {
        $ids[] = $value;
    }
});
check('keeps tools_upgrade', in_array('tools_upgrade', $ids, true), implode(', ', $ids));
check('no longer lists Database', !in_array('tools_database', $ids, true));
check('no longer lists Import data', !in_array('tools_import', $ids, true));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
