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
 * Add t_location_name.b_pack, which marks a name that came from the location catalog. Names
 * saved before this were typed by an admin, so they keep the default 0. Safe to re-run.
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
            array($table, 'b_pack')
        );
        if ($found === null) {
            $conn->execute('ALTER TABLE ' . $table . ' ADD COLUMN b_pack TINYINT(1) NOT NULL DEFAULT 0');
        }
    }
};
