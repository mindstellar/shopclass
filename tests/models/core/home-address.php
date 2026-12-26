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
 * With friendly URLs off, an address no page owns is a 404 and not the homepage.
 *
 * Usage: php tests/models/core/home-address.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/site-server.php';

use mindstellar\database\Connection;

$admin = api_admin_boot('osc_models_home_address');
seed_locale($admin, 'en_US', 'English');
Connection::getInstance()->executeScript(scratchdb_install_sql());
$runner = \mindstellar\migration\MigrationRunner::forCore();
$runner->ensureLedger();
$runner->baseline();
$set = static function (string $key, string $value): void {
    osc_set_preference($key, $value);
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$set('osclass_installed', '1');
$set('version', OSCLASS_VERSION);
$set('language', 'en_US');
$set('rewriteEnabled', '0');

// The homepage and a plugin's page say who they are and stop, so no theme is needed.
$dir = test_temp_dir('home-address');
file_put_contents($dir . 'setup.php', '<?php
if (isset($_SERVER["HTTP_X_TEST_SCRIPT"])) {
    $_SERVER["SCRIPT_NAME"] = $_SERVER["HTTP_X_TEST_SCRIPT"];
    Params::init();
}
osc_add_hook("before_html", static function (): void {
    header("X-Test-Page: home");
    exit;
});
osc_add_hook("init_main", static function (): void {
    if (strpos((string) Rewrite::getInstance()->get_raw_request_uri(), "plugin-page") === 0) {
        header("X-Test-Page: plugin");
        exit;
    }
});
');
$site = test_site_server($dir . 'setup.php');
$seen = static function (string $path, array $headers = []) use ($site): array {
    $got = $site($path, [], $headers);

    return [$got['status'], $got['headers']['x-test-page'] ?? ''];
};

harness_section('the homepage');
foreach (['/', '/?utm_source=mail', '/index.php', '/index.php?theme=demo'] as $path) {
    pin("$path is the homepage", [200, 'home'], $seen($path));
}
pin('the folder of index.php is the homepage behind a proxy', [200, 'home'], $seen('/shop/?a=1', ['X-Test-Script' => '/shop/index.php']));
pin('and so is index.php in it', [200, 'home'], $seen('/shop/index.php?a=1', ['X-Test-Script' => '/shop/index.php']));
pin('index.php with a path after it is the homepage', [200, 'home'], $seen('/index.php/extra'));

harness_section('an address no page owns');
foreach (['/index.phpfoo', '/nothing/index.php', '/nothing', '/nothing/333', '/nothing/?a=/index.php', '/favicon-missing.ico'] as $path) {
    pin("$path is a 404", [404, ''], $seen($path));
}
pin('a path below that folder is a 404', [404, ''], $seen('/shop/nothing', ['X-Test-Script' => '/shop/index.php']));

harness_section('addresses other code owns');
pin('a plugin answers its own path on init_main', [200, 'plugin'], $seen('/plugin-page'));
pin('robots.txt is served', 200, $site('/robots.txt')['status']);
pin('the sitemap is served', 200, $site('/sitemap.xml')['status']);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
