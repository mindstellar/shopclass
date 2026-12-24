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
 * Why a listing is off, where two changes meet: an account confirmed again, an Unblock that
 * leaves the listing off, a new owner who is blocked, a bulk enable and a plugin's refusal.
 *
 * Usage:  php tests/models/listing/off-reasons-edges.php   (standalone, own scratch database)
 *         php tests/run-models.php off-reasons-edges       (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\boot\CoreServices;
use mindstellar\category\CategoryService;
use mindstellar\database\Db;
use mindstellar\exception\ConflictException;
use mindstellar\listing\event\ListingEnabling;
use mindstellar\listing\ListingCountStore;
use mindstellar\listing\ListingHoldJobs;
use mindstellar\listing\ListingOffReasons as Off;
use mindstellar\listing\ListingService;
use mindstellar\listing\ListingStatus;
use mindstellar\model\KeyValue;
use mindstellar\moderation\ListingApproval;
use mindstellar\moderation\ListingModeration;
use mindstellar\security\ActionToken;
use mindstellar\user\AccountService;
use mindstellar\user\UserStore;

$admin = api_admin_boot('osc_models_off_reasons_edges');
require __DIR__ . '/../../lib/off-reasons-kit.php';

harness_section('an account the admin deactivated is confirmed again');
$cat   = $category();
$owner = $user();
$id    = seed_item($admin, $cat, $owner, 'Lamp');
$mine  = seed_item($admin, $cat, $owner, 'Lamp');
$moderate('disable', $mine);
(new AccountService())->deactivate($owner, $boss);
pin('its listings are off with it', [[Off::ACCOUNT], [Off::ADMIN, Off::ACCOUNT]], [$why($id), $why($mine)]);
Db::execute("UPDATE {$p}t_user SET s_secret = ? WHERE pk_i_id = ?", [ActionToken::hash('code'), $owner]);
(new AccountService())->confirm($owner, 'code');
pin('the link brings them back, but not a blocked one', [1, 0], [$enabled($id), $enabled($mine)]);

harness_section('Unblock that leaves the listing off');
Preference::getInstance()->replace('report_threshold', '2');
osc_reset_preferences();
// An earlier report by somebody else.
$reportedBefore = static fn (int $id) => Db::execute(
    "INSERT INTO {$p}t_item_report_log (fk_i_item_id, s_reporter, s_ip, s_reason, dt_date) VALUES (?, 'someone-else', '10.1.0.1', 'spam', NOW())",
    [$id]
);
$cat = $category();
$id  = seed_item($admin, $cat, $user(), 'Lamp');
$reportedBefore($id);
osc_item_report_record($id, 'spam');
pin('two reports hide it', [Off::REPORTS], $why($id));
$switch($cat, false);
$moderate('enable', $id);
$switch($cat, true);
osc_item_report_record($id, 'spam');
pin('unblocked while its category was off, one new report does not hide it again', [1, []], [$enabled($id), $why($id)]);

harness_section('a live listing given to an owner who is blocked');
$cat    = $category();
$banned = $user();
$account($banned, false);
$id = seed_item($admin, $cat, $user(), 'Lamp');
pin('it goes off with the new owner', ['saved', 0, [Off::ACCOUNT]], [$edit($id, $boss, ['ownerId' => (string) $banned]), $enabled($id), $why($id)]);
$off = seed_item($admin, $cat, $user(), 'Lamp', 10, 1, 0);
pin('one that was off with nothing on record keeps its block under the new owner', ['saved', [Off::ADMIN, Off::ACCOUNT]], [$edit($off, $boss, ['ownerId' => (string) $banned]), $why($off)]);
$account($banned, true);
pin('and comes back with them', 1, $enabled($id));
pin('the blocked one does not', [0, [Off::ADMIN]], [$enabled($off), $why($off)]);

harness_section('a bulk enable while the category is still off');
$cat     = $category();
$blocked = seed_item($admin, $cat, $user(), 'Lamp');
$moderate('disable', $blocked);
$switch($cat, false);
Item::getInstance()->enableByCategory(1, [$cat]);
pin('it switches nothing on and keeps the block', [0, [Off::ADMIN, Off::CATEGORY]], [$enabled($blocked), $why($blocked)]);
$switch($cat, true);
pin('so the blocked listing stays off when the category is back', 0, $enabled($blocked));

harness_section('unblock and approve in one call, in a category that is off');
$cat = $category();
$id  = seed_item($admin, $cat, $user(), 'Lamp', 10, 0);
$moderate('disable', $id);
$switch($cat, false);
$flags = static function (int $id, array $flags): string {
    try {
        return Db::transaction(static fn (): string => implode(',', ListingModeration::make()->applyFlags($id, $flags, 1, '')));
    } catch (ConflictException $e) {
        return '409';
    }
};
check('it is not refused', $flags($id, ['blocked' => false, 'active' => true]) !== '409');
pin('both are saved: no block, validated, off with its category', [[Off::CATEGORY], '1'], [$why($id), $row($id)['b_active']]);
$switch($cat, true);
pin('and it is on with it', 1, $enabled($id));

harness_section('a listing a plugin refused when its category came back');
$cat    = $category();
$id     = seed_item($admin, $cat, $user(), 'Lamp');
$refuse = true;
CoreServices::dispatcher()->listen(ListingEnabling::class, static function (ListingEnabling $event) use (&$refuse, $id): void {
    if ($refuse && $event->itemId() === $id) {
        $event->veto('Not yet.');
    }
});
$switch($cat, false);
$switch($cat, true);
pin('it stays off', 0, $enabled($id));
$refuse = false;
$switch($cat, false);
$switch($cat, true);
pin('the next time the category comes back it is tried again, and keeps no mark', [1, null], [$enabled($id), (new KeyValue())->get(Off::GROUP, (string) $id)]);

harness_section('a listing moved out of an off category that a plugin refuses');
$shut = $category();
$open = $category();
$id   = seed_item($admin, $shut, $user(), 'Lamp');
$switch($shut, false);
$vetoMove = true;
CoreServices::dispatcher()->listen(ListingEnabling::class, static function (ListingEnabling $event) use (&$vetoMove, $id): void {
    if ($vetoMove && $event->itemId() === $id) {
        $event->veto('Not yet.');
    }
});
pin('it is moved and stays off, marked as refused', ['saved', 0, true], [$edit($id, $boss, ['catId' => (string) $open]), $enabled($id), Off::isRefused($id)]);
$vetoMove = false;
$switch($open, false);
$switch($open, true);
pin('so it is tried again when its category next comes back', 1, $enabled($id));

harness_section('a block after a plugin refused the listing');
$mark  = static fn (int $id): ?string => (new KeyValue())->get(Off::GROUP, (string) $id)['state'] ?? null;
$again = ['an admin\'s Block' => Off::ADMIN, 'blocked: true, as the API sends it' => Off::ADMIN, 'the keyword filter' => Off::KEYWORD];
foreach ($again as $by => $reason) {
    $refuse = true;
    $cat    = $category();
    $id     = seed_item($admin, $cat, $user(), 'Lamp');
    CoreServices::dispatcher()->listen(ListingEnabling::class, static function (ListingEnabling $event) use (&$refuse, $id): void {
        if ($refuse && $event->itemId() === $id) {
            $event->veto('Not yet.');
        }
    });
    $switch($cat, false);
    $switch($cat, true);
    $changed = match ($by) {
        'an admin\'s Block'  => $moderate('disable', $id),
        'the keyword filter' => (new ListingService())->disable($id, null, Off::KEYWORD) || true,
        default              => ListingModeration::make()->applyFlags($id, ['blocked' => true], 1, '') !== [],
    };
    pin("$by on a refused listing is a change, and is the block on record", [true, $reason], [$changed, $mark($id)]);
    $refuse = false;
    $switch($cat, false);
    $switch($cat, true);
    pin('so it stays off when the category comes back', 0, $enabled($id));
}

harness_section('guest listings claimed by an account that is blocked');
foreach (['activated by the admin', 'confirmed from the link'] as $how) {
    $cat   = $category();
    $owner = $user(0, 0);
    $guest = seed_item($admin, $cat, null, 'Lamp');
    $off   = seed_item($admin, $cat, null, 'Lamp', 10, 1, 0);
    Db::execute("UPDATE {$p}t_item SET s_contact_email = (SELECT s_email FROM {$p}t_user WHERE pk_i_id = ?) WHERE pk_i_id IN (?, ?)", [$owner, $guest, $off]);
    if ($how === 'activated by the admin') {
        (new AccountService())->activate($owner, $boss);
    } else {
        Db::execute("UPDATE {$p}t_user SET s_secret = ? WHERE pk_i_id = ?", [ActionToken::hash('code'), $owner]);
        (new AccountService())->confirm($owner, 'code');
    }
    pin("$how: the listing is theirs and off with them", [$owner, 0, [Off::ACCOUNT]], [(int) $row($guest)['fk_i_user_id'], $enabled($guest), $why($guest)]);
    pin('one that was off with nothing on record keeps its block', [$owner, [Off::ADMIN, Off::ACCOUNT]], [(int) $row($off)['fk_i_user_id'], $why($off)]);
    $account($owner, true);
    pin('and on when they are unblocked', 1, $enabled($guest));
    pin('the blocked one stays off', [0, [Off::ADMIN]], [$enabled($off), $why($off)]);
}

harness_section('a bulk enable of a listing that is blocked and waits for approval');
$cat = $category();
$id  = seed_item($admin, $cat, $user(), 'Lamp');
ListingApproval::await($id, ListingApproval::EDIT);
(new ListingService())->disable($id, null, Off::KEYWORD);
Item::getInstance()->enableByCategory(1, [$cat]);
pin('it stays off, and keeps its block', [0, [Off::KEYWORD, Off::APPROVAL]], [$enabled($id), $why($id)]);

harness_section('approved while it cannot go live yet');
require_once __DIR__ . '/../../lib/mail-recorder.php';
test_record_mail();
foreach (['moderate_admin_post' => '1', 'notify_item_approved' => '1'] as $k => $v) {
    Preference::getInstance()->replace($k, $v);
}
osc_reset_preferences();
$approvals = [];
osc_add_hook('item_approved', static function ($id) use (&$approvals): void {
    $approvals[] = (int) $id;
});
$told = static fn (): int => count(array_filter(TestMailer::$sent, static fn (array $mail): bool => str_contains($mail['subject'], 'approved')));
$cat  = $category();
$id   = seed_item($admin, $cat, $user(), 'Lamp', 10, 0, 0);
ListingApproval::await($id);
check('approved before its owner confirmed it', $moderate('enable', $id));
pin('it waits for its owner only, and nobody is told yet', [[Off::PENDING], [], 0], [$why($id), $approvals, $told()]);
$switch($cat, false);
$switch($cat, true);
pin('after its category went off and on it does not wait for approval again', [Off::PENDING], $why($id));
(new ListingService())->activate($id);
pin('its owner confirms it: live, and the approval is told once', [[], [$id], 1, null], [$why($id), $approvals, $told(), ListingApproval::why($id)]);

$approvals = TestMailer::$sent = [];
$cat = $category();
$id  = seed_item($admin, $cat, $user(), 'Lamp', 10, 1, 0);
ListingApproval::await($id);
$switch($cat, false);
check('approved while its category is off', $moderate('enable', $id));
pin('it is off with its category only, and nobody is told yet', [[Off::CATEGORY], [], 0], [$why($id), $approvals, $told()]);
$switch($cat, true);
pin('the category comes back: live, and the approval is told once', [1, [$id], 1, null], [$enabled($id), $approvals, $told(), ListingApproval::why($id)]);
$switch($cat, false);
$switch($cat, true);
pin('and not again the next time', [[$id], 1], [$approvals, $told()]);

$approvals = TestMailer::$sent = [];
$owner = $user();
$id    = seed_item($admin, $category(), $owner, 'Lamp', 10, 1, 0);
ListingApproval::await($id);
$account($owner, false);
$moderate('enable', $id);
$account($owner, true);
pin('approved while its owner was blocked: told once when the owner is back', [1, [$id], 1], [$enabled($id), $approvals, $told()]);
foreach (['moderate_admin_post' => '0'] as $k => $v) {
    Preference::getInstance()->replace($k, $v);
}
osc_reset_preferences();
TestMailer::$sent = [];

harness_section('the totals after the category and the owner went off and on');
$live   = implode(' AND ', ListingStatus::liveConditions());
$stored = static fn (int $owner, int $cat): array => [
    (int) Db::scalar("SELECT i_items FROM {$p}t_user WHERE pk_i_id = ?", [$owner]),
    (int) Db::scalar("SELECT i_num_items FROM {$p}t_category WHERE pk_i_id = ?", [$cat]),
    (int) Db::scalar("SELECT i_num_items FROM {$p}t_country WHERE pk_c_code = 'US'"),
];
$counted = static fn (int $owner, int $cat): array => [
    (int) Db::scalar("SELECT COUNT(*) FROM {$p}t_item WHERE fk_i_user_id = ? AND $live", [$owner]),
    (int) Db::scalar("SELECT COUNT(*) FROM {$p}t_item WHERE fk_i_category_id = ? AND $live", [$cat]),
    (int) ListingCountStore::countries()->recount(['US'])['US'],
];
$recount = static function () use ($p, $live): void {
    Db::execute("UPDATE {$p}t_user u SET u.i_items = (SELECT COUNT(*) FROM {$p}t_item WHERE fk_i_user_id = u.pk_i_id AND $live)");
    osc_update_cat_stats();
    ListingCountStore::countries()->set(ListingCountStore::countries()->recount(['US']));
};
/** A category and an owner with one listing, the totals as a full recount leaves them. */
$start = static function (int $active = 1) use ($admin, $category, $user, $recount): array {
    $cat   = $category();
    $owner = $user();
    $id    = seed_item($admin, $cat, $owner, 'Lamp', 10, $active);
    $recount();

    return [$cat, $owner, $id];
};
$orders = [
    'category off, owner blocked, category on, owner unblocked' => [['cat', false], ['owner', false], ['cat', true], ['owner', true]],
    'owner blocked, category off, owner unblocked, category on' => [['owner', false], ['cat', false], ['owner', true], ['cat', true]],
    'owner blocked, category off, category on, owner unblocked' => [['owner', false], ['cat', false], ['cat', true], ['owner', true]],
];
foreach ($orders as $order => $steps) {
    [$cat, $owner, $id] = $start();
    $during = [];
    foreach ($steps as [$what, $on]) {
        $what === 'cat' ? $switch($cat, $on) : $account($owner, $on);
        $during[] = $stored($owner, $cat) === $counted($owner, $cat);
    }
    pin("$order: the totals are right after each step", [true, true, true, true], $during);
    pin('and the listing is on and counted once', [1, 1], [$enabled($id), $stored($owner, $cat)[0]]);
}
[$cat, $owner, $id] = $start(0);
$switch($cat, false);
$moderate('activate', $id);
$switch($cat, true);
pin('approved while the category was off: on, and the totals are right', [1, $counted($owner, $cat)], [$enabled($id), $stored($owner, $cat)]);
[$cat, $owner, $id] = $start();
Db::execute("UPDATE {$p}t_item SET b_enabled = 0, b_active = 0, dt_first_pub_date = NULL WHERE pk_i_id = ?", [$id]);
ListingHoldJobs::queue($id, 7);
$recount();
$switch($cat, false);
(new ListingService())->publish($id, $boss);
$switch($cat, true);
pin('published while the category was off: on, and the totals are right', [1, $counted($owner, $cat)], [$enabled($id), $stored($owner, $cat)]);

[$cat, $owner, $id]    = $start();
[$cat2, $owner2, $id2] = $start();
$bulk = static fn (string $action): array => [
    CategoryService::make()->bulk($action, [$cat, $cat2])['failed'], $stored($owner, $cat) === $counted($owner, $cat), $stored($owner2, $cat2) === $counted($owner2, $cat2),
];
pin('two categories switched off together: the totals of both are right', [[], true, true, 0], [...$bulk('disable'), $stored($owner2, $cat2)[0]]);
pin('and on together', [[], true, true, 1], [...$bulk('enable'), $stored($owner2, $cat2)[0]]);

harness_section('a recount that fails');
[$cat, $owner, $id] = $start();
$admin->query("RENAME TABLE {$p}t_item_location TO {$p}t_item_location_off");
$log = ini_set('error_log', '/dev/null');
try {
    $saved = CategoryService::make()->bulk('disable', [$cat])['failed'] === [] ? 'saved' : 'not saved';
} catch (\Throwable $e) {
    $saved = 'threw ' . $e::class;
}
ini_set('error_log', (string) $log);
$admin->query("RENAME TABLE {$p}t_item_location_off TO {$p}t_item_location");
pin('categories switched off together are saved all the same, with their listings', ['saved', 0, 0], [$saved, (int) Db::scalar("SELECT b_enabled FROM {$p}t_category WHERE pk_i_id = ?", [$cat]), $enabled($id)]);

harness_section('a recount while a listing is being posted');
[$cat, $owner] = $start();
$admin->begin_transaction();
seed_item($admin, $cat, $owner, 'Being posted');
Db::execute('SET SESSION innodb_lock_wait_timeout = 1');
$recounted = static function (callable $recount): string {
    try {
        $recount();
    } catch (\mindstellar\database\DbException $e) {
        return 'waited for the post';
    }

    return 'done';
};
pin('the places are recounted without waiting for it', 'done', $recounted(static fn () => ListingCountStore::countries()->recountInCategories([$cat])));
pin('and the sellers', 'done', $recounted(static fn () => UserStore::recountInCategories([$cat])));
$admin->rollback();
Db::execute('SET SESSION innodb_lock_wait_timeout = 50');
[$cat, $owner, $id] = $start();
Db::execute("UPDATE {$p}t_user SET i_items = 7 WHERE pk_i_id = ?", [$owner]);
Db::execute("UPDATE {$p}t_country SET i_num_items = 7 WHERE pk_c_code = 'US'");
ListingCountStore::countries()->recountInCategories([$cat]);
pin('a recount corrects a wrong total: one seller changed', [1, true], [UserStore::recountInCategories([$cat]), $stored($owner, $cat) === $counted($owner, $cat)]);

exit(harness_result());
