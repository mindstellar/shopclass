<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Role requests in Needs your review: asking raises the count, the bell row and the Users badge; approving,
 * refusing and cancelling bring it down; the admin mail goes to administrators only.
 *
 * Usage:  php tests/models/admin/review-role-requests.php       (standalone, own scratch database)
 *         php tests/run-models.php review-role-requests   (as part of the suite)
 */

defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/role-kit.php';
require_once __DIR__ . '/../../lib/review-kit.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

use mindstellar\admin\AdminNoticeFeed;
use mindstellar\admin\AdminNotices;
use mindstellar\admin\AdminNoticeStore;
use mindstellar\admin\review\ReviewChecks;
use mindstellar\auth\Actor;
use mindstellar\container\Container;
use mindstellar\job\JobWorker;
use mindstellar\user\role\RoleService;
use mindstellar\user\role\RoleSettings;

final class RoleRequestFeed extends AdminNoticeFeed
{
    public function notices(AdminNoticeStore $s, int $admin, bool $moderator, int $now): array
    {
        return [[], true];
    }
}

$admin = api_admin_boot('osc_models_review_role_requests');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
seed_currency($admin);
$admin->query("DELETE FROM {$p}t_admin");
$bossId = seed_admin($admin, 'boss', ['s_email' => 'boss@example.test']);
seed_admin($admin, 'mod', ['s_email' => 'mod@example.test', 'b_moderator' => 1]);
foreach (['language' => 'en_US', 'version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'admin_review_mail' => 'each'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.82';
test_sign_in_admin($bossId);
test_record_mail();
$boss = Actor::admin($bossId);

/** A new request: the queue reads afresh. */
$count = static fn (): int => review_kit_queue()->counts()['role.request'] ?? -1;
$view  = static function () {
    $queue   = review_kit_queue();
    $notices = new AdminNotices(new AdminNoticeStore(), new RoleRequestFeed(), null, true);
    ReviewChecks::register($notices, $queue, false);
    $bell = [];
    foreach ($notices->view(1, false)->active as $row) {
        $bell[$row->id] = $row->text;
    }
    $menu = new AdminMenu();
    $menu->init();
    $users = $menu->get_array_menu()['users'] ?? [];

    return [$bell['review:role.request'] ?? null, $users['count'] ?? 0, $users['sub']['users_manage']['count'] ?? 0];
};
$service = static fn (): RoleService => Container::root()->get(RoleService::class);
$user    = static fn (string $name, int $active = 1, int $enabled = 1): int => seed_user($admin, $name, $name . '@example.test', $active, $enabled);
$to      = static function (): array {
    $to = array_column(TestMailer::$sent, 'to');
    sort($to);

    return $to;
};

harness_section('no role is registered');
role_kit_unload();
check('there is no kind', !isset(review_kit_queue()->allKinds()['role.request']));
pin('and no count', -1, $count());
pin('and no bell row or badge', [null, 0, 0], $view());

harness_section('asking, answering, cancelling');
role_kit_load();
role_kit_mode('teacher', RoleSettings::ASK);
role_kit_mode('employer', RoleSettings::OPEN);
pin('a role is registered: the kind starts at 0', 0, $count());
$ann = $user('ann');
$service()->ask($ann, 'teacher', 'I teach maths.', Actor::user($ann));
pin('an ask makes the count 1', 1, $count());
pin('the bell says so and Users has the badge', ['1 role request waits', 1, 1], $view());
$service()->approve($ann, 'teacher', $boss);
pin('approve brings it to 0', [0, [null, 0, 0]], [$count(), $view()]);
$bob = $user('bob');
$service()->ask($bob, 'teacher', '', Actor::user($bob));
$cy = $user('cy');
$service()->ask($cy, 'teacher', '', Actor::user($cy));
pin('two asks count 2', 2, $count());
$service()->refuse($bob, 'teacher', 'Not now', $boss);
pin('refuse takes one away', 1, $count());
$service()->cancel($cy, 'teacher', Actor::user($cy));
pin('cancel takes the other', 0, $count());
$dee = $user('dee');
$service()->ask($dee, 'teacher', '', Actor::user($dee));
$service()->give($dee, 'teacher', $boss);
pin('ticking the role on a waiting request also brings it down', 0, $count());

harness_section('who is counted');
$gil = $user('gil', 0);
$service()->ask($gil, 'teacher', '', Actor::user($gil));
review_kit_queue()->changed('role.request');
pin('a not-confirmed account is not counted', 0, $count());
$admin->query("UPDATE {$p}t_user SET b_active = 1 WHERE pk_i_id = $gil");
$service()->accountStateChanged($gil);
pin('it counts once the account is confirmed', 1, $count());
$service()->cancel($gil, 'teacher', Actor::user($gil));
$hal = $user('hal');
$service()->ask($hal, 'teacher', '', Actor::user($hal));
pin('a live request counts', 1, $count());
$admin->query("UPDATE {$p}t_user SET b_enabled = 0 WHERE pk_i_id = $hal");
review_kit_queue()->changed('role.request');
pin('a blocked user\'s request is not counted', 0, $count());
$admin->query("UPDATE {$p}t_user SET b_enabled = 1 WHERE pk_i_id = $hal");
review_kit_queue()->changed('role.request');
pin('and is again when the block is lifted', 1, $count());
role_kit_unload();
check('with the role\'s plugin off the kind is gone', !isset(review_kit_queue()->allKinds()['role.request']));
pin('and nothing is counted', -1, $count());
role_kit_load();
role_kit_mode('teacher', RoleSettings::ASK);
$service()->cancel($hal, 'teacher', Actor::user($hal));

harness_section('the admin mail');
$reset = static function () use ($admin, $p): void {
    $admin->query("DELETE FROM {$p}t_key_value WHERE s_group IN ('review_feed', 'review_mailed')");
    $admin->query("DELETE FROM {$p}t_rate_counter");
    $admin->query("DELETE FROM {$p}t_job_queue");
    test_record_mail();
};
$reset();
osc_set_preference('notify_review_roles', '1', 'osclass', 'BOOLEAN');
osc_reset_preferences();
$zed = $user('<i>Zed</i>');
$service()->ask($zed, 'teacher', 'secret note', Actor::user($zed));
pin('one mail goes to the administrator, none to the moderator', ['boss@example.test'], $to());
$mail = TestMailer::$sent[0] ?? ['subject' => '', 'body' => ''];
check('it is the role request mail', str_contains($mail['subject'], 'Role request'), $mail['subject']);
check('it names the user and the role, escaped', str_contains($mail['body'], '&lt;i&gt;Zed&lt;/i&gt; asks for the role Teacher') && !str_contains($mail['body'], '<i>Zed'), $mail['body']);
check('it links to the Requests tab', str_contains($mail['body'], '?page=users&amp;requests=1') || str_contains($mail['body'], '?page=users&requests=1'), $mail['body']);
check('and does not carry the note', !str_contains($mail['body'], 'secret note'));
$reset();
osc_set_preference('notify_review_roles', '0', 'osclass', 'BOOLEAN');
osc_reset_preferences();
$amy = $user('amy');
$service()->ask($amy, 'teacher', '', Actor::user($amy));
pin('with the switch off nothing is sent', [], $to());
osc_set_preference('notify_review_roles', '1', 'osclass', 'BOOLEAN');
osc_set_preference('admin_review_mail', 'hourly', 'osclass', 'STRING');
osc_reset_preferences();
$reset();
$ben = $user('ben');
$service()->ask($ben, 'teacher', '', Actor::user($ben));
pin('in hourly mode nothing is sent at once', [], $to());
$admin->query("UPDATE {$p}t_job_queue SET dt_next_run = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE s_type = 'review.summary'");
JobWorker::run(10);
pin('the summary goes to the administrator only', ['boss@example.test'], $to());
check('and has the line for the request', str_contains(TestMailer::$sent[0]['body'] ?? '', 'ben asks for the role Teacher'), TestMailer::$sent[0]['body'] ?? '');

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
