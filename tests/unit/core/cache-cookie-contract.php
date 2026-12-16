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
 * Tests for the HTTP caching contract's cookie allowlist.
 *
 * osc_cache_relevant_cookies() is the one list a reverse proxy and the app must agree on, and
 * both failure directions are silent — a name that is not a real wire cookie never matches, and
 * a missing name lets a personalized response be stored under a URL that has no such component
 * in its cache key. 6.2.0.rc2 listed Cookie container KEYS (oc_userId, oc_adminId) as if they
 * were cookie names. Since 7.3.0 the language is in the URL, so the old oc_userLocale cookie must
 * neither change the page nor bypass the cache.
 *
 * DB-free. Usage:  php tests/unit/core/cache-cookie-contract.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

$root     = dirname(__DIR__, 3);
$cookies  = osc_cache_relevant_cookies();

// Cookie names PHP itself emits, so they are never found in a literal cookie write.
$sessionNames = array('osclass', 'PHPSESSID', session_name());

harness_section('every allowlisted name is a real wire cookie, not a container key');
foreach ($cookies as $name) {
    // PHP emits these itself, so there is no setcookie() call to find.
    if (in_array($name, $sessionNames, true)) {
        continue;
    }
    $found = array();
    foreach (array('oc-includes/osclass', 'oc-includes/classes', 'oc-admin') as $dir) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir));
        foreach ($it as $f) {
            if ($f->isFile() && substr($f->getFilename(), -4) === '.php') {
                $src = file_get_contents($f->getPathname());
                if (preg_match('/(?:setcookie|Cookie::write|self::write)\(\'' . preg_quote($name, '/') . '\'/', $src)) {
                    $found[] = $f->getFilename();
                }
            }
        }
    }
    check(
        "$name is written by a literal setcookie() or Cookie::write()",
        $found !== array(),
        $found === array()
            ? 'nothing writes this name — a proxy can never match it'
            : 'set in ' . implode(', ', array_unique($found))
    );
}

harness_section('an old language cookie changes nothing');
pin('oc_userLocale is not allowlisted', false, in_array('oc_userLocale', $cookies, true));
test_locales(array('en_US', 'es_ES'));
osc_set_preference('language', 'en_US');
osc_set_preference(\mindstellar\language\LanguagePrefixes::PREFERENCE, '{"es_ES":{"p":"es"}}');
$GLOBALS['osc_response_cacheable'] = true;
$_SERVER['REQUEST_METHOD']         = 'GET';
$_SERVER['REQUEST_URI']            = REL_WEB_URL;
$_GET                              = array();
$_COOKIE                           = array('oc_userLocale' => 'es_ES');
\mindstellar\language\RequestLocale::init();
pin('the home page with oc_userLocale=es_ES is in the default language', 'en_US', osc_current_user_locale());
pin('and may be shared', true, osc_response_is_cacheable());
$_COOKIE = array();
\mindstellar\language\RequestLocale::prefer('es_ES');
pin('a page a plugin put in another language than the URL is private', false, osc_response_is_cacheable());
$_SERVER['REQUEST_URI'] = REL_WEB_URL . 'es/';
\mindstellar\language\RequestLocale::init();
pin('a page in the language its URL names may be shared', true, osc_response_is_cacheable());

harness_section('identity, preview, flash and form still bypass');
foreach (array('oc_cache_bypass', 'oc_theme', 'oc_admin_browsing', 'oc_flash', 'oc_form') as $name) {
    $_COOKIE = array($name => '1');
    pin("$name keeps the page private", false, osc_response_is_cacheable());
}

harness_section('app allowlist and the reference proxy configs agree');
$proxyFiles = array('.docker/nginx/microcache.conf', '.docker/prod/entrypoint.sh');
foreach ($proxyFiles as $rel) {
    $src = file_get_contents($root . '/' . $rel);
    if (!preg_match('/"~\(\^\|;\\\\s\*\)\(([^)]+)\)="/', $src, $m)) {
        check("$rel — bypass map found", false, 'no $mc_private cookie map matched');
        continue;
    }
    $inProxy = explode('|', $m[1]);
    // The app resolves session_name() at runtime; the proxy must cover both possibilities.
    $expected = array_values(array_unique(array_merge(
        array_diff($cookies, array(session_name())),
        array('osclass', 'PHPSESSID')
    )));
    sort($expected);
    $got = $inProxy;
    sort($got);
    pin("$rel lists exactly the app's cookies", implode(',', $expected), implode(',', $got));
    preg_match_all('/fastcgi_cache_key\s+"([^"]*)"/', $src, $keys);
    check("$rel keys the cache on \$request_uri, which holds the language", $keys[1] !== array() && array_filter($keys[1], static fn (string $k): bool => !str_contains($k, '$request_uri')) === array(), implode(' | ', $keys[1]));
}

harness_section('maintenance banner pages are never shared-cached');
$GLOBALS['osc_response_cacheable'] = true;
$_SERVER['REQUEST_METHOD']         = 'GET';
$_COOKIE                           = array();
check('anonymous public GET is cacheable', osc_response_is_cacheable() === true);
define('__OSC_MAINTENANCE__', true);
check(
    'not cacheable while the maintenance banner shows',
    osc_response_is_cacheable() === false,
    'a stored page would keep showing the banner after the admin changes or removes it'
);

exit(harness_result());
