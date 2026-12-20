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
 * The admin and its login page put dir="rtl" on <html> when the admin's language is right-to-left,
 * and only then. The visitor's language does not count.
 *
 * DB-free.  Usage:  php tests/unit/admin/admin-text-direction.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

test_sign_in_admin(1);
test_locales(array('en_US', array('pk_c_code' => 'ar_SA', 's_direction' => 'rtl')));

/** The <html> tag the login frame prints, rendered through LoginParts. */
function login_html_tag(): string
{
    ob_start();
    try {
        \mindstellar\admin\LoginParts::render('sign-in', array(
            'demo' => false, 'locales' => array(), 'locale' => '', 'captcha' => false,
        ));
    } catch (\Error) {
    } finally {
        $out = (string) ob_get_clean();
    }
    preg_match('~<html[^>]*>~', $out, $m);

    return $m[0] ?? '';
}

/** The <html> tag a shell prints, from the real template. The page below <head> needs the whole admin, so its first error ends the render. */
function html_tag(string $file): string
{
    ob_start();
    try {
        include ABS_PATH . $file;
    } catch (\Error) {
    } finally {
        $out = (string) ob_get_clean();
    }
    preg_match('~<html[^>]*>~', $out, $m);

    return $m[0] ?? '';
}

$tags = static fn (): array => array(
    html_tag('oc-admin/themes/modern/parts/header.php'),
    login_html_tag(),
);
$dirs = static fn (): array => array_map(
    static fn (string $tag): ?string => preg_match('~\sdir="([^"]*)"~', $tag, $m) ? $m[1] : null,
    $tags()
);

harness_section('a right-to-left admin language');
Session::getInstance()->_setEphemeral('adminLocale', 'ar_SA');
pin('the helper says rtl', 'rtl', osc_admin_locale_text_direction());
pin('both shells print dir="rtl"', array('rtl', 'rtl'), $dirs());
check('the login shell says the language too', str_contains(login_html_tag(), 'lang="ar-SA"'), login_html_tag());

harness_section('a left-to-right admin language');
Session::getInstance()->_setEphemeral('adminLocale', 'en_US');
pin('the helper says ltr', 'ltr', osc_admin_locale_text_direction());
pin('no shell prints dir', array(null, null), $dirs());

harness_section('the visitor reads right-to-left, the admin does not');
test_locale('ar_SA');
pin('the visitor helper follows the visitor', 'rtl', osc_locale_text_direction());
pin('the admin keeps ltr', 'ltr', osc_admin_locale_text_direction());
pin('and no shell prints dir', array(null, null), $dirs());
test_locale(null);

harness_section('an admin language that is not enabled');
Session::getInstance()->_setEphemeral('adminLocale', 'he_IL');
pin('reads ltr', 'ltr', osc_admin_locale_text_direction());

exit(harness_result());

/* file end: ./tests/unit/admin/admin-text-direction.php */
