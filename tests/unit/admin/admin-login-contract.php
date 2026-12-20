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
 * The admin sign-in screens come from the site's admin theme login set: hooks fire once in order,
 * the logo filters reach the page, and a bad reset link shows no form.
 *
 * Usage: php tests/unit/admin/admin-login-contract.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/temp-dir.php';

use mindstellar\admin\LoginParts;
use mindstellar\auth\AdminPassword;

$db = api_admin_boot('osc_admin_login_contract');
seed_locale($db);
foreach (['language' => 'en_US', 'osclass_installed' => '1', 'version' => OSCLASS_VERSION, 'admin_theme' => 'modern'] as $k => $v) {
    osc_set_preference($k, $v);
}
$adminId = seed_admin($db, 'boss');

$fixture = 'zz-login-contract-' . substr(md5((string) getmypid()), 0, 8);
$real    = realpath(osc_admin_base_path() . 'themes') . '/';
register_shutdown_function(static fn () => test_remove_dir($real . $fixture));
mkdir($real . $fixture . '/login', 0777, true);
foreach ([LoginParts::SIGN_IN, LoginParts::FORGOT, LoginParts::NEW_PASSWORD, LoginParts::TWO_FACTOR] as $file) {
    file_put_contents($real . $fixture . '/' . $file, 'FIXTURE-FORM');
}
file_put_contents($real . $fixture . '/' . LoginParts::FRAME, '<?php echo "FIXTURE-FRAME:" . $login["screen"]; require $login["form"];');

$seen  = [];
$hooks = ['init_admin_login', 'before_admin_html', 'admin_login_header', 'login_admin_form', 'admin_login_form', 'admin_forgot_password_form', 'admin_forgot_form', 'admin_login_footer', 'after_admin_html'];
foreach ($hooks as $hook) {
    osc_add_hook($hook, static function () use ($hook, &$seen): void {
        $seen[] = $hook;
    });
}

/**
 * One GET of the login page.
 *
 * @param array<string,mixed> $query
 *
 * @return array{html:string, redirect:string, messages:list<string>}
 */
function login_get(array $query): array
{
    $_GET     = ['page' => 'login'] + $query;
    $_POST    = [];
    $_REQUEST = $_GET;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    Params::init();

    return test_request(static fn () => (new CAdminLogin())->doModel());
}

harness_section('the hooks, each once and in order');
$screens = [
    'sign-in'      => [[], ['login_admin_form', 'admin_login_form'], 'id="loginform"'],
    'forgot'       => [['action' => 'recover'], ['admin_forgot_password_form'], 'id="recoverform"'],
    'new-password' => [['action' => 'forgot', 'adminId' => $adminId, 'code' => AdminPassword::issueReset($adminId)], ['admin_forgot_form'], 'id="new_password"'],
];
foreach ($screens as $screen => [$query, $formHooks, $marker]) {
    $seen = [];
    $page = login_get($query);
    check("$screen renders its Modern form", str_contains($page['html'], $marker) && $page['redirect'] === '', $page['redirect']);
    pin("$screen hook order", array_merge(['init_admin_login', 'before_admin_html', 'admin_login_header'], $formHooks, ['admin_login_footer', 'after_admin_html']), $seen);
}

harness_section('the new-password form carries the checked link');
$code = AdminPassword::issueReset($adminId);
$html = login_get(['action' => 'forgot', 'adminId' => (string) $adminId, 'code' => $code])['html'];
check('hidden adminId and code', str_contains($html, 'name="adminId" value="' . $adminId . '"') && str_contains($html, 'name="code" value="' . osc_esc_html($code) . '"'));

harness_section('the logo filters');
$title = static fn (): string => 'Acme <Admin>';
$image = static fn (): string => 'https://cdn.example.test/logo.png?a=1&b=2';
osc_add_filter('login_admin_title', $title);
osc_add_filter('login_admin_image', $image);
$html = login_get([])['html'];
osc_remove_filter('login_admin_title', $title);
osc_remove_filter('login_admin_image', $image);
check('the title filter is used and escaped', str_contains($html, 'alt="Acme &lt;Admin&gt;"') && !str_contains($html, 'Acme <Admin>'));
check('the image filter is used', str_contains($html, 'src="https://cdn.example.test/logo.png?a=1&amp;b=2"'));
pin('the View keeps the filtered title', 'Acme <Admin>', View::getInstance()->_get('login_admin_title'));

harness_section('which theme');
osc_set_preference('admin_theme', $fixture);
AdminThemes::getInstance()->setCurrentTheme('modern');
pin('the site default serves its own frame, not the current theme', 'FIXTURE-FRAME:sign-inFIXTURE-FORM', login_get([])['html']);
pin('the forgot screen too', 'FIXTURE-FRAME:forgotFIXTURE-FORM', login_get(['action' => 'recover'])['html']);
osc_set_preference('admin_theme', 'zz-no-such-theme');
AdminThemes::getInstance()->setCurrentTheme('zz-no-such-theme');
$html = login_get([])['html'];
check('an unknown theme serves Modern', str_contains($html, 'id="loginform"') && str_contains($html, 'themes/modern/css/login.css'));
osc_set_preference('admin_theme', 'modern');
AdminThemes::getInstance()->setCurrentTheme('modern');

harness_section('a bad reset link');
$seen = [];
$page = login_get(['action' => 'forgot', 'adminId' => $adminId, 'code' => 'not-the-code']);
pin('redirects to the login page with the flash', [osc_admin_base_url(true) . '?page=login', ['error:' . _m('Sorry, the link is not valid')]], [$page['redirect'], $page['messages']]);
check('no form is printed', !str_contains($page['html'], 'new_password') && !in_array('before_admin_html', $seen, true));

exit(harness_result());
