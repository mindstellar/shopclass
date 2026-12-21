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
 * Every action the admin finder lists opens as a plain GET without changing a table: the
 * page comes back with a form or a confirm button and does not send the admin elsewhere.
 * Run in both site modes with billing on. Each address opens in a process of its own,
 * because admin screens declare global functions and cannot be drawn twice in one.
 *
 * Usage:  php tests/models/admin/finder-actions-safe.php
 *         php tests/run-models.php finder-actions-safe
 */

$child = ($argv[1] ?? '') === '--open';
defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/scratchdb.php';

if (!$child && api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\admin\finder\AdminFinder;
use mindstellar\routing\PageDispatcher;

if ($child) {
    // php finder-actions-safe.php --open <database> <admin id> <url>: print what the GET came to.
    [, , $database, $adminId, $url] = $argv;
    $db = scratchdb_bootstrap($database);
    $db->select_db($database);
    scratchdb_register_services();
    api_admin_env();
    require_once __DIR__ . '/../../lib/admin-shell.php';
    test_sign_in_admin((int) $adminId);

    $class = PageDispatcher::admin()->resolve(...(static function (string $url): array {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        return array((string) ($q['page'] ?? ''), (string) ($q['action'] ?? ''), static fn (): bool => false);
    })($url));
    eval('final class FinderOpened extends ' . $class . ' { use StopsAtRedirect; }');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $page   = (string) ($query['page'] ?? '');
    $action = (string) ($query['action'] ?? '');
    unset($query['page'], $query['action']);
    $r = test_admin_request(static fn () => (new FinderOpened())->doModel(), $page, $action, array(), $query);
    echo json_encode(array(
        'status'   => $r['status'],
        'redirect' => $r['redirect'],
        'form'     => str_contains($r['html'], '<form') || str_contains($r['html'], 'data-confirm'),
    ));
    exit(0);
}

$admin = api_admin_boot('osc_models_finder_actions_safe');
$p     = DB_TABLE_PREFIX;
$base  = (string) $admin->query('SELECT DATABASE()')->fetch_row()[0];

seed_locale($admin);
foreach (['language' => 'en_US', 'currency' => 'USD', 'billing_enabled' => '1', 'version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'pageTitle' => 'Test', 'contactEmail' => 'owner@example.test', 'timezone' => 'UTC'] as $name => $value) {
    $admin->query("REPLACE INTO {$p}t_preference (s_section, s_name, s_value, e_type) VALUES ('osclass', '" . $admin->real_escape_string($name) . "', '" . $admin->real_escape_string($value) . "', 'STRING')");
}
$mode = static function (string $mode) use ($admin): void {
    scratchdb_pin_site_mode($admin, $mode);
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$adminId = api_admin_seed_admin($admin, 'root');
test_sign_in_admin($adminId);
// One row in each table a delete-by-GET would touch, so such a link changes a checksum.
$userId = seed_user($admin);
seed_item($admin, seed_category($admin), $userId);
seed_page($admin);
seed_currency($admin, 'EUR', 'Euro');

/** @return array<string,string> table => checksum */
$checksums = static function () use ($admin, $p): array {
    $out = array();
    foreach ($admin->query('SHOW TABLES')->fetch_all() as [$table]) {
        if (str_starts_with($table, $p)) {
            $out[$table] = (string) ($admin->query("CHECKSUM TABLE `$table`")->fetch_row()[1] ?? '');
        }
    }

    return $out;
};

/** One GET of an address in a process of its own. */
$open = static function (string $url) use ($base, $adminId): array {
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --open ' . escapeshellarg($base) . ' ' . (int) $adminId . ' ' . escapeshellarg($url) . ' 2>&1');

    return json_decode(substr($out, (int) strrpos($out, '{')), true) ?: array('status' => 0, 'redirect' => 'no answer: ' . substr($out, -200), 'form' => false);
};

foreach (array('classifieds', 'shop') as $siteMode) {
    harness_section($siteMode . ' mode');
    $mode($siteMode);
    test_instance(AdminMenu::class, new AdminMenu());
    AdminMenu::getInstance()->init();
    $urls = array();
    foreach (AdminFinder::rows() as $row) {
        if ($row[0] === AdminFinder::TYPE_ACTION) {
            $urls[$row[1]] = $row[3];
        }
    }
    check('the finder lists actions', count($urls) >= 8, count($urls) . ' actions; is the admin menu built?');
    // The first admin page caches the menu counts in the key-value table; start after it.
    $open(osc_admin_base_url(true) . '?page=settings');
    foreach ($urls as $label => $url) {
        $before = $checksums();
        $r      = $open($url);
        $after  = $checksums();
        check($label . ': changes no table', $before === $after, implode(',', array_keys(array_diff_assoc($after, $before))));
        check($label . ': answers 200', $r['status'] === 200, (string) $r['status']);
        check($label . ': no redirect', $r['redirect'] === '', $r['redirect']);
        check($label . ': has a form or a confirm button', $r['form'] === true);
    }
}

exit(harness_result());
