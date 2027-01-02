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
 * The admin review mails go to administrators, and to a moderator only when they can open the
 * page the mail is about. Visitor words are escaped and the standard title filter applies.
 *
 * Usage:  php tests/models/admin/review-mail-templates.php   (standalone, own scratch database)
 *         php tests/run-models.php review-mail-templates      (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/seeds.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\admin\review\ReviewRecipients;
use mindstellar\mail\CoreEmails;

$admin = api_admin_boot('osc_models_review_mail_templates');
$p     = DB_TABLE_PREFIX;
$en    = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Cars', null, $en);
$admin->query("DELETE FROM {$p}t_admin");
seed_admin($admin, 'boss', ['s_email' => 'boss@example.test']);
seed_admin($admin, 'mod', ['s_email' => 'mod@example.test', 'b_moderator' => 1]);
seed_admin($admin, 'nomail', ['s_email' => '']);
foreach (['language' => 'en_US', 'contactEmail' => 'site@example.test', 'pageTitle' => 'Test site'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
test_record_mail();

$sorted = static function (): array {
    $list = array_column(TestMailer::$sent, 'to');
    sort($list);

    return $list;
};

harness_section('who gets a review mail');
$note = ['text' => 'Blue sedan', 'path' => '?page=items'];
CoreEmails::adminReview('Reported listing', $note, 'items');
pin('an administrator and a moderator who can open the page', ['boss@example.test', 'mod@example.test'], $sorted());

test_record_mail();
CoreEmails::adminReview('Something', $note, 'users');
pin('a moderator who cannot open the page gets nothing', ['boss@example.test'], $sorted());

test_record_mail();
CoreEmails::adminReview('Something', $note, 'stuff');
pin('a page nobody listed is for administrators only', ['boss@example.test'], $sorted());

$open = static fn (array $pages): array => array_merge($pages, ['users']);
osc_add_filter('moderator_access', $open);
test_record_mail();
CoreEmails::adminReview('Something', $note, 'users');
pin('a page the site opens to moderators reaches them', ['boss@example.test', 'mod@example.test'], $sorted());
osc_remove_filter('moderator_access', $open);

harness_section('the words are escaped');
test_record_mail();
CoreEmails::adminReview('Reported listing', ['text' => '<script>alert(1)</script>', 'path' => '?x="><b>'], 'items');
$mail = TestMailer::$sent[0] ?? ['subject' => '', 'body' => ''];
check('the body has no script tag', !str_contains($mail['body'], '<script>'), $mail['body']);
check('the body has the escaped text', str_contains($mail['body'], '&lt;script&gt;'), $mail['body']);
check('the link attribute is escaped', !str_contains($mail['body'], '"><b>'), $mail['body']);
check('the subject has the label', str_contains($mail['subject'], 'Reported listing'), $mail['subject']);

harness_section('the title filter');
$retitle = static fn (string $title): string => 'Filtered {REVIEW_KIND}';
osc_add_filter('email_admin_review_item_title', $retitle);
test_record_mail();
CoreEmails::adminReview('Reported listing', $note, 'items');
check('the subject follows the filter', str_contains(TestMailer::$sent[0]['subject'] ?? '', 'Filtered Reported listing'), TestMailer::$sent[0]['subject'] ?? '');
osc_remove_filter('email_admin_review_item_title', $retitle);

harness_section('the summary');
test_record_mail();
CoreEmails::adminReviewSummary('<ul><li>Reported listing: Blue sedan</li></ul>', '<ul><li><a href="http://localhost/x">3 listings</a></li></ul>', 4, ReviewRecipients::administrators());
pin('the administrators get it', ['boss@example.test'], $sorted());
check('it carries the list', str_contains(TestMailer::$sent[0]['body'] ?? '', 'Reported listing: Blue sedan'));
check('it carries the counts', str_contains(TestMailer::$sent[0]['body'] ?? '', '3 listings'));
check('the subject has the number', str_ends_with(TestMailer::$sent[0]['subject'] ?? '', ': 4'), TestMailer::$sent[0]['subject'] ?? '');
test_record_mail();
CoreEmails::adminReviewSummary('<p>x</p>', '<p>y</p>', 1, ReviewRecipients::moderators());
pin('the moderator copy goes to moderators only', ['mod@example.test'], $sorted());

harness_section('the old mails follow the same rule');
$user = seed_user($admin, 'newbie', 'newbie@example.test');
test_record_mail();
CoreEmails::adminNewUser(['s_name' => 'Newbie', 's_email' => 'newbie@example.test']);
pin('a new user is mailed to administrators, not the moderator', ['boss@example.test'], $sorted());

$item = seed_item($admin, $cat, $user, 'Blue sedan');
$row  = Item::newInstance()->findByPrimaryKey($item);
test_record_mail();
CoreEmails::adminNewItem($row);
pin('a new listing still reaches the moderator', ['boss@example.test', 'mod@example.test'], $sorted());

exit(harness_result());
