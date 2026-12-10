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
 * One page that queues webhook events, for tests/models/core/job-after-response.php. The page prints
 * its HTML through the CSRF guard; "finish" marks the response sent, and the receiver prints
 * "sent <msg id> session=<session_status()>" for each delivery.
 *
 * Usage:  php tests/lib/job-after-response-child.php <site root> <database> <endpoint id> <json options>
 * Options: finish, cron, restore (a .maintenance file), autocron (on|off), events, budget, slow (seconds), other,
 * switch_on (the page only switches the paused endpoint on).
 */

[, $root, $database, $endpointId, $json] = $argv;
define('ABS_PATH', $root);
require_once __DIR__ . '/boot.php';
require_once __DIR__ . '/scratchdb.php';
scratchdb_bootstrap($database);
scratchdb_register_services();

use mindstellar\job\Job;
use mindstellar\job\JobWorker;
use mindstellar\security\AddressGuard;
use mindstellar\security\Csrf;
use mindstellar\utility\SystemClock;
use mindstellar\webhook\Delivery;
use mindstellar\webhook\Transport;
use mindstellar\webhook\TransportResult;
use mindstellar\webhook\WebhookServices;

$opt = json_decode($json, true);

// The FPM call that sends the response and lets the script go on.
if (!empty($opt['finish'])) {
    function fastcgi_finish_request(): bool
    {
        echo "finish\n";

        return true;
    }
}
if (!empty($opt['cron'])) {
    define('__FROM_CRON__', true);
}
if (isset($opt['restore'])) {
    JobWorker::useMaintenanceFile($opt['restore']);
}

/** The receiver: the endpoint's port 80 cannot be bound here, so the send stops at the transport. */
final class AfterResponseReceiver implements Transport
{
    public function __construct(private float $slow)
    {
    }

    public function post(string $url, string $ip, array $headers, string $body): TransportResult
    {
        echo 'sent ' . (json_decode($body, true)['data']['n'] ?? '?') . ' session=' . session_status() . "\n";
        usleep((int) ($this->slow * 1000000));

        return TransportResult::answered(200);
    }
}

$services = WebhookServices::site();
$delivery = new Delivery($services->endpoints(), new AfterResponseReceiver((float) ($opt['slow'] ?? 0)), new AddressGuard(null, true), new SystemClock(), static fn () => null);
JobWorker::registerHandlers();
osc_job_register_handler(Delivery::TYPE, static function (Job $job) use ($delivery): void {
    $delivery->run($job->payload(), $job->attempts() + 1);
});
osc_job_register_handler('test.other', static function (): void {
    echo "other ran\n";
});
if (!empty($opt['other'])) {
    osc_job_enqueue('test.other');
}

session_save_path(sys_get_temp_dir());
session_start();
$_SESSION['seen'] = 1;
Csrf::init();
echo '<html><body><form method="post" action="/"><input name="q"></form></body></html>', "\n";

if (isset($opt['autocron'])) {
    osc_set_preference('auto_cron', $opt['autocron'] === 'on' ? '1' : '0');
    // Both slots were taken a moment ago, so auto-cron runs nothing on this page.
    foreach (['tick', 'jobs'] as $slot) {
        touch(_osc_auto_cron_stamp(osc_uploads_path(), $slot));
    }
    osc_auto_cron_dispatch();
}
if (isset($opt['budget'])) {
    JobWorker::afterResponse(Delivery::TYPE, (int) $opt['budget']);
}
if (!empty($opt['switch_on'])) {
    $services->service()->update($endpointId, null, null, null, true);
}
for ($n = 1; $n <= (int) ($opt['events'] ?? 1); $n++) {
    $services->dispatcher()->emit('listing.created', ['n' => $n], ['endpoints' => [$endpointId]]);
}
