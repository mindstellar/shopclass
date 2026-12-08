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
 * The referer core redirects to must be on this site. A failed CSRF check redirected to
 * Utils::getHttpReferer(), which took a ?http_referer= argument as it came, so a link to
 * the site could bounce a visitor to any other site.
 *
 * DB-free: Rewrite and Session are stood in.  Usage: php tests/unit/core/referer-same-site.php
 */

error_reporting(E_ALL & ~E_DEPRECATED);

define('WEB_PATH', 'https://shop.example/');
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\utility\Utils;

$referer = static function (string $rewrite, string $session, string $header, string $get = Utils::class . '::getHttpReferer'): string {
    // As Rewrite::init() reads it from the address of the request.
    (new ReflectionMethod(Rewrite::class, 'captureHttpReferer'))->invoke(Rewrite::getInstance(), '/contact?http_referer=' . $rewrite);
    $stored = new ReflectionProperty(Session::class, 'session');
    $stored->setValue(Session::getInstance(), array('osc_http_referer' => $session));
    $_SERVER['HTTP_REFERER'] = $header;
    Params::init();

    return $get();
};

harness_section('which URLs count as this site');
check('same host', Utils::isLocalUrl('https://shop.example/item/5'));
check('same host, other scheme', Utils::isLocalUrl('http://shop.example/'));
check('host case does not matter', Utils::isLocalUrl('https://SHOP.example/x'));
check('another site', !Utils::isLocalUrl('https://evil.example/phish'));
check('a look-alike host', !Utils::isLocalUrl('https://shop.example.evil.example/'));
check('a host that ends the same', !Utils::isLocalUrl('https://evilshop.example/'));
check('protocol-relative', !Utils::isLocalUrl('//evil.example/'));
check('javascript: scheme', !Utils::isLocalUrl('javascript://shop.example/%0aalert(1)'));
check('userinfo trick', !Utils::isLocalUrl('https://shop.example@evil.example/'));
check('empty', !Utils::isLocalUrl(''));

harness_section('getHttpReferer() drops off-site values');
pin('an off-site ?http_referer= is ignored', '', $referer('https://evil.example/phish', '', ''));
pin(
    'an off-site ?http_referer= falls through to a local header',
    'https://shop.example/contact',
    $referer('https://evil.example/phish', '', 'https://shop.example/contact')
);
pin('a local ?http_referer= is used', 'https://shop.example/a', $referer('https://shop.example/a', '', ''));
pin('an off-site Referer header is ignored', '', $referer('', '', 'https://evil.example/'));
pin('a local stored referer is used', 'https://shop.example/s', $referer('', 'https://shop.example/s', ''));

harness_section('osc_get_http_referer() uses the same rule');
pin('an off-site ?http_referer= is ignored', '', $referer('https://evil.example/phish', '', '', 'osc_get_http_referer'));
pin('a local one is used', 'https://shop.example/a', $referer('https://shop.example/a', '', '', 'osc_get_http_referer'));

exit(harness_result());
