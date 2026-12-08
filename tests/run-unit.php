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
 *         php tests/run-unit.php --check             fail if a test file has no docblock
 *                                                    saying what it checks (no tests run)
 * Needs the database settings of tests/lib/scratchdb.php for the DB tests.
 */

// Timing tests measure wall-clock budgets, so they run last and one at a time, with nothing else running.
const RUN_ALONE = array('categories-table-ui', 'category-screen', 'category-table');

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
for ($i = 0; $i < count($args); $i++) {
    if ($args[$i] === '--check') {
        $check = true;
    } elseif ($args[$i] === '-j' && isset($args[$i + 1])) {
        $jobs = max(1, (int) $args[++$i]);
    } else {
        $names[] = $args[$i];
    }
}

if ($check) {
    // CI runs every file this runner finds, so the check is that each one says what it checks.
    $missing = array();
    foreach ($files as $name => $path) {
        if (!fileDocblock((string) file_get_contents($path))) {
            $missing[] = $name;
        }
    }
    foreach ($missing as $name) {
        fwrite(STDERR, "FAIL  tests/unit/" . basename(dirname($files[$name])) . "/$name.php has no docblock at the top saying what it checks\n");
    }
    echo $missing === array() ? 'OK  all ' . count($files) . " tests say what they check\n" : '';
    exit($missing === array() ? 0 : 1);
}

$all = array_keys(test_files_pick_or_exit($files, $names, test_files($dir, 'models')));

$start   = microtime(true);
$queue   = array_merge(array_values(array_diff($all, RUN_ALONE)), array_values(array_intersect($all, RUN_ALONE)));
$running = array();
$failed  = array();
$done    = 0;
$passed  = 0;

$finish = static function (string $name, array $p, int $code) use (&$failed, &$done, &$passed): void {
    $done++;
    $out = $p['out'];
    if ($code === 0) {
        $passed++;
        $last = trim((string) strrchr(trim($out), "\n"));
        echo sprintf("ok    %-45s %s\n", $name, $last);
        return;
    }
    $failed[$name] = $out;
    echo sprintf("FAIL  %-45s exit %d\n", $name, $code);
};

while ($queue !== array() || $running !== array()) {
    while ($queue !== array() && count($running) < $jobs) {
        $alone = in_array($queue[0], RUN_ALONE, true);
        if (($alone && $running !== array()) || array_intersect(array_keys($running), RUN_ALONE) !== array()) {
            break;
        }
        $name = array_shift($queue);
        $cmd  = array(PHP_BINARY, $files[$name]);
        $proc = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('redirect', 1)), $pipes, dirname($dir));
        stream_set_blocking($pipes[1], false);
        $running[$name] = array('proc' => $proc, 'pipe' => $pipes[1], 'out' => '', 'code' => null);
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
            $finish($name, $p, $p['code']);
            unset($running[$name]);
        }
    }
    unset($p);
    usleep(20000);
}

foreach ($failed as $name => $out) {
    echo "\n########## $name ##########\n" . $out . "\n";
}
printf("\n%d files, %d passed, %d failed, %.1fs\n", $done, $passed, count($failed), microtime(true) - $start);
exit($failed === array() ? 0 : 1);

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
