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
 * Fills one country's place names in one language from a catalog names file. It adds a name
 * where the place has none, and corrects or removes a name an earlier run added; a name an admin
 * typed is never changed. Slugs and stored names are not touched.
 */
final class LocationNameImporter
{
    /** Lines read, matched and written together. */
    private const CHUNK = 500;

    /** Places checked together when looking for withdrawn ones. */
    private const PRUNE_CHUNK = 2000;

    /** Degrees a place may have moved and still be the same place, about 5 km. */
    private const MAX_MOVE = 0.05;

    /** Characters t_location_name.s_name holds. */
    private const MAX_NAME = 100;

    public const EMPTY_REPORT = ['filled' => 0, 'updated' => 0, 'already' => 0, 'clash' => 0, 'unmatched' => 0, 'changed' => 0, 'skipped' => 0];

    /**
     * @param bool $dryRun count everything, write nothing
     */
    public function __construct(
        private readonly bool $dryRun = false,
        private readonly LocationNameStore $store = new LocationNameStore()
    ) {
    }

    /**
     * Read the file from $offset until its end, or until the first chunk after $deadline.
     * Reading a part twice changes nothing more.
     *
     * @param string     $path     a local names file, one JSON object per line
     * @param string     $code     the country it belongs to
     * @param float|null $deadline microtime(true) after which no new chunk starts
     *
     * @return array{offset:int,done:bool,report:array<string,int>} the counts are this call's only
     */
    public function import(string $path, string $code, string $locale, int $offset = 0, ?float $deadline = null): array
    {
        $report = self::EMPTY_REPORT;
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('could not read the downloaded names file');
        }
        try {
            fseek($handle, $offset);
            do {
                $rows = ['country' => [], 'region' => [], 'settlement' => []];
                $read = 0;
                while ($read < self::CHUNK && ($line = fgets($handle)) !== false) {
                    $read++;
                    $row = LocationNameIndex::decode($line);
                    if ($row === null) {
                        $report['skipped']++;
                        continue;
                    }
                    $name = trim((string) ($row['name'] ?? ''));
                    if ($name !== '' && mb_strlen($name) <= self::MAX_NAME) {
                        $rows[$row['type']][$row['id']] = ['name' => $name] + $row;
                    }
                }
                $this->countries($rows['country'], $code, $locale, $report);
                $this->regions($rows['region'], $code, $locale, $report);
                $this->cities($rows['settlement'], $code, $locale, $report);
                $done = $read < self::CHUNK;
            } while (!$done && ($deadline === null || microtime(true) < $deadline));

            return ['offset' => (int) ftell($handle), 'done' => $done, 'report' => $report];
        } finally {
            fclose($handle);
        }
    }

    /**
     * Remove the names an earlier file gave and this one no longer has, so a place whose name was
     * withdrawn goes back to its stored name. Run it once the whole file is in.
     *
     * @param string|null $path  the file that was imported; null when the catalog has none for the country now
     * @param int         $after last source ID already seen
     * @param int         $afterId local key for legacy cities with the same source ID
     *
     * @return array{after:int,afterId:int,done:bool,removed:int}
     */
    public function prune(?string $path, string $code, string $locale, int $after = 0, ?float $deadline = null, int $afterId = 0): array
    {
        $listed = $path === null ? null : new LocationNameIndex($path);
        $keep = false;
        $removed = 0;
        try {
            if ($listed !== null && !$listed->ready($deadline)) {
                $keep = true;

                return ['after' => $after, 'afterId' => $afterId, 'done' => false, 'removed' => 0];
            }
            if ($after === 0) {
                $regions = [];
                foreach (LocationStore::regionsOf($code) as $region) {
                    // A region with no source ID cannot be listed, even when the country is.
                    $regions[(int) $region['pk_i_id']] = $region['i_source_id'] === null ? PHP_INT_MIN : -(int) $region['i_source_id'];
                }
                $removed += $this->drop(LocationNameStore::REGION, $locale, $listed?->missing($regions) ?? array_keys($regions));
                if ($listed === null || $listed->missing([0]) !== []) {
                    $removed += $this->drop(LocationNameStore::COUNTRY, $locale, [strtolower($code)]);
                }
            }
            do {
                $rows = LocationStore::citySources($code, $after, self::PRUNE_CHUNK, $afterId);
                $cities = [];
                foreach ($rows as $row) {
                    $after = (int) $row['i_source_id'];
                    $afterId = (int) $row['pk_i_id'];
                    $cities[$afterId] = $after;
                }
                $removed += $this->drop(LocationNameStore::CITY, $locale, $listed?->missing($cities) ?? array_keys($cities));
                $done     = count($rows) < self::PRUNE_CHUNK;
            } while (!$done && ($deadline === null || microtime(true) < $deadline));
            $keep = !$done;

            return ['after' => $after, 'afterId' => $afterId, 'done' => $done, 'removed' => $removed];
        } finally {
            $listed?->close($keep);
        }
    }

    /**
     * @param array<int,int|string> $ids
     *
     * @return int how many of them had a catalog name
     */
    private function drop(string $type, string $locale, array $ids): int
    {
        $packed = array_filter(
            $this->store->withSource($type, $ids, $locale),
            static fn (array $name): bool => $name['pack'] !== null
        );
        if (!$this->dryRun) {
            $this->store->dropPacked($type, $locale, array_keys($packed));
        }

        return count(array_filter($packed, static fn (array $name): bool => $name['name'] === $name['pack']));
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @param array<string,int>              $report
     */
    private function countries(array $rows, string $code, string $locale, array &$report): void
    {
        foreach ($rows as $row) {
            if (LocationStore::country($code) === null) {
                $report['unmatched']++;
                continue;
            }
            $wanted = $this->wanted(LocationNameStore::COUNTRY, $locale, [strtolower($code) => $row['name']], $report);
            $this->write(LocationNameStore::COUNTRY, $locale, $wanted['names'], $wanted['stored'], $report);
        }
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @param array<string,int>              $report
     */
    private function regions(array $rows, string $code, string $locale, array &$report): void
    {
        if ($rows === []) {
            return;
        }
        $places = LocationStore::regionsOf($code);
        $wanted = $this->wanted(LocationNameStore::REGION, $locale, $this->match($rows, $places, $report), $report);
        $shown  = $this->store->names(LocationNameStore::REGION, array_column($places, 'pk_i_id'), $locale);
        $lists  = [];
        foreach ($places as $region) {
            if ((int) $region['b_active'] === 1) {
                $id         = (int) $region['pk_i_id'];
                $lists[$id] = [0, $shown[(string) $id] ?? (string) $region['s_name']];
            }
        }
        $names = self::withoutClashes($wanted['names'], $lists, [], $report);
        $this->write(LocationNameStore::REGION, $locale, $names, $wanted['stored'], $report);
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @param array<string,int>              $report
     */
    private function cities(array $rows, string $code, string $locale, array &$report): void
    {
        if ($rows === []) {
            return;
        }
        $places = LocationStore::citiesBySource(array_keys($rows), $code);
        $wanted = $this->wanted(LocationNameStore::CITY, $locale, $this->match($rows, $places, $report), $report);
        if ($wanted['names'] === []) {
            return;
        }
        $regionOf = [];
        $lists    = [];
        foreach ($places as $city) {
            $id = (int) $city['pk_i_id'];
            if (isset($wanted['names'][$id])) {
                $regionOf[$id] = (int) $city['fk_i_region_id'];
            }
            if ((int) $city['b_active'] === 1) {
                $lists[$id] = [(int) $city['fk_i_region_id'], $wanted['stored'][(string) $id]['name'] ?? (string) $city['s_name']];
            }
        }
        $lists += $this->shownInRegions(array_values(array_unique($wanted['names'])), array_values(array_unique($regionOf)), $locale);
        $names  = self::withoutClashes($wanted['names'], $lists, $regionOf, $report);
        $this->write(LocationNameStore::CITY, $locale, $names, $wanted['stored'], $report);
    }

    /**
     * The names that would change something: the place has none, or has another one from the catalog.
     *
     * @param array<int|string,string> $names place id => name
     * @param array<string,int>        $report
     *
     * @return array{names:array<int|string,string>,stored:array<string,array{name:string,pack:?string}>}
     */
    private function wanted(string $type, string $locale, array $names, array &$report): array
    {
        $stored = $this->store->withSource($type, array_keys($names), $locale);
        $behind = [];
        foreach ($names as $id => $name) {
            $have = $stored[(string) $id] ?? null;
            if ($have === null || ($have['name'] === $have['pack'] && $have['name'] !== $name)) {
                continue;
            }
            // An override keeps its displayed name, so its catalog spelling cannot cause a clash.
            if ($have['pack'] !== $name) {
                $behind[$id] = $name;
                if ($have['pack'] !== null) {
                    $report['changed']++;
                }
            }
            $report['already']++;
            unset($names[$id]);
        }
        if (!$this->dryRun && $behind !== []) {
            $this->store->fill($type, $locale, $behind);
        }

        return ['names' => $names, 'stored' => $stored];
    }

    /**
     * Leave out every name that would make a region's list show one name twice: the stored names
     * carry "(Region)" to tell such places apart, and translated names do not. A place left out keeps
     * the name it shows now, which can clash in turn, so this repeats until nothing does.
     *
     * @param array<int|string,string>        $names    place id => new name
     * @param array<int,array{0:int,1:string}> $shown    place id => its region and the name it shows now
     * @param array<int,int>                  $regionOf place id => region, for the new names
     * @param array<string,int>               $report
     *
     * @return array<int|string,string>
     */
    private static function withoutClashes(array $names, array $shown, array $regionOf, array &$report): array
    {
        do {
            $lists = [];
            foreach ($names as $id => $name) {
                $lists[($regionOf[$id] ?? 0) . '|' . mb_strtolower($name)]['new'][] = $id;
            }
            foreach ($shown as $id => [$region, $name]) {
                $key = $region . '|' . mb_strtolower($name);
                if (!isset($names[$id]) && isset($lists[$key])) {
                    $lists[$key]['kept'] = true;
                }
            }
            $dropped = 0;
            foreach ($lists as $list) {
                foreach (array_slice($list['new'], isset($list['kept']) ? 0 : 1) as $id) {
                    unset($names[$id]);
                    $dropped++;
                }
            }
            $report['clash'] += $dropped;
        } while ($dropped > 0);

        return $names;
    }

    /**
     * The stored place of each row: the same source id, and the same slug or position. The id
     * alone is not enough, since older imports numbered their places from another source.
     *
     * @param array<int,array<string,mixed>> $rows   source id => names file row
     * @param array<int,array<string,mixed>> $stored
     * @param array<string,int>              $report
     *
     * @return array<int,string> place id => name
     */
    private function match(array $rows, array $stored, array &$report): array
    {
        $matched = [];
        foreach ($stored as $place) {
            $row = $place['i_source_id'] === null ? null : ($rows[(int) $place['i_source_id']] ?? null);
            if ($row !== null && self::samePlace($place, $row)) {
                $matched[(int) $place['pk_i_id']] = $row['name'];
            }
        }
        $report['unmatched'] += count($rows) - count($matched);

        return $matched;
    }

    /**
     * @param array<string,mixed> $place
     * @param array<string,mixed> $row
     */
    private static function samePlace(array $place, array $row): bool
    {
        if ((string) $place['s_slug'] !== '' && (string) $place['s_slug'] === (string) ($row['slug'] ?? '')) {
            return true;
        }
        if (!isset($place['d_coord_lat'], $place['d_coord_long'], $row['latitude'], $row['longitude'])) {
            return false;
        }

        return abs((float) $place['d_coord_lat'] - (float) $row['latitude']) <= self::MAX_MOVE
            && abs((float) $place['d_coord_long'] - (float) $row['longitude']) <= self::MAX_MOVE;
    }

    /**
     * The active cities of these regions that already show one of these names in this language.
     *
     * @param string[] $names
     * @param int[]    $regionIds
     *
     * @return array<int,array{0:int,1:string}> city id => its region and the name it shows
     */
    private function shownInRegions(array $names, array $regionIds, string $locale): array
    {
        $stored     = LocationStore::citiesNamed($regionIds, $names);
        $translated = $this->store->names(LocationNameStore::CITY, array_column($stored, 'pk_i_id'), $locale);
        $shown      = [];
        foreach ($this->store->citiesShowing($regionIds, $names, $locale) as $city) {
            $shown[(int) $city['pk_i_id']] = [(int) $city['fk_i_region_id'], (string) $city['s_name']];
        }
        foreach ($stored as $city) {
            if (!isset($translated[(string) $city['pk_i_id']])) {
                $shown[(int) $city['pk_i_id']] = [(int) $city['fk_i_region_id'], (string) $city['s_name']];
            }
        }

        return $shown;
    }

    /**
     * @param array<int|string,string>                        $names  place id => name
     * @param array<string,array{name:string,pack:?string}> $stored what those places have now
     * @param array<string,int>                               $report
     */
    private function write(string $type, string $locale, array $names, array $stored, array &$report): void
    {
        foreach (array_keys($names) as $id) {
            $report[isset($stored[(string) $id]) ? 'updated' : 'filled']++;
        }
        if (!$this->dryRun) {
            $this->store->fill($type, $locale, $names);
        }
    }
}
