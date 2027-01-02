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
 * The review counts: each kind's number against seeded rows, and the t_key_value snapshot (warm
 * reads run no count, changes mark it stale once per request, a busy lock serves old numbers).
 *
 * Usage:  php tests/models/admin/review-counts.php       (standalone, own scratch database)
 *         php tests/run-models.php review-counts   (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';

use mindstellar\admin\review\ReviewCounts;
use mindstellar\admin\review\ReviewKind;
use mindstellar\admin\review\ReviewQueue;
use mindstellar\billing\Billing;
use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;
use mindstellar\billing\ReturnIndex;
use mindstellar\database\Db;
use mindstellar\model\KeyValue;
use mindstellar\moderation\ListingApproval;
use mindstellar\moderation\ListingReviewQuery;

$admin = scratchdb_session('osc_models_review_counts');
$p     = DB_TABLE_PREFIX;
$kv    = new KeyValue();
$site  = static function (string $mode, bool $messaging): void {
    osc_set_preference('site_mode', $mode);
    osc_set_preference('enabled_users', '1', 'osclass', 'BOOLEAN');
    osc_set_preference('enabled_messaging', $messaging ? '1' : '0', 'osclass', 'BOOLEAN');
    osc_reset_preferences();
    scratchdb_forget_cache();
};
$site('classifieds', true);
$en   = seed_locale($admin);
$cat  = seed_category($admin, 'Cars', null, $en);
$sue  = seed_user($admin, 'sue', 'sue@example.test');
$bob  = seed_user($admin, 'bob', 'bob@example.test');
$item = static fn (int $enabled = 1, int $active = 1): int => seed_item($admin, $cat, $sue, 'A car', 10, $active, $enabled);

harness_section('each kind\'s number');
$post = $item(0);
ListingApproval::await($post);
$edit = $item(0);
ListingApproval::await($edit, ListingApproval::EDIT);
$old = $item(0);
$kv->set(ListingApproval::GROUP, (string) $old, null, time() + 86400);
$validate = $item(1, 0);
ListingApproval::await($validate, ListingApproval::VALIDATE);
$item(0);
$expired = $item(0);
$kv->set(ListingApproval::GROUP, (string) $expired, null, time() - 10);

$flagged = $item(0);
$admin->query("UPDATE {$p}t_item SET b_spam = 1 WHERE pk_i_id = $flagged");
ItemModerationLog::getInstance()->add($flagged, 'keyword', 'cheap', 'title', 'spam');
ItemModerationLog::getInstance()->add($flagged, 'keyword', 'cheap', 'description', 'spam');
$cleared = $item();
ItemModerationLog::getInstance()->add($cleared, 'keyword', 'cheap', 'title', 'spam');
$enabledHit = $item();
$admin->query("UPDATE {$p}t_item SET b_spam = 1 WHERE pk_i_id = $enabledHit");
ItemModerationLog::getInstance()->add($enabledHit, 'keyword', 'cheap', 'title', 'spam');
$marked = $item();
$admin->query("UPDATE {$p}t_item SET b_spam = 1 WHERE pk_i_id = $marked");
$report = static fn (int $id, string $column, int $n) => $admin->query("UPDATE {$p}t_item_stats SET $column = $n WHERE fk_i_item_id = $id");
$report($marked, 'i_num_spam', 1);

$reported = $item();
$report($reported, 'i_num_spam', 3);
$report($item(), 'i_num_offensive', 1);
$item();

$live = $item();
seed_comment($admin, $live, ['b_active' => 0]);
seed_comment($admin, $live, ['b_spam' => 1]);
seed_comment($admin, $live);

$thread = static function (int $item, string $state) use ($admin, $p, $sue, $bob): int {
    $admin->query("INSERT INTO {$p}t_conversation (fk_i_item_id, fk_i_buyer_id, fk_i_seller_id, s_state, dt_created, dt_last_message) VALUES ($item, $bob, $sue, '$state', NOW(), NOW())");

    return (int) $admin->insert_id;
};
$open = $thread($live, 'open');
foreach (['held', 'held', 'sent'] as $state) {
    $admin->query("INSERT INTO {$p}t_message (fk_i_conversation_id, fk_i_sender_id, s_body, s_state, dt_created) VALUES ($open, $bob, 'Hi', '$state', NOW())");
}
$thread($reported, 'reported');

$classifieds = [
    'listing.held' => 3, 'listing.flagged' => 1, 'listing.reported' => 2, 'comment.pending' => 2,
    'message.held' => 2, 'conversation.reported' => 1,
];
pin('classifieds: held post, held edit and an old marker wait; a validation, a plain block and an expired marker do not', $classifieds, (new ReviewQueue())->counts());
$screen = (int) Db::scalar("SELECT COUNT(*) FROM {$p}t_item i JOIN {$p}t_item_stats s ON s.fk_i_item_id = i.pk_i_id WHERE (" . ListingReviewQuery::ANY_REPORT . ') AND i.b_spam = 0');
pin('the reported count is the Reported listings screen\'s rows not marked spam', $classifieds['listing.reported'], $screen);
pin('a keyword hit an admin enabled is no longer flagged', 1, ListingReviewQuery::flagged());

$kv->deleteGroup(ReviewCounts::GROUP);
$site('shop', true);
$requested = static fn (string $key, string $state) => $kv->set(ReturnIndex::OPEN_GROUP, $key, null, null, $state);
$requested('1:1', 'requested');
$requested('2:1', 'requested');
$requested('3:1', 'accepted');
$paid = OrderStore::create($bob, 'offline', 10_000_000, 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee']);
Billing::markPaid($paid, null);
OrderStore::create($bob, 'offline', 10_000_000, 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Mug']);
scratchdb_forget_cache();
pin('a shop adds requested returns and orders to ship', $classifieds + ['order.return' => 2, 'order.to_ship' => 1], (new ReviewQueue())->counts());
$kv->deleteGroup(ReviewCounts::GROUP);
$site('classifieds', false);
pin('messaging off leaves the message kinds out', array_diff_key($classifieds, ['message.held' => 0, 'conversation.reported' => 0]), (new ReviewQueue())->counts());

harness_section('the snapshot');
$snapshot = static fn (): ?array => $kv->get(ReviewCounts::GROUP, ReviewCounts::KEY);
$state    = static fn (): ?string => ($row = $snapshot()) === null ? 'no row' : $row['state'];
$age      = static fn (int $seconds) => $admin->query("UPDATE {$p}t_key_value SET dt_created = DATE_SUB(dt_created, INTERVAL $seconds SECOND), dt_updated = DATE_SUB(COALESCE(dt_updated, dt_created), INTERVAL $seconds SECOND) WHERE s_group = 'review' AND s_key = 'counts'");
$kinds    = 4;
$kv->deleteGroup(ReviewCounts::GROUP);
$cold = harness_query_count(static fn () => (new ReviewQueue())->counts());
pin('a cold read runs one count per shown kind, a read, a claim, two writes and a release', $kinds + 5, $cold);
pin('and writes one fresh row', [null, 1], [$state(), (int) $admin->query("SELECT COUNT(*) FROM {$p}t_key_value WHERE s_group = 'review'")->fetch_row()[0]]);
pin('the lock is released', null, $kv->get(ReviewCounts::GROUP, ReviewCounts::LOCK));
pin('a warm read is one statement, no count', 1, harness_query_count(static fn () => (new ReviewQueue())->counts()));
$age(61);
pin('a snapshot older than a minute is rebuilt', $kinds + 5, harness_query_count(static fn () => (new ReviewQueue())->counts()));

$queue = new ReviewQueue();
$queue->counts();
$queue->changed('listing.held');
pin('changed() marks it stale', 'stale', $state());
$admin->query("UPDATE {$p}t_item SET b_enabled = 1 WHERE pk_i_id = $post");
pin('the next read rebuilds with the new number', 2, $queue->counts()['listing.held']);
pin('and the row is fresh again', null, $state());
$queue->changed('listing.held');
pin('a second change after the read marks it again', 'stale', $state());

$queue = new ReviewQueue();
$kv->set(ReviewCounts::GROUP, ReviewCounts::KEY, (string) json_encode($classifieds), time() + 86400);
$writes = harness_query_count(static function () use ($queue, $post): void {
    for ($i = 0; $i < 50; $i++) {
        $queue->changed('listing.held');
    }
});
pin('50 changes in one request write once', 1, $writes);
$queue->counts();
$queue->changed('listing.held');
pin('after a read in the same request the next change marks it again', 'stale', $state());

harness_section('the lock');
$stale = ['listing.held' => 9, 'listing.flagged' => 9, 'listing.reported' => 9, 'comment.pending' => 9];
$kv->set(ReviewCounts::GROUP, ReviewCounts::KEY, (string) json_encode($stale), time() + 86400, 'stale');
$kv->claim(ReviewCounts::GROUP, ReviewCounts::LOCK, time() + 30);
$numbers = [];
$spent   = harness_query_count(static function () use (&$numbers): void {
    $numbers = (new ReviewQueue())->counts();
});
pin('with the lock held elsewhere the stale numbers are served', $stale, $numbers);
pin('and no count runs: a read and a lost claim', 3, $spent);
$kv->deleteGroup(ReviewCounts::GROUP);
$kv->claim(ReviewCounts::GROUP, ReviewCounts::LOCK, time() + 30);
$spent = harness_query_count(static function () use (&$numbers): void {
    $numbers = (new ReviewQueue())->counts();
});
pin('with no row at all, zeros', array_fill_keys(array_keys($stale), 0), $numbers);
pin('and still no count', 3, $spent);
$admin->query("UPDATE {$p}t_key_value SET dt_created = DATE_SUB(dt_created, INTERVAL 31 SECOND), dt_expires = DATE_ADD(dt_expires, INTERVAL 1 HOUR) WHERE s_group = 'review' AND s_key = 'counts:lock'");
pin('a stuck lock older than 30 s is taken over', 2, (new ReviewQueue())->counts()['listing.held']);
pin('and released after the rebuild', null, $kv->get(ReviewCounts::GROUP, ReviewCounts::LOCK));

$kv->set(ReviewCounts::GROUP, ReviewCounts::KEY, (string) json_encode($stale), time() + 86400, 'stale');
$kv->claim(ReviewCounts::GROUP, ReviewCounts::LOCK, time() + 3600);
$admin->query("UPDATE {$p}t_key_value SET dt_created = DATE_SUB(dt_created, INTERVAL 20 SECOND) WHERE s_group = 'review' AND s_key = 'counts:lock'");
pin('a lock 20 s old is respected: the stale numbers are served', $stale, (new ReviewQueue())->counts());
$admin->query("UPDATE {$p}t_key_value SET dt_created = DATE_SUB(dt_created, INTERVAL 11 SECOND) WHERE s_group = 'review' AND s_key = 'counts:lock'");
pin('at 31 s it is taken over', 2, (new ReviewQueue())->counts()['listing.held']);

harness_section('the snapshot\'s kinds');
$kv->deleteGroup(ReviewCounts::GROUP);
$site('classifieds', false);
(new ReviewQueue())->counts();
$site('classifieds', true);
pin('a fresh snapshot without a shown kind is rebuilt', 2, (new ReviewQueue())->counts()['message.held']);
pin('and holds it from then on', 2, json_decode((string) $snapshot()['value'], true)['message.held'] ?? null);
$site('classifieds', false);

$stub = static fn (string $id, \Closure $count): ReviewKind => new ReviewKind($id, static fn (int $n): string => (string) $n, '', 'items', 'items_manage', 'items', 'Listings', ReviewKind::WARNING, $count);
$kv->deleteGroup(ReviewCounts::GROUP);
$counts = new ReviewCounts();
pin('a negative count is kept as 0', ['test.minus' => 0], $counts->read([$stub('test.minus', static fn (): int => -3)]));
pin('and stored as 0', ['test.minus' => 0], json_decode((string) $snapshot()['value'], true));

$kv->deleteGroup(ReviewCounts::GROUP);
$counts->read([$stub('test.race', static fn (): int => 1)]);
$age(61);
$numbers = $counts->read([$stub('test.race', static function () use ($counts): int {
    $counts->markStale();

    return 5;
})]);
pin('a change marked during a rebuild: the rebuild still answers', ['test.race' => 5], $numbers);
pin('but leaves the row stale, so the next read counts again', 'stale', $state());
pin('the next read rebuilds and saves', [['test.race' => 7], null], [$counts->read([$stub('test.race', static fn (): int => 7)]), $state()]);

harness_section('after commit, never thrown');
(new ReviewQueue())->counts();
Db::beginTransaction();
(new ReviewQueue())->changed('listing.held');
pin('inside a transaction nothing is marked yet', null, $state());
Db::rollBack();
pin('a rolled-back transaction marks nothing', null, $state());
Db::beginTransaction();
(new ReviewQueue())->changed('listing.held');
Db::commit();
pin('a committed one marks it', 'stale', $state());

$log = test_temp_dir('review-counts') . '/errors.log';
$was = ini_set('error_log', $log);
$admin->query("RENAME TABLE {$p}t_key_value TO {$p}t_key_value_away");
$thrown = null;
try {
    (new ReviewQueue())->changed('listing.held');
    $numbers = (new ReviewQueue())->counts();
} catch (\Throwable $e) {
    $thrown = $e->getMessage();
}
$admin->query("RENAME TABLE {$p}t_key_value_away TO {$p}t_key_value");
ini_set('error_log', (string) $was);
pin('a failing store is not thrown', null, $thrown);
check('it is logged', str_contains((string) @file_get_contents($log), 'ReviewQueue: counts not marked stale'));
pin('and the counts read as zeros', array_fill_keys(array_keys($stale), 0), $numbers);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
