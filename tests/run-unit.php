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
 * Runs every tests/unit/<folder>/<name>.php in its own PHP process and fails if any fails.
 *
 * Usage:  php tests/run-unit.php [-j N] [name | folder/ ...]   run all (or the named) tests, 4 at a time
 *         php tests/run-unit.php --both-modes [...]  run them as classifieds, then repeat as a shop those
 *                                                    that ask for the site mode
 *         php tests/run-unit.php --database [...]    only the tests that use the database server, to
 *                                                    try another server
 *         php tests/run-unit.php --check             fail if a test file has no docblock
 *                                                    saying what it checks, or no exit() that can
 *                                                    be non-zero (no tests run)
 * Needs the database settings of tests/lib/scratchdb.php for the DB tests.
 */

// Timing tests measure wall-clock budgets, so they run last and one at a time, with nothing else running.
const RUN_ALONE = array('categories-table-ui', 'category-screen', 'category-table');

require_once __DIR__ . '/lib/mode-notes.php';
require_once __DIR__ . '/lib/temp-dir.php';
require_once __DIR__ . '/lib/test-files.php';

$dir = __DIR__;
test_files_require_clean($dir);
$files = test_files($dir, 'unit');
if ($files === array()) {
    fwrite(STDERR, "No unit tests found in tests/unit/.\n");
    exit(2);
}
foreach (RUN_ALONE as $name) {
    if (!isset($files[$name])) {
        fwrite(STDERR, "RUN_ALONE names $name, but there is no tests/unit/<folder>/$name.php. Fix RUN_ALONE in tests/run-unit.php.\n");
        exit(2);
    }
}

$args  = array_slice($argv, 1);
$jobs  = 4;
$names = array();
$check = false;
$both  = false;
$onDb  = false;
for ($i = 0; $i < count($args); $i++) {
    if ($args[$i] === '--check') {
        $check = true;
    } elseif ($args[$i] === '--both-modes') {
        $both = true;
    } elseif ($args[$i] === '--database') {
        $onDb = true;
    } elseif ($args[$i] === '-j' && isset($args[$i + 1])) {
        $jobs = max(1, (int) $args[++$i]);
    } else {
        $names[] = $args[$i];
    }
}

if ($check) {
    // CI runs every file this runner finds, so each one must say what it checks and be able to fail.
    $problems = array();
    foreach ($files as $name => $path) {
        $code  = (string) file_get_contents($path);
        $where = 'tests/unit/' . basename(dirname($path)) . "/$name.php";
        if (!fileDocblock($code)) {
            $problems[] = "$where has no docblock at the top saying what it checks";
        }
        if (!hasFailingExit($code)) {
            $problems[] = "$where has no exit() that can be non-zero, so it could never fail. End it with exit(harness_result());";
        }
    }
    foreach ($problems as $line) {
        fwrite(STDERR, "FAIL  $line\n");
    }
    echo $problems === array() ? 'OK  all ' . count($files) . " tests say what they check and can fail\n" : '';
    exit($problems === array() ? 0 : 1);
}

$picked = test_files_pick_or_exit($files, $names, test_files($dir, 'models'));
if ($onDb) {
    $count  = count($picked);
    $picked = test_files_on_database($picked, $dir);
    printf("%d of %d tests use the database server.\n", count($picked), $count);
    if ($picked === array()) {
        exit(2);
    }
}
$all = array_keys($picked);

test_sweep_temp_dirs();
$notes = $both ? test_mode_notes_start() : null;

$start   = microtime(true);
// Slowest first, by the times the last run left in the system temp folder, so the end is not one long file.
$timesFile = sys_get_temp_dir() . '/shopclass-unit-times.json';
$times     = json_decode((string) @file_get_contents($timesFile), true);
$times     = is_array($times) ? $times : array();
$parallel  = array_values(array_diff($all, RUN_ALONE));
usort($parallel, static fn (string $a, string $b): int => ($times[$b] ?? 0) <=> ($times[$a] ?? 0));
$queue   = array_merge($parallel, array_values(array_intersect($all, RUN_ALONE)));
$running = array();
$failed  = array();
$done    = 0;
$passed  = 0;
$skipped = 0;

$finish = static function (string $name, array $p, int $code) use (&$failed, &$done, &$passed, &$skipped): void {
    $done++;
    $out = $p['out'];
    $why = "exit $code";
    if ($code === 0 && preg_match('/^FAIL  /m', $out) === 1) {
        $why = 'printed FAIL but exited 0';
    } elseif ($code === 0 && preg_match('/^RESULT: \d+ passed, 0 failed$/m', $out) !== 1) {
        $why = 'exited 0 without a RESULT line, so it stopped half way';
    } elseif ($code === 0 && preg_match('/^RESULT: 0 passed/m', $out) === 1) {
        if (preg_match('/^\s*(?:SKIP  |\(skipped: ).*$/m', $out, $m) === 1) {
            $skipped++;
            echo sprintf("skip  %-45s %s\n", $name, trim($m[0]));
            return;
        }
        $why = 'checked nothing';
    } elseif ($code === 0) {
        $passed++;
        $last = trim((string) strrchr(trim($out), "\n"));
        echo sprintf("ok    %-45s %s\n", $name, $last);
        return;
    }
    $failed[$name] = $out;
    echo sprintf("FAIL  %-45s %s\n", $name, $why);
};

while ($queue !== array() || $running !== array()) {
    while ($queue !== array() && count($running) < $jobs) {
        $alone = in_array($queue[0], RUN_ALONE, true);
        if (($alone && $running !== array()) || array_intersect(array_keys($running), RUN_ALONE) !== array()) {
            break;
        }
        $name = array_shift($queue);
        if ($notes !== null) {
            test_mode_note_for($notes, $name);
        }
        $cmd  = array(PHP_BINARY, $files[$name]);
        $proc = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('redirect', 1)), $pipes, dirname($dir));
        stream_set_blocking($pipes[1], false);
        $running[$name] = array('proc' => $proc, 'pipe' => $pipes[1], 'out' => '', 'code' => null, 'at' => microtime(true));
    }
    foreach ($running as $name => &$p) {
        $p['out'] .= (string) stream_get_contents($p['pipe']);
        $st = proc_get_status($p['proc']);
        if (!$st['running']) {
            if ($p['code'] === null) {
                $p['code'] = $st['exitcode'];
            }
            $p['out'] .= (string) stream_get_contents($p['pipe']);
            fclose($p['pipe']);
            proc_close($p['proc']);
            $times[$name] = round(microtime(true) - $p['at'], 2);
            $finish($name, $p, $p['code']);
            unset($running[$name]);
        }
    }
    unset($p);
    usleep(20000);
}

@file_put_contents($timesFile, json_encode($times));
foreach ($failed as $name => $out) {
    echo "\n########## $name ##########\n" . $out . "\n";
}
printf("\n%d files, %d passed, %d failed, %s%.1fs\n", $done, $passed, count($failed), $skipped > 0 ? "$skipped skipped, " : '', microtime(true) - $start);
$left = scratchLeftover();
if ($left !== null && $left > 0) {
    printf("%d osc_* scratch databases of this checkout are left on the test server.\n", $left);
}
$code = $failed === array() ? 0 : 1;
if ($notes !== null) {
    $code = max($code, test_repeat_as_shop(__FILE__, $notes, array('-j', (string) $jobs)));
}
exit($code);

/** How many osc_* databases the test server holds, or null when it cannot be asked. */
function scratchLeftover(): ?int
{
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = @new mysqli(getenv('DRIFT_DB_HOST') ?: '127.0.0.1', getenv('DRIFT_DB_USER') ?: 'root', getenv('DRIFT_DB_PASS') ?: 'root', '', (int) (getenv('DRIFT_DB_PORT') ?: 33061));
    if ($db->connect_errno) {
        return null;
    }
    $lib = __DIR__ . '/lib/scratchdb.php';
    if (is_file($lib)) {
        require_once $lib;
    }
    $tag = function_exists('scratchdb_tag') ? scratchdb_tag() : '';
    $row = $db->query("SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name LIKE 'osc\\_%" . ($tag === '' ? '' : '\\_' . $tag) . "'");

    return $row ? (int) $row->fetch_row()[0] : null;
}

/**
 * Whether the file has an exit() or die() whose argument is not empty, a number or a string:
 * a call or an expression, which can be non-zero.
 */
function hasFailingExit(string $code): bool
{
    $tokens = token_get_all($code);
    $count  = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_EXIT) {
            continue;
        }
        $j = $i + 1;
        while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
            $j++;
        }
        if (($tokens[$j] ?? null) !== '(') {
            continue;
        }
        $depth = 0;
        $arg   = array();
        for (; $j < $count; $j++) {
            $t = $tokens[$j];
            if ($t === '(') {
                $depth++;
                if ($depth === 1) {
                    continue;
                }
            } elseif ($t === ')' && --$depth === 0) {
                break;
            }
            if (!is_array($t) || !in_array($t[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
                $arg[] = $t;
            }
        }
        $constant = $arg === array()
            || (count($arg) === 1 && is_array($arg[0]) && in_array($arg[0][0], array(T_LNUMBER, T_CONSTANT_ENCAPSED_STRING), true));
        if (!$constant) {
            return true;
        }
    }

    return false;
}

/**
 * Whether the file opens with a docblock of its own: one with words in it, before any
 * code but declare(), and not the docblock of a function or class.
 */
function fileDocblock(string $code): bool
{
    $tokens = token_get_all($code);
    $skip   = array(T_WHITESPACE, T_COMMENT, T_OPEN_TAG);
    $i      = 0;
    $count  = count($tokens);
    while ($i < $count && is_array($tokens[$i]) && in_array($tokens[$i][0], $skip, true)) {
        $i++;
    }
    if ($i < $count && is_array($tokens[$i]) && $tokens[$i][0] === T_DECLARE) {
        while ($i < $count && $tokens[$i] !== ';') {
            $i++;
        }
        $i++;
        while ($i < $count && is_array($tokens[$i]) && in_array($tokens[$i][0], $skip, true)) {
            $i++;
        }
    }
    if ($i >= $count || !is_array($tokens[$i]) || $tokens[$i][0] !== T_DOC_COMMENT) {
        return false;
    }
    // A docblock right above a function or class is theirs; a blank line or a comment after it makes it the file's.
    $next = $tokens[$i + 1] ?? null;
    $gap  = is_array($next) && ($next[0] === T_COMMENT || ($next[0] === T_WHITESPACE && substr_count($next[1], "\n") > 1));
    $j    = $i + 1;
    while ($j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], $skip, true)) {
        $j++;
    }
    $owned = !$gap && isset($tokens[$j]) && is_array($tokens[$j])
        && in_array($tokens[$j][0], array(T_FUNCTION, T_FN, T_CLASS, T_FINAL, T_ABSTRACT, T_INTERFACE, T_TRAIT, T_ENUM, T_READONLY), true);

    return preg_match('/[\p{L}\p{N}]/u', $tokens[$i][1]) === 1 && !$owned;
}

/* file end: ./tests/run-unit.php */
