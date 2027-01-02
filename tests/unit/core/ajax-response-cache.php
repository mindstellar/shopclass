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
 * Pins AjaxResponse's cache headers: JSON is private by default, and shared() lets a browser
 * or shared cache keep it for five minutes, and localized() is private for a visitor with a chosen
 * language or an answer in a language other than the site's. Headers only exist under a web server, so this
 * runs PHP's built-in one.
 *
 * DB-free.  Usage:  php tests/unit/core/ajax-response-cache.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/wait-port.php';

if (isset($_GET['mode'])) {
    test_locales(array('en_US', 'de_DE'));
    if ($_GET['mode'] === 'cookie') {
        setcookie('signed_out', '', 1);
    }
    if (isset($_GET['locale'])) {
        // A locale picked without a cookie, as a plugin reading Accept-Language would.
        Session::getInstance()->_setEphemeral('userLocale', $_GET['locale']);
    }
    match ($_GET['mode']) {
        'json'      => \mindstellar\utility\AjaxResponse::json(array('ok' => 1)),
        'localized' => \mindstellar\utility\AjaxResponse::localized(array('ok' => 1)),
        default     => \mindstellar\utility\AjaxResponse::shared(array('ok' => 1)),
    };

    return;
}

$port   = test_free_port();
$server = proc_open(
    array(PHP_BINARY, '-S', '127.0.0.1:' . $port, __FILE__),
    array(array('file', '/dev/null', 'r'), array('file', '/dev/null', 'w'), array('file', '/dev/null', 'w')),
    $pipes
);
$cacheControl = static function (string $mode, string $cookie = '') use ($port): string {
    $context = stream_context_create(array('http' => array('header' => $cookie === '' ? '' : 'Cookie: ' . $cookie)));
    for ($try = 0; $try < 50; $try++) {
        $stream = @fopen('http://127.0.0.1:' . $port . '/?mode=' . $mode, 'rb', false, $context);
        if ($stream !== false) {
            $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
            fclose($stream);
            foreach ($headers as $line) {
                if (stripos($line, 'Cache-Control:') === 0) {
                    return trim(substr($line, 14));
                }
            }

            return '';
        }
        usleep(100000);
    }

    return 'server did not start';
};

harness_section('AjaxResponse cache headers');
pin('json() is private', 'private, no-store', $cacheControl('json'));
pin('shared() may be kept five minutes by any cache', 'public, max-age=300, s-maxage=300', $cacheControl('shared'));
pin('...unless the answer also sets a cookie', 'private, no-store', $cacheControl('cookie'));
pin('localized() is shared but revalidated by the browser', 'public, max-age=0, s-maxage=300, must-revalidate', $cacheControl('localized'));
pin('...and private for a visitor with a chosen language', 'private, no-store', $cacheControl('localized', 'oc_userLocale=de_DE'));
pin('...shared when the answer is in the site language', 'public, max-age=0, s-maxage=300, must-revalidate', $cacheControl('localized&locale=en_US'));
pin('...and private when it is in another language with no cookie', 'private, no-store', $cacheControl('localized&locale=de_DE'));
pin('a language named only in the URL is not used, so the answer stays shared', 'public, max-age=0, s-maxage=300, must-revalidate', $cacheControl('localized&lang=de_DE'));
pin('a cookie with a language the site does not have is private too, as a proxy only sees the cookie', 'private, no-store', $cacheControl('localized', 'oc_userLocale=xx_XX'));

proc_terminate($server);
proc_close($server);

exit(harness_result());

/* file end: ./tests/unit/core/ajax-response-cache.php */
