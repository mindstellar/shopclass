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

    /** State of the mark of a listing a plugin refused to switch on: it reads as ADMIN, and is tried again. */
    public const REFUSED = 'refused';

    public const UNPAID     = 'unpaid';
    public const APPROVAL   = 'approval';
    public const ACCOUNT    = 'account';
    public const CATEGORY   = 'category';
    public const SPAM       = 'spam';
    public const VALIDATION = 'validation';
    public const ENDED      = 'ended';

    /** Read from the owner's row and the category's row; a listing comes back when they do. */
    public const PARENTS = [self::ACCOUNT, self::CATEGORY];

    public const ALL = [...self::BLOCKS, self::UNPAID, self::APPROVAL, ...self::PARENTS, self::SPAM, self::VALIDATION, self::ENDED];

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
                $why[] = self::VALIDATION;
            }
            if (!$unpaid && array_key_exists('dt_expiration', $row) && ListingStatus::isExpired($row, $now)) {
                $why[] = self::ENDED;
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

    /** Whether the listing's mark only says a plugin refused it. That is no block: a Block replaces it. */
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
     * Before a category or an owner goes off: give its listings that are already off for no
     * recorded reason the block mark, so they stay off when it comes back.
     *
     * @param string                $where on the listing `i`, from code
     * @param array<int,int|string> $args
     *
     * @throws \mindstellar\database\DbException
     */
    public static function keepOff(string $where, array $args): void
    {
        ListingStore::keepOff($where, $args);
    }

    /**
     * After a category or an owner comes back: its listings that are off with no reason left.
     *
     * @param string                $where on the listing `i`, from code
     * @param array<int,int|string> $args
     *
     * @param string                $index the t_item index $where reads by, from code
     *
     * @return int[] ids above $after, lowest first
     * @throws \mindstellar\database\DbException
     */
    public static function restorable(string $where, array $args, int $after, int $limit, string $index = ''): array
    {
        return ListingStore::restorable($where, $args, $after, $limit, $index);
    }

    /** A deleted listing: drop its marks. */
    public static function forget(int $id): void
    {
        $marks = new KeyValue();
        foreach ([self::GROUP, ListingStore::UNPAID_BLOCK, ListingApproval::GROUP] as $group) {
            $marks->delete($group, (string) $id);
        }
    }

    /** The admin text for a reason. */
    public static function label(string $reason): string
    {
        return match ($reason) {
            self::ADMIN      => __('Blocked'),
            self::REPORTS    => __('Hidden after reports'),
            self::KEYWORD    => __('Hidden by the keyword filter'),
            self::UNPAID     => __('Waiting for payment'),
            self::APPROVAL   => __('Waiting for approval'),
            self::ACCOUNT    => __('Off: the owner\'s account is blocked'),
            self::CATEGORY   => __('Off: its category is switched off'),
            self::SPAM       => __('Spam'),
            self::VALIDATION => __('Inactive'),
            self::ENDED      => __('Expired'),
            default          => throw new \InvalidArgumentException('Unknown reason ' . $reason . '.'),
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
            $why[] = in_array($marks[self::GROUP], self::BLOCKS, true) ? $marks[self::GROUP] : self::ADMIN;
        } elseif ($unpaidBlock) {
            $why[] = self::ADMIN;
        }
        if ($unpaidBlock || ListingStatus::isHeld($row)) {
            $why[] = self::UNPAID;
        }
        // An approval mark with the state "validate" only waits for the owner's e-mail.
        if (array_key_exists(ListingApproval::GROUP, $marks) && $marks[ListingApproval::GROUP] !== ListingApproval::VALIDATE) {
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

    private static function flag(mixed $value): bool
    {
        return $value === true || (string) $value === '1';
    }
}
