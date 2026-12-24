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
 * A blocked listing now has a mark of its own, and one without it comes back with its category
 * or its owner. Mark the listings that were blocked inside a switched-off category or under a
 * blocked owner, so they stay off. A wait for approval no longer ends after a year.
 *
 * @title Remember blocked listings of switched-off categories and blocked owners
 */
return new class () implements MigrationInterface {
    private const BATCH = 500;

    public function up(Connection $conn): void
    {
        $p    = DB_TABLE_PREFIX;
        $mark = static fn (string $group, string $and = ''): string => "EXISTS (SELECT 1 FROM {$p}t_key_value k WHERE k.s_group = '$group'"
            . ' AND k.s_key = CAST(i.pk_i_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_bin' . $and . ')';
        // A mark that only waits for the owner's e-mail keeps no listing off.
        $waits = $mark('listing_approval', " AND (k.s_state IS NULL OR k.s_state <> 'validate')");
        $after = 0;
        do {
            $rows = $conn->select(
                "SELECT i.pk_i_id FROM {$p}t_item i"
                . " JOIN {$p}t_category c ON c.pk_i_id = i.fk_i_category_id"
                . " LEFT JOIN {$p}t_user u ON u.pk_i_id = i.fk_i_user_id"
                . ' WHERE i.pk_i_id > ? AND i.b_enabled = 0 AND NOT (i.b_active = 0 AND i.dt_first_pub_date IS NULL)'
                . ' AND NOT ' . $waits . ' AND NOT ' . $mark('listing.unpaid_block') . ' AND NOT ' . $mark('account.blocked_listing')
                . ' AND (' . $mark('category.kept_off') . ' OR (c.b_enabled = 1 AND (u.b_enabled = 0 OR u.b_active = 0)))'
                . ' ORDER BY i.pk_i_id LIMIT ' . self::BATCH,
                [$after]
            );
            if ($rows === []) {
                break;
            }
            $values = [];
            $params = [];
            foreach ($rows as $row) {
                $after    = (int) $row['pk_i_id'];
                $values[] = "('listing.block', ?, 'admin', UTC_TIMESTAMP())";
                $params[] = (string) $after;
            }
            $conn->execute(
                "INSERT IGNORE INTO {$p}t_key_value (s_group, s_key, s_state, dt_created) VALUES " . implode(', ', $values),
                $params
            );
        } while (count($rows) === self::BATCH);

        $conn->execute("UPDATE {$p}t_key_value SET dt_expires = NULL WHERE s_group = 'listing_approval' AND dt_expires IS NOT NULL");
    }
};
