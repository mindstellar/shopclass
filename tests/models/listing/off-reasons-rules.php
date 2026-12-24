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
 * A listing is on only when no reason holds: a block, its owner's account and its category each
 * keep it off on their own, and taking one away switches it on only when none is left.
 *
 * Usage:  php tests/models/listing/off-reasons-rules.php   (standalone, own scratch database)
 *         php tests/run-models.php off-reasons-rules       (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\auth\Actor;
use mindstellar\category\CategoryService;
use mindstellar\database\Connection;
use mindstellar\database\Db;
use mindstellar\exception\ForbiddenException;
use mindstellar\listing\ListingHoldJobs;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingOffReasons as Off;
use mindstellar\listing\ListingPolicy;
use mindstellar\listing\ListingService;
use mindstellar\listing\ListingStore;
use mindstellar\model\KeyValue;
use mindstellar\moderation\ListingApproval;
use mindstellar\moderation\ListingModeration;
use mindstellar\user\AccountService;

$admin = api_admin_boot('osc_models_off_reasons_rules');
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

harness_section('blocked and spam');
$cat    = $category();
$owner  = $user();
$seller = Actor::user($owner, '10.0.0.9');
$id     = seed_item($admin, $cat, $owner, 'Lamp');
$moderate('spam', $id);
$moderate('disable', $id);
pin('the seller cannot edit it', ForbiddenException::LISTING_BLOCKED, $edit($id, $seller));
$moderate('unspam', $id);
pin('nor after the spam mark is gone', [ForbiddenException::LISTING_BLOCKED, 0], [$edit($id, $seller), $enabled($id)]);
$moderate('enable', $id);
pin('unblocked, it is on and the seller edits it', [1, 'saved'], [$enabled($id), $edit($id, $seller)]);

harness_section('hidden by reports or by the keyword filter');
$reported = seed_item($admin, $cat, $owner, 'Lamp');
osc_item_report_record($reported, 'spam');
pin('reports at the limit hide it, and it says so', [0, [Off::REPORTS]], [$enabled($reported), $why($reported)]);
pin('the seller cannot edit it', ForbiddenException::LISTING_BLOCKED, $edit($reported, $seller));
check('a Block by the admin on top changes nothing', !$moderate('disable', $reported));
pin('but reads as the admin\'s', [Off::ADMIN], $why($reported));
$casino = seed_item($admin, $cat, $owner, 'Casino night');
osc_keyword_spam_enforce(Item::getInstance()->findByPrimaryKey($casino));
pin('a keyword hit is hidden and spam', [Off::KEYWORD, Off::SPAM], $why($casino));
pin('the seller cannot edit it', ForbiddenException::LISTING_BLOCKED, $edit($casino, $seller));
$moderate('unspam', $casino);
$moderate('enable', $casino);
pin('the admin clears it', [1, []], [$enabled($casino), $why($casino)]);

harness_section('category off, then the owner blocked');
$cat   = $category();
$owner = $user();
$id    = seed_item($admin, $cat, $owner, 'Lamp');
$switch($cat, false);
$account($owner, false);
pin('off for both', [Off::ACCOUNT, Off::CATEGORY], $why($id));
$switch($cat, true);
pin('the category comes back: it stays off for its owner', [0, [Off::ACCOUNT]], [$enabled($id), $why($id)]);
$account($owner, true);
pin('the owner comes back: it is on', [1, []], [$enabled($id), $why($id)]);

harness_section('the owner blocked, then the category off');
$cat   = $category();
$owner = $user();
$id    = seed_item($admin, $cat, $owner, 'Lamp');
$account($owner, false);
$switch($cat, false);
$account($owner, true);
pin('the owner comes back: it stays off with its category', [0, [Off::CATEGORY]], [$enabled($id), $why($id)]);
$switch($cat, true);
pin('the category comes back: it is on', [1, []], [$enabled($id), $why($id)]);

harness_section('a block outlasts the category and the owner');
$cat     = $category();
$owner   = $user();
$blocked = seed_item($admin, $cat, $owner, 'Lamp');
$before  = seed_item($admin, $cat, $owner, 'Lamp', 10, 1, 0);
$waiting = seed_item($admin, $cat, $owner, 'Lamp', 10, 1, 0);
ListingApproval::await($waiting);
$switch($cat, false);
$moderate('disable', $blocked);
$switch($cat, true);
pin('blocked inside an off category, off before it, or waiting: all stay off', [0, 0, 0], [$enabled($blocked), $enabled($before), $enabled($waiting)]);
pin('and read as before', [[Off::ADMIN], [Off::ADMIN], [Off::APPROVAL]], [$why($blocked), $why($before), $why($waiting)]);
$account($owner, false);
$account($owner, true);
pin('so they do when the owner goes and comes back', [0, 0, 0], [$enabled($blocked), $enabled($before), $enabled($waiting)]);

harness_section('Unblock while the owner or the category is off');
$cat   = $category();
$owner = $user();
$id    = seed_item($admin, $cat, $owner, 'Lamp');
$plain = seed_item($admin, $cat, $owner, 'Lamp');
$moderate('disable', $id);
$account($owner, false);
check('Unblock takes the block off', $moderate('enable', $id));
pin('the listing stays off for its owner', [0, [Off::ACCOUNT]], [$enabled($id), $why($id)]);
check('on a listing that is off only for its owner it changes nothing', !$moderate('enable', $plain));
pin('and it stays off', [0, [Off::ACCOUNT]], [$enabled($plain), $why($plain)]);
ListingModeration::make()->applyFlags($plain, ['blocked' => false], 1, '');
pin('blocked: false, as the API sends it, leaves it off too', [0, [Off::ACCOUNT]], [$enabled($plain), $why($plain)]);
$account($owner, true);
pin('both are on with the owner', [1, 1], [$enabled($id), $enabled($plain)]);
$held = seed_item($admin, $cat, $owner, 'Lamp', 10, 1, 0);
ListingApproval::await($held);
$switch($cat, false);
check('approving in an off category is a change', $moderate('enable', $held));
pin('it no longer waits, and is off with its category', [0, [Off::CATEGORY]], [$enabled($held), $why($held)]);
$switch($cat, true);
pin('and on with it', 1, $enabled($held));

harness_section('a listing given to another owner');
$cat   = $category();
$owner = $user();
$other = $user();
$id    = seed_item($admin, $cat, $owner, 'Lamp');
$account($owner, false);
pin('the admin gives it to a user who is on: it is on', ['saved', 1, []], [$edit($id, $boss, ['ownerId' => (string) $other]), $enabled($id), $why($id)]);
$account($owner, true);
$mine = seed_item($admin, $cat, $owner, 'Lamp');
$moderate('disable', $mine);
$account($owner, false);
pin('a blocked one stays blocked', ['saved', 0, [Off::ADMIN]], [$edit($mine, $boss, ['ownerId' => (string) $other]), $enabled($mine), $why($mine)]);

harness_section('waiting for approval for more than a year');
$cat   = $category();
$owner = $user();
$id    = seed_item($admin, $cat, $owner, 'Lamp', 10, 1, 0);
ListingApproval::await($id);
Db::execute("UPDATE {$p}t_key_value SET dt_expires = DATE_SUB(dt_expires, INTERVAL 366 DAY) WHERE s_group = ? AND s_key = ?", [ListingApproval::GROUP, (string) $id]);
pin('it still waits, and its seller may edit it', [[Off::APPROVAL], true, ListingPolicy::ALLOWED], [$why($id), ListingApproval::waits($id), ListingPolicy::mayEdit($id, Actor::user($owner, '10.0.0.9'))]);

harness_section('an edit held for the admin on a listing that waits for its owner');
$cat    = $category();
$owner  = $user();
$seller = Actor::user($owner, '10.0.0.9');
$id     = seed_item($admin, $cat, $owner, 'Lamp', 10, 0);
ListingApproval::await($id, ListingApproval::VALIDATE);
osc_set_preference('moderate_admin_edit', '1', 'osclass', 'BOOLEAN');
osc_reset_preferences();
pin('the edit is saved and the listing waits for approval', ['saved', [Off::APPROVAL, Off::VALIDATION]], [$edit($id, $seller), $why($id)]);
pin('its seller may still edit it', 'saved', $edit($id, $seller));
osc_set_preference('moderate_admin_edit', '0', 'osclass', 'BOOLEAN');
osc_reset_preferences();
$switch($cat, false);
$switch($cat, true);
pin('it does not come back with its category', 0, $enabled($id));

harness_section('a plugin enables a category\'s listings');
$cat      = $category();
$owner    = $user();
$banned   = $user();
$ofBanned = seed_item($admin, $cat, $banned, 'Lamp');
$account($banned, false);
$waiting = seed_item($admin, $cat, $owner, 'Lamp', 10, 1, 0);
ListingApproval::await($waiting);
$blocked = seed_item($admin, $cat, $owner, 'Lamp');
$moderate('disable', $blocked);
Item::getInstance()->enableByCategory(1, [$cat]);
pin('a blocked one comes on; a blocked owner\'s and a waiting one stay off', [1, 0, 0], [$enabled($blocked), $enabled($ofBanned), $enabled($waiting)]);
check('and the block mark is gone', (new KeyValue())->get(Off::GROUP, (string) $blocked) === null);
$account($banned, true);
pin('the owner comes back, and so does the listing', 1, $enabled($ofBanned));

harness_section('a listing paid for while its category or its owner is off');
$counted = static fn (int $userId): int => (int) Db::scalar("SELECT i_items FROM {$p}t_user WHERE pk_i_id = ?", [$userId]);
$held    = static function (int $cat, int $owner) use ($admin, $p): int {
    $id = seed_item($admin, $cat, $owner, 'Lamp', 10, 0, 0);
    Db::execute("UPDATE {$p}t_item SET dt_first_pub_date = NULL WHERE pk_i_id = ?", [$id]);
    ListingHoldJobs::queue($id, 7);

    return $id;
};
$cat   = $category();
$owner = $user();
$id    = $held($cat, $owner);
$switch($cat, false);
check('it is published', (new ListingService())->publish($id, Actor::user($owner, '10.0.0.9')));
pin('and is off with its category, uncounted', [0, [Off::CATEGORY], 0], [$enabled($id), $why($id), $counted($owner)]);
$switch($cat, true);
pin('it is on when the category is back', [1, []], [$enabled($id), $why($id)]);
$id = $held($cat, $owner);
$account($owner, false);
check('the admin publishes it without payment', (new ListingService())->publish($id, $boss));
pin('and it is off with its owner', [0, [Off::ACCOUNT]], [$enabled($id), $why($id)]);
$account($owner, true);
pin('it is on when the owner is back, and both listings are counted', [1, [], 2], [$enabled($id), $why($id), $counted($owner)]);

harness_section('a deleted listing');
$id = seed_item($admin, $cat, $owner, 'Lamp');
$moderate('disable', $id);
Item::getInstance()->deleteByPrimaryKey($id);
pin('leaves no mark', 0, (int) Db::scalar("SELECT COUNT(*) FROM {$p}t_key_value WHERE s_key = ?", [(string) $id]));

harness_section('the update of a site with the old marks');
$marks     = new KeyValue();
$migration = require ABS_PATH . 'oc-includes/osclass/installer/migrations/0110_listing_block_marks.php';
$off       = static fn (int $cat, ?int $owner): int => seed_item($admin, $cat, $owner, 'Lamp', 10, 1, 0);
$closed    = seed_category($admin, 'Closed', null, 'en_US', 0);
$open      = $category();
$gone      = $user(1, 0);
$here      = $user();
// Set 1: in an off category, with the old mark that said "off for something else too".
$keptOff = $off($closed, $here);
$marks->set('category.kept_off', (string) $keptOff, null);
$withCategory = $off($closed, $here);
$keptWaiting  = $off($closed, $here);
$marks->set('category.kept_off', (string) $keptWaiting, null);
ListingApproval::await($keptWaiting, ListingApproval::EDIT);
$keptAccount = $off($closed, $gone);
$marks->set('category.kept_off', (string) $keptAccount, null);
$marks->set('account.blocked_listing', (string) $keptAccount, (string) $gone);
$keptUnconfirmed = $off($closed, $here);
$marks->set('category.kept_off', (string) $keptUnconfirmed, null);
ListingApproval::await($keptUnconfirmed, ListingApproval::VALIDATE);
// Set 2: of an owner who is off, with no account mark.
$ownBlock    = $off($open, $gone);
$withAccount = $off($open, $gone);
$marks->set('account.blocked_listing', (string) $withAccount, (string) $gone);
$unpaid = $off($open, $gone);
Db::execute("UPDATE {$p}t_item SET b_active = 0, dt_first_pub_date = NULL WHERE pk_i_id = ?", [$unpaid]);
$plain = $off($open, $here);
ListingApproval::await($plain);
Db::execute("UPDATE {$p}t_key_value SET dt_expires = ? WHERE s_group = ? AND s_key = ?", ['2030-01-01 00:00:00', ListingApproval::GROUP, (string) $plain]);
$count = static fn (): int => (int) Db::scalar("SELECT COUNT(*) FROM {$p}t_key_value WHERE s_group = ?", [Off::GROUP]);
$had   = $count();
$migration->up(Connection::getInstance());
$once = $count();
$migration->up(Connection::getInstance());
pin('two runs mark the three blocked listings once', [3, 3], [$once - $had, $count() - $had]);
pin('the blocked ones read as blocked', [[Off::ADMIN, Off::CATEGORY], [Off::ADMIN, Off::ACCOUNT]], [$why($keptOff), $why($ownBlock)]);
pin('so does one that was kept off while it waited for its owner\'s e-mail only', [Off::ADMIN, Off::CATEGORY], $why($keptUnconfirmed));
pin('the ones off only with their parent do not', [[Off::CATEGORY], [Off::ACCOUNT, Off::CATEGORY], [Off::ACCOUNT]], [$why($withCategory), $why($keptAccount), $why($withAccount)]);
pin('one that waits keeps waiting, one unpaid stays unpaid', [[Off::APPROVAL, Off::CATEGORY], [Off::UNPAID, Off::ACCOUNT]], [$why($keptWaiting), $why($unpaid)]);
pin('an approval mark no longer ends', null, Db::scalar("SELECT dt_expires FROM {$p}t_key_value WHERE s_group = ? AND s_key = ?", [ListingApproval::GROUP, (string) $plain]));
$switch($closed, true);
$account($gone, true);
pin('the parents come back: the blocked stay off, the others are on', [0, 0, 1, 1, 1], array_map($enabled, [$keptOff, $ownBlock, $withCategory, $keptAccount, $withAccount]));

exit(harness_result());
