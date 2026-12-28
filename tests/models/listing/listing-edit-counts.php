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
 * After an edit, the listing totals of each category, country, region, city and user are the
 * number of live listings they really have, also when one edit moves the listing and ends it.
 *
 * Usage:  php tests/models/listing/listing-edit-counts.php       (standalone, own scratch database)
 *         php tests/run-models.php listing-edit-counts   (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\auth\Actor;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingService;

$admin = api_admin_boot('osc_models_listing_edit_counts');
// Sellers and guests edit listings on a classifieds site only.
scratchdb_pin_site_mode($admin, 'classifieds');
$p     = DB_TABLE_PREFIX;
$en    = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
seed_country($admin, 'CA', 'Canada');
$tx      = seed_region($admin, 'US', 'Texas');
$on      = seed_region($admin, 'CA', 'Ontario');
$austin  = seed_city($admin, $tx, 'Austin');
$toronto = seed_city($admin, $on, 'Toronto', 'CA');
$root  = seed_category($admin, 'Vehicles', null, $en);
$cars  = seed_category($admin, 'Cars', $root, $en);
$bikes = seed_category($admin, 'Bikes', seed_category($admin, 'Sport', null, $en), $en);
$sue   = seed_user($admin, 'sue', 'sue@example.test');
$bob   = seed_user($admin, 'bob', 'bob@example.test');
foreach (['moderate_items' => '-1', 'items_wait_time' => '0', 'language' => 'en_US', 'title_character_length' => '100', 'description_character_length' => '5000'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.72';

$staff   = Actor::admin(1, '192.0.2.72');
$service = new ListingService();
$texas   = ['countryId' => 'US', 'country' => 'United States', 'regionId' => (string) $tx, 'region' => 'Texas', 'cityId' => (string) $austin, 'city' => 'Austin'];
$ontario = ['countryId' => 'CA', 'country' => 'Canada', 'regionId' => (string) $on, 'region' => 'Ontario', 'cityId' => (string) $toronto, 'city' => 'Toronto'];
$past    = date('Y-m-d H:i:s', time() - 86400);
$future  = date('Y-m-d H:i:s', time() + 30 * 86400);
$stay    = ['catId' => (string) $cars, 'ownerId' => (string) $sue, 'dt_expiration' => $future] + $texas;
$move    = ['catId' => (string) $bikes, 'ownerId' => (string) $bob] + $ontario;
$form    = static fn (array $given): array => $given + [
    'title'        => ['en_US' => 'Red hatchback'],
    'description'  => ['en_US' => 'A small red car, one owner, full service history.'],
    'price'        => '1500',
    'contactName'  => 'Office',
    'contactEmail' => 'office@example.test',
];

/** Every stored total above 0, by name. */
$stored = static function () use ($admin, $p): array {
    $out = [];
    foreach (['t_category' => ['pk_i_id', 'i_num_items'], 't_country' => ['pk_c_code', 'i_num_items'], 't_region' => ['pk_i_id', 'i_num_items'],
        't_city' => ['pk_i_id', 'i_num_items'], 't_user' => ['pk_i_id', 'i_items']] as $table => [$key, $count]) {
        foreach ($admin->query("SELECT $key k, $count n FROM $p$table WHERE $count > 0 ORDER BY $key")->fetch_all(MYSQLI_ASSOC) as $row) {
            $out["$table {$row['k']}"] = (int) $row['n'];
        }
    }

    return $out;
};
/** The same totals, counted from the live listings; a category counts for its parent too. */
$real = static function () use ($admin, $p): array {
    $live = "FROM {$p}t_item i LEFT JOIN {$p}t_item_location l ON l.fk_i_item_id = i.pk_i_id JOIN {$p}t_category c ON c.pk_i_id = i.fk_i_category_id"
        . ' WHERE i.b_enabled = 1 AND i.b_active = 1 AND i.b_spam = 0 AND (i.b_premium = 1 OR i.dt_expiration >= NOW())';
    $out  = [];
    foreach (['t_category' => ['i.fk_i_category_id', 'c.fk_i_parent_id'], 't_country' => ['l.fk_c_country_code'], 't_region' => ['l.fk_i_region_id'],
        't_city' => ['l.fk_i_city_id'], 't_user' => ['i.fk_i_user_id']] as $table => $columns) {
        $found = [];
        foreach ($columns as $column) {
            foreach ($admin->query("SELECT $column k, COUNT(*) n $live AND $column IS NOT NULL GROUP BY $column")->fetch_all(MYSQLI_ASSOC) as $row) {
                $found[$row['k']] = ($found[$row['k']] ?? 0) + (int) $row['n'];
            }
        }
        ksort($found);
        foreach ($found as $key => $n) {
            $out["$table $key"] = $n;
        }
    }

    return $out;
};
$secret = static fn (int $id): string => (string) $admin->query("SELECT s_secret FROM {$p}t_item WHERE pk_i_id = $id")->fetch_row()[0];
// Two listings stay in each category and place, so a wrong step down shows and is not stopped at 0.
$post = static fn (array $given): int => $service->create(ListingInput::fromArray($form($given), $staff, true), $staff)->id();
foreach ([$stay, $stay, $move + ['dt_expiration' => $future], $move + ['dt_expiration' => $future]] as $given) {
    $post($given);
}
pin('the totals are right after posting', $real(), $stored());
pin('and are the ones this test needs', [2, 2], [$stored()["t_category $cars"] ?? 0, $stored()["t_city $toronto"] ?? 0]);

$edit = static function (int $id, array $given, ?Actor $by = null) use ($service, $form, $staff): void {
    $by ??= $staff;
    $service->update(ListingInput::fromArray($form(['id' => (string) $id] + $given), $by, false), $by, false, false);
};

harness_section('one edit by an admin');
$cases = [
    'moves and stays live'         => [$future, $move + ['dt_expiration' => $future]],
    'ends and stays where it was'  => [$future, ['dt_expiration' => $past] + $stay],
    'ends and moves'               => [$future, $move + ['dt_expiration' => $past]],
    'starts again and stays'       => [$past, $stay],
    'starts again and moves'       => [$past, $move + ['dt_expiration' => $future]],
    'moves an ended listing'       => [$past, $move + ['dt_expiration' => $past]],
    'takes the owner away'         => [$future, ['ownerId' => '0'] + $stay],
    'ends and takes the owner away' => [$future, ['ownerId' => '0', 'dt_expiration' => $past] + $stay],
];
foreach ($cases as $name => [$expires, $given]) {
    $id = $post($stay);
    if ($expires === $past) {
        $edit($id, ['dt_expiration' => $past] + $stay);
    }
    $edit($id, $given);
    pin("$name: the listing has the end date asked for", $given['dt_expiration'], $admin->query("SELECT dt_expiration FROM {$p}t_item WHERE pk_i_id = $id")->fetch_row()[0]);
    pin("$name: the totals are right", $real(), $stored());
}

harness_section('other ways to edit');
$id = $post($stay);
$admin->query("UPDATE {$p}t_item SET b_premium = 1 WHERE pk_i_id = $id");
$before = $stored()["t_category $bikes"];
$edit($id, $move + ['dt_expiration' => $past]);
pin('a premium listing past its end date counts in its new category', $before + 1, $stored()["t_category $bikes"]);
pin('and the totals are right', $real(), $stored());

foreach (['the seller' => Actor::user($sue, '192.0.2.72'), 'a guest with the edit link' => Actor::guest('192.0.2.72')] as $who => $by) {
    $id = $post($stay);
    $edit($id, ['catId' => (string) $bikes] + $ontario, $by);
    $row = $admin->query("SELECT fk_i_category_id, fk_i_user_id FROM {$p}t_item WHERE pk_i_id = $id")->fetch_row();
    pin("$who moves it and it stays the seller's", [(string) $bikes, (string) $sue], $row);
    pin("$who: the totals are right", $real(), $stored());
}

$id = $post($stay);
$titles = static fn (): array => $admin->query("SELECT s_title, s_description FROM {$p}t_item_description WHERE fk_i_item_id = $id")->fetch_all();
$before = $titles();
$refused = '';
try {
    $service->update(ListingInput::fromArray($form(['id' => (string) $id, 'secret' => 'wrong', 'title' => ['en_US' => 'Changed without the secret']] + $move + ['dt_expiration' => $future]), $staff, false), $staff, false, true);
} catch (\mindstellar\exception\InvalidException $e) {
    $refused = $e->getMessage();
}
pin('a wrong secret is refused', 'Your listing could not be saved. Please try again.', $refused);
pin('...and leaves the text', $before, $titles());
pin('...and the category', (string) $cars, $admin->query("SELECT fk_i_category_id FROM {$p}t_item WHERE pk_i_id = $id")->fetch_row()[0]);
pin('and the totals are right', $real(), $stored());

// A filter names a region that does not exist, so the database refuses the new place.
$id    = $post($stay);
$other = static fn (array $item): array => ['regionId' => 999999] + $item;
osc_add_filter('item_edit_prepare_data', $other);
set_error_handler(static fn (): bool => true, E_USER_WARNING);
$edit($id, $move + ['dt_expiration' => $future]);
restore_error_handler();
osc_remove_filter('item_edit_prepare_data', $other);
pin('a refused place stays the old one', (string) $tx, $admin->query("SELECT fk_i_region_id FROM {$p}t_item_location WHERE fk_i_item_id = $id")->fetch_row()[0]);
pin('and the totals are right', $real(), $stored());

$id = seed_item($admin, $cars, $sue, 'No place');
$admin->query("UPDATE {$p}t_item SET dt_expiration = '$past' WHERE pk_i_id = $id");
$admin->query("DELETE FROM {$p}t_item_location WHERE fk_i_item_id = $id");
$edit($id, $stay);
pin('a listing with no place that starts again counts for its category and seller only', $real(), $stored());
$edit($id, ['dt_expiration' => $past] + $stay);
pin('and not when it ends', $real(), $stored());

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
