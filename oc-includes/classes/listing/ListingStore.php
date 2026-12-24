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

namespace mindstellar\listing;

use mindstellar\base\Model;
use mindstellar\database\Db;
use mindstellar\model\KeyValue;
use mindstellar\moderation\ListingApproval;

/**
 * Small t_item reads and writes for the listing services. The legacy Item model keeps
 * its own methods; ListingQuery holds the paged lists.
 */
final class ListingStore extends Model
{
    protected const TABLE = 't_item';

    private const ACCOUNT_BLOCK = 'account.blocked_listing';

    /** Key-value group of listings that were off on their own when their category was switched off. */
    public const KEPT_OFF = 'category.kept_off';

    /** Key-value group of listings an admin blocked while they waited for payment. */
    public const UNPAID_BLOCK = 'listing.unpaid_block';

    /**
     * One listing's columns, or null. With $lock the row is held (FOR UPDATE) until the
     * transaction ends.
     *
     * @param string[] $columns column names from code, never from input; '*' for all
     *
     * @return array<string,mixed>|null
     * @throws \mindstellar\database\DbException
     */
    public static function find(int $id, array $columns, bool $lock = false): ?array
    {
        if ($lock) {
            $list = implode(', ', array_map(static fn (string $c): string => $c === '*' ? '*' : '`' . str_replace('`', '', $c) . '`', $columns));

            return Db::selectOne('SELECT ' . $list . ' FROM ' . self::tableName() . ' WHERE pk_i_id = ? FOR UPDATE', [$id]);
        }

        return self::table()->select(...$columns)->where('pk_i_id', $id)->first();
    }

    /**
     * Lock a listing for a write: its t_item row, then its t_item_stats row, then its
     * t_item_variant rows by id. Take this before any plain SELECT in the transaction.
     *
     * @return array<string,mixed>|null the t_item row, or null when there is no such listing
     * @throws \mindstellar\database\DbException
     */
    public static function lockForWrite(int $id): ?array
    {
        $row = self::find($id, array('*'), true);
        if ($row === null) {
            return null;
        }
        ListingCounters::lockByItems(array($id));
        VariantStore::lockByItems(array($id));

        return $row;
    }

    /**
     * Lock a user's listings in primary key order.
     *
     * @return int[] the listing ids
     * @throws \mindstellar\database\DbException
     */
    public static function lockByUser(int $userId): array
    {
        $rows = Db::select('SELECT pk_i_id FROM ' . DB_TABLE_PREFIX . 't_item WHERE fk_i_user_id = ? ORDER BY pk_i_id FOR UPDATE', array($userId));

        return array_map('intval', array_column($rows, 'pk_i_id'));
    }

    /**
     * Record only listings that are live before the block. The account and its listings
     * are locked by the caller. A repeated block leaves earlier markers intact.
     *
     * @return int[] listings to disable
     */
    public static function markAccountBlock(int $userId): array
    {
        $rows = self::table()->select('pk_i_id')->where('fk_i_user_id', $userId)
            ->where('b_enabled', 1)->orderBy('pk_i_id')->get();
        if ($rows !== []) {
            Db::execute(
                'INSERT INTO ' . DB_TABLE_PREFIX . KeyValue::TABLE . ' (s_group, s_key, s_value, dt_created)'
                . ' SELECT ?, CAST(pk_i_id AS CHAR), ?, ? FROM ' . self::tableName()
                . ' WHERE fk_i_user_id = ? AND b_enabled = 1'
                . ' ON DUPLICATE KEY UPDATE s_value = ?',
                [self::ACCOUNT_BLOCK, (string) $userId, gmdate('Y-m-d H:i:s'), $userId, (string) $userId]
            );
        }

        return array_map('intval', array_column($rows, 'pk_i_id'));
    }

    /**
     * Consume the markers in the caller's transaction. A reassigned listing cannot
     * inherit a previous owner's permission to restore it.
     *
     * @return int[] listings to enable
     */
    public static function releaseAccountBlock(int $userId): array
    {
        $join = ' FROM ' . self::tableName() . ' i JOIN ' . DB_TABLE_PREFIX . KeyValue::TABLE . ' k'
            . ' ON k.s_group = ? AND k.s_key = CAST(i.pk_i_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_bin'
            . ' WHERE i.fk_i_user_id = ? AND k.s_value = ?';
        $params = [self::ACCOUNT_BLOCK, $userId, (string) $userId];
        $rows = Db::select('SELECT i.pk_i_id, i.b_enabled' . $join . ' ORDER BY i.pk_i_id', $params);
        if ($rows !== []) {
            Db::execute('DELETE k' . $join, $params);
        }

        $hidden = array_filter($rows, static fn (array $row): bool => !(int) $row['b_enabled']);

        return array_map('intval', array_column($hidden, 'pk_i_id'));
    }

    /** Retry this listing on the next unblock of the same owner. */
    public static function keepAccountBlock(int $itemId, int $userId): void
    {
        (new KeyValue())->set(self::ACCOUNT_BLOCK, (string) $itemId, (string) $userId);
    }

    public static function blockedByAccount(int $itemId): bool
    {
        return (new KeyValue())->get(self::ACCOUNT_BLOCK, (string) $itemId) !== null;
    }

    /** An independent moderation decision supersedes the account block. */
    public static function forgetAccountBlock(int $itemId): bool
    {
        return (new KeyValue())->delete(self::ACCOUNT_BLOCK, (string) $itemId) > 0;
    }

    /**
     * Mark a listing that waits for payment as blocked. b_active = 1 stops the row from reading as unpaid, and it
     * has no deadline until releaseUnpaidBlock().
     */
    public static function markUnpaidBlock(int $itemId): void
    {
        (new KeyValue())->set(self::UNPAID_BLOCK, (string) $itemId, null);
        self::table()->where('pk_i_id', $itemId)->update(['b_active' => 1, 'dt_expiration' => '9999-12-31 23:59:59']);
    }

    /** Whether an admin blocked the listing while it waited for payment. */
    public static function blockedUnpaid(int $itemId): bool
    {
        return (new KeyValue())->get(self::UNPAID_BLOCK, (string) $itemId) !== null;
    }

    /** Make a listing blockedUnpaid() names wait for payment again, until $deadline; false for any other. */
    public static function releaseUnpaidBlock(int $itemId, string $deadline): bool
    {
        if (!self::forgetUnpaidBlock($itemId)) {
            return false;
        }
        self::table()->where('pk_i_id', $itemId)->update(['b_active' => 0, 'dt_expiration' => $deadline]);

        return true;
    }

    /** Whether there was a mark to forget. */
    public static function forgetUnpaidBlock(int $itemId): bool
    {
        return (new KeyValue())->delete(self::UNPAID_BLOCK, (string) $itemId) > 0;
    }

    /**
     * The marks that can keep these listings off, by listing id: key-value group => state.
     *
     * @param int[] $ids
     *
     * @return array<int,array<string,?string>>
     * @throws \mindstellar\database\DbException
     */
    public static function offMarks(array $ids): array
    {
        if ($ids === array()) {
            return array();
        }
        $rows = Db::table(DB_TABLE_PREFIX . KeyValue::TABLE)->select('s_group', 's_key', 's_state')
            ->whereIn('s_group', array(ListingOffReasons::GROUP, self::UNPAID_BLOCK, ListingApproval::GROUP))
            ->whereIn('s_key', array_map('strval', $ids))
            ->get();
        $marks = array();
        foreach ($rows as $row) {
            $marks[(int) $row['s_key']][(string) $row['s_group']] = $row['s_state'] === null ? null : (string) $row['s_state'];
        }

        return $marks;
    }

    /** Listings `i` with their category `c` and owner `u`, for unexplainedSql(). */
    private static function withParentsSql(): string
    {
        return self::tableName() . ' i JOIN ' . DB_TABLE_PREFIX . 't_category c ON c.pk_i_id = i.fk_i_category_id'
            . ' LEFT JOIN ' . DB_TABLE_PREFIX . 't_user u ON u.pk_i_id = i.fk_i_user_id';
    }

    /**
     * Off with no reason on record: not waiting for payment, no block or approval mark, and the
     * category and the owner are on. This is the row ListingOffReasons::of() reads as an admin block.
     */
    private static function unexplainedSql(): string
    {
        // One primary key lookup per group.
        $mark = static fn (string $group, string $and = ''): string => ' AND NOT EXISTS (SELECT 1 FROM ' . DB_TABLE_PREFIX . KeyValue::TABLE . ' k'
            . " WHERE k.s_group = '" . $group . "' AND k.s_key = CAST(i.pk_i_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_bin" . $and . ')';

        return 'i.b_enabled = 0 AND NOT ' . ListingStatus::heldSql('i.')
            . ' AND c.b_enabled = 1 AND (u.pk_i_id IS NULL OR (u.b_enabled = 1 AND u.b_active = 1))'
            . $mark(ListingOffReasons::GROUP) . $mark(self::UNPAID_BLOCK)
            . $mark(ListingApproval::GROUP, " AND (k.s_state IS NULL OR k.s_state <> '" . ListingApproval::VALIDATE . "')");
    }

    /**
     * Give the listings that are off with no reason on record a block mark, and drop the mark of
     * those that are on. Call it before their category or owner is switched off.
     *
     * @param string $where on the listing `i`
     * @param array<int,int|string> $args
     *
     * @throws \mindstellar\database\DbException
     */
    public static function keepOff(string $where, array $args): void
    {
        $marks = DB_TABLE_PREFIX . KeyValue::TABLE;
        Db::execute(
            'DELETE k FROM ' . $marks . ' k JOIN ' . self::tableName() . ' i'
            . ' ON k.s_key = CAST(i.pk_i_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_bin'
            . ' WHERE k.s_group = ? AND i.b_enabled = 1 AND (' . $where . ')',
            array_merge(array(ListingOffReasons::GROUP), $args)
        );
        Db::execute(
            'INSERT IGNORE INTO ' . $marks . ' (s_group, s_key, s_state, dt_created)'
            . ' SELECT ?, CAST(i.pk_i_id AS CHAR), ?, ? FROM ' . self::withParentsSql()
            . ' WHERE ' . self::unexplainedSql() . ' AND (' . $where . ')',
            array_merge(array(ListingOffReasons::GROUP, ListingOffReasons::ADMIN, gmdate('Y-m-d H:i:s')), $args)
        );
    }

    /**
     * Listings that are off with no reason left, after their category or owner came back.
     *
     * @param string $where on the listing `i`
     * @param array<int,int|string> $args
     *
     * @return int[] ids above $after, lowest first
     * @throws \mindstellar\database\DbException
     */
    public static function restorable(string $where, array $args, int $after, int $limit): array
    {
        $rows = Db::select(
            'SELECT i.pk_i_id FROM ' . self::withParentsSql() . ' WHERE ' . self::unexplainedSql() . ' AND (' . $where . ')'
            . ' AND i.pk_i_id > ? ORDER BY i.pk_i_id LIMIT ' . max(1, $limit),
            array_merge($args, array($after))
        );

        return array_map('intval', array_column($rows, 'pk_i_id'));
    }

    /**
     * Lock the guest listings posted with this e-mail in primary key order.
     *
     * @return int[] the listing ids
     * @throws \mindstellar\database\DbException
     */
    public static function lockGuest(string $email): array
    {
        $rows = Db::select('SELECT pk_i_id FROM ' . DB_TABLE_PREFIX . 't_item WHERE s_contact_email = ? AND fk_i_user_id IS NULL ORDER BY pk_i_id FOR UPDATE', array($email));

        return array_map('intval', array_column($rows, 'pk_i_id'));
    }

    /**
     * The listing's owner, 0 for a guest listing or no listing.
     *
     * @throws \mindstellar\database\DbException
     */
    public static function ownerId(int $id): int
    {
        return (int) Db::scalar('SELECT fk_i_user_id FROM ' . self::tableName() . ' WHERE pk_i_id = ?', array($id));
    }

    /**
     * Listing titles by id in one read: the locale's own title, else the first locale that has one.
     * An id with no title is left out.
     *
     * @param int[]       $ids
     * @param string|null $locale defaults to the visitor's locale
     *
     * @return array<int,string>
     * @throws \mindstellar\database\DbException
     */
    public static function titles(array $ids, ?string $locale = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $locale ??= (string) osc_current_user_locale();
        $rows     = Db::table(DB_TABLE_PREFIX . 't_item_description')
            ->select('fk_i_item_id', 'fk_c_locale_code', 's_title')
            ->whereIn('fk_i_item_id', $ids)
            ->get();
        $titles = [];
        $own    = [];
        foreach ($rows as $row) {
            $title = (string) $row['s_title'];
            $id    = (int) $row['fk_i_item_id'];
            if ($title === '') {
                continue;
            }
            if ((string) $row['fk_c_locale_code'] === $locale) {
                $own[$id] = $title;
            } elseif (!isset($titles[$id])) {
                $titles[$id] = $title;
            }
        }

        return $own + $titles;
    }

    /**
     * What an inbox row needs from each listing, in one read. A listing that is gone is left out.
     * "live" is true when visitors can see it.
     *
     * @param int[] $ids
     *
     * @return array<int,array{price:?int,currency:?string,live:bool}>
     * @throws \mindstellar\database\DbException
     */
    public static function cards(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $rows = self::table()
            ->select('pk_i_id', 'i_price', 'fk_c_currency_code', 'b_enabled', 'b_active', 'b_spam', 'b_premium', 'dt_expiration', 'dt_first_pub_date')
            ->whereIn('pk_i_id', $ids)
            ->get();
        $cards = [];
        foreach ($rows as $row) {
            $cards[(int) $row['pk_i_id']] = [
                'price'    => $row['i_price'] === null ? null : (int) $row['i_price'],
                'currency' => $row['fk_c_currency_code'] === null ? null : (string) $row['fk_c_currency_code'],
                'live'     => ListingStatus::isLive($row),
            ];
        }

        return $cards;
    }

    /**
     * The columns a premium change decides on, or null. $lock holds the row (FOR UPDATE) until the
     * transaction ends.
     *
     * @return array<string,mixed>|null
     * @throws \mindstellar\database\DbException
     */
    public static function premiumState(int $id, bool $lock = false): ?array
    {
        return Db::selectOne(
            'SELECT b_premium, dt_premium_expiration, b_enabled, b_active, b_spam, dt_expiration FROM '
            . self::tableName() . ' WHERE pk_i_id = ?' . ($lock ? ' FOR UPDATE' : ''),
            array($id)
        );
    }

    /**
     * @return int rows changed
     * @throws \mindstellar\database\DbException
     */
    public static function setPubDate(int $id, string $at): int
    {
        return self::table()->where('pk_i_id', $id)->update(['dt_pub_date' => $at]);
    }

    /**
     * Dated premium upgrades that ended by $now.
     *
     * @return array<int,array<string,mixed>>
     * @throws \mindstellar\database\DbException
     */
    public static function endedPremium(string $now): array
    {
        return Db::select(
            'SELECT pk_i_id, b_enabled, b_active, b_spam, b_premium, dt_expiration FROM ' . self::tableName()
            . ' WHERE b_premium = 1 AND dt_premium_expiration IS NOT NULL AND dt_premium_expiration <= ?',
            array($now)
        );
    }

    /**
     * Whether the listing's delete job, ListingHoldJobs::EXPIRE, is queued; binds one value, the job type. The id
     * is cast to ascii_bin, as s_unique is, so the two compare without a collation error.
     */
    private static function holdJobSql(string $id): string
    {
        return 'EXISTS (SELECT 1 FROM ' . DB_TABLE_PREFIX . 't_job_queue j'
            . ' WHERE j.s_type = ? AND j.s_unique = CAST(' . $id . ' AS CHAR CHARACTER SET ascii) COLLATE ascii_bin)';
    }

    /**
     * Listings held for payment whose deadline passed before $before and whose delete job is
     * still queued, oldest id first.
     *
     * @return array<int,array<string,mixed>> pk_i_id and s_secret of each
     * @throws \mindstellar\database\DbException
     */
    public static function heldPast(string $before, int $limit): array
    {
        return Db::select(
            'SELECT i.pk_i_id, i.s_secret FROM ' . self::tableName() . ' i'
            . ' WHERE ' . ListingStatus::heldSql('i.') . ' AND i.dt_expiration < ?'
            . ' AND ' . self::holdJobSql('i.pk_i_id')
            . ' ORDER BY i.pk_i_id LIMIT ' . $limit,
            array($before, ListingHoldJobs::EXPIRE)
        );
    }

    /**
     * End a premium upgrade whose date passed by $now. A listing renewed meanwhile keeps it.
     *
     * @return bool whether it was ended
     * @throws \mindstellar\database\DbException
     */
    public static function endPremium(int $id, string $now): bool
    {
        return self::table()
            ->where('pk_i_id', $id)
            ->where('b_premium', 1)
            ->where('dt_premium_expiration', '<=', $now)
            ->update(array('b_premium' => 0, 'dt_premium_expiration' => null)) > 0;
    }

    /**
     * @param int[] $categoryIds
     *
     * @throws \mindstellar\database\DbException
     */
    public static function countInCategories(array $categoryIds): int
    {
        return self::table()->whereIn('fk_i_category_id', $categoryIds)->count();
    }

    /**
     * Live listings in these categories that would end at once with an end date $days after
     * publishing. Premium listings never end, so they are left out.
     *
     * @param int[] $categoryIds
     *
     * @throws \mindstellar\database\DbException
     */
    public static function countEndingInCategories(array $categoryIds, int $days, ?int $now = null): int
    {
        $at = date('Y-m-d H:i:s', $now ?? time());

        return ListingStatus::condition(self::table()->whereIn('fk_i_category_id', $categoryIds), [ListingStatus::ACTIVE], $now)
            ->whereRaw('b_premium = 0 AND DATE_ADD(dt_pub_date, INTERVAL ? DAY) <= ?', [$days, $at])
            ->count();
    }

    /**
     * Before these categories are switched off, note the listings in them that are off on their
     * own (a category that is still on), so switching the categories back on leaves them off.
     *
     * @param int[] $categoryIds
     *
     * @throws \mindstellar\database\DbException
     */
    public static function rememberOffInCategories(array $categoryIds): void
    {
        $ids = array_values(array_map('intval', $categoryIds));
        if ($ids === array()) {
            return;
        }
        self::markKeptOff(
            'c.b_enabled = 1 AND i.b_enabled = 0 AND i.fk_i_category_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            $ids
        );
    }

    /**
     * @param string $where on the listing `i` and its category `c`
     * @param int[]  $args
     *
     * @return int how many were not marked before
     */
    private static function markKeptOff(string $where, array $args): int
    {
        return Db::execute(
            'INSERT IGNORE INTO ' . DB_TABLE_PREFIX . KeyValue::TABLE . ' (s_group, s_key, s_value, dt_created)'
            . ' SELECT ?, CAST(i.pk_i_id AS CHAR), NULL, ? FROM ' . self::tableName() . ' i'
            . ' JOIN ' . DB_TABLE_PREFIX . 't_category c ON c.pk_i_id = i.fk_i_category_id WHERE ' . $where,
            array_merge(array(self::KEPT_OFF, gmdate('Y-m-d H:i:s')), $args)
        );
    }

    /** Whether the listing is off only because this category is, so it goes live again with it. */
    public static function hiddenByCategory(int $itemId, int $categoryId): bool
    {
        return (int) Db::scalar('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . 't_category WHERE pk_i_id = ? AND b_enabled = 0', array($categoryId)) === 1
            && (new KeyValue())->get(self::KEPT_OFF, (string) $itemId) === null;
    }

    /**
     * Leave this listing off when its switched-off category comes back; nothing when the category is on.
     *
     * @return bool whether the listing is marked now and was not before
     */
    public static function keepOffWithCategory(int $itemId): bool
    {
        return self::markKeptOff('c.b_enabled = 0 AND i.pk_i_id = ?', array($itemId)) > 0;
    }

    public static function forgetKeptOff(int $itemId): void
    {
        (new KeyValue())->delete(self::KEPT_OFF, (string) $itemId);
    }

    /**
     * @deprecated 7.2 Use ListingService::enableInCategories().
     * @param int[] $categoryIds
     */
    public static function enableInCategories(array $categoryIds): void
    {
        ListingService::enableInCategories($categoryIds);
    }

    /**
     * Restoring a category skips listings that were already disabled. Direct bulk enables include them. Neither
     * takes a listing that is not paid for.
     *
     * @param int[] $categoryIds
     * @return list<int>
     */
    public static function disabledInCategories(array $categoryIds, bool $restore, int $after, int $limit): array
    {
        $in = implode(',', array_fill(0, count($categoryIds), '?'));
        $where = 'i.b_enabled = 0 AND i.fk_i_category_id IN (' . $in . ')'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . DB_TABLE_PREFIX . KeyValue::TABLE
            . ' u WHERE u.s_group = ? AND CAST(u.s_key AS UNSIGNED) = i.pk_i_id)'
            . ' AND NOT (' . ListingStatus::heldSql('i.') . ' AND ' . self::holdJobSql('i.pk_i_id') . ')';
        $args  = array_merge(array_values($categoryIds), array(self::UNPAID_BLOCK, ListingHoldJobs::EXPIRE));
        if ($restore) {
            $where .= ' AND NOT EXISTS (SELECT 1 FROM ' . DB_TABLE_PREFIX . KeyValue::TABLE
                . ' k WHERE k.s_group = ? AND CAST(k.s_key AS UNSIGNED) = i.pk_i_id)';
            $args[] = self::KEPT_OFF;
        }
        $args[] = $after;
        $rows = Db::select(
            'SELECT i.pk_i_id FROM ' . self::tableName() . ' i WHERE ' . $where
            . ' AND i.pk_i_id > ? ORDER BY i.pk_i_id LIMIT ' . $limit,
            $args
        );

        return array_map('intval', array_column($rows, 'pk_i_id'));
    }

    /**
     * @param int[] $ids
     * @param int[] $categoryIds
     */
    public static function enableListings(array $ids, array $categoryIds): void
    {
        if ($ids) {
            self::table()->whereIn('pk_i_id', $ids)->whereIn('fk_i_category_id', $categoryIds)
                ->where('b_enabled', 0)->update(['b_enabled' => 1]);
        }
    }

    /** @param int[] $categoryIds */
    public static function forgetCategoryBlock(array $categoryIds): void
    {
        $in = implode(',', array_fill(0, count($categoryIds), '?'));
        Db::execute(
            'DELETE k FROM ' . DB_TABLE_PREFIX . KeyValue::TABLE . ' k JOIN ' . self::tableName() . ' i ON CAST(k.s_key AS UNSIGNED) = i.pk_i_id'
            . ' WHERE k.s_group = ? AND i.fk_i_category_id IN (' . $in . ')',
            array_merge(array(self::KEPT_OFF), array_values($categoryIds))
        );
    }

    /**
     * The first $limit listing ids above $after in these categories, lowest first.
     *
     * @param int[] $categoryIds
     * @param bool  $published leave out listings that never went live, whose date is their time to pay
     *
     * @return array<int,array<string,mixed>> rows with pk_i_id
     * @throws \mindstellar\database\DbException
     */
    public static function idsInCategories(array $categoryIds, int $limit, int $after = 0, bool $published = false): array
    {
        $query = self::table()
            ->select('pk_i_id')
            ->whereIn('fk_i_category_id', $categoryIds)
            ->where('pk_i_id', '>', $after)
            ->orderBy('pk_i_id', 'ASC')
            ->limit($limit);
        if ($published) {
            $query = $query->whereRaw('NOT ' . ListingStatus::neverPublishedSql());
        }

        return $query->get();
    }

    /**
     * The listing's t_item_location row, or null. $lock locks it (FOR UPDATE) until the transaction ends.
     *
     * @return array<string,mixed>|null
     * @throws \mindstellar\database\DbException
     */
    public static function location(int $id, bool $lock = false): ?array
    {
        if ($lock) {
            return Db::selectOne('SELECT * FROM ' . DB_TABLE_PREFIX . 't_item_location WHERE fk_i_item_id = ? FOR UPDATE', [$id]);
        }

        return Db::table(DB_TABLE_PREFIX . 't_item_location')->where('fk_i_item_id', $id)->first();
    }

    /**
     * Set the point distance search uses for one listing: its own map position, else its
     * city centre, else its region centre. The map position itself is left as it is.
     *
     * @throws \mindstellar\database\DbException
     */
    public static function stampPoint(int $itemId): void
    {
        Db::execute(self::pointSql() . ' WHERE l.fk_i_item_id = ?', array($itemId));
    }

    /**
     * Set the point of up to $batch listings after $afterId.
     *
     * @return int the last listing id done, or 0 when none was left
     * @throws \mindstellar\database\DbException
     */
    public static function refreshPoints(int $afterId, int $batch): int
    {
        $last = Db::select(
            'SELECT MAX(fk_i_item_id) AS m FROM (SELECT fk_i_item_id FROM ' . DB_TABLE_PREFIX . 't_item_location'
            . ' WHERE fk_i_item_id > ? ORDER BY fk_i_item_id LIMIT ' . max(1, $batch) . ') AS batch',
            array($afterId)
        );
        $lastId = (int) ($last[0]['m'] ?? 0);
        if ($lastId > 0) {
            Db::execute(self::pointSql() . ' WHERE l.fk_i_item_id > ? AND l.fk_i_item_id <= ?', array($afterId, $lastId));
        }

        return $lastId;
    }

    private static function pointSql(): string
    {
        $p      = DB_TABLE_PREFIX;
        $exact  = 'l.d_coord_lat IS NOT NULL AND l.d_coord_lat <> 0 AND l.d_coord_long IS NOT NULL AND l.d_coord_long <> 0';
        $city   = 'c.d_coord_lat IS NOT NULL AND c.d_coord_lat <> 0 AND c.d_coord_long IS NOT NULL AND c.d_coord_long <> 0';
        $region = 'r.d_coord_lat IS NOT NULL AND r.d_coord_lat <> 0 AND r.d_coord_long IS NOT NULL AND r.d_coord_long <> 0';

        return 'UPDATE ' . $p . 't_item_location l'
            . ' LEFT JOIN ' . $p . 't_city c ON c.pk_i_id = l.fk_i_city_id'
            . ' LEFT JOIN ' . $p . 't_region r ON r.pk_i_id = l.fk_i_region_id'
            . " SET l.e_geo_precision = CASE WHEN $exact THEN 'exact' WHEN $city THEN 'city' WHEN $region THEN 'region' ELSE NULL END,"
            . " l.d_geo_lat = CASE WHEN $exact THEN l.d_coord_lat WHEN $city THEN c.d_coord_lat WHEN $region THEN r.d_coord_lat ELSE NULL END,"
            . " l.d_geo_long = CASE WHEN $exact THEN l.d_coord_long WHEN $city THEN c.d_coord_long WHEN $region THEN r.d_coord_long ELSE NULL END";
    }

    /**
     * Ids after $afterId of enabled, non-spam listings with a street address and no map position
     * of their own, oldest first.
     *
     * @return int[]
     * @throws \mindstellar\database\DbException
     */
    public static function withoutPosition(int $afterId, int $limit): array
    {
        $rows = Db::select(
            'SELECT l.fk_i_item_id FROM ' . DB_TABLE_PREFIX . 't_item_location l JOIN ' . self::tableName() . ' i ON i.pk_i_id = l.fk_i_item_id'
            . ' WHERE l.fk_i_item_id > ? AND TRIM(l.s_address) <> \'\' AND i.b_enabled = 1 AND i.b_spam = 0'
            . ' AND (l.d_coord_lat IS NULL OR l.d_coord_lat = 0 OR l.d_coord_long IS NULL OR l.d_coord_long = 0)'
            . ' ORDER BY l.fk_i_item_id LIMIT ' . max(1, $limit),
            array($afterId)
        );

        return array_map(static fn (array $row): int => (int) $row['fk_i_item_id'], $rows);
    }

    /**
     * Store looked-up coordinates, unless the listing got its own in the meantime.
     *
     * @return int rows changed
     * @throws \mindstellar\database\DbException
     */
    public static function setCoordinates(int $id, float $lat, float $lng): int
    {
        $changed = Db::execute(
            'UPDATE ' . DB_TABLE_PREFIX . 't_item_location SET d_coord_lat = ?, d_coord_long = ? WHERE fk_i_item_id = ?'
            . ' AND (d_coord_lat IS NULL OR d_coord_lat = 0 OR d_coord_long IS NULL OR d_coord_long = 0)',
            array($lat, $lng, $id)
        );
        if ($changed > 0) {
            self::stampPoint($id);
        }

        return $changed;
    }

    /**
     * Whether any listing is priced in this currency.
     *
     * @throws \mindstellar\database\DbException
     */
    public static function usesCurrency(string $code): bool
    {
        return self::table()->where('fk_c_currency_code', $code)->count() > 0;
    }

    /**
     * How many listings are priced in each currency, by upper-cased code. One grouped read on
     * the currency index.
     *
     * @return array<string,int>
     * @throws \mindstellar\database\DbException
     */
    public static function countByCurrency(): array
    {
        $counts = [];
        $rows   = self::table()
            ->select('fk_c_currency_code')
            ->selectRaw('COUNT(*) AS n')
            ->whereNotNull('fk_c_currency_code')
            ->groupBy('fk_c_currency_code')
            ->get();
        foreach ($rows as $row) {
            $code          = strtoupper((string) $row['fk_c_currency_code']);
            $counts[$code] = ($counts[$code] ?? 0) + (int) $row['n'];
        }

        return $counts;
    }
}
