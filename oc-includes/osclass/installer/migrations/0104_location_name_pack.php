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
 * Add t_location_name.s_pack_name, the last name from the location catalog. Names
 * saved before this were typed by an admin, so they keep the default NULL. Safe to re-run.
 *
 * @title Mark place names that come from the catalog
 */
return new class () implements MigrationInterface {
    /**
     * @param Connection $conn
     *
     * @throws \mindstellar\database\DbException
     */
    public function up(Connection $conn): void
    {
        $table = DB_TABLE_PREFIX . 't_location_name';
        $found = $conn->selectOne(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            array($table, 's_pack_name')
        );
        if ($found === null) {
            $conn->execute('ALTER TABLE ' . $table . ' ADD COLUMN s_pack_name VARCHAR(100) NULL');
        }
        if ($conn->selectOne(
            'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
            [$table, 'idx_locale_places']
        ) === null) {
            $conn->execute('ALTER TABLE ' . $table . ' ADD INDEX idx_locale_places (e_place_type, fk_c_locale_code, s_name, s_place_id, s_pack_name)');
        }
        $city = DB_TABLE_PREFIX . 't_city';
        if ($conn->selectOne(
            'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
            [$city, 'idx_country_name']
        ) === null) {
            $conn->execute('ALTER TABLE ' . $city . ' ADD INDEX idx_country_name (fk_c_country_code, s_name)');
        }
    }
};
