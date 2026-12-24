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
 * The site and the helpers of the tests on why a listing is off. Include it after
 * api_admin_boot(), with the connection in $admin.
 */

use mindstellar\auth\Actor;
use mindstellar\category\CategoryService;
use mindstellar\database\Db;
use mindstellar\exception\ForbiddenException;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingOffReasons as Off;
use mindstellar\listing\ListingService;
use mindstellar\listing\ListingStore;
use mindstellar\moderation\ListingModeration;
use mindstellar\user\AccountService;

scratchdb_pin_site_mode($admin, 'classifieds');
$p = DB_TABLE_PREFIX;
seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
seed_exec($admin, "INSERT INTO {$p}t_keyword_block (s_keyword, s_scope, b_substring, dt_date) VALUES ('casino', 'all', 0, '2026-01-01 00:00:00')", '', []);
$boss = Actor::admin(api_admin_seed_admin($admin, 'boss'), '10.0.0.9');
foreach (['enabled_users' => '1', 'moderate_items' => '-1', 'moderate_admin_post' => '0', 'moderate_admin_edit' => '0', 'items_wait_time' => '0',
    'language' => 'en_US', 'keyword_spam_enabled' => '1', 'report_autoblock' => '1', 'report_threshold' => '1'] as $k => $v) {
    Preference::getInstance()->replace($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '10.0.0.9';

$n        = 0;
$category = static function () use ($admin, &$n): int {
    return seed_category($admin, 'Cat' . ++$n, seed_category($admin, 'Top' . $n));
};
$user = static function (int $active = 1, int $enabled = 1) use ($admin, &$n): int {
    return seed_user($admin, 'user' . ++$n, "user$n@example.test", $active, $enabled);
};
$row      = static fn (int $id): array => Db::stringifyRow((array) ListingStore::find($id, ['*']));
$why      = static fn (int $id): array => Off::of($row($id));
$enabled  = static fn (int $id): int => (int) $row($id)['b_enabled'];
$moderate = static fn (string $action, int $id): bool => ListingModeration::make()->apply($action, $id, 1, '');
$switch   = static fn (int $cat, bool $on) => CategoryService::make()->setEnabled($cat, $on, (array) $admin->query("SELECT * FROM {$p}t_category WHERE pk_i_id = $cat")->fetch_assoc());
$account  = static fn (int $userId, bool $on) => $on ? (new AccountService())->enable($userId, $boss) : (new AccountService())->disable($userId, $boss);
$form     = static fn (int $id, int $cat): array => [
    'id' => (string) $id, 'secret' => (string) $row($id)['s_secret'], 'catId' => (string) $cat, 'countryId' => 'US', 'country' => 'United States',
    'region' => 'Texas', 'city' => 'Austin', 'title' => ['en_US' => 'Changed lamp'], 'description' => ['en_US' => 'A lamp with another text than before.'],
    'price' => '12', 'contactName' => 'Olga', 'contactEmail' => 'olga@example.test',
];
$edit = static function (int $id, Actor $actor, array $more = []) use ($form, $row): string {
    try {
        (new ListingService())->update(ListingInput::fromArray($more + $form($id, (int) $row($id)['fk_i_category_id']), $actor, false), $actor);
    } catch (ForbiddenException $e) {
        return $e->reason();
    }

    return 'saved';
};
