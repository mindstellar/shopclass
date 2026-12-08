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
use mindstellar\form\slot\ListingSlot;
use mindstellar\migration\MigrationInterface;

/**
 * Copy the old Listings > Settings choices (price, photos, location, name) into the Listing basics
 * row as each field's mode. Words already saved stay, a field that has a mode is left alone, and a
 * row that is not valid JSON is not touched.
 *
 * @title Listing form modes
 */
return new class () implements MigrationInterface {
    /** @throws \mindstellar\database\DbException */
    public function up(Connection $conn): void
    {
        $table = DB_TABLE_PREFIX . 't_preference';
        $keys  = array_merge(ListingSlot::OLD_KEYS, ['form_slot_listing']);
        $p     = array();
        foreach ($conn->select(
            'SELECT s_name, s_value FROM ' . $table . " WHERE s_section = 'osclass' AND s_name IN (" . implode(', ', array_fill(0, count($keys), '?')) . ')',
            $keys
        ) as $pref) {
            $p[$pref['s_name']] = (string) $pref['s_value'];
        }

        $row = isset($p['form_slot_listing']) && $p['form_slot_listing'] !== '' ? json_decode($p['form_slot_listing'], true) : array();
        if (!is_array($row)) {
            return;
        }

        // Only the modes move; the place choices keep reading the old keys until they are saved.
        $modes = array_map(
            static fn (array $rules): array => array_intersect_key($rules, ['mode' => 1, 'level' => 1, 'min' => 1]),
            ListingSlot::oldRules($p)
        );

        $changed = false;
        foreach ($modes as $field => $rules) {
            if (!isset($row['fields'][$field]['mode'])) {
                $row['fields'][$field] = $rules + ($row['fields'][$field] ?? array());
                $changed               = true;
            }
        }
        if (!$changed) {
            return;
        }
        $row['v'] = 1;
        $json     = json_encode($row, JSON_UNESCAPED_UNICODE);
        $conn->execute(
            'INSERT INTO ' . $table . " (s_section, s_name, s_value, e_type) VALUES ('osclass', 'form_slot_listing', ?, 'STRING')"
            . ' ON DUPLICATE KEY UPDATE s_value = ?',
            [$json, $json]
        );
    }
};
