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
 * The queue orders all requests by date or filters to one role first.
 * The existing state and role index keeps the users list ordered by user ID.
 *
 * @title Index role requests in review order
 */
return new class () implements MigrationInterface {
    use SchemaProbes;

    /** Add missing indexes together so an upgrade only scans the table once. */
    public function up(Connection $conn): void
    {
        $table = DB_TABLE_PREFIX . 't_user_role';
        $add = [];
        foreach ([
            'idx_request_date' => ['s_state', 'dt_date', 'fk_i_user_id', 's_role'],
            'idx_role_request_date' => ['s_state', 's_role', 'dt_date', 'fk_i_user_id'],
        ] as $name => $columns) {
            if ($this->indexesOnColumns($conn, $table, $columns)) {
                continue;
            }
            if ($this->indexExists($conn, $table, $name)) {
                throw new RuntimeException("Rename the conflicting index $name on $table and retry the upgrade.");
            }
            $add[] = 'ADD INDEX ' . $name . ' (' . implode(', ', $columns) . ')';
        }
        if ($add !== []) {
            $conn->execute('ALTER TABLE ' . $table . ' ' . implode(', ', $add) . ', ALGORITHM=INPLACE, LOCK=NONE');
        }
    }
};
