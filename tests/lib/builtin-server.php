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
 * One request to a script run by PHP's built-in server. The CLI keeps no headers, so a test that
 * must see status lines and Set-Cookie runs the code in this server and reads the answer.
 */

require_once __DIR__ . '/mode-notes.php';

/**
 * Get $query from $router and return what came back. The server starts on the first call and is
 * stopped when the test ends.
 *
 * @param string               $router  the script the server runs for every request
 * @param string               $query   the query string, without the question mark
 * @param array<string,string> $headers request headers
 *
 * @return array{status:int,body:string,headers:list<string>}
 */
function test_builtin_get(string $router, string $query = '', array $headers = []): array
{
    static $servers = [];
    if (!isset($servers[$router])) {
        test_note_mode();
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port  = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $proc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['OSC_TEST_LIB' => __DIR__, 'PATH' => (string) getenv('PATH')]
        );
        register_shutdown_function(static function () use ($proc): void {
            proc_terminate($proc);
            proc_close($proc);
        });
        for ($i = 0; $i < 50; $i++) {
            usleep(100000);
            if (@fsockopen('127.0.0.1', $port) !== false) {
                break;
            }
        }
        $servers[$router] = $port;
    }
    $lines = [];
    foreach ($headers as $name => $value) {
        $lines[] = $name . ': ' . $value;
    }
    $ctx  = stream_context_create(['http' => ['ignore_errors' => true, 'header' => implode("\r\n", $lines)]]);
    $body = (string) @file_get_contents('http://127.0.0.1:' . $servers[$router] . '/?' . $query, false, $ctx);
    $list = $http_response_header ?? [];
    preg_match('#^HTTP/\S+ (\d+)#', (string) ($list[0] ?? ''), $m);

    return ['status' => (int) ($m[1] ?? 0), 'body' => $body, 'headers' => array_slice($list, 1)];
}
