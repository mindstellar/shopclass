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
 * The toolbar counters and the dashboard cards read the review counts snapshot: same ids,
 * links and classes as before, only the number's source changed.
 *
 * Usage:  php tests/unit/admin/review-toolbar.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\admin\review\ReviewCounts;
use mindstellar\admin\review\ReviewQueue;
use mindstellar\model\KeyValue;

$admin = api_admin_boot('osc_admin_review_toolbar');
$p     = DB_TABLE_PREFIX;
$kv    = new KeyValue();
seed_locale($admin);
$adminId = api_admin_seed_admin($admin, 'boss');
foreach (['version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'language' => 'en_US', 'site_mode' => 'classifieds'] as $k => $v) {
    osc_set_preference($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
test_sign_in_admin($adminId);

/** Seed the snapshot so no count runs, and start a new request. */
$snapshot = static function (array $counts) use ($kv): void {
    $kv->set(ReviewCounts::GROUP, ReviewCounts::KEY, (string) json_encode($counts), time() + 86400);
    test_instance(ReviewQueue::class, new ReviewQueue());
};
/** The toolbar node of an id after running the function, or null. */
$node = static function (string $fn, string $id): ?object {
    $bar = new AdminToolbar();
    test_instance(AdminToolbar::class, $bar);
    $fn();
    $ref   = new ReflectionProperty($bar, 'nodes');
    $nodes = $ref->getValue($bar);

    return $nodes[$id] ?? null;
};
$base = osc_admin_base_url(true);

harness_section('the counters');
$snapshot(['listing.held' => 0, 'listing.flagged' => 2, 'listing.reported' => 3, 'comment.pending' => 4, 'message.held' => 0, 'conversation.reported' => 0]);
$c = $node('osc_admin_toolbar_comments', 'comments');
pin('comments shows the snapshot number with the same markup', [
    '<i class="bi bi-chat-left-text" aria-hidden="true"></i><span class="toolbar-label">New comments</span><i class="circle circle-green">4</i>',
    $base . '?page=comments',
    'action-btn ',
], [$c?->title, $c?->href, $c?->meta['class'] ?? null]);
$s = $node('osc_admin_toolbar_spam', 'spam');
pin('spam shows reported plus flagged with the same markup', [
    '<i class="bi bi-shield-exclamation" aria-hidden="true"></i><span class="toolbar-label">Spam</span><i class="circle circle-red">5</i>',
    $base . '?page=items&action=items_reported',
    'action-btn ',
], [$s?->title, $s?->href, $s?->meta['class'] ?? null]);
test_instance(ReviewQueue::class, new ReviewQueue());
pin('a page reads the snapshot once for both counters', 1, harness_query_count(static function () use ($node): void {
    $node('osc_admin_toolbar_comments', 'comments');
    $node('osc_admin_toolbar_spam', 'spam');
}));
$snapshot(['listing.held' => 1, 'listing.flagged' => 0, 'listing.reported' => 0, 'comment.pending' => 0, 'message.held' => 0, 'conversation.reported' => 0]);
pin('both are absent at 0', [null, null], [$node('osc_admin_toolbar_comments', 'comments'), $node('osc_admin_toolbar_spam', 'spam')]);

harness_section('moderators');
osc_set_preference('site_mode', 'shop');
osc_reset_preferences();
test_sign_in_admin($adminId, true);
$snapshot(['listing.held' => 0, 'listing.flagged' => 0, 'listing.reported' => 1, 'comment.pending' => 2, 'message.held' => 0, 'conversation.reported' => 0, 'order.return' => 3]);
$bar = new AdminToolbar();
test_instance(AdminToolbar::class, $bar);
osc_admin_toolbar_comments();
osc_admin_toolbar_spam();
pin('a moderator in a shop gets the comment and spam counters and nothing for orders', ['comments', 'spam'], array_keys((new ReflectionProperty($bar, 'nodes'))->getValue($bar)));
osc_set_preference('site_mode', 'classifieds');
osc_reset_preferences();
test_sign_in_admin($adminId);

harness_section('the dashboard');
$snapshot(['listing.held' => 0, 'listing.flagged' => 2, 'listing.reported' => 3, 'comment.pending' => 4, 'message.held' => 0, 'conversation.reported' => 0]);
$sent = test_admin_request(static function (): void {
    (new class () extends CAdminMain {
        public function doView($view)
        {
        }
    })->doModel();
}, 'main', '');
pin('the cards take the snapshot numbers', [4, 5], [(int) __get('numPendingComments'), (int) __get('numReportedItems')]);

exit(harness_result());
