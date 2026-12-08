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
 * Pins osc_admin_plugin_page(): a plugin declares a route screen's header once, and the
 * plugin view reads it back for that route only.
 * Usage:  php tests/unit/admin/admin-plugin-page.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

harness_section('declaring a plugin screen\'s header');

pin('a route that declared nothing reads empty', array(), osc_admin_plugin_page('acme-records'));
$opts = array('title' => 'Records', 'help' => 'What it is for.', 'actions' => array(array('icon' => 'bi-plus-circle-fill', 'url' => '#', 'title' => 'Add')));
osc_admin_plugin_page('acme-records', $opts);
pin('a declared route reads back what it declared', $opts, osc_admin_plugin_page('acme-records'));
pin('and another route is not touched', array(), osc_admin_plugin_page('acme-other'));

// The shell's footer is empty; this one can be seen.
file_put_contents(AdminThemes::getInstance()->getCurrentThemePath() . 'parts/footer.php', '[footer]');
$plugin = osc_plugins_path() . 'acme.php';
file_put_contents($plugin, '<div class="acme-own"><b>mine</b></div>');
View::getInstance()->_exportVariableToView('file', $plugin);
$_GET = array('page' => 'plugins', 'route' => 'acme-records');
Params::init();
$html = html_of(static fn () => osc_current_admin_theme_path('plugins/view.php'));
check('the plugin view reads it for the current route', str_contains($html, 'Records') && str_contains($html, 'title="Add"'), $html);

harness_section('the plugin view\'s wrapper');
check('the plugin output sits inside a plain .theme-files', strpos($html, '<div class="theme-files"><div class="acme-own"><b>mine</b></div></div>') !== false, $html);
check('between the header and the footer', preg_match('#Records.*<div class="theme-files">.*</div>\[footer\]$#s', $html) === 1, $html);
check('no HTML comment is printed', strpos($html, '<!--') === false, $html);

exit(harness_result());
