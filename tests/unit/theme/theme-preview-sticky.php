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
 * Pins who may preview a theme, and that the choice lasts for the visit.
 *
 * ?theme= sets the oc_theme cookie, so the theme's own fetches (which carry no ?theme=)
 * render in the same theme. Only an admin may preview, or any visitor on a demo site.
 *
 * DB-free: each request is a real one to the built-in server, which runs this file as its page.
 * Usage:  php tests/unit/theme/theme-preview-sticky.php
 */

if (PHP_SAPI === 'cli-server') {
    $who = explode(' ', (string) ($_SERVER['HTTP_X_TEST'] ?? ''));
    define('OC_ADMIN', in_array('admin-page', $who, true));
    if (in_array('demo', $who, true)) {
        define('DEMO', true);
    }
    require_once __DIR__ . '/../../lib/boot.php';
    foreach (array('storefront', 'glance') as $slug) {
        mkdir(osc_themes_path() . $slug);
        file_put_contents(osc_themes_path() . $slug . '/index.php', "<?php\n/*\nTheme Name: $slug\nVersion: 1.0.0\n*/\n");
    }
    if (in_array('admin', $who, true)) {
        test_sign_in_admin(1);
    }
    WebThemes::init();
    echo osc_current_web_theme();

    return;
}

require_once __DIR__ . '/../../lib/harness.php';

$probe = stream_socket_server('tcp://127.0.0.1:0');
$host  = (string) stream_socket_get_name($probe, false);
fclose($probe);
$null   = array('file', '/dev/null', 'w');
$server = proc_open(array(PHP_BINARY, '-S', $host, __FILE__), array(array('file', '/dev/null', 'r'), $null, $null), $pipes);
register_shutdown_function(static function () use ($server): void {
    proc_terminate($server);
    proc_close($server);
});
for ($i = 0; $i < 100 && @file_get_contents('http://' . $host . '/') === false; $i++) {
    usleep(50000);
}

/** The Set-Cookie lines of the last request. */
$cookies = array();
/** One request: its query, oc_theme cookie and who sends it ('admin', 'demo', 'admin-page'); returns the theme it runs in. */
$request = static function (array $query, ?string $cookie, string $who = '') use ($host, &$cookies): string {
    $headers = "X-Test: $who\r\n" . ($cookie === null ? '' : 'Cookie: oc_theme=' . rawurlencode($cookie) . "\r\n");
    $body    = (string) file_get_contents('http://' . $host . '/?' . http_build_query($query), false, stream_context_create(array('http' => array('header' => $headers))));
    $cookies = array_values(preg_grep('/^Set-Cookie: oc_theme=/i', $http_response_header));

    return $body;
};

harness_section('Outside demo mode only an admin previews');

pin('a visitor asking for a theme gets the active one', 'storefront', $request(array('theme' => 'glance'), null));
pin('a visitor with the cookie gets the active one', 'storefront', $request(array(), 'glance'));
pin('an admin gets the asked theme', 'glance', $request(array('theme' => 'glance'), null, 'admin'));
pin('and the choice is kept in a browser-session cookie', array(1, 1, 0), array(count($cookies), preg_match('/oc_theme=glance;/', $cookies[0] ?? ''), preg_match('/expires|max-age/i', $cookies[0] ?? '')));
pin('the next admin request, with no ?theme=, keeps it', 'glance', $request(array(), 'glance', 'admin'));
pin('asking again for the kept theme', 'glance', $request(array('theme' => 'glance'), 'glance', 'admin'));
pin('does not write the cookie again', array(), $cookies);

harness_section('Ending and refusing a preview');

pin('?theme= with nothing ends it', 'storefront', $request(array('theme' => ''), 'glance', 'admin'));
pin('and deletes the cookie', array(1, 1), array(count($cookies), preg_match('/max-age=0\b/i', $cookies[0] ?? '')));
pin('?theme= with the active theme ends it', 'storefront', $request(array('theme' => 'storefront'), 'glance', 'admin'));
pin('a theme that is not installed is ignored', 'storefront', $request(array('theme' => '../outside'), null, 'admin'));
pin('and writes no cookie', array(), $cookies);
pin('a cookie naming no installed theme is ignored', 'storefront', $request(array(), '../outside', 'admin'));
pin('a list is no theme', 'storefront', $request(array('theme' => array('glance')), null, 'admin'));

pin('the REST API never previews', 'storefront', $request(array('page' => 'api', 'theme' => 'glance'), null, 'admin'));
pin('and writes no cookie on an API answer', array(), $cookies);

harness_section('On a demo site any visitor previews');

pin('a visitor asking for a theme gets it', 'glance', $request(array('theme' => 'glance'), null, 'demo'));
pin('a visitor keeps it on the next request', 'glance', $request(array(), 'glance', 'demo'));
pin('and can end it', 'storefront', $request(array('theme' => ''), 'glance', 'demo'));
pin('a theme that is not installed is still ignored', 'storefront', $request(array('theme' => '../outside'), null, 'demo'));

harness_section('Admin pages leave the preview alone');

pin('an admin page never previews', 'storefront', $request(array('theme' => 'glance'), 'glance', 'admin admin-page'));
pin('and does not touch the cookie', array(), $cookies);

exit(harness_result());

/* file end: ./tests/unit/theme/theme-preview-sticky.php */
