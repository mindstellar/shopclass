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
 * The Version page names the version once: the page heading carries it, the changelog
 * box does not repeat it.
 * Usage: php tests/unit/admin/admin-version-page.php
 */

define('OC_ADMIN', true);
define('OSCLASS_VERSION', '9.9.9');

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

$html = html_of(static fn () => osc_current_admin_theme_path('tools/version.php'));

harness_section('the version page');
[$header, $body] = explode('<div class="osc-body', $html, 2) + array('', '');
check('the page heading carries the version', str_contains($header, 'Shopclass 9.9.9'), $header);
check('the changelog box adds no second heading with it', !str_contains($body, 'Shopclass 9.9.9'));
check('the changelog sits in a body and a panel', str_contains($html, 'osc-body') && str_contains($html, 'osc-panel') && !str_contains($html, "class=\"widget-box"));
check('the changelog is drawn', str_contains($html, '<h3>') || str_contains($html, '<h4>'));
exit(harness_result());
