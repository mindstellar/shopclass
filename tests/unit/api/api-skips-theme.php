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
 * An API request does not load the theme functions.php; a page request does.
 * Usage: php tests/unit/api/api-skips-theme.php
 */

require_once __DIR__ . '/../../lib/api-boot.php';

foreach (['probe', 'probe-two', 'probe-three'] as $slug) {
    $dir = osc_themes_path() . $slug . '/';
    mkdir($dir);
    file_put_contents($dir . 'index.php', "<?php\n/*\nTheme Name: Probe\nVersion: 1.0.0\n*/\n");
    file_put_contents($dir . 'functions.php', "<?php\n\$GLOBALS['probe_functions_loaded'] = (\$GLOBALS['probe_functions_loaded'] ?? 0) + 1;\n");
}
osc_set_preference('theme', 'probe');

$set = static function (string $page, string $uri, string $rewrite = '1'): void {
    $_GET                   = $page === '' ? [] : ['page' => $page];
    $_SERVER['REQUEST_URI'] = $uri;
    Params::init();
    osc_set_preference('rewriteEnabled', $rewrite);
};

harness_section('Detecting an API request');
foreach ([
    '?page=api'                       => ['api', '/index.php?page=api', '0', true],
    '/api/v1/listings'                => ['', '/api/v1/listings', '1', true],
    '/api'                            => ['', '/api', '1', true],
    '/api/ with a query'              => ['', '/api/v1/listings?x=1', '1', true],
    '/api/ with friendly URLs off'    => ['', '/api/v1/listings', '0', false],
    'a page called apple'             => ['', '/apple', '1', false],
    'the home page'                   => ['', '/', '1', false],
    'a search page'                   => ['search', '/search', '1', false],
] as $label => [$page, $uri, $rewrite, $expected]) {
    $set($page, $uri, $rewrite);
    pin($label, $expected, osc_is_api_request());
}

harness_section('The theme\'s functions.php');
$GLOBALS['probe_functions_loaded'] = 0;
$set('', '/search');
WebThemes::init();
pin('a page request loads it', 1, $GLOBALS['probe_functions_loaded']);

$GLOBALS['probe_functions_loaded'] = 0;
osc_set_preference('theme', 'probe-two');
$set('api', '/index.php?page=api');
$themes = WebThemes::getInstance();
$load   = new ReflectionMethod('WebThemes', 'loadActive');
$load->setAccessible(true);
$load->invoke($themes);
pin('an API request does not', 0, $GLOBALS['probe_functions_loaded']);
pin('after an API request the theme is still selected', 'probe-two', $themes->getCurrentTheme());

osc_set_preference('theme', 'probe-three');
$set('api', '/index.php?page=api');
api_with_filter('api_theme_functions_enabled', static fn () => true, static fn () => $load->invoke($themes));
pin('a plugin can ask for it with api_theme_functions_enabled', 1, $GLOBALS['probe_functions_loaded']);

exit(harness_result());
