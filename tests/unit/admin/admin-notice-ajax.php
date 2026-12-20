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
 * The notice_hide and notice_show endpoints: POST and CSRF only, the admin from the session,
 * a moderator kept off admin-only rows, and the reply shape. DB-free, the real controller and service.
 *
 * Usage: php tests/unit/admin/admin-notice-ajax.php
 */

declare(strict_types=1);

use mindstellar\admin\AdminNotice;
use mindstellar\admin\AdminNoticeFeed;
use mindstellar\admin\AdminNotices;
use mindstellar\admin\AdminNoticeStore;
use mindstellar\admin\ajax\AjaxRegistry;
use mindstellar\model\KeyValue;

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/fake-key-value.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

// The harness prints as it goes, so AjaxResponse's headers-already-sent notice is expected.
error_reporting(E_ALL & ~E_USER_NOTICE);
// The toolbar counts comments in the database.
osc_remove_hook('init_admin', '_osc_admin_toolbar_init');

/** What is stored for the bell, by key. */
function stored_rows(): array
{
    return KeyValue::$rows['admin_notice'] ?? [];
}

/** Core's own checks are not in play here. */
final class NoChecks extends AdminNoticeFeed
{
    public function notices(AdminNoticeStore $s, int $admin, bool $moderator, int $now): array
    {
        return [[], true];
    }
}

/** A new service, as each request has. */
function notice_service(): AdminNotices
{
    $service = new AdminNotices(new AdminNoticeStore(), new NoChecks(), null, true);
    test_instance(AdminNotices::class, $service);

    return $service;
}

function notice_reset(): void
{
    KeyValue::$rows = [];
    $service        = notice_service();
    $service->add(new AdminNotice('backups_open', 'error', 'Backups are open.', 'Detail.', '?page=tools', 'Open', 'tools', 'tools_backup'));
    $service->add(new AdminNotice('admin_only', 'warning', 'Debug is on.', moderator: false));
    $service->add(new AdminNotice('for_mods', 'warning', 'Check your sign-in.', moderator: true));
    notice_service();
}

/** Run the endpoint as a signed-in admin, with this token or a good one; returns its output. */
function notice_drive(string $action, array $params, string $method = 'POST', int $admin = 5, bool $moderator = false, ?array $token = null): string
{
    test_sign_in_admin($admin, $moderator);
    if ($token === null) {
        $token = test_csrf_fields();
    }
    $params                   += $token;
    $_SERVER['REQUEST_METHOD'] = $method;
    $_GET                      = ['page' => 'ajax', 'action' => $action] + ($method === 'GET' ? $params : []);
    $_POST                     = $method === 'POST' ? $params : [];
    $_REQUEST                  = $_GET + $_POST;
    Params::init();
    ob_start();
    (new CAdminAjax())->doModel();

    return (string) ob_get_clean();
}

/** The hides in the store. */
function snoozed(): array
{
    return array_values(array_filter(array_keys(stored_rows()), static fn (string $key): bool => str_starts_with($key, 'snooze:')));
}

// The HTTP status is only set before any output, so it is read in a process of its own.
if (($argv[1] ?? '') === 'status') {
    notice_reset();
    notice_service()->add(new AdminNotice('disk_full', 'error', 'Disk is full.', level: 'critical'));
    notice_service();
    http_response_code(200);
    notice_drive('notice_hide', ['id' => (string) $argv[2]]);
    echo http_response_code();
    exit(0);
}
$status = static fn (string $id): string => (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' status ' . escapeshellarg($id) . ' 2>/dev/null');

// A refused token ends the request with exit, so it runs in a process of its own.
if (isset($argv[1])) {
    register_shutdown_function(static function (): void {
        echo ' hidden: ', count(snoozed());
    });
    notice_reset();
    echo notice_drive('notice_hide', ['id' => 'backups_open'], token: json_decode($argv[1], true));
    exit(0);
}
$refused = static fn (?array $token): string => (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg((string) json_encode($token)));

harness_section('the actions are registered');
foreach (['notice_hide', 'notice_show'] as $action) {
    check("$action needs the CSRF token", (AjaxRegistry::route($action)['csrf'] ?? false) === true);
    check("$action is open to moderators", AjaxRegistry::moderatorMay($action));
}

harness_section('refused requests');
notice_reset();
pin('no token: refused', '{"error":1,"expired":0,"msg":"Probable invalid request."} hidden: 0', $refused([]));
pin('wrong token: refused', '{"error":1,"expired":0,"msg":"Invalid CSRF token."} hidden: 0', $refused(['CSRFName' => 'CSRF1_1', 'CSRFToken' => 'bad']));
check('a good token: hidden', str_ends_with($refused(null), ' hidden: 1'));
$get = json_decode(notice_drive('notice_hide', ['id' => 'backups_open'], 'GET'), true);
check('GET with a good token: refused', is_array($get) && isset($get['error']) && !isset($get['ok']), json_encode($get));
pin('...and nothing was hidden', [], snoozed());

harness_section('hide and show');
notice_reset();
$reply = json_decode(notice_drive('notice_hide', ['id' => 'backups_open']), true);
pin('hide works', 1, $reply['ok'] ?? null);
pin('the count drops', 2, $reply['count'] ?? null);
pin('no action row is left', 0, $reply['action'] ?? null);
pin('one is hidden', 1, $reply['hidden'] ?? null);
pin('the bell name is rebuilt', 'Notices, 2 notices', $reply['name'] ?? null);
check('the panel has the hidden list', str_contains((string) ($reply['panel'] ?? ''), 'data-osc-notice-show="backups_open"'));
check('the row left the active list', !str_contains((string) ($reply['panel'] ?? ''), 'data-osc-notice-hide="backups_open"'));
pin('the reply carries no sidebar marks', false, isset($reply['marks']));
check('the snooze is keyed by the session admin', isset(stored_rows()['snooze:5:backups_open']));

notice_service();
$other = json_decode(notice_drive('notice_show', ['id' => 'backups_open'], 'POST', 9), true);
pin('another admin cannot show it', 0, $other['ok'] ?? null);
check('...and the row stays hidden', isset(stored_rows()['snooze:5:backups_open']));

notice_service();
$shown = json_decode(notice_drive('notice_show', ['id' => 'backups_open']), true);
pin('show works', 1, $shown['ok'] ?? null);
check('the snooze is gone', !isset(stored_rows()['snooze:5:backups_open']));

harness_section('rows that are not there');
notice_reset();
$missing = json_decode(notice_drive('notice_hide', ['id' => 'nope']), true);
pin('an unknown id is not hidden', 0, $missing['ok'] ?? null);
check('...the panel still comes back', is_string($missing['panel'] ?? null));
pin('an array id is not an id', 0, json_decode(notice_drive('notice_hide', ['id' => ['backups_open']]), true)['ok'] ?? null);

harness_section('moderators');
notice_reset();
$mod = json_decode(notice_drive('notice_hide', ['id' => 'backups_open'], 'POST', 7, true), true);
pin('a moderator cannot hide an admin-only row', 0, $mod['ok'] ?? null);
pin('...no snooze is written', false, isset(stored_rows()['snooze:7:backups_open']));
check('...the panel shows only their row', str_contains((string) $mod['panel'], 'for_mods') && !str_contains((string) $mod['panel'], 'backups_open'));

notice_service();
$mine = json_decode(notice_drive('notice_hide', ['id' => 'for_mods'], 'POST', 7, true), true);
pin('a moderator can hide their own row', 1, $mine['ok'] ?? null);

harness_section('critical notices');
notice_reset();
notice_service()->add(new AdminNotice('disk_full', 'error', 'Disk is full.', level: 'critical'));
notice_service();
$crit = json_decode(notice_drive('notice_hide', ['id' => 'disk_full']), true);
pin('a critical hide is refused', 0, $crit['ok'] ?? null);
pin('...with the reason', 'critical', $crit['reason'] ?? null);
pin('...and HTTP 403', '403', $status('disk_full'));
pin('a normal hide is HTTP 200', '200', $status('backups_open'));
check('...and an error text', is_string($crit['error'] ?? null) && $crit['error'] !== '');
pin('...no snooze is written', [], snoozed());
pin('the reply counts critical notices', 1, $crit['critical'] ?? null);
check('the critical row is still in the panel', str_contains((string) ($crit['panel'] ?? ''), 'disk_full'));
check('...with no Hide control', !str_contains((string) ($crit['panel'] ?? ''), 'data-osc-notice-hide="disk_full"'));
notice_service();
$ok = json_decode(notice_drive('notice_hide', ['id' => 'backups_open']), true);
pin('a normal hide still works beside it', 1, $ok['ok'] ?? null);
pin('...and keeps the critical count', 1, $ok['critical'] ?? null);
check('no reason on a normal hide', !isset($ok['reason']));

harness_section('theme parts');
$dir = AdminThemes::getInstance()->getCurrentThemePath();
$links = array();
foreach (array('notices-panel.php', 'notices-band.php') as $part) {
    if (is_link($dir . 'parts/' . $part)) {
        $links[$part] = readlink($dir . 'parts/' . $part);
        unlink($dir . 'parts/' . $part);
    }
}
file_put_contents($dir . 'parts/notices-panel.php', '<?php echo "THEME-PANEL";');
file_put_contents($dir . 'parts/notices-band.php', '<?php echo "THEME-BAND";');
notice_service();
$themed = json_decode(notice_drive('notice_show', ['id' => 'backups_open']), true);
pin('the active theme panel is used on refresh', 'THEME-PANEL', $themed['panel'] ?? null);
pin('the active theme band is used on refresh', 'THEME-BAND', $themed['band'] ?? null);
pin('the header resolves the same panel', 'THEME-PANEL', mindstellar\admin\NoticeParts::render(mindstellar\admin\NoticeParts::PANEL));
unlink($dir . 'parts/notices-panel.php');
unlink($dir . 'parts/notices-band.php');
check('without an override Modern is used', str_contains(mindstellar\admin\NoticeParts::render(mindstellar\admin\NoticeParts::PANEL), 'osc-notice-head'));

foreach ($links as $part => $target) {
    symlink($target, $dir . 'parts/' . $part);
}

exit(harness_result());
