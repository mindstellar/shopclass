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
 * An API response ends in exit, so it never reaches index.php's auto-cron. Response::send()
 * hands the shared auto-cron entry a tick once the answer is out, and that entry does
 * nothing when auto-cron is off.  Usage:  php tests/unit/api/api-auto-cron.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

$response = (string) file_get_contents(__DIR__ . '/../../../oc-includes/classes/api/Response.php');
$index    = (string) file_get_contents(__DIR__ . '/../../../oc-includes/classes/core/routing/FrontController.php');

harness_section('API path ticks auto-cron after sending');

$send = substr($response, (int) strpos($response, 'public function send('));
$send = substr($send, 0, (int) strpos($send, 'private function setHeader'));
$echo = strpos($send, "echo \$out['body']");
$flush = strpos($send, 'flush();');
$tick = strpos($send, 'self::tickAutoCron()');
$exit = strpos($send, 'exit;');
check(
    'send() ticks after the body is written and flushed, before exit',
    $echo !== false && $flush > $echo && $tick > $flush && $exit > $tick
);
check(
    'the tick calls the shared entry with the response marked as sent',
    preg_match('/osc_auto_cron_dispatch\(true\)/', $response) === 1
);
check(
    'a failing tick is caught and cannot change the response',
    preg_match('/try\s*\{[^}]*osc_auto_cron_dispatch\(true\);\s*\}\s*catch\s*\(\\\\Throwable/', $response) === 1
);
check(
    'the tick runs as nobody, not as the caller',
    preg_match('/WebIdentity::forget\(\);\s*osc_auto_cron_dispatch\(true\)/', $response) === 1
);
check('the front controller uses the same entry', strpos($index, 'osc_auto_cron_dispatch();') !== false);
check('the throttle lives only in the shared function', strpos($index, 'autocron_tick') === false);

harness_section('shared entry does nothing when auto-cron is off');

osc_set_preference('auto_cron', '0');
osc_auto_cron_dispatch(true);
check('off: returns before the throttle, cache or cron are touched', _osc_auto_cron_due('jobs', 60));

// The full run had its slot a moment ago, so a tick has only the jobs slot to take.
unlink(_osc_auto_cron_stamp(osc_uploads_path(), 'jobs'));
_osc_auto_cron_due('tick', 300);
osc_set_preference('auto_cron', '1');
osc_auto_cron_dispatch(true);
check('on: the tick takes the throttle slot', !_osc_auto_cron_due('jobs', 60));

exit(harness_result());
