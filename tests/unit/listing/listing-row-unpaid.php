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
 * The My listings row for a held listing: the "Waiting for payment" badge, the Publish link and no
 * upgrade links, only in the seller's own list. DB-free. Usage: php tests/unit/listing/listing-row-unpaid.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';

$admin = scratchdb_session('osc_listing_row_unpaid');
seed_locale($admin);
seed_currency($admin);
$cat = seed_category($admin, 'Cars', null, 'en_US', 1, 30);
// One live listing is the limit and a slot costs 3 credits, so the next one is held and costs 3.
foreach (['enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'billing_currency' => 'USD', 'billing_enabled' => '1', 'billing_slot_enabled' => '1', 'billing_slot_credits' => '3', 'billing_free_live_listings' => '1', 'dateFormat' => 'F j, Y'] as $k => $v) {
    osc_set_preference($k, $v);
}
osc_register_billing_slot();
$owner = seed_user($admin, 'owner', 'owner@example.test');
$other = seed_user($admin, 'other', 'other@example.test');
seed_item($admin, $cat, $owner, 'Live car');
test_sign_in_user(User::getInstance()->findByPrimaryKey($owner));

$held = ['pk_i_id' => '7', 'b_enabled' => '0', 'b_active' => '0', 'dt_first_pub_date' => null];
$live = ['pk_i_id' => '8', 'b_enabled' => '1', 'b_active' => '1', 'dt_first_pub_date' => '2026-01-01 00:00:00'];
$off  = ['pk_i_id' => '9', 'b_enabled' => '0', 'b_active' => '1', 'dt_first_pub_date' => '2026-01-01 00:00:00'];

$badges = ['status' => ['label' => 'Blocked', 'class' => 'cancelled']];
$acts   = [
    'edit'            => ['label' => 'Edit', 'url' => 'e'],
    'upgrade_premium' => ['label' => 'Feature', 'url' => 'u', 'group' => 'promote'],
    'delete'          => ['label' => 'Delete', 'url' => 'd'],
];

check('osc_listing_row_unpaid_badge is on listing_row_badges', osc_apply_filter('listing_row_badges', $badges, $held, 'user_items') !== $badges);
check('osc_listing_row_unpaid_actions is on listing_row_actions', osc_apply_filter('listing_row_actions', $acts, $held, 'user_items') !== $acts);

harness_section('Badge');
$out = osc_apply_filter('listing_row_badges', $badges, $held, 'user_items');
pin('a held row reads Waiting for payment', 'Waiting for payment', $out['status']['label']);
pin('...in the pending look', 'pending', $out['status']['class']);
pin('without a deadline there is no delete date', false, isset($out['deadline']));
$out = osc_apply_filter('listing_row_badges', $badges, $held + ['dt_expiration' => '2026-11-06 10:00:00'], 'user_items');
pin('with one it says when it is deleted', ['Deleted on November 6, 2026 if not paid', 'refunded'], [$out['deadline']['label'] ?? null, $out['deadline']['class'] ?? null]);
pin('a live row keeps its badges', $badges, osc_apply_filter('listing_row_badges', $badges, $live, 'user_items'));
pin('a blocked row keeps its badges', $badges, osc_apply_filter('listing_row_badges', $badges, $off, 'user_items'));
pin('another list keeps its badges', $badges, osc_apply_filter('listing_row_badges', $badges, $held, 'public_profile'));

harness_section('Actions');
$out = osc_apply_filter('listing_row_actions', $acts, $held, 'user_items');
pin('Publish comes first with its credits', 'Publish (3 credits)', $out['publish']['label']);
pin('...and links to the pay step', 'http://localhost/index.php?page=billing&action=publish&itemId=7', $out['publish']['url']);
check('...and is the row\'s primary action', !empty($out['publish']['primary']) && str_contains((string) $out['publish']['class'], 'oe-btn--primary'));
pin('edit and delete stay', ['publish', 'edit', 'delete'], array_keys($out));
pin('a live row keeps its actions', $acts, osc_apply_filter('listing_row_actions', $acts, $live, 'user_items'));
pin('another list keeps its actions', $acts, osc_apply_filter('listing_row_actions', $acts, $held, 'public_profile'));

pin('a credit count that is a string is singular at 1', array('%d credit', '%d credits'), array(_mn('%d credit', '%d credits', '1'), _mn('%d credit', '%d credits', '2')));

harness_section('osc_item_is_unpaid');
View::newInstance()->_exportVariableToView('item', $held);
check('true for a held item', osc_item_is_unpaid());
View::newInstance()->_exportVariableToView('item', $live);
check('false for a live item', !osc_item_is_unpaid());

harness_section('osc_item_pay_url');
View::newInstance()->_exportVariableToView('item', $held + ['fk_i_user_id' => (string) $owner]);
pin('the owner of a held item gets the pay step', 'http://localhost/index.php?page=billing&action=publish&itemId=7', osc_item_pay_url());
test_sign_in_user(User::getInstance()->findByPrimaryKey($other));
pin('anyone else gets nothing', '', osc_item_pay_url());
test_sign_in_user(null);
pin('nor does a guest', '', osc_item_pay_url());
View::newInstance()->_exportVariableToView('item', $live + ['fk_i_user_id' => (string) $owner]);
test_sign_in_user(User::getInstance()->findByPrimaryKey($owner));
pin('a live item has nothing to pay', '', osc_item_pay_url());

exit(harness_result());

/* file end: ./tests/unit/listing/listing-row-unpaid.php */
