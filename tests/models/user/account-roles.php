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
 * "Your roles" on My account, from the visitor's side through CWebUser: each state draws its row, and
 * the ask, cancel and start forms change only the signed-in user's own row, with a good token.
 *
 * Usage:  php tests/models/user/account-roles.php     (standalone, own scratch database)
 *         php tests/run-models.php account-roles      (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/role-kit.php';
require_once __DIR__ . '/../../lib/test-clock.php';

// A controller redirect exits once an earlier file swapped the shared session or defined IS_AJAX.
if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\container\Container;
use mindstellar\user\role\RoleSettings;
use mindstellar\user\role\UserRoleStore;
use mindstellar\utility\Clock;

$admin = api_admin_boot('osc_models_roles2_t5_account');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
foreach (['enabled_users' => '1', 'language' => 'en_US', 'dateFormat' => 'Y-m-d'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
WebThemes::init();
require_once ABS_PATH . 'oc-includes/osclass/gui/page-fn.php';
$_SERVER['REMOTE_ADDR'] = '192.0.2.85';

$time  = strtotime('2026-12-01 10:00:00');
$clock = new TestClock(static function () use (&$time): int {
    return $time;
});
Container::root()->set(Clock::class, static fn (): Clock => $clock);

$ann   = seed_user($admin, 'ann', 'ann@example.test');
$bob   = seed_user($admin, 'bob', 'bob@example.test');
$store = new UserRoleStore();

$userRow = static fn (int $id): array => (array) $admin->query("SELECT * FROM {$p}t_user WHERE pk_i_id = $id")->fetch_assoc();
/** Every role row, as "user role state note". */
$rows = static fn (): array => array_map(
    static fn (array $r): string => implode(' ', [$r['fk_i_user_id'], $r['s_role'], $r['s_state'], (string) $r['s_note']]),
    $admin->query("SELECT fk_i_user_id, s_role, s_state, s_note FROM {$p}t_user_role ORDER BY fk_i_user_id, s_role")->fetch_all(MYSQLI_ASSOC)
);
$clear = static function () use ($admin, $p): void {
    $admin->query("DELETE FROM {$p}t_user_role");
};
/** One request to CWebUser as $userId (0: signed out). */
$drive = static function (int $userId, string $action, ?array $post = null, string $token = 'good') use ($userRow): array {
    test_sign_in_user($userId > 0 ? $userRow($userId) : null);
    $GLOBALS['osc_response_cacheable'] = false;
    $r = test_public_request(static fn () => (new class () extends CWebUser {
        use StopsAtRedirect;
    })->doModel(), ['page' => 'user', 'action' => $action], $post, $post === null ? 'none' : $token);
    test_sign_in_user(null);

    return $r;
};
/** The roles section of $userId's profile page, or '' when there is none. */
$block = static function (int $userId) use ($drive): string {
    $html = $drive($userId, 'profile')['html'];

    return preg_match('~<section class="oe-roles".*?</section>~s', $html, $m) ? $m[0] : '';
};
/** The <li> of the role labelled $label in a block. */
$item = static fn (string $block, string $label): string => preg_match('~<li class="oe-role-item">\s*<h3>' . preg_quote($label, '~') . '.*?</li>~s', $block, $m) ? $m[0] : '';
$post = static fn (int $userId, string $action, array $fields, string $token = 'good'): array => $drive($userId, $action, ['page' => 'user', 'action' => $action] + $fields, $token);

harness_section('when the block shows');
role_kit_unload();
pin('no role registered: no block', '', $block($ann));
role_kit_load();
role_kit_mode('teacher', RoleSettings::ADMIN);
role_kit_mode('employer', RoleSettings::ADMIN);
pin('every role given by the admin only, no row: no block', '', $block($ann));
$store->put($ann, 'employer', 'held', null, '2026-11-20 09:00:00');
$b = $block($ann);
check('a held role in admin mode draws its row', $item($b, 'Employer') !== '' && str_contains($item($b, 'Employer'), 'oe-role-state held'), $b);
pin('and the other role is not drawn', '', $item($b, 'Teacher'));
$drive($ann, 'profile');
check('the profile page stays private', empty($GLOBALS['osc_response_cacheable']) && !osc_response_is_cacheable());
$clear();

harness_section('each state');
role_kit_mode('teacher', RoleSettings::ASK);
role_kit_mode('employer', RoleSettings::OPEN);
$b       = $block($ann);
$teacher = $item($b, 'Teacher');
$x       = test_html_xpath($teacher);
pin('can ask: an Ask button that opens the note box', 'Ask', trim((string) $x->query('//details[@class="oe-role-ask"]/summary')->item(0)?->textContent));
pin('the box posts role_ask_post for teacher with a role_note of at most 500', ['role_ask_post', 'teacher', '500'], [
    $x->query('//details//input[@name="action"]/@value')->item(0)?->nodeValue,
    $x->query('//details//input[@name="role"]/@value')->item(0)?->nodeValue,
    $x->query('//details//textarea[@name="role_note"]/@maxlength')->item(0)?->nodeValue,
]);
check('the box carries the role\'s hint', str_contains($teacher, 'What you teach and for how long.'), $teacher);
$employer = $item($b, 'Employer');
$x        = test_html_xpath($employer);
pin('can take: a Start button posting role_take_post', ['Start', 'role_take_post', 'employer'], [
    trim((string) $x->query('//button')->item(0)?->textContent),
    $x->query('//input[@name="action"]/@value')->item(0)?->nodeValue,
    $x->query('//input[@name="role"]/@value')->item(0)?->nodeValue,
]);

$store->put($ann, 'teacher', 'held', null, '2026-11-20 09:00:00');
$x = test_html_xpath($item($block($ann), 'Teacher'));
pin('held: the plugin\'s link and label', ['https://example.test/teach', 'Go to Teaching'], [
    $x->query('//a[@class="oe-btn"]/@href')->item(0)?->nodeValue,
    trim((string) $x->query('//a[@class="oe-btn"]')->item(0)?->textContent),
]);

$store->put($ann, 'teacher', 'asked', 'I teach Spanish', '2026-11-28 09:00:00');
$teacher = $item($block($ann), 'Teacher');
$x       = test_html_xpath($teacher);
pin('waiting: the date, Cancel request and the note', ['Waiting for the site', 'Asked on 2026-11-28', 'Cancel request', 'role_cancel_post', true], [
    trim((string) $x->query('//span[contains(@class,"oe-role-state")]')->item(0)?->textContent),
    trim((string) $x->query('//div[@class="oe-role-act"]/span')->item(0)?->textContent),
    trim((string) $x->query('//button')->item(0)?->textContent),
    $x->query('//input[@name="action"]/@value')->item(0)?->nodeValue,
    str_contains($teacher, 'I teach Spanish'),
]);

$store->put($ann, 'teacher', 'refused', 'Send a certificate <script>alert(1)</script>', '2026-11-21 10:00:00');
$teacher = $item($block($ann), 'Teacher');
$x       = test_html_xpath($teacher);
pin('refused 10 days ago: the answer, the ask-again date and no Ask again', ['Not approved', 'The site’s answer, 2026-11-21', 'You can ask again on 2026-12-21.', 0], [
    trim((string) $x->query('//span[contains(@class,"oe-role-state")]')->item(0)?->textContent),
    trim((string) $x->query('//p[@class="oe-role-reason"]/b')->item(0)?->textContent),
    trim((string) $x->query('//p[@class="oe-role-reason"]/span')->item(0)?->textContent),
    $x->query('//details')->length,
]);
check('the reason prints escaped', str_contains($teacher, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($teacher, '<script>alert'), $teacher);
$time    = strtotime('2026-12-22 10:00:00');
$teacher = $item($block($ann), 'Teacher');
$x       = test_html_xpath($teacher);
pin('after the wait: Ask again, and no wait line', ['Ask again', 0], [
    trim((string) $x->query('//details/summary')->item(0)?->textContent),
    $x->query('//p[@class="oe-role-reason"]/span')->length,
]);
role_kit_mode('teacher', RoleSettings::ADMIN);
$x = test_html_xpath($item($block($ann), 'Teacher'));
pin('a refused role now given by the admin only: no Ask again, no wait line', [0, 0], [$x->query('//details')->length, $x->query('//p[@class="oe-role-reason"]/span')->length]);
role_kit_mode('teacher', RoleSettings::ASK);
$time = strtotime('2026-12-01 10:00:00');
$clear();

harness_section('ask, cancel, start');
$r = $post($ann, 'role_ask_post', ['role' => 'teacher', 'role_note' => '<script>x()</script> I teach']);
pin('ask: back to the profile with one message', [osc_user_profile_url(), ['ok:Your request is sent. You will get an e-mail with the answer.']], [$r['redirect'], $r['messages']]);
pin('ask writes an asked row with the note', ["$ann teacher asked <script>x()</script> I teach"], $rows());
$teacher = $item($block($ann), 'Teacher');
check('the note prints escaped', str_contains($teacher, '&lt;script&gt;x()&lt;/script&gt; I teach') && !str_contains($teacher, '<script>x()'), $teacher);
$r = $post($ann, 'role_cancel_post', ['role' => 'teacher']);
pin('cancel removes the row', [[], ['ok:Your request is cancelled.']], [$rows(), $r['messages']]);
$r = $post($ann, 'role_take_post', ['role' => 'employer']);
pin('start makes the open role held', [["$ann employer held "], ['ok:The role is yours. You can start right away.']], [$rows(), $r['messages']]);
$clear();

harness_section('the doors');
foreach (['bad', 'none'] as $token) {
    foreach (['role_ask_post' => 'teacher', 'role_take_post' => 'employer'] as $action => $role) {
        $post($ann, $action, ['role' => $role], $token);
        pin("$action with a $token token writes nothing", [], $rows());
    }
}
$store->put($ann, 'teacher', 'asked', null, '2026-11-28 09:00:00');
$post($ann, 'role_cancel_post', ['role' => 'teacher'], 'bad');
pin('cancel with a bad token leaves the request', ["$ann teacher asked "], $rows());
$clear();
$post($ann, 'role_ask_post', ['role' => 'teacher', 'user_id' => $bob, 'userId' => $bob, 'id' => $bob]);
$post($ann, 'role_take_post', ['role' => 'employer', 'user_id' => $bob, 'userId' => $bob, 'id' => $bob]);
pin('a posted user id is ignored: the rows are the signed-in user\'s', ["$ann employer held ", "$ann teacher asked "], $rows());
$clear();
$r = $post(0, 'role_ask_post', ['role' => 'teacher', 'user_id' => $ann]);
pin('signed out: sent to log in, nothing written', [osc_user_login_url(), []], [$r['redirect'], $rows()]);

harness_section('refused asks');
$store->put($ann, 'employer', 'held', null, '2026-11-20 09:00:00');
$store->put($bob, 'teacher', 'refused', 'No', '2026-11-21 10:00:00');
$before = $rows();
role_kit_mode('employer', RoleSettings::ADMIN);
foreach ([
    'an admin-mode role'      => [$bob, 'role_ask_post', 'employer', 'This role cannot be asked for.'],
    'an unknown role'         => [$ann, 'role_ask_post', 'pilot', 'This role cannot be asked for.'],
    'a role id as an array'   => [$ann, 'role_ask_post', ['teacher'], 'This role cannot be asked for.'],
    '10 days after a refusal' => [$bob, 'role_ask_post', 'teacher', 'You can ask for this role again 30 days after it was refused.'],
    'take an ask-mode role'   => [$ann, 'role_take_post', 'teacher', 'This role cannot be asked for.'],
] as $label => [$who, $action, $role, $message]) {
    $r = $post($who, $action, ['role' => $role]);
    pin("$label: one message, the rows as before", [['error:' . $message], $before], [$r['messages'], $rows()]);
}
$store->put($ann, 'teacher', 'held', null, '2026-11-20 09:00:00');
$before = $rows();
$r      = $post($ann, 'role_ask_post', ['role' => 'teacher']);
pin('a held role: one message, the rows as before', [['error:You already have this role.'], $before], [$r['messages'], $rows()]);
$clear();
$post($ann, 'role_ask_post', ['role' => 'teacher']);
$before = $rows();
$r      = $post($ann, 'role_ask_post', ['role' => 'teacher', 'role_note' => 'again']);
pin('twice in a row: one message, one row', [['error:You have already asked for this role. You will get an e-mail with the answer.'], $before], [$r['messages'], $rows()]);
$r = $post($ann, 'role_cancel_post', ['role' => 'employer']);
pin('cancel with no request: one message', ['warning:That request is not waiting any more.'], $r['messages']);
$clear();
$r = $post($ann, 'role_ask_post', ['role' => 'teacher', 'role_note' => str_repeat('a', 501)]);
pin('a 501-character note on a new ask: refused, nothing written', [['error:Keep the note to 500 characters.'], []], [$r['messages'], $rows()]);
role_kit_mode('employer', RoleSettings::OPEN);

harness_section('shop mode');
osc_set_preference('site_mode', 'shop', 'osclass', 'STRING');
osc_reset_preferences();
test_sign_in_user($userRow($bob));
check('bob is a shopper', osc_is_shopper());
test_sign_in_user(null);
check('a shopper sees the block', $item($block($bob), 'Teacher') !== '' && $item($block($bob), 'Employer') !== '');
$r = $post($bob, 'role_take_post', ['role' => 'employer']);
pin('and takes an open role', [osc_user_profile_url(), true], [$r['redirect'], in_array("$bob employer held ", $rows(), true)]);
osc_set_preference('site_mode', 'classifieds', 'osclass', 'STRING');
osc_reset_preferences();

harness_section('the plugin is off');
$store->put($ann, 'teacher', 'held', null, '2026-11-20 09:00:00');
role_kit_unload();
pin('a role whose plugin is off is not drawn', '', $block($ann));
$before = $rows();
$r      = $post($ann, 'role_ask_post', ['role' => 'teacher']);
pin('and cannot be asked for', [['error:This role cannot be asked for.'], $before], [$r['messages'], $rows()]);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
