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

namespace mindstellar\billing;

/**
 * Whether the buyer may ask to return items of an order now, until when, and how many units of
 * each line. Reads only.
 */
final class ReturnPolicy
{
    /** Days the buyer has to ask, from delivery or else the last parcel; 0 keeps returns off. */
    public const DAYS_PREF = 'billing_return_days';

    /** What the buyer is told to do once the shop accepts, such as the return address. */
    public const NOTE_PREF = 'billing_return_note';

    public const MAX_DAYS = 365;

    /** Returns one order may have in all. */
    public const MAX_RETURNS = 10;

    /**
     * @param array<int,int> $lines
     */
    private function __construct(private string $why, private ?int $until, private array $lines)
    {
    }

    /**
     * Returns are on: a shop, with days set.
     */
    public static function enabled(): bool
    {
        return osc_is_shop_mode() && osc_billing_enabled() && self::days() > 0;
    }

    /**
     * Whether the buyer sees the order's returns: returns are on, or one is still open, which stays
     * in view with its withdraw and instructions after returns are switched off.
     */
    public static function shown(Order $order): bool
    {
        return self::enabled() || (osc_is_shop_mode() && osc_billing_enabled() && $order->openReturn() !== null);
    }

    public static function days(): int
    {
        return min(self::MAX_DAYS, osc_get_int_preference(self::DAYS_PREF, 0, 0));
    }

    /**
     * @param list<Document>|null $documents The order's documents when already loaded
     * @param int|null            $now       Unix time; null is now
     */
    public static function of(Order $order, ?array $documents = null, ?int $now = null): self
    {
        if (!self::enabled() || !$order->isGoods()) {
            return new self(__('This shop does not take returns online.'), null, array());
        }
        $until = self::windowEnd($order);
        if (!in_array($order->getStatus(), array(Order::STATUS_SHIPPED, Order::STATUS_DELIVERED), true) || !$order->isPaid()) {
            return new self(__('Items can be returned once the order is paid and shipped.'), $until, array());
        }
        $documents ??= DocumentStore::forOrder($order->getId());
        $invoiced = false;
        foreach ($documents as $doc) {
            $invoiced = $invoiced || ($doc->isInvoice() && $doc->orderId === $order->getId());
        }
        if (!$invoiced) {
            return new self(__('This order cannot be returned online. Ask the shop for help.'), $until, array());
        }
        $returns = $order->returns();
        if ($order->openReturn() !== null) {
            return new self(__('A return for this order is already open.'), $until, array());
        }
        if (count($returns) >= self::MAX_RETURNS) {
            return new self(__('This order cannot take another return. Ask the shop for help.'), $until, array());
        }
        if ($until === null || ($now ?? time()) > $until) {
            return new self(__('The time to ask for a return has passed.'), $until, array());
        }
        $refunded = DocumentStore::refundedQty($order->getId(), $documents);
        $lines    = array();
        foreach ($order->shippedQty() as $lineId => $qty) {
            $left = $qty - ($refunded[$lineId] ?? 0);
            if ($left > 0) {
                $lines[$lineId] = $left;
            }
        }
        if ($lines === array()) {
            return new self(__('Nothing is left to return on this order.'), $until, array());
        }

        return new self('', $until, $lines);
    }

    public function allowed(): bool
    {
        return $this->why === '';
    }

    /**
     * The last second the buyer may ask, in Unix time; null when the order has not shipped.
     */
    public function until(): ?int
    {
        return $this->until;
    }

    /**
     * Units the buyer may return per order line: shipped less refunded. Empty when not allowed.
     *
     * @return array<int,int>
     */
    public function lines(): array
    {
        return $this->lines;
    }

    /**
     * Why the buyer may not ask; empty when allowed.
     */
    public function why(): string
    {
        return $this->why;
    }

    /**
     * The end of the day `days()` after delivery, or after the last parcel, in site time.
     */
    private static function windowEnd(Order $order): ?int
    {
        $start = null;
        if ($order->getStatus() === Order::STATUS_DELIVERED) {
            $start = $order->fulfilment()['delivered_at'] ?? null;
        }
        if ($start === null || $start === '') {
            foreach ($order->shipments() as $shipment) {
                $at = (string) ($shipment['at'] ?? '');
                if ($at !== '' && ($start === null || strcmp($at, $start) > 0)) {
                    $start = $at;
                }
            }
        }
        $time = $start === null || $start === '' ? false : strtotime($start);
        if ($time === false) {
            return null;
        }

        return (new \DateTimeImmutable('@' . $time))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->modify('+' . self::days() . ' days')
            ->setTime(23, 59, 59)
            ->getTimestamp();
    }
}
