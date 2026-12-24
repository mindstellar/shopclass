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
 * Finds the test files for both runners: tests/unit/<folder>/<name>.php and tests/models/<folder>/<name>.php.
 * The tests folder is an argument, so a test can point it at a temporary tree.
 */

/** Every file that may be under tests/; anything else would not run. Files in lib/ and fixtures/ are not tests. */
const TEST_FILES_ALLOWED = array(
    '~^(unit|models)/[^/]+/[^/]+\.php$~',
    '~^js/[^/]+\.test\.mjs$~',
    '~^(lib|fixtures)/.+(?<!\.test\.mjs)$~',
    '~^(run-unit\.php|run-models\.php|schema-drift\.php|README\.md|[^/]+\.sh)$~',
);

/**
 * Every test of one kind ('unit' or 'models') as name => path, sorted by file name, not by path.
 * Model tests share one process and one database, so this order is the run order.
 *
 * @return array<string, string>
 */
function test_files(string $testsDir, string $kind): array
{
    $files = array();
    foreach (test_files_walk($testsDir . '/' . $kind) as $path) {
        if (preg_match('~^[^/]+/([^/]+)\.php$~', $path, $m)) {
            $files[$m[1]] = $testsDir . '/' . $kind . '/' . $path;
        }
    }
    uasort($files, static fn (string $a, string $b): int => strcmp(basename($a), basename($b)));

    return $files;
}

/**
 * Messages for every file that would not run, empty when the tree is fine.
 *
 * @return list<string>
 */
function test_files_problems(string $testsDir): array
{
    $problems = array();
    $seen     = array();
    foreach (test_files_walk($testsDir) as $path) {
        $allowed = array_filter(TEST_FILES_ALLOWED, static fn (string $shape): bool => preg_match($shape, $path) === 1);
        if ($allowed === array()) {
            $place = 'tests/' . (str_starts_with($path, 'models/') ? 'models' : 'unit') . '/<folder>/<name>.php';
            if (str_starts_with($path, 'js/') || str_ends_with($path, '.test.mjs')) {
                $place = 'tests/js/<name>.test.mjs';
            }
            $problems[] = "tests/$path is not in a place for tests, so it would not run. Move it to $place and fix its ../ paths.";
        } elseif (preg_match('~^(unit|models)/[^/]+/(.+)\.php$~', $path, $m)) {
            $first = $seen[$m[1]][$m[2]] ??= $path;
            if ($first !== $path) {
                $problems[] = "Two $m[1] tests are named $m[2]: tests/$first and tests/$path. Rename one.";
            }
        }
    }

    return $problems;
}

/**
 * Picks tests by argument: a name (with or without .php), a path to a file, or a folder written as
 * `listing/`. A bare word that is both a test and a folder is the test, with a note.
 *
 * @param array<string, string> $all   what test_files() returned for this kind
 * @param list<string>          $args
 * @param array<string, string> $other the same for the other runner, only to say where a name lives
 *
 * @return array{files: array<string, string>, errors: list<string>, notes: list<string>}
 */
function test_files_pick(array $all, array $args, array $other = array()): array
{
    $folders = array();
    foreach ($all as $path) {
        $folders[basename(dirname($path))] = true;
    }
    $folderList = array_keys($folders);
    sort($folderList);

    $picked = array();
    $errors = array();
    $notes  = array();
    foreach ($args as $arg) {
        $name = basename($arg, '.php');
        $dir  = basename(rtrim($arg, '/'));
        if (str_ends_with($arg, '/')) {
            $hit = array_filter($all, static fn (string $p): bool => basename(dirname($p)) === $dir);
            if ($hit === array()) {
                $errors[] = 'No folder ' . $dir . '/. Folders: ' . implode(', ', $folderList) . '.';
            }
        } elseif (isset($all[$name])) {
            $hit = array($name => $all[$name]);
            if (isset($folders[$name])) {
                $notes[] = $name . ' is also a folder: use ' . $name . '/ for all of it';
            }
        } elseif (isset($folders[$dir])) {
            $hit = array_filter($all, static fn (string $p): bool => basename(dirname($p)) === $dir);
        } else {
            $hit      = array();
            $errors[] = 'No test named ' . $name . '. Folders: ' . implode(', ', $folderList) . '.'
                . (isset($other[$name]) ? ' The other runner has a test of that name.' : '');
        }
        $picked += $hit;
    }
    $picked = array_intersect_key($all, $picked);

    return array('files' => $picked, 'errors' => $errors, 'notes' => $notes);
}

/**
 * The tests a runner's arguments name, or all of them without arguments. Prints the notes and errors,
 * and exits 2 when an argument matches nothing.
 *
 * @param array<string, string> $all
 * @param list<string>          $args
 * @param array<string, string> $other
 *
 * @return array<string, string>
 */
function test_files_pick_or_exit(array $all, array $args, array $other): array
{
    if ($args === array()) {
        return $all;
    }
    $pick = test_files_pick($all, $args, $other);
    foreach (array_merge($pick['notes'], $pick['errors']) as $line) {
        fwrite(STDERR, $line . "\n");
    }
    if ($pick['errors'] !== array()) {
        exit(2);
    }

    return $pick['files'];
}

/**
 * The tests that reach the test database server: the file, or a tests/lib file it names, uses
 * lib/scratchdb.php or the DRIFT_DB_* settings. Comments do not count.
 *
 * @param array<string, string> $files
 *
 * @return array<string, string>
 */
function test_files_on_database(array $files, string $testsDir): array
{
    $libs = array();
    foreach (test_files_walk($testsDir . '/lib') as $lib) {
        $libs[basename($lib)] = $testsDir . '/lib/' . $lib;
    }
    $code = array();
    $uses = static function (string $path) use ($libs, &$code): bool {
        $queue = array($path);
        for ($i = 0; $i < count($queue); $i++) {
            $file = $queue[$i];
            $code[$file] ??= php_strip_whitespace($file);
            if (basename($file) === 'scratchdb.php' || str_contains($code[$file], 'DRIFT_DB_')) {
                return true;
            }
            preg_match_all('~[\w-]+\.php\b~', $code[$file], $m);
            foreach (array_intersect_key($libs, array_flip($m[0])) as $lib) {
                if (!in_array($lib, $queue, true)) {
                    $queue[] = $lib;
                }
            }
        }

        return false;
    };

    return array_filter($files, $uses);
}

/**
 * Both runners call this first: prints the problems and exits 2 when the tree has any.
 */
function test_files_require_clean(string $testsDir): void
{
    $problems = test_files_problems($testsDir);
    foreach ($problems as $message) {
        fwrite(STDERR, $message . "\n");
    }
    if ($problems !== array()) {
        exit(2);
    }
}

/** @return list<string> every file under a folder, relative to it, without dot entries and editor backups */
function test_files_walk(string $dir, string $prefix = ''): array
{
    $found = array();
    foreach (is_dir($dir) ? (scandir($dir) ?: array()) : array() as $entry) {
        if ($entry[0] === '.' || str_ends_with($entry, '~')) {
            continue;
        }
        if (is_dir($dir . '/' . $entry)) {
            array_push($found, ...test_files_walk($dir . '/' . $entry, $prefix . $entry . '/'));
        } else {
            $found[] = $prefix . $entry;
        }
    }

    return $found;
}

/* file end: ./tests/lib/test-files.php */
