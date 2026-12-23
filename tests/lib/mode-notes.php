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
 * For `--both-modes`: which tests ask for the site mode, so the shop run repeats only those.
 * A runner names a file in OSC_TEST_MODE_NOTE before each test; the test makes it when it asks.
 */

/**
 * Note that this test depends on the site mode. The settings call it; a test that runs the site
 * in a PHP process without lib/boot.php calls it itself.
 */
function test_note_mode(): void
{
    $file = (string) getenv('OSC_TEST_MODE_NOTE');
    if ($file === '') {
        return;
    }
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8) as $frame) {
        // Every start of core comes here; it says nothing about the test.
        if (($frame['class'] ?? '') === \mindstellar\api\serializer\EventData::class && $frame['function'] === 'listen') {
            return;
        }
    }
    touch($file);
}

/** Start a classifieds run that keeps notes, in a folder removed when this process ends. */
function test_mode_notes_start(): string
{
    putenv('OSC_TEST_SITE_MODE');

    return test_temp_dir('mode-notes');
}

/** Name the test about to run in this process or the next one started. */
function test_mode_note_for(string $dir, string $test): void
{
    putenv('OSC_TEST_MODE_NOTE=' . $dir . $test);
}

/**
 * Repeat the noted tests with the site in shop mode.
 *
 * @param string[] $options runner options to pass on
 *
 * @return int exit code
 */
function test_repeat_as_shop(string $runner, string $dir, array $options = []): int
{
    $tests = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    putenv('OSC_TEST_MODE_NOTE');
    printf("\n%d tests depend on the site mode. They run again in shop mode.\n", count($tests));
    if ($tests === []) {
        return 0;
    }
    putenv('OSC_TEST_SITE_MODE=shop');
    passthru(implode(' ', array_map('escapeshellarg', array_merge([PHP_BINARY, $runner], $options, $tests))), $code);

    return $code;
}
