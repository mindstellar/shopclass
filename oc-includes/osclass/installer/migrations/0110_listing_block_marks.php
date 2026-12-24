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
        $p           = DB_TABLE_PREFIX;
        $categoryOff = array_flip(array_column($conn->select("SELECT pk_i_id FROM {$p}t_category WHERE b_enabled = 0"), 'pk_i_id'));
        $after       = 0;
        do {
            // A batch of listings that are off and not waiting for payment, by primary key alone:
            // a join here makes the server sort every listing for each batch.
            $rows = $conn->select(
                "SELECT pk_i_id, fk_i_category_id, fk_i_user_id FROM {$p}t_item"
                . ' WHERE pk_i_id > ? AND b_enabled = 0 AND NOT (b_active = 0 AND dt_first_pub_date IS NULL)'
                . ' ORDER BY pk_i_id LIMIT ' . self::BATCH,
                [$after]
            );
            if ($rows === []) {
                break;
            }
            $after    = (int) end($rows)['pk_i_id'];
            $ownerOff = $this->ownersOff($conn, array_unique(array_filter(array_column($rows, 'fk_i_user_id'))));
            $marks    = $this->marks($conn, array_column($rows, 'pk_i_id'));
            $ids      = [];
            foreach ($rows as $row) {
                $has = $marks[(int) $row['pk_i_id']] ?? [];
                // Waiting for approval or payment, or off with its owner: not blocked.
                if (isset($has['listing.unpaid_block']) || isset($has['account.blocked_listing'])
                    || (isset($has['listing_approval']) && $has['listing_approval'] !== 'validate')) {
                    continue;
                }
                if (isset($has['category.kept_off'])
                    || (!isset($categoryOff[$row['fk_i_category_id']]) && isset($ownerOff[(string) $row['fk_i_user_id']]))) {
                    $ids[] = (string) $row['pk_i_id'];
                }
            }
            if ($ids !== []) {
                $conn->execute(
                    "INSERT IGNORE INTO {$p}t_key_value (s_group, s_key, s_state, dt_created) VALUES "
                    . implode(', ', array_fill(0, count($ids), "('listing.block', ?, 'admin', UTC_TIMESTAMP())")),
                    $ids
                );
            }
        } while (count($rows) === self::BATCH);

        $conn->execute("UPDATE {$p}t_key_value SET dt_expires = NULL WHERE s_group = 'listing_approval' AND dt_expires IS NOT NULL");
    }

    /**
     * Which of these owners are blocked or not confirmed.
     *
     * @param array<int,int|string> $ids
     *
     * @return array<int|string,int> keyed by user id
     */
    private function ownersOff(Connection $conn, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_flip(array_column($conn->select(
            'SELECT pk_i_id FROM ' . DB_TABLE_PREFIX . 't_user WHERE (b_enabled = 0 OR b_active = 0)'
            . ' AND pk_i_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
            array_values($ids)
        ), 'pk_i_id'));
    }

    /**
     * The marks of these listings that decide whether one is blocked.
     *
     * @param array<int,int|string> $ids
     *
     * @return array<int,array<string,string>> listing id => group => state, '' for none
     */
    private function marks(Connection $conn, array $ids): array
    {
        $groups = ['listing_approval', 'listing.unpaid_block', 'account.blocked_listing', 'category.kept_off'];
        $marks  = [];
        $rows   = $conn->select(
            'SELECT s_group, s_key, s_state FROM ' . DB_TABLE_PREFIX . 't_key_value'
            . ' WHERE s_group IN (' . implode(', ', array_fill(0, count($groups), '?')) . ')'
            . ' AND s_key IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
            array_merge($groups, array_map('strval', $ids))
        );
        foreach ($rows as $row) {
            $marks[(int) $row['s_key']][(string) $row['s_group']] = (string) $row['s_state'];
        }

        return $marks;
    }
};
