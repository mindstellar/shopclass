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
 * System info > Database, the listing filter index: a fresh install starts with it ready and
 * dated, the Rebuild post checks the token and then queues one job, a second post says it is
 * already building, the status line and its note are printed escaped, the button asks first, and
 * on a demo site the post is refused before the token is checked.
 *
 * Usage:  php tests/models/search/facet-rebuild-screen.php      (standalone, own scratch database)
 *         php tests/run-models.php facet-rebuild-screen   (as part of the suite)
 */

// The runner has OC_ADMIN already, and starts this file in a process of its own: it defines DEMO.
defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\database\Connection;
use mindstellar\migration\MigrationRunner;
use mindstellar\search\FacetIndex;
use mindstellar\security\Demo;

$admin = api_admin_boot('osc_models_facet_rebuild_screen');
$p     = DB_TABLE_PREFIX;
// The data a fresh install writes.
Connection::getInstance()->executeScript(scratchdb_install_sql());
osc_reset_preferences();
osc_set_preference('version', OSCLASS_VERSION);
osc_set_preference('admin_theme', 'modern');
require_once __DIR__ . '/../../lib/admin-shell.php';
test_sign_in_admin(api_admin_seed_admin($admin, 'root'));
$ledger = MigrationRunner::forCore();
$ledger->ensureLedger();
$ledger->baseline();

harness_section('Fresh install');

check('a fresh install seeds the ready flag and the build time', $admin->query("SELECT COUNT(*) FROM {$p}t_preference WHERE s_name = 'facet_ready' AND s_value = '1'")->fetch_row()[0] === '1'
    && (bool) preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) $admin->query("SELECT s_value FROM {$p}t_preference WHERE s_name = 'facet_built_at'")->fetch_row()[0]));

/** One request to the Database tab; a post when $post is not empty. */
function facet_drive(array $post = array(), bool $token = true): array
{
    return test_admin_request(static fn () => (new CAdminTools())->doModel(), 'tools', 'system-info', $post, array('tab' => 'database'), $token);
}

$tab   = osc_admin_base_url(true) . '?page=tools&action=system-info&tab=database';
$count = static fn (string $status = 'pending'): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_type = '" . FacetIndex::JOB_BUILD . "' AND s_status = '$status'")->fetch_row()[0];
$admin->query("DELETE FROM {$p}t_job_queue");

harness_section('The status and the button');

$page = facet_drive()['html'];
check('the index is shown as ready, with its date', str_contains($page, 'Ready, built '));
$xpath = test_html_xpath($page);
check('the button asks first, then the dialog posts facet_rebuild', $xpath->query('//button[@data-osc-dialog-open="#db-facet-dialog"]')->length === 1
    && $xpath->query('//dialog[@id="db-facet-dialog"]//input[@name="facet_rebuild"][@value="1"]')->length === 1);

harness_section('Rebuild');

$r = facet_drive(array('facet_rebuild' => '1'), false);
pin('without the token nothing is queued', array(array('error:Probable invalid request.'), 0), array($r['messages'], $count()));
$r = facet_drive(array('facet_rebuild' => '1'));
pin('with it one rebuild is queued and the tab is shown again', array(array('ok:Rebuild queued.'), $tab, 1), array($r['messages'], $r['redirect'], $count()));
$r = facet_drive(array('facet_rebuild' => '1'));
pin('a second post says it is already building, and leaves one job', array(array('info:Already building.'), 1), array($r['messages'], $count()));
$page = facet_drive()['html'];
check('the tab shows it as building', str_contains($page, 'Building: 0 of'));
$admin->query("UPDATE {$p}t_job_queue SET s_status = 'running'");
$r = facet_drive(array('facet_rebuild' => '1'));
pin('a running build is building too', array(array('info:Already building.'), 0), array($r['messages'], $count()));

harness_section('What a failed build prints');

$admin->query("DELETE FROM {$p}t_job_queue");
$admin->query("UPDATE {$p}t_preference SET s_value = '0' WHERE s_name = 'facet_ready'");
osc_reset_preferences();
$admin->query("INSERT INTO {$p}t_job_queue (s_type, s_status, s_payload, s_last_error, dt_next_run, dt_created) VALUES ('" . FacetIndex::JOB_BUILD . "', 'error', '{\"after\":3}', '<b>Lock</b> wait timeout', NOW(), NOW())");
$page = facet_drive()['html'];
check('the failure is printed escaped', str_contains($page, 'The last build failed: &lt;b&gt;Lock&lt;/b&gt; wait timeout') && !str_contains($page, '<b>Lock</b>'));
check('...with the note that searches use the slower queries', str_contains($page, 'Searches use the slower queries until a rebuild finishes.'));
$admin->query("DELETE FROM {$p}t_job_queue");
$admin->query("UPDATE {$p}t_preference SET s_value = '1' WHERE s_name = 'facet_ready'");
osc_reset_preferences();

harness_section('On a demo site');

define('DEMO', true);
$r = facet_drive(array('facet_rebuild' => '1'), false);
pin('the post is refused as a demo before the token is checked, and nothing is queued', array(array('warning:' . Demo::message()), $tab, 0), array($r['messages'], $r['redirect'], $count()));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
