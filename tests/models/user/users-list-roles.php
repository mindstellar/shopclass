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
 * The admin Users list with roles: the Role filter, "No role", the badges, and what the page costs.
 *
 * Usage:  php tests/models/user/users-list-roles.php      (standalone, own scratch database)
 *         php tests/run-models.php users-list-roles       (as part of the suite)
 */

defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/role-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\user\role\UserRoles;
use mindstellar\user\role\UserRoleStore;

$admin = api_admin_boot('osc_models_roles_t6');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
foreach (array('enabled_users' => '1', 'version' => OSCLASS_VERSION, 'admin_theme' => 'modern') as $k => $v) {
    Preference::getInstance()->replace($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
require_once __DIR__ . '/../../lib/admin-shell.php';
test_sign_in_admin(api_admin_seed_admin($admin, 'boss'));

$store = new UserRoleStore();
$now   = '2026-12-01 10:00:00';
$ids   = array();
for ($i = 1; $i <= 30; $i++) {
    $ids[$i] = seed_user($admin, 'u' . $i, 'u' . $i . '@example.test');
}
// Users 1-5 are teachers, 1 and 2 are also employers, 6 asked for teacher.
foreach (range(1, 5) as $i) {
    $store->put($ids[$i], 'teacher', 'held', null, $now);
}
$store->put($ids[1], 'employer', 'held', null, $now);
$store->put($ids[2], 'employer', 'held', null, $now);
$store->put($ids[6], 'teacher', 'asked', 'please', $now);

/** The usernames the list shows for one request, sorted, and the filtered total. */
$list = static function (array $query) use ($ids): array {
    $query += array('iDisplayLength' => '100');
    $_GET     = $query + array('page' => 'users');
    $_REQUEST = $_GET;
    Params::init();
    $table = new UsersDataTable();
    $table->table($query);
    $names = array_map(static fn (array $r): string => (string) $r['s_username'], $table->rawRows());
    sort($names, SORT_NATURAL);

    return array($names, (int) $table->getData()['iTotalDisplayRecords'], $table);
};
$users = static fn (int ...$n): array => array_map(static fn (int $i): string => 'u' . $i, $n);

/** The whole page for one request. */
$page = static function (array $query): string {
    $_SERVER['QUERY_STRING'] = http_build_query(array('page' => 'users') + $query);

    return test_admin_request(static fn () => (new class () extends CAdminUsers {
        use StopsAtRedirect;
    })->doModel(), 'users', '', array(), $query)['html'];
};

role_kit_load();

harness_section('the filter');
[$names, $total] = $list(array('role' => 'teacher'));
pin('role=teacher lists the five holders', $users(1, 2, 3, 4, 5), $names);
pin('and counts five', 5, $total);
[$names, $total] = $list(array('role' => 'employer'));
pin('role=employer lists the two', $users(1, 2), $names);
pin('and counts two', 2, $total);
[$names, $total, $table] = $list(array('role' => 'none'));
pin('role=none lists users with no held role, the asked one included', $users(...range(6, 30)), $names);
pin('and counts 25', 25, $total);
check('role=none counts as a filter', $table->withFilters());
$select = test_html_xpath($page(['role' => 'none']));
pin('older links still select No role', 'No role', trim((string) $select->evaluate('string(//select[@id="fRole"]/option[@selected])')));
foreach (array('role=bogus' => array('role' => 'bogus'), 'role[]=x' => array('role' => array('x')), 'role=' => array('role' => '')) as $label => $q) {
    [$names, $total, $table] = $list($q);
    pin($label . ' is ignored and lists everyone', 30, count($names));
    check($label . ' is not a filter', !$table->withFilters());
}
[$names, $total] = $list(array('role' => 'teacher', 'user' => 'u1'));
pin('it combines with the search box', $users(1), array_values(array_intersect($names, array('u1'))));
[$names] = $list(array('role' => 'teacher', 'sort' => 'email', 'direction' => 'asc', 'iDisplayLength' => '2', 'iPage' => '2'));
pin('page 2 of the filter holds the rest', 2, count($names));

harness_section('the value is bound');
$found = User::getInstance()->search(0, 100, 'pk_i_id', 'ASC', array('role' => "' OR 1=1 -- "));
pin('a role value carrying SQL matches nobody', 0, count($found['users']));
$found = User::getInstance()->search(0, 100, 'pk_i_id', 'ASC', array('role' => "x' OR '1'='1"));
pin('a balanced injection matches nobody either', 0, count($found['users']));
$found = User::getInstance()->search(0, 100, 'pk_i_id', 'ASC', array('role_none' => array("x') OR 1=1 -- ")));
pin('a role_none list carrying SQL matches everyone, since nobody holds that id', 30, count($found['users']));
[$names] = $list(array('role' => "' OR 1=1 --"));
pin('the same value in the address is ignored without an error', 30, count($names));

harness_section('badges');
$html = $page(array('iDisplayLength' => '100'));
$row = static function (string $html, string $email): string {
    preg_match('~' . preg_quote($email, '~') . '</a>(<span class="osc-role-badges">.*?</span></span>)?~s', $html, $m);

    return $m[1] ?? '';
};
pin('u1 shows Teacher and Employer', 2, substr_count($row($html, 'u1@example.test'), 'osc-role-badge"'));
check('u1 lists Teacher before Employer, as the roles are registered', strpos($row($html, 'u1@example.test'), 'Teacher') < strpos($row($html, 'u1@example.test'), 'Employer'));
pin('u3 shows one badge', 1, substr_count($row($html, 'u3@example.test'), 'osc-role-badge"'));
pin('the user who only asked shows none', '', $row($html, 'u6@example.test'));
pin('a user with no role shows none', '', $row($html, 'u7@example.test'));

harness_section('the page');
$html = $page(array('role' => 'teacher', 'sort' => 'email', 'direction' => 'asc', 'iDisplayLength' => '2'));
check('the select has Any role, both roles and No role', str_contains($html, '<option value="">Any role</option>')
    && str_contains($html, 'value="teacher"') && str_contains($html, 'value="employer"') && str_contains($html, 'value="-"'));
check('teacher is the selected option', (bool) preg_match('~<option value="teacher"\s+selected~', $html));
check('the page 2 link keeps role and sort', (bool) preg_match('~href="[^"]*role=teacher[^"]*iPage=2|href="[^"]*iPage=2[^"]*role=teacher~', $html));
check('the per-page form keeps the role', str_contains($html, '<input type="hidden" name="role" value="teacher"/>'));
check('Reset filters is shown and leaves the role out', (bool) preg_match('~osc-filter-reset"\s+href="[^"]*page=users"~', $html));
$html = $page(array());
check('with no filter there is no Reset', !str_contains($html, 'osc-filter-reset'));

harness_section('a plugin role named none');
$none = static fn () => osc_register_user_role('none', ['label' => 'Plugin role']);
osc_add_hook(UserRoles::HOOK, $none);
role_kit_reset();
$store->put($ids[7], 'none', 'held', null, $now);
$html = $page(['role' => 'none']);
$select = test_html_xpath($html);
pin('the plugin role is selected', 'Plugin role', trim((string) $select->evaluate('string(//select[@id="fRole"]/option[@value="none"][@selected])')));
pin('the no-role filter remains available', 'No role', trim((string) $select->evaluate('string(//select[@id="fRole"]/option[@value="-"])')));
pin('the plugin role finds its holder', $users(7), $list(['role' => 'none'])[0]);
pin('the no-role filter excludes the holder', $users(6, ...range(8, 30)), $list(['role' => '-'])[0]);
osc_remove_hook(UserRoles::HOOK, $none);
role_kit_reset();

harness_section('person or company');
$admin->query("UPDATE {$p}t_user SET b_company = 1 WHERE pk_i_id IN ({$ids[7]}, {$ids[8]})");
pin('b_company=1 lists only companies', array($users(7, 8), 2), array_slice($list(array('b_company' => '1')), 0, 2));
pin('b_company=0 lists only people', 28, $list(array('b_company' => '0'))[1]);
pin('b_company=x is ignored', 30, $list(array('b_company' => 'x'))[1]);
pin('b_company as an array is ignored', 30, $list(array('b_company' => array('1')))[1]);
check('b_company counts as a filter', $list(array('b_company' => '1'))[2]->withFilters());
check('it combines with a role', $list(array('b_company' => '1', 'role' => 'teacher'))[0] === array());

harness_section('cost');
$cost = static function (int $rows): int {
    return harness_query_count(static function () use ($rows): void {
        $_GET = $_REQUEST = array('page' => 'users', 'iDisplayLength' => (string) $rows);
        Params::init();
        $t = new UsersDataTable();
        $t->table($_GET);
    });
};
$five       = $cost(5);
$twentyFive = $cost(25);
pin('five rows and twenty-five rows run the same number of statements', $five, $twentyFive);
role_kit_unload();
$bare = $cost(25);
pin('one statement more than the same page with no role registered', $bare + 1, $twentyFive);

harness_section('no role registered');
$html = $page(array('role' => 'teacher'));
check('there is no Role select', !str_contains($html, 'id="fRole"'));
check('there are no badges', !str_contains($html, 'osc-role-badge'));
[$names] = $list(array('role' => 'teacher'));
pin('the filter is ignored and everyone shows', 30, count($names));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
