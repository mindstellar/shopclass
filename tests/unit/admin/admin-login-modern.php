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
 * Modern's login screens: ids, fields, hidden action, hook order, escaping, demo prefill,
 * captcha, and the language and direction on the frame.
 *
 * DB-free.  Usage:  php tests/unit/admin/admin-login-modern.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

test_sign_in_admin(1);
test_locales(array('en_US', array('pk_c_code' => 'ar_SA', 's_direction' => 'rtl')));
osc_set_preference('captchaProvider', 'turnstile');
osc_set_preference('turnstileSiteKey', 'site-key');
osc_set_preference('turnstileSecretKey', 'secret-key');

const LOGIN_DIR = ABS_PATH . 'oc-admin/themes/modern/login/';

/** @param array<string, mixed> $over */
function login_vars(string $screen, array $over = array()): array
{
    return $over + array(
        'screen'       => $screen,
        'title'        => 'ShopClass',
        'url'          => 'https://example.test/',
        'image'        => 'https://example.test/logo.png',
        'screen_title' => 'Sign in',
        'theme_url'    => 'https://example.test/oc-admin/themes/modern/',
        'action'       => 'https://example.test/oc-admin/index.php',
        'sign_in_url'  => 'https://example.test/oc-admin/index.php?page=login',
        'recover_url'  => 'https://example.test/oc-admin/index.php?page=login&action=recover',
        'site_url'     => 'https://example.test/',
        'site_name'    => 'My Site',
        'demo'         => false,
        'locales'      => array('en_US' => 'English'),
        'locale'       => 'en_US',
        'captcha'      => false,
        'admin_id'     => 7,
        'code'         => 'abc123',
        'form'         => LOGIN_DIR . 'sign-in.php',
    );
}

function part(string $file, array $login): string
{
    ob_start();
    (static function () use ($file, $login): void {
        require LOGIN_DIR . $file;
    })();

    return (string) ob_get_clean();
}

/** Plain list of the hook names an output run fired, in order. */
function hooks_fired(string $file, array $login, array $names): array
{
    $fired = array();
    foreach ($names as $name) {
        osc_add_hook($name, static function () use (&$fired, $name): void {
            $fired[] = $name;
        });
    }
    part($file, $login);

    return $fired;
}

$dom = static function (string $html): DOMXPath {
    $d = new DOMDocument();
    @$d->loadHTML('<?xml encoding="utf-8"?>' . $html);

    return new DOMXPath($d);
};

harness_section('sign in');
$html = part('sign-in.php', login_vars('sign-in'));
$x    = $dom($html);
foreach (array('loginform', 'user_login', 'user_pass', 'remember', 'submit') as $id) {
    pin("id $id", 1, $x->query("//*[@id='$id']")->length);
}
pin('posts login_post to the action', array('login_post', 'login', 'https://example.test/oc-admin/index.php'), array(
    $x->query("//input[@name='action']/@value")->item(0)->nodeValue,
    $x->query("//input[@name='page']/@value")->item(0)->nodeValue,
    $x->query('//form/@action')->item(0)->nodeValue,
));
pin('field names', array('user', 'password', 'remember'), array_map(
    static fn ($n) => $n->nodeValue,
    iterator_to_array($x->query("//input[@id='user_login' or @id='user_pass' or @id='remember']/@name"))
));
pin('one language: hidden locale', 'en_US', $x->query("//input[@name='locale']/@value")->item(0)->nodeValue);
$many = part('sign-in.php', login_vars('sign-in', array('locales' => array('en_US' => 'English', 'ar_SA' => 'Arabic'), 'locale' => 'ar_SA')));
pin('many languages: select with the chosen one', 'ar_SA', $dom($many)->query("//select[@id='user_language']/option[@selected]/@value")->item(0)->nodeValue);
pin('demo off: no prefill', '', $x->query("//*[@id='user_login']/@value")->item(0)->nodeValue);
$demo = $dom(part('sign-in.php', login_vars('sign-in', array('demo' => true))));
pin('demo on: prefilled', array('admin', 'admin'), array($demo->query("//*[@id='user_login']/@value")->item(0)->nodeValue, $demo->query("//*[@id='user_pass']/@value")->item(0)->nodeValue));
check('no captcha by default', !str_contains($html, 'cf-turnstile'));
check('captcha when asked', str_contains(part('sign-in.php', login_vars('sign-in', array('captcha' => true))), 'cf-turnstile'));
$bad = part('sign-in.php', login_vars('sign-in', array('site_name' => 'A"<b>', 'recover_url' => 'x"y')));
check('site name is escaped', !str_contains($bad, '<b>') && str_contains($bad, 'A&quot;&lt;b&gt;'), $bad);

harness_section('forgot');
$html = part('forgot.php', login_vars('forgot'));
$x    = $dom($html);
foreach (array('recoverform', 'user_email', 'submit', 'nav') as $id) {
    pin("id $id", 1, $x->query("//*[@id='$id']")->length);
}
pin('posts recover_post', 'recover_post', $x->query("//input[@name='action']/@value")->item(0)->nodeValue);
pin('email field', 1, $x->query("//input[@name='email']")->length);
pin('hook', array('admin_forgot_password_form'), hooks_fired('forgot.php', login_vars('forgot'), array('admin_forgot_password_form')));
check('captcha only when asked', !str_contains($html, 'cf-turnstile') && str_contains(part('forgot.php', login_vars('forgot', array('captcha' => true))), 'cf-turnstile'));

harness_section('new password');
$html = part('new-password.php', login_vars('new-password', array('code' => 'a"><i>')));
$x    = $dom($html);
foreach (array('new_password', 'new_password2', 'submit', 'nav') as $id) {
    pin("id $id", 1, $x->query("//*[@id='$id']")->length);
}
pin('posts forgot_post', 'forgot_post', $x->query("//input[@name='action']/@value")->item(0)->nodeValue);
pin('admin id from $login', '7', $x->query("//input[@name='adminId']/@value")->item(0)->nodeValue);
pin('code from $login, escaped', 'a"><i>', $x->query("//input[@name='code']/@value")->item(0)->nodeValue);
check('no raw tag from the code', !str_contains($html, '<i>'), $html);
pin('hook', array('admin_forgot_form'), hooks_fired('new-password.php', login_vars('new-password'), array('admin_forgot_form')));

harness_section('two-factor');
$x = $dom(part('two-factor.php', login_vars('two-factor')));
foreach (array('twofactorform', 'two_factor_code') as $id) {
    pin("id $id", 1, $x->query("//*[@id='$id']")->length);
}
pin('posts 2fa_post', '2fa_post', $x->query("//input[@name='action']/@value")->item(0)->nodeValue);
pin('code field', 1, $x->query("//input[@name='code' and @id='two_factor_code']")->length);
check('the text names backup codes', str_contains(part('two-factor.php', login_vars('two-factor')), 'backup codes'));

harness_section('frame');
$vars = login_vars('sign-in', array('title' => 'T"<u>', 'site_name' => 'S"<s>', 'form' => LOGIN_DIR . 'two-factor.php'));
$fired = array();
foreach (array('admin_login_header', 'admin_login_footer') as $name) {
    osc_add_hook($name, static function () use (&$fired, $name): void {
        $fired[] = $name;
    });
}
Session::getInstance()->_setEphemeral('adminLocale', 'ar_SA');
$html = part('frame.php', $vars);
pin('header then footer, once each', array('admin_login_header', 'admin_login_footer'), $fired);
check('rtl and language on html', (bool) preg_match('~<html lang="ar-SA" dir="rtl">~', $html), $html);
check('title and site name are escaped', !str_contains($html, '<u>') && !str_contains($html, '<s>'), $html);
check('the form is inside', str_contains($html, 'id="twofactorform"'));
check('login.css linked from the theme url', str_contains($html, 'https://example.test/oc-admin/themes/modern/css/login.css'));
check('plugin close handler outside flashmessage', str_contains($html, "close.closest('.flashmessage')"));
check('viewport meta', str_contains($html, '<meta name="viewport" content="width=device-width, initial-scale=1">'));
Session::getInstance()->_setEphemeral('adminLocale', 'en_US');
check('ltr has no dir', !str_contains(part('frame.php', $vars), ' dir="rtl"'));

exit(harness_result());

/* file end: ./tests/unit/admin/admin-login-modern.php */
