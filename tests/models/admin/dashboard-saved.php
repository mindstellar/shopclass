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
 * The saved dashboard row in the real t_key_value: kept per admin across requests, and removed when that
 * admin is deleted.
 *
 * Usage:  php tests/models/admin/dashboard-saved.php       (standalone, own scratch database)
 *         php tests/run-models.php dashboard-saved   (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';

use mindstellar\admin\dashboard\Dashboard;
use mindstellar\admin\dashboard\DashboardLayout;
use mindstellar\model\KeyValue;

$admin = scratchdb_session('osc_models_dashboard_saved');
$p     = DB_TABLE_PREFIX;
$a     = seed_admin($admin, 'alpha', ['s_email' => 'a@example.test']);
$b     = seed_admin($admin, 'beta', ['s_email' => 'b@example.test']);
$avail = ['attention' => 'wide', 'totals' => 'wide', 'activity' => 'medium'];
$row   = static fn (string $id, string $size = 'medium', bool $hidden = false): array => ['id' => $id, 'size' => $size, 'hidden' => $hidden];

harness_section('saved per admin');
(new DashboardLayout())->save($a, [$row('activity', 'small', true), $row('totals')], $avail);
(new DashboardLayout())->save($b, [$row('totals', 'small')], $avail);
$fresh = new DashboardLayout();
pin('a new request reads what was saved', ['attention', 'activity', 'totals'], array_column($fresh->arrange($a, $avail), 'id'));
pin('and the size and hidden flag', $row('activity', 'small', true), $fresh->arrange($a, $avail)[1]);
pin('the other admin has their own', ['attention', 'totals', 'activity'], array_column($fresh->arrange($b, $avail), 'id'));

harness_section('deleting an admin');
pin('two rows exist', 2, count((new KeyValue())->group(DashboardLayout::GROUP)));
Dashboard::forgetAdmins([$a]);
$left = (new KeyValue())->group(DashboardLayout::GROUP);
pin('only that admin\'s row is removed', [(string) $b], array_map('strval', array_keys($left)));
Dashboard::forgetAdmins([$a]);
pin('deleting again is harmless', 1, count((new KeyValue())->group(DashboardLayout::GROUP)));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
