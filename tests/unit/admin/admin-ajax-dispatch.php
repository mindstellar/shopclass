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
 * The admin ajax endpoint keeps its public surface: every action name it has always
 * answered still reaches a handler, the same actions need a CSRF token, a moderator
 * reaches the same few, and an unknown action answers as it always did. The controller
 * is the real one, with its login, moderator and token checks.
 *
 * DB-free.  Usage: php tests/unit/admin/admin-ajax-dispatch.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\admin\ajax\AjaxHandler;
use mindstellar\admin\ajax\AjaxRegistry;

// The harness prints as it goes, so AjaxResponse's headers-already-sent notice is expected.
error_reporting(E_ALL & ~E_USER_NOTICE);
// The toolbar counts comments in the database.
osc_remove_hook('init_admin', '_osc_admin_toolbar_init');
// Draws the custom fields, from tables too.
osc_remove_hook('item_edit', 'osc_meta_edit');

/** Run the endpoint with $query as the request, by an admin, a moderator or nobody ('visitor'); returns its output. */
function ajax_drive(array $query, string $who = 'admin'): string
{
    $_GET = $_REQUEST = $query + array('page' => 'ajax');
    Params::init();
    test_sign_in_admin($who === 'visitor' ? 0 : 1, moderator: $who === 'moderator');
    ob_start();
    (new CAdminAjax())->doModel();

    return (string) ob_get_clean();
}

/** The same in a process of its own, for a request that the product ends with exit. */
function ajax_child(array $query, string $who = 'admin'): string
{
    return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg(json_encode(array($query, $who))));
}

if (isset($argv[1])) {
    echo ajax_drive(...json_decode($argv[1], true)), ' and went on';
    exit(0);
}

$hooks = array();
foreach (array('ajax_admin_ping', 'item_edit') as $hook) {
    osc_add_hook($hook, static function (...$args) use ($hook, &$hooks): void {
        $hooks[] = array($hook, $args);
    });
}

// Every action the endpoint answers; dead ones were removed in 7.1.
$csrf = array(
    'resource_upload', 'save_admin_theme', 'save_sidebar_state',
    'field_categories_post', 'delete_field', 'add_field', 'add_group', 'group_post',
    'delete_group', 'form_set_fields', 'migrate_loose_fields', 'form_builtin_field_post', 'form_builtin_order', 'form_submission_status',
    'form_submission_delete', 'form_submissions_purge', 'enable_category', 'delete_category',
    'edit_category_post', 'category_move', 'category_bulk', 'test_mail', 'test_mail_template', 'order_pages', 'market_refresh',
    'market_install', 'market_update', 'market_detail', 'upgrade', 'upgrade_db',
    'location_stats', 'backup_status', 'market_install_dependency', 'notice_hide', 'notice_show',
);
$open = array(
    'regions', 'cities', 'location_catalog', 'userajax', 'date_format',
    'media_list', 'runhook', 'category_edit_iframe', 'category_delete_preview', 'category_expiry_preview', 'field_categories_iframe',
    'group_categories_iframe', 'form_builtin_field', 'form_preview', 'custom', 'check_version', 'check_languages', 'check_themes',
    'check_plugins', 'country_slug', 'region_slug', 'city_slug', 'location_search',
    'location_record', 'error_permissions', 'settings_index',
);

harness_section('every action still has a handler');
$all = array_merge($csrf, $open);
pin('61 actions, none added or lost', 61, count($all));
$registered = AjaxRegistry::actions();
sort($registered);
$expected = $all;
sort($expected);
pin('the registry holds exactly those actions', $expected, $registered);
foreach ($all as $action) {
    $route = AjaxRegistry::route($action);
    $ok    = $route !== null && is_subclass_of($route['handler'], AjaxHandler::class)
        && (new ReflectionMethod($route['handler'], $route['method']))->isPublic();
    check("$action dispatches to a public handler method", $ok);
}
foreach ($csrf as $action) {
    check("$action needs the CSRF token", (AjaxRegistry::route($action)['csrf'] ?? false) === true);
}
foreach ($open as $action) {
    check("$action needs no token", (AjaxRegistry::route($action)['csrf'] ?? true) === false);
}

harness_section('moderators');
pin('the moderator allow-list is unchanged', array(
    'custom', 'runhook', 'save_admin_theme', 'save_sidebar_state', 'resource_upload', 'media_list',
    'notice_hide', 'notice_show',
), AjaxRegistry::MODERATOR_ACTIONS);
// In a process of its own: without the refusal the token check would end this one.
foreach (array('upgrade', 'market_install', 'delete_category') as $action) {
    pin("a moderator asking for $action is refused", '{"error":"You don\'t have the necessary permissions"} and went on', ajax_child(array('action' => $action), 'moderator'));
}
pin('a moderator may run a hook', array(array('ajax_admin_ping', array())), (ajax_drive(array('action' => 'runhook', 'hook' => 'ping'), 'moderator') === '') ? $hooks : null);

harness_section('dispatch');
Session::getInstance()->_setForm('title', 'typed');
Session::getInstance()->_keepForm('title');
pin('an unknown action answers as before', '{"error":"no action defined"}', ajax_drive(array('action' => 'nope')));
pin('...and the session is still cleaned up', '', Session::getInstance()->_getForm('title'));
pin('a missing action too', '{"error":"no action defined"}', ajax_drive(array()));
pin('an array action is not an action', '{"error":"no action defined"}', ajax_drive(array('action' => array('regions'))));
foreach (array('bulk_actions', 'reinstall_osclass', 'location', 'location_impact', 'fields_order') as $gone) {
    pin("$gone is no longer an action", '{"error":"no action defined"}', ajax_drive(array('action' => $gone)));
}
$refused = '{"error":1,"expired":0,"msg":"Probable invalid request."}';
pin('a token-checked action without a token is refused', $refused, ajax_child(array('action' => 'delete_field', 'id' => '1')));
pin('...as is upgrade_db', $refused, ajax_child(array('action' => 'upgrade_db')));
pin('a visitor is told to sign in again', '{"error":1,"msg":"Session timed out"}', ajax_child(array('action' => 'runhook', 'hook' => 'ping'), 'visitor'));
test_sign_in_admin(1);
$token = test_csrf_fields();
pin('with a token the action runs', '{"done":1,"theme":"dark"}', ajax_drive(array('action' => 'save_admin_theme', 'theme' => 'dark') + $token));
pin('runhook with no hook says so', '{"error":"hook parameter not defined"}', ajax_drive(array('action' => 'runhook')));
$hooks = array();
ajax_drive(array('action' => 'runhook', 'hook' => 'item_edit', 'catId' => '3', 'itemId' => '9'));
pin('runhook item_edit passes both ids', array(array('item_edit', array('3', '9'))), $hooks);

harness_section('custom runs a plugin file as the controller');
mkdir(osc_plugins_path() . 'demo');
file_put_contents(osc_plugins_path() . 'demo/ajax.php', '<?php echo get_class($this), "|", $file;');
pin('the file runs with $this as the controller', 'CAdminAjax|demo/ajax.php', ajax_drive(array('action' => 'custom', 'ajaxfile' => 'demo/ajax.php')));
pin('a missing file is reported', '{"error":"file doesn\'t exist"}', ajax_drive(array('action' => 'custom', 'ajaxfile' => 'demo/none.php')));
pin('a path out of the folder is refused', '{"error":"no valid file"}', ajax_drive(array('action' => 'custom', 'ajaxfile' => '../x.php')));
pin('no file named', '{"error":"no action defined"}', ajax_drive(array('action' => 'custom')));

harness_section('a moderator and the admin files of a plugin');
mkdir(osc_plugins_path() . 'demo/admin');
foreach (array('admin/buyers', 'admin/more', 'list') as $name) {
    file_put_contents(osc_plugins_path() . "demo/$name.php", '<?php echo "opened";');
}
$refused = '{"error":"You don\'t have the necessary permissions"}';
foreach (array('demo/admin/buyers.php', 'demo/admin/more.php') as $file) {
    pin("a moderator is refused: $file", $refused, ajax_drive(array('action' => 'custom', 'ajaxfile' => $file), 'moderator'));
}
pin('an admin opens it', 'opened', ajax_drive(array('action' => 'custom', 'ajaxfile' => 'demo/admin/buyers.php')));
pin('a moderator still opens another file', 'opened', ajax_drive(array('action' => 'custom', 'ajaxfile' => 'demo/list.php'), 'moderator'));
$plugins = static fn (array $pages): array => array_merge($pages, array('plugins'));
osc_add_filter('moderator_access', $plugins);
pin('a moderator given the Plugins screen opens it', 'opened', ajax_drive(array('action' => 'custom', 'ajaxfile' => 'demo/admin/more.php'), 'moderator'));

exit(harness_result());
