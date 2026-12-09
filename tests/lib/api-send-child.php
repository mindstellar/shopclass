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
 * Router for PHP's built-in server: sends one API response with Response::send() so a test can read
 * the status line and headers. The body ends with "[cron-checked]" when auto-cron was asked after
 * the answer, and "[after-send]" would show code running after send().
 *
 * With cron=1 it also defines fastcgi_finish_request(), so the jobs run in the tick, which
 * prints "[finished]" before the "[shutdown]" of a shutdown function registered earlier.
 * That function ends with "[nobody]" when the request no longer carries a sign-in, and
 * with "[logged]" when the failed tick was written to the log, "[uncaught]" when it was not caught.
 * The request carries sign-in cookies. Query: cron=1 turns auto-cron on, fail=1 makes the tick throw.
 */

require_once __DIR__ . '/boot.php';
require_once __DIR__ . '/throttle-cache.php';

use mindstellar\api\Response;

test_throttle_cache();
osc_set_preference('auto_cron', isset($_GET['cron']) ? '1' : '0');

// The full run has had its slot, so the tick only has the jobs to run.
_osc_auto_cron_due('tick', 300);
function fastcgi_finish_request(): bool
{
    if (isset($_GET['fail'])) {
        throw new RuntimeException('no worker');
    }
    echo '[finished]';

    return true;
}
$log = tempnam(sys_get_temp_dir(), 'ticklog');
ini_set('error_log', $log);
register_shutdown_function(static function () use ($log): void {
    echo '[shutdown]';
    $logged = (string) @file_get_contents($log);
    echo str_contains($logged, 'api: auto-cron tick failed: no worker') ? '[logged]' : '';
    echo str_contains($logged, 'Uncaught') ? '[uncaught]' : '';
    @unlink($log);
    echo array_intersect(array_keys($_COOKIE), \mindstellar\api\identity\WebIdentity::COOKIES) === [] ? '[nobody]' : '[signed-in]';
});
header('Set-Cookie: queued=1');
header('X-Queued: elsewhere');
ob_start();
echo 'stray output';
ob_start();
echo 'more stray output';

(new Response(403, ['code' => 'insufficient_scope'], ['WWW-Authenticate' => 'Bearer']))->send();
echo '[after-send]';
