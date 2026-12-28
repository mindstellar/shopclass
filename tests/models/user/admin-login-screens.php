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
 * The admin sign-in screens over real HTTP, with the site's admin theme set to a fixture that
 * has its own login set. Every flow (sign in, wrong password, lockout, two-step, reset link,
 * logout, demo, a captcha plugin) must work and show the fixture's screens.
 * Usage: php tests/models/user/admin-login-screens.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/temp-dir.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

test_note_mode();

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\admin\LoginParts;
use mindstellar\database\Connection;
use mindstellar\security\AdminTwoFactor;
use mindstellar\security\Totp;

$db = api_admin_boot('osc_models_admin_login_screens');
$p  = DB_TABLE_PREFIX;

harness_section('an installed site with a fixture admin theme');
seed_locale($db, 'en_US', 'English (US)');
Connection::getInstance()->executeScript(scratchdb_install_sql());
osc_set_preference('osclass_installed', '1');
osc_set_preference('csrf_secret', OSC_CSRF_SECRET);
$ledger = \mindstellar\migration\MigrationRunner::forCore();
$ledger->ensureLedger();
$ledger->baseline();

$plainId  = api_admin_seed_admin($db, 'plain');
$twoId    = api_admin_seed_admin($db, 'twofa');
$livePass = password_hash('secret-pass', PASSWORD_BCRYPT, ['cost' => 12]);
// At the site's own cost, so signing in does not rehash it and change what the code step is bound to.
$db->query("UPDATE {$p}t_admin SET s_password = '$livePass'");
$secret = Totp::newSecret();
$codes  = AdminTwoFactor::enable($twoId, $secret, Totp::code($secret));
check('an admin with two-step sign-in on', is_array($codes) && count($codes) === 8);
// A per-admin choice that must not reach the login screens.
osc_set_preference((string) $plainId, 'admin_theme', 'dark');

$dir = sys_get_temp_dir() . '/osc-admin-screens-' . getmypid() . '/';
@mkdir($dir . 'plugins/login-probe', 0700, true);
$theme   = 'zz-login-http-' . substr(md5((string) getmypid()), 0, 8);
$themeAt = realpath(osc_admin_base_path() . 'themes/') . '/' . $theme;
$servers = [];
register_shutdown_function(static function () use (&$servers, $dir, $themeAt): void {
    foreach ($servers as $server) {
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
        }
    }
    test_remove_dir($themeAt);
    test_remove_dir($dir);
});

// The fixture frame keeps the frame's slots in order and marks itself; each form wraps Modern's.
@mkdir($themeAt . '/login', 0700, true);
file_put_contents($themeAt . '/' . LoginParts::FRAME, '<?php ?><!DOCTYPE html>
<html><head><?php osc_run_hook("admin_login_header"); ?>
<link rel="stylesheet" href="<?php echo osc_esc_html($login["theme_url"] . "css/login.css"); ?>"></head>
<body data-login-theme="fixture" data-screen="<?php echo osc_esc_html($login["screen"]); ?>">
<?php osc_show_flash_message("admin"); ?>
<?php require $login["form"]; ?>
<?php osc_run_hook("admin_login_footer"); ?>
</body></html>
');
$modern = osc_admin_base_path() . 'themes/modern/';
foreach ([LoginParts::SIGN_IN, LoginParts::FORGOT, LoginParts::NEW_PASSWORD, LoginParts::TWO_FACTOR] as $file) {
    file_put_contents($themeAt . '/' . $file, '<div data-form-theme="fixture"><?php require ' . var_export($modern . $file, true) . '; ?></div>');
}
osc_set_preference('admin_theme', $theme);

// A plugin: a captcha that prints in the sign-in form, a mail catcher for the reset link, and a
// per-admin theme choice (the probe cookie switches the admin to Modern, as a per-admin layout would).
$mailed = $dir . 'mailed-link.txt';
file_put_contents($dir . 'plugins/login-probe/index.php', '<?php
osc_add_hook("admin_login_form", static function () { echo "<div class=\"probe-captcha\"></div>"; });
osc_add_hook("hook_email_user_forgot_password", static function ($admin, $url) { file_put_contents(LOGIN_PROBE_MAIL, $url); }, 1);
if (!empty($_COOKIE["probe_admin_theme"])) {
    AdminThemes::getInstance()->setCurrentTheme("modern");
}
');
osc_set_preference('active_plugins', serialize(['login-probe/index.php']));
$clearTries = static function () use ($db, $p): void {
    $db->query("TRUNCATE TABLE {$p}t_rate_counter");
};

$root = rtrim(ABS_PATH, '/');
/** Serve the site on a free port; returns its base URL, or '' when it did not start. */
$serve = static function (string $defines = '') use (&$servers, $dir, $root, $p, $mailed): string {
    $port  = 0;
    $probe = @stream_socket_server('tcp://127.0.0.1:0');
    if ($probe !== false) {
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
    }
    $router = $dir . 'router' . md5($defines) . '.php';
    file_put_contents($router, '<?php
define("ABS_PATH", ' . var_export(ABS_PATH, true) . ');
define("UPLOADS_PATH", ' . var_export(UPLOADS_PATH, true) . ');
define("PLUGINS_PATH", ' . var_export($dir . 'plugins/', true) . ');
define("LOGIN_PROBE_MAIL", ' . var_export($mailed, true) . ');
' . $defines . '
$path = (string) parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if ($path === "/oc-admin/" || $path === "/oc-admin/index.php") {
    $_SERVER["SCRIPT_NAME"] = $_SERVER["PHP_SELF"] = "/oc-admin/index.php";
    $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/oc-admin/index.php', true) . ';
    chdir(' . var_export($root . '/oc-admin', true) . ');
    require ' . var_export($root . '/oc-admin/index.php', true) . ';
    return true;
}
$_SERVER["SCRIPT_NAME"] = $_SERVER["PHP_SELF"] = "/index.php";
$_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/index.php', true) . ';
chdir(' . var_export($root, true) . ');
require ' . var_export($root . '/index.php', true) . ';
');
    $base      = 'http://127.0.0.1:' . $port;
    $servers[] = proc_open(
        [PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=' . E_ALL, '-d', 'opcache.jit=disable', '-d', 'sendmail_path=/bin/true', '-S', '127.0.0.1:' . $port, '-t', $root, $router],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir . 'server.log', 'a'], 2 => ['file', $dir . 'server.log', 'a']],
        $pipes,
        $root,
        [
            'PATH'                   => (string) getenv('PATH'),
            'OSC_IGNORE_CONFIG_FILE' => '1',
            'DB_HOST'                => DB_HOST,
            'DB_PORT'                => (string) ini_get('mysqli.default_port'),
            'DB_NAME'                => DB_NAME,
            'DB_USER'                => DB_USER,
            'DB_PASSWORD'            => DB_PASSWORD,
            'DB_TABLE_PREFIX'        => $p,
            'WEB_PATH'               => $base . '/',
            'REL_WEB_URL'            => '/',
        ]
    );
    for ($i = 0; $i < 100 && $port > 0; $i++) {
        usleep(30000);
        $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($sock !== false) {
            fclose($sock);

            return $base;
        }
    }

    return '';
};
$base = $serve();
if ($base === '') {
    echo "SKIP  the local server did not start\n";
    harness_section('skipped');
    check('skipped: the local server did not start', true);
    exit(harness_result());
}

/**
 * One request: [status, Location, cookies set (name => raw value, '' when deleted), body].
 *
 * @param array<string,string> $cookies sent as the Cookie header
 * @param array<string,string> $post    form fields; a GET when empty
 */
$call = static function (string $url, array $cookies = [], array $post = []) use ($base): array {
    $ch      = curl_init(str_starts_with($url, 'http') ? $url : $base . $url);
    $headers = $cookies === [] ? [] : ['Cookie: ' . implode('; ', array_map(static fn ($k, $v) => $k . '=' . $v, array_keys($cookies), $cookies))];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 15,
    ] + ($post === [] ? [] : [CURLOPT_POSTFIELDS => http_build_query($post)]));
    $raw  = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $location = '';
    $set      = [];
    foreach (explode("\r\n", substr($raw, 0, $size)) as $line) {
        if (stripos($line, 'Location:') === 0) {
            $location = trim(substr($line, 9));
        } elseif (stripos($line, 'Set-Cookie:') === 0) {
            $value = trim(substr($line, 11));
            $name  = (string) strtok($value, '=');
            $v     = (string) strtok(substr($value, strlen($name) + 1), ';');
            if ($v !== '' && $v !== 'deleted' && stripos($value, 'Max-Age=0') === false) {
                $set[$name] = $v;
            } elseif (!isset($set[$name])) {
                $set[$name] = '';
            }
        }
    }

    return [$code, $location, $set, substr($raw, $size)];
};
/** The cookies a browser keeps after a response. */
$keep = static function (array $jar, array $set): array {
    foreach ($set as $name => $value) {
        if ($value === '') {
            unset($jar[$name]);
        } else {
            $jar[$name] = $value;
        }
    }

    return $jar;
};
/** The CSRF fields of the first form on a page. */
$csrfOf = static function (string $body): array {
    $csrf = [];
    foreach (['CSRFName', 'CSRFToken'] as $field) {
        if (preg_match('/name=[\'"]' . $field . '[\'"] value=[\'"]([^\'"]*)/', $body, $m) === 1) {
            $csrf[$field] = html_entity_decode($m[1]);
        }
    }

    return $csrf;
};
$fixture = static fn (string $body, string $screen): bool => str_contains($body, 'data-login-theme="fixture" data-screen="' . $screen . '"')
    && str_contains($body, '<div data-form-theme="fixture">')
    && str_contains($body, 'themes/' . $theme . '/css/login.css');
/** The part of a page inside the form with this id. */
$formOf = static fn (string $body, string $id): string => preg_match('~<form[^>]*id="' . $id . '".*?</form>~s', $body, $m) === 1 ? $m[0] : '';

[$code, , , $body] = $call('/oc-admin/index.php?page=login');
check('the sign-in screen comes from the site\'s admin theme', $code === 200 && $fixture($body, 'sign-in'), $code . ' ' . substr($body, 0, 300));
$csrf = $csrfOf($body);
check('...and carries a CSRF token', count($csrf) === 2);
$signIn = static function (string $user, string $password, array $cookies = []) use ($call, $csrf): array {
    return $call('/oc-admin/index.php', $cookies, ['page' => 'login', 'action' => 'login_post', 'user' => $user, 'password' => $password, 'locale' => 'en_US'] + $csrf);
};

harness_section('a captcha plugin');

$form = $formOf($body, 'loginform');
pin('its widget prints once, inside the sign-in form', [1, 1], [substr_count($body, 'probe-captcha'), substr_count($form, 'probe-captcha')]);
check('...after the remember box and before the button', preg_match('~id="remember".*probe-captcha.*id="submit"~s', $form) === 1);
check('no demo prefill on a normal site', preg_match('~id="user_login"[^>]*~', $form, $m) === 1 && str_contains($m[0], 'value=""'), $m[0] ?? '');

harness_section('sign in');

$clearTries();
[$code, $location, $set] = $call('/oc-admin/index.php?page=items');
check('an admin page with no session goes to the login', $code === 302 && str_contains($location, 'page=login'), $code . ' ' . $location);
[$code, $location, $set] = $signIn('plain', 'secret-pass', $keep([], $set));
check('signing in goes back to the page that was asked for', $code === 302 && str_contains($location, 'page=items'), $code . ' ' . $location);
$jar = $keep([], $set);
check('...with a session', ($jar['osclass'] ?? '') !== '');
[$code, , , $page] = $call('/oc-admin/index.php?page=items', $jar + ['probe_admin_theme' => '1']);
check('...that opens the admin', $code === 200 && str_contains($page, 'themes/modern/css/main.css'), (string) $code);

harness_section('an admin with another theme choice');

[$code, , , $body] = $call('/oc-admin/index.php?page=login', $jar + ['probe_admin_theme' => '1']);
check('a signed-in admin whose own theme is Modern still gets the site\'s login', $code === 200 && $fixture($body, 'sign-in'), (string) $code);
[$code, , , $body] = $call('/oc-admin/index.php?page=login&action=recover', ['probe_admin_theme' => '1']);
check('...on the forgot screen too', $code === 200 && $fixture($body, 'forgot'), (string) $code);

harness_section('log out, then in again');

[$code, $location, $set] = $call('/oc-admin/index.php?page=main&action=logout', $jar);
check('logging out goes to the admin', $code === 302 && str_starts_with($location, $base . '/oc-admin/'), $code . ' ' . $location);
$jar = $keep($jar, $set);
[$code, $location] = $call('/oc-admin/index.php?page=items', $jar);
check('...and the old session no longer opens it', $code === 302 && str_contains($location, 'page=login'), $code . ' ' . $location);
[$code, , , $body] = $call('/oc-admin/index.php?page=login', $jar);
check('the login screen shows again from the site\'s theme', $code === 200 && $fixture($body, 'sign-in'));
[$code, $location, $set] = $signIn('plain', 'secret-pass', $jar);
check('signing in again works', $code === 302 && !str_contains($location, 'page=login') && ($set['osclass'] ?? '') !== '', $code . ' ' . $location);

harness_section('a wrong password');

$clearTries();
[$code, $location, $set] = $signIn('plain', 'wrong-pass');
check('goes back to the login', $code === 302 && str_contains($location, 'page=login') && ($set['osclass'] ?? '') === '', $code . ' ' . $location);
[, , , $body] = $call($location, $keep([], $set));
check('...which says so, on the site\'s screen', $fixture($body, 'sign-in') && str_contains($body, 'incorrect username or password'));

harness_section('lockout');

$clearTries();
osc_set_preference('login_throttle_max_account', '3', 'security');
for ($i = 0; $i < 3; $i++) {
    $signIn('plain', 'wrong-pass');
}
[$code, $location, $set] = $signIn('plain', 'secret-pass');
check('after the limit even the right password is refused', $code === 302 && str_contains($location, 'page=login') && ($set['osclass'] ?? '') === '', $code . ' ' . $location);
[, , , $body] = $call($location, $keep([], $set));
check('...with the wait message on the site\'s screen', $fixture($body, 'sign-in') && str_contains($body, 'Too many failed attempts'));
osc_set_preference('login_throttle_max_account', '', 'security');
$clearTries();

harness_section('two-step sign-in');

$twoStep = static function () use ($signIn, $call, $keep): array {
    [$code, $location, $set] = $signIn('twofa', 'secret-pass');
    $jar                     = $keep([], $set);
    [, , , $body]            = $call($location, $jar);

    return [$code === 302 && str_contains($location, 'action=2fa'), $jar, $body];
};
[$asked, $jar, $body] = $twoStep();
check('a right password asks for the code', $asked);
$form = $formOf($body, 'twofactorform');
check('...on the site\'s two-step screen', $fixture($body, 'two-factor') && str_contains($form, 'id="two_factor_code"') && str_contains($form, 'value="2fa_post"'));
check('...which takes a backup code too', str_contains($form, 'backup code') && !str_contains($form, 'maxlength') && !str_contains($form, 'pattern='));
$fields = [];
preg_match_all('~<input\b[^>]*>~i', $form, $inputs);
foreach ($inputs[0] as $input) {
    if (preg_match('~\bname="([^"]+)"~', $input, $n)) {
        $fields[$n[1]] = preg_match('~\bvalue="([^"]*)"~', $input, $v) ? html_entity_decode($v[1]) : '';
    }
}
preg_match('~<form\b[^>]*\baction="([^"]*)"~i', $form, $act);
$formAction = html_entity_decode($act[1] ?? '');
check('...whose form posts to the admin with a code field', str_contains($formAction, 'oc-admin') && ($fields['action'] ?? '') === '2fa_post' && array_key_exists('code', $fields), $formAction);
$post2fa = static function (array $jar, string $code) use ($call, $fields, $formAction, $csrf): array {
    $path = (string) parse_url($formAction, PHP_URL_PATH);

    return $call($path !== '' ? $path : '/oc-admin/index.php', $jar, ['code' => $code] + $fields + $csrf);
};
[$code, $location, $set] = $post2fa($jar, Totp::code($secret, Totp::step() + 1));
check('the app code signs in', $code === 302 && !str_contains($location, 'page=login') && ($set['osclass'] ?? '') !== '', $code . ' ' . $location);

[$asked, $jar] = $twoStep();
[$code, $location, $set] = $post2fa($jar, '000000');
check('a wrong code goes back to the code screen', $code === 302 && str_contains($location, 'action=2fa') && ($set['osclass'] ?? '') === '', $code . ' ' . $location);
[, , , $body] = $call($location, $keep($jar, $set));
check('...which says so, on the site\'s screen', $fixture($body, 'two-factor') && str_contains($body, 'flashmessage'));
[$code, $location, $set] = $post2fa($jar, $codes[0]);
check('a backup code signs in', $code === 302 && !str_contains($location, 'page=login') && ($set['osclass'] ?? '') !== '', $code . ' ' . $location);
pin('...and is used up', 7, count(AdminTwoFactor::settings(\mindstellar\auth\AdminStore::find($twoId))['backup']));
$clearTries();

harness_section('reset the password from the mailed link');

[$code, , , $body] = $call('/oc-admin/index.php?page=login&action=recover');
$form = $formOf($body, 'recoverform');
check('the forgot screen comes from the site\'s theme', $code === 200 && $fixture($body, 'forgot') && str_contains($form, 'id="user_email"') && str_contains($form, 'value="recover_post"'));
@unlink($mailed);
[$code, $location, $set] = $call('/oc-admin/index.php', [], ['page' => 'login', 'action' => 'recover_post', 'email' => 'plain@example.test'] + $csrf);
check('asking for a link goes back to the login', $code === 302 && str_contains($location, 'page=login'), $code . ' ' . $location);
[, , , $body] = $call($location, $keep([], $set));
check('...which says the mail was sent', $fixture($body, 'sign-in') && str_contains($body, 'we sent it a link to set a new password'));
$link = (string) @file_get_contents($mailed);
check('a reset link was mailed', str_contains($link, 'action=forgot') && str_contains($link, 'adminId=' . $plainId), $link);

[$code, , , $body] = $call($link);
$form = $formOf($body, 'newpasswordform');
check('the link opens the site\'s new-password screen', $code === 200 && $fixture($body, 'new-password') && str_contains($form, 'id="new_password2"'), (string) $code);
parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
check('...carrying the admin and the code', str_contains($form, 'name="adminId" value="' . $plainId . '"') && str_contains($form, 'name="code" value="' . osc_esc_html($query['code'] ?? '') . '"'));
$change = ['page' => 'login', 'action' => 'forgot_post', 'adminId' => (string) $plainId, 'code' => (string) ($query['code'] ?? '')] + $csrfOf($body);
[$code, $location] = $call('/oc-admin/index.php', [], $change + ['new_password' => 'fresh-pass', 'new_password2' => 'other-pass']);
check('passwords that do not match go back to the link', $code === 302 && str_contains($location, 'action=forgot'), $code . ' ' . $location);
[$code, $location, $set] = $call('/oc-admin/index.php', [], $change + ['new_password' => 'fresh-pass', 'new_password2' => 'fresh-pass']);
check('a matching pair changes the password', $code === 302 && str_contains($location, 'page=login'), $code . ' ' . $location);
[, , , $body] = $call($location, $keep([], $set));
check('...and says so', $fixture($body, 'sign-in') && str_contains($body, 'The password has been changed'));
[$code, $location, $set] = $signIn('plain', 'fresh-pass');
check('the new password signs in', $code === 302 && !str_contains($location, 'page=login') && ($set['osclass'] ?? '') !== '', $code . ' ' . $location);
[$code, $location, $set, $body] = $call($link);
check('the used link is refused, with no form', $code === 302 && !str_contains($body, 'newpasswordform'), $code . ' ' . $location);
$flash = json_decode((string) base64_decode(strtr((string) strtok($set['oc_flash'] ?? '', '.'), '-_', '+/')), true);
pin('...and flashes that the link is not valid', 'Sorry, the link is not valid', $flash['admin'][0]['msg'] ?? null);
[, , , $body] = $call($location, $keep([], $set));
check('...which the login screen shows', $fixture($body, 'sign-in') && str_contains($body, 'Sorry, the link is not valid'), $location);
$clearTries();

harness_section('a demo site');

$demo = $serve('define("DEMO", true);');
check('the demo server started', $demo !== '');
[$code, , , $body] = $call($demo . '/oc-admin/index.php?page=login');
$form = $formOf($body, 'loginform');
check('the sign-in screen is the site\'s', $code === 200 && $fixture($body, 'sign-in'));
check('...with admin / admin filled in', preg_match('~id="user_login"[^>]*value="admin"~', $form) === 1 && preg_match('~id="user_pass"[^>]*value="admin"~s', $form) === 1);

$log = (string) @file_get_contents($dir . 'server.log');
check('the server logged no PHP error', preg_match('/PHP (Warning|Notice|Deprecated|Fatal|Parse)/', $log) !== 1, $log);

exit(harness_result());
