<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use mindstellar\database\Connection;
use mindstellar\migration\MigrationInterface;
use mindstellar\migration\SchemaProbes;

/**
 * Add t_resource.i_width and i_height, a photo's own size. Old photos keep null until they
 * are regenerated. Safe to re-run: each column is added only when missing.
 *
 * @title Photo sizes
 */
return new class () implements MigrationInterface {
    use SchemaProbes;

    /**
     * @throws \mindstellar\database\DbException
     */
    public function up(Connection $conn): void
    {
        $table = DB_TABLE_PREFIX . 't_resource';
        $add   = array();
        foreach (array('i_width', 'i_height') as $column) {
            if (!$this->columnExists($conn, $table, $column)) {
                $add[] = 'ADD COLUMN ' . $column . ' SMALLINT UNSIGNED NULL';
            }
        }
        // One ALTER, so a server without instant ADD COLUMN copies the table once.
        if ($add !== array()) {
            $conn->execute('ALTER TABLE ' . $table . ' ' . implode(', ', $add));
        }
    }
};
