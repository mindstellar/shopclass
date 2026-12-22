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
 * How many queries the Modern dashboard sends, controller and view, with no shared cache. The count
 * must not grow with the listings, and hidden widgets must not add to it.
 *
 * Usage:  php tests/models/admin/dashboard-queries.php
 *         php tests/run-models.php dashboard-queries
 */

defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\admin\AdminNotices;
use mindstellar\admin\dashboard\DashboardLayout;
use mindstellar\admin\review\ReviewQueue;
use mindstellar\migration\MigrationRunner;

$admin = api_admin_boot('osc_models_dashboard_queries');
scratchdb_pin_site_mode($admin, 'classifieds');
$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_currency($admin);
seed_country($admin);
foreach (['version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'language' => 'en_US', 'currency' => 'USD', 'billing_currency' => 'USD'] as $k => $v) {
    osc_set_preference($k, $v);
}
require_once __DIR__ . '/../../lib/admin-shell.php';
$me = api_admin_seed_admin($admin, 'boss');
test_sign_in_admin($me);
$ledger = MigrationRunner::forCore();
$ledger->ensureLedger();
$ledger->baseline();
$cars = seed_category($admin, 'Cars');
$sue  = seed_user($admin, 'sue', 'sue@example.test');
$seed = static function (int $total) use ($admin, $cars, $sue, $p): void {
    for ($n = (int) $admin->query("SELECT COUNT(*) FROM {$p}t_item")->fetch_row()[0]; $n < $total; $n++) {
        seed_item($admin, $cars, $sue, 'Listing ' . $n);
    }
};

/** One dashboard request in a new request's state; returns its markup. */
$load = static function (): string {
    scratchdb_forget_cache();
    foreach ([View::class, ReviewQueue::class, AdminNotices::class, Category::class, AdminToolbar::class] as $class) {
        test_instance($class, null);
    }

    return test_admin_request(static fn () => (new CAdminMain())->doModel(), 'main', '')['html'];
};
/** The queries of one request, once the stored counts are up to date. */
$count = static function () use ($load): int {
    $load();

    return harness_query_count($load);
};
$save = static function (array $layout, array $chart = []) use ($me): void {
    (new mindstellar\model\KeyValue())->set(DashboardLayout::GROUP, (string) $me, (string) json_encode([
        'layout' => $layout,
        'chart'  => $chart + ['series' => 'listings', 'range' => '7', 'from' => '', 'to' => '', 'compare' => true],
    ]));
};
$hide = static fn (string ...$ids): array => array_map(static fn (string $id): array => ['id' => $id, 'size' => 'medium', 'hidden' => true], $ids);
$all  = ['totals', 'to_ship', 'activity', 'categories', 'system'];

/** $budget is what the fixed dashboard sent, plus what the board may add. */
$modes = static function (string $label, int $budget) use ($seed, $count, $load, $save, $hide, $all): void {
    harness_section($label);
    (new DashboardLayout())->forget((int) osc_logged_admin_id());
    $seed(5);
    pin('5 listings', $budget, $count());
    $html = $load();
    check('...and it is the whole page', str_contains($html, 'dash-stat-value') && str_contains($html, 'dash-system-card') && str_contains($html, 'placeholder-listing'));
    $seed(500);
    pin('500 listings', $budget, $count());
    $save([], ['range' => '30']);
    pin('another saved range is one more', $budget + 1, $count());
    $visible = $count();
    $save($hide(...$all));
    $hidden = $count();
    check('every widget hidden costs fewer queries than all shown', $hidden < $visible, "$hidden vs $visible");
};
// The saved row is the one query more.
$modes('classifieds', 15 + 1);
osc_set_preference('billing_enabled', '1');
osc_set_preference('site_mode', 'shop');
osc_reset_preferences();
// The saved row, orders and sales in one query, and the countries for the notice of a shop with none.
$modes('shop', 21 + 3);

exit(harness_result());
