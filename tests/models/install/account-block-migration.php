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
 * Unblocking an account after a 7.1 upgrade restores its listings, except known holds.
 *
 * Usage: php tests/run-models.php account-block-migration
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\auth\Actor;
use mindstellar\database\Connection;
use mindstellar\listing\ListingRole;
use mindstellar\model\KeyValue;
use mindstellar\moderation\ListingApproval;
use mindstellar\user\AccountService;

$admin = api_admin_boot('osc_models_upgrade_account_block');
$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_currency($admin);
$cat = seed_category($admin, 'Tools');
$boss = Actor::admin(api_admin_seed_admin($admin, 'owner'), '192.0.2.2');
$blocked = seed_user($admin, 'bob', 'bob@example.test', 1, 0);
$inactive = seed_user($admin, 'kim', 'kim@example.test', 0, 1);
$other = seed_user($admin);
$hidden = static fn (int $owner): int => seed_item($admin, $cat, $owner, 'Hidden', 10, 1, 0);
$first = $hidden($blocked);
// Put the inactive user's listing on a second migration page.
$bulk = seed_user($admin, 'bulk', 'bulk@example.test', 1, 0);
$admin->query("INSERT INTO {$p}t_item (fk_i_user_id, fk_i_category_id, dt_pub_date, s_contact_email, b_enabled) VALUES "
    . implode(',', array_fill(0, 500, "($bulk, $cat, NOW(), 'bulk@example.test', 0)")));
$second = $hidden($inactive);
$manual = $hidden($other);
$visible = seed_item($admin, $cat, $blocked);
$offCategory = seed_category($admin, 'Archived');
$archived = seed_item($admin, $offCategory, $blocked, 'Archived listing', 10, 1, 0);
$admin->query("UPDATE {$p}t_category SET b_enabled = 0 WHERE pk_i_id = $offCategory");
$holds = [];
foreach ([ListingRole::GROUP, 'category.kept_off', ListingApproval::GROUP] as $group) {
    $id = $hidden($blocked);
    (new KeyValue())->set($group, (string) $id, 'held');
    $holds[] = $id;
}
$enabled = static fn (int $id): int => (int) $admin->query("SELECT b_enabled FROM {$p}t_item WHERE pk_i_id = $id")->fetch_row()[0];
$accounts = new AccountService();
$migration = require ABS_PATH . 'oc-includes/osclass/installer/migrations/0107_account_blocks.php';
$markers = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_key_value WHERE s_group = 'account.blocked_listing'")->fetch_row()[0];
$marked = static fn (int $id): bool => (new KeyValue())->get('account.blocked_listing', (string) $id) !== null;
$migration->up(Connection::getInstance());
check('one run marks the listing past the first 500-row page', $marked($second));
$count = $markers();
$migration->up(Connection::getInstance());
pin('a second run adds no markers', $count, $markers());
pin('the upgrade does not publish any listings', [0, 0, 0], array_map($enabled, [$first, $second, $manual]));
check('a disabled listing owned by an active user has no marker', !$marked($manual));
check('an enabled listing has no marker', !$marked($visible));
// The next migration turns the other holds into block marks.
(require ABS_PATH . 'oc-includes/osclass/installer/migrations/0110_listing_block_marks.php')->up(Connection::getInstance());
$accounts->enable($blocked, $boss);
pin('unblocking restores the ordinary listing', 1, $enabled($first));
pin('unblocking cannot restore a listing in a disabled category', 0, $enabled($archived));
pin('known independent holds survive the upgrade', [0, 0, 0], array_map($enabled, $holds));
$accounts->activate($inactive, $boss);
pin('reactivation restores a listing hidden before upgrade', 1, $enabled($second));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
