<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\billing;

use InvalidArgumentException;
use mindstellar\admin\AdminNotices;
use mindstellar\database\Db;
use mindstellar\job\Job;
use mindstellar\job\JobQueue;
use RuntimeException;
use Throwable;

/**
 * What a paid order gives the buyer, run as background jobs so a failure is retried, not lost.
 *
 * A plugin registers a step, such as course access. When an order is paid, one job per step is
 * queued in the same transaction, and the order's s_meta records each step's state.
 * A step receives the Order, throws to be tried again, and must be safe to run twice.
 *
 * @package mindstellar\billing
 */
final class Fulfilment
{
    public const JOB = 'billing.fulfil';

    public const WAITING = 'waiting';
    public const DONE    = 'done';
    public const RETRY   = 'retrying';
    public const FAILED  = 'failed';
    public const SKIPPED = 'skipped';
    public const UNDONE  = 'undone';

    /** Order statuses that still owe the buyer what they paid for. */
    private const OWED = array(Order::STATUS_PAID, Order::STATUS_PROCESSING, Order::STATUS_SHIPPED, Order::STATUS_DELIVERED);

    /** @var array<string,array{step:callable,label:string|callable,undo:?callable}> */
    private static array $steps = array();

    /**
     * Add a step that runs for every paid order. Register it on every request, as job handlers are.
     *
     * @param string        $name  Lower-case letters, digits, `_` and `-`; up to 40 characters
     * @param callable      $step  function (Order $order): void
     * @param string|callable|null $label Shown on the admin order screen; a callable is
     *                                    translated when shown. The name when null
     * @param callable|null $undo  function (Order $order): void; takes back what the step gave when
     *                             the order is refunded. It must be safe to run twice, and on an
     *                             order the step never ran for
     *
     * @throws InvalidArgumentException on a bad name
     */
    public static function register(string $name, callable $step, string|callable|null $label = null, ?callable $undo = null): void
    {
        if (preg_match('/^[a-z0-9_-]{1,40}$/', $name) !== 1) {
            throw new InvalidArgumentException('Bad fulfilment step name: ' . $name);
        }
        self::$steps[$name] = array('step' => $step, 'label' => $label ?? $name, 'undo' => $undo);
    }

    /** Remove a step. For tests. */
    public static function forget(string $name): void
    {
        unset(self::$steps[$name]);
    }

    /** Whether the step's plugin is on. */
    public static function isRegistered(string $name): bool
    {
        return isset(self::$steps[$name]);
    }

    public static function label(string $name): string
    {
        $label = self::$steps[$name]['label'] ?? $name;

        // A string is always text, even when a function has the same name.
        return is_string($label) ? $label : (string) $label();
    }

    /**
     * Queue every step for a paid order. Call it inside the transaction that marks the order paid,
     * so the payment and its jobs are saved together or not at all.
     *
     * @throws RuntimeException when a job cannot be queued, which rolls the payment back
     */
    public static function queue(Order $order): void
    {
        if (self::$steps === array()) {
            return;
        }
        foreach (array_keys(self::$steps) as $name) {
            self::enqueue($order->getId(), (string) $name);
        }
    }

    /**
     * Queue taking back every step that can be undone, and skip an unfinished one that cannot.
     * Call it inside the transaction that marks the order refunded.
     *
     * @throws RuntimeException when a job cannot be queued, which rolls the refund back
     */
    public static function queueUndo(int $orderId): void
    {
        $order = OrderStore::find($orderId);
        if ($order === null) {
            return;
        }
        $states = self::states($order);
        foreach (array_keys(self::$steps + $states) as $name) {
            $name = (string) $name;
            if (self::canUndo($order, $name)) {
                self::enqueue($orderId, $name);
            } elseif (isset($states[$name]) && ($states[$name]['state'] ?? '') !== self::DONE) {
                self::record($orderId, $name, array('state' => self::SKIPPED));
                Db::afterCommit(static fn () => self::clearNotice($orderId, $name));
            }
        }
    }

    /** Whether a refund takes this step back; the order remembers it while the step's plugin is off. */
    public static function canUndo(Order $order, string $name): bool
    {
        return isset(self::$steps[$name])
            ? self::$steps[$name]['undo'] !== null
            : !empty(self::states($order)[$name]['undo']);
    }

    /** Whether the buyer should have what they paid for; false once the order is refunded. */
    public static function isOwed(Order $order): bool
    {
        return in_array($order->getStatus(), self::OWED, true);
    }

    /**
     * Queue a step again from the order page: its failed job if the queue still has it, a new
     * job if not (removed from the Jobs screen, or the worker died before it could record).
     *
     * @return bool false when the step is unknown, already queued, or has nothing to do for the order
     */
    public static function retry(Order $order, string $name): bool
    {
        if (!self::canRetry($order, $name)) {
            return false;
        }
        $job = (int) (self::states($order)[$name]['job'] ?? 0);
        if ($job > 0 && JobQueue::getInstance()->retry($job)) {
            self::record($order->getId(), $name, array('state' => self::WAITING, 'job' => $job));

            return true;
        }
        self::enqueue($order->getId(), $name);

        return true;
    }

    /**
     * Whether the order page should offer Try again: the step failed, or its job is gone or dead.
     * Never for a step that is not registered, or that a refunded order cannot take back.
     */
    public static function canRetry(Order $order, string $name): bool
    {
        $state = self::states($order)[$name] ?? null;
        if ($state === null || in_array($state['state'] ?? '', array(self::DONE, self::SKIPPED, self::UNDONE), true)) {
            return false;
        }
        if (!isset(self::$steps[$name]) || (!self::isOwed($order) && !self::canUndo($order, $name))) {
            return false;
        }
        if (($state['state'] ?? '') === self::FAILED) {
            return true;
        }
        $job = (int) ($state['job'] ?? 0);
        $row = $job > 0 ? Db::selectOne('SELECT s_status FROM ' . JobQueue::getInstance()->table() . ' WHERE pk_i_id = ?', array($job)) : null;

        return $row === null || $row['s_status'] === JobQueue::STATUS_ERROR;
    }

    /**
     * @throws RuntimeException when the job cannot be queued
     */
    private static function enqueue(int $orderId, string $name): void
    {
        $job = osc_job_enqueue(self::JOB, array('order_id' => $orderId, 'step' => $name), array('unique_key' => 'order:' . $orderId . ':' . $name));
        if ($job === 0) {
            throw new RuntimeException('Could not queue fulfilment step ' . $name . ' for order #' . $orderId);
        }
        self::record($orderId, $name, array('state' => self::WAITING, 'job' => $job));
    }

    public static function registerJobs(): void
    {
        osc_job_register_handler(self::JOB, static function (Job $job): void {
            self::run($job);
        });
        osc_job_describe(self::JOB, __('Order fulfilment'), static fn (array $payload): string => sprintf(
            __('Order #%1$d: %2$s'),
            (int) ($payload['order_id'] ?? 0),
            self::label((string) ($payload['step'] ?? ''))
        ));
    }

    /**
     * Each step's state on an order, in the order the steps were queued.
     *
     * @return array<string,array{state:string,at:string,undo:bool,job?:int,error?:string}>
     */
    public static function states(Order $order): array
    {
        $states = $order->meta(OrderStore::FULFILMENT);

        return is_array($states) ? $states : array();
    }

    private static function run(Job $job): void
    {
        $orderId = (int) $job->get('order_id', 0);
        $name    = (string) $job->get('step', '');
        $order   = OrderStore::find($orderId);
        if ($order === null) {
            return;
        }

        try {
            $state = self::settle($order, $name);
        } catch (Throwable $e) {
            Db::unwind('fulfilment step ' . $name);
            try {
                if (!self::recordFailure($job, $orderId, $name, $e)) {
                    return;
                }
            } catch (Throwable $ignored) {
                // The queue still records the failure below.
            }

            // The class only: a step's message may name the buyer, and the queue keeps it.
            throw new RuntimeException('Fulfilment step ' . $name . ' failed: ' . get_class($e) . ' (code ' . $e->getCode() . ')');
        }

        if (self::record($orderId, $name, array('state' => $state, 'job' => $job->id()))) {
            self::clearNotice($orderId, $name);
        }
    }

    /**
     * Record a failed try, and warn the admin on the last one. The order row is locked, so a
     * refund lands wholly before or after.
     *
     * @return bool false when a refund left nothing to try again: the step has no undo, or it was
     *              taken back and its plugin is off now
     */
    private static function recordFailure(Job $job, int $orderId, string $name, Throwable $e): bool
    {
        return DocumentStore::atomic(static function () use ($job, $orderId, $name, $e): bool {
            $order = DocumentStore::lockOrder($orderId);
            if ($order === null) {
                return false;
            }
            if (!self::isOwed($order)) {
                if (!self::canUndo($order, $name)) {
                    self::record($orderId, $name, array('state' => self::SKIPPED));

                    return false;
                }
                if (!self::isRegistered($name) && (self::states($order)[$name]['state'] ?? '') === self::UNDONE) {
                    return false;
                }
            }
            $last = $job->attempts() + 1 >= JobQueue::MAX_ATTEMPTS;
            self::record($orderId, $name, array('state' => $last ? self::FAILED : self::RETRY, 'job' => $job->id(), 'error' => get_class($e)));
            if ($last) {
                self::warnAdmin($order, $name);
            }

            return true;
        });
    }

    /**
     * Run the step while the order is owed, and its undo once it is not. The order is read again
     * after the step: a refund meanwhile may have run its undo before the step had finished.
     *
     * @return string the state to record
     */
    private static function settle(Order $order, string $name): string
    {
        $step = self::$steps[$name] ?? null;
        if ($step === null && (self::isOwed($order) || self::canUndo($order, $name))) {
            throw new RuntimeException('No fulfilment step named ' . $name . ' is registered');
        }
        if ($step !== null && self::isOwed($order)) {
            $step['step']($order);
            $order = OrderStore::find($order->getId()) ?? $order;
            if (self::isOwed($order) || $step['undo'] === null) {
                return self::DONE;
            }
        }
        if ($step === null || $step['undo'] === null) {
            return self::SKIPPED;
        }
        $step['undo']($order);

        return self::UNDONE;
    }

    /**
     * @param array<string,mixed> $state
     *
     * @return bool false when what another job recorded was kept
     */
    private static function record(int $orderId, string $name, array $state): bool
    {
        $kept = false;
        OrderStore::withMeta($orderId, static function (array $meta) use ($name, $state, &$kept): array {
            $old = (array) ($meta[OrderStore::FULFILMENT][$name] ?? array());
            $was = $old['state'] ?? '';
            // Two jobs of one step can end together: done never replaces taken back, and taken
            // back never replaces another job's failure, which may have given again since.
            $kept = ($state['state'] === self::DONE && $was === self::UNDONE)
                || ($state['state'] === self::UNDONE && in_array($was, array(self::RETRY, self::FAILED), true) && ($old['job'] ?? 0) !== $state['job']);
            if ($kept) {
                return $meta;
            }
            $undo = isset(self::$steps[$name]) ? self::$steps[$name]['undo'] !== null : !empty($old['undo']);
            $meta[OrderStore::FULFILMENT][$name] = $state + array('at' => date('Y-m-d H:i:s'), 'undo' => $undo);

            return $meta;
        });

        return !$kept;
    }

    private static function clearNotice(int $orderId, string $name): void
    {
        AdminNotices::getInstance()->clear('order_fulfil:' . $orderId . ':' . $name);
    }

    private static function warnAdmin(Order $order, string $name): void
    {
        $orderId = $order->getId();
        $owed    = self::isOwed($order);
        $title   = $owed
            ? __('Order #%1$d was paid, but "%2$s" did not finish.')
            : __('Order #%1$d was refunded, but "%2$s" was not taken back.');
        AdminNotices::getInstance()->raise('error', sprintf($title, $orderId, self::label($name)), array(
            'id'         => 'order_fulfil:' . $orderId . ':' . $name,
            'detail'     => $owed
                ? __('The buyer paid and has not received it yet. Open the order to try again.')
                : __('The buyer has the money back and still has what they bought. Open the order to try again.'),
            'link'       => '?page=billing&action=order&id=' . $orderId,
            'link_label' => __('Open the order'),
            'menu'       => 'billing',
            'submenu'    => 'billing_orders',
            'source'     => __('Orders'),
        ));
    }
}
