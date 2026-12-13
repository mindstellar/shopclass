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

/**
 * Before account blocks recorded which listings they hid, unblocking restored every
 * listing. Keep that behaviour for old accounts except where a separate hold is known.
 *
 * @title Remember listings hidden by earlier account blocks
 */
return new class () implements MigrationInterface {
    private const BATCH = 500;

    public function up(Connection $conn): void
    {
        $p = DB_TABLE_PREFIX;
        $after = 0;
        do {
            $rows = $conn->select(
                "SELECT i.pk_i_id, i.fk_i_user_id FROM {$p}t_item i"
                . " JOIN {$p}t_user u ON u.pk_i_id = i.fk_i_user_id"
                . " JOIN {$p}t_category c ON c.pk_i_id = i.fk_i_category_id AND c.b_enabled = 1"
                . ' WHERE i.pk_i_id > ? AND i.b_enabled = 0 AND (u.b_enabled = 0 OR u.b_active = 0)'
                . " AND NOT EXISTS (SELECT 1 FROM {$p}t_key_value k"
                . " WHERE k.s_group IN ('listing_role', 'listing_approval', 'category.kept_off', 'account.blocked_listing')"
                . ' AND k.s_key = CAST(i.pk_i_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_bin)'
                . ' ORDER BY i.pk_i_id LIMIT ' . self::BATCH,
                [$after]
            );
            if ($rows === []) {
                break;
            }
            $values = [];
            $params = [];
            foreach ($rows as $row) {
                $after = (int) $row['pk_i_id'];
                $values[] = "('account.blocked_listing', ?, ?, UTC_TIMESTAMP())";
                $params[] = (string) $after;
                $params[] = (string) $row['fk_i_user_id'];
            }
            $conn->execute(
                "INSERT IGNORE INTO {$p}t_key_value (s_group, s_key, s_value, dt_created) VALUES " . implode(', ', $values),
                $params
            );
        } while (count($rows) === self::BATCH);
    }
};
