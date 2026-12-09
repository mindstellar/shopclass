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
 * The Cleanup rules table: it stacks on a phone, each cell with its heading, and carries no
 * fixed width of its own.
 * DB-backed. Usage: php tests/unit/admin/admin-cleanup-page.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

$admin = scratchdb_session('osc_admin_cleanup_page');

require_once ABS_PATH . 'oc-admin/themes/modern/parts/ui.php';

use mindstellar\admin\form\CleanupSettingsScreen;

CleanupSettingsScreen::register();
ob_start();
osc_admin_settings_form(CleanupSettingsScreen::PAGE_ID, CleanupSettingsScreen::formVars());
$html = ob_get_clean();

harness_section('the rules table');
check('the table is drawn', str_contains($html, 'Matching now'));
check('it stacks on a phone', (bool) preg_match('~<table class="table osc-table-stack">~', $html));
check('it carries no inline width', !str_contains($html, 'min-width'));
check('each cell has its heading', substr_count($html, 'data-col-name="Matching now"') >= 7);

harness_section('the tools templates');
$tools = (string) shell_exec('grep -rln "spaced" ' . escapeshellarg(ABS_PATH . 'oc-admin/themes/modern/tools'));
check('no tools template spaces a heading by hand', trim($tools) === '');
check('the screen card is not spaced by hand', !str_contains($html, 'separate-top'));
test_sign_in_admin(seed_admin($admin));
$page = test_admin_request(static fn () => (new CAdminTools())->doModel(), 'tools', 'cleanup')['html'];
check('the lead line carries no icon', str_contains($page, 'Enabled rules run once a day.') && !str_contains($page, 'bi-clock-history'));
exit(harness_result());
