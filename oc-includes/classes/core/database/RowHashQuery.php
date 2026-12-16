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

namespace mindstellar\database;

use mindstellar\base\Model;

/**
 * One SHA-256 per row of a resource's tables, read in a single query. The hash covers the
 * columns listed in COLUMNS.
 */
final class RowHashQuery extends Model
{
    /**
     * The columns a row hash covers: every column of the table except IGNORED. A model test
     * pins this against the live tables, so a new column cannot slip out of the hash.
     */
    public const COLUMNS = [
        't_item'                 => ['pk_i_id', 'fk_i_user_id', 'fk_i_category_id', 'dt_pub_date', 'dt_first_pub_date', 'dt_mod_date', 'f_price', 'i_price',
            'fk_c_currency_code', 's_contact_name', 's_contact_email', 's_contact_phone', 's_ip', 'b_premium', 'dt_premium_expiration', 'b_enabled',
            'b_active', 'b_spam', 's_secret', 'b_show_email', 'dt_expiration'],
        't_item_description'     => ['fk_i_item_id', 'fk_c_locale_code', 's_title', 's_description'],
        't_item_location'        => ['fk_i_item_id', 'fk_c_country_code', 's_country', 's_address', 's_zip', 'fk_i_region_id', 's_region', 'fk_i_city_id',
            's_city', 'fk_i_city_area_id', 's_city_area', 'd_coord_lat', 'd_coord_long'],
        't_item_meta'            => ['fk_i_item_id', 'fk_i_field_id', 's_value', 's_multi'],
        't_resource'             => ['pk_i_id', 's_owner_type', 'i_owner_id', 's_name', 's_extension', 's_content_type', 's_path', 's_storage',
            'dt_created', 'dt_updated', 's_base_name', 'i_width', 'i_height'],
        't_item_comment'         => ['pk_i_id', 'fk_i_item_id', 'dt_pub_date', 's_title', 's_author_name', 's_author_email', 's_body', 'b_enabled', 'b_active',
            'b_spam', 'fk_i_user_id', 'i_rating'],
        't_api_credential'       => ['pk_i_id', 'e_kind', 's_token_id', 's_secret_hash', 's_name', 's_scopes', 'fk_i_user_id', 'fk_i_admin_id', 's_family',
            'i_rate_limit', 'b_enabled', 'dt_expires', 'dt_revoked', 'dt_created', 'i_auth_stamp'],
        't_user'                 => ['pk_i_id', 'dt_reg_date', 'dt_mod_date', 's_name', 's_username', 's_password', 's_secret', 's_email', 's_website',
            's_phone_land', 's_phone_mobile', 'b_enabled', 'b_active', 'fk_c_country_code', 's_country', 's_address', 's_zip', 'fk_i_region_id',
            's_region', 'fk_i_city_id', 's_city', 'fk_i_city_area_id', 's_city_area', 'd_coord_lat', 'd_coord_long', 'b_company'],
        't_user_description'     => ['fk_i_user_id', 'fk_c_locale_code', 's_info'],
        't_alerts'               => ['pk_i_id', 's_email', 'fk_i_user_id', 's_search', 's_secret', 'b_active', 'e_type', 'dt_date', 'dt_unsub_date'],
        't_category'             => ['pk_i_id', 'fk_i_parent_id', 'i_expiration_days', 'i_position', 'b_enabled', 'b_price_enabled', 's_icon'],
        't_category_description' => ['fk_i_category_id', 'fk_c_locale_code', 's_name', 's_description', 's_slug'],
        't_meta_fields'          => ['pk_i_id', 's_name', 's_slug', 'e_type', 's_options', 'b_required', 'b_searchable', 's_meta', 'i_position', 'fk_i_group_id'],
        't_meta_categories'      => ['fk_i_category_id', 'fk_i_field_id'],
        't_currency'             => ['pk_c_code', 's_name', 's_description', 'b_enabled', 'i_decimals'],
        't_region'               => ['pk_i_id', 'fk_c_country_code', 's_name', 's_slug', 'b_active', 'i_source_id', 'd_coord_lat', 'd_coord_long'],
        't_city'                 => ['pk_i_id', 'fk_i_region_id', 's_name', 's_slug', 'fk_c_country_code', 'b_active', 'i_source_id', 'd_coord_lat', 'd_coord_long'],
        't_city_area'            => ['pk_i_id', 'fk_i_city_id', 's_name'],
        't_preference'           => ['s_section', 's_name', 's_value', 'e_type'],
        't_key_value'            => ['s_group', 's_key', 's_value', 's_state', 'dt_created', 'dt_updated', 'dt_expires'],
    ];

    /** Columns left out of the hash. */
    public const IGNORED = [
        't_user'           => ['dt_access_date', 's_access_ip', 'i_items', 'i_comments', 's_pass_code', 's_pass_date', 's_pass_ip', 'i_auth_stamp'],
        't_api_credential' => ['dt_last_used', 's_last_ip'],
        // The search point follows from the location columns that are hashed.
        't_item_location'  => ['d_geo_lat', 'd_geo_long', 'e_geo_precision'],
        // The live listing count changes with every listing, not with the row's own edits.
        't_category'       => ['i_num_items'],
        't_region'         => ['i_num_items'],
        't_city'           => ['i_num_items'],
        // The listing a product alert waits on is read from s_search, which is hashed.
        't_alerts'         => ['fk_i_item_id'],
    ];

    /**
     * Hashes of the rows matching a key, one select per table.
     *
     * @param array<int,array{0:string,1:string,2?:string}> $tables table (no prefix), the column holding the key, and an
     *                                                             optional fixed condition written in code; index 0 is the head
     * @param string|null                         $owner     column of the first table to return as "o"
     * @param bool                                $lock      lock the rows (FOR UPDATE), one table at a time
     * @param int|null                            $lockOwner with $lock, read and lock only a row $owner holds for this user
     *
     * @return array<int,array{t:mixed,r:mixed,o:mixed}> t is the index in $tables, r the hash
     * @throws \mindstellar\database\DbException
     */
    public static function hashes(array $tables, int|string $key, ?string $owner, bool $lock, ?int $lockOwner = null): array
    {
        $selects = [];
        foreach ($tables as $i => $spec) {
            [$table, $column] = $spec;
            $selects[]        = 'SELECT ' . $i . ' AS t, SHA2(CONCAT_WS(\',\', '
                . implode(', ', array_map(static fn (string $c): string => 'QUOTE(CAST(' . $c . ' AS BINARY))', self::COLUMNS[$table]))
                . '), 256) AS r, ' . ($i === 0 && $owner !== null ? $owner : 'NULL') . ' AS o FROM ' . DB_TABLE_PREFIX . $table
                . ' WHERE ' . $column . ' = ?' . (isset($spec[2]) ? ' AND ' . $spec[2] : '');
        }
        $db = Connection::getInstance();
        if (!$lock) {
            return $db->select(implode(' UNION ALL ', $selects), array_fill(0, count($selects), $key));
        }
        $params = array_fill(0, count($selects), [$key]);
        if ($lockOwner !== null && $owner !== null) {
            // A plain read first, so another user's row, or the gap where a missing one would go, is never locked.
            $mine = ' AND IFNULL(' . $owner . ', 0) = ?';
            $head = DB_TABLE_PREFIX . $tables[0][0] . ' WHERE ' . $tables[0][1] . ' = ?' . (isset($tables[0][2]) ? ' AND ' . $tables[0][2] : '');
            if ($db->select('SELECT 1 FROM ' . $head . $mine, [$key, $lockOwner]) === []) {
                return [];
            }
            $selects[0] .= $mine;
            $params[0][] = $lockOwner;
        }

        // Locking reads run one table at a time: a lock inside UNION is not portable across MySQL and MariaDB.
        return array_merge(...array_map(static fn (string $sql, array $p): array => $db->select($sql . ' FOR UPDATE', $p), $selects, $params));
    }

    /**
     * Hashes of one table's rows named by a compound key each, e.g. a preference by section and name.
     *
     * @param array<int,array<string,string>> $keys column => value, one map per row; every map has the same columns
     * @param bool                            $lock lock the rows, and the gaps where a missing one would go
     *
     * @return string[] one hash per row found, sorted
     * @throws \mindstellar\database\DbException
     */
    public static function keyedHashes(string $table, array $keys, bool $lock): array
    {
        if ($keys === []) {
            return [];
        }
        $match = '(' . implode(' AND ', array_map(static fn (string $c): string => $c . ' = ?', array_keys($keys[0]))) . ')';
        $sql   = 'SELECT SHA2(CONCAT_WS(\',\', '
            . implode(', ', array_map(static fn (string $c): string => 'QUOTE(CAST(' . $c . ' AS BINARY))', self::COLUMNS[$table]))
            . '), 256) AS r FROM ' . DB_TABLE_PREFIX . $table . ' WHERE ' . implode(' OR ', array_fill(0, count($keys), $match))
            . ($lock ? ' FOR UPDATE' : '');
        $hashes = array_map(static fn (array $row): string => (string) $row['r'], Connection::getInstance()->select($sql, array_merge(...array_map('array_values', $keys))));
        sort($hashes);

        return $hashes;
    }
}
