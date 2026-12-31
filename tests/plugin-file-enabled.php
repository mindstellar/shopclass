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
 * ?page=custom&file= opens a file of a plugin that is switched on, and no other.
 *
 * DB-free.  Usage: php tests/plugin-file-enabled.php
 */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_NOTICE);

$base = sys_get_temp_dir() . '/osc-plugin-file-' . getmypid() . '/';
define('ABS_PATH', dirname(__DIR__) . '/');
define('OSC_DEBUG', false);
define('PLUGINS_PATH', $base);
define('THEMES_PATH', $base . 'themes/');

require ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/lib/harness.php';
require_once __DIR__ . '/lib/stubs.php';

function osc_plugins_path()
{
    return PLUGINS_PATH;
}
function osc_themes_path()
{
    return THEMES_PATH;
}
function osc_theme()
{
    return 'none';
}
function osc_theme_route_file($file, $fromRoute)
{
    return null;
}
function osc_render_target($file)
{
    return null;
}
function osc_locate_template($templates, $type)
{
    return $templates[0];
}

foreach (array('demo', 'off') as $name) {
    mkdir(PLUGINS_PATH . $name, 0777, true);
    file_put_contents(PLUGINS_PATH . "$name/page.php", '<?php');
}
$enabled = new ReflectionProperty(Plugins::class, 'enabled');
if (PHP_VERSION_ID < 80100) {
    $enabled->setAccessible(true);
}
$enabled->setValue(null, array('demo/index.php'));

function open_plugin_page(string $file): string
{
    $_GET = $_REQUEST = array('page' => 'custom', 'file' => $file);
    Params::init();
    $page = new class () extends CWebCustom {
        public $answer = '';

        public function __construct()
        {
        }

        public function do404()
        {
            $this->answer = '404';
        }

        public function doView($file)
        {
            $this->answer = 'page';
        }
    };
    $page->doModel();

    return $page->answer;
}
pin('a plugin that is on opens', 'page', open_plugin_page('demo/page.php'));
pin('a switched-off plugin stays closed', '404', open_plugin_page('off/page.php'));
pin('in another spelling too', '404', open_plugin_page('./off//page.php'));

foreach (array('demo', 'off') as $name) {
    unlink(PLUGINS_PATH . "$name/page.php");
    rmdir(PLUGINS_PATH . $name);
}
rmdir(PLUGINS_PATH);

exit(harness_result());
