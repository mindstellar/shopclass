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
 * A real request through oc-load.php: the language prefix is read before the translations load,
 * and the router sees the path without it.
 *
 * Usage: php tests/models/language/request-locale-boot.php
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

$admin = api_admin_boot('osc_models_request_locale_boot');
seed_locale($admin, 'en_US', 'English');
seed_locale($admin, 'es_ES', 'Spanish');
Connection::getInstance()->executeScript(scratchdb_install_sql());
$runner = \mindstellar\migration\MigrationRunner::forCore();
$runner->ensureLedger();
$runner->baseline();
foreach ([
    'osclass_installed' => '1',
    'version'           => OSCLASS_VERSION,
    'language'          => 'en_US',
    'rewriteEnabled'    => '1',
    'rewrite_contact'   => 'contact',
    'language_prefixes' => '{"es_ES":{"p":"es","old":[]}}',
] as $k => $v) {
    osc_set_preference($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();

// Reports what oc-load.php decided, before index.php renders anything.
$dir = test_temp_dir('request-locale-boot');
file_put_contents($dir . 'setup.php', '<?php
header("X-Test-Locale: " . osc_current_user_locale());
header("X-Test-Catalogue: " . (fn () => $this->locale)->call(Translation::getInstance()));
header("X-Test-Page: " . Params::getParamString("page"));
exit;
');
$site = test_site_server($dir . 'setup.php');

$seen = static function (array $got): array {
    return [$got['headers']['x-test-locale'] ?? '', $got['headers']['x-test-catalogue'] ?? '', $got['headers']['x-test-page'] ?? ''];
};
pin('/es/contact is Spanish from the start, and routes to contact', ['es_ES', 'es_ES', 'contact'], $seen($site('/es/contact')));
pin('/contact is the default language', ['en_US', 'en_US', 'contact'], $seen($site('/contact')));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
