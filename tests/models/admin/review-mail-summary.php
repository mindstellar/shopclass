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
 * The hourly review summary, run by the job worker as auto-cron runs it: one mail per recipient
 * type, newest first, the waiting counts, and only the rows it mailed removed.
 *
 * Usage:  php tests/models/admin/review-mail-summary.php   (standalone, own scratch database)
 *         php tests/run-models.php review-mail-summary      (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/test-clock.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\admin\review\ReviewMail;
use mindstellar\admin\review\ReviewQueue;
use mindstellar\job\JobWorker;
use mindstellar\moderation\ListingApproval;

$admin = api_admin_boot('osc_models_review_mail_summary_t3');
$p     = DB_TABLE_PREFIX;
$en    = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Cars', null, $en);
$admin->query("DELETE FROM {$p}t_admin");
seed_admin($admin, 'boss', ['s_email' => 'boss@example.test']);
seed_admin($admin, 'mod', ['s_email' => 'mod@example.test', 'b_moderator' => 1]);
foreach (['language' => 'en_US', 'contactEmail' => 'site@example.test', 'pageTitle' => 'Test site', 'admin_review_mail' => 'hourly',
    'admin_review_mail_max' => '10', 'notify_new_item' => '1', 'notify_new_user' => '1', 'notify_review_listings' => '1'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();

$sue  = seed_user($admin, 'sue', 'sue@example.test');
$held = seed_item($admin, $cat, $sue, 'Waiting car', 10, 1, 0);
ListingApproval::await($held);
ReviewQueue::getInstance()->changed('listing.held');

$one  = static fn (string $sql): int => (int) ($admin->query($sql)->fetch_row()[0] ?? 0);
$feed = static fn (): int => $one("SELECT COUNT(*) FROM {$p}t_key_value WHERE s_group = 'review_feed'");
$to   = static fn (string $who): string => implode("\n", array_column(array_filter(TestMailer::$sent, static fn (array $m): bool => $m['to'] === $who), 'body'));
$due  = static fn () => $admin->query("UPDATE {$p}t_job_queue SET dt_next_run = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE s_type = 'review.summary'");

// Each row is a second newer than the last and none is after the run.
$clock = time() - 600;
$mail  = new ReviewMail(new TestClock(static function () use (&$clock): int {
    return $clock++;
}));
$note = static fn (string $text): Closure => static fn (): array => ['text' => $text, 'path' => '?page=items&id=1'];
$none = static function (): void {
};

harness_section('the summary job');
for ($i = 1; $i <= 55; $i++) {
    $mail->notifyLegacy('listing.new', $i, $note('Car number ' . $i), $none);
}
$mail->notifyLegacy('user.new', 1, $note('Newbie newbie@example.test'), $none);
$mail->notifyGeneric('listing.reported', 900, $note('<script>x</script> reported'));
test_record_mail();
JobWorker::run(10);
pin('nothing is sent before the hour', 0, count(TestMailer::$sent));

TestMailer::$during = static function () use ($mail, $note, $none): void {
    $mail->notifyLegacy('listing.new', 500, $note('Written during the run'), $none);
    $mail->notifyLegacy('listing.new', 55, $note('Car number 55 edited again'), $none);
};
$due();
JobWorker::run(10);
$recipients = array_column(TestMailer::$sent, 'to');
sort($recipients);
pin('one mail per recipient type', ['boss@example.test', 'mod@example.test'], $recipients);
$boss = $to('boss@example.test');
$mod  = $to('mod@example.test');
check('the newest row comes first', strpos($boss, 'reported') !== false && strpos($boss, 'reported') < strpos($boss, 'Car number 55'), $boss);
check('50 rows are listed', str_contains($boss, 'Car number 8 <a') && !str_contains($boss, 'Car number 7 <a'), $boss);
check('then "N more not shown"', str_contains($boss, '7 more not shown'), $boss);
check('the subject counts every row', str_contains(TestMailer::$sent[0]['subject'] ?? '', '57'), TestMailer::$sent[0]['subject'] ?? '');
check('the link is built from the admin address of the run', str_contains($boss, osc_esc_html(osc_admin_base_url(true) . '?page=items&id=1')), $boss);
check('row text is escaped', !str_contains($boss, '<script>') && str_contains($boss, '&lt;script&gt;'), $boss);
check('the waiting counts are there with their link', str_contains($boss, '1 new or edited listing waits for approval') && str_contains($boss, 'http://localhost/oc-admin/index.php?page=items&amp;waiting=1'), $boss);
check('the administrators see the new user', str_contains($boss, 'Newbie'), $boss);
check('the moderator copy has no user row', !str_contains($mod, 'Newbie') && !str_contains($mod, 'New user'), $mod);
check('the moderator copy has the listings', str_contains($mod, 'Car number 55') && str_contains($mod, '1 new or edited listing waits for approval'), $mod);
$left = array_column($admin->query("SELECT s_key FROM {$p}t_key_value WHERE s_group = 'review_feed' ORDER BY s_key")->fetch_all(), 0);
pin('only rows written during the run are left', ['listing.new:500', 'listing.new:55'], $left);
pin('a row written during the run queues the next summary', 1, $one("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_type = 'review.summary' AND s_status = 'pending'"));

harness_section('nothing to send');
$admin->query("DELETE FROM {$p}t_key_value WHERE s_group = 'review_feed'");
test_record_mail();
ReviewMail::getInstance()->summary();
pin('an empty feed sends no mail', 0, count(TestMailer::$sent));

harness_section('moderators who cannot open the pages');
$mail->notifyLegacy('user.new', 2, $note('Second user'), $none);
$mail->notifyLegacy('listing.new', 600, $note('Another car'), $none);
$noItems = static fn (array $pages): array => array_values(array_diff($pages, ['items']));
osc_add_filter('moderator_access', $noItems);
test_record_mail();
ReviewMail::getInstance()->summary();
osc_remove_filter('moderator_access', $noItems);
pin('only the administrators get a mail', ['boss@example.test'], array_column(TestMailer::$sent, 'to'));
check('and the moderator got no listing counts', $to('mod@example.test') === '');

harness_section('rows newer than the run');
$admin->query("DELETE FROM {$p}t_key_value WHERE s_group = 'review_feed'");
$admin->query("DELETE FROM {$p}t_job_queue WHERE s_type = 'review.summary'");
$later = $clock + 60;
(new ReviewMail(new TestClock(static fn (): int => $later)))->notifyLegacy('listing.new', 800, $note('From the future'), $none);
test_record_mail();
$mail->summary();
pin('a row newer than the run is not mailed', 0, count(TestMailer::$sent));
pin('it stays in the feed', 1, $feed());
pin('and a summary waits for it', 1, $one("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_type = 'review.summary' AND s_status = 'pending'"));

harness_section('rows left behind');
$admin->query("DELETE FROM {$p}t_key_value WHERE s_group = 'review_feed'");
$mail->notifyLegacy('listing.new', 801, $note('Mail is down'), $none);
$admin->query("DELETE FROM {$p}t_job_queue WHERE s_type = 'review.summary'");
$down = static fn (): string => throw new RuntimeException('smtp down');
osc_add_filter('email_admin_review_summary_title', $down);
test_record_mail();
$mail->summary();
osc_remove_filter('email_admin_review_summary_title', $down);
pin('a failed summary keeps its rows', 1, $feed());
pin('and queues the next run', 1, $one("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_type = 'review.summary' AND s_status = 'pending'"));
$mail->summary();
pin('the next run mails them and empties the feed', [2, 0], [count(TestMailer::$sent), $feed()]);

harness_section('a switch turned off since');
$mail->notifyGeneric('listing.reported', 802, $note('Old report'));
Preference::getInstance()->set('notify_review_listings', '0');
osc_reset_preferences();
test_record_mail();
$mail->summary();
pin('its rows are dropped, not mailed', [0, 0], [count(TestMailer::$sent), $feed()]);
Preference::getInstance()->set('notify_review_listings', '1');
osc_reset_preferences();

harness_section('no moderator account');
$admin->query("DELETE FROM {$p}t_admin WHERE b_moderator = 1");
$mail->notifyLegacy('listing.new', 803, $note('Only the boss'), $none);
test_record_mail();
$mail->summary();
pin('only the administrators get a mail', ['boss@example.test'], array_column(TestMailer::$sent, 'to'));

harness_section('switched off before the summary');
$mail->notifyLegacy('listing.new', 700, $note('Late car'), $none);
Preference::getInstance()->set('admin_review_mail', 'off');
osc_reset_preferences();
test_record_mail();
ReviewMail::getInstance()->summary();
pin('the rows are dropped and nothing is sent', [0, 0], [$feed(), count(TestMailer::$sent)]);

exit(harness_result());
