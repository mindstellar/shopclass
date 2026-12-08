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
 * The admin screens refuse a theme or plugin that needs a newer Shopclass: the controllers are
 * driven and the flash message and the saved theme are checked.
 *
 * DB-free.  Usage: php tests/unit/market/admin-compat-gates.php
 */

define('OC_ADMIN', true);
define('OSCLASS_VERSION', '9.9.9');

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

// The toolbar counts comments in the database.
osc_remove_hook('init_admin', '_osc_admin_toolbar_init');
test_sign_in_admin(1);
osc_set_preference('theme', 'oldtheme');
$token = test_csrf_fields();

/** Run one action of an admin controller; returns the messages. */
$drive = static function (string $class, array $query) use ($token): array {
    $_GET = $query + $token;
    Params::init();

    return test_request(static fn () => (new $class())->doModel())['messages'];
};

foreach (array('oldtheme' => '', 'toonew' => "Requires Shopclass: 99.0.0\n") as $theme => $line) {
    mkdir(osc_themes_path() . $theme);
    file_put_contents(osc_themes_path() . $theme . '/index.php', "<?php\n/*\nTheme Name: $theme\n$line*/\n");
}
mkdir(osc_plugins_path() . 'toonew');
file_put_contents(osc_plugins_path() . 'toonew/index.php', "<?php\n/*\nPlugin Name: Too New\nRequires Shopclass: 99.0.0\n*/\nthrow new Error('loaded');\n");

harness_section('activating a theme');
$messages = $drive('CAdminAppearance', array('page' => 'appearance', 'action' => 'activate', 'theme' => 'toonew'));
pin('a theme that needs a newer Shopclass is refused with the reason', array('error:Requires Shopclass 99.0.0 or newer (you have 9.9.9).'), $messages);
pin('...and is not made the theme', 'oldtheme', osc_theme());

harness_section('the plugin install frame');
$messages = $drive('CAdminPlugins', array('page' => 'plugins', 'action' => 'error_plugin', 'plugin' => 'toonew/index.php'));
pin('a plugin that needs a newer Shopclass is refused before its file is loaded', array('error:Requires Shopclass 99.0.0 or newer (you have 9.9.9).'), $messages);

exit(harness_result());
