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

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

// A visitor's request to a site in maintenance, run in a child process: the 503 page ends it.
if (getenv('OSC_TEST_MAINTENANCE_VISIT') !== false) {
    osc_set_preference(OSC_MAINTENANCE_PREF_LOCKOUT, '0', OSC_MAINTENANCE_PREF_SECTION);
    file_put_contents(ABS_PATH . '.maintenance', getenv('OSC_TEST_MAINTENANCE_VISIT'));
    register_shutdown_function(static function (): void {
        echo "\nstatus:" . http_response_code();
    });
    $_GET = array('page' => 'nonsense');
    Params::init();
    \mindstellar\routing\FrontController::run(false);
    exit;
}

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
$visit = static function (string $marker): string {
    $out = (string) shell_exec('OSC_TEST_MAINTENANCE_VISIT=' . escapeshellarg($marker) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>&1');

    return preg_match('/status:(\d+)$/', $out, $m) === 1 ? $m[1] : $out;
};
pin('the front controller answers a visitor 503 during a restore, with lockout off', '503', $visit(OSC_MAINTENANCE_RESTORE_MARKER));
pin('...and during an upgrade', '503', $visit(OSC_MAINTENANCE_UPGRADE_MARKER));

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
/** Why the page cache was to be cleared since the last call. */
$purged = static function (): array {
    $why = $GLOBALS['osc_page_cache_purge'] ?? array();
    unset($GLOBALS['osc_page_cache_purge']);

    return $why;
};
$flag = test_temp_dir('maintenance') . '.maintenance';
check('on writes the file', osc_maintenance_set(true, $flag) && is_file($flag));
$on = $purged();
check('off removes it', osc_maintenance_set(false, $flag) && !is_file($flag));
pin('each change clears the page cache', array(array('maintenance'), array('maintenance')), array($on, $purged()));
check('off with no file reports the failure, and clears nothing', !osc_maintenance_set(false, $flag) && $purged() === array());
check('on in a folder that does not exist reports the failure', !osc_maintenance_set(true, $flag . '/missing/.maintenance'));

exit(harness_result());
