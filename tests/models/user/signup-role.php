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
 * "I am signing up as" on the sign-up form, from the visitor's side through CWebRegister: the field shows only
 * for roles in "ask" or "open" mode, a request waits until the account is confirmed, an open role is held at
 * once, and nothing but a role id the form offers writes a row.
 *
 * Usage:  php tests/models/user/signup-role.php      (standalone, own scratch database)
 *         php tests/run-models.php signup-role       (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/role-kit.php';

// A controller redirect exits once an earlier file swapped the shared session or defined IS_AJAX.
if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\auth\Actor;
use mindstellar\boot\CoreServices;
use mindstellar\container\Container;
use mindstellar\user\AccountService;
use mindstellar\user\role\event\RoleRequested;
use mindstellar\user\role\event\UserRoleChanged;
use mindstellar\user\role\RolePolicy;
use mindstellar\user\role\RoleSettings;
use mindstellar\user\role\UserRoles;
use mindstellar\user\role\UserRoleStore;

$admin = api_admin_boot('osc_models_roles2_t4_signup');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
$set = static function (string $name, string $value): void {
    Preference::getInstance()->replace($name, $value, 'osclass');
    scratchdb_forget_cache();
    osc_reset_preferences();
};
foreach (['enabled_users' => '1', 'enabled_user_registration' => '1', 'enabled_user_validation' => '1', 'language' => 'en_US'] as $k => $v) {
    $set($k, $v);
}
WebThemes::init();
require_once ABS_PATH . 'oc-includes/osclass/gui/page-fn.php';
$_SERVER['REMOTE_ADDR'] = '192.0.2.44';
$bossId = api_admin_seed_admin($admin, 'boss');

role_kit_load();
$requested = [];
CoreServices::dispatcher()->listen(RoleRequested::class, static function (RoleRequested $e) use (&$requested): void {
    $requested[] = [$e->userId(), $e->roleId(), $e->note()];
});
// The activation code the validation mail would carry, by e-mail.
$codes = [];
osc_add_hook('hook_email_user_validation', static function ($user, $input) use (&$codes): void {
    $codes[(string) $user['s_email']] = (string) $input['s_secret'];
}, 1);

$idOf = static fn (string $email): int => (int) ($admin->query("SELECT pk_i_id FROM {$p}t_user WHERE s_email = '" . $admin->real_escape_string($email) . "'")->fetch_row()[0] ?? 0);
$rows = static function (int $uid) use ($admin, $p): array {
    $out = [];
    $res = $admin->query("SELECT s_role, s_state, s_note FROM {$p}t_user_role WHERE fk_i_user_id = $uid ORDER BY s_role");
    while ($r = $res->fetch_row()) {
        $out[$r[0]] = [$r[1], $r[2]];
    }

    return $out;
};
$allRows = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_user_role")->fetch_row()[0];
$waiting = static fn (): int => (new UserRoleStore())->countWaiting(['teacher', 'employer']);
$policy  = static fn (): RolePolicy => Container::root()->get(RolePolicy::class);
// Signed out, also of the identity cookie a confirmed or validation-free sign-up leaves.
$signOut = static function (): void {
    Cookie::getInstance()->pop('oc_userId');
    Cookie::getInstance()->pop('oc_userSecret');
    test_sign_in_user(null);
};
$run     = static fn (array $get, ?array $post = null, string $token = 'good'): array => test_public_request(static fn () => (new class () extends CWebRegister {
    use StopsAtRedirect;
})->doModel(), $get, $post, $token);
$form = static function () use ($run, $signOut): string {
    $signOut();

    return $run(['page' => 'register', 'action' => 'register'])['html'];
};
// Each sign-up gets its own e-mail and username.
$seq    = 0;
$signUp = static function (array $more, string $token = 'good') use ($run, $signOut, &$seq): array {
    $seq++;
    $signOut();
    $fields = ['s_name' => 'Ana López', 's_email' => "ana$seq@example.test", 's_username' => "ana$seq", 's_password' => 'Ana-pass-9', 's_password2' => 'Ana-pass-9'];
    $sent   = $run(['page' => 'register', 'action' => 'register_post'], $more + $fields, $token);
    $signOut();

    return $sent + ['email' => "ana$seq@example.test"];
};
$xpath = static fn (string $html): DOMXPath => test_html_xpath($html);

harness_section('the form');
role_kit_mode('teacher', RoleSettings::ADMIN);
role_kit_mode('employer', RoleSettings::ADMIN);
$html = $form();
check('the sign-up form draws', str_contains($html, 'name="action" value="register_post"'), substr($html, 0, 300));
$x = $xpath($html);
check('no role field with every role in admin mode', $x->query('//fieldset[@class="oe-role-pick"] | //input[@name="signup_role"] | //textarea[starts-with(@name,"signup_role_note")]')->length === 0);

role_kit_mode('teacher', RoleSettings::ASK);
role_kit_mode('employer', RoleSettings::OPEN);
$x = $xpath($form());
pin('Member is picked, then each role', ['member', 'teacher', 'employer'], array_map(static fn ($n) => $n->getAttribute('value'), iterator_to_array($x->query('//fieldset[@class="oe-role-pick"]//input[@name="signup_role"]'))));
pin('Member is ticked', ['member'], array_map(static fn ($n) => $n->getAttribute('value'), iterator_to_array($x->query('//input[@name="signup_role"][@checked]'))));
pin('each choice shows its label and about line', ['Member|A normal account.', 'Teacher|Post and sell your own courses.', 'Employer|Post jobs.'], array_map(static fn ($n) => $x->query('b', $n)->item(0)?->textContent . '|' . $x->query('small', $n)->item(0)?->textContent, iterator_to_array($x->query('//label[@class="oe-role-choice"]'))));
pin('the note box belongs to the ask role only', ['teacher'], array_map(static fn ($n) => $n->getAttribute('data-role-note'), iterator_to_array($x->query('//*[@data-role-note]'))));
pin('the note box identifies the ask role and carries the hint', ['signup_role_note[teacher]', 'What you teach and for how long.'], [
    (string) $x->query('//*[@data-role-note="teacher"]//textarea')->item(0)?->getAttribute('name'),
    trim((string) $x->query('//*[@data-role-note="teacher"]//span[@class="oe-hint"]/span[1]')->item(0)?->textContent),
]);
pin('the open role says it starts right away', ['employer'], array_map(static fn ($n) => $n->getAttribute('data-role-ok'), iterator_to_array($x->query('//*[@data-role-ok]'))));

$evil     = '<img src=x onerror=alert(1)>';
$evilRole = static function () use ($evil): void {
    osc_register_user_role('evil', ['label' => $evil . ' label', 'about' => $evil . ' about', 'note_hint' => $evil . ' hint']);
};
osc_add_hook(UserRoles::HOOK, $evilRole);
role_kit_reset();
role_kit_mode('evil', RoleSettings::ASK);
$html = $form();
check('a label, about line and hint with markup print escaped', str_contains($html, '&lt;img src=x onerror=alert(1)&gt; label')
    && str_contains($html, '&lt;img src=x onerror=alert(1)&gt; about') && str_contains($html, '&lt;img src=x onerror=alert(1)&gt; hint') && !str_contains($html, $evil));
osc_remove_hook(UserRoles::HOOK, $evilRole);
role_kit_reset();

harness_section('Member, or nothing picked');
$member = static fn () => osc_register_user_role('member', ['label' => 'Plugin member']);
osc_add_hook(UserRoles::HOOK, $member);
role_kit_reset();
role_kit_mode('member', RoleSettings::OPEN);
pin('only one Member choice', 1, $xpath($form())->query('//input[@name="signup_role"][@value="member"]')->length);
$before = $allRows();
foreach (['Member' => ['signup_role' => 'member'], 'no signup_role' => []] as $label => $more) {
    $sent = $signUp($more);
    $id   = $idOf($sent['email']);
    check("$label: the account is made", $id > 0, json_encode($sent['messages']));
    pin("$label: no role row", [], $rows($id));
    check("$label: no role line in the message", !str_contains(implode(' ', $sent['messages']), 'request') && !str_contains(implode(' ', $sent['messages']), 'right away'));
}
pin('no row for anyone', $before, $allRows());
osc_remove_hook(UserRoles::HOOK, $member);
role_kit_reset();

harness_section('ask, with validation on');
$requested = [];
$sent      = $signUp(['signup_role' => 'teacher', 'signup_role_note' => "  I teach Spanish.\n"]);
$tina      = $idOf($sent['email']);
pin('one asked row with the note', ['teacher' => ['asked', 'I teach Spanish.']], $rows($tina));
check('the message says the answer comes by e-mail', str_contains(implode(' ', $sent['messages']), 'We will e-mail you when your request is answered.'), json_encode($sent['messages']));
pin('not counted before the link is opened', 0, $waiting());
pin('no RoleRequested yet', [], $requested);
check('the validation mail carried a code', isset($codes[$sent['email']]));
$opened = $run(['page' => 'register', 'action' => 'validate', 'id' => $tina, 'code' => $codes[$sent['email']] ?? '']);
$signOut();
check('the link confirms the account', (int) $admin->query("SELECT b_active FROM {$p}t_user WHERE pk_i_id = $tina")->fetch_row()[0] === 1, json_encode($opened['messages']));
pin('counted once the link is opened', 1, $waiting());
pin('and RoleRequested fired once', [[$tina, 'teacher', 'I teach Spanish.']], $requested);
check('the role is still not held', !$policy()->holds($tina, 'teacher'));
$sent      = $signUp(['signup_role' => 'teacher']);
$tess      = $idOf($sent['email']);
$requested = [];
(new AccountService())->activate($tess, Actor::admin($bossId));
pin('an admin activating the account starts the request once', [[$tess, 'teacher', '']], $requested);
(new AccountService())->activate($tess, Actor::admin($bossId));
pin('activating it again fires nothing more', 1, count($requested));
$admin->query("DELETE FROM {$p}t_user_role WHERE fk_i_user_id = $tess");

harness_section('ask, with validation off');
$set('enabled_user_validation', '0');
$requested = [];
$sent      = $signUp(['signup_role' => 'teacher', 'signup_role_note' => '']);
$tom       = $idOf($sent['email']);
pin('an asked row with no note', ['teacher' => ['asked', null]], $rows($tom));
pin('counted at once', 2, $waiting());
pin('RoleRequested fired once', [[$tom, 'teacher', '']], $requested);
$set('enabled_user_validation', '1');

harness_section('open');
$changed = [];
CoreServices::dispatcher()->listen(UserRoleChanged::class, static function (UserRoleChanged $e) use (&$changed): void {
    $changed[] = [$e->userId(), $e->roleId()];
});
$sent = $signUp(['signup_role' => 'employer', 'signup_role_note' => 'ignored']);
$eve  = $idOf($sent['email']);
pin('UserRoleChanged waits for the account to be confirmed', [], $changed);
pin('the open role is held at once, with no note', ['employer' => ['held', null]], $rows($eve));
check('the message says they can start', str_contains(implode(' ', $sent['messages']), 'You can start right away.'), json_encode($sent['messages']));
check('not held for checks before the account is confirmed', !$policy()->holds($eve, 'employer'));
(new AccountService())->activate($eve, Actor::admin($bossId));
$policy()->forget($eve);
check('held once an admin activates it', $policy()->holds($eve, 'employer'));
pin('and UserRoleChanged fires then, once', [[$eve, 'employer']], $changed);
pin('an open role is not a request', 2, $waiting());

harness_section('one transaction with the account');
$seenInHook = null;
// Read on the site's own connection, which sees its open transaction.
$inHook = static function ($userId) use (&$seenInHook): void {
    $seenInHook = (new UserRoleStore())->rowsOf((int) $userId);
};
osc_add_hook('user_register_completed', $inHook);
$sent = $signUp(['signup_role' => 'employer']);
osc_remove_hook('user_register_completed', $inHook);
pin('the row is written before the sign-up commits', ['employer' => 'held'], $seenInHook);
$before = $allRows();
$boom   = static function (): void {
    throw new RuntimeException('a plugin failed');
};
osc_add_hook('user_register_completed', $boom);
try {
    $signUp(['signup_role' => 'teacher', 'signup_role_note' => 'Hi']);
} catch (RuntimeException $e) {
}
osc_remove_hook('user_register_completed', $boom);
pin('a sign-up that fails later leaves no account', 0, $idOf('ana' . $seq . '@example.test'));
pin('and no row', $before, $allRows());

harness_section('values the form does not offer');
$before = $allRows();
role_kit_mode('employer', RoleSettings::ADMIN);
foreach ([
    'a role in admin mode'  => ['signup_role' => 'employer'],
    'an unknown id'         => ['signup_role' => 'pilot'],
    'signup_role[]=teacher' => ['signup_role' => ['teacher']],
    'roles[]=teacher'       => ['roles' => ['teacher']],
    's_state=held'          => ['s_state' => 'held', 'signup_role_state' => 'held'],
] as $label => $more) {
    $sent = $signUp($more);
    check("$label: the account is made", $idOf($sent['email']) > 0, json_encode($sent['messages']));
    pin("$label: no row", $before, $allRows());
}
role_kit_mode('employer', RoleSettings::OPEN);

harness_section('a note that is too long');
$long  = str_repeat('I teach. ', 55) . 'Thanks!';
$sent  = $signUp(['signup_role' => 'teacher', 'signup_role_note' => $long]);
check('sign-up refused with the note message', in_array('error:Keep the note to 500 characters.<br />', $sent['messages'], true), json_encode($sent['messages']));
pin('no account', 0, $idOf($sent['email']));
pin('no row', $before, $allRows());
check('sent back to the form', str_contains($sent['redirect'], 'page=register'), $sent['redirect']);
$x = $xpath($form());
pin('the form comes back with the e-mail, role and note', [$sent['email'], 'teacher', $long], [
    (string) $x->query('//input[@name="s_email"]')->item(0)?->getAttribute('value'),
    (string) $x->query('//input[@name="signup_role"][@checked]')->item(0)?->getAttribute('value'),
    (string) $x->query('//*[@data-role-note="teacher"]//textarea')->item(0)?->textContent,
]);
pin('the name comes back as typed', 'Ana López', (string) $x->query('//input[@name="s_name"]')->item(0)?->getAttribute('value'));
pin('the note box shows the error', 'Keep the note to 500 characters.', trim((string) $x->query('//*[@data-role-note="teacher"]//*[contains(@class,"oe-field-error")]')->item(0)?->textContent));
$sent = $signUp(['signup_role' => 'teacher', 'signup_role_note' => str_repeat('я', 600)]);
$x    = $xpath($form());
pin('a note too big to keep is left out, and the rest comes back', [$sent['email'], 'teacher', ''], [
    (string) $x->query('//input[@name="s_email"]')->item(0)?->getAttribute('value'),
    (string) $x->query('//input[@name="signup_role"][@checked]')->item(0)?->getAttribute('value'),
    (string) $x->query('//*[@data-role-note="teacher"]//textarea')->item(0)?->textContent,
]);
$sent = $signUp(['signup_role' => 'employer', 'signup_role_note' => $long]);
check('a long note sent with an open role is ignored', $idOf($sent['email']) > 0 && $rows($idOf($sent['email'])) === ['employer' => ['held', null]], json_encode($sent['messages']));
$before = $allRows();

harness_section('another error');
$sent = $signUp(['signup_role' => 'teacher', 'signup_role_note' => 'Hi', 's_password2' => 'Other-pass-9']);
pin('no account', 0, $idOf($sent['email']));
pin('no row', $before, $allRows());

harness_section('a bad token');
$sent = $signUp(['signup_role' => 'teacher', 'signup_role_note' => 'Hi'], 'bad');
pin('no account', 0, $idOf($sent['email']));
pin('no row', $before, $allRows());

harness_section('multiple approval roles without JavaScript');
role_kit_mode('employer', RoleSettings::ASK);
$sent = $signUp(['signup_role' => 'teacher', 'signup_role_note' => ['teacher' => 'My course', 'employer' => 'Other role']]);
pin('the first role gets its own note', ['teacher' => ['asked', 'My course']], $rows($idOf($sent['email'])));
$sent = $signUp(['signup_role' => 'employer', 'signup_role_note' => ['teacher' => 'Other role']]);
pin('a missing note stays empty', ['employer' => ['asked', null]], $rows($idOf($sent['email'])));
role_kit_mode('employer', RoleSettings::OPEN);

harness_section('a taken e-mail, answered as new');
$owner = seed_user($admin, 'owner', 'owner@example.test');
(new UserRoleStore())->put($owner, 'employer', 'held', null, '2026-12-01 10:00:00');
$made = (new AccountService())->register([
    's_name' => 'Owner', 's_email' => 'owner@example.test', 's_username' => '', 's_password' => 'Own-pass-9', 's_password2' => 'Own-pass-9',
    'signup_role' => 'teacher', 'signup_role_note' => 'Let me in',
], Actor::guest('192.0.2.44'), true, true);
pin('answered with no id', 0, $made['id']);
pin('the owner keeps the roles it had and gains no request', ['employer' => ['held', null]], $rows($owner));

harness_section('accounts made for someone else');
$byAdmin = (new AccountService())->register([
    's_name' => 'Made', 's_email' => 'made@example.test', 's_username' => '', 's_password' => 'Made-pass-9', 's_password2' => 'Made-pass-9',
    'signup_role' => 'employer',
], Actor::admin($bossId));
check('an admin makes the account', $byAdmin['id'] > 0);
pin('with no row', [], $rows($byAdmin['id']));
$verified = (new AccountService())->registerVerified([
    's_name' => 'Social', 's_email' => 'social@example.test', 's_username' => '', 'signup_role' => 'employer',
], Actor::guest('192.0.2.44'));
check('a verified sign-up makes the account', $verified['id'] > 0);
pin('with no row', [], $rows($verified['id']));

harness_section('confirmed while blocked');
$requested = [];
$sent      = $signUp(['signup_role' => 'teacher', 'signup_role_note' => 'My course']);
$blocked   = $idOf($sent['email']);
$service   = new AccountService();
$boss      = Actor::admin($bossId);
$service->disable($blocked, $boss);
$run(['page' => 'register', 'action' => 'validate', 'id' => $blocked, 'code' => $codes[$sent['email']] ?? '']);
$signOut();
pin('the blocked account is confirmed', '1', (string) $admin->query("SELECT b_active FROM {$p}t_user WHERE pk_i_id = $blocked")->fetch_row()[0]);
pin('confirmation waits while the account is blocked', [], $requested);
$service->enable($blocked, $boss);
pin('unblocking delivers the request', [[$blocked, 'teacher', 'My course']], $requested);
$service->disable($blocked, $boss);
$service->enable($blocked, $boss);
pin('unblocking again does not repeat the request', 1, count($requested));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
