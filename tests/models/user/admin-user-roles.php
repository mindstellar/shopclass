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
 * The Roles section of the admin user editor, drawn and posted through the controller: tick boxes per
 * registered role, the plugin-off row, the roles_shown marker, moderators and bad input.
 *
 * Usage:  php tests/models/user/admin-user-roles.php      (standalone, own scratch database)
 *         php tests/run-models.php admin-user-roles  (as part of the suite)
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

use mindstellar\user\role\UserRoleStore;

require_once __DIR__ . '/../../lib/scratchdb.php';
define('ROLES_T5_DB', scratchdb_name('osc_models_roles_t5'));

/** One request to the Users screen. */
function users_request(string $action, array $post = array(), array $query = array(), bool $token = true): array
{
    return test_admin_request(static fn () => (new class () extends CAdminUsers {
        use StopsAtRedirect;
    })->doModel(), 'users', $action, $post, $query, $token);
}

/** Adds a role whose label and plugin name carry markup. */
function roles_t5_evil(): void
{
    osc_register_user_role('evil', array('label' => '<script>x</script>', 'plugin' => '<b>P</b>'));
}

// The editor view declares functions, so each drawing runs in a process of its own on the parent's database.
if (($argv[1] ?? '') === 'draw') {
    [, , $uid, $adminId, $kit] = $argv;
    require_once __DIR__ . '/../../lib/scratchdb.php';
    scratchdb_bootstrap(ROLES_T5_DB);
    scratchdb_register_services();
    scratchdb_bootstrap(ROLES_T5_DB)->select_db(ROLES_T5_DB);
    api_admin_env();
    require_once __DIR__ . '/../../lib/admin-shell.php';
    $moderator = !empty(Admin::getInstance()->findByPrimaryKey((int) $adminId)['b_moderator']);
    if ($moderator) {
        osc_add_filter('moderator_access', static fn (array $pages): array => array_merge($pages, array('users')));
    }
    test_sign_in_admin((int) $adminId, $moderator);
    if ($kit !== 'off') {
        role_kit_load();
    }
    if ($kit === 'evil') {
        osc_add_hook('register_user_roles', 'roles_t5_evil');
        role_kit_reset();
    }
    $r = (int) $uid > 0 ? users_request('edit', array(), array('id' => (int) $uid)) : users_request('create');
    echo $r['html'];
    exit(0);
}

$admin = api_admin_boot(ROLES_T5_DB);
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
$now   = '2026-12-01 10:00:00';

$rows = static function (int $uid) use ($admin, $p): array {
    $out = array();
    $res = $admin->query("SELECT s_role, s_state FROM {$p}t_user_role WHERE fk_i_user_id = $uid ORDER BY s_role");
    while ($r = $res->fetch_row()) {
        $out[$r[0]] = $r[1];
    }

    return $out;
};
// The editor of user $uid (0: the create form) as admin $as sees it; $kit is on, off or evil.
$edit = static function (int $uid, string $kit = 'on', ?int $as = null) use ($boss): string {
    $cmd = implode(' ', array_map('escapeshellarg', array(PHP_BINARY, __FILE__, 'draw', (string) $uid, (string) ($as ?? $boss), $kit)));

    return (string) shell_exec($cmd);
};
// The profile fields the form posts, as stored, plus $extra.
$save = static function (int $uid, array $extra = array(), bool $token = true) use ($admin, $p): array {
    $u = $admin->query("SELECT s_name, s_username, s_email, b_enabled, b_active FROM {$p}t_user WHERE pk_i_id = $uid")->fetch_assoc();

    return users_request('edit_post', $extra + array(
        'id'         => $uid,
        's_name'     => $u['s_name'],
        's_username' => $u['s_username'],
        's_email'    => $u['s_email'],
        'b_enabled'  => $u['b_enabled'],
        'b_active'   => $u['b_active'],
    ), array(), $token);
};
$boxes = static function (string $html): array {
    $out = array();
    foreach (test_html_xpath($html)->query('//div[contains(@class,"osc-role-check")]') as $div) {
        $input = $div->getElementsByTagName('input')->item(0);
        $small = $div->getElementsByTagName('small')->item(0);
        $out[] = array(
            'name'     => $input?->getAttribute('name'),
            'value'    => $input?->getAttribute('value'),
            'checked'  => $input?->hasAttribute('checked'),
            'disabled' => $input?->hasAttribute('disabled'),
            'text'     => trim(preg_replace('/\s+/', ' ', (string) $div->getElementsByTagName('label')->item(0)?->textContent)),
            'plugin'   => $small?->textContent,
            'off'      => str_contains($div->getAttribute('class'), 'is-off'),
        );
    }

    return $out;
};
$xpath   = static fn (string $html, string $q): int => test_html_xpath($html)->query($q)->length;
$badges  = static function (string $html): array {
    $out = array();
    foreach (test_html_xpath($html)->query('//div[contains(@class,"user-editor-status")]//span[@class="osc-role-badge"]') as $b) {
        $out[] = $b->textContent;
    }

    return $out;
};
$help    = static function (string $html): string {
    $n = test_html_xpath($html)->query('//input[@name="roles_shown"]/parent::*/div[@class="help-box"]')->item(0);

    return $n === null ? '' : trim($n->textContent);
};
$ok = static fn (array $r): bool => $r['messages'] !== array() && str_starts_with($r['messages'][0], 'ok:');

$ann = seed_user($admin, 'ann', 'ann@example.test');

harness_section('the form');
$html = $edit($ann);
pin('a box per registered role, none ticked, with the plugin name', array(
    array('name' => 'roles[]', 'value' => 'teacher', 'checked' => false, 'disabled' => false, 'text' => 'Teacher LMS', 'plugin' => 'LMS', 'off' => false),
    array('name' => 'roles[]', 'value' => 'employer', 'checked' => false, 'disabled' => false, 'text' => 'Employer Jobs', 'plugin' => 'Jobs', 'off' => false),
), $boxes($html));
pin('the marker is posted with them', 1, $xpath($html, '//form[@id="register"]//input[@type="hidden"][@name="roles_shown"][@value="1"]'));
pin('no role held: the help line says what a role is', 'A role gives this user extra things to do, such as posting courses.', $help($html));
pin('and the Status row has no badge', array(), $badges($html));
check('the section sits between Actions and Profile', (function () use ($html): bool {
    $a = strpos($html, 'user-editor-actions');
    $r = strpos($html, 'name="roles_shown"');
    $p = strpos($html, 'id="s_name"');

    return $a !== false && $r !== false && $p !== false && $a < $r && $r < $p;
})());

$store->put($ann, 'teacher', 'held', null, $now);
$html = $edit($ann);
pin('a held role is ticked', array(true, false), array_column($boxes($html), 'checked'));
pin('any held: the help line says how to take one', 'Untick to take a role away. It works on their next page load.', $help($html));
pin('and the Status row shows its badge', array('Teacher'), $badges($html));
$store->remove($ann, 'teacher');

$html = $edit(0);
pin('the create form has no Roles section', array(0, array()), array($xpath($html, '//input[@name="roles_shown"]'), $boxes($html)));

$html = $edit($ann, 'off');
pin('no role registered and no rows: no Roles section', array(0, array()), array($xpath($html, '//input[@name="roles_shown"]'), $boxes($html)));

harness_section('saving');
$r = $save($ann, array('roles_shown' => '1', 'roles' => array('teacher')));
pin('ticking teacher gives it', array('teacher' => 'held'), $rows($ann));
check('and the save is a success', $ok($r), json_encode($r['messages']));
$save($ann, array('roles_shown' => '1'));
pin('saving with it unticked takes it', array(), $rows($ann));
$save($ann, array('roles_shown' => '1', 'roles' => array('teacher', 'employer')));
pin('two ticked gives both', array('employer' => 'held', 'teacher' => 'held'), $rows($ann));

$save($ann, array('s_name' => 'Ann Old Form'));
pin('a post with no roles_shown changes no role', array('employer' => 'held', 'teacher' => 'held'), $rows($ann));
pin('...and still saves the profile', 'Ann Old Form', $admin->query("SELECT s_name FROM {$p}t_user WHERE pk_i_id = $ann")->fetch_row()[0]);

$r = $save($ann, array('roles_shown' => '1'), false);
pin('a post with no CSRF token changes nothing', array('employer' => 'held', 'teacher' => 'held'), $rows($ann));
check('...and is refused', $r['messages'] !== array() && str_starts_with($r['messages'][0], 'error:'), json_encode($r['messages']));
$r = $save($ann, array('roles_shown' => '1', 'CSRFName' => 'bogus', 'CSRFToken' => 'bogus'));
pin('a post with a bad CSRF token changes nothing', array('employer' => 'held', 'teacher' => 'held'), $rows($ann));

harness_section('a failed profile save');
seed_user($admin, 'tia', 'taken@example.test');
$r = $save($ann, array('roles_shown' => '1', 's_email' => 'taken@example.test'));
pin('an e-mail another user has takes nothing', array('employer' => 'held', 'teacher' => 'held'), $rows($ann));
check('...and the error is shown', $r['messages'] !== array() && str_starts_with($r['messages'][0], 'error:'), json_encode($r['messages']));
$bea = seed_user($admin, 'bea', 'bea@example.test');
$save($bea, array('roles_shown' => '1', 'roles' => array('teacher'), 's_email' => 'taken@example.test'));
pin('...and gives nothing', array(), $rows($bea));

harness_section('bad input');
foreach (array(
    'an id nobody registered' => array('bogus'),
    'an array value'          => array(array('teacher')),
    'a 5000-character value'  => array(str_repeat('t', 5000)),
) as $label => $roles) {
    $r = $save($bea, array('roles_shown' => '1', 'roles' => $roles));
    pin($label . ': nothing written', array(), $rows($bea));
    check($label . ': no error page', $ok($r) && count($r['messages']) === 1, json_encode($r['messages']));
}
$r = $save($bea, array('roles_shown' => '1', 'roles' => 'teacher'));
pin('roles as a plain string: nothing written', array(), $rows($bea));

harness_section('an asked row');
$cid = seed_user($admin, 'cid', 'cid@example.test');
$store->put($cid, 'teacher', 'asked', 'please', $now);
$html = $edit($cid);
pin('it is unticked on load', array(false, false), array_column($boxes($html), 'checked'));
pin('and has no badge', array(), $badges($html));
$save($cid, array('roles_shown' => '1'));
pin('saving it unticked keeps it asked', array('teacher' => 'asked'), $rows($cid));
$save($cid, array('roles_shown' => '1', 'roles' => array('teacher')));
pin('ticking it makes it held', array('teacher' => 'held'), $rows($cid));

harness_section('a role whose plugin is off');
$dot = seed_user($admin, 'dot', 'dot@example.test');
$store->put($dot, 'teacher', 'held', null, $now);
$store->put($dot, 'tutor', 'held', null, $now);
$html = $edit($dot);
pin('the unregistered row shows ticked, with its id and the tag', array(
    'name' => 'roles[]', 'value' => 'tutor', 'checked' => true, 'disabled' => false, 'text' => 'tutor plugin is off', 'plugin' => null, 'off' => true,
), $boxes($html)[2] ?? null);
pin('with its own help line', 1, $xpath($html, '//div[contains(@class,"is-off")]/div[@class="help-box"][normalize-space()="Kept for when the plugin is turned on again. It gives nothing while the plugin is off. Untick to remove it."]'));
pin('no badge for it', array('Teacher'), $badges($html));
$save($dot, array('roles_shown' => '1', 'roles' => array('teacher', 'tutor')));
pin('saving the form with it ticked keeps the row', array('teacher' => 'held', 'tutor' => 'held'), $rows($dot));

role_kit_unload();
$html = $edit($dot, 'off');
pin('with no plugin on, held rows still show the section, all off', array(true, true), array_column($boxes($html), 'off'));
$save($dot, array('roles_shown' => '1', 'roles' => array('teacher')));
pin('...and unticking one takes it', array('teacher' => 'held'), $rows($dot));
role_kit_load();

harness_section('escaping');
$store->put($dot, 'evil', 'held', null, $now);
$html = $edit($dot, 'evil');
check('the label and plugin name print escaped', str_contains($html, '&lt;script&gt;x&lt;/script&gt;') && str_contains($html, '&lt;b&gt;P&lt;/b&gt;')
    && !str_contains($html, '<script>x</script>') && !str_contains($html, '<b>P</b>'), json_encode($boxes($html)));
$store->remove($dot, 'evil');

harness_section('a moderator');
$eve = seed_user($admin, 'eve', 'eve@example.test');
$store->put($eve, 'teacher', 'held', null, $now);
$open = static fn (array $pages): array => array_merge($pages, array('users'));
osc_add_filter('moderator_access', $open);
test_sign_in_admin($mod, true);
$html = $edit($eve, 'on', $mod);
check('the moderator can open the editor', $xpath($html, '//form[@id="register"]') === 1, substr($html, 0, 300));
pin('but sees no Roles section', array(0, array()), array($xpath($html, '//input[@name="roles_shown"]'), $boxes($html)));
pin('the badges still show', array('Teacher'), $badges($html));
$r = $save($eve, array('roles_shown' => '1', 'roles' => array('employer'), 's_name' => 'Eve Edited'));
pin('a hand-made post changes no role', array('teacher' => 'held'), $rows($eve));
pin('and skips the roles quietly: one success message', array('ok:The user has been updated'), $r['messages']);
pin('the profile fields still save', 'Eve Edited', $admin->query("SELECT s_name FROM {$p}t_user WHERE pk_i_id = $eve")->fetch_row()[0]);
osc_remove_filter('moderator_access', $open);
test_sign_in_admin($boss);

exit(harness_result());
