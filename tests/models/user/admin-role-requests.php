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
 * Answering role requests in the admin, through the Users controller with a real CSRF token: the requests on the
 * user editor, the Requests tab, approve, refuse and bulk approve, moderators, and where each answer lands.
 *
 * Usage:  php tests/models/user/admin-role-requests.php      (standalone, own scratch database)
 *         php tests/run-models.php admin-role-requests  (as part of the suite)
 */

defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/role-kit.php';

use mindstellar\boot\CoreServices;
use mindstellar\user\role\event\RoleRequestDecided;
use mindstellar\user\role\UserRoleStore;

require_once __DIR__ . '/../../lib/scratchdb.php';
define('ROLES2_T7_DB', scratchdb_name('osc_models_roles2_t7'));

/** One request to the Users screen. */
function t7_users_request(string $action, array $post = array(), array $query = array(), bool $token = true): array
{
    return test_admin_request(static fn () => (new class () extends CAdminUsers {
        use StopsAtRedirect;
    })->doModel(), 'users', $action, $post, $query, $token);
}

// The editor view declares functions, so each drawing runs in a process of its own on the parent's database.
if (($argv[1] ?? '') === 'draw') {
    [, , $uid, $adminId, $refuse] = $argv;
    require_once __DIR__ . '/../../lib/scratchdb.php';
    scratchdb_bootstrap(ROLES2_T7_DB);
    scratchdb_register_services();
    scratchdb_bootstrap(ROLES2_T7_DB)->select_db(ROLES2_T7_DB);
    api_admin_env();
    require_once __DIR__ . '/../../lib/admin-shell.php';
    $moderator = !empty(Admin::getInstance()->findByPrimaryKey((int) $adminId)['b_moderator']);
    if ($moderator) {
        osc_add_filter('moderator_access', static fn (array $pages): array => array_merge($pages, array('users')));
    }
    test_sign_in_admin((int) $adminId, $moderator);
    role_kit_load();
    $r = t7_users_request('edit', array(), array('id' => (int) $uid) + ($refuse !== '-' ? array('refuse' => $refuse) : array()));
    echo $r['html'];
    exit(0);
}

$admin = api_admin_boot(ROLES2_T7_DB);
$p     = DB_TABLE_PREFIX;

seed_locale($admin);
foreach (array('version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'language' => 'en_US') as $name => $value) {
    Preference::getInstance()->replace($name, $value);
}
scratchdb_forget_cache();
osc_reset_preferences();
require_once __DIR__ . '/../../lib/admin-shell.php';

$boss = api_admin_seed_admin($admin, 'boss');
$mod  = api_admin_seed_admin($admin, 'mod', true);
test_sign_in_admin($boss);
role_kit_load();

$store = new UserRoleStore();

$decided = array();
CoreServices::dispatcher()->listen(RoleRequestDecided::class, static function (RoleRequestDecided $e) use (&$decided): void {
    $decided[] = array($e->userId(), $e->roleId(), $e->outcome());
});

$rows = static function (int $uid) use ($admin, $p): array {
    $out = array();
    $res = $admin->query("SELECT s_role, s_state, s_note FROM {$p}t_user_role WHERE fk_i_user_id = $uid ORDER BY s_role");
    while ($r = $res->fetch_row()) {
        $out[$r[0]] = $r[2] === null ? $r[1] : array($r[1], $r[2]);
    }

    return $out;
};
// The editor of user $uid as admin $as sees it, with the refuse box of $refuse open.
$edit = static function (int $uid, string $refuse = '', ?int $as = null) use ($boss): string {
    $cmd = implode(' ', array_map('escapeshellarg', array(PHP_BINARY, __FILE__, 'draw', (string) $uid, (string) ($as ?? $boss), $refuse === '' ? '-' : $refuse)));

    return (string) shell_exec($cmd);
};
$q     = static fn (string $html, string $xp): DOMNodeList => test_html_xpath($html)->query($xp);
$text  = static fn (?DOMNode $n): string => $n === null ? '' : trim((string) preg_replace('/\s+/', ' ', $n->textContent));
$ok    = static fn (array $r): bool => $r['messages'] !== array() && str_starts_with($r['messages'][0], 'ok:');
$error = static fn (array $r): bool => $r['messages'] !== array() && str_starts_with($r['messages'][0], 'error:');
$base  = osc_admin_base_url(true) . '?page=users';
$tab   = static fn (array $query = array()): array => t7_users_request('', array(), array('requests' => '1') + $query);
// The Requests table rows: user, e-mail, role, note, note title, the bulk value.
$table = static function (string $html) use ($q, $text): array {
    $out = array();
    foreach ($q($html, '//table[@id="role-requests"]/tbody/tr[not(contains(@class,"osc-table-empty-row"))]') as $tr) {
        $x     = new DOMXPath($tr->ownerDocument);
        $out[] = array(
            $text($x->query('.//td[contains(@class,"osc-user-cell")]//a', $tr)->item(0)),
            $text($x->query('.//td[contains(@class,"osc-user-cell")]/small', $tr)->item(0)),
            $text($x->query('.//span[contains(@class,"osc-role-badge")]', $tr)->item(0)),
            $text($x->query('.//td[contains(@class,"col-note")]/span', $tr)->item(0)),
            $x->query('.//input[@name="req[]"]', $tr)->item(0)?->getAttribute('value'),
        );
    }

    return $out;
};
$tabCount = static function (string $html) use ($q, $text): ?string {
    $n = $q($html, '//ul[contains(@class,"osc-tabnav")]//a[starts-with(normalize-space(),"Requests")]/span[contains(@class,"osc-count")]')->item(0);

    return $n === null ? null : $text($n);
};

harness_section('the user editor');
$ann = seed_user($admin, 'ann', 'ann@example.test');
$store->insertNew($ann, 'teacher', 'asked', "I teach maths.\n<script>alert(1)</script>", '2026-12-01 10:00:00');
$store->put($ann, 'employer', 'held', null, '2026-11-01 10:00:00');
$html = $edit($ann);
$req  = $q($html, '//ul[@class="osc-role-reqs"]/li[@class="osc-role-req"]');
pin('one request is listed', 1, $req->length);
pin('with the role', 'Asks for the role Teacher', $text($q($html, '//p[@class="osc-role-req-head"]/text()')->item(0)));
check('and the date', str_contains($text($q($html, '//p[@class="osc-role-req-head"]/time')->item(0)), '2026'), $html === '' ? 'empty' : '');
pin('the note prints escaped', "I teach maths. <script>alert(1)</script>", $text($q($html, '//p[@class="osc-role-req-note"]')->item(0)));
check('...never as markup', !str_contains($html, '<script>alert(1)</script>'));
pin('the Status row has the held badge and the dashed asked one', array('osc-role-badge:Employer', 'osc-role-badge is-asked:Teacher asked'), array_map(
    static fn (DOMElement $b): string => $b->getAttribute('class') . ':' . $b->textContent,
    iterator_to_array($q($html, '//div[contains(@class,"user-editor-status")]//span[contains(@class,"osc-role-badge ") or @class="osc-role-badge"]'))
));
pin('the help line says ticking approves', 'Ticking Teacher here also approves the request.', $text($q($html, '//input[@name="roles_shown"]/parent::*/div[@class="help-box"]')->item(0)));
pin('Approve posts its own form', 'role-approve-teacher', $q($html, '//li[@class="osc-role-req"]//button[normalize-space()="Approve"]')->item(0)?->getAttribute('form'));
$form = $q($html, '//form[@id="role-approve-teacher"]')->item(0);
pin('...outside the profile form, with the user, role and return', array('users', 'role_approve', (string) $ann, 'teacher', 'edit', 0), array(
    $q($html, '//form[@id="role-approve-teacher"]/input[@name="page"]')->item(0)?->getAttribute('value'),
    $q($html, '//form[@id="role-approve-teacher"]/input[@name="action"]')->item(0)?->getAttribute('value'),
    $q($html, '//form[@id="role-approve-teacher"]/input[@name="user"]')->item(0)?->getAttribute('value'),
    $q($html, '//form[@id="role-approve-teacher"]/input[@name="role"]')->item(0)?->getAttribute('value'),
    $q($html, '//form[@id="role-approve-teacher"]/input[@name="return"]')->item(0)?->getAttribute('value'),
    $form === null ? -1 : $q($html, '//form[@id="register"]//form')->length,
));
pin('Refuse is a link that opens the reason box', $base . '&action=edit&id=' . $ann . '&refuse=teacher#role-req-teacher', $q($html, '//li[@class="osc-role-req"]//a[normalize-space()="Refuse"]')->item(0)?->getAttribute('href'));
pin('no reason box until then', 0, $q($html, '//div[@class="osc-role-refuse"]')->length);

$html = $edit($ann, 'teacher');
pin('refuse=teacher draws the box open, with the user named', 'Why not? ann sees this in the e-mail and in My account.', $text($q($html, '//div[@class="osc-role-refuse"]/label')->item(0)));
pin('the reason posts to the refuse form, 500 at most', array('reason', 'role-refuse-teacher', '500'), array(
    $q($html, '//div[@class="osc-role-refuse"]/textarea')->item(0)?->getAttribute('name'),
    $q($html, '//div[@class="osc-role-refuse"]/textarea')->item(0)?->getAttribute('form'),
    $q($html, '//div[@class="osc-role-refuse"]/textarea')->item(0)?->getAttribute('maxlength'),
));
pin('Refuse request submits it; Cancel goes back', array('role-refuse-teacher', $base . '&action=edit&id=' . $ann), array(
    $q($html, '//div[@class="osc-role-refuse"]//button[normalize-space()="Refuse request"]')->item(0)?->getAttribute('form'),
    $q($html, '//div[@class="osc-role-refuse"]//a[normalize-space()="Cancel"]')->item(0)?->getAttribute('href'),
));
pin('the box says when they may ask again', 'They can ask again after 30 days, on ' . date(osc_admin_date_format(true), time() + 30 * 86400) . '.', $text($q($html, '//div[@class="osc-role-refuse"]/div[@class="help-box"]')->item(0)));
check('Approve is off while the box is open', $q($html, '//li[@class="osc-role-req"]//button[normalize-space()="Approve"][@disabled]')->length === 1);
$html = $edit($ann, 'employer');
pin('refuse= a role with no request opens nothing', 0, $q($html, '//div[@class="osc-role-refuse"]')->length);

$bea  = seed_user($admin, 'bea', 'bea@example.test');
$html = $edit($bea);
pin('a user with no request shows no Requests list', array(0, 0), array($q($html, '//ul[@class="osc-role-reqs"]')->length, $q($html, '//form[starts-with(@id,"role-")]')->length));
pin('...and the usual help line', 'A role gives this user extra things to do, such as posting courses.', $text($q($html, '//input[@name="roles_shown"]/parent::*/div[@class="help-box"]')->item(0)));

harness_section('answering on the editor');
$decided = array();
$r       = t7_users_request('role_approve', array('user' => $ann, 'role' => 'teacher', 'return' => 'edit'));
pin('Approve makes it held', array('employer' => 'held', 'teacher' => 'held'), $rows($ann));
pin('...fires one decided event', array(array($ann, 'teacher', 'approved')), $decided);
pin('...says so', array('ok:The request was approved. The user got an e-mail.'), $r['messages']);
pin('...and goes back to the editor', $base . '&action=edit&id=' . $ann, $r['redirect']);
$r = t7_users_request('role_approve', array('user' => $ann, 'role' => 'teacher', 'return' => 'edit'));
pin('approving again finds no request and says so', array('error:No request waits for this role. It may have been answered already.'), $r['messages']);

$cid = seed_user($admin, 'cid', 'cid@example.test');
$store->insertNew($cid, 'teacher', 'asked', null, '2026-12-01 10:00:00');
$decided = array();
$r       = t7_users_request('role_refuse', array('user' => $cid, 'role' => 'teacher', 'reason' => 'Send a <b>certificate</b> & ask again.', 'return' => 'edit'));
pin('Refuse with a reason makes it refused, the reason kept as typed', array('teacher' => array('refused', 'Send a <b>certificate</b> & ask again.')), $rows($cid));
pin('...fires one decided event', array(array($cid, 'teacher', 'refused')), $decided);
pin('...and goes back to the editor', array($base . '&action=edit&id=' . $cid, 'ok:The request was refused. The user got an e-mail.'), array($r['redirect'], $r['messages'][0] ?? ''));

$dee = seed_user($admin, 'dee', 'dee@example.test');
$store->insertNew($dee, 'teacher', 'asked', null, '2026-12-01 10:00:00');
$r = t7_users_request('role_refuse', array('user' => $dee, 'role' => 'teacher', 'reason' => str_repeat('x', 501), 'return' => 'edit'));
pin('a 501-character reason changes nothing', array('teacher' => 'asked'), $rows($dee));
pin('...says why and goes back with the box open', array('error:Keep the reason to 500 characters.', $base . '&action=edit&id=' . $dee . '&refuse=teacher'), array($r['messages'][0] ?? '', $r['redirect']));
$r = t7_users_request('role_refuse', array('user' => $dee, 'role' => 'teacher', 'return' => 'edit'));
pin('no reason refuses too', array('teacher' => 'refused'), $rows($dee));

$eli = seed_user($admin, 'eli', 'eli@example.test');
$store->insertNew($eli, 'teacher', 'asked', 'hello', '2026-12-01 10:00:00');
$u       = $admin->query("SELECT s_name, s_username, s_email FROM {$p}t_user WHERE pk_i_id = $eli")->fetch_assoc();
$decided = array();
t7_users_request('edit_post', array('id' => $eli, 'b_enabled' => 1, 'b_active' => 1, 'roles_shown' => '1', 'roles' => array('teacher')) + $u);
pin('ticking the role and saving approves the request', array('teacher' => 'held'), $rows($eli));
pin('...as an approval', array(array($eli, 'teacher', 'approved')), $decided);

harness_section('the Requests tab');
$admin->query("DELETE FROM {$p}t_user_role");
$users = array();
foreach (array('fay' => 'teacher', 'gus' => 'teacher', 'hal' => 'employer', 'ida' => 'teacher') as $i => $role) {
    $users[$i] = seed_user($admin, $i, $i . '@example.test');
}
$store->insertNew($users['gus'], 'teacher', 'asked', str_repeat('n', 390) . ' <script>x</script>', '2026-12-02 10:00:00');
$store->insertNew($users['fay'], 'teacher', 'asked', 'first', '2026-12-01 10:00:00');
$store->insertNew($users['hal'], 'employer', 'asked', null, '2026-12-03 10:00:00');
$store->insertNew($users['ida'], 'teacher', 'asked', 'last', '2026-12-04 10:00:00');
$blocked = seed_user($admin, 'jo', 'jo@example.test', 1, 0);
$pending = seed_user($admin, 'kim', 'kim@example.test', 0, 1);
$store->insertNew($blocked, 'teacher', 'asked', 'blocked', '2026-11-01 10:00:00');
$store->insertNew($pending, 'teacher', 'asked', 'pending', '2026-11-01 10:00:00');
$gusNote = str_repeat('n', 390) . ' <script>x</script>';

$r = $tab();
pin('four requests, oldest first, blocked and not confirmed left out', array(
    array('fay', 'fay@example.test', 'Teacher', 'first', $users['fay'] . ':teacher'),
    array('gus', 'gus@example.test', 'Teacher', $gusNote, $users['gus'] . ':teacher'),
    array('hal', 'hal@example.test', 'Employer', 'No note', $users['hal'] . ':employer'),
    array('ida', 'ida@example.test', 'Teacher', 'last', $users['ida'] . ':teacher'),
), $table($r['html']));
check('a long note with markup prints escaped', !str_contains($r['html'], '<script>x</script>') && str_contains($r['html'], '&lt;script&gt;x&lt;/script&gt;'));
pin('...with the full text in its title', $gusNote, $q($r['html'], '//span[@class="osc-clamp-2"][@title]')->item(1)?->getAttribute('title'));
pin('the user links to the editor', $base . '&action=edit&id=' . $users['fay'], $q($r['html'], '//td[contains(@class,"osc-user-cell")]//a')->item(0)?->getAttribute('href'));
pin('Refuse opens the editor with the box', $base . '&action=edit&id=' . $users['fay'] . '&refuse=teacher', $q($r['html'], '//table[@id="role-requests"]//a[normalize-space()="Refuse"]')->item(0)?->getAttribute('href'));
$waiting = $store->countWaiting(array('teacher', 'employer'));
pin('the tab count is the number the bell counts', array('4', 4), array($tabCount($r['html']), $waiting));
pin('the All users tab has the same count', '4', $tabCount(t7_users_request('')['html']));
pin('bulk approve is the one bulk action', array('role_approve_bulk'), array_map(static fn (DOMElement $o): string => $o->getAttribute('value'), iterator_to_array($q($r['html'], '//select[@id="bulk_actions"]/option'))));

$r = $tab(array('role' => 'employer'));
pin('role=employer lists one', array('hal'), array_column($table($r['html']), 0));
pin('...and the tab still counts all', '4', $tabCount($r['html']));
pin('role=bogus lists all', 4, count($table($tab(array('role' => 'bogus'))['html'])));

harness_section('bulk approve');
$decided = array();
$r       = t7_users_request('role_approve_bulk', array('req' => array(
    $users['fay'] . ':teacher', $users['gus'] . ':teacher', $users['hal'] . ':employer', $users['ida'] . ':employer', '999999:teacher',
), 'return' => 'requests', 'return_role' => 'teacher'));
pin('three held rows', array('held', 'held', 'held', array('asked', 'last')), array($rows($users['fay'])['teacher'], $rows($users['gus'])['teacher'], $rows($users['hal'])['employer'], $rows($users['ida'])['teacher']));
pin('three decided events', 3, count($decided));
pin('the pairs with no request are skipped and not counted', array('ok:3 requests approved. Each user got an e-mail.'), $r['messages']);
pin('back to the Requests tab, filter kept', $base . '&requests=1&role=teacher', $r['redirect']);

$before = $rows($users['ida']);
foreach (array(
    'userId:role:extra' => array($users['ida'] . ':teacher:x'),
    'no colon'          => array('abc'),
    'an array'          => array(array($users['ida'] . ':teacher')),
    'a zero id'         => array('0:teacher'),
    'a bad role id'     => array($users['ida'] . ':Teacher'),
) as $label => $req) {
    $decided = array();
    $r       = t7_users_request('role_approve_bulk', array('req' => $req, 'return' => 'requests'));
    pin($label . ': nothing written', array($before, array()), array($rows($users['ida']), $decided));
    check($label . ': an error, not a 500', $error($r) && $r['status'] !== 500, json_encode($r));
}
$r = t7_users_request('role_approve_bulk', array('req' => $users['ida'] . ':teacher', 'return' => 'requests'));
pin('req as a plain string: nothing written', $before, $rows($users['ida']));

harness_section('the token');
$store->insertNew($users['fay'], 'employer', 'asked', null, '2026-12-05 10:00:00');
foreach (array(
    'role_approve'      => array('user' => $users['ida'], 'role' => 'teacher'),
    'role_refuse'       => array('user' => $users['ida'], 'role' => 'teacher', 'reason' => 'no'),
    'role_approve_bulk' => array('req' => array($users['ida'] . ':teacher', $users['fay'] . ':employer')),
) as $action => $post) {
    foreach (array('no token' => array(false, array()), 'a bad token' => array(true, array('CSRFName' => 'bogus', 'CSRFToken' => 'bogus'))) as $how => [$token, $extra]) {
        $r = t7_users_request($action, $post + $extra, array(), $token);
        pin($action . ' with ' . $how . ' changes nothing', array(array('teacher' => array('asked', 'last')), array('employer' => 'asked', 'teacher' => 'held')), array($rows($users['ida']), $rows($users['fay'])));
        check($action . ' with ' . $how . ' is refused', $error($r), json_encode($r['messages']));
    }
}

harness_section('where an answer lands');
$lia = seed_user($admin, 'lia', 'lia@example.test');
foreach (array(
    'no return'            => array(array(), $base . '&requests=1'),
    'return=requests'      => array(array('return' => 'requests'), $base . '&requests=1'),
    'a full address'       => array(array('return' => 'https://evil.test/'), $base . '&requests=1'),
    'a page of the admin'  => array(array('return' => '?page=plugins'), $base . '&requests=1'),
    'an unknown role kept' => array(array('return' => 'requests', 'return_role' => '"><x'), $base . '&requests=1'),
) as $label => [$extra, $want]) {
    $store->insertNew($lia, 'teacher', 'asked', null, '2026-12-05 10:00:00');
    $r = t7_users_request('role_approve', array('user' => $lia, 'role' => 'teacher') + $extra);
    pin($label . ': lands on the Requests tab', $want, $r['redirect']);
    $store->remove($lia, 'teacher');
}
$r = t7_users_request('role_approve_bulk', array('req' => array(), 'return' => 'edit'));
pin('bulk with return=edit still lands on the Requests tab', $base . '&requests=1', $r['redirect']);

harness_section('empty, and no role registered');
$admin->query("DELETE FROM {$p}t_user_role WHERE s_state = 'asked'");
$r = $tab();
pin('no request: the quiet line', 'No role requests wait. New ones show here and in Needs your review.', $text($q($r['html'], '//table[@id="role-requests"]//tr[contains(@class,"osc-table-empty-row")]')->item(0)));
pin('...and a zero count', '0', $tabCount($r['html']));
check('...and no big empty block', $q($r['html'], '//*[contains(@class,"osc-empty")]')->length === 0);

role_kit_unload();
$r = t7_users_request('');
pin('no role registered: no tabs on Users', array(0, null), array($q($r['html'], '//ul[contains(@class,"osc-tabnav")]')->length, $tabCount($r['html'])));
$r = $tab();
pin('...and requests=1 draws the plain list', array(0, 1), array($q($r['html'], '//table[@id="role-requests"]')->length, $q($r['html'], '//form[@id="datatablesForm"]')->length));
role_kit_load();

harness_section('a moderator');
$mia = seed_user($admin, 'mia', 'mia@example.test');
$store->insertNew($mia, 'teacher', 'asked', 'from mia', '2026-12-06 10:00:00');
$open = static fn (array $pages): array => array_merge($pages, array('users'));
osc_add_filter('moderator_access', $open);
test_sign_in_admin($mod, true);
$r = t7_users_request('');
check('the moderator can open Users', $q($r['html'], '//form[@id="datatablesForm"]')->length === 1, substr($r['html'], 0, 300));
pin('but sees no tabs', 0, $q($r['html'], '//ul[contains(@class,"osc-tabnav")]')->length);
$r = $tab();
pin('requests=1 draws the plain list for them', array(0, false), array($q($r['html'], '//table[@id="role-requests"]')->length, str_contains($r['html'], 'from mia')));
$html = $edit($mia, 'teacher', $mod);
check('their editor opens', $q($html, '//form[@id="register"]')->length === 1, substr($html, 0, 300));
pin('...with no request list, box or answer forms', array(0, 0, 0), array(
    $q($html, '//ul[@class="osc-role-reqs"]')->length, $q($html, '//div[@class="osc-role-refuse"]')->length, $q($html, '//form[starts-with(@id,"role-")]')->length,
));
foreach (array(
    'role_approve'      => array('user' => $mia, 'role' => 'teacher', 'return' => 'edit'),
    'role_refuse'       => array('user' => $mia, 'role' => 'teacher', 'reason' => 'no', 'return' => 'edit'),
    'role_approve_bulk' => array('req' => array($mia . ':teacher')),
) as $action => $post) {
    $r = t7_users_request($action, $post);
    pin($action . ' by hand changes nothing', array('teacher' => array('asked', 'from mia')), $rows($mia));
    pin($action . ' shows the error, not a 500', array(true, false, 'error:Only a full admin can give or take roles.'), array($error($r), $r['status'] === 500, $r['messages'][0] ?? ''));
}
osc_remove_filter('moderator_access', $open);
test_sign_in_admin($boss);

harness_section('statements');
$admin->query("DELETE FROM {$p}t_user_role");
$seedRequests = static function (int $n) use ($admin, $p, $store): void {
    $admin->query("DELETE FROM {$p}t_user_role");
    $ids = array();
    $res = $admin->query("SELECT pk_i_id FROM {$p}t_user WHERE b_active = 1 AND b_enabled = 1 ORDER BY pk_i_id LIMIT $n");
    while ($r = $res->fetch_row()) {
        $ids[] = (int) $r[0];
    }
    foreach ($ids as $i => $id) {
        $store->insertNew($id, $i % 2 === 0 ? 'teacher' : 'employer', 'asked', 'note ' . $i, '2026-12-01 10:00:00');
    }
};
for ($i = 0; $i < 50; $i++) {
    seed_user($admin, 'bulk' . $i, 'bulk' . $i . '@example.test');
}
$tab();
$seedRequests(5);
$tab();
$five = harness_query_count(static fn () => $tab());
$seedRequests(50);
$tab();
$fifty = harness_query_count(static fn () => $tab());
check('the Requests tab runs as many statements for 50 rows as for 5', $five > 0 && $five === $fifty, "5 rows: $five, 50 rows: $fifty");
check('and 50 are listed', count($table($tab()['html'])) === 50);

t7_users_request('');
$withRequests = harness_query_count(static fn () => t7_users_request(''));
$admin->query("DELETE FROM {$p}t_user_role");
$noRequests = harness_query_count(static fn () => t7_users_request(''));
role_kit_unload();
t7_users_request('');
$noRoles = harness_query_count(static fn () => t7_users_request(''));
role_kit_load();
check('the Users list does not grow with requests', $withRequests === $noRequests, "with 50: $withRequests, with none: $noRequests");
check('with roles on, the Users list adds one statement for the badges and one for the tab count', $noRequests === $noRoles + 2, "roles on: $noRequests, no role: $noRoles");

exit(harness_result());
