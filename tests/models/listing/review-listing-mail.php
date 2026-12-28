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
 * Listing sources of the admin review mail: a member's new listing and held edit send their old mail (or a summary row), a keyword hit and reports send one generic mail, and the switches decide.
 *
 * Usage:  php tests/models/listing/review-listing-mail.php   (standalone, own scratch database)
 *         php tests/run-models.php review-listing-mail          (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\auth\Actor;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingService;

$admin = api_admin_boot('osc_models_review_mail_t4_listing');
scratchdb_pin_site_mode($admin, 'classifieds');
$p  = DB_TABLE_PREFIX;
$en = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat    = seed_category($admin, 'Cars', seed_category($admin, 'Vehicles', null, $en), $en);
$seller = seed_user($admin, 'sue', 'sue@example.test');
$admin->query("DELETE FROM {$p}t_admin");
seed_exec($admin, "INSERT INTO {$p}t_admin (s_name, s_username, s_password, s_email, b_moderator) VALUES ('Boss', 'boss', ?, 'boss@example.test', 0)", 's', array(str_repeat('x', 60)));
$bossId = (int) $admin->insert_id;
seed_exec($admin, "INSERT INTO {$p}t_keyword_block (s_keyword, s_scope, b_substring, dt_date) VALUES ('casino', 'all', 0, '2026-01-01 00:00:00')", '', array());
foreach (['moderate_items' => '-1', 'items_wait_time' => '0', 'language' => 'en_US', 'enabled_users' => '1'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$set = static function (array $values): void {
    $values += ['moderate_admin_post' => '0', 'moderate_admin_edit' => '0', 'notify_new_item' => '1', 'notify_review_listings' => '1',
        'keyword_spam_enabled' => '1', 'report_autoblock_enabled' => '0', 'admin_review_mail' => 'each', 'admin_review_mail_max' => '10'];
    foreach ($values as $k => $v) {
        osc_set_preference($k, $v, 'osclass', 'STRING');
    }
    osc_reset_preferences();
};
$_SERVER['REMOTE_ADDR'] = '192.0.2.74';

$service = new ListingService();
$member  = Actor::user($seller, '192.0.2.74');
$boss    = Actor::admin($bossId, '192.0.2.74');
$form    = static fn (string $title): array => [
    'catId' => (string) $cat, 'countryId' => 'US', 'country' => 'United States', 'region' => 'Texas', 'city' => 'Austin',
    'address' => '1 Main Street', 'title' => ['en_US' => $title],
    'description' => ['en_US' => 'A blue sedan with one owner and a full service history.'], 'price' => '900',
    'contactName' => 'Sue', 'contactEmail' => 'sue@example.test', 'contactPhone' => '5550199',
];
$post = static fn (Actor $actor, string $title): int => $service
    ->create(ListingInput::fromArray($form($title), $actor, true), $actor)->id();
$edit = static function (Actor $actor, int $id, string $title) use ($service, $form, $admin, $p): void {
    $admin->query("UPDATE {$p}t_item SET b_enabled = 1, b_active = 1 WHERE pk_i_id = $id");
    $service->update(ListingInput::fromArray(['id' => (string) $id, 'title' => ['en_US' => $title]] + $form($title), $actor, false), $actor, matchSecret: false);
};
$reset = static function () use ($admin, $p): void {
    $admin->query("DELETE FROM {$p}t_key_value WHERE s_group IN ('review_feed', 'review_mailed')");
    $admin->query("DELETE FROM {$p}t_rate_counter");
    $admin->query("DELETE FROM {$p}t_job_queue");
    test_record_mail();
};
$bossMail = static fn (string $subject = ''): int => count(array_filter(TestMailer::$sent, static fn (array $m): bool => $m['to'] === 'boss@example.test' && str_contains($m['subject'], $subject)));
$feed     = static fn (string $kind = ''): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_key_value WHERE s_group = 'review_feed' AND s_key LIKE '" . $kind . "%'")->fetch_row()[0];

harness_section('each time: the old mails');
$set([]);
$reset();
$id = $post($member, 'Blue sedan');
pin('a member\'s new listing mails the admin once', 1, $bossMail());
pin('and writes no summary row', 0, $feed());
$reset();
$post($boss, 'Admin sedan');
pin('the admin\'s own post mails nobody', 0, $bossMail());
$set(['moderate_admin_edit' => '1']);
$reset();
$edit($member, $id, 'Blue sedan, new tyres');
pin('a held edit mails the admin once', 1, $bossMail('waits for your approval'));
$set(['moderate_admin_edit' => '0', 'notify_new_item' => '0']);
$reset();
$post($member, 'Green van');
pin('with the switch off a new listing mails nobody', 0, $bossMail());
pin('and writes no row', 0, $feed());

harness_section('each time: a plugin that replaced the core mail still hears it');
$set([]);
$reset();
$heard = 0;
osc_remove_hook('hook_email_admin_new_item', 'fn_email_admin_new_item');
$plugin = static function () use (&$heard): void {
    $heard++;
};
osc_add_hook('hook_email_admin_new_item', $plugin);
$post($member, 'Red coupe');
pin('the plugin\'s hook gets the call once', 1, $heard);
pin('the core mail is not sent', 0, $bossMail());
osc_remove_hook('hook_email_admin_new_item', $plugin);
osc_add_hook('hook_email_admin_new_item', 'fn_email_admin_new_item');

harness_section('hourly: no mail, a summary row');
$set(['admin_review_mail' => 'hourly']);
$reset();
$new = $post($member, 'Yellow bus');
pin('a new listing mails nobody', 0, $bossMail());
pin('and leaves one summary row', 1, $feed('listing.new:'));
$set(['admin_review_mail' => 'hourly', 'moderate_admin_edit' => '1']);
$edit($member, $new, 'Yellow bus, repainted');
pin('a held edit mails nobody', 0, $bossMail());
pin('and leaves one summary row', 1, $feed('listing.edited:'));
pin('a summary job is queued', 1, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_type = 'review.summary'")->fetch_row()[0]);
$heard = 0;
osc_add_hook('hook_email_admin_new_item', $plugin);
$post($member, 'Grey bus');
pin('a plugin on the old hook still hears a new listing', 1, $heard);
osc_remove_hook('hook_email_admin_new_item', $plugin);

harness_section('the keyword filter and reports');
$set([]);
$reset();
$post($member, 'Casino night');
pin('a keyword hit sends one generic mail', 1, $bossMail('keyword filter'));
$set(['notify_review_listings' => '0']);
$reset();
$post($member, 'Casino weekend');
pin('with the switch off a keyword hit sends none', 0, $bossMail('keyword filter'));
pin('and writes no row', 0, $feed());
$set([]);
$reset();
$clean = $post($member, 'Plain sedan');
$reset();
foreach (['spam', 'spam', 'spam'] as $reason) {
    osc_item_report_record($clean, $reason);
}
pin('three reports on one listing mail once', 1, $bossMail('Reported'));
$set(['notify_review_listings' => '0']);
$reset();
$other = $post($member, 'Plain wagon');
$reset();
osc_item_report_record($other, 'spam');
pin('with the switch off a report mails none', 0, $bossMail());
$set(['admin_review_mail' => 'hourly']);
$reset();
$third = $post($member, 'Plain truck');
$reset();
osc_item_report_record($third, 'spam');
pin('in hourly mode a report leaves a summary row, not a mail', [0, 1], [$bossMail(), $feed('listing.reported:')]);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
