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
 * A paused webhook endpoint keeps its events for 24 hours, at most 1000, and sends them in order when it is switched on.
 * Usage: php tests/models/api/api-webhooks-kept.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-doubles.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\apikey\ApiSettings;
use mindstellar\job\Job;
use mindstellar\job\JobQueue;
use mindstellar\job\JobWorker;
use mindstellar\security\AddressGuard;
use mindstellar\utility\SystemClock;
use mindstellar\webhook\Delivery;
use mindstellar\webhook\Dispatcher;
use mindstellar\webhook\Endpoint;
use mindstellar\webhook\Events;
use mindstellar\webhook\Signer;
use mindstellar\webhook\Transport;
use mindstellar\webhook\TransportResult;
use mindstellar\webhook\WebhookEndpointStore;
use mindstellar\webhook\WebhookService;
use mindstellar\webhook\WebhookServices;

$admin = api_admin_boot('osc_models_api_webhooks_kept');
scratchdb_pin_site_mode($admin, 'classifieds');
$p = DB_TABLE_PREFIX;
$_SERVER['REMOTE_ADDR'] = '192.0.2.72';

/** Records each POST and answers with the next queued result, else 200. */
final class KeptTransport implements Transport
{
    /** @var array<int,array{headers:array<string,string>, body:string}> */
    public array $sent = [];

    /** @var TransportResult[] */
    public array $answers = [];

    public function post(string $url, string $ip, array $headers, string $body): TransportResult
    {
        $this->sent[] = ['headers' => $headers, 'body' => $body];

        return array_shift($this->answers) ?? TransportResult::answered(200);
    }
}

$store     = new WebhookEndpointStore();
$clock     = new SystemClock();
$guard     = new AddressGuard(null, true);
$transport = new KeptTransport();
$service   = new WebhookService($store, Events::fromHooks(), $guard, new Dispatcher($store, Events::fromHooks(), $clock, [Dispatcher::class, 'enqueue']), $clock);
$delivery  = new Delivery($store, $transport, $guard, $clock, static fn () => null);
// A new dispatcher stands for a new request: it reads the endpoints and counts kept jobs again.
$dispatcher = static fn (): Dispatcher => new Dispatcher($store, Events::fromHooks(), $clock, [Dispatcher::class, 'enqueue']);
$create     = static fn (array $events = ['listing.created']): Endpoint => $service->create('http://127.0.0.1/hook', $events, '', true, 1)[0];
$pause      = static function (string $id) use ($store): void {
    for ($i = 0; $i < Endpoint::PAUSE_AFTER; $i++) {
        $store->change($id, static fn (Endpoint $e): Endpoint => $e->withFailure('HTTP 500', time()));
    }
};
$pausedAgo  = static function (string $id, int $seconds) use ($store): void {
    $store->change($id, static fn (Endpoint $e): Endpoint => Endpoint::fromStored($e->id(), ['paused_at' => time() - $seconds] + $e->toStored(), $e->version()));
};
$rows       = static fn (string $id): array => osc_db_stringify_rows(osc_db_table($p . 't_job_queue')->where('s_type', Delivery::TYPE)->like('s_payload', '"endpoint_id":"' . $id . '"')->orderBy('pk_i_id')->get());
$dueIn      = static fn (array $row): int => strtotime((string) $row['dt_next_run']) - time();
$clear      = static function () use ($admin, $p, $store, $transport): void {
    $admin->query("DELETE FROM {$p}t_job_queue");
    foreach ($store->all() as $e) {
        $store->delete($e->id());
    }
    $transport->sent    = [];
    $transport->answers = [];
};
$flag = static fn (): string => (string) osc_get_preference(WebhookEndpointStore::FLAG, ApiSettings::SECTION);
JobWorker::registerHandlers();
osc_job_register_handler(Delivery::TYPE, static function (Job $job) use ($delivery): void {
    $delivery->run($job->payload(), $job->attempts() + 1, $job);
});
$work = static fn (): int => JobWorker::run(10, 20, Delivery::TYPE);

harness_section('eight failures pause the endpoint; its next event is kept');
$clear();
$ep = $create(['listing.created', 'listing.deleted']);
for ($i = 0; $i < Endpoint::PAUSE_AFTER; $i++) {
    $transport->answers[] = TransportResult::answered(500);
    try {
        $delivery->run(['endpoint_id' => $ep->id(), 'msg_id' => 'msg_f' . $i, 'type' => 'listing.created', 'body' => '{}', 'ts' => time()]);
    } catch (RuntimeException $e) {
    }
}
$ep = $store->find($ep->id());
pin('paused after eight failed deliveries', [true, Endpoint::PAUSE_AFTER], [$ep?->paused(), $ep?->failures()]);
$msg = $dispatcher()->emit('listing.created', ['id' => 1]);
$row = $rows($ep->id())[0] ?? [];
pin('the next event is queued with its key', [1, 'wh:' . $ep->id() . ':' . $msg], [count($rows($ep->id())), $row['s_unique'] ?? null]);
check('it is due when the 24 hours of the pause end', abs($dueIn($row) - ($ep->keepsUntil() - time())) <= 5, (string) ($row['dt_next_run'] ?? ''));
$twice = new Dispatcher($store, Events::fromHooks(), $clock, static function (string $type, array $payload, array $options): int {
    Dispatcher::enqueue($type, $payload, $options);

    return Dispatcher::enqueue($type, $payload, $options);
});
$again = $twice->emit('listing.created', ['id' => 2]);
$same  = array_values(array_filter($rows($ep->id()), static fn (array $r): bool => $r['s_unique'] === 'wh:' . $ep->id() . ':' . $again));
pin('the same event queued twice is one job, still kept', [1, true], [count($same), isset($same[0]) && $dueIn($same[0]) > 86000]);

harness_section('the flag while the only endpoint is paused');
pin('it stays on', ['1', [$ep->id()]], [$flag(), array_map(static fn (Endpoint $e): string => $e->id(), $store->receiving(time()))]);
$ran = 0;
WebhookEndpointStore::whenOn(static function () use (&$ran): void {
    $ran++;
});
pin('so the event listeners are added', 1, $ran);
WebhookServices::reset();
$before = count($rows($ep->id()));
osc_run_hook('after_delete_item', 5, []);
pin('a listing event reaches the dispatcher and is kept', [$before + 1, true], [count($rows($ep->id())), $dueIn(array_slice($rows($ep->id()), -1)[0] ?? ['dt_next_run' => '']) > 86000]);
$pausedAgo($ep->id(), Endpoint::KEEP_SECONDS + 1);
pin('after the 24 hours the flag is still on until the next read', '1', $flag());
$built = false;
pin('the next event queues nothing', null, $dispatcher()->dispatch('listing.created', static function () use (&$built): array {
    $built = true;

    return ['id' => 3];
}));
pin('builds no data and turns the flag off', [false, '0'], [$built, $flag()]);
$ran = 0;
WebhookEndpointStore::whenOn(static function () use (&$ran): void {
    $ran++;
});
pin('then the event listeners wait', 0, $ran);

harness_section('switched off by hand, or 410 Gone');
$clear();
$off = $create();
$service->update($off->id(), null, null, null, false);
$waiting = osc_job_enqueue(Delivery::TYPE, ['endpoint_id' => $off->id(), 'msg_id' => 'msg_retry', 'type' => 'listing.created', 'body' => '{}', 'ts' => time()], ['delay' => 3600]);
$transport->answers = [TransportResult::answered(410)];
$gone = $create();
$delivery->run(['endpoint_id' => $gone->id(), 'msg_id' => 'msg_g', 'type' => 'listing.created', 'body' => '{}', 'ts' => time()]);
pin('fixture: one endpoint off by hand, one paused by 410 Gone', ['disabled', 'paused'], [$store->find($off->id())?->status(), $store->find($gone->id())?->status()]);
$dispatcher()->emit('listing.created', ['id' => 4]);
pin('the endpoint switched off by hand gets no job', 1, count($rows($off->id())));
pin('the 410 Gone pause keeps the event', [1, true], [count($rows($gone->id())), $dueIn($rows($gone->id())[0] ?? ['dt_next_run' => '']) > 86000]);
$service->update($off->id(), null, null, null, true);
check('switching on the endpoint switched off by hand moves no job', abs($dueIn($rows($off->id())[0] ?? ['dt_next_run' => '']) - 3600) <= 5);

harness_section('at most 1000 kept');
$clear();
$full = $create();
$on   = $create();
$pause($full->id());
JobQueue::getInstance()->enqueueMany(
    Delivery::TYPE,
    array_map(static fn (int $n): array => ['endpoint_id' => $full->id(), 'msg_id' => 'msg_k' . $n, 'type' => 'listing.created', 'body' => '{}', 'ts' => time()], range(1, Endpoint::KEEP_MAX - 1)),
    ['unique_key' => static fn (array $job): string => 'wh:' . $job['endpoint_id'] . ':' . $job['msg_id'], 'delay' => 3600]
);
$keyed = static fn (): int => JobQueue::getInstance()->countKeyPrefix(Delivery::TYPE, 'wh:' . $full->id() . ':');
pin('fixture: 999 kept', Endpoint::KEEP_MAX - 1, $keyed());
$one = $dispatcher();
$one->emit('listing.created', ['id' => 5]);
pin('the 1000th is kept', Endpoint::KEEP_MAX, $keyed());
$one->emit('listing.created', ['id' => 6]);
$dispatcher()->emit('listing.created', ['id' => 7]);
pin('the next ones queue nothing for it, in this request or the next', Endpoint::KEEP_MAX, $keyed());
pin('and still go to the endpoint that is on', 3, count($rows($on->id())));

harness_section('a job waiting when the pause began');
$clear();
$late = $create();
$dispatcher()->emit('listing.created', ['id' => 8]);
$pause($late->id());
$late = $store->find($late->id());
pin('the worker runs it and sends nothing', [1, 0], [$work(), count($transport->sent)]);
$row = $rows($late->id())[0] ?? [];
pin('it waits again, with the same try count', ['pending', 0], [$row['s_status'] ?? null, (int) ($row['i_attempts'] ?? -1)]);
check('due when the 24 hours end', abs($dueIn($row) - ($late->keepsUntil() - time())) <= 5, (string) ($row['dt_next_run'] ?? ''));
$admin->query("DELETE FROM {$p}t_job_queue");
osc_job_enqueue(Delivery::TYPE, ['endpoint_id' => $late->id(), 'msg_id' => 'msg_old', 'type' => 'listing.created', 'body' => '{}', 'ts' => time() - 25 * 3600]);
pin('an event 25 hours old is dropped, nothing sent', [1, 0, 0], [$work(), count($rows($late->id())), count($transport->sent)]);

harness_section('switch on sends what was kept, in order');
$clear();
$kept = $create();
$pause($kept->id());
$d = $dispatcher();
foreach ([1, 2, 3] as $n) {
    $d->emit('listing.created', ['n' => $n]);
}
$failed = osc_job_enqueue(Delivery::TYPE, ['endpoint_id' => $kept->id(), 'msg_id' => 'msg_dead', 'type' => 'listing.created', 'body' => '{}', 'ts' => time()]);
$admin->query("UPDATE {$p}t_job_queue SET s_status = 'error' WHERE pk_i_id = " . (int) $failed);
pin('kept() counts them, not a failed one, until the end of the window', [3, $store->find($kept->id())?->keepsUntil()], array_values($service->kept($kept->id())));
pin('none is due yet', 0, $work());
$service->update($kept->id(), null, null, null, true);
check('switched on, they are due now', array_filter($rows($kept->id()), static fn (array $r): bool => $dueIn($r) > 1) === []);
pin('the worker sends all three', 3, $work());
pin('in event order', [1, 2, 3], array_map(static fn (array $s): int => (int) (json_decode($s['body'], true)['data']['n'] ?? 0), $transport->sent));
$secret = $store->find($kept->id())?->secret() ?? '';
check('each with a valid signature', array_filter($transport->sent, static fn (array $s): bool => !Signer::verify($secret, $s['headers']['webhook-id'], $s['headers']['webhook-timestamp'], $s['body'], $s['headers']['webhook-signature'], time())) === []);
pin('they leave the queue; kept() is empty once it is on', [['error'], ['count' => 0, 'until' => null]], [array_column($rows($kept->id()), 's_status'), $service->kept($kept->id())]);

$bossId = api_admin_seed_admin($admin, 'keptboss');
$boss   = api_admin_key($bossId);
Preference::getInstance()->replace('api_enabled', '1', ApiSettings::SECTION, 'BOOLEAN');
$call    = api_admin_caller(static fn (): ApiSettings => ApiSettings::fromPreferences());
$patched = $create();
$pause($patched->id());
$dispatcher()->emit('listing.created', ['n' => 1]);
$dispatcher()->emit('listing.created', ['n' => 2]);
$r = $call('PATCH', 'admin/webhooks/' . $patched->id(), ['enabled' => true], $boss);
pin('PATCH admin/webhooks/{id} switching it on makes them due now', [200, 'active', 2, 0], [
    $r->status(),
    $r->body()['data']['status'] ?? null,
    count($rows($patched->id())),
    count(array_filter($rows($patched->id()), static fn (array $row): bool => $dueIn($row) > 1)),
]);
pin('the answer has no new field', array_keys($patched->toArray()), array_keys($r->body()['data'] ?? []));

harness_section('switch on drops what a run would drop');
$clear();
$aged = $create();
$pause($aged->id());
$dispatcher()->emit('listing.created', ['n' => 1]);
$dispatcher()->emit('listing.created', ['n' => 2]);
$first = $rows($aged->id())[0]['pk_i_id'] ?? 0;
$admin->query("UPDATE {$p}t_job_queue SET dt_created = '" . date('Y-m-d H:i:s', time() - 25 * 3600) . "' WHERE pk_i_id = " . (int) $first);
$service->update($aged->id(), null, null, null, true);
pin('an event 25 hours old goes, the other is due now', [1, 0], [count($rows($aged->id())), count(array_filter($rows($aged->id()), static fn (array $r): bool => $dueIn($r) > 1))]);
pin('only the newer one is sent', [1, [2]], [$work(), array_map(static fn (array $s): int => (int) (json_decode($s['body'], true)['data']['n'] ?? 0), $transport->sent)]);
$clear();
$late = $create();
$pause($late->id());
$dispatcher()->emit('listing.created', ['n' => 1]);
$service->test($late->id());
$pausedAgo($late->id(), Endpoint::KEEP_SECONDS + 1);
$service->update($late->id(), null, null, null, true);
pin('switched on after the 24 hours with no run between: the kept event goes, a test delivery stays', [1, true], [count($rows($late->id())), str_contains((string) ($rows($late->id())[0]['s_payload'] ?? ''), '"test":true')]);

harness_section('the window ends while still paused');
$clear();
$over = $create();
$pause($over->id());
$dispatcher()->emit('listing.created', ['id' => 9]);
$pausedAgo($over->id(), Endpoint::KEEP_SECONDS + 1);
pin('kept() shows nothing', ['count' => 0, 'until' => null], $service->kept($over->id()));
$admin->query("UPDATE {$p}t_job_queue SET dt_next_run = NOW()");
pin('the job runs, sends nothing and leaves the queue', [1, 0, 0], [$work(), count($transport->sent), count($rows($over->id()))]);

harness_section('deleting a paused endpoint drops what it kept');
$gone = $create();
$pause($gone->id());
$dispatcher()->emit('listing.created', ['id' => 10]);
pin('fixture: one kept', 1, count($rows($gone->id())));
$service->delete($gone->id());
pin('deleted with the endpoint', 0, count($rows($gone->id())));

harness_section('a switch-on while failing deliveries write');
$clear();
$race = $create();
$pause($race->id());
$d = $dispatcher();
foreach (range(1, 6) as $n) {
    $d->emit('listing.created', ['n' => $n]);
}
$v0       = (int) $store->find($race->id())?->version();
$each     = 300;
$children = [];
$pipes    = [];
foreach ([0, 1] as $i) {
    $children[$i] = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__, 2) . '/lib/webhook-counter-child.php', DB_NAME, $race->id(), (string) $each], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
}
$deadline = microtime(true) + 10;
$seen     = $v0;
while ($seen === $v0 && microtime(true) < $deadline) {
    usleep(1000);
    $seen = (int) $store->find($race->id())?->version();
}
$service->update($race->id(), null, null, null, true);
$said = '';
foreach ($children as $i => $proc) {
    $said .= stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2]);
    proc_close($proc);
}
$after = $store->find($race->id());
check('fixture: the switch-on starts while the failures are written', $seen > $v0 && $seen < $v0 + 2 * $each, $said);
pin('no write is lost: every failure and the switch-on', [2, $v0 + 2 * $each + 1], [substr_count($said, 'done'), $after?->version()]);
check('the switch-on reset the count, and the state matches it', $after !== null && $after->failures() < Endpoint::PAUSE_AFTER + 2 * $each && $after->enabled() === ($after->failures() < Endpoint::PAUSE_AFTER), (string) $after?->failures());
$service->update($race->id(), null, null, null, true);
Preference::getInstance()->replace('api_webhooks_allow_private', '1', ApiSettings::SECTION, 'BOOLEAN');
$senders = [];
$outs    = [];
foreach ([0, 1] as $i) {
    $senders[$i] = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/lib/job-after-response-child.php', ABS_PATH, DB_NAME, $race->id(), json_encode(['finish' => true, 'budget' => 5, 'events' => 0])], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $outs[$i]);
}
$said = '';
foreach ($senders as $i => $proc) {
    $said .= stream_get_contents($outs[$i][1]) . stream_get_contents($outs[$i][2]);
    proc_close($proc);
}
preg_match_all('/^sent (\d+) /m', $said, $m);
$sent = array_map('intval', $m[1]);
sort($sent);
pin('two pages sending at once send each kept event once', [[1, 2, 3, 4, 5, 6], 0], [$sent, count($rows($race->id()))]);

harness_section('a page that switches a paused endpoint on sends its kept events itself');
$clear();
$page = $create();
$pause($page->id());
$d = $dispatcher();
foreach ([1, 2, 3] as $n) {
    $d->emit('listing.created', ['n' => $n]);
}
$proc = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/lib/job-after-response-child.php', ABS_PATH, DB_NAME, $page->id(), json_encode(['finish' => true, 'events' => 0, 'switch_on' => true])], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $out);
$said = stream_get_contents($out[1]) . stream_get_contents($out[2]);
proc_close($proc);
check('after the response, in order, with no worker run', preg_match('/finish\nsent 1 [^\n]*\nsent 2 [^\n]*\nsent 3 /', $said) === 1, $said);
pin('none is left waiting', 0, count($rows($page->id())));

exit(harness_result());
