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
 * A held comment raises the review count and every way of dealing with it lowers it, in the
 * same request.
 *
 * Usage:  php tests/models/content/review-comment-sources.php       (standalone, own scratch database)
 *         php tests/run-models.php review-comment-sources     (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\admin\review\ReviewCounts;
use mindstellar\admin\review\ReviewQueue;
use mindstellar\auth\Actor;
use mindstellar\comment\CommentService;
use mindstellar\model\KeyValue;
use mindstellar\moderation\CommentModeration;

$admin = api_admin_boot('osc_models_review_comments');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
seed_country($admin);
seed_currency($admin);
$cat  = seed_category($admin, 'Comments');
$item = seed_item($admin, $cat, null, 'A listing');
foreach (['enabled_comments' => '1', 'reg_user_post_comments' => '0', 'notify_new_comment' => '0', 'notify_new_comment_user' => '0', 'moderate_comments' => '0'] as $k => $v) {
    Preference::getInstance()->replace($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

$count = static fn (): int => ReviewQueue::getInstance()->counts()['comment.pending'];
$post  = static fn (string $name): int => (new CommentService())->post($item, ['author_name' => $name, 'author_email' => 'a@example.test', 'title' => 'Hi', 'body' => 'Nice'], Actor::visitor())->id();
$mod   = CommentModeration::make();

harness_section('a held comment');
pin('nothing waits at first', 0, $count());
$held = $post('Ann');
pin('a comment held by the moderation setting counts on the next read', 1, $count());
Preference::getInstance()->replace('moderate_comments', '-1');
scratchdb_forget_cache();
osc_reset_preferences();
$post('Live Lee');
pin('a comment that goes live does not count', 1, $count());

harness_section('dealing with it');
$mod->activate($held);
pin('approving it lowers the count', 0, $count());
$mod->disable($held);
pin('blocking a comment raises it', 1, $count());
$mod->enable($held);
pin('unblocking it lowers it', 0, $count());
$mod->deactivate($held);
pin('holding it back raises it', 1, $count());
$mod->activate($held);
pin('approving it again lowers it', 0, $count());

harness_section('delete from the pending list');
Preference::getInstance()->replace('moderate_comments', '0');
scratchdb_forget_cache();
osc_reset_preferences();
$again = $post('Bea');
pin('a second held comment counts', 1, $count());
$mod->delete($again);
pin('deleting it lowers the count', 0, $count());

harness_section('the author deletes a live comment');
$user = seed_user($admin, 'cat', 'cat@example.test');
$mine = seed_comment($admin, $item, ['fk_i_user_id' => $user, 'b_active' => 1]);
$count();
pin('the snapshot is fresh', null, (new KeyValue())->get(ReviewCounts::GROUP, ReviewCounts::KEY)['state']);
(new CommentService())->delete($mine, Actor::user($user));
pin('deleting marks it stale', 'stale', (new KeyValue())->get(ReviewCounts::GROUP, ReviewCounts::KEY)['state']);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
