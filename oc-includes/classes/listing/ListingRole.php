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

use mindstellar\model\KeyValue;

/**
 * The role a product was posted as in shop mode, kept in t_key_value. Only a holder posting as that same role may
 * change the product later.
 */
final class ListingRole
{
    public const GROUP = 'listing_role';

    private function __construct()
    {
    }

    public static function record(int $itemId, string $roleId): void
    {
        (new KeyValue())->set(self::GROUP, (string) $itemId, $roleId);
    }

    /** The role the listing was posted as, or null when it was not a role post. */
    public static function of(int $itemId): ?string
    {
        $value = (new KeyValue())->get(self::GROUP, (string) $itemId)['value'] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public static function forget(int $itemId): void
    {
        (new KeyValue())->delete(self::GROUP, (string) $itemId);
    }
}
