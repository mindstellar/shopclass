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

namespace mindstellar\location;

use mindstellar\database\Connection;
use mindstellar\database\Db;
use mindstellar\database\DbException;
use mindstellar\job\Job;
use mindstellar\job\JobRegistry;
use mindstellar\job\JobWorker;
use mindstellar\model\KeyValue;

/**
 * Fills one language's place names for every installed country, split over several web requests.
 * It keeps its place in t_key_value, as LocationImportJob does.
 */
final class LocationNamesJob
{
    public const TYPE = 'location.names';

    private const GROUP = 'location_names';

    /** An abandoned job is forgotten after a day. */
    private const KEEP = 86400;

    /** How long a finished job still answers a repeated last batch. */
    private const KEEP_FINISHED = 600;

    /** Seconds a batch waits for one already running for the same language. */
    private const LOCK_WAIT = 5;

    public function __construct(
        private readonly LocationNamesRun $run = new LocationNamesRun(),
        private readonly KeyValue $kv = new KeyValue()
    ) {
    }

    /** A non-batched country install finishes its names on the normal job queue. */
    public static function register(): void
    {
        JobRegistry::register(self::TYPE, static function (Job $job): void {
            $code = (string) $job->get('code');
            $run = new LocationNamesRun();
            $state = $job->get('state') ?? $run->start(LocationNamesRun::siteLocales(), [$code]);
            $state = $run->step($state, microtime(true) + LocationImportJob::BATCH_SECONDS);
            if (!$state['done']) {
                $job->repeat(['code' => $code, 'state' => $state]);
            }
        });
        JobRegistry::describe(self::TYPE, __('Place names per language'), static fn (array $p): string => (string) ($p['code'] ?? ''));
    }

    /** The country is installed even when its optional names cannot be queued. */
    public static function queueCountry(string $code): void
    {
        try {
            if (LocationNamesRun::siteLocales() === []) {
                return;
            }
            if (osc_job_enqueue(self::TYPE, ['code' => $code], ['unique_key' => $code]) === 0) {
                error_log('Shopclass place names: could not queue ' . $code);

                return;
            }
            JobWorker::afterResponse(self::TYPE);
        } catch (\Throwable $e) {
            error_log('Shopclass place names: ' . $e->getMessage());
        }
    }

    /**
     * Start (batch 0) or continue the fill. A start while one is unfinished carries that one on.
     *
     * @param string[] $codes countries to fill, read on a start only
     *
     * @return array<string,mixed> the LocationNamesRun state; busy when another request holds the job
     */
    public function run(string $locale, array $codes, int $batch, float $seconds = LocationImportJob::BATCH_SECONDS): array
    {
        $work = function () use ($locale, $codes, $batch, $seconds): array {
            $state = $this->load($locale);
            if ($state === null || ($batch === 0 && $state['done'])) {
                $state = $this->run->start([$locale], $codes);
            }
            if (!$state['done']) {
                $state = $this->run->step($state, microtime(true) + $seconds);
            }
            $this->kv->set(
                self::GROUP,
                $locale,
                (string) json_encode($state),
                time() + ($state['done'] ? self::KEEP_FINISHED : self::KEEP)
            );

            return $state;
        };

        return Connection::getInstance()->withNamedLock(
            Db::lockName('osc_location_names_', $locale),
            self::LOCK_WAIT,
            $work,
            // A server that cannot lock at all works without one: two fills at once only repeat each other.
            fn (?DbException $e): array => $e !== null
                ? $work()
                : ['busy' => true, 'done' => false, 'progress' => (float) ($this->load($locale)['progress'] ?? 0.0)]
        );
    }

    /**
     * @return array<string,mixed>|null
     */
    private function load(string $locale): ?array
    {
        $row   = $this->kv->get(self::GROUP, $locale);
        $state = $row === null ? null : json_decode((string) $row['value'], true);

        return is_array($state) && isset($state['locales'], $state['report'], $state['done']) ? $state : null;
    }
}
