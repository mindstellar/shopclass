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
 * Pins Rewrite::resolveRewrite() — the friendly-URL rewrite path extracted from
 * init(). It returns ['uri', 'params', 'not_found'] and never sends headers or
 * exits (init() turns not_found into the 404), so the rule rewrite, the param
 * extraction and the missing-.php flag are all assertable without a request.
 *
 * OC_ADMIN=false is defined so the public-front-controller branch (the one that
 * rewrites) runs; ABS_PATH points at a dir with no matching .php so the not_found
 * probe is deterministic. Also pins the 301s for old language addresses (resolveLanguageRedirect)
 * and languageUri().  Usage:  php tests/unit/core/rewrite-resolve-rewrite.php
 */

define('OC_ADMIN', false);
define('ABS_PATH', __DIR__ . '/../../no-such-webroot/');

require_once __DIR__ . '/../../../oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../../oc-includes/osclass/classes/Rewrite.php';
require_once __DIR__ . '/../../lib/harness.php';

$GLOBALS['okCount']    = 0;
$GLOBALS['failCount']  = 0;
$GLOBALS['failLabels'] = array();

$REF = new ReflectionClass('Rewrite');

/** Unconstructed instance with $rules injected, then resolveRewrite() invoked. */
function resolve_rewrite(array $rules, string $uri): array
{
    global $REF;
    $rw   = $REF->newInstanceWithoutConstructor();
    $prop = $REF->getProperty('rules');
    if (PHP_VERSION_ID < 80100) {
        $prop->setAccessible(true);
    }
    $prop->setValue($rw, $rules);

    $m = $REF->getMethod('resolveRewrite');
    if (PHP_VERSION_ID < 80100) {
        $m->setAccessible(true);
    }

    return $m->invoke($rw, $uri);
}

$rules = array(
    '^listing/([0-9]+)$' => 'index.php?page=item&id=$1',
    '^(.+)$'             => 'index.php?page=search&sCategory=$1',
);

harness_section('resolveRewrite — rule rewrite + param extraction');
$r = resolve_rewrite($rules, 'listing/42');
check('not a 404', $r['not_found'] === false);
pin('uri rewritten to target', 'index.php?page=item&id=42', $r['uri']);
pin('page param extracted', 'item', $r['params']['page'] ?? null);
pin('id param extracted', '42', $r['params']['id'] ?? null);

harness_section('resolveRewrite — catch-all + encoded segment decoded once');
$r = resolve_rewrite($rules, 'a%2Bb');
pin('catch-all -> search', 'search', $r['params']['page'] ?? null);
pin('sCategory decoded once', 'a+b', $r['params']['sCategory'] ?? null);

harness_section('resolveRewrite — missing .php flags not_found (no exit)');
$r = resolve_rewrite($rules, 'missing.php');
check('not_found is true', $r['not_found'] === true);
check('no params on 404', $r['params'] === array());

harness_section('resolveLanguageRedirect — each old language address');
$prefixes = new mindstellar\language\LanguagePrefixes(array(
    'en_US' => array('p' => '', 'old' => array('us')),
    'es_ES' => array('p' => 'es', 'old' => array()),
    'en_GB' => array('p' => 'en-gb', 'old' => array('uk')),
    'de_DE' => array('p' => 'de', 'old' => array()),
), 'en_US');
$enabled = static fn (): array => array('en_US', 'es_ES', 'en_GB');
$redirect = static fn (string $uri, ?array $found, bool $friendly = true, string $method = 'GET'): ?string => Rewrite::resolveLanguageRedirect(
    array('method' => $method, 'uri' => $uri, 'base' => '/', 'friendly' => $friendly, 'redirect' => $found),
    $prefixes,
    $enabled
);
$rows = array(
    'a code in the path goes to the prefix'         => array('/es/blue-bike_i42', '/es_ES/blue-bike_i42', array('code' => 'es_ES', 'reason' => 'code'), true),
    'the default code in the path loses it'         => array('/blue-bike_i42', '/en_US/blue-bike_i42', array('code' => 'en_US', 'reason' => 'code'), true),
    'a code in ?lang= becomes the prefix'           => array('/index.php?page=search&lang=es', '/index.php?page=search&lang=es_ES', array('code' => 'es_ES', 'reason' => 'code'), false),
    'the default code in ?lang= is dropped'         => array('/index.php?page=search', '/index.php?page=search&lang=en_US', array('code' => 'en_US', 'reason' => 'code'), false),
    'a renamed prefix goes to the current one'      => array('/en-gb/contact', '/uk/contact', array('code' => 'en_GB', 'reason' => 'renamed'), true),
    'a renamed prefix in ?lang='                    => array('/?page=contact&lang=en-gb', '/?lang=uk&page=contact', array('code' => 'en_GB', 'reason' => 'renamed'), false),
    'a disabled language goes to the default'       => array('/contact?x=1', '/de/contact?x=1', array('code' => 'en_US', 'reason' => 'disabled'), true),
    'the old prefix of the new default'             => array('/contact', '/us/contact', array('code' => 'en_US', 'reason' => 'default'), true),
    'the old prefix alone is the front page'        => array('/', '/us', array('code' => 'en_US', 'reason' => 'default'), true),
    'a renamed prefix alone is the language home'   => array('/en-gb/', '/uk', array('code' => 'en_GB', 'reason' => 'renamed'), true),
);
foreach ($rows as $label => [$want, $uri, $found, $friendly]) {
    pin($label, $want, $redirect($uri, $found, $friendly));
}
pin('a code of a disabled language in the path', '/contact', $redirect('/de_DE/contact', null));
pin('a code of a disabled language in ?lang=', '/?page=contact', $redirect('/?page=contact&lang=de_DE', null, false));
pin('an unknown first segment passes through', null, $redirect('/fr/contact', null));
pin('an unknown legacy-shaped segment passes through', null, $redirect('/fr_FR/contact', null));
pin('a current address passes through', null, $redirect('/es/contact', null));
pin('a POST is never redirected', null, $redirect('/uk/contact', array('code' => 'en_GB', 'reason' => 'renamed'), true, 'POST'));
pin('a HEAD is redirected like a GET', '/en-gb/contact', $redirect('/uk/contact', array('code' => 'en_GB', 'reason' => 'renamed'), true, 'HEAD'));
pin('under a sub-folder', '/sub/es/contact', Rewrite::resolveLanguageRedirect(
    array('method' => 'GET', 'uri' => '/sub/es_ES/contact', 'base' => '/sub/', 'friendly' => true, 'redirect' => array('code' => 'es_ES', 'reason' => 'code')),
    $prefixes,
    $enabled
));

harness_section('languageUri — the same address in another language');
$in = static fn (string $uri, string $code, bool $friendly = true): ?string => Rewrite::languageUri($uri, '/', $code, $prefixes, $enabled(), $friendly);
pin('a plain path gets the prefix', '/es/blue-bike_i42', $in('/blue-bike_i42', 'es_ES'));
pin('a prefix is swapped', '/en-gb/blue-bike_i42?x=1', $in('/es/blue-bike_i42?x=1', 'en_GB'));
pin('the default language has none', '/blue-bike_i42', $in('/es/blue-bike_i42', 'en_US'));
pin('a query URL takes ?lang= under friendly URLs', '/index.php?page=item&id=4&lang=es', $in('/index.php?page=item&id=4', 'es_ES'));
pin('friendly URLs off swap ?lang=', '/?page=search&lang=en-gb', $in('/?lang=es&page=search', 'en_GB', false));
pin('friendly URLs off leave a path segment alone', '/es/x?lang=en-gb', $in('/es/x', 'en_GB', false));
pin('the admin is never in a language', '/es/', $in('/oc-admin/index.php?page=items', 'es_ES'));
pin('a sitemap is never in a language', '/es/', $in('/es/sitemap.xml', 'es_ES'));
pin('an address outside the base', null, Rewrite::languageUri('/other/x', '/sub/', 'es_ES', $prefixes, $enabled(), true));

exit(harness_result());
