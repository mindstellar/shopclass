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
 * Webhooks queued by a page are sent by that page once its response has gone, under FPM or
 * LiteSpeed only, one sender at a time. Each page is a child process (tests/lib/job-after-response-child.php).
 *
 * Usage:  php tests/models/core/job-after-response.php
 *         php tests/run-models.php job-after-response
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\database\Db;
use mindstellar\job\JobQueue;
use mindstellar\job\JobRegistry;
use mindstellar\job\JobWorker;
use mindstellar\webhook\Delivery;
use mindstellar\webhook\Endpoint;
use mindstellar\webhook\Signer;
use mindstellar\webhook\WebhookEndpointStore;

$admin = scratchdb_session('osc_models_job_after_response');
$p     = DB_TABLE_PREFIX;
Preference::getInstance()->replace('api_webhooks_allow_private', '1', 'api', 'BOOLEAN');
$endpoint = (new WebhookEndpointStore())->insert(new Endpoint(WebhookEndpointStore::newId(), 'http://127.0.0.1/hook', ['listing.created'], 'test', true, Signer::newSecret()));

$dir     = test_temp_dir('job-after-response');
$restore = $dir . 'maintenance';
file_put_contents($restore, OSC_MAINTENANCE_RESTORE_MARKER);

/** How many jobs of $type wait, due or not. */
$waiting = static function (string $type) use ($admin, $p): int {
    return (int) $admin->query("SELECT COUNT(*) FROM {$p}t_job_queue WHERE s_type = '" . $admin->real_escape_string($type) . "' AND s_status = 'pending'")->fetch_row()[0];
};

/**
 * One page, on an empty queue. Options as the child takes them; finish defaults to on.
 *
 * @return array{0:string,1:int} what the page printed, and its exit code
 */
$page = static function (array $options = []) use ($admin, $p, $endpoint): array {
    $admin->query('DELETE FROM ' . $p . 't_job_queue');
    $options += ['finish' => true];
    $proc = proc_open(
        [PHP_BINARY, dirname(__DIR__, 2) . '/lib/job-after-response-child.php', ABS_PATH, DB_NAME, $endpoint->id(), json_encode($options)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $out
    );
    $said = stream_get_contents($out[1]) . stream_get_contents($out[2]);

    return [$said, proc_close($proc)];
};

harness_section('under FPM');
[$said, $code] = $page(['autocron' => 'on']);
check('the page body is whole, with its CSRF token, before the response is finished', (bool) preg_match('~<form method="post" action="/">.*name=.CSRFName.*name=.CSRFToken.*</form></body></html>\nfinish\n~s', $said), $said);
pin('the receiver gets the event after the finish call, with the session already closed', [0, "finish\nsent 1 session=" . PHP_SESSION_NONE . "\n"], [$code, substr($said, (int) strpos($said, "finish\n"))]);
pin('it leaves the queue', 0, $waiting(Delivery::TYPE));

pin('with auto-cron off it is sent as well', "finish\nsent 1 session=" . PHP_SESSION_NONE . "\n", strstr($page(['autocron' => 'off'])[0], "finish\n"));

$said = $page(['other' => true])[0];
pin('a due job of another type is left waiting', [false, 1], [str_contains($said, 'other ran'), $waiting('test.other')]);

$said = $page(['events' => 2])[0];
pin('two events in one page are sent by one run', [1, 2, 0], [substr_count($said, "finish\n"), substr_count($said, 'sent '), $waiting(Delivery::TYPE)]);

$said = $page(['events' => 10, 'budget' => 1, 'slow' => 1.1])[0];
pin('a slow receiver stops the run at its budget; the other events wait', [1, 9], [substr_count($said, 'sent '), $waiting(Delivery::TYPE)]);

harness_section('nothing is sent');
foreach ([
    'without FPM or LiteSpeed'          => ['finish' => false],
    'from cron, which runs jobs itself' => ['cron' => true],
    'while a backup is restored'        => ['restore' => $restore],
] as $label => $options) {
    [$said, $code] = $page($options);
    pin($label, [0, false, 1], [$code, str_contains($said, 'sent '), $waiting(Delivery::TYPE)]);
}

$lock = Db::lockName('osc_jobs_', substr(md5(Delivery::TYPE), 0, 12));
check('fixture: another connection holds the sender lock', (int) $admin->query("SELECT GET_LOCK('" . $admin->real_escape_string($lock) . "', 0)")->fetch_row()[0] === 1);
[$said, $code] = $page();
pin('while another request sends, this one sends nothing and the job waits, without an error', [0, "finish\n", 1], [$code, strstr($said, 'finish'), $waiting(Delivery::TYPE)]);
$admin->query("SELECT RELEASE_LOCK('" . $admin->real_escape_string($lock) . "')");

harness_section('run() with a type prefix');
$queue = JobQueue::getInstance();
$ran   = [];
foreach (['test.a', 'test.b'] as $type) {
    JobRegistry::register($type, static function () use (&$ran, $type): void {
        $ran[] = $type;
    });
}
$admin->query('DELETE FROM ' . $p . 't_job_queue');
$queue->enqueue('test.a', []);
$queue->enqueue('test.b', []);
pin('runs only the types that start with it', [1, ['test.a'], 1], [JobWorker::run(5, 20, 'test.a'), $ran, $waiting('test.b')]);
pin('without one every type runs', [1, ['test.a', 'test.b']], [JobWorker::run(5), $ran]);

$queue->enqueue('test.a', []);
JobWorker::useMaintenanceFile($restore);
pin('while a backup is restored a prefix outside the restore runs nothing', [0, 1], [JobWorker::run(5, 20, 'test.a'), $waiting('test.a')]);
JobWorker::useMaintenanceFile(null);
JobRegistry::forget('test.a');
JobRegistry::forget('test.b');

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
