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

use mindstellar\database\Db;
use mindstellar\exception\BlockedException;
use mindstellar\exception\InvalidException;
use mindstellar\model\KeyValue;
use mindstellar\security\AddressBucket;
use mindstellar\security\RateLimit;

/**
 * The rules for orders placed with no account. A guest's orders are found by e-mail through a
 * t_key_value row per lower-case e-mail that lists their ids, newest first.
 * The limits fail closed: a counter that cannot be read refuses the order.
 */
final class GuestOrders
{
    /** The setting that lets shoppers check out without an account. */
    public const PREF = 'billing_guest_checkout';

    /** Placing requests an hour from one address, counted before anything is read. */
    public const ATTEMPTS = 30;

    /** Guest orders an hour from one address. */
    public const PER_ADDRESS = 10;

    /** Guest orders an hour for one e-mail. */
    public const PER_EMAIL = 3;

    /** Unpaid bank transfer orders one e-mail may hold. */
    public const BANK_OPEN = 1;

    /** Shortest and longest request id: a repeat answers the first order with its key, so the id must be hard to guess. */
    public const REQUEST_ID_MIN = 16;
    public const REQUEST_ID_MAX = 64;

    /** Most order ids kept for one e-mail. */
    public const KEEP = 200;

    private const GROUP         = 'guest_orders';
    private const ONCE_GROUP    = 'guest_checkout_once';
    private const ADDRESS_GROUP = 'guest_orders_address';
    private const ONCE_TTL      = 3600;
    private const WINDOW        = 3600;

    private const TRY_CONTEXT     = 'guest_checkout_try';
    private const ADDRESS_CONTEXT = 'guest_order_address';
    private const EMAIL_CONTEXT   = 'guest_order_email';

    private function __construct()
    {
    }

    /**
     * Whether guests may place orders: the setting is on, the site is a shop and billing is on.
     */
    public static function enabled(): bool
    {
        return osc_is_shop_mode() && osc_billing_enabled() && osc_get_bool_preference(self::PREF, Billing::PREF_GROUP);
    }

    /**
     * Count one placing request from $ip.
     *
     * @throws BlockedException past ATTEMPTS an hour, or when the counter cannot be reached
     */
    public static function attempt(string $ip): void
    {
        if (!RateLimit::hit(self::TRY_CONTEXT, AddressBucket::of($ip), self::ATTEMPTS, self::WINDOW, false)) {
            throw BlockedException::rateLimit(_m('Too many tries from your connection. Please try again later.'), self::WINDOW - time() % self::WINDOW);
        }
    }

    /**
     * Refuse a guest order over PER_ADDRESS for $ip or PER_EMAIL for the e-mail in the last hour.
     * Nothing is counted here; take() checks again and counts under the order's locks.
     *
     * @throws BlockedException
     */
    public static function allow(Buyer $guest, string $ip): void
    {
        foreach (self::limits($guest, $ip) as [$context, $key, $max]) {
            $placed = RateLimit::countRolling($context, $key, self::WINDOW);
            if ($placed === null || $placed >= $max) {
                throw BlockedException::rateLimit(_m('Too many orders in an hour. Try again later.'), self::WINDOW);
            }
        }
    }

    /**
     * Check the limits again and count this order, in the order's transaction after lock(), so
     * placements at once for one e-mail or address cannot pass a limit together.
     *
     * @throws BlockedException
     */
    public static function take(Buyer $guest, string $ip): void
    {
        self::allow($guest, $ip);
        foreach (self::limits($guest, $ip) as [$context, $key]) {
            if (!RateLimit::addRolling($context, $key, self::WINDOW)) {
                throw BlockedException::rateLimit(_m('Too many orders in an hour. Try again later.'), self::WINDOW);
            }
        }
    }

    /**
     * The order an earlier request with this id and e-mail placed, or null. An empty id is never a repeat.
     */
    public static function once(string $requestId, Buyer $guest): ?Order
    {
        if ($requestId === '') {
            return null;
        }
        $row = (new KeyValue())->get(self::ONCE_GROUP, self::onceKey($requestId, $guest->email));

        return self::placedBy($row['value'] ?? null, $guest);
    }

    /**
     * Take the request id for this placement, inside the order's transaction and before anything
     * else in it. A request that holds it already makes this one wait; its order is returned.
     *
     * @return Order|null the order an earlier request placed, or null when this one goes ahead
     * @throws InvalidException `already_placed` when that order is no longer a guest order
     */
    public static function keep(string $requestId, Buyer $guest): ?Order
    {
        if ($requestId === '') {
            return null;
        }
        $kv  = new KeyValue();
        $key = self::onceKey($requestId, $guest->email);
        if ($kv->claim(self::ONCE_GROUP, $key, time() + self::ONCE_TTL, 'placing')) {
            return null;
        }

        return self::placedBy($kv->get(self::ONCE_GROUP, $key)['value'] ?? null, $guest)
            ?? throw new InvalidException('', 'already_placed', _m('This order was already placed. The link is in the e-mail we sent you.'));
    }

    /**
     * Lock the e-mail's row, and the address's when given, until the transaction ends, so orders
     * for one e-mail or from one address are placed one after the other. Call it before any plain read in the transaction.
     */
    public static function lock(string $email, string $ip = ''): void
    {
        // claim() writes an absent row or finds a held one, and either way leaves it locked.
        $kv = new KeyValue();
        $kv->claim(self::GROUP, self::emailKey($email), time() + 60, 'lock');
        if ($ip !== '') {
            $kv->claim(self::ADDRESS_GROUP, hash('sha256', AddressBucket::of($ip)), time() + 60, 'lock');
        }
    }

    /**
     * Add the order to its e-mail's list, and to the request id that placed it, in the order's
     * transaction after lock().
     */
    public static function remember(Order $order, string $requestId = ''): void
    {
        $email = $order->buyerEmail();
        $kv    = new KeyValue();
        $ids   = array_slice(array_merge([$order->getId()], array_diff(self::idsFor($email), [$order->getId()])), 0, self::KEEP);
        $kv->set(self::GROUP, self::emailKey($email), (string) json_encode($ids));
        if ($requestId !== '') {
            $kv->update(self::ONCE_GROUP, self::onceKey($requestId, $email), (string) $order->getId(), 'placed', 'placing');
        }
    }

    /**
     * The ids of the guest orders placed with this e-mail, newest first.
     *
     * @return int[]
     */
    public static function idsFor(string $email): array
    {
        return self::ids((new KeyValue())->get(self::GROUP, self::emailKey($email))['value'] ?? null);
    }

    /**
     * @return int[] the order ids a list row holds
     */
    private static function ids(?string $value): array
    {
        $ids = json_decode((string) $value, true);

        return is_array($ids) ? array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)) : [];
    }

    /**
     * The unpaid bank transfer orders this e-mail holds as a guest, and the newest of them.
     *
     * @return array{count:int,order:?Order}
     */
    public static function openHolds(string $email): array
    {
        $email = Buyer::normalise($email);
        $ids   = self::idsFor($email);
        $found = OrderStore::findMany($ids);
        $open  = [];
        foreach ($ids as $id) {
            $order = $found[$id] ?? null;
            if ($order !== null && $order->getUserId() === 0 && $order->getStatus() === Order::STATUS_PENDING
                && $order->getGateway() === gateway\OfflineGateway::ID && Buyer::normalise($order->buyerEmail()) === $email) {
                $open[] = $order;
            }
        }

        return ['count' => count($open), 'order' => $open[0] ?? null];
    }

    /**
     * Give the guest orders placed with $email to the account $userId, whose mailbox for that
     * e-mail is proven. Each order joins once, under its row lock; running it again changes nothing.
     *
     * @return int how many orders joined
     */
    public static function claim(int $userId, string $email): int
    {
        $email = Buyer::normalise($email);
        if ($userId <= 0 || $email === '') {
            return 0;
        }

        return (int) Db::transaction(static function () use ($userId, $email): int {
            self::lock($email);
            $kv     = new KeyValue();
            $row    = $kv->get(self::GROUP, self::emailKey($email));
            $joined = 0;
            foreach (self::ids($row['value'] ?? null) as $id) {
                $joined += OrderStore::claimGuest($id, $userId, $email) ? 1 : 0;
            }
            // Only the list as read is dropped; a list changed meanwhile is left for the next claim.
            $kv->delete(self::GROUP, self::emailKey($email), null, $row['value'] ?? null);

            return $joined;
        });
    }

    /**
     * @return list<array{0:string,1:string,2:int}> context, key and most an hour of each placing limit
     */
    private static function limits(Buyer $guest, string $ip): array
    {
        return [
            [self::ADDRESS_CONTEXT, AddressBucket::of($ip), self::PER_ADDRESS],
            [self::EMAIL_CONTEXT, self::emailKey($guest->email), self::PER_EMAIL],
        ];
    }

    private static function placedBy(?string $value, Buyer $guest): ?Order
    {
        $order = $value !== null && ctype_digit($value) ? OrderStore::find((int) $value) : null;

        return $order !== null && $order->getUserId() === 0 && Buyer::normalise($order->buyerEmail()) === Buyer::normalise($guest->email) ? $order : null;
    }

    private static function emailKey(string $email): string
    {
        return hash('sha256', Buyer::normalise($email));
    }

    private static function onceKey(string $requestId, string $email): string
    {
        return hash('sha256', $requestId . "\n" . Buyer::normalise($email));
    }
}
