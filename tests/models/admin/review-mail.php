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
 * ReviewMail::notifyGeneric() and notifyLegacy(): the off switches, each-time mails, the per-subject and per-hour limits,
 * and the hourly feed with its summary job.
 *
 * Usage:  php tests/models/admin/review-mail.php   (standalone, own scratch database)
 *         php tests/run-models.php review-mail      (as part of the suite)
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
use mindstellar\database\ConnectionManager;
use mindstellar\database\Db;

$admin = api_admin_boot('osc_models_review_mail_t3');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
$admin->query("DELETE FROM {$p}t_admin");
seed_admin($admin, 'boss', ['s_email' => 'boss@example.test']);
seed_admin($admin, 'mod', ['s_email' => 'mod@example.test', 'b_moderator' => 1]);
foreach (['language' => 'en_US', 'contactEmail' => 'site@example.test', 'pageTitle' => 'Test site'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}

$prefs = static function (array $values): void {
    $values += ['admin_review_mail' => 'each', 'admin_review_mail_max' => '10', 'notify_new_item' => '1', 'notify_new_comment' => '1',
        'notify_new_user' => '1', 'notify_review_listings' => '1', 'notify_review_messages' => '1'];
    foreach ($values as $k => $v) {
        Preference::getInstance()->set($k, $v);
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
$one   = static fn (string $sql): int => (int) ($admin->query($sql)->fetch_row()[0] ?? 0);
$feed  = static fn (): int => $one("SELECT COUNT(*) FROM {$p}t_key_value WHERE s_group = 'review_feed'");
$jobs  = static fn (): int => $one("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_type = 'review.summary'");
$sent  = static fn (string $name = ''): int => count(array_filter(TestMailer::$sent, static fn (array $m): bool => $name === '' || str_contains($m['subject'], $name)));

// Every window this test counts in starts at the top of the hour, so no run crosses one.
$hour  = time() - (time() % 3600);
$mail  = new ReviewMail(new TestClock(static fn (): int => $hour));
$calls = 0;
$legacyCalls = 0;
$describe = static function () use (&$calls): array {
    $calls++;

    return ['text' => 'Blue sedan', 'path' => '?page=items'];
};
$legacy = static function () use (&$legacyCalls): void {
    $legacyCalls++;
};

harness_section('off: nothing at all');
$questions = static function (): int {
    $row = ConnectionManager::getInstance()->getHandle()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch_assoc();

    return (int) ($row['Value'] ?? 0);
};
foreach (['the mode is off' => ['admin_review_mail' => 'off'], 'the kind is switched off' => ['notify_review_listings' => '0', 'notify_new_item' => '0']] as $why => $set) {
    $prefs($set);
    $reset();
    $calls = $legacyCalls = 0;
    getPreference('admin_review_mail');
    $before = $questions();
    $mail->notifyGeneric('listing.reported', 7, $describe);
    $mail->notifyLegacy('listing.new', 7, $describe, $legacy);
    pin($why . ': no statement runs', 1, $questions() - $before);
    pin($why . ': the closures are not called', [0, 0], [$calls, $legacyCalls]);
    pin($why . ': no mail, row or job', [0, 0, 0], [$sent(), $feed(), $jobs()]);
}

harness_section('each time');
$prefs([]);
$reset();
$calls = $legacyCalls = 0;
$mail->notifyLegacy('listing.new', 7, $describe, $legacy);
pin('an old kind calls its own mail once and builds no text', [1, 0, 0], [$legacyCalls, $calls, $sent()]);
$mail->notifyGeneric('listing.reported', 7, $describe);
pin('a new kind sends the generic mail', 2, $sent(osc_mode_text('Reported listing', 'Reported product')));
$mail->notifyGeneric('listing.reported', 7, $describe);
pin('the same subject again the same day sends nothing', 2, $sent(osc_mode_text('Reported listing', 'Reported product')));
$mail->notifyGeneric('listing.flagged', 7, $describe);
pin('another kind for the same listing is its own mail', 2, $sent('keyword filter'));
pin('nothing went to the feed', [0, 0], [$feed(), $jobs()]);

harness_section('the hourly limit per kind');
$reset();
$legacyCalls = 0;
for ($i = 1; $i <= 12; $i++) {
    $mail->notifyLegacy('listing.new', $i, $describe, $legacy);
}
pin('ten old-kind mails go out', 10, $legacyCalls);
pin('the 11th and 12th go to the feed', 2, $feed());
pin('one summary job waits', 1, $jobs());
for ($i = 1; $i <= 12; $i++) {
    $mail->notifyGeneric('listing.reported', $i, $describe);
}
pin('a generic kind has its own ten', 20, $sent());
pin('its overflow joins the feed', 4, $feed());

$prefs(['admin_review_mail_max' => '0']);
$reset();
$legacyCalls = 0;
for ($i = 1; $i <= 15; $i++) {
    $mail->notifyLegacy('comment.new', $i, $describe, $legacy);
}
pin('0 has no limit', [15, 0, 0], [$legacyCalls, $feed(), $jobs()]);

harness_section('one summary per hour');
$prefs(['admin_review_mail' => 'hourly']);
$reset();
$calls = $legacyCalls = 0;
$mail->notifyLegacy('listing.new', 1, $describe, $legacy);
$mail->notifyLegacy('listing.new', 1, $describe, $legacy);
$mail->notifyGeneric('message.held', 4, $describe);
$mail->notifyGeneric('message.held', 4, $describe);
pin('no mail and no core mail', [0, 0], [$sent(), $legacyCalls]);
pin('one row per subject', 2, $feed());
$row = json_decode((string) ($admin->query("SELECT s_value FROM {$p}t_key_value WHERE s_group = 'review_feed' AND s_key = 'message.held:4'")->fetch_row()[0] ?? ''), true);
pin('the row holds the kind, text, admin path and time', ['message.held', 'Blue sedan', '?page=items', $hour], [$row['kind'] ?? null, $row['text'] ?? null, $row['path'] ?? null, $row['at'] ?? null]);
for ($i = 10; $i < 40; $i++) {
    $mail->notifyLegacy('user.new', $i, $describe, $legacy);
}
pin('30 more items still queue one job', 1, $jobs());
$next = strtotime((string) ($admin->query("SELECT dt_next_run FROM {$p}t_job_queue WHERE s_type = 'review.summary'")->fetch_row()[0] ?? '')) - time();
check('it runs about an hour from now', $next > 3500 && $next <= 3600, (string) $next);
$admin->query("UPDATE {$p}t_job_queue SET dt_next_run = '2020-01-01 10:00:00' WHERE s_type = 'review.summary'");
$mail->notifyLegacy('user.new', 41, $describe, $legacy);
pin('a later item does not push the waiting summary back', '2020-01-01 10:00:00', (string) ($admin->query("SELECT dt_next_run FROM {$p}t_job_queue WHERE s_type = 'review.summary'")->fetch_row()[0] ?? ''));

$mail->notifyLegacy('listing.new', 77, static fn (): array => ['text' => str_repeat('word ', 40) . "\n<b>", 'path' => 'http://evil.example/x'], $legacy);
$long = json_decode((string) ($admin->query("SELECT s_value FROM {$p}t_key_value WHERE s_group = 'review_feed' AND s_key = 'listing.new:77'")->fetch_row()[0] ?? ''), true);
check('the text is cut to 80 characters', mb_strlen((string) ($long['text'] ?? '')) <= 80, (string) ($long['text'] ?? ''));
pin('a row keeps only an admin URL part, never a full address', '', $long['path'] ?? null);

$reset();
try {
    Db::transaction(static function () use ($mail, $describe): void {
        $mail->notifyGeneric('listing.reported', 9, $describe);
        throw new RuntimeException('save failed');
    });
} catch (RuntimeException $e) {
}
pin('a rolled-back save leaves no row and no job', [0, 0], [$feed(), $jobs()]);
$mail->notifyGeneric('listing.reported', 9, $describe);
pin('and the subject is not marked as mailed', 1, $feed());

$reset();
for ($i = 1; $i <= 201; $i++) {
    $mail->notifyLegacy('listing.new', $i, $describe, $legacy);
}
pin('a kind stores at most 200 rows an hour', 200, $feed());

harness_section('failures are logged, not thrown');
$prefs([]);
$reset();
$thrown = null;
$admin->query("RENAME TABLE {$p}t_key_value TO {$p}t_key_value_off");
try {
    $mail->notifyGeneric('listing.reported', 50, $describe);
} catch (Throwable $e) {
    $thrown = $e;
}
$admin->query("RENAME TABLE {$p}t_key_value_off TO {$p}t_key_value");
check('a broken key-value table does not throw', $thrown === null, $thrown?->getMessage() ?? '');
pin('and sends nothing', 0, $sent());

$thrown = null;
$boom   = static function (): string {
    throw new RuntimeException('mailer broke');
};
osc_add_filter('email_admin_review_item_title', $boom);
try {
    $mail->notifyGeneric('listing.reported', 51, $describe);
} catch (Throwable $e) {
    $thrown = $e;
}
osc_remove_filter('email_admin_review_item_title', $boom);
check('a throwing mailer does not throw', $thrown === null, $thrown?->getMessage() ?? '');
$mail->notifyGeneric('listing.reported', 51, $describe);
pin('a failed mail does not mark the subject as mailed', 2, $sent(osc_mode_text('Reported listing', 'Reported product')));

$thrown = null;
try {
    $mail->notifyLegacy('listing.new', 51, $describe, static function (): void {
        throw new RuntimeException('old mail broke');
    });
} catch (Throwable $e) {
    $thrown = $e;
}
pin('an error in core\'s old mail reaches the caller, as before', 'old mail broke', $thrown?->getMessage());

harness_section('the hourly window');
$prefs([]);
$reset();
$legacyCalls = 0;
$at   = $hour;
$tick = new ReviewMail(new TestClock(static function () use (&$at): int {
    return $at;
}));
for ($i = 1; $i <= 10; $i++) {
    $tick->notifyLegacy('listing.new', $i, $describe, $legacy);
}
$at = $hour + 3599;
$tick->notifyLegacy('listing.new', 11, $describe, $legacy);
pin('one second before the hour ends the 11th still waits', [10, 1], [$legacyCalls, $feed()]);
$at = $hour + 3601;
$tick->notifyLegacy('listing.new', 12, $describe, $legacy);
pin('an hour later a mail goes out again', [11, 1], [$legacyCalls, $feed()]);

exit(harness_result());
