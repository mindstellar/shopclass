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

namespace mindstellar\listing;

use mindstellar\category\CategoryStore;
use mindstellar\database\Db;
use mindstellar\model\KeyValue;
use mindstellar\moderation\ListingApproval;
use mindstellar\user\UserStore;

/**
 * Why a listing is not live. A block and an approval are marks on the listing, payment is read
 * from its row, and "category off" and "owner off" are read from the category and the owner.
 * A listing is on only when no reason holds; one that is off with nothing on record is an admin block.
 *
 * It takes no lock: in a write, call it after the caller's locks.
 */
final class ListingOffReasons
{
    /** Key-value group of blocked listings; the mark's state is one of BLOCKS. */
    public const GROUP = 'listing.block';

    public const ADMIN   = 'admin';
    public const REPORTS = 'reports';
    public const KEYWORD = 'keyword';
    public const BLOCKS  = [self::ADMIN, self::REPORTS, self::KEYWORD];

    /**
     * State of the mark of a listing a plugin refused to switch on, and the reason of() adds after
     * ADMIN for it. It is tried again when its owner or category next comes back; a Block replaces it.
     */
    public const REFUSED = 'refused';

    public const UNPAID     = 'unpaid';
    public const APPROVAL   = 'approval';
    public const ACCOUNT    = 'account';
    public const CATEGORY   = 'category';
    public const SPAM       = 'spam';
    public const PENDING    = 'pending';
    public const EXPIRED    = 'expired';

    /** Read from the owner's row and the category's row; a listing comes back when they do. */
    public const PARENTS = [self::ACCOUNT, self::CATEGORY];

    public const ALL = [...self::BLOCKS, self::UNPAID, self::APPROVAL, ...self::PARENTS, self::SPAM, self::PENDING, self::EXPIRED];

    private function __construct()
    {
    }

    /**
     * Why the listing is not live, most important first; [] when it is live. A listing that is on
     * costs no query.
     *
     * @param array<string,mixed> $row a t_item row with its id, owner, category, status columns and dates
     *
     * @return string[]
     * @throws \mindstellar\database\DbException
     */
    public static function of(array $row, ?int $now = null): array
    {
        return self::among([$row], $now)[(int) $row['pk_i_id']];
    }

    /**
     * of() for a page of rows, in at most three queries.
     *
     * @param array<int,array<string,mixed>> $rows t_item rows as of() takes them
     *
     * @return array<int,string[]> by listing id
     * @throws \mindstellar\database\DbException
     */
    public static function among(array $rows, ?int $now = null): array
    {
        $off = array_filter($rows, static fn (array $row): bool => !self::flag($row['b_enabled'] ?? 1));
        $marks = $categoriesOff = $ownersOff = [];
        if ($off !== []) {
            $marks         = ListingStore::offMarks(array_map('intval', array_column($off, 'pk_i_id')));
            $categoriesOff = CategoryStore::disabledAmong(array_unique(array_map('intval', array_column($off, 'fk_i_category_id'))));
            $owners        = array_unique(array_map('intval', array_filter(array_column($off, 'fk_i_user_id'))));
            foreach ($owners === [] ? [] : UserStore::byIds($owners, ['pk_i_id', 'b_enabled', 'b_active']) as $user) {
                if (!UserStore::isLive($user)) {
                    $ownersOff[] = (int) $user['pk_i_id'];
                }
            }
        }
        $reasons = [];
        foreach ($rows as $row) {
            $id  = (int) $row['pk_i_id'];
            $why = [];
            if (!self::flag($row['b_enabled'] ?? 1)) {
                $why = self::offReasons(
                    $row,
                    $marks[$id] ?? [],
                    in_array((int) ($row['fk_i_user_id'] ?? 0), $ownersOff, true),
                    in_array((int) ($row['fk_i_category_id'] ?? 0), $categoriesOff, true)
                );
            }
            $unpaid = in_array(self::UNPAID, $why, true);
            if (self::flag($row['b_spam'] ?? 0)) {
                $why[] = self::SPAM;
            }
            if (!$unpaid && !self::flag($row['b_active'] ?? 1)) {
                $why[] = self::PENDING;
            }
            if (!$unpaid && array_key_exists('dt_expiration', $row) && ListingStatus::isExpired($row, $now)) {
                $why[] = self::EXPIRED;
            }
            $reasons[$id] = $why;
        }

        return $reasons;
    }

    /**
     * @param string[] $reasons as of() gives them
     */
    public static function hasBlock(array $reasons): bool
    {
        return array_intersect($reasons, self::BLOCKS) !== [];
    }

    /**
     * Whether the listing waits for approval and nobody blocked it.
     *
     * @param string[] $reasons as of() gives them
     */
    public static function awaitsApproval(array $reasons): bool
    {
        return in_array(self::APPROVAL, $reasons, true) && !self::hasBlock($reasons);
    }

    /**
     * Whether the listing is off with its owner or its category and nothing else keeps it off, so
     * it comes back with them.
     *
     * @param string[] $reasons as of() gives them
     */
    public static function onlyParents(array $reasons): bool
    {
        return array_intersect($reasons, self::PARENTS) !== []
            && array_intersect($reasons, [...self::BLOCKS, self::UNPAID, self::APPROVAL]) === [];
    }

    /**
     * The one reason an admin screen shows for a listing that is off: its block, else its owner
     * or its category. With neither it reads as an admin block.
     *
     * @param string[] $reasons as of() gives them
     */
    public static function shown(array $reasons): string
    {
        return array_values(array_intersect($reasons, [...self::BLOCKS, ...self::PARENTS]))[0] ?? self::ADMIN;
    }

    /**
     * Record a block. A block from reports or the keyword filter leaves an earlier block as it is.
     *
     * @param string $by one of BLOCKS
     *
     * @return bool whether the listing was not blocked before
     * @throws \InvalidArgumentException on another reason
     */
    public static function block(int $id, string $by = self::ADMIN): bool
    {
        if (!in_array($by, self::BLOCKS, true)) {
            throw new \InvalidArgumentException('A listing is blocked by an admin, by reports or by the keyword filter.');
        }
        $marks = new KeyValue();
        $had   = $marks->get(self::GROUP, (string) $id) !== null && !self::isRefused($id);
        if (!$had || $by === self::ADMIN) {
            $marks->set(self::GROUP, (string) $id, null, null, $by);
        }

        return !$had;
    }

    /** A plugin refused the listing when its owner or its category came back: the next time tries it again. */
    public static function refused(int $id): void
    {
        (new KeyValue())->set(self::GROUP, (string) $id, null, null, self::REFUSED);
    }

    /** Whether the listing's mark only says a plugin refused it. */
    public static function isRefused(int $id): bool
    {
        return ((new KeyValue())->get(self::GROUP, (string) $id)['state'] ?? null) === self::REFUSED;
    }

    /** Drop the block mark. Returns whether there was one. */
    public static function unblock(int $id): bool
    {
        return (new KeyValue())->delete(self::GROUP, (string) $id) > 0;
    }

    /**
     * Before categories go off: give their listings that are already off for no recorded reason
     * the block mark, so they stay off when the category comes back.
     *
     * @param int[] $categoryIds
     *
     * @throws \mindstellar\database\DbException
     */
    public static function keepOffInCategories(array $categoryIds): void
    {
        if ($categoryIds !== []) {
            self::keepOff(self::inSql('i.fk_i_category_id', $categoryIds), array_values($categoryIds));
        }
    }

    /**
     * keepOffInCategories() for the listings of an owner who goes off.
     *
     * @throws \mindstellar\database\DbException
     */
    public static function keepOffOfUser(int $userId): void
    {
        self::keepOff('i.fk_i_user_id = ?', [$userId]);
    }

    /**
     * keepOffInCategories() for the guest listings posted with this e-mail, before an account
     * that may be off takes them.
     *
     * @throws \mindstellar\database\DbException
     */
    public static function keepOffOfGuest(string $email): void
    {
        self::keepOff('i.fk_i_user_id IS NULL AND i.s_contact_email = ?', [$email]);
    }

    /**
     * Whether these reasons are of a listing that is off with nothing on record, or with an admin
     * block only. A new owner or category that is off would hide that it is blocked.
     *
     * @param string[] $reasons as of() gives them
     */
    public static function onlyAdminBlock(array $reasons): bool
    {
        return array_values(array_intersect($reasons, [...self::BLOCKS, self::UNPAID, self::APPROVAL, ...self::PARENTS])) === [self::ADMIN];
    }

    /**
     * After categories come back: their listings that are off with no reason left.
     *
     * @param int[] $categoryIds
     *
     * @return int[] ids above $after, lowest first
     * @throws \mindstellar\database\DbException
     */
    public static function restorableInCategories(array $categoryIds, int $after, int $limit): array
    {
        return $categoryIds === [] ? [] : self::restorable(self::inSql('i.fk_i_category_id', $categoryIds), array_values($categoryIds), $after, $limit);
    }

    /**
     * restorableInCategories() for the listings of an owner who comes back.
     *
     * @return int[]
     * @throws \mindstellar\database\DbException
     */
    public static function restorableOfUser(int $userId, int $after, int $limit): array
    {
        // Without the index a seller's listings are looked for among all.
        return self::restorable('i.fk_i_user_id = ?', [$userId], $after, $limit, 'fk_i_user_id');
    }

    /**
     * Drop the block mark of the listings in these categories that only a block keeps off.
     *
     * @param int[] $categoryIds
     *
     * @throws \mindstellar\database\DbException
     */
    public static function forgetBlocksInCategories(array $categoryIds): void
    {
        if ($categoryIds !== []) {
            self::forgetBlocks(self::inSql('i.fk_i_category_id', $categoryIds), array_values($categoryIds));
        }
    }

    /**
     * forgetBlocksInCategories() for these listings.
     *
     * @param int[] $ids
     *
     * @throws \mindstellar\database\DbException
     */
    public static function forgetBlocksOf(array $ids): void
    {
        if ($ids !== []) {
            self::forgetBlocks(self::inSql('i.pk_i_id', $ids), array_values($ids));
        }
    }

    /** A deleted listing: drop its marks. */
    public static function forget(int $id): void
    {
        $marks = new KeyValue();
        foreach ([self::GROUP, ListingStore::UNPAID_BLOCK, ListingApproval::GROUP] as $group) {
            $marks->delete($group, (string) $id);
        }
    }

    /**
     * The text for a reason shown() gives.
     *
     * @throws \InvalidArgumentException on another reason
     */
    public static function label(string $reason): string
    {
        return match ($reason) {
            self::ADMIN    => __('Blocked'),
            self::REPORTS  => __('Hidden after reports'),
            self::KEYWORD  => __('Hidden by the keyword filter'),
            self::ACCOUNT  => __('Off: the owner\'s account is not active'),
            self::CATEGORY => __('Off: its category is switched off'),
            default        => throw new \InvalidArgumentException('No text for the reason ' . $reason . '.'),
        };
    }

    /**
     * The reasons an off row has, a block first. With none on record it is an admin block.
     *
     * @param array<string,mixed>   $row
     * @param array<string,?string> $marks key-value group => state
     *
     * @return string[]
     */
    private static function offReasons(array $row, array $marks, bool $ownerOff, bool $categoryOff): array
    {
        $unpaidBlock = array_key_exists(ListingStore::UNPAID_BLOCK, $marks);
        $why         = [];
        if (array_key_exists(self::GROUP, $marks)) {
            array_push($why, ...match (true) {
                in_array($marks[self::GROUP], self::BLOCKS, true) => [$marks[self::GROUP]],
                $marks[self::GROUP] === self::REFUSED             => [self::ADMIN, self::REFUSED],
                default                                           => [self::ADMIN],
            });
        } elseif ($unpaidBlock) {
            $why[] = self::ADMIN;
        }
        if ($unpaidBlock || ListingStatus::isHeld($row)) {
            $why[] = self::UNPAID;
        }
        // A mark may only wait for the owner's e-mail, or for the listing to go live.
        if (array_key_exists(ListingApproval::GROUP, $marks) && !in_array($marks[ListingApproval::GROUP], ListingApproval::NOT_WAITING, true)) {
            $why[] = self::APPROVAL;
        }
        if ($ownerOff) {
            $why[] = self::ACCOUNT;
        }
        if ($categoryOff) {
            $why[] = self::CATEGORY;
        }

        return $why === [] ? [self::ADMIN] : $why;
    }

    /**
     * offReasons() in SQL, for a listing `i` with its category `c` and owner `u`: off, and none
     * of its reasons holds. Keep the two alike; tests/models/listing/off-reasons.php compares them.
     *
     * @param bool $butBlock true leaves the block mark out: the rows only a block keeps off
     */
    private static function unexplainedSql(bool $butBlock = false): string
    {
        // One primary key lookup per group.
        $mark = static fn (string $group, string $and = ''): string => ' AND NOT EXISTS (SELECT 1 FROM ' . DB_TABLE_PREFIX . KeyValue::TABLE . ' k'
            . " WHERE k.s_group = '" . $group . "' AND k.s_key = CAST(i.pk_i_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_bin" . $and . ')';

        return 'i.b_enabled = 0 AND NOT ' . ListingStatus::heldSql('i.')
            . ' AND c.b_enabled = 1 AND (u.pk_i_id IS NULL OR (u.b_enabled = 1 AND u.b_active = 1))'
            . ($butBlock ? '' : $mark(self::GROUP, " AND (k.s_state IS NULL OR k.s_state <> '" . self::REFUSED . "')"))
            . $mark(ListingStore::UNPAID_BLOCK)
            . $mark(ListingApproval::GROUP, ' AND ' . ListingApproval::waitingSql('k'));
    }

    /**
     * Listings `i` with their category `c` and owner `u`.
     *
     * @param string $index the t_item index to read by, when the caller knows the best one
     */
    private static function withParentsSql(string $index = ''): string
    {
        return DB_TABLE_PREFIX . 't_item' . ' i' . ($index === '' ? '' : ' FORCE INDEX (' . $index . ')')
            . ' JOIN ' . DB_TABLE_PREFIX . 't_category c ON c.pk_i_id = i.fk_i_category_id'
            . ' LEFT JOIN ' . DB_TABLE_PREFIX . 't_user u ON u.pk_i_id = i.fk_i_user_id';
    }

    /**
     * @param array<int,int|string> $args
     *
     * @throws \mindstellar\database\DbException
     */
    private static function keepOff(string $where, array $args): void
    {
        $marks = DB_TABLE_PREFIX . KeyValue::TABLE;
        // A listing that is on needs no mark.
        Db::execute(
            'DELETE k FROM ' . $marks . ' k JOIN ' . DB_TABLE_PREFIX . 't_item' . ' i'
            . ' ON k.s_key = CAST(i.pk_i_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_bin'
            . ' WHERE k.s_group = ? AND i.b_enabled = 1 AND ' . $where,
            array_merge([self::GROUP], $args)
        );
        Db::execute(
            'INSERT IGNORE INTO ' . $marks . ' (s_group, s_key, s_state, dt_created)'
            . ' SELECT ?, CAST(i.pk_i_id AS CHAR), ?, ? FROM ' . self::withParentsSql()
            . ' WHERE ' . self::unexplainedSql() . ' AND ' . $where,
            array_merge([self::GROUP, self::ADMIN, gmdate('Y-m-d H:i:s')], $args)
        );
    }

    /**
     * @param array<int,int|string> $args
     *
     * @return int[]
     * @throws \mindstellar\database\DbException
     */
    private static function restorable(string $where, array $args, int $after, int $limit, string $index = ''): array
    {
        $rows = Db::select(
            // With an index named, the listings are read first, in the order asked for.
            'SELECT ' . ($index === '' ? '' : 'STRAIGHT_JOIN ') . 'i.pk_i_id FROM ' . self::withParentsSql($index) . ' WHERE ' . self::unexplainedSql() . ' AND ' . $where
            . ' AND i.pk_i_id > ? ORDER BY i.pk_i_id LIMIT ' . max(1, $limit),
            array_merge($args, [$after])
        );

        return array_map('intval', array_column($rows, 'pk_i_id'));
    }

    /**
     * @param array<int,int|string> $args
     *
     * @throws \mindstellar\database\DbException
     */
    private static function forgetBlocks(string $where, array $args): void
    {
        $rows = Db::select('SELECT i.pk_i_id FROM ' . self::withParentsSql() . ' WHERE ' . self::unexplainedSql(true) . ' AND ' . $where, $args);
        foreach (array_chunk(array_map('strval', array_column($rows, 'pk_i_id')), 1000) as $keys) {
            Db::table(DB_TABLE_PREFIX . KeyValue::TABLE)->where('s_group', self::GROUP)->whereIn('s_key', $keys)->delete();
        }
    }

    /**
     * @param int[] $ids
     */
    private static function inSql(string $column, array $ids): string
    {
        return $column . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
    }

    private static function flag(mixed $value): bool
    {
        return $value === true || (string) $value === '1';
    }
}
