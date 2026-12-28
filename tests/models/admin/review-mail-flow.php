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
 * The admin review mail end to end: each mode is saved on Settings > General, then real posts,
 * edits, reports, comments, held messages and sign-ups run, and the mails are counted by kind.
 * Runs in both site modes; a shop has no member posts, so those two steps are classifieds only.
 *
 * Usage:  php tests/models/admin/review-mail-flow.php   (standalone, own scratch database)
 *         php tests/run-models.php review-mail-flow       (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/settings-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\admin\form\CoreSettings;
use mindstellar\admin\form\MainSettingsScreen;
use mindstellar\admin\review\ReviewQueue;
use mindstellar\auth\Actor;
use mindstellar\comment\CommentService;
use mindstellar\container\Container;
use mindstellar\event\DispatcherInterface;
use mindstellar\job\JobWorker;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingService;
use mindstellar\messaging\event\MessageSending;
use mindstellar\messaging\MessagingService;
use mindstellar\user\AccountService;

$admin = api_admin_boot('osc_models_review_mail_flow_t6');
$shop  = osc_is_shop_mode();
$p     = DB_TABLE_PREFIX;
$en    = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat    = seed_category($admin, 'Cars', seed_category($admin, 'Vehicles', null, $en), $en);
$seller = seed_user($admin, 'sue', 'sue@example.test');
$buyer  = seed_user($admin, 'bea', 'bea@example.test');
$admin->query("DELETE FROM {$p}t_admin");
$bossId = seed_admin($admin, 'boss', ['s_email' => 'boss@example.test']);
seed_admin($admin, 'mod', ['s_email' => 'mod@example.test', 'b_moderator' => 1]);
foreach ([
    'language' => 'en_US', 'admin_language' => 'en_US', 'pageTitle' => 'Flow site', 'contactEmail' => 'site@example.test', 'currency' => 'USD',
    'timezone' => 'UTC', 'weekStart' => '0', 'dateFormat' => 'F j, Y', 'timeFormat' => 'g:i a',
    'moderate_items' => '-1', 'items_wait_time' => '0', 'enabled_users' => '1', 'enabled_user_registration' => '1', 'enabled_user_validation' => '0',
    'enabled_messaging' => '1', 'throttle_message_send' => '0', 'throttle_message_start' => '0', 'enabled_comments' => '1',
    'reg_user_post_comments' => '0', 'moderate_comments' => '0', 'notify_new_comment_user' => '0', 'moderate_admin_post' => '0',
    'moderate_admin_edit' => '1', 'keyword_spam_enabled' => '0', 'report_autoblock_enabled' => '0', 'version' => OSCLASS_VERSION,
] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.76';

/** Save Settings > General as the form does: the mode, the limit, and every switch ticked. */
$general = static function (string $mode, int $max = 10): void {
    settings_request([
        'pageTitleen_US' => 'Flow site', 'contactEmail' => 'site@example.test', 'language' => 'en_US', 'admin_language' => 'en_US',
        'currency' => 'USD', 'timezone' => 'UTC', 'weekStart' => '0', 'dateFormat' => 'F j, Y', 'timeFormat' => 'g:i a',
        'admin_review_mail' => $mode, 'admin_review_mail_max' => (string) $max, 'notify_new_item' => '1', 'notify_new_comment' => '1',
        'notify_new_user' => '1', 'notify_review_listings' => '1', 'notify_review_messages' => '1',
    ]);
    $result = CoreSettings::attempt(MainSettingsScreen::register());
    pin('General saves the ' . $mode . ' mode', [[], $mode], [$result['errors'], osc_get_preference('admin_review_mail')]);
    osc_reset_preferences();
};
$reset = static function () use ($admin, $p): void {
    $admin->query("DELETE FROM {$p}t_key_value WHERE s_group IN ('review_feed', 'review_mailed')");
    $admin->query("DELETE FROM {$p}t_rate_counter");
    $admin->query("DELETE FROM {$p}t_job_queue");
    test_record_mail();
};
$one   = static fn (string $sql): int => (int) ($admin->query($sql)->fetch_row()[0] ?? 0);
$feed  = static fn (): int => $one("SELECT COUNT(*) FROM {$p}t_key_value WHERE s_group = 'review_feed'");
$jobs  = static fn (): int => $one("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_type = 'review.summary' AND s_status = 'pending'");
/** Who got a mail whose subject has $needle, sorted. */
$to = static function (string $needle): array {
    $to = array_column(array_filter(TestMailer::$sent, static fn (array $m): bool => str_contains($m['subject'], $needle)), 'to');
    sort($to);

    return $to;
};
$total = static fn (): int => count(TestMailer::$sent);
/** The job run as auto-cron runs it, an hour later. */
$later = static function () use ($admin, $p): void {
    $admin->query("UPDATE {$p}t_job_queue SET dt_next_run = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE s_type = 'review.summary'");
    JobWorker::run(10);
};
/** A new request: the queue reads its counts afresh. */
$counts = static function (): array {
    $queue = new ReviewQueue();
    test_instance(ReviewQueue::class, $queue);

    return $queue->counts();
};

$service = new ListingService();
$member  = Actor::user($seller, '192.0.2.76');
$form    = static fn (string $title): array => [
    'catId' => (string) $cat, 'countryId' => 'US', 'country' => 'United States', 'region' => 'Texas', 'city' => 'Austin',
    'address' => '1 Main Street', 'title' => ['en_US' => $title],
    'description' => ['en_US' => 'A blue sedan with one owner and a full service history.'], 'price' => '900',
    'contactName' => 'Sue', 'contactEmail' => 'sue@example.test', 'contactPhone' => '5550199',
];
$n    = 0;
$step = static function () use (&$n): int {
    return ++$n;
};
Container::root();
harness_reset_container();
$c      = Container::root();
$svc    = $c->get(MessagingService::class);
$events = $c->get(DispatcherInterface::class);
$hold   = static function (MessageSending $e): void {
    $e->hold('test');
};
$asBuyer  = Actor::user($buyer, '10.0.0.1');
$asSeller = Actor::user($seller, '10.0.0.2');
$bike     = seed_item($admin, $cat, $seller, 'Blue bike');
$accounts = new AccountService();

/** One of every source; $reports listings get one report each. */
$activity = static function (int $reports = 1) use ($shop, $service, $member, $form, $step, $admin, $p, $cat, $seller, $svc, $events, $hold, $bike, $asBuyer, $asSeller, $accounts): void {
    $i = $step();
    if (!$shop) {
        $id = $service->create(ListingInput::fromArray($form('Sedan ' . $i), $member, true), $member)->id();
        $admin->query("UPDATE {$p}t_item SET b_enabled = 1, b_active = 1 WHERE pk_i_id = $id");
        $service->update(ListingInput::fromArray(['id' => (string) $id, 'title' => ['en_US' => 'Sedan ' . $i . ' edited']] + $form('Sedan ' . $i . ' edited'), $member, false), $member, matchSecret: false);
    }
    for ($r = 0; $r < $reports; $r++) {
        $reported = seed_item($admin, $cat, $seller, 'Reported ' . $i . '-' . $r);
        $service->mark($reported, 'spam');
    }
    (new CommentService())->post($bike, ['author_name' => 'Ann', 'author_email' => 'a@example.test', 'title' => 'Hi', 'body' => 'Nice'], Actor::visitor());
    $events->listen(MessageSending::class, $hold);
    try {
        $svc->start(seed_item($admin, $cat, $seller, 'Held ' . $i), 'Is it still there?', $asBuyer);
    } finally {
        $events->remove(MessageSending::class, $hold);
    }
    $asOther = Actor::user(seed_user($admin, 'buyer' . $i, "buyer$i@example.test"), '10.0.0.3');
    $svc->report($svc->start(seed_item($admin, $cat, $seller, 'Thread ' . $i), 'Hello ' . $i, $asOther)->conversationId(), 'spam', $asSeller);
    $accounts->register(['s_name' => 'Newt ' . $i, 's_email' => "newt$i@example.test", 's_password' => 'abcdef', 's_password2' => 'abcdef'], Actor::guest('192.0.2.76'));
};
$both  = ['boss@example.test', 'mod@example.test'];
$boss  = ['boss@example.test'];
$edit  = $shop ? [] : $both;

harness_section('each time');
$general('each');
$reset();
$before = $counts()['listing.reported'];
$activity();
pin('a new listing mails the admin and the moderator', $shop ? [] : $both, $to('A new listing has been published'));
pin('a held edit does too', $edit, $to('waits for your approval'));
pin('a report sends one generic mail to both', $both, $to('Reported listing'));
pin('a comment mails both', $both, $to('New comment'));
pin('a held message mails both', $both, $to('Message held for review'));
pin('a reported thread mails both', $both, $to('Reported conversation'));
pin('a new user mails the administrator only', $boss, $to('A new user has registered'));
pin('no summary row and no job', [0, 0], [$feed(), $jobs()]);
pin('the bell counts the report', 1, $counts()['listing.reported'] - $before);

harness_section('hourly');
$general('hourly');
$reset();
$before = $counts()['listing.reported'];
$activity();
pin('nothing is mailed at once', 0, $total());
pin('every source left a summary row', $shop ? 5 : 7, $feed());
pin('and one summary job waits', 1, $jobs());
JobWorker::run(10);
pin('the job does not run before the hour', 0, $total());
$later();
pin('an hour later one summary goes to each recipient type', $both, $to('Waiting for your review'));
pin('and only that', 2, $total());
pin('the rows are gone', 0, $feed());
pin('the bell counts the report', 1, $counts()['listing.reported'] - $before);

harness_section('off');
$general('off');
$reset();
$before = $counts()['listing.reported'];
$activity();
pin('nothing is mailed, stored or queued', [0, 0, 0], [$total(), $feed(), $jobs()]);
pin('the bell still counts the report', 1, $counts()['listing.reported'] - $before);

harness_section('flood: 12 reports, 10 an hour');
$general('each');
$reset();
$before = $counts()['listing.reported'];
$activity(12);
pin('ten reports mail at once, two wait', [20, 1], [count($to('Reported listing')), $jobs()]);
$later();
$summary = array_values(array_filter(TestMailer::$sent, static fn (array $m): bool => str_contains($m['subject'], 'Waiting for your review')));
pin('one summary per recipient type', $both, array_column($summary, 'to'));
check('it lists the overflow, not the mailed ones', str_ends_with($summary[0]['subject'] ?? '', ': 2'), $summary[0]['subject'] ?? '');
pin('the bell counts all 12', 12, $counts()['listing.reported'] - $before);
$general('hourly');
$reset();
$activity(12);
$later();
check('hourly lists all 12 reports and the rest in one summary per type', count($to('Waiting for your review')) === 2 && str_ends_with(TestMailer::$sent[0]['subject'] ?? '', ': ' . ($shop ? 16 : 18)), TestMailer::$sent[0]['subject'] ?? '');

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
