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

require_once __DIR__ . '/../../lib/builtin-server.php';

// Each answer is a real request to PHP's built-in server; the CLI keeps no headers.
$send  = __DIR__ . '/../../lib/api-send-child.php';
$front = __DIR__ . '/../../lib/front-run-child.php';
$body  = '{"code":"insufficient_scope"}';
$in    = ['Cookie' => 'oc_userId=10; oc_userSecret=s'];

harness_section('API path ticks auto-cron after sending');

$on = test_builtin_get($send, 'cron=1', $in);
pin('send() ticks after the body is written, runs the jobs there, and ends the script', $body . '[cron-checked][finished][shutdown][nobody]', $on['body']);
check('the jobs run before a shutdown function registered earlier, so the tick is not left to shutdown', strpos($on['body'], '[finished]') < strpos($on['body'], '[shutdown]'));
pin('the answer itself is unchanged by the tick', 403, $on['status']);
pin('a failing tick cannot change the response', [403, $body . '[cron-checked][shutdown][logged][nobody]'], (static fn (array $r): array => [$r['status'], $r['body']])(test_builtin_get($send, 'cron=1&fail=1', $in)));
pin('the tick runs as nobody, not as the caller', $body . '[shutdown][nobody]', test_builtin_get($send, '', $in)['body']);
pin('the front controller asks the same entry after the page', '[page][cron-checked][end][signed-in]', test_builtin_get($front, 'page=acme&cron=1', $in)['body']);
pin('with auto-cron off nothing is asked, after the page or after the answer', ['[page][end][signed-in]', $body . '[shutdown][nobody]'], [
    test_builtin_get($front, 'page=acme', $in)['body'],
    test_builtin_get($send, '', $in)['body'],
]);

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
