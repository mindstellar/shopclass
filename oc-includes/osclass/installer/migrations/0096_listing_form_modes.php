<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\database\Connection;
use mindstellar\migration\MigrationInterface;

/**
 * Copy the old Listings > Settings choices (price, photos, location, name) into the Listing basics
 * row as each field's mode. Words already saved stay, and a field that has a mode or a row that is
 * not valid JSON is left alone.
 *
 * @title Listing form modes
 */
return new class () implements MigrationInterface {
    private const OLD_KEYS = [
        'enableField#f_price@items', 'item_price_required', 'enableField#images@items', 'item_photos_min',
        'item_required_location', 'item_contact_name_required',
    ];

    /** @throws \mindstellar\database\DbException */
    public function up(Connection $conn): void
    {
        $table = DB_TABLE_PREFIX . 't_preference';
        $keys  = array_merge(self::OLD_KEYS, ['form_listing']);
        $p     = array();
        foreach ($conn->select(
            'SELECT s_name, s_value FROM ' . $table . " WHERE s_section = 'osclass' AND s_name IN (" . implode(', ', array_fill(0, count($keys), '?')) . ')',
            $keys
        ) as $pref) {
            $p[$pref['s_name']] = (string) $pref['s_value'];
        }

        $row = isset($p['form_listing']) && $p['form_listing'] !== '' ? json_decode($p['form_listing'], true) : array();
        if (!is_array($row)) {
            return;
        }

        $fields  = is_array($row['fields'] ?? null) ? $row['fields'] : array();
        $changed = false;
        foreach (self::modes($p) as $field => $rules) {
            $saved = is_array($fields[$field] ?? null) ? $fields[$field] : array();
            if (!isset($saved['mode'])) {
                $fields[$field] = $rules + $saved;
                $changed        = true;
            }
        }
        if (!$changed) {
            return;
        }
        $row['v']      = 1;
        $row['fields'] = $fields;
        $json          = json_encode($row, JSON_UNESCAPED_UNICODE);
        $conn->execute(
            'INSERT INTO ' . $table . " (s_section, s_name, s_value, e_type) VALUES ('osclass', 'form_listing', ?, 'STRING')"
            . ' ON DUPLICATE KEY UPDATE s_value = ?',
            [$json, $json]
        );
    }

    /**
     * Each field's mode, level and min as the old preferences give them. A missing key reads as off or empty.
     *
     * @param array<string,string> $p old key => value
     *
     * @return array<string,array<string,int|string>> field => rules
     */
    private static function modes(array $p): array
    {
        $min   = min(100, max(0, (int) ($p['item_photos_min'] ?? 0)));
        $level = $p['item_required_location'] ?? '';

        return [
            'price'        => ['mode' => empty($p['enableField#f_price@items']) ? 'off' : (empty($p['item_price_required']) ? 'optional' : 'required')],
            'photos'       => ['mode' => empty($p['enableField#images@items']) ? 'off' : ($min > 0 ? 'required' : 'optional')] + ($min > 0 ? ['min' => $min] : []),
            'location'     => in_array($level, ['country', 'region', 'city'], true) ? ['mode' => 'required', 'level' => $level] : ['mode' => 'optional'],
            'contact_name' => ['mode' => empty($p['item_contact_name_required']) ? 'optional' : 'required'],
        ];
    }
};
