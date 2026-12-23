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
 * The admin_index ajax action: every row type with its default order, plugin rows kept only
 * when this admin may open them, the ETag recheck, the moderator refusal, and settings_index
 * left as Modern reads it.
 *
 * DB-backed.  Usage:  php tests/unit/admin/admin-finder-index.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

ob_start();

use mindstellar\admin\finder\AdminFinder;
use mindstellar\admin\SettingsSearch;
use mindstellar\billing\Billing;

// The harness prints as it goes, so AjaxResponse's headers-already-sent notice is expected.
error_reporting(E_ALL & ~E_USER_NOTICE);
osc_remove_hook('init_admin', '_osc_admin_toolbar_init');

$db = scratchdb_session('osc_admin_finder_index');
seed_locale($db, 'en_US', 'English');
osc_set_preference('version', OSCLASS_VERSION);
$adminId     = seed_admin($db, 'ada');
$moderatorId = seed_admin($db, 'mo', array('b_moderator' => 1));
$base        = osc_admin_base_url(true);

osc_add_filter('admin_finder_rows', static function ($event) use ($base) {
    $event->addAction('Plugin moderator action', $base . '?page=items&action=finder_demo', 'Demo', '', 1, true);
    $event->addAction('Plugin admin action', $base . '?page=items&action=finder_admin');
    $event->addAction('Plugin outside action', osc_admin_base_url() . '../oc-content/plugins/x.php');
    $event->addHelp('Plugin help', 'https://example.org/docs/', 'guide', 1, 'Demo guide');

    return $event;
});

/** Set the site up and build the menu as a request would; returns nothing. */
$site = static function (string $mode = 'classifieds', bool $billing = true, bool $moderator = false) use ($adminId, $moderatorId): void {
    osc_set_preference('site_mode', $mode);
    osc_set_preference(Billing::PREF_ENABLED, $billing ? '1' : '0', Billing::PREF_GROUP);
    osc_reset_preferences();
    test_sign_in_admin($moderator ? $moderatorId : $adminId, moderator: $moderator);
    test_instance(AdminMenu::class, new AdminMenu());
    AdminMenu::getInstance()->init();
};

/** Run the real ajax controller for $action; returns its output. */
$drive = static function (string $action, string $etag = ''): string {
    $_GET = $_REQUEST = array('page' => 'ajax', 'action' => $action);
    $_SERVER['HTTP_IF_NONE_MATCH'] = $etag;
    Params::init();
    http_response_code(200);
    ob_start();
    (new CAdminAjax())->doModel();

    return (string) ob_get_clean();
};

$rowsOf  = static fn (string $json): array => (array) (json_decode($json, true)['rows'] ?? array());
$labels  = static fn (array $rows, int $type): array => array_column(array_filter($rows, static fn (array $r): bool => $r[0] === $type), 1);
$groupOf = static fn (int $type): string => match ($type) {
    0       => 'pages',
    1, 2    => 'settings',
    3       => 'actions',
    default => 'help',
};
/** priority => row, per group. */
$suggested = static function (array $rows) use ($groupOf): array {
    $out = array();
    foreach ($rows as $row) {
        if ($row[5] !== null) {
            $out[$groupOf($row[0])][$row[5]][] = $row;
        }
    }

    return $out;
};

harness_section('An administrator');
$site();
$body = $drive('admin_index');
$rows = $rowsOf($body);
pin('the reply has all five types', array(0, 1, 2, 3, 4), array_values(array_unique(array_column($rows, 0))));
check('every row has six columns', $rows !== array() && array_filter($rows, static fn (array $r): bool => count($r) !== 6) === array());
pin('rows come pages and settings, then actions, then help', array_column($rows, 0), (static function (array $t): array {
    $tail = array_values(array_filter($t, static fn (int $x): bool => $x >= 3));
    sort($tail);

    return array_merge(array_values(array_filter($t, static fn (int $x): bool => $x < 3)), $tail);
})(array_column($rows, 0)));
check('every action and page link is on the admin', array_filter($rows, static fn (array $r): bool => $r[0] <= 3 && strpos($r[3], osc_admin_base_url()) !== 0) === array());
check('every help link is https', array_filter($rows, static fn (array $r): bool => $r[0] === 4 && strpos($r[3], 'https://') !== 0) === array());
check('New listing is an action', in_array('New listing', $labels($rows, 3), true));
check('a plugin action passes the check', in_array('Plugin admin action', $labels($rows, 3), true));
check('a plugin action outside the admin is absent', !in_array('Plugin outside action', $labels($rows, 3), true));
check('plugin help is listed', in_array('Plugin help', $labels($rows, 4), true));
$pluginHelp = array_values(array_filter($rows, static fn (array $r): bool => $r[1] === 'Plugin help'))[0] ?? array();
pin('plugin help sits under Help', 'Help › Demo guide', $pluginHelp[2] ?? null);
$newUser = array_values(array_filter($rows, static fn (array $r): bool => $r[1] === 'New user'))[0] ?? array();
pin('an action sits under its menu entry', 'Users', $newUser[2] ?? null);

harness_section('Default order');
$top = $suggested($rows);
foreach (array('pages', 'settings', 'actions', 'help') as $group) {
    $numbers = array_keys($top[$group] ?? array());
    sort($numbers);
    check("$group has priorities 1 and 2", in_array(1, $numbers, true) && in_array(2, $numbers, true));
    pin("$group priorities are unique and packed", range(1, max(1, count($numbers))), $numbers);
    check("$group priorities are one row each", array_filter($top[$group] ?? array(), static fn (array $r): bool => count($r) !== 1) === array());
}
$want = array('pages' => array(0), 'settings' => array(1, 2), 'actions' => array(3), 'help' => array(4));
foreach ($top as $group => $byNumber) {
    foreach ($byNumber as $n => [$row]) {
        check("$group #$n has a type of its group", in_array($row[0], $want[$group], true), $row[1]);
    }
}
pin('pages start with Manage listings', 'Manage listings', $top['pages'][1][0][1] ?? null);
check('settings start with the site name field', str_contains($top['settings'][1][0][3] ?? '', '#field-pageTitle'));
check('settings #2 is the thumbnail size field', str_ends_with($top['settings'][2][0][3] ?? '', '#field-dimThumbnail'));
$third = $top['settings'][3][0] ?? array();
check('settings #3 is the SMTP host field, a field row', ($third[0] ?? null) === 2 && str_ends_with($third[3] ?? '', '#field-mailserver_host'));
$mailPage = array_values(array_filter($rows, static fn (array $r): bool => $r[0] === 0 && $r[1] === 'Mail server'))[0] ?? null;
check('the Mail server page stays searchable, not suggested', $mailPage !== null && $mailPage[5] === null);
$names = static function (array $group): array {
    ksort($group);

    return array_map(static fn (array $r): string => $r[0][1], $group);
};
pin('a plugin action asking for 1 follows core 1', array(1 => 'New listing', 'Plugin moderator action', 'New page', 'New user'), $names($top['actions'] ?? array()));
pin('plugin help asking for 1 follows core 1', array(1 => 'Getting started', 'Plugin help', 'Listings and moderation', 'Updating ShopClass'), $names($top['help'] ?? array()));

harness_section('The ETag');
$etag = '"' . md5($body) . '"';
pin('a matching If-None-Match gets an empty reply', '', $drive('admin_index', $etag));
pin('...with 304', 304, http_response_code());
pin('another tag gets the rows again', $body, $drive('admin_index', '"stale"'));

harness_section('Mode and billing');
check('billing and credits on list New package', in_array('New package', $labels($rows, 3), true));
$site('classifieds', false);
$off = $rowsOf($drive('admin_index'));
check('billing off has no New package', $off !== array() && !in_array('New package', $labels($off, 3), true));
$site('shop');
$shop = $rowsOf($drive('admin_index'));
check('shop mode has New product', in_array('New product', $labels($shop, 3), true) && !in_array('New listing', $labels($shop, 3), true));
pin('shop mode suggests Orders first', 'Orders', $suggested($shop)['pages'][1][0][1] ?? null);
pin('shop mode suggests the Shop topic after the plugin tie', 'Selling products', $suggested($shop)['help'][3][0][1] ?? null);

harness_section('A moderator');
$site('classifieds', true, true);
$mod = AdminFinder::rows();
check('keeps a plugin action marked for moderators', in_array('Plugin moderator action', $labels($mod, 3), true));
check('drops an unmarked plugin action', !in_array('Plugin admin action', $labels($mod, 3), true));
check('keeps New listing', in_array('New listing', $labels($mod, 3), true));
check('drops New user', !in_array('New user', $labels($mod, 3), true));
pin('gets error_permissions from admin_index', '{"error":"You don\'t have the necessary permissions"}', $drive('admin_index'));

harness_section('settings_index is unchanged');
$site();
$settings = $rowsOf($drive('settings_index'));
check('has only five-column rows of types 0-2', $settings !== array() && array_filter($settings, static fn (array $r): bool => count($r) !== 5 || $r[0] > 2) === array());
pin('equals the settings search', array_map(static fn (array $r): array => array_slice($r, 0, 5), SettingsSearch::build()), $settings);

ob_end_flush();
exit(harness_result());
