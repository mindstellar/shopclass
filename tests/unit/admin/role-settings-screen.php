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
 * The Roles block on Users > Settings: a row per registered role, the stored mode, who holds
 * it, and a save that keeps only registered roles and the three modes.
 *
 * Usage:  php tests/unit/admin/role-settings-screen.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';
require_once __DIR__ . '/../../lib/page-in-chrome.php';
require_once __DIR__ . '/../../lib/settings-kit.php';
require_once __DIR__ . '/../../lib/role-kit.php';

use mindstellar\container\Container;
use mindstellar\user\role\UserRoleStore;

$admin = scratchdb_session('osc_unit_role_settings_screen');

seed_locale($admin, 'en_US', 'English');
foreach (array(array('language', 'en_US'), array('admin_language', 'en_US'), array('version', OSCLASS_VERSION), array('admin_theme', 'modern')) as $p) {
    $admin->query('REPLACE INTO ' . DB_TABLE_PREFIX . "t_preference (s_section, s_name, s_value, e_type) VALUES ('osclass', '" . $p[0] . "', '" . $p[1] . "', 'STRING')");
}
osc_reset_preferences();
$adminId = seed_admin($admin);
$modId   = seed_admin($admin, 'mod', array('b_moderator' => 1));
test_sign_in_admin($adminId);

$users = array();
for ($i = 1; $i <= 4; $i++) {
    $users[] = seed_user($admin, 'role' . $i, 'role' . $i . '@example.test');
}

function rs_drive(string $action, array $fields = array()): array
{
    $run = test_admin_request(static fn () => (new CAdminUsers())->doModel(), 'users', $action, $fields);

    return array('flashes' => $run['messages'], 'drawn' => $run['html']);
}

function rs_modes(): array
{
    return settings_stored('user_roles');
}

harness_section('no role registered');
role_kit_unload();
$html = rs_drive('settings')['drawn'];
check('the quiet line shows', str_contains($html, 'No plugin has added a role yet.'));
check('no mode select', !str_contains($html, 'name="role_mode['));
$run = rs_drive('settings_post', array('enabled_users' => '1', 'role_mode' => array('teacher' => 'ask')));
check('saving still works', in_array('ok:User settings have been updated', $run['flashes'], true), implode('|', $run['flashes']));
pin('nothing is stored for a role nobody registered', array(), rs_modes());

harness_section('two roles');
role_kit_load();
$store = Container::root()->get(UserRoleStore::class);
foreach (array($users[0], $users[1], $users[2]) as $uid) {
    $store->put($uid, 'teacher', 'held', null, '2026-12-01 10:00:00');
}
$store->put($users[3], 'teacher', 'asked', null, '2026-12-01 10:00:00');
$html = rs_drive('settings')['drawn'];
check('Teacher row with its plugin', str_contains($html, 'Teacher<small>From LMS</small>'));
check('Employer row with its plugin', str_contains($html, 'Employer<small>From Jobs</small>'));
check('the mode defaults to the admin', (bool) preg_match('/name="role_mode\[teacher\]".*?<option value="admin" selected>/s', $html));
check('only held rows are counted', str_contains($html, '>3 users hold it</a>'));
check('the count links to the user list', str_contains($html, 'href="' . osc_admin_base_url(true) . '?page=users&amp;role=teacher"'));
check('no holder reads as a sentence', str_contains($html, 'No user holds it yet'));
check('the three help lines are printed', substr_count($html, 'osc-role-help') >= 6);

pin('the counts', array('teacher' => 3), $store->counts());
check('the counts are one statement', harness_query_count(static fn () => $store->counts()) === 1);

harness_section('saving');
$base = array('enabled_users' => '1', 'username_blacklist' => 'root,admin');
$run  = rs_drive('settings_post', $base + array('role_mode' => array('teacher' => 'ask', 'employer' => 'open')));
check('saved', in_array('ok:User settings have been updated', $run['flashes'], true), implode('|', $run['flashes']));
pin('both modes are stored', array('mode_employer' => 'open', 'mode_teacher' => 'ask'), rs_modes());
$html = rs_drive('settings')['drawn'];
check('the select shows the stored mode', (bool) preg_match('/name="role_mode\[teacher\]".*?<option value="ask" selected>/s', $html));
check('the other settings were saved as posted', settings_stored('osclass')['username_blacklist'] === 'root,admin');

rs_drive('settings_post', $base + array('role_mode' => array('teacher' => 'root', 'employer' => 'admin', 'ghost' => 'ask')));
pin('a bad value and an unknown id are not stored', array('mode_employer' => 'admin', 'mode_teacher' => 'ask'), rs_modes());

harness_section('a moderator');
test_sign_in_admin($modId, true);
rs_drive('settings_post', $base + array('role_mode' => array('teacher' => 'open')));
pin('a moderator changes nothing', array('mode_employer' => 'admin', 'mode_teacher' => 'ask'), rs_modes());
test_sign_in_admin($adminId);

harness_section('markup in a label');
osc_add_hook('register_user_roles', static function (): void {
    osc_register_user_role('evil', array('label' => fn () => '<b>Bad</b>', 'plugin' => '<i>X</i>'));
});
role_kit_reset();
$html = rs_drive('settings')['drawn'];
check('the label is escaped', str_contains($html, '&lt;b&gt;Bad&lt;/b&gt;') && !str_contains($html, '<b>Bad</b>'));
check('the plugin name is escaped', !str_contains($html, '<i>X</i>'));

exit(harness_result());
