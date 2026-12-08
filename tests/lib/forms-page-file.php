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
 * Writes the Forms screen test page to a file, for the node tests.
 * Usage: php tests/lib/forms-page-file.php out.html [driver.js] [fields] [empty]
 */

declare(strict_types=1);

define('ABS_PATH', dirname(__DIR__, 2) . '/');
define('OC_ADMIN', true);
error_reporting(E_ALL & ~E_DEPRECATED);

require_once ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/harness.php';
require_once __DIR__ . '/stubs.php';
require_once __DIR__ . '/forms-browser.php';

file_put_contents((string) $argv[1], forms_browser_page(array('fields' => ($argv[3] ?? '') === 'fields', 'empty' => ($argv[4] ?? '') === 'empty') + (isset($argv[2]) && $argv[2] !== '' ? array('driver' => $argv[2]) : array())));
