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
 * A held message and a reported thread tell the admins through the review mail, without ever
 * carrying the message text.
 *
 * Usage:  php tests/models/messaging/review-message-mail.php      (standalone, own scratch database)
 *         php tests/run-models.php review-message-mail  (as part of the suite)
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
use mindstellar\container\Container;
use mindstellar\event\DispatcherInterface;
use mindstellar\messaging\event\MessageSending;
use mindstellar\messaging\MessagingService;

$admin = api_admin_boot('osc_models_review_mail_t5m');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
$admin->query("DELETE FROM {$p}t_admin");
seed_admin($admin, 'boss', ['s_email' => 'boss@example.test']);
seed_admin($admin, 'mod', ['s_email' => 'mod@example.test', 'b_moderator' => 1]);
foreach (['language' => 'en_US', 'contactEmail' => 'site@example.test', 'pageTitle' => 'Test site'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
$prefs = static function (array $values): void {
    $values += ['admin_review_mail' => 'each', 'admin_review_mail_max' => '10', 'notify_review_messages' => '1',
        'enabled_users' => '1', 'enabled_messaging' => '1', 'throttle_message_send' => '0', 'throttle_message_start' => '0'];
    foreach ($values as $k => $v) {
        Preference::getInstance()->replace($k, $v);
    }
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$prefs([]);

$buyer    = seed_user($admin, 'bea', 'bea@example.test');
$seller   = seed_user($admin, 'sam', 'sam@example.test');
$cat      = seed_category($admin);
$bike     = seed_item($admin, $cat, $seller, 'Blue bike');
$asBuyer  = Actor::user($buyer, '10.0.0.1');
$asSeller = Actor::user($seller, '10.0.0.2');

harness_reset_container();
$c      = Container::root();
$svc    = $c->get(MessagingService::class);
$events = $c->get(DispatcherInterface::class);
$hold   = static function (MessageSending $e): void {
    $e->hold('test');
};
$secret = 'MARKER-4321-secret';
$held   = static function (string $body = 'Is the code MARKER-4321-secret right?') use ($svc, $events, $hold, $bike, $asBuyer) {
    $events->listen(MessageSending::class, $hold);
    try {
        return $svc->start($bike, $body, $asBuyer);
    } finally {
        $events->remove(MessageSending::class, $hold);
    }
};
$reset = static function () use ($admin, $p): void {
    $admin->query("DELETE FROM {$p}t_key_value WHERE s_group IN ('review_feed', 'review_mailed')");
    $admin->query("DELETE FROM {$p}t_rate_counter");
    $admin->query("DELETE FROM {$p}t_job_queue");
    $admin->query("DELETE FROM {$p}t_message");
    $admin->query("DELETE FROM {$p}t_conversation");
    test_record_mail();
};
$one   = static fn (string $sql): int => (int) ($admin->query($sql)->fetch_row()[0] ?? 0);
$feed  = static fn (): int => $one("SELECT COUNT(*) FROM {$p}t_key_value WHERE s_group = 'review_feed'");
$jobs  = static fn (): int => $one("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_type = 'review.summary'");
$kinds = static fn (string $needle): array => array_values(array_map(static fn (array $m): string => $m['to'], array_filter(TestMailer::$sent, static fn (array $m): bool => str_contains($m['subject'], $needle))));
$all   = static fn (): string => json_encode(TestMailer::$sent) . $admin->query("SELECT GROUP_CONCAT(s_value) FROM {$p}t_key_value WHERE s_group = 'review_feed'")->fetch_row()[0];

harness_section('each time');
$reset();
$held();
pin('a held message mails the admin and the moderator, who can open Messages', ['boss@example.test', 'mod@example.test'], $kinds('Message held for review'));
pin('and leaves no feed row', 0, $feed());
$held('Another one');
pin('a second held message is its own mail', 4, count($kinds('Message held for review')));
$reset();
$conv = $svc->start($bike, 'Hello there', $asBuyer)->conversationId();
$svc->report($conv, 'spam', $asSeller);
pin('a reported thread sends one mail to each', ['boss@example.test', 'mod@example.test'], $kinds('Reported conversation'));
pin('the mail names the listing', true, str_contains(TestMailer::$sent[0]['body'], 'Blue bike'));

harness_section('the message text stays out');
$reset();
$held();
$admin->query("DELETE FROM {$p}t_message");
$admin->query("DELETE FROM {$p}t_conversation");
$svc->report($svc->start($bike, 'Another ' . $secret, $asBuyer)->conversationId(), 'spam', $asSeller);
pin('no mail carries the message', false, str_contains($all(), $secret));
$prefs(['admin_review_mail' => 'hourly']);
$reset();
$held('Third ' . $secret);
pin('the feed row carries no message', [1, false], [$feed(), str_contains($all(), $secret)]);

harness_section('one summary per hour');
pin('hourly sends no mail and queues one job', [0, 1], [count(TestMailer::$sent), $jobs()]);

harness_section('off');
foreach (['the kind is switched off' => ['notify_review_messages' => '0'], 'the mode is off' => ['admin_review_mail' => 'off']] as $why => $set) {
    $prefs($set);
    $reset();
    $held();
    pin($why . ': no mail, row or job', [0, 0, 0], [count(TestMailer::$sent), $feed(), $jobs()]);
}
$prefs(['enabled_messaging' => '0']);
$reset();
try {
    $held();
} catch (\Throwable $e) {
}
pin('messaging off: no mail, row or job', [0, 0, 0], [count(TestMailer::$sent), $feed(), $jobs()]);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
