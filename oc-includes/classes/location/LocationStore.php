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

use mindstellar\database\Db;

/**
 * Location writes, and the reads the catalog importer matches against. LocationQuery holds
 * the plain reads; the legacy Country/Region/City models keep their own methods.
 */
final class LocationStore
{
    /** Importer type => [table, primary key]. */
    private const PLACES = [
        'REGION' => ['t_region', 'pk_i_id'],
        'CITY'   => ['t_city', 'pk_i_id'],
    ];

    /**
     * @return int the new area id
     * @throws \mindstellar\database\DbException
     */
    public static function addArea(int $cityId, string $name): int
    {
        return (int) Db::table(DB_TABLE_PREFIX . 't_city_area')->insert(['fk_i_city_id' => $cityId, 's_name' => $name]);
    }

    /**
     * @return array<string,mixed>|null pk_c_code, s_name, s_slug
     * @throws \mindstellar\database\DbException
     */
    public static function country(string $code): ?array
    {
        return Db::selectOne('SELECT pk_c_code, s_name, s_slug FROM ' . DB_TABLE_PREFIX . 't_country WHERE pk_c_code = ?', array($code));
    }

    /**
     * @return array<string,mixed>|null pk_c_code, s_name, s_slug of the country with that name
     * @throws \mindstellar\database\DbException
     */
    public static function countryByName(string $name): ?array
    {
        return Db::selectOne('SELECT pk_c_code, s_name, s_slug FROM ' . DB_TABLE_PREFIX . 't_country WHERE s_name = ? LIMIT 1', array($name));
    }

    /**
     * @throws \mindstellar\database\DbException
     */
    public static function addCountry(string $code, string $name, string $slug): void
    {
        Db::execute('INSERT INTO ' . DB_TABLE_PREFIX . 't_country (pk_c_code, s_name, s_slug) VALUES (?, ?, ?)', array($code, $name, $slug));
        \mindstellar\cache\CacheGroup::invalidate('country');
    }

    /**
     * @throws \mindstellar\database\DbException
     */
    public static function renameCountry(string $code, string $name, string $slug): void
    {
        Db::execute('UPDATE ' . DB_TABLE_PREFIX . 't_country SET s_name = ?, s_slug = ? WHERE pk_c_code = ?', array($name, $slug, $code));
        \mindstellar\cache\CacheGroup::invalidate('country');
    }

    /**
     * A country's regions with the columns the importer matches on.
     *
     * @return array<int,array<string,mixed>>
     * @throws \mindstellar\database\DbException
     */
    public static function regionsOf(string $countryCode): array
    {
        return Db::select(
            'SELECT pk_i_id, i_source_id, s_name, s_slug, d_coord_lat, d_coord_long, b_active'
            . ' FROM ' . DB_TABLE_PREFIX . 't_region WHERE fk_c_country_code = ?',
            array($countryCode)
        );
    }

    /**
     * @return int the new region id
     * @throws \mindstellar\database\DbException
     */
    public static function addRegion(string $countryCode, ?int $sourceId, string $name, string $slug, mixed $lat, mixed $lng): int
    {
        return Db::insertGetId(
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_region'
            . ' (fk_c_country_code, i_source_id, s_name, s_slug, d_coord_lat, d_coord_long, b_active)'
            . ' VALUES (?, ?, ?, ?, ?, ?, 1)',
            array($countryCode, $sourceId, $name, $slug, $lat, $lng)
        );
    }

    /**
     * The highest city id so far, 0 when there are none.
     *
     * @return int
     * @throws \mindstellar\database\DbException
     */
    public static function maxCityId(): int
    {
        return (int) (Db::select('SELECT MAX(pk_i_id) AS n FROM ' . DB_TABLE_PREFIX . 't_city')[0]['n'] ?? 0);
    }

    /**
     * A region's cities with the columns the importer matches on.
     *
     * @return array<int,array<string,mixed>>
     * @throws \mindstellar\database\DbException
     */
    public static function citiesOf(int $regionId): array
    {
        return Db::select(
            'SELECT pk_i_id, i_source_id, s_name, s_slug, d_coord_lat, d_coord_long, b_active'
            . ' FROM ' . DB_TABLE_PREFIX . 't_city WHERE fk_i_region_id = ?',
            array($regionId)
        );
    }

    /**
     * Cities in this country with these source ids.
     *
     * @param int[] $sourceIds
     *
     * @return array<int,array<string,mixed>>
     * @throws \mindstellar\database\DbException
     */
    public static function citiesBySource(array $sourceIds, string $countryCode): array
    {
        return Db::select(
            'SELECT c.pk_i_id, c.fk_i_region_id, c.i_source_id, c.s_name, c.s_slug,'
            . ' c.d_coord_lat, c.d_coord_long, c.b_active'
            . ' FROM ' . DB_TABLE_PREFIX . 't_city c'
            . ' JOIN ' . DB_TABLE_PREFIX . 't_region r ON r.pk_i_id = c.fk_i_region_id'
            . ' WHERE c.i_source_id IN (' . implode(',', array_fill(0, count($sourceIds), '?')) . ')'
            . ' AND (c.fk_c_country_code = ? OR c.fk_c_country_code IS NULL) AND r.fk_c_country_code = ?',
            array_merge($sourceIds, array($countryCode, $countryCode))
        );
    }

    /**
     * Active cities of these regions whose stored name is one of these.
     *
     * @param int[]    $regionIds
     * @param string[] $names
     *
     * @return array<int,array<string,mixed>> pk_i_id, fk_i_region_id, s_name
     * @throws \mindstellar\database\DbException
     */
    public static function citiesNamed(array $regionIds, array $names): array
    {
        if ($regionIds === array() || $names === array()) {
            return array();
        }

        return Db::select(
            'SELECT pk_i_id, fk_i_region_id, s_name FROM ' . DB_TABLE_PREFIX . 't_city'
            . ' WHERE fk_i_region_id IN (' . implode(',', array_fill(0, count($regionIds), '?')) . ')'
            . ' AND s_name IN (' . implode(',', array_fill(0, count($names), '?')) . ') AND b_active = 1',
            array_merge($regionIds, $names)
        );
    }

    /**
     * A page of a country's cities that have a source id, in source id order.
     *
     * A GR city with a GR region and a city with no country in a GR region
     * both belong to Greece. Keep the two ranges separate so each reads at
     * most one page before the final merge.
     *
     * @param int $after the last source id already seen
     * @param int $afterId local city ID, to resume between duplicate legacy source IDs
     *
     * @return array<int,array<string,mixed>> pk_i_id, i_source_id
     * @throws \mindstellar\database\DbException
     */
    public static function citySources(string $countryCode, int $after, int $limit, int $afterId = 0): array
    {
        // Both engines can otherwise rescan and sort the entire country on each page.
        $cities = 'SELECT c.pk_i_id AS pk_i_id, c.i_source_id AS i_source_id FROM ' . DB_TABLE_PREFIX . 't_city c FORCE INDEX (uq_city_source)'
            . ' STRAIGHT_JOIN ' . DB_TABLE_PREFIX . 't_region r FORCE INDEX (PRIMARY) ON r.pk_i_id = c.fk_i_region_id'
            . ' WHERE r.fk_c_country_code = ? AND (c.i_source_id > ? OR (c.i_source_id = ? AND c.pk_i_id > ?))';
        $params = [$countryCode, $after, $afterId > 0 ? $after : null, $afterId];
        // A source ID is unique per country only when the country code is present.
        $page = ' ORDER BY i_source_id, pk_i_id LIMIT ' . $limit;
        $current = $cities . ' AND c.fk_c_country_code = ? ORDER BY i_source_id LIMIT ' . $limit;
        $legacy = $cities . ' AND c.fk_c_country_code IS NULL' . $page;

        return Db::select("($current) UNION ALL ($legacy)$page", [...$params, $countryCode, ...$params]);
    }

    /**
     * Insert cities in one statement.
     *
     * @param array<int,array<int,mixed>> $rows region id, country code, source id, name, slug, lat, lng
     *
     * @throws \mindstellar\database\DbException
     */
    public static function addCities(array $rows): void
    {
        $params = array();
        foreach ($rows as $row) {
            foreach ($row as $value) {
                $params[] = $value;
            }
        }
        Db::execute(
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_city'
            . ' (fk_i_region_id, fk_c_country_code, i_source_id, s_name, s_slug,'
            . ' d_coord_lat, d_coord_long, b_active)'
            . ' VALUES ' . implode(',', array_fill(0, count($rows), '(?, ?, ?, ?, ?, ?, ?, 1)')),
            $params
        );
    }

    /**
     * Update one region or city.
     *
     * @param string            $type   'REGION' or 'CITY'
     * @param string[]          $set    trusted "column = ?" fragments
     * @param array<int,mixed>  $params one value per placeholder in $set
     *
     * @throws \mindstellar\database\DbException
     */
    public static function updatePlace(string $type, int $id, array $set, array $params): void
    {
        [$table, $pk] = self::PLACES[$type];
        $params[]     = $id;
        Db::execute('UPDATE ' . DB_TABLE_PREFIX . $table . ' SET ' . implode(', ', $set) . ' WHERE ' . $pk . ' = ?', $params);
    }

    /**
     * @param string $type 'REGION' or 'CITY'
     *
     * @throws \mindstellar\database\DbException
     */
    public static function deactivate(string $type, int $id): void
    {
        self::updatePlace($type, $id, array('b_active = 0'), array());
    }

    /**
     * Which of these region or city ids at least one listing uses.
     *
     * @param string $column 'fk_i_region_id' or 'fk_i_city_id'
     * @param int[]  $ids
     *
     * @return array<int,bool>
     * @throws \mindstellar\database\DbException
     */
    public static function usedByListings(string $column, array $ids): array
    {
        if (!in_array($column, array('fk_i_region_id', 'fk_i_city_id'), true)) {
            throw new \InvalidArgumentException('Unknown location column ' . $column . '.');
        }
        $rows = Db::select(
            'SELECT DISTINCT ' . $column . ' AS id FROM ' . DB_TABLE_PREFIX . 't_item_location'
            . ' WHERE ' . $column . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            $ids
        );
        $held = array();
        foreach ($rows as $row) {
            $held[(int) $row['id']] = true;
        }

        return $held;
    }
}
