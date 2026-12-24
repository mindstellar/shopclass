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

use InvalidArgumentException;
use mindstellar\base\Model;
use mindstellar\billing\event\OrderCancelled;
use mindstellar\billing\event\OrderDelivered;
use mindstellar\billing\event\OrderProcessing;
use mindstellar\boot\CoreServices;
use mindstellar\cache\CacheGroup;
use mindstellar\currency\CurrencyCode;
use mindstellar\database\Db;
use mindstellar\database\DbException;
use mindstellar\database\QueryBuilder;
use mindstellar\listing\ListingStatus;
use mindstellar\listing\ListingStore;
use mindstellar\model\KeyValue;
use mindstellar\user\UserStore;

/**
 * Persistence for t_billing_order.
 *
 * Queries run through the parameterized osc_db_* / QueryBuilder API; this does not
 * extend the legacy DAO layer.
 *
 * @package mindstellar\billing
 */
final class OrderStore extends Model
{
    /** Unprefixed table name. */
    protected const TABLE = 't_billing_order';

    /** s_meta key core sets when a refund was sent to the provider. */
    public const REFUND_REQUESTED = '_refund_requested';

    /** s_meta key core sets once the order's receipt e-mail went out. */
    public const RECEIPT_SENT = '_receipt_sent';

    /** s_meta key core sets on a new order: the order number prefix it was placed with. */
    public const NUMBER_PREFIX = '_number_prefix';

    /** s_meta key core sets when an order was paid but its listing could not be published. */
    public const PUBLISH_FAILED = '_publish_failed';

    /** s_meta key: each fulfilment step's state, see Fulfilment. */
    public const FULFILMENT = '_fulfilment';

    /** s_meta key: the list of status changes, see OrderHistory. */
    public const HISTORY = '_history';

    /** s_meta key: the list of parcels sent, see Order::shipments(). */
    public const SHIPMENTS = '_shipments';

    /** s_meta key: when and by whom the order was marked packed. */
    public const PACKED = '_packed';

    /** s_meta key: the newest partial refund sent to the provider, {n, amount, done}. */
    public const PART_REFUND = '_part_refund';

    /** s_meta key: the buyer's return requests, oldest first, see Order::returns(). */
    public const RETURNS = '_returns';

    /** The search() filter of orders waiting to ship: paid and processing goods orders, and unpaid cash on delivery ones. */
    public const TO_SHIP = array('goods' => true, 'to_ship' => true);

    /** The statuses the "To ship" list reads; pending counts for cash on delivery only. */
    private const TO_SHIP_STATUSES = array(Order::STATUS_PAID, Order::STATUS_PROCESSING, Order::STATUS_PENDING);

    /** Cache group and lifetime (seconds) of the "to ship" count shown in the admin menu. */
    private const TO_SHIP_CACHE_GROUP = 'billing_order';
    private const TO_SHIP_CACHE_TTL   = 60;

    /** Key-value group linking an unpaid listing to its open order. */
    private const LISTING_GROUP = 'listing_unpaid';

    /**
     * Record a new pending order.
     *
     * @param int    $userId
     * @param string $gateway  Registered gateway id
     * @param int    $amount   Micros (value x 1,000,000)
     * @param string $currency ISO 4217
     * @param int    $credits  Credits minted on payment
     * @param array  $meta     Plugin-owned metadata, JSON-encoded on write
     *
     * @return Order
     * @throws InvalidArgumentException on a non-positive amount or malformed currency
     */
    public static function create(
        int $userId,
        string $gateway,
        int $amount,
        string $currency,
        int $credits,
        array $meta = array()
    ): Order {
        if ($amount < 0) {
            throw new InvalidArgumentException('Orders: amount cannot be negative');
        }
        if (!CurrencyCode::valid($currency)) {
            throw new InvalidArgumentException('Orders: currency must be an ISO 4217 code');
        }

        $meta += array(self::NUMBER_PREFIX => osc_billing_order_prefix());
        $now   = date('Y-m-d H:i:s');
        $id    = self::table()->insert(array(
            'fk_i_user_id'   => $userId,
            's_gateway'      => $gateway,
            's_external_ref' => null,
            'i_amount'       => $amount,
            's_currency'     => $currency,
            'i_credits'      => $credits,
            's_status'       => Order::STATUS_PENDING,
            's_meta'         => json_encode($meta),
            'dt_date'        => $now,
        ));
        self::forgetToShip();

        return new Order($id, $userId, $gateway, null, $amount, $currency, $credits, Order::STATUS_PENDING, $meta, $now);
    }

    /**
     * One order, or null when no order has that id.
     *
     * @param int $id
     *
     * @return Order|null
     */
    public static function find(int $id): ?Order
    {
        $row = self::table()->where('pk_i_id', $id)->first();

        return $row === null ? null : Order::fromRow($row);
    }

    /**
     * The orders with these ids, by id, in one read of the primary key; missing ids are left out.
     *
     * @param int[] $ids
     *
     * @return array<int,Order>
     */
    public static function findMany(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === array()) {
            return array();
        }
        $out = array();
        foreach (self::table()->whereIn('pk_i_id', $ids)->get() as $row) {
            $out[(int) $row['pk_i_id']] = Order::fromRow($row);
        }

        return $out;
    }

    /**
     * Remember the open order that will publish a held listing, until the hold ends.
     *
     * @param int $itemId
     * @param int $orderId
     * @param int $expiresAt Unix time the link lapses
     */
    public static function linkListing(int $itemId, int $orderId, int $expiresAt): void
    {
        (new KeyValue())->set(self::LISTING_GROUP, (string) $itemId, json_encode(array('order' => $orderId)), $expiresAt);
    }

    /**
     * Keep a held listing's order linked until its new deadline. A link that lapsed meanwhile is
     * made again for the seller's newest order that still waits for payment.
     *
     * @param int $expiresAt Unix time the link lapses
     */
    public static function relinkListing(int $itemId, int $userId, int $expiresAt): void
    {
        if ((new KeyValue())->touch(self::LISTING_GROUP, (string) $itemId, $expiresAt) > 0) {
            return;
        }
        $pending = self::pendingForListing($userId, $itemId);
        if ($pending !== array()) {
            self::linkListing($itemId, end($pending)->getId(), $expiresAt);
        }
    }

    /**
     * The open order linked to a held listing, or null when the link lapsed or the order is gone.
     *
     * @param int $itemId
     *
     * @return Order|null
     */
    public static function listingOrder(int $itemId): ?Order
    {
        $row  = (new KeyValue())->get(self::LISTING_GROUP, (string) $itemId);
        $data = $row === null || $row['value'] === null ? null : json_decode($row['value'], true);

        return is_array($data) && isset($data['order']) ? self::find((int) $data['order']) : null;
    }

    /**
     * The seller's orders for one listing that still wait for payment, oldest first.
     * Reads idx_user_status.
     *
     * @return Order[]
     */
    public static function pendingForListing(int $userId, int $itemId): array
    {
        if ($userId <= 0 || $itemId <= 0) {
            return array();
        }
        $rows = self::table()
            ->where('fk_i_user_id', $userId)
            ->where('s_status', Order::STATUS_PENDING)
            ->where('i_credits', '>', 0)
            ->orderBy('pk_i_id', 'ASC')
            ->get();

        return array_values(array_filter(
            array_map(static fn (array $row): Order => Order::fromRow($row), $rows),
            static fn (Order $order): bool => $order->listingId() === $itemId
        ));
    }

    /**
     * The user's newest order for the listing that is paid, with no refund done or asked for, or null.
     */
    public static function paidForListing(int $userId, int $itemId): ?Order
    {
        $rows = self::table()
            ->where('fk_i_user_id', $userId)
            ->where('s_status', Order::STATUS_PAID)
            ->orderBy('pk_i_id', 'DESC')
            ->get();
        foreach ($rows as $row) {
            $order = Order::fromRow($row);
            if ($order->listingId() === $itemId && $order->meta(self::REFUND_REQUESTED) === null) {
                return $order;
            }
        }

        return null;
    }

    /**
     * Drop the link once the listing is published or gone.
     *
     * @param int $itemId
     */
    public static function unlinkListing(int $itemId): void
    {
        (new KeyValue())->delete(self::LISTING_GROUP, (string) $itemId);
    }

    /**
     * Look an order up by the gateway's own reference. This is how a webhook that
     * carries only the provider's id finds its way back to our record.
     *
     * @param string $gateway
     * @param string $externalRef
     *
     * @return Order|null
     */
    public static function findByGatewayRef(string $gateway, string $externalRef): ?Order
    {
        $row = self::table()
            ->where('s_gateway', $gateway)
            ->where('s_external_ref', $externalRef)
            ->first();

        return $row === null ? null : Order::fromRow($row);
    }

    /**
     * Move an order to $status, optionally stamping the gateway's reference.
     *
     * Guarded by default on the current status being pending, so a replayed webhook
     * cannot re-settle an order that already settled -- the update matches no row and
     * returns false. The caller treats that as "already handled", not as an error.
     * A move to failed gives back the stock the order holds.
     *
     * @param int      $id
     * @param string   $status      One of the Order::STATUS_* constants
     * @param string|null $externalRef The gateway's own reference, when it has one
     * @param string[] $from Statuses eligible to transition from. Widen this only for
     *                       the admin "mark paid" escape hatch reopening a `failed`
     *                       order (Billing::markPaid()'s $allowFailed) -- no gateway
     *                       callback route passes anything but the default.
     *
     * @return bool whether this call was the one that changed the row
     * @throws InvalidArgumentException on an unknown status
     * @throws DbException on a database error other than a reference another order holds
     */
    public static function settle(
        int $id,
        string $status,
        ?string $externalRef = null,
        array $from = array(Order::STATUS_PENDING)
    ): bool {
        if (!in_array($status, Order::STATUSES, true)) {
            throw new InvalidArgumentException('Orders: unknown status "' . $status . '"');
        }

        $data = array();
        if ($externalRef !== null) {
            $data['s_external_ref'] = $externalRef;
        }
        if ($status === Order::STATUS_PAID) {
            $data['dt_paid_date'] = date('Y-m-d H:i:s');
        }

        try {
            return Db::transaction(static function () use ($id, $from, $data, $status): bool {
                $moved = self::transition($id, $from, $status, static fn (array $meta): array => $meta, $data) !== null;
                if ($moved && $status === Order::STATUS_FAILED) {
                    OrderStock::release($id);
                }

                return $moved;
            });
        } catch (DbException $e) {
            // uq_gateway_ref: this external reference is already attached to another
            // order, so the callback is replayed against the wrong record. Any other error goes up.
            if ((int) $e->getCode() === 1062) {
                return false;
            }
            throw $e;
        }
    }

    /**
     * Store the gateway's reference on an order that is still pending, such as a checkout
     * session id made in createCheckout(). A paid callback can then find the order by it.
     * Attaching again replaces the ref, so a re-checkout can store its new session.
     *
     * @param int    $orderId
     * @param string $gatewayId The gateway the order must belong to
     * @param string $ref       Printable ASCII without spaces, up to 191 characters
     *
     * @return bool whether a row changed: false when the order is not pending or not
     *              this gateway's, the ref is malformed, or another order already has it
     */
    public static function attachRef(int $orderId, string $gatewayId, string $ref): bool
    {
        if (!preg_match('/^[\x21-\x7E]{1,191}$/', $ref)) {
            return false;
        }

        try {
            $changed = self::table()
                ->where('pk_i_id', $orderId)
                ->where('s_gateway', $gatewayId)
                ->where('s_status', Order::STATUS_PENDING)
                ->update(array('s_external_ref' => $ref));
        } catch (DbException $e) {
            return false; // uq_gateway_ref: the ref belongs to another order
        }

        return $changed === 1;
    }

    /**
     * Mark a paid order as sent to the provider for a refund, or clear the mark. While
     * it is set, core does not ask the provider again; see Billing::refundThroughGateway().
     *
     * @param int  $orderId
     * @param bool $on
     *
     * @return bool whether the mark is now as asked
     */
    public static function markRefundRequested(int $orderId, bool $on = true): bool
    {
        return self::changeMeta($orderId, static function (array $meta) use ($on): array {
            if ($on) {
                $meta[self::REFUND_REQUESTED] = date('Y-m-d H:i:s');
            } else {
                unset($meta[self::REFUND_REQUESTED]);
            }

            return $meta;
        }, Order::SETTLED);
    }

    /**
     * The number n of the provider key order:<id>:refund:<n> for a partial refund of $amount. A
     * retry of an unfinished refund of the same amount gets the same n; anything else a new one.
     *
     * @param int $orderId
     * @param int $amount Micros
     * @param int $notes  Credit notes the order has, so n never repeats an older refund
     *
     * @return int|null null when the order is not settled
     */
    public static function partRefundKey(int $orderId, int $amount, int $notes): ?int
    {
        $n  = null;
        $ok = self::changeMeta($orderId, static function (array $meta) use ($amount, $notes, &$n): array {
            $last  = is_array($meta[self::PART_REFUND] ?? null) ? $meta[self::PART_REFUND] : array();
            $lastN = (int) ($last['n'] ?? 0);
            if ($lastN > 0 && empty($last['done']) && (int) ($last['amount'] ?? 0) === $amount) {
                $n = $lastN;

                return $meta;
            }
            $n = max($lastN, $notes) + 1;
            $meta[self::PART_REFUND] = array('n' => $n, 'amount' => $amount, 'done' => false);

            return $meta;
        }, Order::SETTLED);

        return $ok ? $n : null;
    }

    /**
     * Close the newest partial refund key, so the next refund takes a new one.
     *
     * @param int $orderId
     *
     * @return bool whether the mark is stored
     */
    public static function partRefundDone(int $orderId): bool
    {
        return self::changeMeta($orderId, static function (array $meta): array {
            if (is_array($meta[self::PART_REFUND] ?? null)) {
                $meta[self::PART_REFUND]['done'] = true;
            }

            return $meta;
        });
    }

    /**
     * Record that the order's receipt e-mail was sent.
     *
     * @param int $orderId
     *
     * @return bool whether the mark is stored
     */
    public static function markReceiptSent(int $orderId): bool
    {
        return self::changeMeta($orderId, static function (array $meta): array {
            $meta[self::RECEIPT_SENT] = date('Y-m-d H:i:s');

            return $meta;
        });
    }

    /**
     * Record that an order was paid but its listing could not be published.
     *
     * @param int    $orderId
     * @param string $reason  Short plain text
     *
     * @return bool whether the order exists
     */
    public static function notePublishFailed(int $orderId, string $reason): bool
    {
        return self::withMeta($orderId, static function (array $meta) use ($reason): array {
            $meta[self::PUBLISH_FAILED] = array('reason' => $reason, 'at' => date('Y-m-d H:i:s'));

            return $meta;
        });
    }

    /**
     * Drop the note notePublishFailed() left.
     */
    public static function clearPublishFailed(int $orderId): void
    {
        self::withMeta($orderId, static function (array $meta): array {
            unset($meta[self::PUBLISH_FAILED]);

            return $meta;
        });
    }

    /**
     * Where a listing order's listing stands: "held" (it never went live, whether it waits for
     * payment or was blocked meanwhile), "live" (it went live at some point) or "gone" (deleted).
     *
     * @param int $itemId
     *
     * @return string
     */
    public static function listingState(int $itemId): string
    {
        $row = ListingStore::find($itemId, array('b_enabled', 'dt_first_pub_date'));
        if ($row === null) {
            return 'gone';
        }

        return ListingStatus::neverPublished($row) ? 'held' : 'live';
    }

    /**
     * Mark one parcel as mailed to the buyer, or clear the mark, under the order's row lock.
     *
     * @param int  $orderId
     * @param int  $n       The parcel's number on the order
     * @param bool $on
     *
     * @return bool whether this call changed the mark (false when the parcel is missing or already so)
     * @throws DbException
     */
    public static function markShipmentMailed(int $orderId, int $n, bool $on = true): bool
    {
        return Db::transaction(static fn (): bool => self::changeMeta($orderId, static function (array $meta) use ($n, $on): ?array {
            $list = is_array($meta[self::SHIPMENTS] ?? null) ? $meta[self::SHIPMENTS] : array();
            foreach ($list as $i => $shipment) {
                if (!is_array($shipment) || (int) ($shipment['n'] ?? 0) !== $n || empty($shipment['mailed']) !== $on) {
                    continue;
                }
                if ($on) {
                    $list[$i]['mailed'] = date('Y-m-d H:i:s');
                } else {
                    unset($list[$i]['mailed']);
                }
                $meta[self::SHIPMENTS] = $list;

                return $meta;
            }

            return null;
        }));
    }

    /**
     * Record that one of an order's notice e-mails (placed, shipped, admin) was sent.
     *
     * @param int    $orderId
     * @param string $kind    Letters only, e.g. "shipped"
     *
     * @return bool whether the mark is stored
     */
    public static function markMailSent(int $orderId, string $kind): bool
    {
        if (!preg_match('/^([a-z]{1,20}|doc:[0-9]{1,10})$/', $kind)) {
            return false;
        }

        return self::changeMeta($orderId, static function (array $meta) use ($kind): array {
            $meta['_mail_' . $kind] = date('Y-m-d H:i:s');

            return $meta;
        });
    }

    /**
     * Store one metadata value on an order, for a gateway plugin. Other keys are kept.
     *
     * Keys starting with an underscore belong to core and are refused.
     *
     * @param int                        $orderId
     * @param string                     $key   Lower-case letters, digits, _ . - (up to 64), not starting with _
     * @param bool|int|float|string|null $value A scalar (a string up to 255 characters), or null to remove the key
     *
     * @return bool whether the value is now stored (false on a bad key or value, or a missing order)
     */
    public static function setMeta(int $orderId, string $key, $value): bool
    {
        if (!preg_match('/^[a-z0-9.-][a-z0-9_.-]{0,63}$/', $key)) {
            return false;
        }
        if ($value !== null && !is_bool($value) && !is_int($value) && !is_float($value) && !is_string($value)) {
            return false;
        }
        if (is_string($value) && mb_strlen($value, 'UTF-8') > 255) {
            return false;
        }
        if (is_float($value) && !is_finite($value)) {
            return false;
        }

        return self::changeMeta($orderId, static function (array $meta) use ($key, $value): array {
            if ($value === null) {
                unset($meta[$key]);
            } else {
                $meta[$key] = $value;
            }

            return $meta;
        });
    }

    /**
     * Read s_meta, apply $change and write it back only if s_meta is unchanged since the
     * read. Tried twice, so one write racing this one does not lose either change.
     *
     * @param int                                $orderId
     * @param callable(array,string):?array      $change   Gets the meta and status read; null refuses the write
     * @param string[]|null                      $statuses Only an order in one of these statuses is changed
     * @param string|\Closure(array,string):string|null $to Also move the order to this status (or to what
     *                                                       the closure picks from the new meta and the old status)
     * @param-out array<string,mixed>|null $row
     * @param array<string,mixed>|null $row   Set to the order's user id and status as read
     * @param array<string,mixed>   $set      More columns to write with the move
     *
     * @return bool whether the change is stored
     */
    private static function changeMeta(int $orderId, callable $change, ?array $statuses = null, string|\Closure|null $to = null, ?array &$row = null, array $set = array()): bool
    {
        for ($try = 0; $try < 2; $try++) {
            if (Db::inTransaction()) {
                // A locking read: a plain one would open the caller's snapshot before the write.
                $sql    = 'SELECT s_meta, fk_i_user_id, s_status FROM ' . self::tableName() . ' WHERE pk_i_id = ?';
                $params = array($orderId);
                if ($statuses === array()) {
                    $sql .= ' AND 1 = 0';
                } elseif ($statuses !== null) {
                    $sql   .= ' AND s_status IN (' . implode(', ', array_fill(0, count($statuses), '?')) . ')';
                    $params = array_merge($params, array_values($statuses));
                }
                $row = Db::selectOne($sql . ' FOR UPDATE', $params);
            } else {
                $read = self::table()->select('s_meta', 'fk_i_user_id', 's_status')->where('pk_i_id', $orderId);
                if ($statuses !== null) {
                    $read = $read->whereIn('s_status', $statuses);
                }
                $row = $read->first();
            }
            if ($row === null) {
                return false;
            }

            $old    = $row['s_meta'];
            $status = (string) $row['s_status'];
            $meta   = $old !== null && $old !== '' ? json_decode((string) $old, true) : array();
            if (!is_array($meta)) {
                $meta = array();
            }
            $new = $change($meta, $status);
            if ($new === null) {
                return false;
            }
            $target = $to instanceof \Closure ? $to($new, $status) : $to;
            if ($target !== null && !in_array($target, Order::STATUSES, true)) {
                throw new InvalidArgumentException('Orders: unknown status "' . $target . '"');
            }
            $moving = $target !== null && $target !== $status;
            if ($moving) {
                $new = OrderHistory::append($new, $status, $target, OrderHistory::actor((int) $row['fk_i_user_id']));
            }
            $new = $new === array() ? null : json_encode($new);
            if ($new === $old && !$moving) {
                return true;
            }

            $write = self::table()->where('pk_i_id', $orderId)->where('s_status', $status);
            $write = $old === null ? $write->whereNull('s_meta') : $write->where('s_meta', $old);
            $data  = array('s_meta' => $new);
            if ($moving) {
                $data = $set + $data + array('s_status' => $target);
            }
            if ($write->update($data) === 1) {
                if ($moving) {
                    self::forgetToShip();
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Change an order's meta while its row is locked, for core work that must happen once per
     * order (taking and giving back stock). $change runs inside the transaction and may write
     * elsewhere; what it returns is stored when it differs from what it was given.
     *
     * @param int                   $orderId
     * @param callable(array):array $change
     *
     * @return bool false when no order has that id
     * @throws DbException
     */
    public static function withMeta(int $orderId, callable $change): bool
    {
        return Db::transaction(static function () use ($orderId, $change): bool {
            $row = Db::selectOne('SELECT s_meta FROM ' . self::tableName() . ' WHERE pk_i_id = ? FOR UPDATE', array($orderId));
            if ($row === null) {
                return false;
            }
            $meta = $row['s_meta'] !== null && $row['s_meta'] !== '' ? json_decode((string) $row['s_meta'], true) : array();
            $meta = is_array($meta) ? $meta : array();
            $new  = $change($meta);
            if ($new !== $meta) {
                self::table()->where('pk_i_id', $orderId)->update(array('s_meta' => $new === array() ? null : json_encode($new)));
            }

            return true;
        });
    }

    /**
     * A refund arrives after settlement, so it starts from a settled status (paid,
     * shipped or delivered) rather than pending.
     *
     * @param int $id
     *
     * @return bool whether this call was the one that changed the row
     */
    public static function refund(int $id): bool
    {
        return self::transition($id, Order::SETTLED, Order::STATUS_REFUNDED, static fn (array $meta): array => $meta) !== null;
    }

    /**
     * Start work on a paid goods order, or on a cash on delivery one before it is paid. Fires
     * `OrderProcessing` once the write commits.
     *
     * @param int $id
     *
     * @return bool false when the order cannot move to processing (Order::canProcess())
     */
    public static function process(int $id): bool
    {
        $order = self::find($id);
        if ($order === null || !$order->canProcess()) {
            return false;
        }
        $userId = self::transition($id, array($order->getStatus()), Order::STATUS_PROCESSING, static fn (array $meta): array => $meta);
        if ($userId === null) {
            return false;
        }
        Db::afterCommit(static fn () => CoreServices::dispatcher()->dispatch(new OrderProcessing($id, $userId)));

        return true;
    }

    /**
     * Send everything still open of a paid or processing goods order, or of a cash on delivery
     * one before it is paid, in one parcel; see Shipments::add(). Fires `ShipmentAdded` and
     * `OrderShipped` once the write commits.
     *
     * @param int    $id
     * @param string $carrier  Up to 100 characters
     * @param string $tracking Up to 100 characters
     * @param string $url      The parcel's tracking page; the caller checks it is https
     *
     * @return bool false when the order cannot ship (Order::canShip())
     */
    public static function ship(int $id, string $carrier, string $tracking, string $url): bool
    {
        return Shipments::add($id, null, $carrier, $tracking, $url) !== null;
    }

    /**
     * Correct the carrier, tracking number and link of a shipped order's newest parcel. The
     * status stays.
     *
     * @param int    $id
     * @param string $carrier  Up to 100 characters
     * @param string $tracking Up to 100 characters
     * @param string $url      The parcel's tracking page; the caller checks it is https
     *
     * @return bool false when the order is not shipped
     */
    public static function setTracking(int $id, string $carrier, string $tracking, string $url): bool
    {
        return Shipments::setTracking($id, null, $carrier, $tracking, $url);
    }

    /**
     * A shipped order arrived. A cash on delivery order not paid yet is paid now, as the
     * courier collected. Fires `OrderDelivered` once the write commits.
     *
     * @param int       $id
     * @param bool|null $collected Set to whether this delivery also marked the order paid
     * @param-out bool  $collected
     *
     * @return bool false when the order is not shipped
     */
    public static function deliver(int $id, ?bool &$collected = null): bool
    {
        $collected = false;
        $order     = self::find($id);
        if ($order === null) {
            return false;
        }
        $at     = date('Y-m-d H:i:s');
        $cash   = $order->awaitsCash();
        $userId = self::transition($id, Order::STATUS_SHIPPED, Order::STATUS_DELIVERED, static function (array $meta) use ($at): array {
            $shipping = is_array($meta['_shipping'] ?? null) ? $meta['_shipping'] : array();
            $meta['_shipping'] = array('delivered_at' => $at) + $shipping;

            return $meta;
        }, $cash ? array('dt_paid_date' => $at) : array());
        $collected = $userId !== null && $cash;
        if ($userId === null) {
            return false;
        }
        Db::afterCommit(static fn () => CoreServices::dispatcher()->dispatch(new OrderDelivered($id, $userId)));

        return true;
    }

    /**
     * Close a pending order unpaid, or a cash on delivery order not paid yet (in processing with no
     * parcel out, or a parcel the buyer refused), giving back any stock it holds. Fires `OrderCancelled` once the write commits.
     *
     * @param int         $id
     * @param string|null $from The status the caller checked; null picks it from the order
     *
     * @return bool false when the order is neither
     */
    public static function cancel(int $id, ?string $from = null): bool
    {
        if ($from === null) {
            $order = self::find($id);
            $from  = $order !== null && $order->awaitsCash() ? $order->getStatus() : Order::STATUS_PENDING;
        }
        $userId = Db::transaction(static function () use ($id, $from): ?int {
            // A parcel already out of a processing order keeps it open: its stock must not go back.
            $userId = self::transition($id, $from, Order::STATUS_CANCELLED, static fn (array $meta, string $status): ?array
                => $status === Order::STATUS_PROCESSING && !empty($meta[self::SHIPMENTS]) ? null : $meta);
            if ($userId !== null) {
                OrderStock::release($id);
            }

            return $userId;
        });
        if ($userId === null) {
            return false;
        }
        Db::afterCommit(static fn () => CoreServices::dispatcher()->dispatch(new OrderCancelled($id, $userId)));

        return true;
    }

    /**
     * Move an order from one status to the next with its meta changed in the same write, under
     * the row lock and with a `_history` entry. $change may return null to refuse the move.
     *
     * @param int                                $id
     * @param string|string[]                    $from   The statuses the order may move from
     * @param string|\Closure(array,string):string $to   The new status, or a closure that picks it from
     *                                                   the changed meta and the old status; the old
     *                                                   status again writes the meta alone
     * @param callable(array,string):?array      $change Gets the meta and the status, as locked
     * @param array<string,mixed>                $set    More columns to write with the move
     *
     * @return int|null the order's user id, or null when the order was not in $from or $change refused
     * @throws DbException
     */
    public static function transition(int $id, string|array $from, string|\Closure $to, callable $change, array $set = array()): ?int
    {
        return Db::transaction(static function () use ($id, $from, $to, $change, $set): ?int {
            $row = null;

            return self::changeMeta($id, $change, (array) $from, $to, $row, $set) && $row !== null ? (int) $row['fk_i_user_id'] : null;
        });
    }

    /**
     * Give guest order $orderId to account $userId while it is still a guest order placed with
     * $email, under its row lock, with a history entry by that buyer.
     *
     * @return bool whether this call joined it
     * @throws DbException
     */
    public static function claimGuest(int $orderId, int $userId, string $email): bool
    {
        if ($userId <= 0) {
            return false;
        }

        return (bool) Db::transaction(static function () use ($orderId, $userId, $email): bool {
            $row   = Db::selectOne('SELECT * FROM ' . self::tableName() . ' WHERE pk_i_id = ? FOR UPDATE', array($orderId));
            $order = $row === null ? null : Order::fromRow($row);
            if ($order === null || !$order->isGuest() || Buyer::normalise($order->buyerEmail()) !== Buyer::normalise($email)) {
                return false;
            }
            $meta = OrderHistory::append($order->getMeta(), $order->getStatus(), $order->getStatus(), array('by' => OrderHistory::BY_BUYER, 'id' => $userId));

            return self::table()->where('pk_i_id', $orderId)->where('fk_i_user_id', 0)
                ->update(array('fk_i_user_id' => $userId, 's_meta' => json_encode($meta))) === 1;
        });
    }

    /**
     * One user's order history, newest first. Pass the last id of a page as $before for the
     * next one. User 0 has none: guest orders are never listed together.
     *
     * @param int      $userId
     * @param int      $limit
     * @param int      $offset
     * @param int|null $before Only orders with a lower id
     *
     * @return Order[] newest first
     */
    public static function forUser(int $userId, int $limit = 25, int $offset = 0, ?int $before = null): array
    {
        if ($userId <= 0) {
            return array();
        }
        // Read through idx_user_status: walking the primary key backwards reads the whole table
        // for a buyer whose orders are old.
        $params = array($userId);
        $sql    = 'SELECT * FROM ' . self::tableName() . ' IGNORE INDEX FOR ORDER BY (PRIMARY) WHERE fk_i_user_id = ?';
        if ($before !== null) {
            $sql     .= ' AND pk_i_id < ?';
            $params[] = $before;
        }
        $rows = Db::select($sql . ' ORDER BY pk_i_id DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset), $params);

        return array_map(static fn (array $row): Order => Order::fromRow($row), $rows);
    }

    /**
     * How many goods orders one user has in these statuses, optionally through these gateways
     * only or placed since a time. Credits orders are not counted. Reads idx_user_status.
     *
     * @param string[]      $statuses Order::STATUS_* values; none counts nothing
     * @param string[]|null $gateways gateway ids; null counts every gateway
     * @param string|null   $since    Y-m-d H:i:s
     *
     * @throws DbException
     */
    public static function countForUser(int $userId, array $statuses, ?array $gateways = null, ?string $since = null): int
    {
        $statuses = array_values(array_unique(array_map('strval', $statuses)));
        if ($userId <= 0 || $statuses === array() || $gateways === array()) {
            return 0;
        }
        $in     = static fn (array $values): string => '(' . implode(', ', array_fill(0, count($values), '?')) . ')';
        $sql    = 'SELECT COUNT(*) FROM ' . self::tableName()
            . ' WHERE fk_i_user_id = ? AND s_status IN ' . $in($statuses) . ' AND i_credits = 0';
        $params = array_merge(array($userId), $statuses);
        if ($gateways !== null) {
            $gateways = array_values(array_unique(array_map('strval', $gateways)));
            $sql     .= ' AND s_gateway IN ' . $in($gateways);
            $params   = array_merge($params, $gateways);
        }
        if ($since !== null) {
            $sql     .= ' AND dt_date >= ?';
            $params[] = $since;
        }

        return (int) Db::scalar($sql, $params);
    }

    /**
     * Pending goods orders of these gateways (or, with $others, of every other gateway) placed
     * before $before, oldest first. Reads a range of idx_status_date.
     *
     * @param string[] $gateways
     * @param string   $before   Y-m-d H:i:s
     * @param int      $limit
     * @param bool     $others
     *
     * @return int[] order ids
     * @throws DbException
     */
    public static function heldBefore(array $gateways, string $before, int $limit, bool $others = false): array
    {
        if ($gateways === array()) {
            return array();
        }
        $rows = Db::select(
            'SELECT pk_i_id FROM ' . self::tableName() . ' WHERE s_status = ? AND dt_date < ? AND i_credits = 0'
            . ' AND s_gateway ' . ($others ? 'NOT IN (' : 'IN (') . implode(', ', array_fill(0, count($gateways), '?')) . ')'
            . ' ORDER BY dt_date LIMIT ' . max(1, $limit),
            array_merge(array(Order::STATUS_PENDING, $before), array_values($gateways))
        );

        return array_map(static fn (array $row): int => (int) $row['pk_i_id'], $rows);
    }

    /**
     * One gateway's pending orders placed before $before that carry its reference, oldest first:
     * the orders a gateway asks its provider about when no webhook came. Goods and credit orders
     * alike. Reads a range of idx_status_date.
     *
     * @param string $gateway
     * @param string $before    Y-m-d H:i:s
     * @param int    $limit
     * @param string $refPrefix Only references that start with this, such as "cs_"
     *
     * @return Order[]
     * @throws DbException
     */
    public static function pendingBefore(string $gateway, string $before, int $limit, string $refPrefix = ''): array
    {
        $query = self::table()
            ->where('s_status', Order::STATUS_PENDING)
            ->where('dt_date', '<', $before)
            ->where('s_gateway', $gateway)
            ->whereNotNull('s_external_ref');
        if ($refPrefix !== '') {
            $query = $query->where('s_external_ref', 'LIKE', addcslashes($refPrefix, '\\%_') . '%');
        }
        $rows = $query->orderBy('dt_date', 'ASC')->orderBy('pk_i_id', 'ASC')->limit(max(1, $limit))->get();

        return array_map(static fn (array $row): Order => Order::fromRow($row), $rows);
    }

    /**
     * Orders across the whole site.
     *
     * @param int         $limit
     * @param int         $offset
     * @param string|null $status Restrict to one Order::STATUS_* value
     *
     * @return Order[] newest first, optionally filtered by status
     */
    public static function recent(int $limit = 25, int $offset = 0, ?string $status = null): array
    {
        $q = self::table();
        if ($status !== null) {
            $q = $q->where('s_status', $status);
        }

        return self::newestPage($q, $limit, $offset);
    }

    /**
     * How many orders exist, optionally in one status.
     *
     * @param string|null $status
     *
     * @return int
     */
    public static function countAll(?string $status = null): int
    {
        $q = self::table();
        if ($status !== null) {
            $q = $q->where('s_status', $status);
        }

        return $q->count();
    }

    /**
     * The admin orders list: filter by status, gateway and user, newest first.
     *
     * @param array $filters 'status', 'gateway', 'user_id', 'goods' (true: goods orders only),
     *                       'to_ship' (true: paid and processing goods orders, and unpaid cash on delivery ones) — any may be omitted
     * @param int   $limit
     * @param int   $offset
     *
     * @return Order[]
     */
    public static function search(array $filters, int $limit = 25, int $offset = 0): array
    {
        if (!empty($filters['to_ship']) && empty($filters['status'])) {
            return self::toShip($filters, $limit, $offset);
        }
        return self::newestPage(self::filtered($filters), $limit, $offset);
    }

    /**
     * One page of $query, newest first and the higher id first in a tie. The page's ids are read
     * from the index alone and then joined back for the rows, so a deep page sorts no whole rows.
     *
     * @return Order[]
     * @throws DbException
     */
    private static function newestPage(QueryBuilder $query, int $limit, int $offset): array
    {
        $ids  = $query->select('pk_i_id')->orderBy('dt_date', 'DESC')->orderBy('pk_i_id', 'DESC')->limit($limit)->offset($offset);
        $rows = Db::select(
            'SELECT o.* FROM ' . self::tableName() . ' o JOIN (' . $ids->toSql() . ') k ON k.pk_i_id = o.pk_i_id ORDER BY o.dt_date DESC, o.pk_i_id DESC',
            $ids->getBindings()
        );

        return array_map(static fn (array $row): Order => Order::fromRow($row), $rows);
    }

    /**
     * How many orders the same filter matches, for the admin pager.
     *
     * @param array $filters Same keys as search()
     *
     * @return int
     */
    public static function searchCount(array $filters): int
    {
        if (!empty($filters['to_ship']) && empty($filters['status'])) {
            $count = 0;
            foreach (self::TO_SHIP_STATUSES as $status) {
                $count += self::filtered(array('status' => $status) + $filters)->count();
            }

            return $count;
        }

        return self::filtered($filters)->count();
    }

    /**
     * How many orders wait to be shipped (TO_SHIP), counted as the To ship list counts them.
     * Kept for a minute per site and dropped whenever an order is written.
     *
     * @return int
     * @throws DbException
     */
    public static function toShipCount(): int
    {
        return (int) CacheGroup::remember(self::TO_SHIP_CACHE_GROUP, 'to_ship_count', static fn (): int => self::searchCount(self::TO_SHIP), self::TO_SHIP_CACHE_TTL);
    }

    /**
     * The oldest orders still waiting to ship, oldest first, each with its buyer's name (the
     * username when no name is set; the typed name or e-mail for a guest; empty for a deleted account).
     *
     * @param int $limit
     *
     * @return array<int,array{order:Order,buyer:string}>
     * @throws DbException
     */
    public static function oldestToShip(int $limit): array
    {
        $limit = max(1, $limit);
        $parts = array();
        foreach (self::TO_SHIP_STATUSES as $status) {
            $parts = array_merge($parts, self::filtered(array('status' => $status) + self::TO_SHIP)
                ->orderBy('dt_date', 'ASC')
                ->orderBy('pk_i_id', 'ASC')
                ->limit($limit)
                ->get());
        }
        usort($parts, static fn (array $a, array $b): int => array($a['dt_date'], (int) $a['pk_i_id']) <=> array($b['dt_date'], (int) $b['pk_i_id']));
        $orders = array_map(static fn (array $row): Order => Order::fromRow($row), array_slice($parts, 0, $limit));

        $names = array();
        $users = array_values(array_unique(array_filter(array_map(static fn (Order $o): int => $o->getUserId(), $orders))));
        foreach ($users === array() ? array() : UserStore::byIds($users, array('pk_i_id', 's_username', 's_name')) as $row) {
            $names[(int) $row['pk_i_id']] = UserStore::displayName($row);
        }

        return array_map(static fn (Order $o): array => array(
            'order' => $o,
            'buyer' => $o->isGuest() ? ($o->buyerName() ?: $o->buyerEmail()) : ($names[$o->getUserId()] ?? ''),
        ), $orders);
    }

    /**
     * Drop the cached "to ship" count; once more when a write in flight commits.
     *
     * @return void
     */
    public static function forgetToShip(): void
    {
        CacheGroup::changed(self::TO_SHIP_CACHE_GROUP);
    }

    /**
     * The "To ship" page: each status read newest first along idx_status_date, then merged.
     *
     * @param array $filters Same keys as search()
     *
     * @return Order[]
     */
    private static function toShip(array $filters, int $limit, int $offset): array
    {
        $take  = max(1, $limit) + max(0, $offset);
        $parts = array();
        foreach (self::TO_SHIP_STATUSES as $status) {
            $parts = array_merge($parts, self::filtered(array('status' => $status) + $filters)
                ->orderBy('dt_date', 'DESC')
                ->orderBy('pk_i_id', 'DESC')
                ->limit($take)
                ->get());
        }
        usort($parts, static fn (array $a, array $b): int => array($b['dt_date'], (int) $b['pk_i_id']) <=> array($a['dt_date'], (int) $a['pk_i_id']));

        return array_map(static fn (array $row): Order => Order::fromRow($row), array_slice($parts, max(0, $offset), max(1, $limit)));
    }

    /**
     * Distinct gateway ids that actually appear on orders. Drives the filter's options,
     * so a gateway whose plugin has since been removed can still be filtered for — its
     * orders are still here and still need reconciling.
     *
     * @return string[]
     */
    public static function knownGateways(): array
    {
        $rows = Db::select(
            'SELECT DISTINCT s_gateway FROM ' . self::tableName() . ' ORDER BY s_gateway ASC'
        );

        return array_map(static fn (array $row): string => (string) $row['s_gateway'], $rows);
    }

    /**
     * Totals for the orders header, over the current filter rather than over everything —
     * a figure that ignores the filter above it is a figure that gets misread.
     *
     * @param array    $filters Same keys as search()
     * @param int|null $count   searchCount($filters) when the caller has it already
     *
     * @return array{count:int, paid:int, pending:int, statuses:array<string, int>} `statuses` is the count per status tab, whatever status or To ship view is open
     */
    public static function summary(array $filters, ?int $count = null): array
    {
        $count  ??= self::searchCount($filters);
        $statuses = self::statusCounts($filters);
        $status   = (string) ($filters['status'] ?? '');
        if ($status !== '') {
            // The status filter already narrows the count; paid and pending are what it matches.
            $paid    = $status === Order::STATUS_PAID ? $count : 0;
            $pending = $status === Order::STATUS_PENDING ? $count : 0;
        } elseif (!empty($filters['to_ship'])) {
            $paid    = self::searchCount(array('status' => Order::STATUS_PAID) + $filters);
            $pending = self::searchCount(array('status' => Order::STATUS_PENDING) + $filters);
        } else {
            $paid    = $statuses[Order::STATUS_PAID];
            $pending = $statuses[Order::STATUS_PENDING];
        }

        return array('count' => $count, 'paid' => $paid, 'pending' => $pending, 'statuses' => $statuses);
    }

    /**
     * How many orders each status tab would list: every status, zeros included. The search and the
     * payment method count; the open status and To ship (with its goods-only rule) do not, because a tab replaces them.
     *
     * @param array $filters Same keys as search()
     *
     * @return array<string, int>
     */
    private static function statusCounts(array $filters): array
    {
        if (!empty($filters['to_ship'])) {
            $filters = array_diff_key($filters, self::TO_SHIP);
        }
        unset($filters['status']);

        $counts = array_fill_keys(Order::STATUSES, 0);
        foreach (self::filtered($filters)->select('s_status')->selectRaw('COUNT(*) AS n')->groupBy('s_status')->get() as $row) {
            if (isset($counts[$row['s_status']])) {
                $counts[$row['s_status']] = (int) $row['n'];
            }
        }

        return $counts;
    }

    /**
     * The admin list's filter clauses, shared by search() and searchCount().
     *
     * @param array $filters Same keys as search()
     *
     * @return QueryBuilder
     */
    private static function filtered(array $filters): QueryBuilder
    {
        $q = self::table();

        if (!empty($filters['status'])) {
            $q = $q->where('s_status', $filters['status']);
        }
        if (!empty($filters['gateway'])) {
            $q = $q->where('s_gateway', $filters['gateway']);
        }
        if (!empty($filters['user_id'])) {
            $q = $q->where('fk_i_user_id', (int) $filters['user_id']);
        }
        if (!empty($filters['goods'])) {
            $q = $q->where('i_credits', 0);
        }
        if (trim((string) ($filters['q'] ?? '')) !== '') {
            $q = self::matchingBuyerOrId($q, trim((string) $filters['q']));
        }
        if (!empty($filters['to_ship']) && ($filters['status'] ?? null) === Order::STATUS_PENDING) {
            $q = $q->where('s_gateway', gateway\CashOnDeliveryGateway::ID);
        } elseif (!empty($filters['to_ship']) && !in_array($filters['status'] ?? null, array(Order::STATUS_PAID, Order::STATUS_PROCESSING), true)) {
            $q = $q->whereRaw('1 = 0');
        }
        if (!empty($filters['to_ship'])) {
            $q = $q->whereRaw("COALESCE(s_meta, '') NOT LIKE ?", array('%"_ships":false%'));
        }

        return $q;
    }

    /**
     * Orders whose number is $term, or whose account has a name, username or e-mail starting with it,
     * or that a guest placed with $term as the full e-mail. Each user column is matched on its index,
     * and the orders by idx_user_status or primary key.
     */
    private static function matchingBuyerOrId(QueryBuilder $q, string $term): QueryBuilder
    {
        $term = ltrim($term, '#');
        $id   = ctype_digit($term) && strlen($term) < 10 ? (int) $term : 0;
        $ids  = $term === '' ? array() : array_map(
            static fn (array $row): int => (int) $row['pk_i_id'],
            Db::table(DB_TABLE_PREFIX . 't_user')->select('pk_i_id')->whereGroup(
                static fn (QueryBuilder $u): QueryBuilder => $u->like('s_email', $term, 'after')
                    ->orWhereGroup(static fn (QueryBuilder $g): QueryBuilder => $g->like('s_username', $term, 'after'))
                    ->orWhereGroup(static fn (QueryBuilder $g): QueryBuilder => $g->like('s_name', $term, 'after'))
            )->limit(200)->get()
        );

        $guestIds = str_contains($term, '@') ? GuestOrders::idsFor($term) : array();

        return $q->whereGroup(static function (QueryBuilder $g) use ($id, $ids, $guestIds): QueryBuilder {
            $g = $g->whereRaw('1 = 0');
            if ($id > 0) {
                $g = $g->orWhere('pk_i_id', $id);
            }
            if ($guestIds !== array()) {
                $g = $g->orWhereRaw('pk_i_id IN (' . implode(', ', array_fill(0, count($guestIds), '?')) . ')', $guestIds);
            }

            return $ids === array() ? $g : $g->orWhereRaw('fk_i_user_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', $ids);
        });
    }

    /**
     * Ledger rows attached to one order: the credit it minted, and the reversal if it was refunded.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function ledgerRows(int $orderId): array
    {
        return Db::table(DB_TABLE_PREFIX . 't_billing_ledger')
            ->where('s_ref_type', 'order')
            ->where('i_ref_id', $orderId)
            ->orderBy('pk_i_id', 'ASC')
            ->get();
    }
}
