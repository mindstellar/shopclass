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

namespace mindstellar\billing;

/**
 * The one rule for who may see an order and act on it. An admin may see any order; the signed-in
 * user who owns it, or the holder of a guest order's key, may see it and pay or cancel it.
 */
final class OrderAccess
{
    private function __construct(private Order $order, private bool $view, private bool $act, private bool $link)
    {
    }

    /**
     * @param int    $userId the signed-in user, 0 for none; user id 0 never owns an order
     * @param string $key    the order key the visitor brought, '' for none
     */
    public static function of(Order $order, int $userId, bool $isAdmin, string $key = ''): self
    {
        $owner = $userId > 0 && $userId === $order->getUserId();
        $link  = !$owner && $key !== '' && OrderLink::opens($order, $key);

        return new self($order, $owner || $link || $isAdmin, $owner || $link, $link);
    }

    /**
     * The access to order $orderId of a visitor who may act on it, or null when the order is
     * missing or theirs neither by sign-in nor by $key. The caller holds the key with
     * OrderLink::grant() when byLink().
     *
     * @param int    $userId the signed-in user, 0 for none
     * @param string $key    the order key the visitor brought, '' for none
     */
    public static function resolve(int $orderId, int $userId, string $key = ''): ?self
    {
        $order  = $orderId > 0 ? OrderStore::find($orderId) : null;
        $access = $order === null ? null : self::of($order, $userId, false, $key);

        return $access !== null && $access->canAct() ? $access : null;
    }

    public function order(): Order
    {
        return $this->order;
    }

    public function canView(): bool
    {
        return $this->view;
    }

    /**
     * Whether the viewer may pay the order again, cancel it, or ask for anything on the buyer's behalf.
     */
    public function canAct(): bool
    {
        return $this->act;
    }

    /**
     * Whether the order's key let the visitor in, rather than a sign-in.
     */
    public function byLink(): bool
    {
        return $this->link;
    }
}
