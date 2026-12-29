<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\database\Connection;
use mindstellar\migration\MigrationInterface;
use mindstellar\migration\SchemaProbes;

/**
 * Osclass 5 added a listing's phone number and dropped a zero-date default outside the migrations.
 * A site that comes straight from Osclass 3.9 needs both, the date before 0001 rewrites the table.
 *
 * @title Add what a site from Osclass 3.9 misses
 */
return new class () implements MigrationInterface {
    use SchemaProbes;

    /**
     * @param Connection $conn
     *
     * @throws \mindstellar\database\DbException
     */
    public function up(Connection $conn): void
    {
        $item = DB_TABLE_PREFIX . 't_item';
        if (!$this->columnExists($conn, $item, 's_contact_phone')) {
            $conn->execute("ALTER TABLE $item ADD COLUMN s_contact_phone VARCHAR(40) NULL AFTER s_contact_email");
        }

        $user = DB_TABLE_PREFIX . 't_user';
        $zero = $conn->select(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            . " AND COLUMN_NAME = 'dt_access_date' AND COLUMN_DEFAULT LIKE '%0000-00-00%'",
            array($user)
        );
        if ($zero !== array()) {
            $conn->execute("ALTER TABLE $user ALTER COLUMN dt_access_date SET DEFAULT '1000-01-01 00:00:00'");
        }
    }
};
