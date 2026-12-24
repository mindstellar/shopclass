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

namespace mindstellar\moderation;

use mindstellar\admin\review\ReviewQueue;
use mindstellar\listing\ListingStatus;
use mindstellar\listing\ListingStore;
use mindstellar\mail\CoreEmails;
use mindstellar\model\KeyValue;

/**
 * A listing waiting for approval keeps a marker in t_key_value until it goes live, with why it
 * waits as the row's state. When an admin made it live, the owner is told, once.
 */
final class ListingApproval
{
    public const GROUP = 'listing_approval';

    /** A new listing held for the admin. Old markers with no state are these too. */
    public const POST = 'post';

    /** A live listing whose edit is held for the admin. */
    public const EDIT = 'edit';

    /** A new listing waiting for its owner's e-mail confirmation. */
    public const VALIDATE = 'validate';

    /** Approved while it could not go live; settle() tells the owner when it does. The mark's value is why it waited. */
    public const APPROVED = 'approved';

    /** The states of a mark that does not keep its listing off. */
    public const NOT_WAITING = [self::VALIDATE, self::APPROVED];

    private function __construct()
    {
    }

    /**
     * Whether the mark `$alias`, a key-value row, keeps its listing off, in SQL. waits() and
     * ListingOffReasons ask the same of a state.
     */
    public static function waitingSql(string $alias): string
    {
        return '(' . $alias . '.s_state IS NULL OR ' . $alias . ".s_state NOT IN ('" . implode("', '", self::NOT_WAITING) . "'))";
    }

    /**
     * Note that a listing waits for approval, and why: self::POST, self::EDIT or self::VALIDATE.
     *
     * @throws \InvalidArgumentException on another reason
     */
    public static function await(int $id, string $why = self::POST): void
    {
        if (!in_array($why, [self::POST, self::EDIT, self::VALIDATE], true)) {
            throw new \InvalidArgumentException('A listing waits for a post, an edit or a validation.');
        }
        (new KeyValue())->set(self::GROUP, (string) $id, null, null, $why);
    }

    /** Why the listing waits, or null when it does not. */
    public static function why(int $id): ?string
    {
        $row = (new KeyValue())->get(self::GROUP, (string) $id);

        return $row === null ? null : ($row['state'] ?? self::POST);
    }

    /** Whether approving is all the listing needs: its post or edit is held for the admin, and it is not spam or unpaid. */
    public static function waits(int $id): bool
    {
        $row = ListingStore::find($id, ['b_enabled', 'b_active', 'b_spam', 'dt_first_pub_date']);

        return $row !== null && (int) $row['b_enabled'] === 0 && (int) $row['b_spam'] === 0 && !ListingStatus::isHeld($row)
            && in_array(self::why($id), [self::POST, self::EDIT], true);
    }

    /**
     * Whether the listing waits for an edit held at or after $since, a Unix time; any held edit
     * when $since is null.
     */
    public static function editWaitsSince(int $id, ?int $since): bool
    {
        $row = (new KeyValue())->get(self::GROUP, (string) $id);
        if ($row === null || $row['state'] !== self::EDIT) {
            return false;
        }

        return $since === null || $since <= ($row['updated'] ?? $row['created']);
    }

    /**
     * An admin approved a listing that cannot go live yet: its owner has not confirmed it, it is
     * marked as spam, or its category or its owner is off. It no longer waits, and settle() tells the owner when it is live.
     */
    public static function approveLater(int $id): void
    {
        $marks = new KeyValue();
        $mark  = $marks->get(self::GROUP, (string) $id);
        if ($mark !== null && !in_array($mark['state'], self::NOT_WAITING, true)) {
            $marks->set(self::GROUP, (string) $id, $mark['state'] ?? self::POST, null, self::APPROVED);
            ReviewQueue::getInstance()->changed('listing.held');
        }
    }

    /**
     * Drop the marker once the listing is live, whoever made it live, and tell the owner of an
     * approval given before. Runs on `activate_item`, `enable_item` and `item_spam_off`.
     *
     * @param int|string $id
     */
    public static function settle($id): void
    {
        $id  = (int) $id;
        $row = ListingStore::find($id, ['b_active', 'b_enabled', 'b_spam']);
        if ($row === null || !self::live($row)) {
            return;
        }
        $mark = (new KeyValue())->get(self::GROUP, (string) $id);
        if (self::drop($id) && $mark !== null && $mark['state'] === self::APPROVED) {
            self::approved($id, $mark['value'] ?? self::POST);
        }
    }

    /**
     * settle() for listings switched on with their category, which fires no hook for them.
     *
     * @param int[] $ids
     */
    public static function settleApproved(array $ids): void
    {
        foreach (ListingStore::offMarks($ids) as $id => $marks) {
            if (($marks[self::GROUP] ?? null) === self::APPROVED) {
                self::settle($id);
            }
        }
    }

    /** Drop the marker: the listing went live or an admin blocked it. Returns whether there was one. */
    public static function drop(int $id): bool
    {
        if ((new KeyValue())->delete(self::GROUP, (string) $id) === 0) {
            return false;
        }
        ReviewQueue::getInstance()->changed('listing.held');

        return true;
    }

    /**
     * An admin made a listing that waited for approval live: fire `item_approved` and e-mail the
     * owner while the owner switch and the moderation it waited for are on.
     *
     * @param string $why why() as read before the listing went live
     */
    public static function approved(int $id, string $why): void
    {
        $item = \Item::getInstance()->findByPrimaryKey($id);
        if (!is_array($item) || !self::live($item)) {
            return;
        }
        osc_run_hook('item_approved', $id);
        if ((self::moderated() || ($why === self::EDIT && osc_moderate_admin_edit())) && osc_notify_item_approved()) {
            CoreEmails::itemApproved($item);
        }
    }

    /** Whether new listings wait for an e-mail confirmation or for the admin. */
    public static function moderated(): bool
    {
        return osc_moderate_items() >= 0 || osc_moderate_admin_post();
    }

    /** @param array<string,mixed> $row */
    private static function live(array $row): bool
    {
        return (int) ($row['b_active'] ?? 0) === 1 && (int) ($row['b_enabled'] ?? 0) === 1 && (int) ($row['b_spam'] ?? 0) === 0;
    }
}
