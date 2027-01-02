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
use mindstellar\model\KeyValue;

/**
 * One country's import split over several web requests, so none runs into a host's gateway timeout.
 * start() downloads the country; each step() imports about BATCH_SECONDS of it and keeps its place in t_key_value.
 * Once the places are in, further steps fill their names in the site's other languages.
 */
final class LocationImportJob
{
    /** Seconds of import work one request does; it stops at the next slice after this. */
    public const BATCH_SECONDS = 8.0;

    private const GROUP = 'location_import';

    /** An abandoned job is forgotten after a day. */
    private const KEEP = 86400;

    /** How long a finished job still answers a repeated last batch. */
    private const KEEP_FINISHED = 600;

    /** Times the same batch of names is tried before the import ends without the rest of them. */
    private const NAME_TRIES = 2;

    /** Seconds a batch waits for one already running for the same country. */
    private const LOCK_WAIT = 5;

    /** @var callable(array<string,mixed>, string): bool writes the country's ndjson to a path */
    private $fetch;

    public function __construct(
        private bool $dryRun = false,
        ?callable $fetch = null,
        private KeyValue $kv = new KeyValue(),
        private LocationNamesRun $names = new LocationNamesRun()
    ) {
        $this->fetch = $fetch ?? static fn (array $entry, string $path): bool => self::download($entry, $path);
    }

    /**
     * Start (batch 0) or continue (later batches) the import of one catalog country.
     *
     * @param array<string,mixed> $entry a row from LocationCatalog::status()
     * @param int                 $batch 0 to start
     *
     * @return array<string,mixed> see start() and step()
     */
    public function run(array $entry, int $batch): array
    {
        return $batch === 0 ? $this->start($entry) : $this->step((string) $entry['code']);
    }

    /**
     * Download the country and store a fresh job. A job still running for the country is
     * carried on instead, so a second admin or tab does not throw its work away.
     *
     * @param array<string,mixed> $entry a row from LocationCatalog::status()
     *
     * @return array{ok:bool, done:bool, progress:float, busy?:bool, error?:string}
     */
    public function start(array $entry): array
    {
        $code = strtoupper((string) $entry['code']);

        return $this->locked($code, function () use ($code, $entry): array {
            $job = $this->load($code);
            if ($job !== null && empty($job['finished'])) {
                return array('ok' => true, 'done' => false, 'progress' => (float) ($job['batch']['progress'] ?? 0.0));
            }
            $this->forget($code);
            self::purgeOldFiles();
            $path = osc_uploads_path() . 'locations-' . bin2hex(random_bytes(8)) . '.ndjson';
            if (!($this->fetch)($entry, $path)) {
                @unlink($path);

                return array('ok' => false, 'done' => true, 'progress' => 0.0, 'error' => 'could not download ' . (string) $entry['file']);
            }
            $this->save($code, array('entry' => $entry, 'path' => $path, 'batch' => array()), self::KEEP);

            return array('ok' => true, 'done' => false, 'progress' => 0.0);
        });
    }

    /**
     * Import the next batch of a started country. A batch asked for again after the last one
     * finished answers done, and one asked for while another runs answers busy.
     *
     * @param string $code    ISO2 code the job was started for
     * @param float  $seconds how long this batch may work
     *
     * @return array{ok:bool, done:bool, progress:float, busy?:bool, report?:array<string,mixed>, entry?:array<string,mixed>, error?:string}
     */
    public function step(string $code, float $seconds = self::BATCH_SECONDS): array
    {
        $code = strtoupper($code);

        return $this->locked($code, function () use ($code, $seconds): array {
            $job = $this->load($code);
            if ($job === null) {
                return array('ok' => false, 'done' => true, 'progress' => 0.0, 'error' => 'no import was started for ' . $code);
            }
            if (!empty($job['finished'])) {
                return array('ok' => true, 'done' => true, 'progress' => 1.0, 'report' => (array) $job['report'], 'entry' => (array) $job['entry']);
            }
            if (isset($job['names'])) {
                return $this->nameStep($code, $job, $seconds);
            }
            // A cleaned-out upload folder only costs the download again.
            if (!is_file((string) $job['path']) && !($this->fetch)($job['entry'], (string) $job['path'])) {
                return array('ok' => false, 'done' => true, 'progress' => 0.0, 'error' => 'could not download ' . (string) $job['entry']['file']);
            }

            $batch = (new LocationImporter($this->dryRun))->importNdjsonBatch(
                (string) $job['path'],
                (array) $job['batch'],
                microtime(true) + $seconds,
                function (array $batch) use ($code, $job): void {
                    $this->save($code, array('batch' => $batch) + $job, self::KEEP);
                }
            );
            $report = (array) $batch['report'];
            if (isset($report['error'])) {
                $this->forget($code);

                return array('ok' => false, 'done' => true, 'progress' => 0.0, 'error' => (string) $report['error']);
            }
            if ($batch['done']) {
                $this->forget($code);
                if (!$this->dryRun && (string) ($job['entry']['sha'] ?? '') !== '') {
                    (new LocationCatalog())->markInstalled($code, (string) $job['entry']['sha']);
                }
                if (!$this->dryRun && LocationNamesRun::siteLocales() !== array()) {
                    // Saved before any names are fetched, so a slow catalog cannot lose the finished import.
                    $this->save($code, array('entry' => $job['entry'], 'report' => $report, 'path' => '', 'names' => array()), self::KEEP);

                    return array('ok' => true, 'done' => false, 'progress' => 0.99);
                }
                $this->finish($code, $job['entry'], $report);
            }

            return array('ok' => true, 'done' => (bool) $batch['done'], 'progress' => (float) $batch['progress'], 'report' => $report, 'entry' => (array) $job['entry']);
        });
    }

    /**
     * Fill names for one batch. The country is already imported, so a failure here only ends the job.
     *
     * @param array<string,mixed> $job
     *
     * @return array{ok:bool, done:bool, progress:float, report?:array<string,mixed>, entry?:array<string,mixed>}
     */
    private function nameStep(string $code, array $job, float $seconds): array
    {
        $tries = (int) ($job['tries'] ?? 0);
        $names = array('done' => true);
        if ($tries < self::NAME_TRIES) {
            // Counted first: a batch the host kills never gets to count itself.
            $this->save($code, array('tries' => $tries + 1) + $job, self::KEEP);
            try {
                $state = (array) $job['names'];
                $state = $state === array() ? $this->names->start(LocationNamesRun::siteLocales(), array($code)) : $state;
                $names = $this->names->step($state, microtime(true) + $seconds);
            } catch (\Throwable $e) {
                error_log('Shopclass place names: ' . $e->getMessage());
            }
        }
        if (!$names['done']) {
            $this->save($code, array('names' => $names, 'tries' => 0) + $job, self::KEEP);

            return array('ok' => true, 'done' => false, 'progress' => 0.99);
        }
        LocationNamesRun::discard((string) ($job['names']['path'] ?? ''));
        $this->finish($code, (array) $job['entry'], (array) $job['report']);

        return array('ok' => true, 'done' => true, 'progress' => 1.0, 'report' => (array) $job['report'], 'entry' => (array) $job['entry']);
    }

    /**
     * Keep a short marker that answers the last batch when it is asked for again.
     *
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $report
     */
    private function finish(string $code, array $entry, array $report): void
    {
        $this->save($code, array('finished' => true, 'entry' => $entry, 'report' => $report, 'path' => ''), self::KEEP_FINISHED);
    }

    /**
     * Run $work holding this country's lock. When another request holds it past LOCK_WAIT,
     * answer busy so the caller asks again, rather than import the same rows twice.
     *
     * @param callable(): array<string,mixed> $work
     *
     * @return array<string,mixed>
     */
    private function locked(string $code, callable $work): array
    {
        return Connection::getInstance()->withNamedLock($this->lockName($code), self::LOCK_WAIT, $work, function () use ($code): array {
            $job = $this->load($code);

            return array('ok' => true, 'done' => false, 'busy' => true, 'progress' => (float) ($job['batch']['progress'] ?? 0.0));
        });
    }

    /**
     * The lock's name, scoped to this database since lock names are server-wide.
     */
    public function lockName(string $code): string
    {
        return Db::lockName('osc_location_import_', $this->key(strtoupper($code)));
    }

    /**
     * Delete country files an abandoned job left behind.
     */
    public static function purgeOldFiles(): void
    {
        $pattern = osc_uploads_path() . 'locations-*.ndjson';
        foreach (array_merge(glob($pattern) ?: [], glob($pattern . '.ids') ?: []) as $file) {
            if (@filemtime($file) < time() - self::KEEP) {
                @unlink($file);
            }
        }
    }

    /**
     * Write one catalog country to $path as ndjson, from the whole-file form when the catalog
     * offers no ndjson or it fails its checksum.
     *
     * @param array<string,mixed> $entry a row from LocationCatalog::status()
     * @param string              $path
     *
     * @return bool
     */
    private static function download(array $entry, string $path): bool
    {
        $catalog = new LocationCatalog();
        if ((string) ($entry['ndjson'] ?? '') !== '') {
            $file = $catalog->countryNdjsonFile((string) $entry['ndjson'], (string) ($entry['ndjson_sha'] ?? ''));
            if ($file !== null) {
                return @rename($file, $path) || (@copy($file, $path) && @unlink($file));
            }
        }
        $data = $catalog->countryFile((string) $entry['file']);

        return $data !== null && LocationImporter::writeNdjson($data, $path);
    }

    private function key(string $code): string
    {
        return $code . ($this->dryRun ? '.preview' : '');
    }

    /**
     * @return array<string,mixed>|null
     */
    private function load(string $code): ?array
    {
        $row = $this->kv->get(self::GROUP, $this->key($code));
        $job = $row === null ? null : json_decode((string) $row['value'], true);

        return is_array($job) && isset($job['path'], $job['entry']) ? $job : null;
    }

    /**
     * @param array<string,mixed> $job
     */
    private function save(string $code, array $job, int $keep): void
    {
        $this->kv->set(self::GROUP, $this->key($code), (string) json_encode($job, JSON_INVALID_UTF8_SUBSTITUTE), time() + $keep);
    }

    private function forget(string $code): void
    {
        $job  = $this->load($code);
        $path = $job === null ? '' : (string) $job['path'];
        // Only a file this class wrote in the upload folder is deleted.
        if ($path !== '' && dirname((string) realpath($path)) === rtrim((string) realpath(osc_uploads_path()), '/')) {
            @unlink($path);
        }
        $this->kv->delete(self::GROUP, $this->key($code));
    }
}
