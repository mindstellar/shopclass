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
 * Every admin action that changes something refuses a request without the CSRF token, and changes
 * no table and no file. The actions are the controllers' own lists, so a new one is checked too
 * unless it is named below as one that only shows a page.
 *
 * DB-backed.  Usage: php tests/unit/admin/admin-token-required.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

define('SCRATCH', scratchdb_name('osc_admin_token_required'));
const ID      = 1;

/** Controller => its page, the actions that only show something, and those that answer with JSON. */
const SCREENS = array(
    'CAdminAdmins'       => array('admins', array('add', 'edit'), array()),
    'CAdminUsers'        => array('users', array('create', 'edit', 'settings', 'alerts', 'ban', 'edit_ban_rule', 'create_ban_rule'), array()),
    // admin_post runs a plugin's own hook, and the plugin checks the token.
    'CAdminPlugins'      => array('plugins', array('add', 'admin', 'admin_post', 'renderplugin', 'configure'), array()),
    'CAdminAppearance'   => array('appearance', array('add', 'widgets', 'edit_widget', 'customise', 'menus', 'dependencies', 'render'), array('widget_create_post', 'widget_move_post', 'reorder_widgets_post', 'widget_toggle_post', 'customise_draft_post', 'customise_publish_post', 'customise_discard_post')),
    'CAdminPages'        => array('pages', array('add', 'edit', 'blocks'), array('blocks_draft_post', 'blocks_publish_post', 'blocks_discard_post')),
    'CAdminItems'        => array('items', array('item_edit', 'post', 'settings', 'items_reported'), array()),
    'CAdminItemComments' => array('comments', array('comment_edit'), array()),
    'CAdminLanguages'    => array('languages', array('add', 'published', 'edit'), array()),
    'CAdminMessages'     => array('messages', array('', 'reported', 'thread', 'settings'), array()),
    'CAdminTools'        => array('tools', array('import', 'category', 'locations', 'upgrade', 'version', 'cache', 'jobs', 'backup', 'cleanup', 'logs', 'database', 'system-info'), array()),
);

$admin = scratchdb_session(SCRATCH);
seed_locale($admin);
seed_locale($admin, 'fr_FR', 'French');
seed_currency($admin);
foreach (array('version' => OSCLASS_VERSION, 'billing_enabled' => '1', 'billing_currency' => 'USD', 'messaging_enabled' => '1') as $name => $value) {
    osc_set_preference($name, $value);
}
$me = seed_admin($admin, 'ada');
test_sign_in_admin($me);
$_SERVER['REQUEST_METHOD'] = 'POST';

// One row or folder for each action to change; on a new site they all have the id 1, but for the admin.
$user = seed_user($admin, 'sue', 'sue@example.test');
$item = seed_item($admin, seed_category($admin, 'Bikes'), $user, 'Red bike', 10);
$ids  = array($user, $item, seed_comment($admin, $item), seed_ban_rule($admin, 'rule', '1.2.3.4'), seed_alert($admin, 'alert@example.test', array('fk_i_user_id' => $user)), seed_page($admin, 'about', 'About us'), seed_widget($admin, 'home'));
pin('each row has the id the requests name', array(ID), array_values(array_unique($ids)));
$bob   = seed_admin($admin, 'bob');
$order = seed_order($user, array(array('title' => 'Tee', 'amount' => 10000000)));
foreach (array(osc_plugins_path() . 'demo/', osc_themes_path() . 'demo/') as $dir) {
    mkdir($dir);
    file_put_contents($dir . 'index.php', "<?php\n/*\nPlugin Name: Demo\nTheme Name: Demo\nVersion: 1.0.0\n*/\n");
}
$fields = array('plugin' => 'demo/index.php', 'theme' => 'demo', 'webtheme' => 'demo', 'code' => 'fr_FR', 's_name' => 'Changed', 'title' => 'Changed', 'value' => '1', 'mode' => 'on');

/** What every table and file of the site is now. */
$state = static function () use ($admin): array {
    static $tables = null;
    $tables ??= implode(', ', array_column($admin->query('SHOW TABLES')->fetch_all(), 0));
    $files    = array();
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(osc_content_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        $files[] = $file->getPathname() . ' ' . $file->getSize();
    }
    sort($files);

    return array_column($admin->query("CHECKSUM TABLE $tables")->fetch_all(), 1, 0) + array('files' => $files);
};
// An admin page may write the review counts snapshot on its first read; that is not a change made by the action.
\mindstellar\admin\review\ReviewQueue::getInstance()->counts();
$before  = $state();
$changed = static fn (): array => array_keys(array_filter($state(), static fn ($now, string $name): bool => $now !== $before[$name], ARRAY_FILTER_USE_BOTH));
$refused = array(array('error:Probable invalid request.'), array());

foreach (SCREENS as $class => [$page, $reads, $json]) {
    harness_section($class);
    $actions = array_keys((new ReflectionClassConstant($class, 'ACTIONS'))->getValue());
    pin('the actions named here exist', array(), array_diff(array_merge($reads, $json), $actions));
    $id = (string) ($class === 'CAdminAdmins' ? $bob : ID);
    foreach (array_diff($actions, $reads) as $action) {
        if (in_array($action, $json, true)) {
            // The answer is JSON and ends the process.
            $out = (string) shell_exec(implode(' ', array_map('escapeshellarg', array(PHP_BINARY, __DIR__ . '/../../lib/page-blocks-refused-child.php', SCRATCH, (string) $me, $page, $action, (string) ID))) . ' 2>&1');
            pin("$action without the token", array('{"error":1,"expired":0,"msg":"Probable invalid request."}', array()), array($out, $changed()));
            continue;
        }
        $r = test_admin_request(static fn () => (new $class())->doModel(), $page, $action, array('id' => $id) + $fields, token: false);
        pin("$action without the token", $refused, array($r['messages'], $changed()));
        // Lists of rows are another path in some of them.
        $r = test_admin_request(static fn () => (new $class())->doModel(), $page, $action, array('id' => array($id), 'alert_id' => array((string) ID), 'plugin' => array('demo/index.php')) + $fields, token: false);
        pin("$action with a list, without the token", $refused, array($r['messages'], $changed()));
    }
}

harness_section('more than one change behind an action');
foreach (array(
    array('CAdminTools', 'tools', 'maintenance', array('mode' => 'off')),
    array('CAdminTools', 'tools', 'maintenance', array('mode' => 'save')),
    array('CAdminTools', 'tools', 'upgrade', array('confirm' => 'true')),
    array('CAdminTools', 'tools', 'system-info', array('tab' => 'database', 'upgrade' => '1')),
    array('CAdminTools', 'tools', 'system-info', array('tab' => 'database', 'repair' => '1')),
    array('CAdminTools', 'tools', 'system-info', array('tab' => 'database', 'facet_rebuild' => '1')),
    array('CAdminPlugins', 'plugins', 'a_plugins_own', array('plugin' => array('demo/index.php'))),
) as [$class, $page, $action, $post]) {
    $r = test_admin_request(static fn () => (new $class())->doModel(), $page, $action, $post, token: false);
    pin("$action " . json_encode($post) . ' without the token', $refused, array($r['messages'], $changed()));
}

harness_section('CAdminEmails');
$r = test_admin_request(static fn () => (new CAdminEmails())->doModel(), 'emails', 'edit_post', array('id' => (string) ID, 'en_US#s_title' => 'Changed', 'en_US#s_text' => 'Changed'), token: false);
pin('edit_post without the token', $refused, array($r['messages'], $changed()));

harness_section('CAdminBilling');
$posts = array('order_paid', 'order_ship', 'order_processing', 'order_shipment', 'order_shipment_tracking', 'order_packed', 'order_tracking', 'order_delivered', 'order_cancel', 'order_refund', 'order_refund_gateway', 'order_refund_part', 'wallet_adjust', 'package_post', 'package_delete');
foreach ($posts as $action) {
    $r = test_admin_request(static fn () => (new CAdminBilling())->doModel(), 'billing', $action, array('id' => (string) $order->getId(), 'userId' => (string) ID, 'amount' => '5', 'note' => 'x', 'name' => 'x'), token: false);
    pin("$action without the token", $refused, array($r['messages'], $changed()));
}

exit(harness_result());

/* file end: ./tests/unit/admin/admin-token-required.php */
