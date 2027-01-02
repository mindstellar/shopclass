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
 * Add t_user_role, which roles each user holds. Safe to re-run: the table is made only when missing.
 *
 * @title User roles table
 */
return new class () implements MigrationInterface {
    /**
     * @param Connection $conn
     *
     * @throws \mindstellar\database\DbException
     */
    public function up(Connection $conn): void
    {
        $conn->execute(
            'CREATE TABLE IF NOT EXISTS ' . DB_TABLE_PREFIX . 't_user_role ('
            . ' fk_i_user_id INT UNSIGNED NOT NULL,'
            . ' s_role VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,'
            . " s_state VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'held',"
            . ' dt_date DATETIME NOT NULL,'
            . ' s_note VARCHAR(500) NULL,'
            . ' PRIMARY KEY (fk_i_user_id, s_role),'
            . ' INDEX idx_state_role (s_state, s_role, fk_i_user_id),'
            . ' FOREIGN KEY (fk_i_user_id) REFERENCES ' . DB_TABLE_PREFIX . 't_user (pk_i_id) ON DELETE CASCADE)'
            . " ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci'"
        );
    }
};
