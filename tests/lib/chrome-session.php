<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * One headless Chrome per test process, kept open across the browser runs of a test file
 * (tests/lib/chrome-serve.mjs), so each run gets a fresh browser context instead of a cold start.
 * Callers check test_browser() and test_puppeteer() first.
 */

/**
 * Runs $script, an ES module whose default export is async (browserContext, ...$args) and returns
 * text, and returns that text. A run that crashed the browser returns what node printed.
 *
 * @param list<string|int> $args
 * @param list<string>     $flags extra Chrome flags; each set of flags gets its own Chrome
 */
function chrome_session_run(string $script, array $args = array(), array $flags = array()): string
{
    static $open = array();
    $key = implode(' ', $flags);
    if (!isset($open[$key])) {
        $proc = proc_open(array_merge(array('node', __DIR__ . '/chrome-serve.mjs'), $flags), array(array('pipe', 'r'), array('pipe', 'w'), array('redirect', 1)), $pipes);
        if (!is_resource($proc)) {
            return 'node did not start';
        }
        $owner = getmypid();
        register_shutdown_function(static function () use ($proc, $pipes, $owner): void {
            // A forked child runs this too, while its parent still uses the browser.
            if (getmypid() === $owner && is_resource($pipes[0])) {
                fclose($pipes[0]);
                stream_get_contents($pipes[1]);
                proc_close($proc);
            }
        });
        $open[$key] = $pipes;
    }
    $pipes = $open[$key];
    fwrite($pipes[0], json_encode(array('script' => $script, 'args' => array_map('strval', $args))) . "\n");
    $stray = '';
    while (($line = fgets($pipes[1])) !== false) {
        if (str_starts_with($line, '@@osc ')) {
            return (string) (json_decode(substr($line, 6), true)['out'] ?? '');
        }
        $stray .= $line;
    }
    unset($open[$key]);

    return $stray;
}

/**
 * The DOM of $file after $budget virtual milliseconds, as headless Chrome's --virtual-time-budget
 * --dump-dom prints it, at a $width x $height viewport. An empty $timezone keeps this machine's.
 *
 * @param list<string> $flags extra Chrome flags
 */
function chrome_session_dump(string $file, int $width, int $height, int $budget, array $flags = array(), string $timezone = 'UTC'): string
{
    return chrome_session_run(__DIR__ . '/chrome-dump.mjs', array($file, $width, $height, $budget, $timezone), $flags);
}

/* file end: ./tests/lib/chrome-session.php */
