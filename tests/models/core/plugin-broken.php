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
 * A plugin whose own code throws while it is turned on stays off, and one that throws while it is
 * uninstalled is uninstalled all the same. Either way the caller gets the plugin's error.
 *
 * Usage:  php tests/models/core/plugin-broken.php
 *         php tests/run-models.php plugin-broken
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

$db = api_admin_boot('osc_models_plugin_broken');
seed_locale($db);

$base    = osc_plugins_path();
$plugins = array(
    'zz-healthy'   => '<?php',
    'zz-badload'   => '<?php throw new Error("old code");',
    'zz-badgone'   => '<?php throw new Error("old code");',
    'zz-badenable' => '<?php Plugins::addHook("zz-badenable/index.php_enable", function () { throw new Error("no enable"); });',
    'zz-badclean'  => '<?php Plugins::addHook("zz-badclean/index.php_uninstall", function () { throw new Error("no clean-up"); });',
    'zz-badoff'    => '<?php Plugins::addHook("zz-badoff/index.php_disable", function () { throw new Error("no disable"); });
        Plugins::addHook("zz-badoff/index.php_uninstall", function () { $GLOBALS["cleaned"] = true; });',
);
foreach ($plugins as $slug => $code) {
    @mkdir($base . $slug, 0700, true);
    file_put_contents($base . $slug . '/index.php', $code);
}
register_shutdown_function(static function () use ($base, $plugins): void {
    foreach (array_keys($plugins) as $slug) {
        @unlink($base . $slug . '/index.php');
        @rmdir($base . $slug);
    }
});

$healthy = array('zz-healthy/index.php');
$set     = static function (array $active, string $installed) use ($healthy): void {
    osc_set_preference('active_plugins', serialize(array_merge($healthy, $active)));
    osc_set_preference('installed_plugins', serialize(array_merge($healthy, array($installed))));
};
$lists = static function (): array {
    osc_reset_preferences();

    return array(unserialize(osc_active_plugins()), unserialize(osc_installed_plugins()));
};
$thrown = static function (callable $step): ?string {
    try {
        $step();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    return null;
};

harness_section('turning on a plugin that throws');
foreach (array('zz-badload' => 'old code', 'zz-badenable' => 'no enable') as $slug => $message) {
    $path = $slug . '/index.php';
    $set(array(), $path);
    pin("$slug: the caller gets its error", $message, $thrown(static fn () => Plugins::activate($path)));
    pin("$slug: ...it stays off and installed", array($healthy, array_merge($healthy, array($path))), $lists());
}
$set(array(), 'zz-badoff/index.php');
pin('a plugin that loads is turned on', null, $thrown(static fn () => Plugins::activate('zz-badoff/index.php')));
pin('...and listed as on', array_merge($healthy, array('zz-badoff/index.php')), $lists()[0]);

harness_section('turning off a plugin that throws');
pin('the caller gets its error', 'no disable', $thrown(static fn () => Plugins::deactivate('zz-badoff/index.php')));
pin('...and it is off', $healthy, $lists()[0]);

harness_section('uninstalling a plugin that throws');
foreach (array('zz-badgone' => array(false, 'old code'), 'zz-badclean' => array(true, 'no clean-up'), 'zz-badoff' => array(true, 'no disable')) as $slug => [$active, $message]) {
    $path = $slug . '/index.php';
    $set($active ? array($path) : array(), $path);
    pin("$slug: the caller gets its error", $message, $thrown(static fn () => Plugins::uninstall($path)));
    pin("$slug: ...it is off and uninstalled", array($healthy, $healthy), $lists());
}
pin('a failing disable step does not skip the clean-up', true, $GLOBALS['cleaned'] ?? false);

exit(harness_result());
