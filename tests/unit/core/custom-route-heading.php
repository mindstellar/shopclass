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
 * A custom route page is headed by its route's title, whether it was opened by its friendly
 * URL or by ?page=custom&route=<id>.
 * Usage: php tests/unit/core/custom-route-heading.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

// A query-form request matches no friendly route, so Rewrite has no title of its own.
$rewrite = Rewrite::getInstance();
$rewrite->addRoute('heading-test', 'heading-test', 'heading-test', 'demo/page.php', false, 'custom', 'custom', 'Downloads');
$rewrite->addRoute('heading-untitled', 'heading-untitled', 'heading-untitled', 'demo/page.php');

$_GET = array('page' => 'custom', 'route' => 'heading-test');
Params::init();
pin('the query form takes the route title', 'Downloads', osc_gui_custom_heading());

$_GET = array('page' => 'custom', 'route' => 'heading-untitled');
Params::init();
pin('a route with no title of its own is "Your account"', 'Your account', osc_gui_custom_heading());

$_GET = array('page' => 'custom', 'route' => 'nope');
Params::init();
pin('so is an unknown route', 'Your account', osc_gui_custom_heading());

exit(harness_result());
