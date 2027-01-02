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
 * Pins Plugins::install() and the admin forms that change plugin and alert state.
 *
 * - A plugin left active but not installed (a crash between the two writes) installs on
 *   the next try instead of failing with a generic error forever.
 * - An error thrown by a plugin's install hook comes back as its message.
 * - No admin GET form targets an action that checks CSRF: GET forms carry no token, so
 *   the action rejects every submission.
 *
 * Usage: php tests/unit/market/plugin-install-repair.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

$base = osc_plugins_path();
mkdir($base . 'healthy');
mkdir($base . 'throws');

file_put_contents($base . 'healthy/index.php', '<?php');
file_put_contents(
    $base . 'throws/index.php',
    '<?php Plugins::addHook("install_throws/index.php", function () { throw new Error("needs ext-foo"); });'
);

$lists = static function (): array {
    return array(
        unserialize(osc_active_plugins()),
        unserialize(osc_installed_plugins()),
    );
};

harness_section('a clean install');

pin('install returns true', true, Plugins::install('healthy/index.php'));
pin('the plugin is active and installed', array(array('healthy/index.php'), array('healthy/index.php')), $lists());

harness_section('a plugin stuck active but not installed');

osc_set_preference('active_plugins', serialize(array('healthy/index.php')));
osc_set_preference('installed_plugins', serialize(array()));

pin('install finishes the job', true, Plugins::install('healthy/index.php'));
pin('it is listed once in each list', array(array('healthy/index.php'), array('healthy/index.php')), $lists());
pin('a second install says it is already installed', array('error_code' => 'error_installed'), Plugins::install('healthy/index.php'));

harness_section('an install hook that throws an Error');

pin(
    'the message comes back instead of a fatal',
    array('error_code' => 'custom_error', 'msg' => 'needs ext-foo'),
    Plugins::install('throws/index.php')
);
check('the plugin is not activated', !in_array('throws/index.php', $lists()[0], true));

harness_section('admin GET forms never target a CSRF-checked action');

$checked = array();
foreach (glob(ABS_PATH . 'oc-includes/osclass/classes/controller/admin/CAdmin*.php') as $controller) {
    $page = strtolower(substr(basename($controller, '.php'), 6));
    $src  = (string) file_get_contents($controller);
    preg_match_all("/case\s*\(?\s*'([a-z_]+)'\s*\)?\s*:(.*?)(?=case\s*\(?\s*'|default\s*:|\z)/s", $src, $cases, PREG_SET_ORDER);
    foreach ($cases as $case) {
        if (strpos($case[2], 'osc_csrf_check()') !== false) {
            $checked[$page][$case[1]] = true;
        }
    }
}

$views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABS_PATH . 'oc-admin/themes/modern'));
foreach ($views as $file) {
    if ($file->getExtension() !== 'php' || strpos($file->getPathname(), '/scss/') !== false) {
        continue;
    }
    $src = (string) file_get_contents($file->getPathname());
    preg_match_all('/<form\b[^>]*method\s*=\s*["\']?get[^>]*>(.*?)<\/form>/is', $src, $forms, PREG_SET_ORDER);
    foreach ($forms as $form) {
        preg_match('/name="page"\s+value="([a-z_]+)"/', $form[1], $page);
        preg_match('/name="action"\s+value="([a-z_]*)"/', $form[1], $action);
        if (!$page) {
            continue;
        }
        $rel = substr($file->getPathname(), strlen(ABS_PATH));
        // An empty action is filled in by script, so any checked action on that page could be sent.
        $hits = ($action[1] ?? '') === '' && isset($action[1])
            ? array_keys($checked[$page[1]] ?? array())
            : (isset($checked[$page[1]][$action[1] ?? '']) ? array($action[1]) : array());
        check($rel . ' GET form (page=' . $page[1] . ') targets no CSRF-checked action', $hits === array());
    }
}

harness_section('no admin confirm dialog submits with GET');

// The same trap one level up: these dialogs are built by a helper, so the GET form scan
// above never sees their markup. Every one of them carries an action that changes state.
$dialogs = 0;
foreach ($views as $file) {
    if ($file->getExtension() !== 'php' || strpos($file->getPathname(), '/scss/') !== false) {
        continue;
    }
    $src = (string) file_get_contents($file->getPathname());
    preg_match_all('/osc_admin_confirm_dialog\(/', $src, $calls, PREG_OFFSET_CAPTURE);
    foreach ($calls[0] as $call) {
        $tail = substr($src, $call[1], 2000);
        $end  = strpos($tail, '));');
        $args = $end === false ? $tail : substr($tail, 0, $end);
        $dialogs++;
        check(
            substr($file->getPathname(), strlen(ABS_PATH)) . ' dialog posts',
            !preg_match("/'method'\s*=>\s*'get'/", $args)
        );
    }
}
check('the scan actually found dialogs to check', $dialogs > 5);

harness_section('a finished update stops being announced');
require_once __DIR__ . '/../../lib/fake-key-value.php';

mkdir($base . 'demo');
file_put_contents($base . 'demo/index.php', "<?php\n/*\nPlugin Name: Demo\nVersion: 1.0\n*/\n");
$installer = \mindstellar\market\Installer::forPlugins();
$backup    = new ReflectionMethod($installer, 'backupExisting');
$backup->setAccessible(true);
$backup->invoke($installer, 'demo', $base . 'demo');
file_put_contents($base . 'demo/index.php', "<?php\n/*\nPlugin Name: Demo\nVersion: 2.0\n*/\n");
pin('the header cache holds the newer version', '2.0', osc_plugin_get_info('demo/index.php')['version'] ?? null);
osc_update_check_save('plugins', array('checked' => 1, 'count' => 5, 'to_update' => array('demo'), 'downloaded' => array()));
$done = $installer->rollback('demo');
pin('a rollback succeeds', true, $done['ok']);
pin('...and re-counts the updates', array(0, array()), array(osc_update_check_state('plugins')['count'], osc_update_check_state('plugins')['to_update']));
pin('...after dropping the header cache', '1.0', Plugins::$plugins_infos['demo/index.php']['version'] ?? null);

// An update downloads from the catalog hosts only, so the step after the download runs on its own.
$staged = $base . 'demo-staged';
mkdir($staged);
file_put_contents($staged . '/index.php', "<?php\n/*\nPlugin Name: Demo\nVersion: 3.0\n*/\n");
osc_update_check_save('plugins', array('checked' => 1, 'count' => 5, 'to_update' => array('demo'), 'downloaded' => array()));
$swapped = (new ReflectionMethod($installer, 'swap'))->invoke($installer, 'demo', $base . 'demo', $staged, '3.0');
pin('an update puts the new files in place', array(true, '3.0'), array($swapped['ok'], $swapped['version']));
pin('...and re-counts the updates too', array(0, array()), array(osc_update_check_state('plugins')['count'], osc_update_check_state('plugins')['to_update']));

$core = static function (string $version): bool {
    AdminToolbar::getInstance()->remove_menu('update_core');
    osc_update_check_save('core', array('checked' => 7, 'available' => true, 'package' => array('s_new_version' => $version)));
    osc_admin_toolbar_update_core(true);

    return !empty(osc_update_check_state('core')['available']);
};
pin('a newer core is still announced', true, $core('99.0.0'));
pin('the core badge is dropped once the running version caught up', array(false, 7), array($core(OSCLASS_VERSION), osc_update_check_state('core')['checked']));

exit(harness_result());
