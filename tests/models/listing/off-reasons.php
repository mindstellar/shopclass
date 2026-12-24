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
 * ListingOffReasons names every reason a listing is not live, reads a page of rows in three
 * queries, and tells which listings come back when their category or owner does.
 *
 * Usage:  php tests/models/listing/off-reasons.php   (standalone, own scratch database)
 *         php tests/run-models.php off-reasons       (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\database\Db;
use mindstellar\listing\ListingOffReasons as Off;
use mindstellar\listing\ListingStore;
use mindstellar\model\KeyValue;
use mindstellar\moderation\ListingApproval;

$admin = api_admin_boot('osc_models_off_reasons');
$p     = DB_TABLE_PREFIX;
$en    = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cars   = seed_category($admin, 'Cars', null, $en);
$closed = seed_category($admin, 'Closed', null, $en, 0);
$sue    = seed_user($admin, 'sue', 'sue@example.test');
$banned = seed_user($admin, 'banned', 'banned@example.test', 1, 0);
$fresh  = seed_user($admin, 'fresh', 'fresh@example.test', 0, 1);

$marks = new KeyValue();
$row   = static fn (int $id): array => Db::stringifyRow((array) ListingStore::find($id, ['*']));
$set   = static fn (int $id, string $sql): int => Db::execute("UPDATE {$p}t_item SET $sql WHERE pk_i_id = ?", [$id]);
$why   = static fn (int $id): array => Off::of($row($id));
$item  = static fn (int $enabled = 0, ?int $user = null, ?int $category = null): int => seed_item($admin, $category ?? $cars, $user ?? $sue, 'Blue sedan', 10, 1, $enabled);

harness_section('each reason alone');
$live = $item(1);
pin('a live listing has none', [], $why($live));
pin('and costs no query', 0, harness_query_count(static fn () => Off::of($row($live))) - harness_query_count(static fn () => $row($live)));

$plain = $item();
pin('off with nothing on record is an admin block', [Off::ADMIN], $why($plain));
foreach (Off::BLOCKS as $by) {
    $id = $item();
    check("block($by) is new", Off::block($id, $by));
    pin("a $by block", [$by], $why($id));
    check('it counts as a block', Off::hasBlock($why($id)));
}
$unpaid = $item();
$set($unpaid, 'b_active = 0, dt_first_pub_date = NULL');
pin('waiting for payment', [Off::UNPAID], $why($unpaid));
$unpaidBlocked = $item();
$set($unpaidBlocked, 'dt_first_pub_date = NULL');
ListingStore::markUnpaidBlock($unpaidBlocked);
pin('blocked while unpaid is a block and unpaid', [Off::ADMIN, Off::UNPAID], $why($unpaidBlocked));
foreach ([ListingApproval::POST, ListingApproval::EDIT] as $state) {
    $id = $item();
    ListingApproval::await($id, $state);
    pin("a held $state waits for approval", [Off::APPROVAL], $why($id));
    check('which is no block', !Off::hasBlock($why($id)));
}
$old = $item();
$marks->set(ListingApproval::GROUP, (string) $old, null);
pin('an old approval mark with no state too', [Off::APPROVAL], $why($old));
$validate = $item();
ListingApproval::await($validate, ListingApproval::VALIDATE);
pin('a mark that waits for the owner only is no approval', [Off::ADMIN], $why($validate));
pin('the owner is blocked', [Off::ACCOUNT], $why($item(0, $banned)));
pin('the owner never confirmed', [Off::ACCOUNT], $why($item(0, $fresh)));
pin('the category is off', [Off::CATEGORY], $why($item(0, null, $closed)));
$guest = seed_item($admin, $cars, null, 'Guest', 10, 1, 0);
pin('a guest listing has no owner to be off', [Off::ADMIN], $why($guest));
$spam = $item(1);
$set($spam, 'b_spam = 1');
pin('spam', [Off::SPAM], $why($spam));
$inactive = seed_item($admin, $cars, $sue, 'Unconfirmed', 10, 0, 1);
pin('waiting for its owner', [Off::PENDING], $why($inactive));
$ended = $item(1);
$set($ended, "dt_expiration = '2001-01-01 00:00:00'");
pin('ended', [Off::EXPIRED], $why($ended));
pin('not yet ended at an earlier time', [], Off::of($row($ended), strtotime('2000-01-01')));

harness_section('several at once');
$both = $item(0, $banned, $closed);
pin('owner and category', [Off::ACCOUNT, Off::CATEGORY], $why($both));
Off::block($both, Off::REPORTS);
$set($both, 'b_spam = 1');
pin('a block comes first', [Off::REPORTS, Off::ACCOUNT, Off::CATEGORY, Off::SPAM], $why($both));
check('an admin block replaces a block from reports', !Off::block($both));
pin('and reads as the admin', Off::ADMIN, $why($both)[0]);
$kept = $item();
Off::block($kept);
check('a block from the keyword filter is not new', !Off::block($kept, Off::KEYWORD));
pin('and leaves the admin block', [Off::ADMIN], $why($kept));
check('unblock() drops the mark', Off::unblock($kept));
check('once', !Off::unblock($kept));
$refused = null;
try {
    Off::block($kept, Off::CATEGORY);
} catch (\InvalidArgumentException $e) {
    $refused = 'refused';
}
pin('a reason that is no block is refused', 'refused', $refused);
foreach ([...Off::BLOCKS, ...Off::PARENTS] as $reason) {
    pin("$reason is shown, with a text", [$reason, true], [Off::shown([$reason, Off::SPAM]), Off::label($reason) !== '']);
}

harness_section('a page of rows');
$ids  = array_map('intval', array_column(Db::select("SELECT pk_i_id FROM {$p}t_item ORDER BY pk_i_id"), 'pk_i_id'));
$rows = array_map($row, $ids);
check('the page has every kind', count($rows) >= 20);
$each = [];
foreach ($rows as $one) {
    $each[(int) $one['pk_i_id']] = Off::of($one);
}
pin('among() equals of() per row', $each, Off::among($rows));
pin('in three queries', 3, harness_query_count(static fn () => Off::among($rows)));
pin('and none for rows that are all on', 0, harness_query_count(static fn () => Off::among([$row($live), $row($spam)])) - 2 * harness_query_count(static fn () => $row($live)));

harness_section('forget');
$gone = $item();
Off::block($gone);
ListingApproval::await($gone);
Off::forget($gone);
pin('a deleted listing leaves no mark', 0, (int) Db::scalar("SELECT COUNT(*) FROM {$p}t_key_value WHERE s_key = ?", [(string) $gone]));

harness_section('a parent goes off and comes back');
$bikes  = seed_category($admin, 'Bikes', null, $en);
$tom    = seed_user($admin, 'tom', 'tom@example.test');
$on     = $item(1, $tom, $bikes);
$wasOff = $item(0, $tom, $bikes);
$waits  = $item(0, $tom, $bikes);
ListingApproval::await($waits);
$owing = $item(0, $tom, $bikes);
$set($owing, 'b_active = 0, dt_first_pub_date = NULL');
$unconfirmed = seed_item($admin, $bikes, $tom, 'Unconfirmed', 10, 0, 1);
ListingApproval::await($unconfirmed, ListingApproval::VALIDATE);
$ann      = seed_user($admin, 'ann', 'ann@example.test', 1, 0);
$ofBanned = $item(1, $ann, $bikes);
$stale    = $item(1, $tom, $bikes);
Off::block($stale);

Off::keepOffInCategories([$bikes]);
pin('the listing that was off before gets a block mark', [Off::ADMIN], array_column(Db::select("SELECT s_state FROM {$p}t_key_value WHERE s_group = ? AND s_key = ?", [Off::GROUP, (string) $wasOff]), 's_state'));
check('a listing that is on loses a stale one', $marks->get(Off::GROUP, (string) $stale) === null);
Db::execute("UPDATE {$p}t_category SET b_enabled = 0 WHERE pk_i_id = ?", [$bikes]);
Db::execute("UPDATE {$p}t_item SET b_enabled = 0 WHERE fk_i_category_id = ?", [$bikes]);
pin('nothing comes back while the category is off', [], Off::restorableInCategories([$bikes], 0, 50));
pin('the listing that went off with it reads so', [Off::CATEGORY], $why($on));
pin('the earlier block is still a block', [Off::ADMIN, Off::CATEGORY], $why($wasOff));
Db::execute("UPDATE {$p}t_category SET b_enabled = 1 WHERE pk_i_id = ?", [$bikes]);
pin('back on: the ones that went off with it, not the blocked, waiting, unpaid or banned', [$on, $unconfirmed, $stale], Off::restorableInCategories([$bikes], 0, 50));
pin('in pages', [[$on], [$unconfirmed, $stale]], [Off::restorableInCategories([$bikes], 0, 1), Off::restorableInCategories([$bikes], $on, 50)]);
Db::execute("UPDATE {$p}t_user SET b_enabled = 1 WHERE pk_i_id = ?", [$ann]);
pin('the banned owner\'s listing comes back with its owner', [$ofBanned], Off::restorableOfUser($ann, 0, 50));

harness_section('the rule in SQL gives what the rule in PHP gives');
$open  = seed_category($admin, 'Open', null, $en);
$shut  = seed_category($admin, 'Shut', null, $en, 0);
$owners = ['on' => seed_user($admin, 'mia', 'mia@example.test'), 'banned' => seed_user($admin, 'max', 'max@example.test', 1, 0),
    'unconfirmed' => seed_user($admin, 'moe', 'moe@example.test', 0, 1), 'guest' => null];
$core  = [...Off::BLOCKS, Off::UNPAID, Off::APPROVAL, ...Off::PARENTS];
$mixed = [];
foreach ([null, Off::ADMIN, Off::REPORTS, Off::KEYWORD, Off::REFUSED] as $block) {
    foreach (['paid', 'held', 'unpaid block'] as $payment) {
        foreach ([null, ListingApproval::POST, ListingApproval::EDIT, 'old', ListingApproval::VALIDATE, ListingApproval::APPROVED] as $approval) {
            foreach ($owners as $owner) {
                foreach ([$open, $shut] as $category) {
                    $id = seed_item($admin, $category, $owner, 'Mixed', 10, 1, 0);
                    if ($block !== null) {
                        $marks->set(Off::GROUP, (string) $id, null, null, $block);
                    }
                    if ($payment === 'held') {
                        $set($id, 'b_active = 0, dt_first_pub_date = NULL');
                    } elseif ($payment === 'unpaid block') {
                        ListingStore::markUnpaidBlock($id);
                    }
                    if ($approval !== null) {
                        $marks->set(ListingApproval::GROUP, (string) $id, null, null, $approval === 'old' ? null : $approval);
                    }
                    $mixed[$id] = ['block' => in_array($block, Off::BLOCKS, true), 'owner' => $owner];
                }
            }
        }
    }
}
$mixed[seed_item($admin, $open, $owners['on'], 'Live', 10, 1, 1)] = ['block' => false, 'owner' => $owners['on']];
$read    = Off::among(array_map($row, array_keys($mixed)));
$reasons = array_map(static fn (array $all): array => array_values(array_intersect($all, $core)), $read);
$seen    = array_values(array_unique(array_merge(...array_values($reasons))));
pin('the rows have every reason that keeps a listing off', [], array_values(array_diff($core, $seen)));
pin('and the reasons that do not are the known ones', [Off::SPAM, Off::PENDING, Off::EXPIRED], array_values(array_diff(Off::ALL, $core)));
// No reason on record: of() reads it as an admin block, and it has no block mark.
$unexplained = array_keys(array_filter($reasons, static fn (array $why, int $id): bool => $why === [Off::ADMIN] && !$mixed[$id]['block'], ARRAY_FILTER_USE_BOTH));
check('some rows have no reason and most have one', count($unexplained) > 5 && count($unexplained) < count($mixed) / 4);
pin('restorableInCategories() gives the rows with no reason', $unexplained, Off::restorableInCategories([$open, $shut], 0, 5000));
foreach ($owners as $name => $owner) {
    if ($owner !== null) {
        $own = array_values(array_filter($unexplained, static fn (int $id): bool => $mixed[$id]['owner'] === $owner));
        pin("restorableOfUser() too, for the owner who is $name", $own, Off::restorableOfUser($owner, 0, 5000));
    }
}
$blockMarks = static fn (): array => array_map('intval', array_column(Db::select(
    "SELECT s_key FROM {$p}t_key_value WHERE s_group = ? AND s_key IN (" . implode(',', array_keys($mixed)) . ') ORDER BY CAST(s_key AS UNSIGNED)',
    [Off::GROUP]
), 's_key'));
$before = $blockMarks();
Off::keepOffInCategories([$open, $shut]);
pin('keepOffInCategories() marks the rows with no reason', $unexplained, array_values(array_diff($blockMarks(), array_diff($before, $unexplained))));
pin('as an admin block', [Off::ADMIN], array_values(array_unique(array_map(static fn (int $id): string => (string) $marks->get(Off::GROUP, (string) $id)['state'], array_diff($unexplained, $before)))));
// A block and nothing else: the reasons name one block.
$onlyBlock = array_keys(array_filter($reasons, static fn (array $why): bool => count($why) === 1 && in_array($why[0], Off::BLOCKS, true)));
$before    = $blockMarks();
Off::forgetBlocksInCategories([$open, $shut]);
pin('forgetBlocksInCategories() drops the mark of the rows only a block keeps off', array_values(array_intersect($before, $onlyBlock)), array_values(array_diff($before, $blockMarks())));
check('and that is not every mark', $blockMarks() !== []);

exit(harness_result());
