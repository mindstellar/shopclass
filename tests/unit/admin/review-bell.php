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
 * The bell rows for the review kinds: one per kind above zero with the plural text and link,
 * moderators without order rows, hide per admin, and no check outside the admin.
 *
 * DB-free.  Usage:  php tests/unit/admin/review-bell.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/fake-key-value.php';

use mindstellar\admin\AdminNoticeFeed;
use mindstellar\admin\AdminNotices;
use mindstellar\admin\AdminNoticeStore;
use mindstellar\admin\review\ReviewChecks;
use mindstellar\admin\review\ReviewQueue;
use mindstellar\model\KeyValue;

final class CompleteFeed extends AdminNoticeFeed
{
    public function notices(AdminNoticeStore $s, int $admin, bool $moderator, int $now): array
    {
        return [[], true];
    }
}

$logFile = (string) tempnam(sys_get_temp_dir(), 'review_bell_');
ini_set('error_log', $logFile);

$site = static function (string $mode, bool $messaging): void {
    osc_set_preference('site_mode', $mode);
    osc_set_preference(\mindstellar\billing\Billing::PREF_ENABLED, '1', \mindstellar\billing\Billing::PREF_GROUP);
    osc_set_preference('enabled_users', '1');
    osc_set_preference('enabled_messaging', $messaging ? '1' : '0');
    osc_reset_preferences();
};
$seed = static function (array $counts): void {
    KeyValue::$rows = [];
    (new KeyValue())->set('review', 'counts', (string) json_encode($counts), time() + 86400);
};
$service = static fn (bool $inAdmin = true): AdminNotices => new AdminNotices(new AdminNoticeStore(), new CompleteFeed(), null, $inAdmin);
/** Rows of the bell for an admin, by id, as [text, link]. */
$rows = static function (AdminNotices $n, bool $moderator, int $admin = 1): array {
    $out = [];
    foreach ($n->view($admin, $moderator)->active as $row) {
        $out[$row->id] = [$row->text, $row->link, $row->type];
    }
    ksort($out);

    return $out;
};

$all = ['listing.held' => 3, 'listing.flagged' => 2, 'listing.reported' => 1, 'comment.pending' => 4, 'message.held' => 1, 'conversation.reported' => 2, 'order.return' => 1];

harness_section('one row per kind above zero');
$site('classifieds', true);
$seed($all);
$n = $service();
ReviewChecks::register($n, new ReviewQueue(), false);
$got = $rows($n, false);
$registered = static fn (AdminNotices $n): array => array_keys((new ReflectionProperty($n, 'checks'))->getValue($n));
pin('the ids', ['review:comment.pending', 'review:conversation.reported', 'review:listing.flagged', 'review:listing.held', 'review:listing.reported', 'review:message.held'], array_keys($got));
pin('plural text and link: held', ['3 new or edited listings wait for approval', '?page=items&waiting=1', 'warning'], $got['review:listing.held']);
pin('plural text: flagged', '2 listings hidden by the keyword filter', $got['review:listing.flagged'][0]);
pin('singular text: reported', '1 reported listing', $got['review:listing.reported'][0]);
pin('reported link', '?page=items&action=items_reported', $got['review:listing.reported'][1]);
pin('comments', ['4 comments wait for review', '?page=comments'], array_slice($got['review:comment.pending'], 0, 2));
pin('message singular', ['1 message held for review', '?page=messages'], array_slice($got['review:message.held'], 0, 2));
pin('conversations plural', '2 reported conversations', $got['review:conversation.reported'][0]);

$seed(['listing.held' => 1] + array_map(static fn (int $n): int => 0, $all));
$n = $service();
ReviewChecks::register($n, new ReviewQueue(), false);
pin('a kind at zero has no row', ['review:listing.held'], array_keys($rows($n, false)));

harness_section('shop kinds and moderators');
$site('shop', false);
$seed(['listing.held' => 1, 'listing.flagged' => 0, 'listing.reported' => 0, 'comment.pending' => 0, 'order.return' => 2]);
$n = $service();
ReviewChecks::register($n, new ReviewQueue(), false);
$got = $rows($n, false);
pin('an admin gets the returns row', ['2 returns to answer', '?page=billing&action=returns', 'info'], $got['review:order.return'] ?? null);
$n = $service();
ReviewChecks::register($n, new ReviewQueue(), true);
pin('a moderator gets no order rows', ['review:listing.held'], array_keys($rows($n, true)));
check('no order check is even registered for a moderator', !in_array('review:order.return', $registered($n), true) && !in_array('review:order.to_ship', $registered($n), true));

harness_section('hide is per admin');
$n = $service();
ReviewChecks::register($n, new ReviewQueue(), false);
check('admin 1 hides the held row', $n->hide(1, false, 'review:listing.held'));
check('admin 1 no longer sees it', !isset($rows($n, false, 1)['review:listing.held']));
check('admin 2 still sees it', isset($rows($n, false, 2)['review:listing.held']));

harness_section('outside the admin');
$n = $service(false);
ReviewChecks::register($n, new ReviewQueue(), false);
pin('no check is registered', [], $rows($n, false));

harness_section('a warm page runs no count');
$site('classifieds', true);
$seed($all);
KeyValue::$calls = 0;
$n = $service();
ReviewChecks::register($n, new ReviewQueue(), false);
$got = $rows($n, false);
pin('the seeded numbers are shown, not rebuilt ones', '3 new or edited listings wait for approval', $got['review:listing.held'][0] ?? '');
check('no lock was taken', !isset(KeyValue::$rows['review']['counts:lock']));

unlink($logFile);
exit(harness_result());
