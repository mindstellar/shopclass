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
 * Temporary folders for tests. boot.php loads it; run-unit.php removes what a killed run left.
 */

/**
 * A new empty folder, with a trailing slash. It is removed when this process ends.
 */
function test_temp_dir(string $name): string
{
    $dir = sys_get_temp_dir() . '/osc-test-' . $name . '-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $owner = getmypid();
    register_shutdown_function(static function () use ($dir, $owner): void {
        // A forked child runs this too, while its parent still uses the folder.
        if (getmypid() === $owner) {
            test_remove_dir($dir);
        }
    });

    return $dir . '/';
}

/**
 * Remove a folder and what is in it. A link is removed, never followed.
 */
function test_remove_dir(string $dir): void
{
    $dir = rtrim($dir, '/');
    if (is_link($dir) || !is_dir($dir)) {
        return;
    }
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
        $path = $dir . '/' . $entry;
        is_dir($path) && !is_link($path) ? test_remove_dir($path) : unlink($path);
    }
    rmdir($dir);
}

/**
 * Remove the folders of tests that were killed, so they could not clean up.
 */
function test_sweep_temp_dirs(): void
{
    foreach (function_exists('posix_kill') ? glob(sys_get_temp_dir() . '/osc-test-*', GLOB_ONLYDIR) ?: [] : [] as $dir) {
        if (preg_match('~-(\d+)-[0-9a-f]{8}$~', $dir, $m) === 1 && fileowner($dir) === posix_geteuid() && !posix_kill((int) $m[1], 0)) {
            test_remove_dir($dir);
        }
    }
}

/* file end: ./tests/lib/temp-dir.php */
