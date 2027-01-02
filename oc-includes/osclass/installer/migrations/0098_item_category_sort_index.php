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
 * Add t_item.idx_category_sort, which serves category pages sorted by date with the listing id as
 * tiebreak. idx_category_live stays for the count. Skipped when an index on the same columns exists.
 *
 * @title Keep listings in one order across the pages of a category
 */
return new class () implements MigrationInterface {
    use SchemaProbes;

    private const COLUMNS = array('fk_i_category_id', 'b_enabled', 'b_active', 'b_spam', 'dt_pub_date');

    /**
     * @param Connection $conn
     *
     * @throws \mindstellar\database\DbException
     */
    public function up(Connection $conn): void
    {
        $table = DB_TABLE_PREFIX . 't_item';
        if ($this->indexExists($conn, $table, 'idx_category_sort')
            || $this->indexesOnColumns($conn, $table, self::COLUMNS) !== array()
        ) {
            return;
        }
        $conn->execute(
            'ALTER TABLE ' . $table . ' ADD INDEX idx_category_sort (' . implode(', ', self::COLUMNS) . '), ALGORITHM=INPLACE, LOCK=NONE'
        );
    }
};
