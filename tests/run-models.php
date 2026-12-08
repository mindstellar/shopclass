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
 * Runner for the model characterization tests in tests/models/.
 *
 * Imports struct.sql ONCE into a shared scratch database, then includes every
 * tests/models/<folder>/<name>.php in turn, in name order, truncating all tables between files so each starts
 * from a clean schema. The schema import is the expensive step, so amortising it
 * across the whole suite is what keeps a full run in the tens of seconds instead
 * of repeating a 1-2 second import per model.
 *
 * Each model test file must:
 *   - require tests/lib/boot.php, then tests/lib/scratchdb.php and tests/lib/harness.php
 *   - obtain its admin connection from scratchdb_session('osc_models_<name>')
 *   - seed its own fixtures through the raw seed helpers
 *   - guard its exit so it stays includable:
 *         if (!defined('MODELS_RUNNER')) { exit(harness_result()); }
 *
 * That guard is what lets the same file run standalone during focused work on
 * one model (`php tests/models/<folder>/widget.php`, fresh database, dropped on exit) and
 * as part of the suite here.
 *
 * Usage:  php tests/run-models.php [name | folder/ ...]
 *         A name or a folder/ filters to those model tests.
 * Env:    DRIFT_DB_HOST DRIFT_DB_PORT DRIFT_DB_USER DRIFT_DB_PASS
 *         (default 127.0.0.1:33061 root/root — the throwaway container)
 */

define('MODELS_RUNNER', true);
define('MODELS_RUNNER_DB', 'osc_models_suite');

require_once __DIR__ . '/lib/test-files.php';

test_files_require_clean(__DIR__);
$all = test_files(__DIR__, 'models');
if ($all === array()) {
    fwrite(STDERR, "No model tests found in tests/models/.\n");
    exit(2);
}
$files = test_files_pick_or_exit($all, array_slice($argv, 1), test_files(__DIR__, 'unit'));

// The boot first, so every test runs on core's real helpers.
require_once __DIR__ . '/lib/boot.php';
require_once __DIR__ . '/lib/fresh-request.php';
require_once __DIR__ . '/lib/scratchdb.php';
require_once __DIR__ . '/lib/harness.php';

$admin = scratchdb_bootstrap(MODELS_RUNNER_DB);
scratchdb_create($admin, MODELS_RUNNER_DB);

register_shutdown_function(static function () use ($admin) {
    $admin->query('DROP DATABASE IF EXISTS `' . MODELS_RUNNER_DB . '`');
});

// Model files run in this scope, so the runner's own state uses names no model file uses.
$runnerStart   = microtime(true);
$runnerResults = array();

// A model file that calls exit() outside the MODELS_RUNNER guard ends the whole suite
// where it stands -- and PHP's exit code is the file's own, so the run looks green while
// every later file is skipped. That happened, silently, for 36 of 44 files. The runner
// now names the file it stopped in and fails.
$GLOBALS['runnerCurrent']  = null;
$GLOBALS['runnerFinished'] = false;
register_shutdown_function(static function () {
    if ($GLOBALS['runnerFinished'] || $GLOBALS['runnerCurrent'] === null) {
        return;
    }
    fwrite(STDERR, "\nFAIL  the suite stopped inside the model test " . $GLOBALS['runnerCurrent']
                   . " -- it exits outside the MODELS_RUNNER guard, so every later file was skipped\n");
    exit(1);
});

$runnerFresh = test_fresh_request();

foreach ($files as $name => $file) {
    $GLOBALS['runnerCurrent'] = $name;
    $runnerFresh();
    echo "\n########## $name ##########\n";

    $runnerOkBefore   = $GLOBALS['okCount'];
    $runnerFailBefore = $GLOBALS['failCount'];
    $runnerFileStart  = microtime(true);

    try {
        require $file;
    } catch (Throwable $e) {
        $GLOBALS['failCount']++;
        $GLOBALS['failLabels'][] = "$name: uncaught " . get_class($e) . ' — ' . $e->getMessage();
        echo 'FAIL  ' . $name . ': uncaught ' . get_class($e) . ' — ' . $e->getMessage() . "\n";
    }

    $runnerResults[$GLOBALS['runnerCurrent']] = array(
        'ok'   => $GLOBALS['okCount'] - $runnerOkBefore,
        'fail' => $GLOBALS['failCount'] - $runnerFailBefore,
        'time' => microtime(true) - $runnerFileStart,
    );
}

$GLOBALS['runnerFinished'] = true;

echo "\n########## summary ##########\n";
foreach ($runnerResults as $runnerName => $r) {
    printf("  %-28s %3d passed, %3d failed %6.1fs%s\n", $runnerName, $r['ok'], $r['fail'], $r['time'], $r['fail'] > 0 ? '  <-- FAILED' : '');
}
printf("\n%d files in %.1fs\n", count($files), microtime(true) - $runnerStart);

exit(harness_result());

/* file end: ./tests/run-models.php */
