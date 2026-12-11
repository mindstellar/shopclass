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

namespace mindstellar\billing\event;

use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;
use mindstellar\billing\ReturnRequest;
use mindstellar\event\Event;

/**
 * The buyer asked to return items of an order; fired once the request is stored.
 */
final class ReturnRequested extends Event
{
    private ?Order $order = null;

    public function __construct(private int $orderId, private int $userId, private int $n)
    {
    }

    public function orderId(): int
    {
        return $this->orderId;
    }

    /**
     * The order's user id; 0 for a guest order.
     */
    public function userId(): int
    {
        return $this->userId;
    }

    /**
     * The return's number on the order, counted from 1.
     */
    public function n(): int
    {
        return $this->n;
    }

    /**
     * The order as it is stored now, or null when it is gone.
     */
    public function order(): ?Order
    {
        return $this->order ??= OrderStore::find($this->orderId);
    }

    /**
     * The return as it is stored now, or null when it is gone.
     */
    public function request(): ?ReturnRequest
    {
        foreach ($this->order()?->returns() ?? array() as $return) {
            if ($return->n === $this->n) {
                return $return;
            }
        }

        return null;
    }
}
