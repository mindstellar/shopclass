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
 * The approval marker keeps why a listing waits, the Listings filter condition picks exactly the
 * waiting rows, and approving a held edit mails the owner while edit moderation is on.
 *
 * Usage:  php tests/models/listing/listing-approval-marker.php   (standalone, own scratch database)
 *         php tests/run-models.php listing-approval-marker        (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\database\Db;
use mindstellar\listing\ListingQuery;
use mindstellar\model\KeyValue;
use mindstellar\moderation\ListingApproval;
use mindstellar\moderation\ListingModeration;
use mindstellar\moderation\ListingReviewQuery;

$admin = api_admin_boot('osc_models_review_approval_marker');
$p     = DB_TABLE_PREFIX;
$en    = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Cars', null, $en);
$sue = seed_user($admin, 'sue', 'sue@example.test');
foreach (['moderate_items' => '-1', 'moderate_admin_post' => '0', 'moderate_admin_edit' => '1', 'notify_item_approved' => '1', 'language' => 'en_US'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
(require ABS_PATH . 'oc-includes/osclass/installer/migrations/0095_item_approved_mail.php')->up(\mindstellar\database\Connection::getInstance());
test_record_mail();

$item = static fn (int $enabled = 0, int $active = 1): int => seed_item($admin, $cat, $sue, 'Blue sedan', 10, $active, $enabled);

harness_section('the reason');
$edit = $item();
ListingApproval::await($edit, ListingApproval::EDIT);
pin('await(edit) stores state edit', 'edit', (new KeyValue())->get(ListingApproval::GROUP, (string) $edit)['state'] ?? null);
pin('why() reads it', 'edit', ListingApproval::why($edit));
$post = $item();
ListingApproval::await($post);
pin('a post is the default', 'post', ListingApproval::why($post));
$old = $item();
(new KeyValue())->set(ListingApproval::GROUP, (string) $old, null, time() + 86400);
pin('an old marker with no state reads as a post', 'post', ListingApproval::why($old));
pin('no marker, no reason', null, ListingApproval::why($item(1)));
$refused = null;
try {
    ListingApproval::await($post, 'spam');
} catch (\InvalidArgumentException $e) {
    $refused = 'refused';
}
pin('an unknown reason is refused', 'refused', $refused);

harness_section('the waiting filter');
$validate = $item(1, 0);
ListingApproval::await($validate, ListingApproval::VALIDATE);
$offValidate = $item(0, 0);
ListingApproval::await($offValidate, ListingApproval::VALIDATE);
$blocked = $item();
$liveMarked = $item(1);
ListingApproval::await($liveMarked);
$expired = $item();
(new KeyValue())->set(ListingApproval::GROUP, (string) $expired, null, time() - 5);
$rows = array_map('intval', array_column(Db::select("SELECT i.pk_i_id FROM {$p}t_item i WHERE " . ListingReviewQuery::waitingSql('i') . ' ORDER BY i.pk_i_id'), 'pk_i_id'));
pin('waitingSql() selects held posts, held edits and old markers only', [$edit, $post, $old], $rows);
pin('waiting() agrees', 3, ListingReviewQuery::waiting());
$table = Item::getInstance()->getTableName();
pin('it works on the bare table name too', 3, (int) Db::scalar("SELECT COUNT(*) FROM $table WHERE " . ListingReviewQuery::waitingSql($table)));
$refused = null;
try {
    ListingReviewQuery::waitingSql('i; DROP TABLE x');
} catch (\InvalidArgumentException $e) {
    $refused = 'refused';
}
pin('an alias that is not a plain name is refused', 'refused', $refused);

harness_section('approving a held edit');
$moderation = ListingModeration::make();
$approved   = static function (): array {
    $to               = array_column(array_filter(TestMailer::$sent, static fn (array $m): bool => str_contains($m['subject'], 'is approved')), 'to');
    TestMailer::$sent = [];

    return array_values($to);
};
check('the admin enables it', $moderation->apply('enable', $edit, 1, ''));
pin('the owner is mailed, with only edit moderation on', ['contact@example.test'], $approved());
pin('and the marker is gone', null, ListingApproval::why($edit));
$moderation->apply('disable', $edit, 1, '');
$moderation->apply('enable', $edit, 1, '');
pin('a later unblock sends nothing', [], $approved());

$quiet = $item();
ListingApproval::await($quiet, ListingApproval::EDIT);
osc_set_preference('notify_item_approved', '0', 'osclass', 'BOOLEAN');
osc_reset_preferences();
$moderation->apply('enable', $quiet, 1, '');
pin('not with notify_item_approved off', [], $approved());
osc_set_preference('notify_item_approved', '1', 'osclass', 'BOOLEAN');

$off = $item();
ListingApproval::await($off, ListingApproval::EDIT);
osc_set_preference('moderate_admin_edit', '0', 'osclass', 'BOOLEAN');
osc_reset_preferences();
$moderation->apply('enable', $off, 1, '');
pin('nor once edit moderation is off', [], $approved());
osc_set_preference('moderate_admin_edit', '1', 'osclass', 'BOOLEAN');
osc_reset_preferences();

$moderation->apply('enable', $post, 1, '');
pin('a held post with no moderation on mails nobody, as before', [], $approved());

harness_section('approving a listing marked as spam');
$spam = $item();
ListingApproval::await($spam, ListingApproval::EDIT);
$admin->query("UPDATE {$p}t_item SET b_spam = 1 WHERE pk_i_id = $spam");
check('the admin enables it', $moderation->apply('enable', $spam, 1, ''));
pin('the owner is not told it is approved while it does not show', [], $approved());
$moderation->apply('unspam', $spam, 1, '');
pin('but is when the spam mark is taken off', [['contact@example.test'], null], [$approved(), ListingApproval::why($spam)]);

harness_section('blocking a waiting listing');
$tab = static fn (int $id): array => array_values(array_filter(
    ListingQuery::ADMIN_TABS,
    static fn (string $name): bool => (int) Db::scalar("SELECT COUNT(*) FROM {$p}t_item i WHERE i.pk_i_id = $id AND " . ListingQuery::adminTabSql($name, 'i')) === 1
));
$logged = static fn (int $id): int => (int) Db::scalar("SELECT COUNT(*) FROM {$p}t_log WHERE s_section = 'item' AND s_action = 'disable' AND fk_i_id = ?", [$id]);
foreach ([ListingApproval::POST, ListingApproval::EDIT] as $why) {
    $id = $item();
    ListingApproval::await($id, $why);
    $count = ListingReviewQuery::waiting();
    pin("a held $why is on the Waiting tab", ['waiting'], $tab($id));
    pin("blocking the $why is a change, and is logged", [true, 1], [$moderation->apply('disable', $id, 1, ''), $logged($id)]);
    pin('it is on Blocked, and Waiting has one less', [['blocked'], $count - 1], [$tab($id), ListingReviewQuery::waiting()]);
    pin('blocking it again changes nothing', [false, 1], [$moderation->apply('disable', $id, 1, ''), $logged($id)]);
    $moderation->apply('enable', $id, 1, '');
    pin('unblocking makes it live and mails nobody', [['live'], []], [$tab($id), $approved()]);
}
$unconfirmed = $item(1, 0);
ListingApproval::await($unconfirmed, ListingApproval::VALIDATE);
$moderation->apply('disable', $unconfirmed, 1, '');
pin('a listing blocked before its owner confirmed it is on Blocked too', ['blocked'], $tab($unconfirmed));
$flagged = $item();
ListingApproval::await($flagged);
pin('blocked: true, as the API sends it, blocks a waiting listing', [['disable'], ['blocked']], [$moderation->applyFlags($flagged, ['blocked' => true], 1, ''), $tab($flagged)]);

exit(harness_result());
