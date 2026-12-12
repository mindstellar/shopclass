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

use mindstellar\cache\CacheGroup;
use mindstellar\database\Db;
use mindstellar\database\QueryBuilder;

/**
 * Country, region and city names per language (t_location_name). A region or city is keyed by
 * its id as digits, a country by its code in lower case.
 */
final class LocationNameStore
{
    public const COUNTRY = 'country';
    public const REGION  = 'region';
    public const CITY    = 'city';

    private const TYPES = [self::COUNTRY, self::REGION, self::CITY];

    /** Preference: '1' once a name is saved, '0' while the table is known to be empty, missing when not yet checked. */
    private const FLAG = 'location_names';

    private const EMPTY_TTL = 3600;

    private const CACHE_GROUP = 'location-name';

    /**
     * Names in one language, in one query.
     *
     * @param array<int,int|string> $ids
     *
     * @return array<string,string> id => name; places with no row are left out
     */
    public function names(string $type, array $ids, string $locale): array
    {
        return $this->namesByType([$type => $ids], $locale)[$type] ?? [];
    }

    /**
     * Names in one language for several place types, in one query; none when no name is stored.
     *
     * @param array<string,array<int,int|string>> $idsByType place type => ids
     *
     * @return array<string,array<string,string>> place type => id => name; places with no row are left out
     */
    public function namesByType(array $idsByType, string $locale): array
    {
        $where  = [];
        $params = [];
        foreach ($idsByType as $type => $ids) {
            $keys = [];
            foreach ($ids as $id) {
                $keys[$this->key((string) $type, $id)] = true;
            }
            if ($keys === []) {
                continue;
            }
            $where[] = '(e_place_type = ? AND s_place_id IN (' . implode(',', array_fill(0, count($keys), '?')) . '))';
            array_push($params, (string) $type, ...array_map('strval', array_keys($keys)));
        }
        if ($where === [] || !$this->anyStored()) {
            return [];
        }
        $params[] = $locale;
        $sql      = 'SELECT e_place_type, s_place_id, s_name FROM ' . self::tableName() . ' WHERE (' . implode(' OR ', $where) . ') AND fk_c_locale_code = ?';
        // Cached like other place data, so a page served from the object cache needs no database.
        $rows = CacheGroup::remember(self::CACHE_GROUP, md5($sql . '|' . implode("\0", $params)), static fn (): array => Db::select($sql, $params));
        $names = [];
        foreach ($rows as $row) {
            $names[(string) $row['e_place_type']][(string) $row['s_place_id']] = (string) $row['s_name'];
        }

        return $names;
    }

    /**
     * @return array<string,string> locale => name
     */
    public function all(string $type, int|string $id): array
    {
        $rows  = Db::select(
            'SELECT fk_c_locale_code, s_name FROM ' . self::tableName() . ' WHERE e_place_type = ? AND s_place_id = ? ORDER BY fk_c_locale_code',
            [$this->checkedType($type), $this->key($type, $id)]
        );
        $names = [];
        foreach ($rows as $row) {
            $names[(string) $row['fk_c_locale_code']] = (string) $row['s_name'];
        }

        return $names;
    }

    /**
     * Save a name an admin chose; a blank name removes it. An unknown locale throws a DbException.
     *
     * @throws \mindstellar\database\DbException
     */
    public function set(string $type, int|string $id, string $locale, string $name): void
    {
        $key  = $this->key($type, $id);
        $name = trim($name);
        $rows = Db::table(self::tableName());
        if ($name === '') {
            $rows->where('e_place_type', $type)->where('s_place_id', $key)->where('fk_c_locale_code', $locale)->delete();
            CacheGroup::changed(self::CACHE_GROUP);

            return;
        }
        $rows->upsert([
            'e_place_type'     => $type,
            's_place_id'       => $key,
            'fk_c_locale_code' => $locale,
            's_name'           => $name,
        ], ['s_name']);
        $this->changed();
    }

    /**
     * Save names from the catalog: new ones are added and marked, marked ones are corrected, and
     * a name an admin typed is kept even when it was saved a moment ago.
     *
     * @param array<int|string,string> $names place id => name
     *
     * @throws \mindstellar\database\DbException
     */
    public function fill(string $type, string $locale, array $names): void
    {
        foreach (array_chunk($names, 500, true) as $chunk) {
            $params = [];
            foreach ($chunk as $id => $name) {
                array_push($params, $type, $this->key($type, $id), $locale, $name, $name);
            }
            Db::execute(
                'INSERT INTO ' . self::tableName() . ' (e_place_type, s_place_id, fk_c_locale_code, s_name, s_pack_name) VALUES '
                . implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?, ?)'))
                // MySQL evaluates assignments left to right. Compare with the previous spelling first.
                . ' ON DUPLICATE KEY UPDATE s_name = IF(CAST(s_name AS BINARY) = CAST(s_pack_name AS BINARY), VALUES(s_name), s_name),'
                . ' s_pack_name = VALUES(s_pack_name)',
                $params
            );
        }
        if ($names !== []) {
            $this->changed();
        }
    }

    /**
     * Shown and catalog spellings in one language.
     *
     * @param array<int,int|string> $ids
     *
     * @return array<string,array{name:string,pack:?string}> id => name; places with no row are left out
     */
    public function withSource(string $type, array $ids, string $locale): array
    {
        if ($ids === []) {
            return [];
        }
        $keys  = array_map(fn ($id): string => $this->key($type, $id), $ids);
        $names = [];
        foreach (Db::select(
            'SELECT s_place_id, s_name, s_pack_name FROM ' . self::tableName()
            . ' WHERE e_place_type = ? AND s_place_id IN (' . implode(',', array_fill(0, count($keys), '?')) . ') AND fk_c_locale_code = ?',
            [$type, ...$keys, $locale]
        ) as $row) {
            $names[(string) $row['s_place_id']] = ['name' => (string) $row['s_name'], 'pack' => $row['s_pack_name']];
        }

        return $names;
    }

    /**
     * Active cities of these regions that show one of these names in this language.
     *
     * @param int[]    $regionIds
     * @param string[] $names
     *
     * @return array<int,array<string,mixed>> pk_i_id, fk_i_region_id, s_name
     */
    public function citiesShowing(array $regionIds, array $names, string $locale): array
    {
        if ($regionIds === [] || $names === []) {
            return [];
        }

        return Db::select(
            'SELECT c.pk_i_id, c.fk_i_region_id, n.s_name FROM ' . self::tableName() . ' n'
            . ' STRAIGHT_JOIN ' . DB_TABLE_PREFIX . 't_city c ON c.pk_i_id = n.s_place_id'
            . ' WHERE n.e_place_type = ? AND n.s_name IN (' . implode(',', array_fill(0, count($names), '?')) . ') AND n.fk_c_locale_code = ?'
            . ' AND c.fk_i_region_id IN (' . implode(',', array_fill(0, count($regionIds), '?')) . ') AND c.b_active = 1',
            [self::CITY, ...$names, $locale, ...$regionIds]
        );
    }

    /**
     * Remove names the catalog no longer has. A name an admin typed stays.
     *
     * @param array<int,int|string> $ids
     */
    public function dropPacked(string $type, string $locale, array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $where = ' WHERE e_place_type = ? AND s_place_id IN ('
                . implode(',', array_fill(0, count($chunk), '?')) . ') AND fk_c_locale_code = ?';
            $params = [$type, ...array_map(fn ($id): string => $this->key($type, $id), $chunk), $locale];
            Db::transaction(static function () use ($where, $params): void {
                Db::execute('DELETE FROM ' . self::tableName() . $where
                    . ' AND CAST(s_name AS BINARY) = CAST(s_pack_name AS BINARY)', $params);
                Db::execute('UPDATE ' . self::tableName() . ' SET s_pack_name = NULL' . $where
                    . ' AND CAST(s_name AS BINARY) <> CAST(s_pack_name AS BINARY)', $params);
            });
        }
        if ($ids !== []) {
            $this->changed();
        }
    }

    /**
     * How many place names each language has.
     *
     * @return array<string,int> locale => names
     */
    public function counts(): array
    {
        return array_map('intval', array_column(Db::select(
            'SELECT fk_c_locale_code, COUNT(*) AS n FROM ' . self::tableName() . ' GROUP BY fk_c_locale_code'
        ), 'n', 'fk_c_locale_code'));
    }

    private function changed(): void
    {
        CacheGroup::changed(self::CACHE_GROUP);
        if (\Preference::getInstance()->get(self::FLAG) !== '1') {
            \Preference::getInstance()->replace(self::FLAG, '1');
        }
    }

    /**
     * Remove every language of one place.
     */
    public function forget(string $type, int|string $id): void
    {
        Db::table(self::tableName())->where('e_place_type', $this->checkedType($type))->where('s_place_id', $this->key($type, $id))->delete();
        CacheGroup::changed(self::CACHE_GROUP);
    }

    /**
     * Ids of the places that have exactly this name in any language.
     *
     * @return string[]
     */
    public function idsNamed(string $type, string $name, int $limit = 100): array
    {
        return $this->ids($type, '= ?', $name, $limit);
    }

    /**
     * Ids of the places with a name that starts with $prefix in any language.
     *
     * @return string[]
     */
    public function idsStartingWith(string $type, string $prefix, int $limit = 100): array
    {
        return $this->ids($type, 'LIKE ?', QueryBuilder::prefixLike($prefix), $limit);
    }

    /**
     * A WHERE clause that matches a place by its stored name or by its name in any language.
     * $mode 'prefix' matches names that start with $term, 'exact' the whole name. Regions and
     * cities match through a subquery, so no id list is cut short.
     *
     * @return array{0:string,1:array<int,mixed>} SQL and its bound values
     */
    public function matchClause(string $type, string $idColumn, string $nameColumn, string $term, string $mode = 'prefix'): array
    {
        $type          = $this->checkedType($type);
        [$op, $value] = $mode === 'exact' ? ['= ?', $term] : ['LIKE ?', QueryBuilder::prefixLike($term)];
        if ($term === '') {
            return [$nameColumn . ' ' . $op, [$value]];
        }
        if ($type !== self::COUNTRY) {
            return [
                '(' . $nameColumn . ' ' . $op . ' OR ' . $idColumn . ' IN (SELECT s_place_id FROM ' . self::tableName() . ' WHERE e_place_type = ? AND s_name ' . $op . '))',
                [$value, $type, $value],
            ];
        }
        // Countries are few, and a code compared across tables could hit a collation mismatch.
        $codes = $this->ids($type, $op, $value, null);
        if ($codes === []) {
            return [$nameColumn . ' ' . $op, [$value]];
        }

        return [
            '(' . $nameColumn . ' ' . $op . ' OR ' . $idColumn . ' IN (' . implode(', ', array_fill(0, count($codes), '?')) . '))',
            array_merge([$value], $codes),
        ];
    }

    /**
     * @return string[]
     */
    private function ids(string $type, string $op, string $value, ?int $limit): array
    {
        if ($value === '' || $value === '%') {
            return [];
        }
        $rows = Db::select(
            'SELECT s_place_id FROM ' . self::tableName() . ' WHERE e_place_type = ? AND s_name ' . $op . ($limit === null ? '' : ' LIMIT ' . max(1, $limit)),
            [$this->checkedType($type), $value]
        );

        return array_values(array_unique(array_map(static fn (array $row): string => (string) $row['s_place_id'], $rows)));
    }

    /**
     * Whether any name may be stored. Deletes never clear the flag, and the empty mark is only
     * written over a missing one, so a name saved meanwhile always wins. The empty mark is
     * checked again after an hour, for names that arrive outside the store (a SQL import).
     */
    private function anyStored(): bool
    {
        $flag = (string) \Preference::getInstance()->get(self::FLAG);
        if ($flag === '1') {
            return true;
        }
        if (str_starts_with($flag, '0@') && time() - (int) substr($flag, 2) < self::EMPTY_TTL) {
            return false;
        }
        if (Db::selectOne('SELECT 1 FROM ' . self::tableName() . ' LIMIT 1') !== null) {
            \Preference::getInstance()->replace(self::FLAG, '1');

            return true;
        }
        Db::execute(
            'INSERT INTO ' . DB_TABLE_PREFIX . "t_preference (s_section, s_name, s_value, e_type) VALUES ('osclass', ?, ?, 'STRING')"
            . " ON DUPLICATE KEY UPDATE s_value = IF(s_value = '1', s_value, VALUES(s_value))",
            [self::FLAG, $empty = '0@' . time()]
        );
        CacheGroup::changed('preference');
        \Preference::getInstance()->set(self::FLAG, $empty);

        return false;
    }

    private function key(string $type, int|string $id): string
    {
        $key = (string) $id;

        return $this->checkedType($type) === self::COUNTRY ? strtolower($key) : $key;
    }

    private function checkedType(string $type): string
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('Unknown place type: ' . $type);
        }

        return $type;
    }

    public static function tableName(): string
    {
        return DB_TABLE_PREFIX . 't_location_name';
    }
}
