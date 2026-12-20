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
 * LoginParts picks the sign-in screens from the site's default admin theme, else Modern's whole set.
 *
 * DB-free.  Usage:  php tests/unit/admin/admin-login-parts.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/temp-dir.php';

use mindstellar\admin\LoginParts;

$suffix = substr(md5((string) getmypid()), 0, 8);
$full   = 'zz-login-full-' . $suffix;
$part   = 'zz-login-part-' . $suffix;
$other  = 'zz-login-other-' . $suffix;
$base   = osc_admin_base_path() . 'themes/';
$real   = realpath($base) . '/';

register_shutdown_function(static function () use ($real, $full, $part, $other): void {
    foreach (array($full, $part, $other) as $t) {
        test_remove_dir($real . $t);
    }
});

$files = array(LoginParts::FRAME, LoginParts::SIGN_IN, LoginParts::FORGOT, LoginParts::NEW_PASSWORD, LoginParts::TWO_FACTOR);
$gaps  = array();
foreach ($files as $f) {
    $gaps[$f] = 'zz-login-gap' . count($gaps) . '-' . $suffix;
}
register_shutdown_function(static function () use ($real, $gaps): void {
    foreach ($gaps as $t) {
        test_remove_dir($real . $t);
    }
});
foreach (array_merge(array($full, $part, $other), array_values($gaps)) as $t) {
    mkdir($real . $t . '/login', 0777, true);
    foreach ($files as $f) {
        if (($t === $part && $f === LoginParts::TWO_FACTOR) || ($gaps[$f] ?? null) === $t) {
            continue;
        }
        $body = $f === LoginParts::FRAME
            ? '<?php echo "FRAME:' . $t . ':" . $login["screen"] . "|" . $login["theme_url"] . "|"; require $login["form"];'
            : 'FORM:' . $t;
        file_put_contents($real . $t . '/' . $f, $body);
    }
}

$modern = $base . 'modern/';

function use_theme(string $site, ?string $current = null): void
{
    osc_set_preference('admin_theme', $site);
    AdminThemes::getInstance()->setCurrentTheme($current ?? $site);
}

harness_section('which set is used');
use_theme($full);
pin('a full set is used', $base . $full . '/', LoginParts::dir());
use_theme($part);
pin('a set missing one file gives Modern for all', $modern, LoginParts::dir());
foreach ($gaps as $f => $t) {
    use_theme($t);
    pin("a set missing $f gives Modern for all", $modern, LoginParts::dir());
}
use_theme('../modern');
pin('a path as the default gives Modern', $modern, LoginParts::dir());
use_theme('zz-no-such-theme');
pin('an unknown default gives Modern', $modern, LoginParts::dir());
use_theme($full, $other);
pin('a per-admin current theme does not change it', $base . $full . '/', LoginParts::dir());

harness_section('missing theme in AdminThemes');
use_theme('zz-no-such-theme');
$themes = AdminThemes::getInstance();
pin('path points at modern', $modern, $themes->getCurrentThemePath());
pin('url points at modern', osc_admin_base_url() . 'themes/modern/', $themes->getCurrentThemeUrl());
use_theme($full);
pin('an existing theme keeps its own path', $base . $full . '/', $themes->getCurrentThemePath());

harness_section('render');
use_theme($full);
ob_start();
LoginParts::render('two-factor');
$out = (string) ob_get_clean();
check('frame and form from the theme', str_contains($out, 'FRAME:' . $full . ':two-factor|') && str_ends_with($out, 'FORM:' . $full), $out);
check('theme_url is the theme folder', str_contains($out, osc_admin_base_url() . 'themes/' . $full . '/|'), $out);

harness_section('the $login keys');
use_theme($full);
file_put_contents($real . $full . '/' . LoginParts::FRAME, '<?php echo json_encode($login);');
$shared = array('screen', 'form', 'title', 'url', 'image', 'screen_title', 'theme_url', 'action', 'sign_in_url', 'recover_url', 'site_url', 'site_name');
$extra  = array(
    'sign-in'      => array('demo' => false, 'locales' => array('en_US' => 'English'), 'locale' => 'en_US', 'captcha' => true),
    'forgot'       => array('captcha' => false),
    'new-password' => array('admin_id' => 3, 'code' => 'a"b'),
    'two-factor'   => array(),
);
foreach ($extra as $screen => $vars) {
    ob_start();
    LoginParts::render($screen, $vars);
    $keys = (array) json_decode((string) ob_get_clean(), true);
    $want = array_merge($shared, array_keys($vars));
    sort($want);
    $got = array_keys($keys);
    sort($got);
    pin("keys for $screen", $want, $got);
}
$keys = (array) json_decode((function () {
ob_start();
LoginParts::render('new-password', array('code' => 'a"<b'));
return (string) ob_get_clean();
})(), true);
pin('values stay raw', 'a"<b', $keys['code']);
pin('the screen title is plain text', 'Change your password', $keys['screen_title']);

exit(harness_result());
