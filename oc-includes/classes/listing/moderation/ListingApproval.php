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

use mindstellar\listing\ListingStore;
use mindstellar\mail\CoreEmails;
use mindstellar\model\KeyValue;

/**
 * A listing's first approval: one posted to wait for moderation keeps a marker in t_key_value
 * until it first goes live. When an admin made it live, the owner is told, once.
 */
final class ListingApproval
{
    private const GROUP = 'listing_approval';

    /** How long a marker waits for an approval before the daily clean-up drops it. */
    private const TTL = 365 * 86400;

    private function __construct()
    {
    }

    /** Note that a new listing waits for moderation and has never been live. */
    public static function await(int $id): void
    {
        (new KeyValue())->set(self::GROUP, (string) $id, null, time() + self::TTL);
    }

    /** Whether the listing waits for its first approval. */
    public static function awaits(int $id): bool
    {
        return (new KeyValue())->get(self::GROUP, (string) $id) !== null;
    }

    /**
     * Drop the marker once the listing is live, whoever made it live. Runs on `activate_item` and `enable_item`.
     *
     * @param int|string $id
     */
    public static function settle($id): void
    {
        $id  = (int) $id;
        $row = ListingStore::find($id, ['b_active', 'b_enabled']);
        if ($row !== null && self::live($row)) {
            (new KeyValue())->delete(self::GROUP, (string) $id);
        }
    }

    /**
     * An admin made a listing that waited for its first approval live: fire `item_approved` and
     * e-mail the owner while moderation and the owner switch are on.
     */
    public static function approved(int $id): void
    {
        $item = \Item::getInstance()->findByPrimaryKey($id);
        if (!is_array($item) || !self::live($item)) {
            return;
        }
        osc_run_hook('item_approved', $id);
        if (self::moderated() && osc_notify_item_approved()) {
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
        return (int) ($row['b_active'] ?? 0) === 1 && (int) ($row['b_enabled'] ?? 0) === 1;
    }
}
