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

use mindstellar\auth\Actor;

/**
 * What a seller's row says and offers for a listing that is off. Listeners of the listing_row_badges and
 * listing_row_actions filters, so a theme that draws its own rows gets it too.
 */
final class SellerRow
{
    /** @var array<int,string[]> by listing id, for the list being drawn */
    private static array $reasons = [];

    /**
     * @param array<string,mixed>      $badges
     * @param array<string,mixed>|null $item   the t_item row
     *
     * @return array<string,mixed>
     */
    public static function badges(mixed $badges, ?array $item): mixed
    {
        if (!isset($badges['status']) || !self::isOff($item)) {
            return $badges;
        }
        $why = self::reasons($item);
        if (ListingOffReasons::hasBlock($why)) {
            return $badges;
        }
        if (in_array(ListingOffReasons::APPROVAL, $why, true)) {
            $badges['status'] = ['label' => _m('Awaiting review'), 'class' => 'pending'];
        } elseif (in_array(ListingOffReasons::CATEGORY, $why, true)) {
            $badges['status'] = ['label' => _m('Not shown: its category is switched off'), 'class' => 'pending'];
        }

        return $badges;
    }

    /**
     * Drop Edit where the save would be refused.
     *
     * @param array<string,mixed>      $actions
     * @param array<string,mixed>|null $item    the t_item row
     *
     * @return array<string,mixed>
     */
    public static function actions(mixed $actions, ?array $item): mixed
    {
        if (isset($actions['edit']) && self::isOff($item)
            && ListingPolicy::mayEdit((int) $item['pk_i_id'], Actor::visitor(), $item, self::reasons($item)) === ListingPolicy::BLOCKED) {
            unset($actions['edit']);
        }

        return $actions;
    }

    /**
     * @param array<string,mixed>|null $item
     */
    private static function isOff(?array $item): bool
    {
        return isset($item['pk_i_id'], $item['b_enabled']) && (int) $item['b_enabled'] !== 1;
    }

    /**
     * Read once for the whole list the page shows, not per row.
     *
     * @param array<string,mixed> $item
     *
     * @return string[]
     */
    private static function reasons(array $item): array
    {
        $id = (int) $item['pk_i_id'];
        if (!isset(self::$reasons[$id])) {
            $listed        = array_filter((array) \View::getInstance()->_get('items'), static fn (mixed $row): bool => is_array($row) && self::isOff($row));
            self::$reasons = ListingOffReasons::among([...array_values($listed), $item]);
        }

        return self::$reasons[$id];
    }
}
