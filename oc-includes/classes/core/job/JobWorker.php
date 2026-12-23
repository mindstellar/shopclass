<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\job;

use mindstellar\cache\CacheGroup;
use mindstellar\database\Db;
use mindstellar\database\DbException;
use Throwable;

/**
 * Drains the queue for as long as it is given.
 *
 * Runs on the `cron` hook, from `oc-cli.php jobs:run`, and wherever an admin screen wants
 * a job to happen now. It costs two short queries when the queue is empty, which is the normal
 * case on a site that never queues anything.
 *
 * Handlers are registered through the `register_jobs` hook before the first claim, so a
 * plugin's handler exists even in a cron request that loaded nothing else of its.
 */
final class JobWorker
{
    /** @var bool whether register_jobs has been fired this request */
    private static $registered = false;

    /** Job types that run while a backup is restored; nothing else does. */
    public const RESTORE_TYPES = 'backup.';

    /** @var string|null the .maintenance file read, when not the site's own */
    private static $maintenance = null;

    /** @var array<int,array{row:array<string,string|null>,begun:bool}> claimed jobs not finished yet, by id */
    private static array $held = [];

    /** @var bool whether handBack() runs at shutdown */
    private static bool $guarded = false;

    /** @var string|null memory freed at shutdown, so handBack() can work after a memory limit */
    private static ?string $reserve = null;

    /** Failures in a row, in one run, after which the rest of a type is held back. */
    public const FAILING_AFTER = 2;

    /** How long a failing type is held back. */
    public const FAILING_WAIT = 300;

    /** A job slower than this is named in the run log. */
    public const SLOW_SECONDS = 30;

    /** @var array<string,true> type prefixes that already have an after-response run this request */
    private static array $afterResponse = [];

    /**
     * Claim and run jobs until the queue is drained or the budget is spent.
     *
     * @param int         $maxSeconds wall-clock budget for this tick
     * @param int         $batch      jobs claimed per round
     * @param string|null $typePrefix run only the types that start with this
     *
     * @return int how many jobs ran, whether they succeeded or not
     */
    public static function run(int $maxSeconds = 20, int $batch = 20, ?string $typePrefix = null): int
    {
        self::registerHandlers();

        $queue = JobQueue::getInstance();
        foreach ($queue->recoverStale() as $row) {
            self::gaveUp((int) $row['pk_i_id'], (string) $row['s_type'], self::payloadOf($row), JobQueue::STOPPED);
        }
        if ($queue->count(JobQueue::STATUS_PENDING) === 0) {
            return 0;
        }
        $only = $typePrefix;
        // Mid-restore other jobs would work on half-restored data, so only the restore goes on.
        // A run for one prefix then goes ahead only when that prefix is inside the restore types.
        if (self::restoring()) {
            if ($only !== null && !str_starts_with($only, self::RESTORE_TYPES)) {
                return 0;
            }
            $only ??= self::RESTORE_TYPES;
        }

        $start    = time();
        $ran      = 0;
        $outcomes = array();
        $types    = array();
        $failures = array();
        $aside    = array();
        $slow     = array();
        self::guard();

        while ((time() - $start) < $maxSeconds) {
            $rows = $queue->claim($batch, $only, $aside);
            if ($rows === array()) {
                break;
            }
            foreach ($rows as $row) {
                self::$held[(int) $row['pk_i_id']] = array('row' => $row, 'begun' => false);
            }

            foreach ($rows as $row) {
                $id   = (int) $row['pk_i_id'];
                $type = (string) $row['s_type'];
                if (in_array($type, $aside, true)) {
                    continue;
                }
                $began   = time();
                try {
                    $mine = $queue->begin($id, (string) $row['s_worker']);
                } catch (DbException $e) {
                    error_log('Job ' . $type . ' #' . $id . ' could not start: ' . $e->getMessage());
                    continue;
                }
                if (!$mine) {
                    unset(self::$held[$id]);
                    continue;
                }
                self::$held[$id]['begun'] = true;
                $outcome = self::process($queue, $row);
                unset(self::$held[$id]);
                $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1;
                $types[$type]       = ($types[$type] ?? 0) + 1;
                $ran++;
                if (time() - $began >= self::SLOW_SECONDS) {
                    $slow[] = JobRegistry::name($type) . ' #' . $id . ' (' . (time() - $began) . ' s)';
                }

                // With a mail server down, every email waits out the timeout and nothing else gets a turn.
                $failures[$type] = in_array($outcome, array('failing', 'gave_up'), true) ? ($failures[$type] ?? 0) + 1 : 0;
                if ($failures[$type] >= self::FAILING_AFTER) {
                    $aside[] = $type;
                }

                // A single job can outlast the budget -- a category batch, a large
                // upload. Stop there, and hand back the claimed jobs not yet run.
                if ((time() - $start) >= $maxSeconds) {
                    break;
                }
            }
            $left = array_intersect_key(self::$held, array_flip(array_column($rows, 'pk_i_id')));
            // Within the budget only a failing type is left over, and that one is held back next.
            $queue->release(array_keys($left), (time() - $start) >= $maxSeconds, (string) $rows[0]['s_worker']);
            self::$held = array_diff_key(self::$held, $left);
            foreach ($aside as $type) {
                $queue->setAside($type, self::FAILING_WAIT);
            }
        }

        if ($ran > 0) {
            self::logRun($outcomes, $types, $slow);
        }

        return $ran;
    }

    /**
     * Hand jobs back when a handler ends PHP, instead of leaving them locked for 15 minutes.
     *
     * @return void
     */
    private static function guard(): void
    {
        self::$reserve ??= str_repeat('x', 262144);
        if (!self::$guarded) {
            self::$guarded = true;
            register_shutdown_function(static fn () => self::handBack());
        }
    }

    /**
     * PHP is ending: the job that was running has failed, the ones behind it have not run.
     *
     * @return void
     */
    private static function handBack(): void
    {
        self::$reserve = null;
        $held          = self::$held;
        self::$held    = array();
        if ($held === array()) {
            return;
        }
        try {
            Db::unwind('a job that ended PHP');
            $queue = JobQueue::getInstance();
            $fatal = error_get_last();
            $error = $fatal !== null && in_array($fatal['type'], array(E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR), true)
                ? 'PHP stopped: ' . $fatal['message'] : JobQueue::STOPPED;
            foreach ($held as $id => $one) {
                if ($one['begun']) {
                    self::failed($queue, $id, (string) $one['row']['s_type'], self::payloadOf($one['row']), $error, (string) $one['row']['s_worker']);
                } else {
                    $queue->release(array($id), true, (string) $one['row']['s_worker']);
                }
            }
        } catch (Throwable $e) {
            error_log('Jobs handed back at shutdown: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string,string|null> $row
     *
     * @return array<string,mixed>
     */
    private static function payloadOf(array $row): array
    {
        $payload = json_decode((string) $row['s_payload'], true);

        return is_array($payload) ? $payload : array();
    }

    /**
     * The call that sends the response and lets the script go on: PHP-FPM's or LiteSpeed's.
     *
     * @return string|null null when this server has none
     */
    public static function finishFunction(): ?string
    {
        foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $name) {
            if (function_exists($name)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Run the due jobs of $typePrefix once this request's response has been sent, for at most $maxSeconds.
     * Only one request runs them at a time; without PHP-FPM or LiteSpeed nothing happens and the jobs wait for the next run.
     */
    public static function afterResponse(string $typePrefix, int $maxSeconds = 10): void
    {
        if (isset(self::$afterResponse[$typePrefix])) {
            return;
        }
        self::$afterResponse[$typePrefix] = true;

        // Registered after the CSRF guard's shutdown function, which must finish the page first.
        register_shutdown_function(static function () use ($typePrefix, $maxSeconds): void {
            $finish = self::finishFunction();
            if (defined('__FROM_CRON__') || $finish === null) {
                return;
            }
            $finish();
            // The visitor's next page must not wait for the session lock.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            ignore_user_abort(true);
            // Bounded, never 0: a job started near the end of the budget may run past it.
            if (function_exists('set_time_limit')) {
                @set_time_limit($maxSeconds + 60);
            }
            // __FROM_CRON__ stays undefined: a run for another prefix later in this request would read it as a cron run and skip.
            try {
                // One sender per prefix: other pages skip their run, and other job types are not held back.
                Db::withNamedLock(
                    Db::lockName('osc_jobs_', substr(md5($typePrefix), 0, 12)),
                    0,
                    static fn (): int => self::run($maxSeconds, 20, $typePrefix),
                    static fn (): int => 0
                );
            } catch (Throwable $e) {
                error_log('Jobs ' . $typePrefix . '* after the response: ' . get_class($e) . ': ' . $e->getMessage());
            }
        });
    }

    /** Seconds a listener waits for a signal before it looks for due jobs anyway. */
    public const LISTEN_WAIT = 30;

    /** Seconds a listener sleeps between looks when no Redis-protocol cache carries signals. */
    public const LISTEN_POLL = 5;

    /** Seconds between runs of the scheduled tasks, from a listener or from auto-cron. */
    public const SCHEDULE_EVERY = 300;

    /**
     * Run jobs as soon as they are due, for $maxSeconds: while jobs are due, call $work; then
     * wait for JobQueue's signal, or sleep without one. $schedule runs at the start and every
     * SCHEDULE_EVERY seconds after.
     *
     * @param int                 $maxSeconds how long to listen
     * @param callable():void     $work       runs due jobs; the CLI starts a fresh `jobs:work`
     * @param callable(int):void|null $sleep  for tests
     * @param callable():void|null $schedule  runs the due scheduled tasks; the CLI starts `cron --type=due`
     *
     * @return int how many times $work was called
     */
    public static function listen(int $maxSeconds, callable $work, ?callable $sleep = null, ?callable $schedule = null): int
    {
        $sleep ??= static function (int $seconds): void {
            sleep($seconds);
        };
        $queue  = JobQueue::getInstance();
        $start  = time();
        $called = 0;
        $ticked = null;

        while (($left = $maxSeconds - (time() - $start)) > 0) {
            if ($schedule !== null && ($ticked === null || time() - $ticked >= self::SCHEDULE_EVERY)) {
                $ticked = time();
                CacheGroup::forgetGenerations();
                $schedule();
            }
            $due = $queue->stats()['due'];
            if ($due > 0) {
                $work();
                $called++;
                // Jobs it could not take, such as other jobs during a restore, are waited out.
                if ($queue->stats()['due'] < $due) {
                    continue;
                }
            }
            if ($queue->waitForWake(min(self::LISTEN_WAIT, $left)) === null) {
                $sleep(min(self::LISTEN_POLL, $left));
            }
        }

        return $called;
    }

    /**
     * One activity-log row per worker pass that did anything, so there is a history of
     * the work after the finished jobs have left the queue.
     *
     * @param array<string,int> $outcomes outcome => count
     * @param array<string,int> $types    type => count
     * @param string[]          $slow     jobs slower than SLOW_SECONDS
     *
     * @return void
     */
    private static function logRun(array $outcomes, array $types, array $slow): void
    {
        $words = array(
            'done'    => __('%d done'),
            'repeat'  => __('%d continuing'),
            'retry'   => __('%d to retry'),
            'gave_up' => __('%d gave up'),
        );
        // A handler that set its own wait counts as a retry like any other here.
        $outcomes['retry'] = ($outcomes['retry'] ?? 0) + ($outcomes['failing'] ?? 0);
        $parts             = array();
        foreach ($words as $outcome => $word) {
            if (!empty($outcomes[$outcome])) {
                $parts[] = sprintf($word, $outcomes[$outcome]);
            }
        }
        $names = array();
        foreach ($types as $type => $count) {
            $names[] = JobRegistry::name($type) . ' (' . $count . ')';
        }

        self::log('run', 0, implode(', ', $parts) . ': ' . implode(', ', $names)
            . ($slow !== array() ? '. ' . sprintf(__('Slow: %s'), implode(', ', array_slice($slow, 0, 5))) : ''));
    }

    /**
     * Write a row in the activity log under the Jobs section.
     *
     * @param string $action
     * @param int    $id
     * @param string $text
     *
     * @return void
     */
    public static function log(string $action, int $id, string $text): void
    {
        \Log::getInstance()->insertLog('jobs', $action, $id, mb_substr($text, 0, 250), 'system', 0);
    }

    /**
     * Fire `register_jobs` once per request, so every handler is known before the first
     * claim. Core's own handlers hang off this hook too -- there is no privileged path.
     *
     * @return void
     */
    public static function registerHandlers(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        osc_run_hook('register_jobs');
    }

    /**
     * Run one job. Never throws: a handler's error is recorded on its own row.
     *
     * @param JobQueue                  $queue
     * @param array<string,string|null> $row a t_job_queue row
     *
     * @return string done|repeat|retry|failing|gave_up
     */
    private static function process(JobQueue $queue, array $row): string
    {
        $id   = (int) $row['pk_i_id'];
        $type = (string) $row['s_type'];
        $mine = (string) $row['s_worker'];
        // The worker outlives a request, so each job reads cache generations afresh.
        CacheGroup::forgetGenerations();

        $handler = JobRegistry::handler($type);
        if ($handler === null) {
            // Not thrown away. It backs off and eventually dead-letters with a message
            // that names the type, because the usual cause is a plugin that was
            // deactivated with its jobs still queued -- and reactivating it should be
            // enough to let them run.
            return self::failed($queue, $id, $type, array(), 'No handler registered for job type "' . $type . '"', $mine);
        }

        $payload = self::payloadOf($row);
        $job     = new Job($row, $payload);

        try {
            \mindstellar\auth\Actor::runAsSystem(static fn () => $handler($job));
        } catch (Throwable $e) {
            Db::unwind('the end of job ' . $type);
            $retry = $e instanceof JobRetry ? $e : null;

            if ($retry === null) {
                error_log('Job ' . $type . ' #' . $id . ' failed: ' . $e);
            }
            // A PHP error is a bug in the handler, so its author needs the place.
            $error   = $e instanceof \Error ? substr($e->getMessage(), 0, 180) . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')' : $e->getMessage();
            $outcome = self::failed($queue, $id, $type, $payload, $error, $mine, $retry?->delay(), $retry?->maxAttempts());

            // JobRetry is a handler's own plan for this one job, so it says nothing about its type.
            return $retry !== null && $outcome === 'failing' ? 'retry' : $outcome;
        }

        // A begin() the handler left open is undone, so it cannot hold or block the jobs after it.
        if (Db::unwind('the end of job ' . $type)) {
            return self::failed($queue, $id, $type, $payload, 'The job left a transaction open, so its writes were rolled back', $mine);
        }

        $repeat = $job->repeatRequest();
        if ($repeat !== null) {
            $queue->repeat($id, $repeat['payload'], $repeat['delay'], $mine);

            return 'repeat';
        }

        $queue->complete($id, $mine);

        return 'done';
    }

    /**
     * Record a failure. A job that has used its last try is logged, because it now
     * waits for someone.
     *
     * @param JobQueue            $queue
     * @param int                 $id
     * @param string              $type
     * @param array<string,mixed> $payload
     * @param string              $error
     * @param string              $worker      the token the job was claimed under
     * @param int|null            $delay       the handler's own wait before the next try
     * @param int|null            $maxAttempts the handler's own try limit
     *
     * @return string failing|gave_up
     */
    private static function failed(JobQueue $queue, int $id, string $type, array $payload, string $error, string $worker, ?int $delay = null, ?int $maxAttempts = null): string
    {
        if (!$queue->fail($id, $error, $delay, $maxAttempts, $worker)) {
            return 'failing';
        }
        self::gaveUp($id, $type, $payload, $error);

        return 'gave_up';
    }

    /**
     * @param int                 $id
     * @param string              $type
     * @param array<string,mixed> $payload
     * @param string              $error
     *
     * @return void
     */
    private static function gaveUp(int $id, string $type, array $payload, string $error): void
    {
        $detail = JobRegistry::detail($type, $payload);
        self::log('gave_up', $id, JobRegistry::name($type) . ($detail !== '' ? ' - ' . $detail : '') . ': ' . $error);
        osc_run_hook('job_gave_up', $type, $payload, $error, $id);
    }

    /**
     * Forget that `register_jobs` has run, so the next call fires it again. For tests.
     *
     * @return void
     */
    public static function resetRegistration(): void
    {
        self::$registered = false;
    }

    /**
     * Whether a backup is being restored, so only its own jobs may run.
     *
     * @return bool
     */
    public static function restoring(): bool
    {
        $file = self::$maintenance ?? (defined('ABS_PATH') ? ABS_PATH . '.maintenance' : '');

        return $file !== '' && function_exists('osc_maintenance_is_restoring') && osc_maintenance_is_restoring($file);
    }

    /**
     * Read another .maintenance file, for tests; null for the site's own.
     *
     * @param string|null $path
     *
     * @return void
     */
    public static function useMaintenanceFile(?string $path): void
    {
        self::$maintenance = $path;
    }
}
