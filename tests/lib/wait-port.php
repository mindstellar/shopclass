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
 * Wait until something listens on 127.0.0.1:$port, so a test never reads before its PHP server is up.
 * Throws when nothing answers in time, so that test fails and the runner goes on with the next.
 */
function test_wait_for_port(int $port, float $seconds = 5.0): void
{
    $until = microtime(true) + $seconds;
    do {
        $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($conn !== false) {
            fclose($conn);

            return;
        }
        usleep(50000);
    } while (microtime(true) < $until);
    throw new RuntimeException("the test server on 127.0.0.1:$port did not answer within {$seconds}s");
}

/** A free port on 127.0.0.1. */
function test_free_port(): int
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $name  = (string) stream_socket_get_name($probe, false);
    fclose($probe);

    return (int) substr($name, (int) strrpos($name, ':') + 1);
}
