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
 * Maintenance lockout defaults on (missing pref ⇒ 503) so existing sites and
 * the upgrade path that touches `.maintenance` keep taking the public site
 * down. Only an explicit `'0'` is a soft banner. The saved message is plain
 * text, not HTML.
 *
 * DB-free. Usage:  php tests/unit/core/maintenance-mode.php
 */

require_once dirname(__DIR__, 3) . '/oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../../oc-includes/osclass/helpers/hMaintenance.php';
require_once __DIR__ . '/../../lib/harness.php';

$GLOBALS['okCount']    = 0;
$GLOBALS['failCount']  = 0;
$GLOBALS['failLabels'] = array();

harness_section('lockout pref defaults on');
check('null is on', osc_maintenance_lockout_from_pref(null) === true);
check('false is on', osc_maintenance_lockout_from_pref(false) === true);
check('empty string is on', osc_maintenance_lockout_from_pref('') === true);
check('whitespace is on', osc_maintenance_lockout_from_pref('  ') === true);
check('1 is on', osc_maintenance_lockout_from_pref('1') === true);
check('true string is on', osc_maintenance_lockout_from_pref('true') === true);
check('explicit 0 is off', osc_maintenance_lockout_from_pref('0') === false);
check('integer 0 is off', osc_maintenance_lockout_from_pref(0) === false);
check('padded 0 is off', osc_maintenance_lockout_from_pref(' 0 ') === false);

harness_section('503 vs banner vs CLI');
check(
    'lockout 503s the public site',
    osc_maintenance_should_lockout_request(true, true, false, false) === true
);
check(
    'soft banner does not 503',
    osc_maintenance_should_lockout_request(true, false, false, false) === false
);
check(
    'admins never 503',
    osc_maintenance_should_lockout_request(true, true, true, false) === false
);
check(
    'CLI cron is not 503d',
    osc_maintenance_should_lockout_request(true, true, false, true) === false
);
check(
    'no file means no lockout',
    osc_maintenance_should_lockout_request(false, true, false, false) === false
);

check(
    'upgrade 503s even with lockout off',
    osc_maintenance_should_lockout_request(true, false, false, false, true) === true
);
check(
    'upgrade 503s CLI too',
    osc_maintenance_should_lockout_request(true, false, false, true, true) === true
);
check(
    'admins pass during upgrade',
    osc_maintenance_should_lockout_request(true, true, true, false, true) === false
);

harness_section('upgrade marker');
$markerFile = tempnam(sys_get_temp_dir(), 'osc-maint');
file_put_contents($markerFile, '');
check('empty file is not an upgrade', osc_maintenance_is_upgrading($markerFile) === false);
file_put_contents($markerFile, OSC_MAINTENANCE_UPGRADE_MARKER);
check('marker file is an upgrade', osc_maintenance_is_upgrading($markerFile) === true);
unlink($markerFile);
check('missing file is not an upgrade', osc_maintenance_is_upgrading($markerFile) === false);

harness_section('restore marker');
$restoreFile = tempnam(sys_get_temp_dir(), 'osc-maint');
file_put_contents($restoreFile, OSC_MAINTENANCE_RESTORE_MARKER);
check('marker file is a restore', osc_maintenance_is_restoring($restoreFile) === true);
check('...not an upgrade', osc_maintenance_is_upgrading($restoreFile) === false);
$locks = osc_maintenance_locks_everyone($restoreFile);
check('restore 503s visitors even with lockout off', osc_maintenance_should_lockout_request(true, false, false, false, $locks) === true);
check('restore 503s CLI too', osc_maintenance_should_lockout_request(true, false, false, true, $locks) === true);
check('admins pass during a restore', osc_maintenance_should_lockout_request(true, true, true, false, $locks) === false);
file_put_contents($restoreFile, '');
check('a plain maintenance file does not lock out CLI', osc_maintenance_should_lockout_request(true, true, false, true, osc_maintenance_locks_everyone($restoreFile)) === false);
unlink($restoreFile);
check('the front controller locks out on either marker', strpos((string) file_get_contents(__DIR__ . '/../../../oc-includes/classes/core/routing/FrontController.php'), "osc_maintenance_locks_everyone(ABS_PATH . '.maintenance')") !== false);

harness_section('message sanitizer');
pin('plain text kept', 'Back soon', osc_sanitize_maintenance_message('  Back soon  '));
pin('tags stripped', 'Back soon', osc_sanitize_maintenance_message('<b>Back soon</b>'));
// strip_tags() removes the tags, not the text between them. XSS is stopped
// at render by osc_esc_html(), not by trying to parse script contents here.
pin('script tags stripped, text kept', 'alert(1)hello', osc_sanitize_maintenance_message('<script>alert(1)</script>hello'));
pin('array rejected', '', osc_sanitize_maintenance_message(array('x')));
pin('null rejected', '', osc_sanitize_maintenance_message(null));
$long = str_repeat('a', OSC_MAINTENANCE_MESSAGE_MAX + 20);
pin(
    'capped at ' . OSC_MAINTENANCE_MESSAGE_MAX,
    OSC_MAINTENANCE_MESSAGE_MAX,
    strlen(osc_sanitize_maintenance_message($long))
);
pin('empty after tags', '', osc_sanitize_maintenance_message('<p></p>'));

harness_section('turning it on and off');
$purged = array();
function osc_purge_page_cache($why)
{
    $GLOBALS['purged'][] = $why;
}
$flag = sys_get_temp_dir() . '/osc-maintenance-' . getmypid();
@unlink($flag);
check('on writes the file', osc_maintenance_set(true, $flag) && is_file($flag));
check('off removes it', osc_maintenance_set(false, $flag) && !is_file($flag));
pin('each change clears the page cache', array('maintenance', 'maintenance'), $purged);
check('off with no file reports the failure, and clears nothing', !osc_maintenance_set(false, $flag) && count($purged) === 2);
check('on in a folder that does not exist reports the failure', !osc_maintenance_set(true, $flag . '/missing/.maintenance'));

exit(harness_result());
