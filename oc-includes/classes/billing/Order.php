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

use mindstellar\user\UserStore;

/**
 * A payment intent: who is paying, how much, in which currency, through which gateway,
 * and how many credits are minted when it settles.
 *
 * Immutable. A status change is a new row state read back from the database rather than
 * a mutation here, so an Order handed to a gateway plugin cannot be edited by it.
 *
 * The amount is in micros -- the value times 1,000,000 -- matching t_item.i_price. Money
 * is never a float anywhere in this subsystem: a float amount compared against a gateway
 * callback is a rounding bug waiting to reject a legitimate payment, or accept a short one.
 *
 * @package mindstellar\billing
 */
final class Order
{
    public const STATUS_PENDING   = 'pending';
    public const STATUS_PAID      = 'paid';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_FAILED    = 'failed';
    public const STATUS_REFUNDED  = 'refunded';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_SHIPPED   = 'shipped';
    public const STATUS_DELIVERED = 'delivered';

    public const STATUSES = array(
        self::STATUS_PENDING,
        self::STATUS_PAID,
        self::STATUS_PROCESSING,
        self::STATUS_FAILED,
        self::STATUS_REFUNDED,
        self::STATUS_CANCELLED,
        self::STATUS_SHIPPED,
        self::STATUS_DELIVERED,
    );

    /** The statuses where the money is in: a goods order moves on to processing, shipped and delivered. */
    public const SETTLED = array(self::STATUS_PAID, self::STATUS_PROCESSING, self::STATUS_SHIPPED, self::STATUS_DELIVERED);

    /** Gateway id of an order that cost 0, so it was paid as soon as it was placed. No payment gateway may take it. */
    public const NO_PAYMENT = 'none';

    /** s_meta `_kind` of an order for goods, not credits. */
    public const KIND_GOODS = 'goods';

    /** s_meta `_kind` of an order that pays for a listing held at the end of posting. */
    public const KIND_LISTING = 'listing';

    /** @var array<string,mixed> */
    private array $meta;

    /**
     * @param int                 $id          t_billing_order primary key
     * @param int                 $userId      Who is paying
     * @param string              $gateway     Id of the gateway handling the payment
     * @param string|null         $externalRef The provider's own id, once it has one
     * @param int                 $amount      Micros (value x 1,000,000)
     * @param string              $currency    ISO 4217 code
     * @param int                 $credits     Credits minted when the order settles
     * @param string              $status      One of the STATUS_* constants
     * @param array<string,mixed> $meta        Plugin-owned metadata
     * @param string              $date        Creation datetime
     * @param string|null         $paidDate    Settlement datetime, once paid
     */
    public function __construct(
        private int $id,
        private int $userId,
        private string $gateway,
        private ?string $externalRef,
        private int $amount,
        private string $currency,
        private int $credits,
        private string $status,
        array $meta = array(),
        private string $date = '',
        private ?string $paidDate = null
    ) {
        $this->meta = $meta;
    }

    /**
     * Build from a t_billing_order row. s_meta is plugin-owned JSON; malformed JSON
     * yields an empty array rather than an error, because a gateway's stored metadata
     * must never be able to break the admin order list.
     *
     * @param array $row
     *
     * @return Order
     */
    public static function fromRow(array $row): self
    {
        $meta = array();
        if (!empty($row['s_meta'])) {
            $decoded = json_decode((string) $row['s_meta'], true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        }

        return new self(
            (int) $row['pk_i_id'],
            (int) $row['fk_i_user_id'],
            (string) $row['s_gateway'],
            isset($row['s_external_ref']) ? (string) $row['s_external_ref'] : null,
            (int) $row['i_amount'],
            (string) $row['s_currency'],
            (int) $row['i_credits'],
            (string) $row['s_status'],
            $meta,
            (string) ($row['dt_date'] ?? ''),
            isset($row['dt_paid_date']) ? (string) $row['dt_paid_date'] : null
        );
    }

    /**
     * The t_billing_order primary key.
     *
     * @return int
     */
    public function getId(): int
    {
        return $this->id;
    }

    /**
     * Who is paying.
     *
     * @return int
     */
    public function getUserId(): int
    {
        return $this->userId;
    }

    /**
     * Id of the gateway handling this payment, or NO_PAYMENT.
     *
     * @return string
     */
    public function getGateway(): string
    {
        return $this->gateway;
    }

    /**
     * The status to show people: a free order taken back reads cancelled, as no money was refunded.
     *
     * @return string
     */
    public function shownStatus(): string
    {
        return $this->isFree() && $this->status === self::STATUS_REFUNDED ? self::STATUS_CANCELLED : $this->status;
    }

    /**
     * Whether the order cost 0 and so never had a payment method.
     *
     * @return bool
     */
    public function isFree(): bool
    {
        return $this->gateway === self::NO_PAYMENT;
    }

    /**
     * The provider's own id for the payment, or null before it reports one.
     *
     * @return string|null
     */
    public function getExternalRef(): ?string
    {
        return $this->externalRef;
    }

    /**
     * Amount in micros (value x 1,000,000).
     *
     * @return int
     */
    public function getAmount(): int
    {
        return $this->amount;
    }

    /**
     * ISO 4217 code, e.g. 'USD'.
     *
     * @return string
     */
    public function getCurrency(): string
    {
        return $this->currency;
    }

    /**
     * Credits minted when this order is paid.
     *
     * @return int
     */
    public function getCredits(): int
    {
        return $this->credits;
    }

    /**
     * Where the order stands: one of the STATUS_* constants.
     *
     * @return string
     */
    public function getStatus(): string
    {
        return $this->status;
    }

    /**
     * Plugin-owned metadata, decoded from s_meta.
     *
     * @return array<string,mixed>
     */
    public function getMeta(): array
    {
        return $this->meta;
    }

    /**
     * One metadata entry, or $default when the gateway never stored it.
     *
     * @param string $key
     * @param mixed  $default
     *
     * @return mixed
     */
    public function meta(string $key, $default = null)
    {
        return $this->meta[$key] ?? $default;
    }

    /**
     * When the order was created.
     *
     * @return string
     */
    public function getDate(): string
    {
        return $this->date;
    }

    /**
     * When the order settled, or null while it has not.
     *
     * @return string|null
     */
    public function getPaidDate(): ?string
    {
        return $this->paidDate;
    }

    /**
     * Whether the money is in: paid, or a goods order since processing, shipped or delivered. A
     * cash on delivery order not collected yet is not paid.
     *
     * @return bool
     */
    public function isPaid(): bool
    {
        return in_array($this->status, self::SETTLED, true) && !$this->awaitsCash();
    }

    /**
     * A cash on delivery order in processing or shipped before the courier collected: it is paid
     * once delivered.
     *
     * @return bool
     */
    public function awaitsCash(): bool
    {
        return in_array($this->status, array(self::STATUS_PROCESSING, self::STATUS_SHIPPED), true)
            && $this->paidDate === null
            && $this->gateway === gateway\CashOnDeliveryGateway::ID;
    }

    /**
     * Whether the admin may ship it, in one parcel or more: a paid or processing goods order, or a
     * cash on delivery one not paid yet.
     *
     * @return bool
     */
    public function canShip(): bool
    {
        return $this->status === self::STATUS_PROCESSING ? $this->isGoods() && $this->needsShipping() : $this->canProcess();
    }

    /**
     * Whether the order holds anything to send; false when the cart had only items that need no shipping.
     *
     * @return bool
     */
    public function needsShipping(): bool
    {
        return $this->meta('_ships') !== false;
    }

    /**
     * Whether the order may move to processing: a paid goods order, or a pending cash on delivery one.
     *
     * @return bool
     */
    public function canProcess(): bool
    {
        return $this->isGoods() && $this->needsShipping() && (
            $this->status === self::STATUS_PAID
            || ($this->status === self::STATUS_PENDING && $this->gateway === gateway\CashOnDeliveryGateway::ID)
        );
    }

    /**
     * Status changes, oldest first: each {at, from, to, by: admin|buyer|system, id}.
     *
     * @return array<int,array{at:string,from:string,to:string,by:string,id:int|null}>
     */
    public function history(): array
    {
        return self::listMeta($this->meta(OrderStore::HISTORY));
    }

    /**
     * Parcels sent, oldest first: each {n, at, by, id, lines: [{line, qty}], carrier, tracking, url}.
     * An order shipped before parcels were kept reads as one parcel of every item line, from `_shipping`.
     *
     * @return array<int,array<string,mixed>>
     */
    public function shipments(): array
    {
        $list = self::listMeta($this->meta(OrderStore::SHIPMENTS));
        if ($list !== array() || !$this->isGoods() || !in_array($this->status, array(self::STATUS_SHIPPED, self::STATUS_DELIVERED), true)) {
            return $list;
        }
        $shipping = $this->meta('_shipping');
        $shipping = is_array($shipping) ? $shipping : array();
        $lines    = array();
        foreach (OrderLineStore::itemLines($this->id) as $line) {
            $lines[] = array('line' => (int) $line['id'], 'qty' => (int) $line['qty']);
        }

        return array(array(
            'n'        => 1,
            'at'       => isset($shipping['shipped_at']) ? (string) $shipping['shipped_at'] : null,
            'by'       => 'system',
            'id'       => null,
            'lines'    => $lines,
            'carrier'  => (string) ($shipping['carrier'] ?? ''),
            'tracking' => (string) ($shipping['tracking'] ?? ''),
            'url'      => (string) ($shipping['url'] ?? ''),
        ));
    }

    /**
     * How many of each order line went out so far, by line id.
     *
     * @param int|null $upTo Count only parcels numbered up to this one
     *
     * @return array<int,int>
     */
    public function shippedQty(?int $upTo = null): array
    {
        $qty = array();
        foreach ($this->shipments() as $shipment) {
            if ($upTo !== null && (int) ($shipment['n'] ?? 0) > $upTo) {
                continue;
            }
            foreach (is_array($shipment['lines'] ?? null) ? $shipment['lines'] : array() as $line) {
                if (is_array($line) && isset($line['line'], $line['qty'])) {
                    $qty[(int) $line['line']] = ($qty[(int) $line['line']] ?? 0) + (int) $line['qty'];
                }
            }
        }

        return $qty;
    }

    /**
     * The buyer's return requests, oldest first.
     *
     * @return list<ReturnRequest>
     */
    public function returns(): array
    {
        return array_map(static fn (array $entry): ReturnRequest => ReturnRequest::fromArray($entry), self::listMeta($this->meta(OrderStore::RETURNS)));
    }

    /**
     * The return still waiting for the shop or for its refund, or null.
     */
    public function openReturn(): ?ReturnRequest
    {
        foreach ($this->returns() as $return) {
            if ($return->isOpen()) {
                return $return;
            }
        }

        return null;
    }

    /**
     * The newest return, open or closed, or null. An open return is always the newest, as no other
     * can be asked while it is open.
     */
    public function newestReturn(): ?ReturnRequest
    {
        $returns = $this->returns();

        return $returns === array() ? null : $returns[count($returns) - 1];
    }

    /**
     * Return number $n of this order, or null.
     */
    public function returnNumber(int $n): ?ReturnRequest
    {
        foreach ($this->returns() as $return) {
            if ($return->n === $n) {
                return $return;
            }
        }

        return null;
    }

    /**
     * When and by whom the order was marked packed, or null when it is not.
     *
     * @return array{at:string,by:string,id:int|null}|null
     */
    public function packed(): ?array
    {
        $packed = $this->meta(OrderStore::PACKED);

        return is_array($packed) && isset($packed['at']) ? $packed : null;
    }

    /**
     * The array entries of a list kept in meta; anything else reads as empty.
     *
     * @param mixed $value
     *
     * @return array<int,array<string,mixed>>
     */
    private static function listMeta($value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : array();
    }

    /**
     * Whether this order sells goods (lines in t_billing_order_line) rather than credits.
     *
     * @return bool
     */
    public function isGoods(): bool
    {
        return $this->meta('_kind') === self::KIND_GOODS;
    }

    /**
     * Whether a guest placed it: a goods order with no account.
     *
     * @return bool
     */
    public function isGuest(): bool
    {
        return $this->userId === 0 && $this->isGoods();
    }

    /**
     * The e-mail the order's mails go to: the one kept at placement, else the account's (for orders
     * placed before the order kept one).
     *
     * @return string
     */
    public function buyerEmail(): string
    {
        return $this->buyer('email', 's_email');
    }

    /**
     * The buyer's name, read as buyerEmail() reads the e-mail; may be empty.
     *
     * @return string
     */
    public function buyerName(): string
    {
        return $this->buyer('name', 's_name');
    }

    private function buyer(string $key, string $column): string
    {
        $buyer = $this->meta('_buyer');
        $value = is_array($buyer) ? (string) ($buyer[$key] ?? '') : '';
        if ($value !== '' || $this->userId <= 0) {
            return $value;
        }
        $user = UserStore::find($this->userId);

        return (string) ($user[$column] ?? '');
    }

    /**
     * Whether this order pays for a held listing.
     *
     * @return bool
     */
    public function isListing(): bool
    {
        return $this->meta('_kind') === self::KIND_LISTING;
    }

    /**
     * The listing a listing order pays for, or null for any other order.
     *
     * @return int|null
     */
    public function listingId(): ?int
    {
        $id = $this->isListing() ? (int) $this->meta('_item', 0) : 0;

        return $id > 0 ? $id : null;
    }

    /**
     * What the order is for, in a line a gateway can show: "Tee × 2 and 1 more", or "100 credits".
     *
     * @return string
     */
    public function getLabel(): string
    {
        $label = $this->meta('_label');
        if (is_string($label) && $label !== '') {
            return $label;
        }

        return sprintf(_m('%d credits'), $this->credits);
    }

    /**
     * Where a goods order goes and how far it got: method, address, carrier, tracking,
     * tracking_url, shipped_at, delivered_at. Null for a credits order.
     *
     * @return array<string,mixed>|null
     */
    public function fulfilment(): ?array
    {
        if (!$this->isGoods()) {
            return null;
        }
        $shipping = $this->meta('_shipping');
        $shipping = is_array($shipping) ? $shipping : array();
        $address  = $this->meta('_address');

        return array(
            'method'       => isset($shipping['method']) ? (string) $shipping['method'] : null,
            'label'        => isset($shipping['label']) ? (string) $shipping['label'] : null,
            'address'      => is_array($address) ? $address : null,
            'carrier'      => isset($shipping['carrier']) ? (string) $shipping['carrier'] : null,
            'tracking'     => isset($shipping['tracking']) ? (string) $shipping['tracking'] : null,
            'tracking_url' => isset($shipping['url']) ? (string) $shipping['url'] : null,
            'shipped_at'   => isset($shipping['shipped_at']) ? (string) $shipping['shipped_at'] : null,
            'delivered_at' => isset($shipping['delivered_at']) ? (string) $shipping['delivered_at'] : null,
        );
    }

    /**
     * Whether the buyer may cancel it: a pending order paid outside the site, of any kind. A card
     * order stays open, as its payment page may still take the money.
     *
     * @return bool
     */
    public function buyerMayCancel(): bool
    {
        return $this->isPending() && in_array($this->gateway, Billing::HOLDS_STOCK, true);
    }

    /**
     * Whether the buyer may start its payment again: a pending goods order of a card gateway,
     * whose first payment page was left.
     *
     * @return bool
     */
    public function canPayAgain(): bool
    {
        return $this->isGoods() && $this->isPending() && !in_array($this->gateway, Billing::HOLDS_STOCK, true);
    }

    /**
     * Whether this order is still awaiting settlement, and so may still transition.
     *
     * @return bool
     */
    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}

/* file end: ./oc-includes/classes/billing/Order.php */
