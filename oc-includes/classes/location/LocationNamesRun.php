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

/**
 * Fills place names for a list of languages and countries from the catalog, a time-limited step
 * at a time. The state is a plain array, so a caller can keep it between requests. A file that
 * cannot be read is counted and passed over: names are an extra, never a reason to fail.
 */
final class LocationNamesRun
{
    /** @var callable(string, string): ?string downloads a file (path, sha256) and returns its local path */
    private $download;

    public function __construct(
        private readonly LocationCatalog $catalog = new LocationCatalog(),
        private readonly bool $dryRun = false,
        ?callable $download = null
    ) {
        $this->download = $download ?? fn (string $file, string $sha): ?string => $this->catalog->countryNdjsonFile($file, $sha);
    }

    /**
     * @param string[] $locales site languages, like el_GR
     * @param string[] $codes   country codes
     *
     * @return array<string,mixed> the state step() takes; done at once when the catalog has none of these languages
     */
    public function start(array $locales, array $codes): array
    {
        LocationImportJob::purgeOldFiles();
        $locales = array_values(array_filter($locales, fn (string $locale): bool => $this->catalog->namesLanguage($locale) !== null));
        $none    = $locales === [] || $codes === [];

        return [
            'locales' => $locales, 'codes' => array_map('strtoupper', array_values($codes)), 'locale' => 0,
            'files' => null, 'at' => 0, 'path' => '', 'offset' => 0, 'prune' => null, 'rows' => 0, 'total' => 0,
            'read' => 0, 'failed' => [], 'report' => LocationNameImporter::EMPTY_REPORT, 'done' => $none, 'progress' => $none ? 1.0 : 0.0,
        ];
    }

    /**
     * @param array<string,mixed> $state    from start() or the last step()
     * @param float|null          $deadline microtime(true) after which no new work starts; null runs to the end
     *
     * @return array<string,mixed> read counts the files that were filled from, failed names the rest
     */
    public function step(array $state, ?float $deadline = null): array
    {
        $importer = new LocationNameImporter($this->dryRun);
        while (isset($state['locales'][$state['locale']])) {
            $locale = $state['locales'][$state['locale']];
            if ($state['files'] === null) {
                $state = $this->openLocale($state, $locale);
            } elseif (isset($state['files'][$state['at']])) {
                $state = $this->file($state, $importer, $locale, $state['files'][$state['at']], $deadline);
            } else {
                $state['locale']++;
                $state['files'] = null;
                continue;
            }
            if ($deadline !== null && microtime(true) >= $deadline) {
                break;
            }
        }
        if (is_array($state['files']) && !isset($state['files'][$state['at']])) {
            $state['locale']++;
            $state['files'] = null;
        }
        $state['done']     = !isset($state['locales'][$state['locale']]);
        $state['progress'] = $state['done'] ? 1.0 : min(
            0.99,
            ($state['locale'] + ($state['files'] === null ? 0 : $state['rows'] / max(1, $state['total']))) / count($state['locales'])
        );

        return $state;
    }

    /**
     * List one language's files. A country the language has no file for stays in the list with an
     * empty one, so names an older release gave it are taken back.
     *
     * @param array<string,mixed> $state
     *
     * @return array<string,mixed>
     */
    private function openLocale(array $state, string $locale): array
    {
        $index = $this->catalog->namesIndex($locale);
        if ($index === null) {
            error_log('Shopclass place names: could not read the list of files for ' . $locale);
            $state['failed'][] = $locale;
        }
        $files = [];
        foreach ($index === null ? [] : $state['codes'] as $code) {
            $files[] = ['code' => $code] + ($index[$code] ?? ['file' => '', 'sha' => '', 'rows' => 0]);
        }
        $state['files'] = $files;
        $state['at']    = 0;
        $state['rows']  = 0;
        $state['total'] = array_sum(array_column($files, 'rows'));

        return $state;
    }

    /**
     * Fill from one file until it ends or the deadline passes.
     *
     * @param array<string,mixed>                                 $state
     * @param array{code:string,file:string,sha:string,rows:int} $file
     *
     * @return array<string,mixed>
     */
    private function file(array $state, LocationNameImporter $importer, string $locale, array $file, ?float $deadline): array
    {
        try {
            if ($file['file'] === '') {
                $state['prune'] ??= 0;
            } elseif ($state['path'] === '' || !is_file($state['path'])) {
                $state['path'] = (string) ($this->download)($file['file'], $file['sha']);
                if ($state['path'] === '') {
                    throw new \RuntimeException('could not download ' . $file['file']);
                }
            }
            if ($state['prune'] === null) {
                $part = $importer->import($state['path'], $file['code'], $locale, $state['offset'], $deadline);
                foreach ($part['report'] as $key => $count) {
                    $state['report'][$key] = ($state['report'][$key] ?? 0) + $count;
                }
                $state['offset'] = $part['offset'];
                $state['prune']  = $part['done'] ? 0 : null;
                if (!$part['done'] || ($deadline !== null && microtime(true) >= $deadline)) {
                    return $state;
                }
            }
            $path = $file['file'] === '' ? null : $state['path'];
            if ($path !== null && (filesize($path) !== $state['offset'] || ($state['offset'] === 0 && $file['rows'] > 0))) {
                throw new \RuntimeException('incomplete downloaded names file');
            }
            $part = $importer->prune($path, $file['code'], $locale, $state['prune'], $deadline, $state['pruneId'] ?? 0);
            $state['report']['updated'] += $part['removed'];
            $state['prune']              = $part['after'];
            $state['pruneId']            = $part['afterId'];
            if (!$part['done']) {
                return $state;
            }
            $state['read'] += $file['file'] === '' ? 0 : 1;
        } catch (\RuntimeException $e) {
            error_log('Shopclass place names, ' . $locale . ' ' . $file['code'] . ': ' . $e->getMessage());
            $state['failed'][] = $file['code'];
        }
        self::discard($state['path']);
        $state['rows'] += $file['rows'];
        $state['at']++;
        $state['path']   = '';
        $state['offset'] = 0;
        $state['prune']  = null;
        $state['pruneId'] = 0;

        return $state;
    }

    /** Remove both files when a run ends or is abandoned. */
    public static function discard(string $path): void
    {
        if ($path !== '') {
            @unlink($path);
            @unlink($path . '.ids');
        }
    }

    /**
     * Fill every language of the site for countries just imported, in one go.
     *
     * @param string[] $codes
     *
     * @return array<string,int> the counts, see LocationNameImporter::EMPTY_REPORT
     */
    public function afterImport(array $codes): array
    {
        try {
            return $this->step($this->start(self::siteLocales(), $codes))['report'];
        } catch (\Throwable $e) {
            error_log('Shopclass place names: ' . $e->getMessage());

            return LocationNameImporter::EMPTY_REPORT;
        }
    }

    /**
     * @return string[] the languages visitors can pick, without English, which the stored names are in
     */
    public static function siteLocales(): array
    {
        return array_values(array_filter(
            array_map('strval', array_column(\OSCLocale::getInstance()->listAllEnabled(), 'pk_c_code')),
            static fn (string $locale): bool => !str_starts_with(strtolower($locale), 'en')
        ));
    }
}
