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
 * A posted comment, held or live, tells the admins through the review mail: the old comment mail
 * and hook each time, a feed row in the hourly mode, nothing when off or switched off.
 *
 * Usage:  php tests/models/content/review-comment-mail.php       (standalone, own scratch database)
 *         php tests/run-models.php review-comment-mail     (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/seeds.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\auth\Actor;
use mindstellar\comment\CommentService;

$admin = api_admin_boot('osc_models_review_mail_t5c');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
seed_country($admin);
seed_currency($admin);
$admin->query("DELETE FROM {$p}t_admin");
seed_admin($admin, 'boss', ['s_email' => 'boss@example.test']);
seed_admin($admin, 'mod', ['s_email' => 'mod@example.test', 'b_moderator' => 1]);
$cat  = seed_category($admin, 'Comments');
$item = seed_item($admin, $cat, null, 'A listing');
foreach (['language' => 'en_US', 'contactEmail' => 'site@example.test', 'pageTitle' => 'Test site'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}

$prefs = static function (array $values): void {
    $values += ['admin_review_mail' => 'each', 'admin_review_mail_max' => '10', 'notify_new_comment' => '1', 'moderate_comments' => '0',
        'enabled_comments' => '1', 'reg_user_post_comments' => '0', 'notify_new_comment_user' => '0'];
    foreach ($values as $k => $v) {
        Preference::getInstance()->replace($k, $v);
    }
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$reset = static function () use ($admin, $p): void {
    $admin->query("DELETE FROM {$p}t_key_value WHERE s_group IN ('review_feed', 'review_mailed')");
    $admin->query("DELETE FROM {$p}t_rate_counter");
    $admin->query("DELETE FROM {$p}t_job_queue");
    test_record_mail();
};
$one  = static fn (string $sql): int => (int) ($admin->query($sql)->fetch_row()[0] ?? 0);
$feed = static fn (): int => $one("SELECT COUNT(*) FROM {$p}t_key_value WHERE s_group = 'review_feed'");
$jobs = static fn (): int => $one("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_type = 'review.summary'");
$mails = static fn (): array => array_map(static fn (array $m): string => $m['to'], array_filter(TestMailer::$sent, static fn (array $m): bool => str_contains($m['subject'], 'New comment')));
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$post = static fn (string $name): int => (new CommentService())->post($item, ['author_name' => $name, 'author_email' => 'a@example.test', 'title' => 'Hi', 'body' => 'Nice'], Actor::visitor())->id();
$heard = 0;
osc_add_hook('hook_email_new_comment_admin', static function () use (&$heard): void {
    $heard++;
});

harness_section('each time');
foreach (['held' => '0', 'live' => '-1'] as $what => $moderate) {
    $prefs(['moderate_comments' => $moderate]);
    $reset();
    $heard = 0;
    $post('Ann ' . $what);
    pin("a $what comment sends the old comment mail once, to the admin and the moderator", ['boss@example.test', 'mod@example.test'], $mails());
    pin("a $what comment fires the old hook once", 1, $heard);
    pin("a $what comment leaves no feed row or job", [0, 0], [$feed(), $jobs()]);
}

harness_section('one summary per hour');
$prefs(['admin_review_mail' => 'hourly']);
$reset();
$heard = 0;
$post('Bea');
$prefs(['admin_review_mail' => 'hourly', 'moderate_comments' => '-1']);
$post('Cy');
pin('no mail, but the hook still runs for plugins', [[], 2], [$mails(), $heard]);
pin('each comment leaves a feed row', 2, $feed());
pin('and one summary job waits', 1, $jobs());

harness_section('off');
foreach (['the mode is off' => [['admin_review_mail' => 'off'], 1], 'the switch is off' => [['notify_new_comment' => '0'], 0]] as $why => [$set, $hooks]) {
    $prefs($set);
    $reset();
    $heard = 0;
    $post('Dee');
    pin($why . ': nothing is sent, stored or queued', [[], 0, 0], [$mails(), $feed(), $jobs()]);
    pin($why . ': the hook runs only while the switch is on', $hooks, $heard);
}

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
