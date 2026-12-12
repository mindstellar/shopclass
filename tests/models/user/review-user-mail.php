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
 * User source of the admin review mail: a new account sends the old new-user mail (or a summary row), an activation obeys the switch, and an admin-made account mails nobody.
 *
 * Usage:  php tests/models/user/review-user-mail.php   (standalone, own scratch database)
 *         php tests/run-models.php review-user-mail          (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\auth\Actor;
use mindstellar\user\AccountService;

$admin = api_admin_boot('osc_models_review_mail_t4_user');
scratchdb_pin_site_mode($admin, 'classifieds');
$p = DB_TABLE_PREFIX;
seed_locale($admin);
$admin->query("DELETE FROM {$p}t_admin");
seed_exec($admin, "INSERT INTO {$p}t_admin (s_name, s_username, s_password, s_email, b_moderator) VALUES ('Boss', 'boss', ?, 'boss@example.test', 0)", 's', array(str_repeat('x', 60)));
$bossId = (int) $admin->insert_id;
foreach (['language' => 'en_US', 'enabled_users' => '1'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
$set = static function (array $values): void {
    $values += ['enabled_user_registration' => '1', 'notify_new_user' => '1', 'admin_review_mail' => 'each', 'admin_review_mail_max' => '10', 'enabled_user_validation' => '0'];
    foreach ($values as $k => $v) {
        osc_set_preference($k, $v, 'osclass', 'STRING');
    }
    osc_reset_preferences();
};
$reset = static function () use ($admin, $p): void {
    $admin->query("DELETE FROM {$p}t_key_value WHERE s_group IN ('review_feed', 'review_mailed')");
    $admin->query("DELETE FROM {$p}t_rate_counter");
    $admin->query("DELETE FROM {$p}t_job_queue");
    test_record_mail();
};
$bossMail = static fn (): int => count(array_filter(TestMailer::$sent, static fn (array $m): bool => $m['to'] === 'boss@example.test'));
$feed     = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_key_value WHERE s_group = 'review_feed' AND s_key LIKE 'user.new:%'")->fetch_row()[0];
$visitor  = Actor::guest('192.0.2.75');
$boss     = Actor::admin($bossId, '192.0.2.75');
$n        = 0;
$form     = static function () use (&$n): array {
    $n++;

    return ['s_name' => 'Newt ' . $n, 's_email' => "newt$n@example.test", 's_password' => 'abcdef', 's_password2' => 'abcdef'];
};
$service = new AccountService();
$_SERVER['REMOTE_ADDR'] = '192.0.2.75';

harness_section('each time');
$set([]);
$reset();
$service->register($form(), $visitor);
pin('a new account mails the admin once', 1, $bossMail());
$reset();
$service->register($form(), $boss);
pin('an account the admin makes mails nobody', 0, $bossMail());
$set(['notify_new_user' => '0']);
$reset();
$service->register($form(), $visitor);
pin('with the switch off a new account mails nobody', [0, 0], [$bossMail(), $feed()]);

harness_section('activation obeys the switch');
$set(['notify_new_user' => '0', 'enabled_user_validation' => '1']);
$reset();
$pending = $service->register($form(), $visitor)['id'];
$reset();
$service->activate($pending, $visitor);
pin('an activation with the switch off mails nobody', 0, $bossMail());
$set(['enabled_user_validation' => '1']);
$other = $service->register($form(), $visitor)['id'];
$reset();
$service->activate($other, $visitor);
pin('with the switch on it mails the admin', 1, $bossMail());

harness_section('hourly');
$set(['admin_review_mail' => 'hourly']);
$reset();
$service->register($form(), $visitor);
pin('a new account leaves a summary row, not a mail', [0, 1], [$bossMail(), $feed()]);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
