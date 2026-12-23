<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\billing;

use mindstellar\base\Model;
use mindstellar\database\Db;
use mindstellar\listing\ListingStatus;

/**
 * What a user is entitled to: a quantity, a duration, or both, per feature.
 *
 * One row per (user, feature) is the working assumption throughout -- grant() merges
 * into it rather than appending, and the other readers all take the newest unexpired
 * match. An expired row is inert data left for purge() to clear; nothing here treats
 * it as current.
 *
 * @package mindstellar\billing
 */
final class EntitlementStore extends Model
{
    public const SOURCE_PURCHASE = 'purchase';
    public const SOURCE_GRANT    = 'grant';
    public const SOURCE_PLAN     = 'plan';
    public const SOURCE_DEFAULT  = 'default';

    /** Unprefixed table name. */
    protected const TABLE = 't_user_entitlement';

    /**
     * Grant $feature only when the user holds no row for it yet; false when one exists.
     * uq_user_feature refuses the second of two purchases sent at once, so a level like
     * extra photos cannot be stacked by a double click.
     *
     * @since 6.4.9
     */
    public static function grantOnce(int $userId, string $feature, ?int $quantity = null, string $source = self::SOURCE_PURCHASE): bool
    {
        $now = date('Y-m-d H:i:s');

        return Db::execute(
            'INSERT IGNORE INTO ' . self::tableName()
            . ' (fk_i_user_id, s_feature, i_quantity, dt_expiration, s_source, dt_date) VALUES (?, ?, ?, NULL, ?, ?)',
            array($userId, $feature, $quantity, $source, $now)
        ) === 1;
    }

    /**
     * Add to or extend a user's entitlement for $feature, creating the row if none
     * exists yet.
     *
     * A quantity adds to whatever the row already holds; unlimited (NULL) absorbs a
     * quantity grant and stays unlimited -- a buyer already holding "unlimited" is
     * never knocked down to a finite number by topping up. A duration extends
     * dt_expiration from whichever is later, now or the row's current expiry, so
     * buying more time while some remains is additive rather than a discount. A row
     * whose expiration is already NULL ("never") stays NULL -- a duration grant cannot
     * shorten a permanent entitlement into a time-limited one.
     *
     * One statement, not a read then a write: uq_user_feature on (fk_i_user_id,
     * s_feature) means the merge itself is what MySQL applies atomically, so two
     * concurrent purchases can no longer lose one to the other.
     *
     * @param int      $userId
     * @param string   $feature  Registered feature id
     * @param int|null $quantity Units to add; null grants unlimited
     * @param int|null $days     Days of validity to add; null leaves the expiry alone
     * @param string   $source   One of the SOURCE_* constants
     *
     * @return bool
     */
    public static function grant(
        int $userId,
        string $feature,
        ?int $quantity = null,
        ?int $days = null,
        string $source = self::SOURCE_PURCHASE
    ): bool {
        $now   = date('Y-m-d H:i:s');
        $table = self::tableName();

        $params = array(
            $userId,
            $feature,
            $quantity,
            $days !== null ? self::addDays($now, $days) : null,
            $source,
            $now,
        );

        $setParts = array();
        if ($quantity !== null) {
            $setParts[] = 'i_quantity = IF(i_quantity IS NULL, NULL, i_quantity + ?)';
            $params[]   = $quantity;
        }
        if ($days !== null) {
            // GREATEST(NULL, ?) is NULL in MySQL, so a permanent row (dt_expiration
            // already NULL) is left untouched by this assignment and stays NULL.
            // Otherwise extend from whichever is later, now or the row's current
            // expiry -- the same rule the docblock above describes, computed here
            // instead of read-then-written so it stays inside the one statement.
            $setParts[] = 'dt_expiration = DATE_ADD(GREATEST(dt_expiration, ?), INTERVAL ? DAY)';
            $params[]   = $now;
            $params[]   = $days;
        }
        if ($setParts === array()) {
            // A grant supplying neither quantity nor days still has to be valid SQL
            // and still has to insert a row when none exists; this no-op keeps the
            // statement legal without touching an existing row.
            $setParts[] = 'pk_i_id = pk_i_id';
        }

        Db::execute(
            'INSERT INTO ' . $table
            . ' (fk_i_user_id, s_feature, i_quantity, dt_expiration, s_source, dt_date)'
            . ' VALUES (?, ?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $setParts),
            $params
        );

        return true;
    }

    /**
     * Whether $userId currently holds $feature: an unexpired row with a positive or
     * unlimited (NULL) quantity.
     *
     * @param int    $userId
     * @param string $feature
     *
     * @return bool
     */
    public static function has(int $userId, string $feature): bool
    {
        $now = date('Y-m-d H:i:s');

        $row = self::table()
            ->where('fk_i_user_id', $userId)
            ->where('s_feature', $feature)
            ->whereRaw('(dt_expiration IS NULL OR dt_expiration > ?)', array($now))
            ->whereRaw('(i_quantity IS NULL OR i_quantity > 0)', array())
            ->first();

        return $row !== null;
    }

    /**
     * Remaining quantity for $feature, or -1 for unlimited. 0 when there is no
     * unexpired row at all.
     *
     * @param int    $userId
     * @param string $feature
     *
     * @return int
     */
    public static function quantity(int $userId, string $feature): int
    {
        $row = self::table()
            ->where('fk_i_user_id', $userId)
            ->where('s_feature', $feature)
            ->whereRaw('(dt_expiration IS NULL OR dt_expiration > ?)', array(date('Y-m-d H:i:s')))
            ->orderBy('pk_i_id', 'DESC')
            ->first();

        if ($row === null) {
            return 0;
        }

        return $row['i_quantity'] === null ? -1 : (int) $row['i_quantity'];
    }

    /**
     * Spend $n of $feature's quantity.
     *
     * The deduction is one conditional UPDATE, not a read followed by a write -- the
     * same reasoning as Wallet::debit(): two concurrent posts spending the last unit
     * cannot both succeed, because the second matches no row. Zero rows affected is a
     * normal "not enough" outcome the caller handles, not an exception.
     *
     * @param int    $userId
     * @param string $feature
     * @param int    $n Units to spend
     *
     * @return bool false when there is not enough quantity left
     */
    public static function consume(int $userId, string $feature, int $n = 1): bool
    {
        if ($n <= 0) {
            return true;
        }

        // A capacity feature is a ceiling that is read, not spent -- refuse before
        // touching a row at all, so a mistaken call (ours or a plugin's) cannot drain
        // one. A feature id with no registry entry cannot be checked this way and falls
        // through to the ordinary spend below.
        $registered = FeatureRegistry::getInstance()->get($feature);
        if ($registered !== null && $registered->getConsumes() === Feature::CONSUMES_CAPACITY) {
            return false;
        }

        $now   = date('Y-m-d H:i:s');
        $table = self::tableName();

        // LIMIT 1 because a user may hold more than one row for the same feature -- grant()
        // merges, but a plugin granting directly need not. Without it a single spend would
        // decrement every one of them. The soonest to expire goes first, so quantity that is
        // about to lapse is used before quantity that is not.
        $affected = Db::execute(
            'UPDATE ' . $table . ' SET i_quantity = i_quantity - ?'
            . ' WHERE fk_i_user_id = ? AND s_feature = ? AND i_quantity IS NOT NULL AND i_quantity >= ?'
            . ' AND (dt_expiration IS NULL OR dt_expiration > ?)'
            . ' ORDER BY dt_expiration IS NULL ASC, dt_expiration ASC, pk_i_id ASC LIMIT 1',
            array($n, $userId, $feature, $n, $now)
        );

        if ($affected > 0) {
            return true;
        }

        // The UPDATE above can never match a NULL quantity, so failing it does not
        // yet mean "insufficient" -- an unlimited row consumes nothing and reports
        // success. Nothing is written on this path, so there is no race to guard.
        return (bool) Db::scalar(
            'SELECT 1 FROM ' . $table
            . ' WHERE fk_i_user_id = ? AND s_feature = ? AND i_quantity IS NULL'
            . ' AND (dt_expiration IS NULL OR dt_expiration > ?) LIMIT 1',
            array($userId, $feature, $now)
        );
    }

    /**
     * The larger of $default and the largest i_quantity among $userId's unexpired
     * rows for $feature.
     *
     * A capacity entitlement can only ever RAISE a limit, never lower one: $default
     * is a floor, not merely a fallback for "no row at all". Without that floor, a
     * global cap of 20 plus a bought entitlement of 10 would leave the paying seller
     * with 10, and a global cap read as unlimited by the caller's own convention
     * would be capped outright by the upsell.
     *
     * Read-only: this never calls consume(), and a capacity row is not meant to be
     * spendable by anything else either -- it is a ceiling, checked on every read,
     * not a balance that runs out. A row with i_quantity IS NULL (unlimited) returns
     * -1 unconditionally (it already beats any finite $default); every caller MUST
     * treat -1 as unlimited rather than compare it numerically, or unlimited reads
     * as "less than everything."
     *
     * @param int    $userId
     * @param string $feature
     * @param int    $default Floor to fall back on when nothing is bought
     *
     * @return int the ceiling, or -1 for unlimited
     */
    public static function capacity(int $userId, string $feature, int $default = 0): int
    {
        $rows = self::table()
            ->where('fk_i_user_id', $userId)
            ->where('s_feature', $feature)
            ->whereRaw('(dt_expiration IS NULL OR dt_expiration > ?)', array(date('Y-m-d H:i:s')))
            ->get();

        if ($rows === array()) {
            return $default;
        }

        $best = null;
        foreach ($rows as $row) {
            if ($row['i_quantity'] === null) {
                return -1; // unlimited beats any finite quantity among the rest, and $default
            }
            $q    = (int) $row['i_quantity'];
            $best = $best === null ? $q : max($best, $q);
        }

        return max($best, $default);
    }

    /**
     * Raw entitlement rows for a user, newest first.
     *
     * @param int $userId
     *
     * @return array<int,array>
     */
    public static function forUser(int $userId): array
    {
        return self::table()
            ->where('fk_i_user_id', $userId)
            ->orderBy('pk_i_id', 'DESC')
            ->get();
    }

    /**
     * Delete every row whose expiration has passed. Rows with a NULL expiration are
     * permanent grants and are never touched here.
     *
     * @return int how many rows were purged
     */
    public static function purge(): int
    {
        return Db::execute(
            'DELETE FROM ' . self::tableName() . ' WHERE dt_expiration IS NOT NULL AND dt_expiration <= ?',
            array(date('Y-m-d H:i:s'))
        );
    }

    /**
     * How many listings $userId may hold live at once: the free tier
     * (osc_billing_free_live_listings()) plus whatever a listing.slot entitlement adds
     * on top (capacity() -- see its own docblock for why -1 there means unlimited and is
     * never folded into the arithmetic sum below).
     *
     * Returns -1 for unlimited, matching capacity()'s own sentinel and the billing-side
     * helpers built on it -- treat it that way, never compare it numerically. A free tier
     * of 0 or less with nothing bought is unlimited, which is what an install that never
     * set a cap reads back.
     *
     * The one place the ceiling is computed. withinFreeQuota() is the gate and
     * osc_user_listing_limit() is what a theme shows; both read it here so the number a
     * seller is told can never drift from the number they are held to.
     *
     * @param int $userId
     *
     * @return int the ceiling, or -1 for unlimited
     */
    public static function listingCeiling(int $userId): int
    {
        $bought = self::capacity($userId, 'listing.slot', 0);
        if ($bought === -1) {
            return -1; // -1 is unlimited -- never added to a finite ceiling below.
        }

        $limit = osc_billing_free_live_listings() + $bought;

        return $limit > 0 ? $limit : -1;
    }

    /**
     * Whether $userId is still inside the free listing quota: a slot model, measured
     * against listingCeiling().
     *
     * @param int  $userId
     * @param bool $current count the latest committed rows, as liveListings() does with it
     *
     * @return bool
     */
    public static function withinFreeQuota(int $userId, bool $current = false): bool
    {
        $ceiling = self::listingCeiling($userId);
        if ($ceiling === -1) {
            return true;
        }

        return self::liveListings($userId, $current) < $ceiling;
    }

    /**
     * Hold a user's row until the transaction ends, so two requests of one seller or buyer cannot
     * both take the last place under a limit. Call it inside a transaction, then count: listings
     * with liveListings(..., true), free orders with OrderStore::countForUser().
     */
    public static function lockSeller(int $userId): void
    {
        Db::scalar('SELECT pk_i_id FROM ' . DB_TABLE_PREFIX . 't_user WHERE pk_i_id = ? FOR UPDATE', array($userId));
    }

    /**
     * Whether $userId holds no more live listings than their ceiling allows. Unlike
     * withinFreeQuota() this allows being exactly at the ceiling: it gates actions on a
     * listing that is already live, such as a free bump.
     *
     * @param int $userId
     *
     * @return bool
     */
    public static function withinFreeCeiling(int $userId): bool
    {
        $ceiling = self::listingCeiling($userId);
        if ($ceiling === -1) {
            return true;
        }

        return self::liveListings($userId) <= $ceiling;
    }

    /**
     * How many of $userId's listings currently occupy a live-mode slot.
     *
     * A slot is claimed the moment a listing publishes and released only by
     * expiry or deletion -- deliberately NOT by moderation state. This method does
     * NOT exclude b_active = 0 (pending moderation) or b_enabled = 0
     * (admin-disabled): a seller who queued fifty ads awaiting approval would
     * otherwise pay for none of them right up until every one is approved at
     * once and floods the site. Counting them from the moment they are created
     * is what makes that impossible. b_spam is left uncounted for the same
     * reason -- a spam flag is a moderation state, not an expiry.
     *
     * "Not expired" reuses Item::liveConditions()'s own expiry test
     * (b_premium = 1 || dt_expiration >= now), so a featured listing is never
     * treated as expired here either, the same as everywhere else that predicate
     * is built. A deleted listing has no row at all, so it is never counted --
     * which is the whole point of a slot model: deletion frees the slot by
     * construction, with no sweep and no bookkeeping.
     *
     * A hidden listing with no dt_first_pub_date (not yet paid for, blocked meanwhile or not) is not
     * counted: it has not published, so it must not raise the price of the seller's next one.
     * A live row a plugin wrote without dt_first_pub_date still counts.
     *
     * Rides the plain fk_i_user_id index on t_item: the WHERE clause leads with
     * an equality match on it, narrowing to one seller's rows before the OR on
     * b_premium/dt_expiration is ever evaluated.
     *
     * @param int  $userId
     * @param bool $current read the latest committed rows (a locking read) rather than the
     *                      transaction's snapshot; for a caller holding lockSeller()
     *
     * @return int
     */
    public static function liveListings(int $userId, bool $current = false): int
    {
        return (int) Db::scalar(
            'SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . 't_item'
            . ' WHERE fk_i_user_id = ? AND NOT ' . ListingStatus::neverPublishedSql()
            . ' AND (b_premium = 1 OR dt_expiration >= ?)'
            . ($current ? ' LOCK IN SHARE MODE' : ''),
            array($userId, date('Y-m-d H:i:s'))
        );
    }

    /**
     * The one choke point ItemActions::add() consults. True immediately when billing
     * is off; otherwise true exactly when withinFreeQuota() is. The billing_can_publish
     * filter runs on every path, including the billing-off one, so a plugin can veto or
     * override either way. There is nothing to fall back on beyond the quota itself --
     * a listing.slot entitlement already raised the ceiling withinFreeQuota() checked,
     * so an answer of false here means the seller is at that ceiling, bought slots
     * included.
     *
     * @param int   $userId
     * @param array $ctx Passed through to the billing_can_publish filter
     * @param bool|null $withinFreeQuota The caller's own withinFreeQuota() answer,
     *                                    when it already has one -- ItemActions::add()
     *                                    needs that same COUNT for its own flash-error
     *                                    branch, and passing it here avoids running it
     *                                    twice per post. Null (the default) computes it
     *                                    here, so every other caller is unaffected.
     *
     * @return bool
     */
    public static function canPublish(int $userId, array $ctx = array(), ?bool $withinFreeQuota = null): bool
    {
        $allowed = !osc_billing_enabled() || ($withinFreeQuota ?? self::withinFreeQuota($userId));

        return (bool) osc_apply_filter('billing_can_publish', $allowed, $userId, $ctx);
    }

    /**
     * Add $days calendar days to a datetime.
     *
     * @param string $datetime
     * @param int    $days
     *
     * @return string
     */
    private static function addDays(string $datetime, int $days): string
    {
        // Calendar arithmetic, not $days * 86400: a 30-day grant made just before a
        // DST transition must still read as 30 calendar days later, not 720 raw
        // hours, or the expiry lands an hour off the moment the clocks change.
        return date('Y-m-d H:i:s', strtotime('+' . $days . ' days', strtotime($datetime)));
    }
}
