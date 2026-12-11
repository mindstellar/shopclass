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

use mindstellar\exception\BlockedException;
use mindstellar\exception\ConflictException;
use mindstellar\exception\NotFoundException;
use mindstellar\security\RateLimit;

/**
 * What a buyer may do to an order after placing it: pay again, or cancel. Every door (the API,
 * the web pages) calls these once OrderAccess::canAct() has said yes.
 */
final class OrderActions
{
    /** Payments a guest order's key may start in an hour, on the web page and the API together. */
    public const GUEST_PAYS_PER_HOUR = 20;

    private function __construct()
    {
    }

    /**
     * Refuse an order whose payment cannot be started again.
     *
     * @throws ConflictException
     */
    public static function mustBePayable(Order $order): void
    {
        if (!$order->canPayAgain()) {
            throw new ConflictException('Only a pending card order can be paid again.');
        }
    }

    /**
     * Ask the gateway again how to pay a pending card order whose payment page the buyer left.
     *
     * @throws ConflictException when the order cannot be paid again or its gateway gives no checkout
     * @throws NotFoundException when the order is gone
     */
    public static function payAgain(Order $order): CheckoutIntent
    {
        self::mustBePayable($order);
        // A new payment page gets a full hold, so the stock is not given back while the buyer pays.
        Billing::queueCardHold($order->getId());
        $order = self::reload($order);
        self::mustBePayable($order);
        $next = Billing::checkout($order);
        if ($next === null) {
            throw new ConflictException('That payment method is not available right now.');
        }

        return $next;
    }

    /**
     * payAgain() for the holder of a guest order's key, at most GUEST_PAYS_PER_HOUR times an hour
     * per order. The counter fails closed.
     *
     * @throws BlockedException over the limit
     * @throws ConflictException
     * @throws NotFoundException
     */
    public static function payAgainByLink(Order $order): CheckoutIntent
    {
        self::mustBePayable($order);
        if (!RateLimit::hit('guest_order_pay', (string) $order->getId(), self::GUEST_PAYS_PER_HOUR, 3600, false)) {
            throw BlockedException::rateLimit(_m('Too many payments started in an hour. Try again later.'), 3600 - time() % 3600);
        }

        return self::payAgain($order);
    }

    /**
     * Close a pending order paid outside the site (bank transfer, cash on delivery).
     *
     * @return Order the order as it is now
     * @throws ConflictException for any other order, or one already moved on
     * @throws NotFoundException when the order is gone
     */
    public static function cancelByBuyer(Order $order): Order
    {
        // Only the key's holder acts on a guest order here, so the history names the buyer.
        if ($order->isGuest()) {
            OrderHistory::actAs(OrderHistory::BY_BUYER, 0);
        }
        try {
            $cancelled = $order->buyerMayCancel() && OrderStore::cancel($order->getId(), Order::STATUS_PENDING);
        } finally {
            if ($order->isGuest()) {
                OrderHistory::actAs(null);
            }
        }
        if (!$cancelled) {
            throw new ConflictException('Only a pending bank transfer or cash on delivery order can be cancelled.');
        }

        return self::reload($order);
    }

    /**
     * @throws NotFoundException
     */
    private static function reload(Order $order): Order
    {
        return OrderStore::find($order->getId()) ?? throw new NotFoundException('No such order.');
    }
}
