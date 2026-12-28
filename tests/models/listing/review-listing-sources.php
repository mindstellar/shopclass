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
 * Listings that start waiting for the admin raise their review counts on the next read, and
 * enabling, spam off, clearing reports or deleting them brings the counts down again.
 *
 * Usage:  php tests/models/listing/review-listing-sources.php   (standalone, own scratch database)
 *         php tests/run-models.php review-listing-sources         (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\admin\review\ReviewQueue;
use mindstellar\auth\Actor;
use mindstellar\listing\ListingCounters;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingService;
use mindstellar\model\KeyValue;
use mindstellar\moderation\ListingApproval;
use mindstellar\moderation\ListingModeration;

$admin = api_admin_boot('osc_models_review_listing_sources');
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
$set = static function (string $name, string $value): void {
    osc_set_preference($name, $value, 'osclass', 'BOOLEAN');
    osc_reset_preferences();
};
foreach (['moderate_items' => '-1', 'items_wait_time' => '0', 'language' => 'en_US', 'enabled_users' => '1'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
foreach (['moderate_admin_post' => '0', 'moderate_admin_edit' => '0', 'notify_new_item' => '1', 'notify_item_approved' => '1', 'keyword_spam_enabled' => '1', 'report_autoblock_enabled' => '0'] as $k => $v) {
    $set($k, $v);
}
$_SERVER['REMOTE_ADDR'] = '192.0.2.73';
test_record_mail();

$service = new ListingService();
$member  = Actor::user($seller, '192.0.2.73');
$boss    = Actor::admin($bossId, '192.0.2.73');
$form    = static fn (string $title = 'Blue sedan'): array => [
    'catId' => (string) $cat, 'countryId' => 'US', 'country' => 'United States', 'region' => 'Texas', 'city' => 'Austin',
    'address' => '1 Main Street', 'title' => ['en_US' => $title],
    'description' => ['en_US' => 'A blue sedan with one owner and a full service history.'], 'price' => '900',
    'contactName' => 'Sue', 'contactEmail' => 'sue@example.test', 'contactPhone' => '5550199',
];
$post = static fn (Actor $actor, string $title = 'Blue sedan', bool $import = false): int => $service
    ->create(ListingInput::fromArray($form($title), $actor, true), $actor, $import)->id();
$edit = static function (Actor $actor, int $id, string $title) use ($service, $form, $admin, $p): void {
    $admin->query("UPDATE {$p}t_item SET b_enabled = 1, b_active = 1 WHERE pk_i_id = $id");
    TestMailer::$sent = [];
    $service->update(ListingInput::fromArray(['id' => (string) $id, 'title' => ['en_US' => $title]] + $form($title), $actor, false), $actor, matchSecret: false);
};
$counts = static fn (): array => ReviewQueue::getInstance()->counts();
$n      = static fn (string $kind): int => $counts()[$kind] ?? -1;
$gone   = static fn (string $subject) => count(array_filter(TestMailer::$sent, static fn (array $m): bool => str_contains($m['subject'], $subject)));

harness_section('a new post');
pin('nothing waits at the start', 0, $n('listing.held'));
$live = $post($member);
pin('a live post waits for nobody', 0, $n('listing.held'));
$set('moderate_admin_post', '1');
$held = $post($member, 'Red coupe');
pin('a member\'s held post counts', 1, $n('listing.held'));
pin('with the reason post', 'post', ListingApproval::why($held));
$post($boss, 'Admin coupe');
pin('the admin\'s own post does not', 1, $n('listing.held'));
$imported = $post($boss, 'Imported coupe', true);
pin('an import with moderation on counts', 2, $n('listing.held'));
$service->enable($held);
pin('enabling a held post brings it down in the same request', 1, $n('listing.held'));
$secret = (string) $admin->query("SELECT s_secret FROM {$p}t_item WHERE pk_i_id = $imported")->fetch_row()[0];
pin('deleting a held post removes it', 1, (int) ($service->delete($imported, $secret, $boss) !== false));
pin('and it no longer counts', 0, $n('listing.held'));
$set('moderate_admin_post', '0');

harness_section('a post waiting for its owner');
Preference::getInstance()->set('moderate_items', '0');
osc_reset_preferences();
$unconfirmed = $post($member, 'Green van');
pin('it waits with the reason validate', 'validate', ListingApproval::why($unconfirmed));
pin('and does not count as waiting for the admin', 0, $n('listing.held'));
Preference::getInstance()->set('moderate_items', '-1');
osc_reset_preferences();

harness_section('a held edit');
$set('moderate_admin_edit', '1');
$counts();
$edit($boss, $live, 'Blue sedan, checked');
pin('the admin\'s own edit leaves the counts fresh', null, (new KeyValue())->get('review', 'counts')['state'] ?? null);
pin('the admin\'s own edit does not count', 0, $n('listing.held'));
$edit($member, $live, 'Blue sedan, new tyres');
pin('a held edit marks the counts stale', 'stale', (new KeyValue())->get('review', 'counts')['state'] ?? null);
pin('a member\'s held edit counts', 1, $n('listing.held'));
pin('with the reason edit', 'edit', ListingApproval::why($live));
pin('the admins get the held-edit mail once', 1, $gone('waits for your approval'));
TestMailer::$sent = [];
check('the admin enables it', ListingModeration::make()->apply('enable', $live, 1, ''));
pin('the owner is told it is approved once', 1, $gone('is approved'));
pin('and it no longer waits', 0, $n('listing.held'));

harness_section('the keyword filter');
$spam = $post($member, 'Casino night');
pin('a keyword hit counts as flagged', 1, $n('listing.flagged'));
$service->spam($spam, false);
pin('spam off brings it down', 0, $n('listing.flagged'));
$spam2 = $post($member, 'Casino weekend');
pin('another hit counts', 1, $n('listing.flagged'));
$secret = (string) $admin->query("SELECT s_secret FROM {$p}t_item WHERE pk_i_id = $spam2")->fetch_row()[0];
$service->delete($spam2, $secret, $boss);
pin('deleting it brings it down', 0, $n('listing.flagged'));
pin('a clean post is not flagged', 0, (static function () use ($post, $n) {
    $post(Actor::admin(1, '192.0.2.73'), 'Clean listing');

    return $n('listing.flagged');
})());

harness_section('reports');
pin('no report, no count', 0, $n('listing.reported'));
$service->mark($live, 'spam');
pin('a first report counts', 1, $n('listing.reported'));
ListingCounters::clearAllReports($live);
pin('clearing the reports brings it down', 0, $n('listing.reported'));
$service->mark($live, 'spam');
pin('reported again', 1, $n('listing.reported'));
$service->disable($live);
$service->enable($live);
pin('enabling keeps it on the Reported listings screen, so it still counts', 1, $n('listing.reported'));
$service->spam($live, true);
pin('marking it as spam takes it out of the count', 0, $n('listing.reported'));
$service->spam($live, false);
$secret = (string) $admin->query("SELECT s_secret FROM {$p}t_item WHERE pk_i_id = $live")->fetch_row()[0];
$service->delete($live, $secret, $boss);
pin('deleting a reported listing brings it down', 0, $n('listing.reported'));

exit(harness_result());
