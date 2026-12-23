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
 * An e-mail template with no text is built from the bundled English text, and a template
 * that does not exist at all skips that one mail without throwing.
 *
 * Usage:  php tests/models/core/mail-template-fallback.php      (standalone, own scratch database)
 *         php tests/run-models.php mail-template-fallback  (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\mail\CoreEmails;

TestMailer::$sent = array();

$admin = api_admin_boot('osc_models_mail_template_fallback');
$p     = DB_TABLE_PREFIX;

test_record_mail();

$user = array('s_name' => 'Zed Newcomer', 's_email' => 'zed@example.test');

api_admin_seed_admin($admin, 'boss');
seed_page($admin, 'email_admin_new_user', 'DB-TITLE');

harness_section('page text in the database wins');
TestMailer::$sent = array();
CoreEmails::adminNewUser($user);
pin('the stored title is used', true, str_contains((string) (TestMailer::$sent[0]['subject'] ?? ''), 'DB-TITLE'));

harness_section('changing your e-mail');
TestMailer::$sent = array();
CoreEmails::newEmail('free@example.test', 'http://localhost/confirm');
pin('the link is sent with no message of its own, so the page answers the same for an address in use', array(1, array()), array(count(TestMailer::$sent), Session::getInstance()->_getMessage('pubMessages') ?: array()));

$zed = seed_user($admin, 'zed', 'zed.old@example.test');
$admin->query("UPDATE {$p}t_user SET s_name = 'Zed Newcomer' WHERE pk_i_id = $zed");
TestMailer::$sent = array();
(new \mindstellar\user\AccountService())->requestEmailChange($zed, 'zed.new@example.test', \mindstellar\auth\Actor::user($zed));
$mail = TestMailer::$sent[0] ?? array();
pin('with nobody signed in, as from the API, it still names the user', array('zed.new@example.test', 'Zed Newcomer', true), array($mail['to'] ?? null, $mail['to_name'] ?? null, str_contains((string) ($mail['body'] ?? ''), 'Zed Newcomer')));

harness_section('no text in any locale');
$admin->query("DELETE FROM {$p}t_pages_description WHERE fk_i_pages_id = (SELECT pk_i_id FROM {$p}t_pages WHERE s_internal_name = 'email_admin_new_user')");
TestMailer::$sent = array();
$thrown = null;
try {
    CoreEmails::adminNewUser($user);
} catch (\Throwable $e) {
    $thrown = $e->getMessage();
}
pin('nothing is thrown', null, $thrown);
pin('one mail is sent', 1, count(TestMailer::$sent));
$bundled = json_decode((string) file_get_contents(ABS_PATH . 'oc-includes/osclass/installer/mail.json'), true)['template'];
$english = array_values(array_filter($bundled, static fn ($t) => $t['s_internal_name'] === 'email_admin_new_user'))[0];
pin('the body carries the new user name from the bundled text', true, str_contains((string) (TestMailer::$sent[0]['body'] ?? ''), 'Zed Newcomer'));
pin('the bundled text is not left unfilled', false, str_contains((string) (TestMailer::$sent[0]['body'] ?? ''), '{USER_NAME}'));
pin('the template helper returns the bundled title', $english['s_title'], CoreEmails::template('email_admin_new_user')['s_title'] ?? null);

harness_section('every core mail has bundled text');
preg_match_all("/template\\('([a-z0-9_]+)'/", (string) file_get_contents(ABS_PATH . 'oc-includes/classes/core/mail/CoreEmails.php'), $named);
$named = array_values(array_unique($named[1]));
check('core names its templates', count($named) > 10);
pin('each one is in installer/mail.json', array(), array_values(array_diff($named, array_column($bundled, 's_internal_name'))));
$admin->query("DELETE FROM {$p}t_pages WHERE s_internal_name = 'email_listing_unpaid_reminder'");
$reminder = CoreEmails::template('email_listing_unpaid_reminder');
check('the pay-to-publish reminder with no page in the database gets its bundled text', ($reminder['s_title'] ?? '') !== '' && str_contains((string) ($reminder['s_text'] ?? ''), '{PAY_URL}'));

harness_section('no template at all');
$admin->query("DELETE FROM {$p}t_pages WHERE s_internal_name = 'email_admin_new_user'");
TestMailer::$sent = array();
$thrown = null;
try {
    CoreEmails::adminNewUser($user);
} catch (\Throwable $e) {
    $thrown = $e->getMessage();
}
pin('the page row is gone and nothing is thrown', null, $thrown);
pin('the bundled text still sends the mail', 1, count(TestMailer::$sent));
pin('an unknown template gives null', null, CoreEmails::template('email_does_not_exist'));
TestMailer::$sent = array();
$thrown = null;
try {
    $got = CoreEmails::alertTemplate('alert_nothing_here');
} catch (\Throwable $e) {
    $thrown = $e->getMessage();
}
pin('an unknown digest template is skipped without throwing', array(null, null), array($thrown, $got ?? null));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
