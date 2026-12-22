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
 * Fulfilment steps: a paid order queues one job per step in the payment's transaction, a replay
 * or a rollback queues none; the worker runs the step and records done; a throwing step is
 * retried, then marked failed with its job id; a missing step is handled. A refund queues each
 * step's undo in its own transaction, retried the same way; a step without one is skipped.
 * Usage: php tests/unit/billing/billing-fulfilment.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

use mindstellar\billing\Billing;
use mindstellar\billing\Fulfilment;
use mindstellar\billing\gateway\CashOnDeliveryGateway;
use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;
use mindstellar\billing\Receipts;
use mindstellar\database\Db;
use mindstellar\job\Job;
use mindstellar\job\JobQueue;
use mindstellar\job\JobRegistry;

$admin = api_admin_boot('osc_billing_fulfil');
$p     = DB_TABLE_PREFIX;

seed_locale($admin);
seed_currency($admin);
$sue = seed_user($admin, 'sue', 'sue@example.test');
foreach (['enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'billing_enabled' => '1', 'billing_currency' => 'USD', 'billing_receipt_email' => '0', 'billing_invoice_on' => '0'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
Receipts::$mailer = static fn (array $params): bool => true;
Billing::registerJobs();

$order = static fn (string $gateway = 'offline'): Order => OrderStore::create($sue, $gateway, 5_000_000, 'USD', 0, ['_kind' => Order::KIND_GOODS]);
$jobs  = static fn (int $orderId): array => array_column($admin->query("SELECT s_unique FROM {$p}t_job_queue WHERE s_type = '" . Fulfilment::JOB . "' AND s_payload LIKE '%\"order_id\":" . $orderId . ",%' ORDER BY pk_i_id")->fetch_all(MYSQLI_ASSOC), 's_unique');
$row   = static fn (int $orderId, string $step): ?array => $admin->query("SELECT * FROM {$p}t_job_queue WHERE s_type = '" . Fulfilment::JOB . "' AND s_payload = '" . json_encode(['order_id' => $orderId, 'step' => $step]) . "'")->fetch_assoc();
$state = static fn (int $orderId, string $step): array => Fulfilment::states(OrderStore::find($orderId))[$step] ?? [];
$thrown = '';
$run   = static function (array $jobRow, int $attempts = 0) use (&$thrown): bool {
    $jobRow['i_attempts'] = (string) $attempts;
    try {
        JobRegistry::handler(Fulfilment::JOB)(new Job($jobRow, json_decode((string) $jobRow['s_payload'], true)));
    } catch (Throwable $e) {
        $thrown = $e->getMessage();

        return false;
    }

    return true;
};

harness_section('no step, no job');
$plain = $order();
check('it is paid', Billing::markPaid($plain));
pin('nothing is queued', [], $jobs($plain->getId()));
pin('and nothing is recorded', [], Fulfilment::states(OrderStore::find($plain->getId())));

harness_section('a paid order queues each step');
$ran = [];
$fails = 0;
Fulfilment::register('course', static function (Order $o) use (&$ran, &$fails): void {
    if ($fails > 0) {
        $fails--;
        throw new RuntimeException('could not enrol jane@example.test');
    }
    $ran[] = $o->getId();
}, static fn (): string => 'Course access');
Fulfilment::register('badge', static function (Order $o): void {
});
$paid = $order();
check('it is paid', Billing::markPaid($paid));
pin('one job per step, keyed on order and step', ['order:' . $paid->getId() . ':course', 'order:' . $paid->getId() . ':badge'], $jobs($paid->getId()));
pin('both are recorded as waiting, with their job', [Fulfilment::WAITING, (int) $row($paid->getId(), 'course')['pk_i_id']], [$state($paid->getId(), 'course')['state'] ?? null, $state($paid->getId(), 'course')['job'] ?? null]);
pin('a label given as a callable is read when shown', ['Course access', 'badge'], [Fulfilment::label('course'), Fulfilment::label('badge')]);
check('a replayed payment does not settle', !Billing::markPaid($paid));
pin('and queues nothing more', 2, count($jobs($paid->getId())));

harness_section('a rolled-back payment leaves no job');
$undone = $order();
try {
    Db::transaction(static function () use ($undone): void {
        Billing::markPaid($undone);
        throw new RuntimeException('callback died');
    });
} catch (RuntimeException $e) {
}
pin('the order is still pending', Order::STATUS_PENDING, OrderStore::find($undone->getId())?->getStatus());
pin('and no job was kept', [], $jobs($undone->getId()));

harness_section('the worker runs the step');
osc_job_run(20);
pin('the step ran once for the order', [$paid->getId()], array_values(array_filter($ran, static fn (int $id): bool => $id === $paid->getId())));
pin('both steps are done', [Fulfilment::DONE, Fulfilment::DONE], [$state($paid->getId(), 'course')['state'] ?? null, $state($paid->getId(), 'badge')['state'] ?? null]);
pin('and their jobs are gone', [], $jobs($paid->getId()));

harness_section('a throwing step is retried, then marked failed');
$flaky = $order();
Billing::markPaid($flaky);
$fails  = 1;
$course = $row($flaky->getId(), 'course');
check('the first try throws, so the queue retries it', !$run($course, 0));
pin('what the queue keeps names the step and the error class, not the message', 'Fulfilment step course failed: RuntimeException (code 0)', $thrown);
pin('it is recorded as trying again, with the job and the error class only', [Fulfilment::RETRY, (int) $course['pk_i_id'], 'RuntimeException'], [$state($flaky->getId(), 'course')['state'] ?? null, $state($flaky->getId(), 'course')['job'] ?? null, $state($flaky->getId(), 'course')['error'] ?? null]);
check('the next try works', $run($course, 1));
pin('it is done', Fulfilment::DONE, $state($flaky->getId(), 'course')['state'] ?? null);
$fails = 1;
check('the last try throws', !$run($course, JobQueue::MAX_ATTEMPTS - 1));
pin('it is marked failed with its job, so the admin can try again', [Fulfilment::FAILED, (int) $course['pk_i_id']], [$state($flaky->getId(), 'course')['state'] ?? null, $state($flaky->getId(), 'course')['job'] ?? null]);

harness_section('Try again from the order page');
$queue = JobQueue::getInstance();
pin('a step whose job still waits offers no Try again', [false, false], [Fulfilment::canRetry(OrderStore::find($flaky->getId()), 'badge'), Fulfilment::retry(OrderStore::find($flaky->getId()), 'badge')]);
$admin->query("UPDATE {$p}t_job_queue SET s_status = 'error', i_attempts = " . JobQueue::MAX_ATTEMPTS . ' WHERE pk_i_id = ' . (int) $course['pk_i_id']);
check('a failed step with a dead job can be tried again', Fulfilment::canRetry(OrderStore::find($flaky->getId()), 'course'));
check('it is', Fulfilment::retry(OrderStore::find($flaky->getId()), 'course'));
pin('the same job waits again, from the first try', ['pending', '0', Fulfilment::WAITING], [$row($flaky->getId(), 'course')['s_status'] ?? null, $row($flaky->getId(), 'course')['i_attempts'] ?? null, $state($flaky->getId(), 'course')['state'] ?? null]);
check('and is not offered twice', !Fulfilment::retry(OrderStore::find($flaky->getId()), 'course'));
$admin->query("DELETE FROM {$p}t_job_queue WHERE pk_i_id = " . (int) $course['pk_i_id']);
check('a step whose job was removed can be tried again', Fulfilment::canRetry(OrderStore::find($flaky->getId()), 'course'));
check('it is', Fulfilment::retry(OrderStore::find($flaky->getId()), 'course'));
$fresh = $row($flaky->getId(), 'course');
pin('with a new job, recorded on the order', [true, (int) ($fresh['pk_i_id'] ?? 0)], [$fresh !== null && (int) $fresh['pk_i_id'] !== (int) $course['pk_i_id'], $state($flaky->getId(), 'course')['job'] ?? null]);
check('an unknown step is refused', !Fulfilment::retry(OrderStore::find($flaky->getId()), 'nope'));

harness_section('a step that is not registered any more is retried');
$lost = $order();
Billing::markPaid($lost);
Fulfilment::forget('badge');
check('it throws', !$run($row($lost->getId(), 'badge')));
pin('it is trying again', Fulfilment::RETRY, $state($lost->getId(), 'badge')['state'] ?? null);

harness_section('a refunded order is skipped');
$back = $order();
Billing::markPaid($back);
check('it is refunded first', Billing::refund(OrderStore::find($back->getId())));
$before = count($ran);
check('the job ends without error', $run($row($back->getId(), 'course')));
pin('the step did not run', $before, count($ran));
pin('it is recorded as skipped', Fulfilment::SKIPPED, $state($back->getId(), 'course')['state'] ?? null);
check('and cannot be tried again', !Fulfilment::retry(OrderStore::find($back->getId()), 'course'));

harness_section('a refund takes back what a step gave');
$undone  = [];
$fails   = 0;
$during  = null;
Fulfilment::register('seat', static function (Order $o) use (&$during): void {
    if ($during !== null) {
        $during($o);
    }
}, 'Seat', static function (Order $o) use (&$undone, &$fails): void {
    if ($fails > 0) {
        $fails--;
        throw new RuntimeException('could not revoke');
    }
    $undone[] = $o->getId();
});
$seat   = static fn (int $id): ?string => $state($id, 'seat')['state'] ?? null;
$notice = static fn (int $id): string => (string) (Db::selectOne("SELECT GROUP_CONCAT(s_value) AS v FROM {$p}t_key_value WHERE s_value LIKE ?", ['%order_fulfil:' . $id . ':seat%'])['v'] ?? '');
$given  = $order();
Billing::markPaid($given);
osc_job_run(20);
pin('the step is done and nothing was undone', [Fulfilment::DONE, []], [$seat($given->getId()), $undone]);
check('the order is refunded', Billing::refund(OrderStore::find($given->getId())));
pin('only the step with an undo is queued', ['order:' . $given->getId() . ':seat'], $jobs($given->getId()));
pin('it waits', Fulfilment::WAITING, $seat($given->getId()));
osc_job_run(20);
pin('the undo ran once', [$given->getId()], $undone);
pin('it is recorded as taken back', Fulfilment::UNDONE, $seat($given->getId()));
check('a second refund is refused', !Billing::refund(OrderStore::find($given->getId())));
pin('and queues nothing', [], $jobs($given->getId()));
check('nothing to try again', !Fulfilment::retry(OrderStore::find($given->getId()), 'seat'));

harness_section('a refund before the step ran');
$early = $order();
Billing::markPaid($early);
Billing::refund(OrderStore::find($early->getId()));
pin('the waiting job is reused', 1, count(array_keys($jobs($early->getId()), 'order:' . $early->getId() . ':seat', true)));
osc_job_run(20);
pin('it is taken back', Fulfilment::UNDONE, $seat($early->getId()));

harness_section('a refund while the step runs');
$mid = $order();
Billing::markPaid($mid);
$job    = $row($mid->getId(), 'seat');
$undone = [];
$during = static fn (Order $o): bool => OrderStore::refund($o->getId());
check('the job ends without error', $run($job));
$during = null;
pin('the step is undone by the same job', [[$mid->getId()], Fulfilment::UNDONE], [$undone, $seat($mid->getId())]);

harness_section('an undo that fails');
$stuck = $order();
Billing::markPaid($stuck);
osc_job_run(20);
Billing::refund(OrderStore::find($stuck->getId()));
$job   = $row($stuck->getId(), 'seat');
$fails = 2;
check('the first try throws', !$run($job));
pin('it is trying again', Fulfilment::RETRY, $seat($stuck->getId()));
check('the last try throws', !$run($job, JobQueue::MAX_ATTEMPTS - 1));
pin('it is marked failed', Fulfilment::FAILED, $seat($stuck->getId()));
check('the admin is told it was not taken back', str_contains($notice($stuck->getId()), 'was not taken back'));
$admin->query("DELETE FROM {$p}t_job_queue WHERE pk_i_id = " . (int) $job['pk_i_id']);
check('the admin can try again on a refunded order', Fulfilment::retry(OrderStore::find($stuck->getId()), 'seat'));
osc_job_run(20);
pin('then it is taken back and the notice is gone', [Fulfilment::UNDONE, ''], [$seat($stuck->getId()), $notice($stuck->getId())]);

harness_section('a refund while the plugin is off');
$off = $order();
Billing::markPaid($off);
osc_job_run(20);
$undo = static function (Order $o) use (&$undone): void {
    $undone[] = $o->getId();
};
Fulfilment::forget('seat');
Billing::refund(OrderStore::find($off->getId()));
$job = $row($off->getId(), 'seat');
check('the undo is still queued, and throws', $job !== null && !$run($job, JobQueue::MAX_ATTEMPTS - 1));
pin('it is marked failed', Fulfilment::FAILED, $seat($off->getId()));
check('the admin is told it was not taken back', str_contains($notice($off->getId()), 'was not taken back'));
$admin->query("DELETE FROM {$p}t_job_queue WHERE pk_i_id = " . (int) $job['pk_i_id']);
Fulfilment::register('seat', static function (): void {
}, 'Seat', $undo);
check('with the plugin back on, Try again works', Fulfilment::retry(OrderStore::find($off->getId()), 'seat'));
osc_job_run(20);
pin('and takes it back', Fulfilment::UNDONE, $seat($off->getId()));

harness_section('a refund of an unfinished step with no undo');
$plainStep = $order();
Billing::markPaid($plainStep);
$fails = 1;
$run($row($plainStep->getId(), 'course'), JobQueue::MAX_ATTEMPTS - 1);
$fails  = 0;
$warned = static fn (): int => (int) Db::selectOne("SELECT COUNT(*) AS c FROM {$p}t_key_value WHERE s_value LIKE ?", ['%order_fulfil:' . $plainStep->getId() . ':course%'])['c'];
pin('it failed and the admin was told', [Fulfilment::FAILED, 1], [$state($plainStep->getId(), 'course')['state'] ?? null, $warned()]);
Billing::refund(OrderStore::find($plainStep->getId()));
pin('the refund skips it and clears the notice', [Fulfilment::SKIPPED, 0], [$state($plainStep->getId(), 'course')['state'] ?? null, $warned()]);

harness_section('a refund and its undo while the step is ending');
$cross = $order();
Billing::markPaid($cross);
$job = $row($cross->getId(), 'seat');
OrderStore::withMeta($cross->getId(), static fn (array $meta): array => array_replace_recursive($meta, [OrderStore::FULFILMENT => ['seat' => ['state' => Fulfilment::UNDONE]]]));
$run($job);
pin('taken back is not overwritten by done', Fulfilment::UNDONE, $seat($cross->getId()));

harness_section('a refund during the last try of a step with no undo');
$during = null;
Fulfilment::register('plain', static function (Order $o): void {
    OrderStore::refund($o->getId());
    Fulfilment::queueUndo($o->getId());
    throw new RuntimeException('too late');
});
$late = $order();
Billing::markPaid($late);
check('the job ends without error', $run($row($late->getId(), 'plain'), JobQueue::MAX_ATTEMPTS - 1));
pin('it is skipped, and the admin is not told', [Fulfilment::SKIPPED, 0], [$state($late->getId(), 'plain')['state'] ?? null, (int) Db::selectOne("SELECT COUNT(*) AS c FROM {$p}t_key_value WHERE s_value LIKE ?", ['%order_fulfil:' . $late->getId() . ':plain%'])['c']]);
Fulfilment::forget('plain');

harness_section('an old try after the step was taken back');
$old = $order();
Billing::markPaid($old);
$job = $row($old->getId(), 'seat');
Billing::refund(OrderStore::find($old->getId()));
osc_job_run(20);
Fulfilment::forget('seat');
check('it ends without error with the plugin off', $run($job, JobQueue::MAX_ATTEMPTS - 1));
pin('it stays taken back, with no notice', [Fulfilment::UNDONE, ''], [$seat($old->getId()), $notice($old->getId())]);

harness_section('a step that gave after the refund took back');
$fails = 1;
$redo  = 0;
Fulfilment::register('seat', static function (Order $o): void {
    OrderStore::refund($o->getId());
    OrderStore::withMeta($o->getId(), static fn (array $meta): array => array_replace_recursive($meta, [OrderStore::FULFILMENT => ['seat' => ['state' => Fulfilment::UNDONE, 'undo' => true]]]));
}, 'Seat', static function (Order $o) use (&$fails, &$redo): void {
    if ($fails > 0) {
        $fails--;
        throw new RuntimeException('could not revoke');
    }
    $redo++;
});
$again = $order();
Billing::markPaid($again);
$job = $row($again->getId(), 'seat');
check('its undo fails, so the job is tried again', !$run($job));
pin('it is not called taken back yet', Fulfilment::RETRY, $seat($again->getId()));
OrderStore::withMeta($again->getId(), static fn (array $meta): array => array_replace_recursive($meta, [OrderStore::FULFILMENT => ['seat' => ['state' => Fulfilment::UNDONE]]]));
$fails = 1;
check('a refund job that records late does not end it', !$run($job, 1));
$other = ['pk_i_id' => (string) ((int) $job['pk_i_id'] + 5000)] + $job;
check('another job takes it back meanwhile', $run($other));
pin('the failed job still counts', Fulfilment::RETRY, $seat($again->getId()));
$redo = 0;
check('the next try works', $run($job, 1));
pin('and takes it back', [1, Fulfilment::UNDONE], [$redo, $seat($again->getId())]);
Fulfilment::register('seat', static function (): void {
}, 'Seat', $undo);

harness_section('part refunds');
Preference::getInstance()->set('billing_invoice_on', '1');
osc_reset_preferences();
$parts = $order();
Billing::markPaid($parts);
osc_job_run(20);
Billing::refundPart(OrderStore::find($parts->getId()), 2_000_000, [], 'Goodwill', false, false);
pin('the first part takes nothing back', [Order::STATUS_PAID, Fulfilment::DONE, []], [OrderStore::find($parts->getId())->getStatus(), $seat($parts->getId()), $jobs($parts->getId())]);
Billing::refundPart(OrderStore::find($parts->getId()), 3_000_000, [], 'The rest', false, false);
osc_job_run(20);
pin('the part that closes the order does', [Order::STATUS_REFUNDED, Fulfilment::UNDONE], [OrderStore::find($parts->getId())->getStatus(), $seat($parts->getId())]);
Preference::getInstance()->set('billing_invoice_on', '0');
osc_reset_preferences();

harness_section('a rolled-back refund');
$kept = $order();
Billing::markPaid($kept);
osc_job_run(20);
try {
    Db::transaction(static function () use ($kept): void {
        Billing::refund(OrderStore::find($kept->getId()));
        throw new RuntimeException('callback died');
    });
} catch (RuntimeException $e) {
}
pin('takes nothing back', [[], Fulfilment::DONE], [$jobs($kept->getId()), $seat($kept->getId())]);
Fulfilment::forget('seat');

harness_section('cash on delivery queues when the cash is collected');
$cod = $order(CashOnDeliveryGateway::ID);
check('it ships unpaid', OrderStore::ship($cod->getId(), 'DHL', 'C1', ''));
pin('nothing is queued before delivery', [], $jobs($cod->getId()));
check('it is delivered', Billing::deliver(OrderStore::find($cod->getId())));
pin('the step is queued', ['order:' . $cod->getId() . ':course'], $jobs($cod->getId()));

harness_section('step names');
Fulfilment::register('2024', static function (): void {
});
$digits = $order();
check('a name of digits does not stop the payment', Billing::markPaid($digits));
osc_job_run(20);
pin('and its step runs', Fulfilment::DONE, $state($digits->getId(), '2024')['state'] ?? null);
Fulfilment::forget('2024');
pin('a name that is also a function is shown as text', 'phpversion', Fulfilment::label('phpversion'));
$bad = false;
try {
    Fulfilment::register('Bad Name', static function (): void {
    });
} catch (InvalidArgumentException $e) {
    $bad = true;
}
check('a bad name is refused', $bad);

exit(harness_result());
