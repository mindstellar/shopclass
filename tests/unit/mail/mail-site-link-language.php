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
 * A mail built in a language links the site's home page in that language: {WEB_URL}, {WEB_LINK}
 * and the layout's site link.
 *
 * DB-free.  Usage:  php tests/unit/mail/mail-site-link-language.php
 */

define('WEB_PATH', 'http://example.com/');
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\language\LanguagePrefixes;
use mindstellar\language\RequestLocale;
use mindstellar\mail\Mailer;

osc_set_preference('language', 'en_US');
osc_set_preference('rewriteEnabled', '1');
osc_set_preference('pageTitle', 'My Site');
test_locales(array('en_US', 'hi_IN'));
osc_set_preference(LanguagePrefixes::PREFERENCE, (string) json_encode(array('hi_IN' => array('p' => 'hi', 'old' => array()))));
$_SERVER['REQUEST_URI'] = '/';

$siteUrl = null;
osc_add_filter('mail_layout_vars', static function (array $mail) use (&$siteUrl): array {
    $siteUrl = $mail['site_url'];

    return $mail;
});

/** The tokens and the layout's site link, as a mail built in $code gets them. */
$mail = static function (string $code) use (&$siteUrl): array {
    return RequestLocale::run($code, static function () use (&$siteUrl): array {
        $siteUrl = null;
        $text    = Mailer::beauty('{WEB_URL}|{WEB_LINK}', array(array(), array()));
        Mailer::layout('<p>Hello</p>', array('subject' => 'Hi'));

        return array('tokens' => $text, 'site_url' => $siteUrl);
    });
};

harness_section('a mail in Hindi');
$hi = $mail('hi_IN');
pin('{WEB_URL} and {WEB_LINK} point at the Hindi home page', 'http://example.com/hi/|<a href="http://example.com/hi/">My Site</a>', $hi['tokens']);
pin('the layout links the Hindi home page', 'http://example.com/hi/', $hi['site_url']);

harness_section('a mail in the default language');
$en = $mail('en_US');
pin('{WEB_URL} is the plain home page', 'http://example.com/|<a href="http://example.com/">My Site</a>', $en['tokens']);
pin('and so is the layout link', 'http://example.com/', $en['site_url']);

exit(harness_result());
