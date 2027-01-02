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
 * How auto-cron runs its work at the end of a page. Under FPM it runs in the same process after
 * the response, bounded by the schedule window: cron.php every five minutes, due jobs every
 * minute in between. Where nothing can detach the page, only the full run asks the site for
 * page=cron. Each page is a child process; a local server takes the site's own request.
 *
 * Usage:  php tests/models/core/autocron-run.php
 *         php tests/run-models.php autocron-run
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\job\JobWorker;

$admin = scratchdb_session('osc_models_autocron_run');
Preference::getInstance()->replace('auto_cron', '1');

$dir  = test_temp_dir('autocron-run');
$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr((string) stream_socket_get_name($sock, false), strrpos((string) stream_socket_get_name($sock, false), ':') + 1);
fclose($sock);
file_put_contents($dir . 'router.php', '<?php file_put_contents(' . var_export($dir . 'asked.log', true) . ', http_build_query($_REQUEST) . "\n", FILE_APPEND);');
$server = proc_open(array(PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . 'router.php'), array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
register_shutdown_function(static fn () => proc_terminate($server));
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
    usleep(20000);
}

/**
 * One page with auto-cron on. $detach: the SAPI can finish the response early. $tick and $jobs:
 * seconds since the full run and the jobs run last took their slot, null for never.
 *
 * @return array{0:string,1:string} what the page printed, and what the site was asked for
 */
$page = static function (bool $detach, ?int $tick, ?int $jobs) use ($dir, $port, $admin): array {
    @unlink($dir . 'asked.log');
    $admin->query('DELETE FROM ' . DB_TABLE_PREFIX . 't_job_queue');
    // This site, which outlives the page: cron runs after the page's own shutdown work.
    $code = 'define("ABS_PATH", ' . var_export(ABS_PATH, true) . '); define("WEB_PATH", "http://127.0.0.1:' . $port . '/");'
        . ' require ' . var_export(dirname(__DIR__, 2) . '/lib/boot.php', true) . ';'
        . ' require ' . var_export(dirname(__DIR__, 2) . '/lib/scratchdb.php', true) . ';'
        . ' scratchdb_bootstrap(' . var_export(DB_NAME, true) . '); scratchdb_register_services();'
        // Local fake: the FPM call that sends the response and lets the script go on.
        . ($detach ? ' function fastcgi_finish_request(): bool { echo "finish\n"; return true; }' : '')
        . ' foreach (array("tick" => ' . var_export($tick, true) . ', "jobs" => ' . var_export($jobs, true) . ') as $name => $age) {'
        . '   $age === null ? @unlink(_osc_auto_cron_stamp(osc_uploads_path(), $name)) : touch(_osc_auto_cron_stamp(osc_uploads_path(), $name), time() - $age); }'
        . ' osc_add_hook("cron", static function (): void { echo "cron\n"; });'
        . ' osc_job_register_handler("test.autocron", static function (): void { echo "job limit=" . ini_get("max_execution_time") . " abort=" . ignore_user_abort() . "\n"; });'
        . ' osc_job_enqueue("test.autocron");'
        . ' osc_auto_cron_dispatch();'
        . ' echo "page\n";';
    $proc = proc_open(array(PHP_BINARY, '-r', $code), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $out);
    $said = stream_get_contents($out[1]) . stream_get_contents($out[2]);
    proc_close($proc);
    // The page sent its request before it ended, and the one server answers in turn, so a
    // request sent now is logged after every request of the page.
    static $n = 0;
    $marker = 'marker=' . ++$n;
    @file_get_contents('http://127.0.0.1:' . $port . '/?' . $marker, false, stream_context_create(array('http' => array('timeout' => 10))));
    $asked = (string) @file_get_contents($dir . 'asked.log');
    $at    = strpos($asked, $marker . "\n");

    return array($said, $at === false ? 'the marker never came back' : substr($asked, 0, $at));
};

$job = 'job limit=' . JobWorker::SCHEDULE_EVERY . ' abort=1';

harness_section('under FPM');
pin('cron.php runs in this process after the page has gone', array("page\nfinish\n$job\ncron\n", ''), $page(true, null, null));
pin('between full runs a minute on, only the due jobs run, bounded by the schedule window and not waiting on the client', array("page\nfinish\n$job\n", ''), $page(true, 60, 61));
pin('inside both windows nothing runs', array("page\n", ''), $page(true, JobWorker::SCHEDULE_EVERY - 5, 30));
check('the full run waits the whole schedule window', str_ends_with($page(true, JobWorker::SCHEDULE_EVERY + 1, 61)[0], "cron\n"));

harness_section('where nothing can detach the page');
pin('the full run asks the site for page=cron once and runs nothing here', array("page\n", "page=cron\n"), $page(false, null, null));
pin('the jobs run alone sends no request', array("page\n", ''), $page(false, 60, 61));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
