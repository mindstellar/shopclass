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
use mindstellar\database\QueryBuilder;

/**
 * The place name editor. IDs are local keys. Source IDs and slugs identify a place across sites.
 */
final class LocationNameQuery
{
    public const SIZE = 50;

    /** @param int $sortLimit with more catalog names than this, walk the places in name order instead of sorting the names */
    public function __construct(private readonly int $sortLimit = 2000)
    {
    }

    /** Country code => stored name for the filter. */
    public function countries(): array
    {
        return array_column(Db::select('SELECT pk_c_code, s_name FROM ' . DB_TABLE_PREFIX . 't_country FORCE INDEX (idx_s_name) ORDER BY s_name'), 's_name', 'pk_c_code');
    }

    /**
     * One page in either direction. Pass next or previous back unchanged with the same filters.
     * Prefix matches in stored names come first, then translations whose stored name did not match.
     * Sort 'named' lists places with a catalog name first, 'missing' those without one. Each group
     * keeps the order above.
     *
     * @return array{rows:list<array<string,mixed>>,next:string,previous:string}
     */
    public function page(string $locale, string $type, string $country = '', string $prefix = '', bool $changed = false, string $cursor = '', string $sort = ''): array
    {
        $mark = json_decode((string) base64_decode($cursor, true), true);
        if (!is_array($mark) || count($mark) !== 4 || !array_is_list($mark)
            || !is_bool($mark[0]) || !is_int($mark[1]) || !is_string($mark[2]) || !is_string($mark[3])) {
            $mark = null;
        }
        $hasCursor = $mark !== null;
        $back = $mark[0] ?? false;
        $groups = match ($sort) {
            'named' => [true, false],
            'missing' => [false, true],
            default => [null],
        };
        $named = $sort === '' ? 0 : $this->namedCount($locale, $type);
        $phases = [];
        foreach ($groups as $packed) {
            if ($packed === true && $named === 0) {
                continue;
            }
            foreach ($prefix === '' ? [$changed] : [false, true] as $translated) {
                $phases[] = [count($phases), $translated, $packed];
            }
        }
        $rows = [];
        foreach ($back ? array_reverse($phases) : $phases as [$phase, $translated, $packed]) {
            if ($mark !== null && $mark[1] !== $phase) {
                continue;
            }
            $byNames = $packed === true && !$translated && $prefix === '' && $named <= $this->sortLimit;
            foreach ($this->slice($locale, $type, $country, $prefix, $changed, $translated, $mark, $back, self::SIZE + 1 - count($rows), $packed, $byNames) as $row) {
                $rows[] = ['phase' => $phase] + $row;
            }
            if (count($rows) > self::SIZE) {
                break;
            }
            // The next range starts without a boundary but keeps the same direction.
            $mark = null;
        }
        $more = count($rows) > self::SIZE;
        $rows = array_slice($rows, 0, self::SIZE);
        if ($back) {
            $rows = array_reverse($rows);
        }
        $token = static fn (array $r, bool $reverse): string => base64_encode((string) json_encode([
            $reverse, $r['phase'], (string) $r['sort_name'], (string) $r['sort_id'],
        ], JSON_UNESCAPED_UNICODE));

        return [
            'rows' => $rows,
            'next' => $rows && ($back || $more) ? $token(end($rows), false) : '',
            'previous' => $rows && ($back ? $more : $hasCursor) ? $token($rows[0], true) : '',
        ];
    }

    /** Walk all edits in bounded pages, including edits on locally created places. */
    public function changes(string $locale): \Generator
    {
        foreach (LocationAdminQuery::LEVELS as $type) {
            $cursor = '';
            do {
                $page = $this->page($locale, $type, changed: true, cursor: $cursor);
                foreach ($page['rows'] as $row) {
                    yield ['type' => $type] + $row;
                }
                $cursor = $page['next'];
            } while ($cursor !== '');
        }
    }

    /** A single local place, optionally locked while a service writes the name. */
    public function place(string $type, int|string $id, string $locale, bool $lock = false): ?array
    {
        if (!preg_match($type === 'country' ? '/^[A-Za-z]{2}$/D' : '/^[1-9][0-9]*$/D', (string) $id)) {
            return null;
        }
        [$select, $from, $key] = $this->parts($type, false);

        return Db::selectOne($select . $from . " WHERE $key = ?" . ($lock ? ' FOR UPDATE' : ''), [$type, $locale, $id]);
    }

    /** Look up a catalog ID within its country. Reject ambiguous legacy matches. */
    public function source(string $type, string $country, int $source, string $locale): ?array
    {
        if ($type === 'country') {
            return $this->place($type, $country, $locale);
        }
        [$select, $from] = $this->parts($type, false);
        $rows = Db::select($select . $from . ' WHERE p.i_source_id = ? AND ' . $this->countryTest($type) . ' LIMIT 2',
            [$type, $locale, $source, ...$this->countryValues($type, $country)]);

        return count($rows) === 1 ? $rows[0] : null;
    }

    /** Check active siblings under the reset transaction, including their stored fallbacks. */
    public function taken(string $type, array $place, string $locale, string $name): bool
    {
        [$select, $from] = $this->parts($type, false);
        $parent = $type === 'city' ? 'p.fk_i_region_id' : 'p.fk_c_country_code';
        $value = $type === 'city' ? $place['region_id'] : $place['country'];
        foreach ([false, true] as $translated) {
            if ($translated) {
                [$select, $from] = $this->parts($type, true);
            }
            $match = $translated ? 'n.s_name = ?' : 'p.s_name = ? AND n.s_name IS NULL';
            $sql = $select . $from . " WHERE $parent = ? AND p.pk_i_id <> ? AND p.b_active = 1 AND $match FOR UPDATE";
            foreach (Db::select($sql, [$type, $locale, $value, $place['id'], $name]) as $row) {
                if (mb_strtolower($row['name'] ?? $row['stored']) === mb_strtolower($name)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Places of this type with a catalog name in this language, counted no further than needed. */
    private function namedCount(string $locale, string $type): int
    {
        return (int) Db::selectOne('SELECT COUNT(*) AS c FROM (SELECT 1 FROM ' . LocationNameStore::tableName()
            . ' FORCE INDEX (idx_locale_places) WHERE e_place_type = ? AND fk_c_locale_code = ? AND s_pack_name IS NOT NULL'
            . ' LIMIT ' . ($this->sortLimit + 1) . ') t', [$type, $locale])['c'];
    }

    /**
     * Two indexed prefix probes instead of an OR across the place and translation tables.
     *
     * @param ?bool $packed  true for places with a catalog name, false for those without, null for all
     * @param bool  $byNames start from the names, for a language with too few to find along the places
     */
    private function slice(string $locale, string $type, string $country, string $prefix, bool $changed, bool $translated, ?array $mark, bool $back, int $limit, ?bool $packed = null, bool $byNames = false): array
    {
        $split = !$translated && !$byNames && $type === 'city' && $country !== '';
        [$select, $from, $key] = $this->parts($type, $translated || $byNames, $split, $country === '');
        $params = [$type, $locale];
        $where = ['1=1'];
        $name = $translated ? 'n.s_name' : 'p.s_name';
        $id = $translated ? 'n.s_place_id' : $key;
        $op = $back ? '<' : '>';
        $dir = $back ? ' DESC' : ' ASC';
        if ($country !== '' && !$split) {
            $where[] = $this->countryTest($type);
            array_push($params, ...$this->countryValues($type, $country));
        }
        if ($packed !== null) {
            $where[] = 'n.s_pack_name IS ' . ($packed ? 'NOT NULL' : 'NULL');
        }
        if ($changed) {
            $where[] = 'n.s_name IS NOT NULL AND (n.s_pack_name IS NULL OR CAST(n.s_name AS BINARY) <> CAST(n.s_pack_name AS BINARY))';
        }
        if ($prefix !== '') {
            $where[] = "$name LIKE ?";
            $params[] = QueryBuilder::prefixLike($prefix);
            if ($translated) {
                $where[] = 'p.s_name NOT LIKE ?';
                $params[] = QueryBuilder::prefixLike($prefix);
            }
        }
        if ($mark !== null) {
            $where[] = "($name $op ? OR ($name = ? AND $id $op ?))";
            array_push($params, $mark[2], $mark[2]);
            $params[] = !$translated && $type !== 'country' ? (int) $mark[3] : $mark[3];
        }
        $order = " ORDER BY sort_name$dir, sort_id$dir LIMIT $limit";
        $sql = $select . ", $id AS sort_id, $name AS sort_name"
            . $from . ' WHERE ' . implode(' AND ', $where);
        if ($split) {
            // Each range stays in country/name order. Merge at most two pages, including legacy cities.
            $sql .= ' AND r.fk_c_country_code = ? AND p.fk_c_country_code';
            return Db::select("($sql = ?$order) UNION ALL ($sql IS NULL$order)$order",
                [...$params, $country, $country, ...$params, $country]);
        }

        return Db::select($sql . $order, $params);
    }

    private function countryTest(string $type): string
    {
        return match ($type) {
            'country' => 'p.pk_c_code = ?',
            'region' => 'p.fk_c_country_code = ?',
            'city' => '(p.fk_c_country_code = ? OR p.fk_c_country_code IS NULL) AND r.fk_c_country_code = ?',
            default => throw new \InvalidArgumentException('Unknown place type'),
        };
    }

    private function countryValues(string $type, string $country): array
    {
        return $type === 'city' ? [$country, $country] : [$country];
    }

    /** @return array{string,string,string} projection, joined tables and local key */
    private function parts(string $type, bool $translated, bool $byCountry = false, bool $byName = false): array
    {
        if (!in_array($type, LocationAdminQuery::LEVELS, true)) {
            throw new \InvalidArgumentException('Unknown place type');
        }
        $city = $type === 'city';
        $country = $type === 'country';
        $key = $country ? 'p.pk_c_code' : 'p.pk_i_id';
        $code = $country ? $key : ($city ? 'r.fk_c_country_code' : 'p.fk_c_country_code');
        $select = "SELECT $key AS id, $code AS country, p.s_name AS `stored`, p.s_slug AS slug,"
            . ' n.s_name AS name, n.s_pack_name AS pack, ' . ($country ? 'NULL' : 'p.i_source_id') . ' AS source_id, '
            . ($city ? 'r.s_slug AS region_slug, r.pk_i_id AS region_id' : 'NULL AS region_slug, NULL AS region_id');
        $places = DB_TABLE_PREFIX . 't_' . $type . ' p';
        if ($translated && $country) {
            $places .= ' FORCE INDEX (PRIMARY)';
        } elseif ($byCountry) {
            $places .= ' FORCE INDEX (idx_country_name)';
        } elseif ($byName && !$translated) {
            $places .= ' FORCE INDEX (idx_s_name)';
        }
        $names = LocationNameStore::tableName() . ' n';
        // Keep the lookup column bare on the probed side of each join. The ascii id takes on that
        // column's collation, which is not the same on every site.
        $join = ' ON n.e_place_type = ? AND n.fk_c_locale_code = ? AND n.s_place_id = '
            . ($translated || $country ? $key : "CAST($key AS CHAR CHARACTER SET ascii)");
        $from = $translated
            ? $names . ' FORCE INDEX (idx_locale_places) STRAIGHT_JOIN ' . $places . $join
            // Without the hint, a language with no names makes MariaDB read and sort every place.
            : $places . ' LEFT JOIN ' . $names . ' FORCE INDEX (PRIMARY)' . $join;
        if ($city) {
            $from .= ' STRAIGHT_JOIN ' . DB_TABLE_PREFIX . 't_region r ON r.pk_i_id = p.fk_i_region_id';
        }

        return [$select, ' FROM ' . $from, $key];
    }
}
