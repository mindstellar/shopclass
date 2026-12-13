<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\user\role;

use mindstellar\database\Db;

/**
 * Rows of t_user_role: which roles a user holds, asked for or was refused.
 * It only reads and writes; who may write is RoleService's rule, and which roles count (registered ones) is RolePolicy's.
 */
final class UserRoleStore
{
    public const HELD = 'held';

    public const ASKED = 'asked';

    public const REFUSED = 'refused';

    /**
     * @return list<string> Role ids in state held, none while the account is not confirmed or is blocked
     */
    public function heldByLiveUser(int $userId): array
    {
        $rows = Db::select(
            'SELECT r.s_role FROM ' . self::table() . ' r JOIN ' . DB_TABLE_PREFIX . 't_user u ON u.pk_i_id = r.fk_i_user_id'
            . ' WHERE r.fk_i_user_id = ? AND r.s_state = ? AND u.b_active = 1 AND u.b_enabled = 1 ORDER BY r.s_role',
            array($userId, self::HELD)
        );

        return array_map(static fn (array $r): string => (string) $r['s_role'], $rows);
    }

    /**
     * @param list<int> $userIds
     *
     * @return array<int, list<string>> User id => held role ids, in one query
     */
    public function heldByUsers(array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if ($userIds === array()) {
            return array();
        }
        $rows = Db::select(
            'SELECT fk_i_user_id, s_role FROM ' . self::table() . ' WHERE s_state = ? AND fk_i_user_id IN ('
            . implode(',', array_fill(0, count($userIds), '?')) . ') ORDER BY fk_i_user_id, s_role',
            array_merge(array(self::HELD), $userIds)
        );
        $out = array();
        foreach ($rows as $r) {
            $out[(int) $r['fk_i_user_id']][] = (string) $r['s_role'];
        }

        return $out;
    }

    /**
     * @return array<string, string> Role id => state, every row of the user
     */
    public function rowsOf(int $userId): array
    {
        $rows = Db::select(
            'SELECT s_role, s_state FROM ' . self::table() . ' WHERE fk_i_user_id = ? ORDER BY s_role',
            array($userId)
        );
        $out = array();
        foreach ($rows as $r) {
            $out[(string) $r['s_role']] = (string) $r['s_state'];
        }

        return $out;
    }

    /**
     * @return array<string, array{state:string,date:string,note:?string}> Role id => every row of the user
     */
    public function detailsOf(int $userId): array
    {
        $rows = Db::select(
            'SELECT s_role, s_state, dt_date, s_note FROM ' . self::table() . ' WHERE fk_i_user_id = ? ORDER BY s_role',
            array($userId)
        );
        $out = array();
        foreach ($rows as $r) {
            $out[(string) $r['s_role']] = array(
                'state' => (string) $r['s_state'],
                'date'  => (string) $r['dt_date'],
                'note'  => $r['s_note'] === null ? null : (string) $r['s_note'],
            );
        }

        return $out;
    }

    /**
     * Insert a new row.
     *
     * @return bool False when the user already has a row for the role
     */
    public function insertNew(int $userId, string $roleId, string $state, ?string $note, string $now): bool
    {
        return Db::execute(
            'INSERT INTO ' . self::table() . ' (fk_i_user_id, s_role, s_state, dt_date, s_note) VALUES (?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE fk_i_user_id = fk_i_user_id',
            array($userId, $roleId, $state, $now, $note)
        ) === 1;
    }

    /**
     * Move a row from one state to another, setting its note and date.
     *
     * @return bool False when the row was not in state $from
     */
    public function move(int $userId, string $roleId, string $from, string $to, ?string $note, string $now): bool
    {
        return Db::execute(
            'UPDATE ' . self::table() . ' SET s_state = ?, s_note = ?, dt_date = ? WHERE fk_i_user_id = ? AND s_role = ? AND s_state = ?',
            array($to, $note, $now, $userId, $roleId, $from)
        ) > 0;
    }

    /**
     * Remove a row only while it is in $state.
     */
    public function removeIn(int $userId, string $roleId, string $state): bool
    {
        return Db::execute(
            'DELETE FROM ' . self::table() . ' WHERE fk_i_user_id = ? AND s_role = ? AND s_state = ?',
            array($userId, $roleId, $state)
        ) > 0;
    }

    /**
     * Requests that wait for an answer, from confirmed, not blocked users, oldest first.
     *
     * @param list<string> $roleIds registered role ids; others are not listed
     *
     * @return list<array{user_id:int,name:string,email:string,role:string,note:?string,date:string}>
     */
    public function waiting(array $roleIds, ?string $roleId, int $limit, int $offset): array
    {
        $where = self::waitingWhere($roleIds, $roleId);
        if ($where === null) {
            return array();
        }
        $rows = Db::select(
            'SELECT r.fk_i_user_id, u.s_name, u.s_email, r.s_role, r.s_note, r.dt_date FROM ' . self::table() . ' r'
            . ' JOIN ' . DB_TABLE_PREFIX . 't_user u ON u.pk_i_id = r.fk_i_user_id WHERE ' . $where[0]
            . ' ORDER BY r.dt_date, r.fk_i_user_id, r.s_role LIMIT ' . max(0, $limit) . ' OFFSET ' . max(0, $offset),
            $where[1]
        );

        return array_map(static fn (array $r): array => array(
            'user_id' => (int) $r['fk_i_user_id'],
            'name'    => (string) $r['s_name'],
            'email'   => (string) $r['s_email'],
            'role'    => (string) $r['s_role'],
            'note'    => $r['s_note'] === null ? null : (string) $r['s_note'],
            'date'    => (string) $r['dt_date'],
        ), $rows);
    }

    /**
     * How many requests waiting() would list with no limit.
     *
     * @param list<string> $roleIds
     */
    public function countWaiting(array $roleIds, ?string $roleId = null): int
    {
        $where = self::waitingWhere($roleIds, $roleId);
        if ($where === null) {
            return 0;
        }

        return (int) Db::scalar(
            'SELECT COUNT(*) FROM ' . self::table() . ' r JOIN ' . DB_TABLE_PREFIX . 't_user u ON u.pk_i_id = r.fk_i_user_id WHERE ' . $where[0],
            $where[1]
        );
    }

    /**
     * @return array<string, int> Role id => number of holders
     */
    public function counts(): array
    {
        $rows = Db::select(
            'SELECT s_role, COUNT(*) AS c FROM ' . self::table() . ' WHERE s_state = ? GROUP BY s_role',
            array(self::HELD)
        );
        $out = array();
        foreach ($rows as $r) {
            $out[(string) $r['s_role']] = (int) $r['c'];
        }

        return $out;
    }

    /**
     * Insert the row, or set the state, date and note of the one that is there.
     */
    public function put(int $userId, string $roleId, string $state, ?string $note, string $now): void
    {
        Db::execute(
            'INSERT INTO ' . self::table() . ' (fk_i_user_id, s_role, s_state, dt_date, s_note) VALUES (?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE s_state = VALUES(s_state), dt_date = VALUES(dt_date), s_note = VALUES(s_note)',
            array($userId, $roleId, $state, $now, $note)
        );
    }

    /**
     * @return bool True when a row was removed
     */
    public function remove(int $userId, string $roleId): bool
    {
        return Db::execute(
            'DELETE FROM ' . self::table() . ' WHERE fk_i_user_id = ? AND s_role = ?',
            array($userId, $roleId)
        ) > 0;
    }

    /**
     * A users-table condition: users holding $roleId.
     *
     * @return array{0:string,1:list<string>} SQL on the user id column `pk_i_id`, and its values
     */
    public static function heldClause(string $roleId): array
    {
        return array('pk_i_id IN (SELECT fk_i_user_id FROM ' . self::table() . ' WHERE s_state = ? AND s_role = ?)', array(self::HELD, $roleId));
    }

    /**
     * A users-table condition: users holding none of $roleIds. Null for an empty list.
     *
     * @param list<string> $roleIds
     *
     * @return array{0:string,1:list<string>}|null
     */
    public static function noneClause(array $roleIds): ?array
    {
        if ($roleIds === array()) {
            return null;
        }

        return array(
            'pk_i_id NOT IN (SELECT fk_i_user_id FROM ' . self::table() . ' WHERE s_state = ? AND s_role IN ('
                . implode(',', array_fill(0, count($roleIds), '?')) . '))',
            array_merge(array(self::HELD), $roleIds),
        );
    }

    /**
     * @param list<string> $roleIds
     *
     * @return array{0:string,1:list<string>}|null Null when nothing can match
     */
    private static function waitingWhere(array $roleIds, ?string $roleId): ?array
    {
        if ($roleId !== null) {
            $roleIds = in_array($roleId, $roleIds, true) ? array($roleId) : array();
        }
        $roleIds = array_values(array_unique(array_map('strval', $roleIds)));
        if ($roleIds === array()) {
            return null;
        }

        return array(
            'r.s_state = ? AND r.s_role IN (' . implode(',', array_fill(0, count($roleIds), '?')) . ') AND u.b_active = 1 AND u.b_enabled = 1',
            array_merge(array(self::ASKED), $roleIds),
        );
    }

    private static function table(): string
    {
        return DB_TABLE_PREFIX . 't_user_role';
    }
}
