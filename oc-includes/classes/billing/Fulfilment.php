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

    /** Order statuses that still owe the buyer what they paid for. */
    private const OWED = array(Order::STATUS_PAID, Order::STATUS_PROCESSING, Order::STATUS_SHIPPED, Order::STATUS_DELIVERED);

    /** @var array<string,array{step:callable,label:string|callable}> */
    private static array $steps = array();

    /**
     * Add a step that runs for every paid order. Register it on every request, as job handlers are.
     *
     * @param string        $name  Lower-case letters, digits, `_` and `-`; up to 40 characters
     * @param callable      $step  function (Order $order): void
     * @param string|callable|null $label Shown on the admin order screen; a callable is
     *                                    translated when shown. The name when null
     *
     * @throws InvalidArgumentException on a bad name
     */
    public static function register(string $name, callable $step, string|callable|null $label = null): void
    {
        if (preg_match('/^[a-z0-9_-]{1,40}$/', $name) !== 1) {
            throw new InvalidArgumentException('Bad fulfilment step name: ' . $name);
        }
        self::$steps[$name] = array('step' => $step, 'label' => $label ?? $name);
    }

    /** Remove a step. For tests. */
    public static function forget(string $name): void
    {
        unset(self::$steps[$name]);
    }

    public static function label(string $name): string
    {
        $label = self::$steps[$name]['label'] ?? $name;

        return is_callable($label) ? (string) $label() : $label;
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
            self::enqueue($order->getId(), $name);
        }
    }

    /**
     * Queue a step again from the order page: its failed job if the queue still has it, a new
     * job if not (removed from the Jobs screen, or the worker died before it could record).
     *
     * @return bool false when the order is no longer owed, the step is unknown or already queued
     */
    public static function retry(Order $order, string $name): bool
    {
        if (!isset(self::$steps[$name]) || !in_array($order->getStatus(), self::OWED, true) || !self::canRetry($order, $name)) {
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
     */
    public static function canRetry(Order $order, string $name): bool
    {
        $state = self::states($order)[$name] ?? null;
        if ($state === null || in_array($state['state'] ?? '', array(self::DONE, self::SKIPPED), true)) {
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
     * @return array<string,array{state:string,at:string,job?:int,error?:string}>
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
        if (!in_array($order->getStatus(), self::OWED, true)) {
            self::record($orderId, $name, array('state' => self::SKIPPED));

            return;
        }

        try {
            $step = self::$steps[$name]['step'] ?? null;
            if ($step === null) {
                throw new RuntimeException('No fulfilment step named ' . $name . ' is registered');
            }
            $step($order);
        } catch (Throwable $e) {
            Db::unwind('fulfilment step ' . $name);
            $last = $job->attempts() + 1 >= JobQueue::MAX_ATTEMPTS;
            try {
                self::record($orderId, $name, array('state' => $last ? self::FAILED : self::RETRY, 'job' => $job->id(), 'error' => get_class($e)));
                if ($last) {
                    self::warnAdmin($orderId, $name);
                }
            } catch (Throwable $ignored) {
                // The queue still records the failure below.
            }

            // The class only: a step's message may name the buyer, and the queue keeps it.
            throw new RuntimeException('Fulfilment step ' . $name . ' failed: ' . get_class($e) . ' (code ' . $e->getCode() . ')');
        }

        self::record($orderId, $name, array('state' => self::DONE, 'job' => $job->id()));
        AdminNotices::getInstance()->clear('order_fulfil:' . $orderId . ':' . $name);
    }

    /**
     * @param array<string,mixed> $state
     */
    private static function record(int $orderId, string $name, array $state): void
    {
        OrderStore::withMeta($orderId, static function (array $meta) use ($name, $state): array {
            $meta[OrderStore::FULFILMENT][$name] = $state + array('at' => date('Y-m-d H:i:s'));

            return $meta;
        });
    }

    private static function warnAdmin(int $orderId, string $name): void
    {
        AdminNotices::getInstance()->raise('error', sprintf(__('Order #%1$d was paid, but "%2$s" did not finish.'), $orderId, self::label($name)), array(
            'id'         => 'order_fulfil:' . $orderId . ':' . $name,
            'detail'     => __('The buyer paid and has not received it yet. Open the order to try again.'),
            'link'       => '?page=billing&action=order&id=' . $orderId,
            'link_label' => __('Open the order'),
            'menu'       => 'billing',
            'submenu'    => 'billing_orders',
            'source'     => __('Orders'),
        ));
    }
}
