<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * ?page=custom&file= opens a file of a plugin that is switched on, and no other.
 *
 * DB-free.  Usage: php tests/unit/market/plugin-file-enabled.php
 */

$base = sys_get_temp_dir() . '/osc-plugin-file-' . getmypid() . '/';
define('PLUGINS_PATH', $base);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

foreach (array('demo', 'off') as $name) {
    mkdir(PLUGINS_PATH . $name, 0777, true);
    file_put_contents(PLUGINS_PATH . "$name/page.php", '<?php');
}
osc_set_preference('active_plugins', serialize(array('demo/index.php')));

function open_plugin_page(string $file): string
{
    $_GET = $_REQUEST = array('page' => 'custom', 'file' => $file);
    Params::init();
    $page = new class () extends CWebCustom {
        public string $answer = '';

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
