<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * Modern's screens as a theme with declared features draws them: status tabs that survive the filters,
 * row actions that stay links in folded lists, and the header, empty-list and chart label options.
 * Usage: php tests/unit/admin/admin-theme-screens.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

// Each admin view declares global functions, so one is drawn per process: this file again with --draw.
if (($argv[1] ?? '') === '--draw') {
    [, , $database, $adminId, $controller, $page, $action, $query, $features] = $argv;
    scratchdb_bootstrap($database)->select_db($database);
    scratchdb_register_services();
    api_admin_env();
    test_sign_in_admin((int) $adminId);
    AdminThemes::getInstance()->declare(['features' => json_decode($features, true)]);
    if ($page === 'stats') {
        // Swap Modern's chart for the test theme's, which prints the label it is given.
        $stats = AdminThemes::getInstance()->getCurrentThemePath() . 'stats';
        unlink($stats);
        mkdir($stats);
        symlink(AdminThemes::fallbackPath() . 'stats/items.php', $stats . '/items.php');
        symlink(dirname(__DIR__, 2) . '/fixtures/admin-theme/stats/chart.php', $stats . '/chart.php');
    }
    AdminMenu::getInstance()->init();
    $drawn = test_admin_request(static fn () => (new $controller())->doModel(), $page, $action, query: json_decode($query, true));
    echo $drawn['html'] . $drawn['redirect'];
    exit($drawn['html'] === '' ? 1 : 0);
}

$db = api_admin_boot('osc_admin_theme_screens');
$locale = seed_locale($db);
seed_currency($db);
seed_country($db, 'US', 'United States');
$adminId = api_admin_seed_admin($db, 'owner');
foreach (['version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'language' => $locale, 'currency' => 'USD', 'billing_enabled' => '0'] as $key => $value) {
    osc_set_preference($key, $value);
}

$draw = static function (string $controller, string $page, string $action, array $query, array $features) use ($adminId): DOMXPath {
    $args = [PHP_BINARY, __FILE__, '--draw', DB_NAME, (string) $adminId, $controller, $page, $action, json_encode((object) $query), json_encode($features)];
    $html = (string) shell_exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1');
    check("$page $action draws", !str_contains($html, 'Fatal error') && $html !== '', substr($html, -600));

    return test_html_xpath($html);
};
$folded = ['record-rows', 'folded-columns'];

harness_section('empty comments list');
$settings = "count(//a[contains(@href,'page=settings') and contains(.,'Comment settings')])";
pin('a theme can offer the settings link', 1.0, $draw('CAdminItemComments', 'comments', '', [], ['empty-actions'])->evaluate($settings));
pin('without the feature there is no link', 0.0, $draw('CAdminItemComments', 'comments', '', [], [])->evaluate($settings));

$category = seed_category($db, 'Clothing', null, $locale);
$seller = seed_user($db, 'ben', 'ben@example.test');
$item = seed_item($db, $category, $seller, 'Blue coat', enabled: 0);
seed_comment($db, $item);
seed_alert($db);

harness_section('status tabs');
$field = "string(//dialog//input[@name='status']/@value)";
$clear = "string(//a[contains(@class,'osc-filter-chips-clear')]/@href)";
foreach (['blocked', 'live', 'waiting'] as $tab) {
    $html = $draw('CAdminItems', 'items', '', ['status' => $tab, 'b_premium' => '1', 'user' => 'ben'], ['listing-tabs']);
    pin("the filters keep $tab", $tab, $html->evaluate($field));
    check("Clear all keeps $tab", str_ends_with($html->evaluate($clear), '&status=' . $tab), $html->evaluate($clear));
}
$html = $draw('CAdminItems', 'items', '', ['waiting' => '1'], ['listing-tabs']);
pin('an old approval link opens the Waiting tab and the filters keep it', 'waiting', $html->evaluate($field));
pin('the tab replaces the Waiting for approval filter', 0.0, $html->evaluate("count(//select[@name='waiting'])"));
$html = $draw('CAdminItems', 'items', '', ['status' => 'unpaid'], ['listing-tabs', 'filter-tabs']);
check('an unpaid link keeps its tab while billing is off', str_contains($html->evaluate("string(//div[contains(@class,'osc-chips')]//*[@aria-current]/@href)"), 'status=unpaid'));
$html = $draw('CAdminItems', 'items', '', [], []);
pin('without the tabs the filter stays', [1.0, ''], [$html->evaluate("count(//select[@name='waiting'])"), $html->evaluate($field)]);

harness_section('row actions in folded lists');
foreach (['comments' => ['CAdminItemComments', ''], 'users' => ['CAdminUsers', 'alerts']] as $page => [$controller, $action]) {
    $html = $draw($controller, $page, $action, [], $folded);
    check("$page $action keeps its action links", $html->evaluate("count(//td[not(@data-fold)]/div[@class='actions']//a)") > 0.0);
    pin("$page $action has no action in the folded text", 0.0, $html->evaluate("count(//*[@data-folded][contains(.,'Delete')])"));
    pin("$page $action folds the date", 1.0, $html->evaluate("count(//tbody//*[@data-folded and @data-column='date'])"));
}

harness_section('header actions and chart labels');
$tab = "count(//a[contains(@href,'page=messages&action=settings')])";
check('Modern shows Settings as a tab', $draw('CAdminMessages', 'messages', '', [], [])->evaluate($tab) > 0.0);
pin('a theme with header actions draws it itself', 0.0, $draw('CAdminMessages', 'messages', '', [], ['header-actions'])->evaluate($tab));
$add = "count(//*[@id='add-form-button'])";
pin('Modern has the New form button in the page', 1.0, $draw('CAdminCFields', 'cfields', '', [], [])->evaluate($add));
pin('a theme with header actions draws that too', 0.0, $draw('CAdminCFields', 'cfields', '', [], ['header-actions'])->evaluate($add));
$label = "string(//table[@data-chart='placeholder']/@data-label)";
pin('the chart keeps its short name', 'Items', $draw('CAdminStats', 'stats', 'items', [], [])->evaluate($label));
pin('a theme can use the name of the site mode', osc_mode_text('Listings', 'Products'), $draw('CAdminStats', 'stats', 'items', [], ['mode-chart-labels'])->evaluate($label));

exit(harness_result());
