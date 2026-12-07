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
        $p     = array();
        foreach ($conn->select(
            'SELECT s_name, s_value FROM ' . $table . " WHERE s_section = 'osclass' AND s_name IN (?, ?, ?, ?, ?, ?, ?)",
            ['enableField#f_price@items', 'item_price_required', 'enableField#images@items', 'item_photos_min', 'item_required_location', 'item_contact_name_required', 'form_slot_listing']
        ) as $pref) {
            $p[$pref['s_name']] = (string) $pref['s_value'];
        }

        $row = isset($p['form_slot_listing']) && $p['form_slot_listing'] !== '' ? json_decode($p['form_slot_listing'], true) : array();
        if (!is_array($row)) {
            return;
        }

        // A missing old key read as off or empty, so it maps to the same here.
        $min    = min(100, max(0, (int) ($p['item_photos_min'] ?? 0)));
        $photos = empty($p['enableField#images@items']) ? 'off' : ($min > 0 ? 'required' : 'optional');
        $level  = $p['item_required_location'] ?? '';
        $modes  = array(
            'price'        => array('mode' => empty($p['enableField#f_price@items']) ? 'off' : (empty($p['item_price_required']) ? 'optional' : 'required')),
            'photos'       => array('mode' => $photos) + ($min > 0 ? array('min' => $min) : array()),
            'location'     => in_array($level, ['country', 'region', 'city'], true) ? array('mode' => 'required', 'level' => $level) : array('mode' => 'optional'),
            'contact_name' => array('mode' => empty($p['item_contact_name_required']) ? 'optional' : 'required'),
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
