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

use mindstellar\billing\event\CheckoutStarting;
use mindstellar\billing\event\OrderPlaced;
use mindstellar\boot\CoreServices;
use mindstellar\container\Container;
use mindstellar\database\Db;
use mindstellar\event\DispatcherInterface;
use mindstellar\exception\InvalidException;
use mindstellar\listing\VariantStore;
use mindstellar\user\AddressBook;
use mindstellar\user\AddressFormat;
use mindstellar\user\UserStore;

/**
 * Turns a cart into a pending goods order and asks its gateway how to pay. The web and API
 * controllers both place through here. The cart is priced again on the server, so nothing
 * the browser sent reaches an amount. The order and its lines are one transaction; a gateway
 * that gives no checkout leaves the order cancelled, never pending. Every order takes its stock at
 * placement, so a short line is refused before the buyer pays. A card order still unpaid after
 * billing_card_hold_minutes is cancelled by a queued job; Billing::HOLDS_STOCK orders wait billing_hold_days.
 * An order that costs 0 asks no gateway: it is stored as Order::NO_PAYMENT and paid in the same transaction.
 *
 * Fires `cart_checkout_before` ($cart; a listener may read and normalise the extra fields) before the write and `billing_order_placed`
 * ($orderId, $userId) once the gateway has answered, or just before `billing_order_paid` for an order that costs 0.
 */
final class GoodsCheckout
{
    /** Address fields an order takes, with their longest length: the address book's. line2 may be empty. */
    public const ADDRESS = AddressBook::ADDRESS;

    /** Most orders that cost 0 one buyer may place in 24 hours, as no payment stops a script. */
    private const FREE_PER_DAY = 20;

    private CartPricer $pricer;

    private ?DispatcherInterface $events;

    public function __construct(?CartPricer $pricer = null, ?DispatcherInterface $events = null)
    {
        $this->pricer = $pricer ?? Container::root()->get(CartPricer::class);
        $this->events = $events;
    }

    /**
     * Place the order.
     *
     * @param array<int,mixed>    $lines   {variant, qty} each
     * @param array<string,mixed> $address ADDRESS keys
     * @param string              $gatewayId not used when the order costs 0
     * @param string              $note    what the buyer asked of the seller, kept with the order
     * @param string|null         $coupon  the code the buyer entered; the cart filters see CartPricer::coupon() of it
     * @param array<string,mixed> $fields  the buyer's answers to the extra checkout fields, by field id; ids the checkout does not ask for are dropped
     *
     * @return array{order:Order,next:CheckoutIntent}
     * @throws InvalidException with `/lines/n` (not_buyable, out_of_stock, qty), `/lines` (empty, too_many_free),
     *                          `/address/<field>`, `/address/id` (unknown), `/shipping_method` (unknown), `/gateway` (required, unavailable, too_many_open), `/fields/<id>` (required, maxLength),
     *                          or `rejected` at a `cart_problems` entry's pointer, with its message
     * @throws \mindstellar\database\DbException
     */
    public function place(int $userId, array $lines, array $address, string $shippingMethod, string $gatewayId, string $note = '', ?string $coupon = null, array $fields = array()): array
    {
        $user = $userId > 0 ? UserStore::find($userId) : null;
        if ($user === null) {
            throw new InvalidException('', 'unknown_user', _m('Sign in to place an order.'));
        }

        $placed = $this->placeFor(Buyer::ofUser($user), $lines, $address, $shippingMethod, $gatewayId, $note, $coupon, $fields);

        return array('order' => $placed['order'], 'next' => $placed['next']);
    }

    /**
     * Place an order for a guest, as place() does, with the guest rules: no saved address, no free
     * order, only gateways that implement GuestGateway, one unpaid bank transfer order per e-mail,
     * and the GuestOrders limits. The order has user 0 and is listed under the guest's e-mail.
     *
     * @param string $ip        the client address the per-address limit counts
     * @param string $requestId the caller's key for this placement, '' or 16 to 64 characters: a
     *                          repeat with the same key and e-mail answers the first order and places nothing
     *
     * @return array{order:Order,next:CheckoutIntent}
     * @throws InvalidException as place(), and '' guest_off, `/request_id` minLength or maxLength, `/address/id` and `/address/save` unknown,
     *                          `/lines` account_needed, `/gateway` too_many_open, '' already_placed
     * @throws \mindstellar\exception\BlockedException over a GuestOrders limit, or when its counter cannot be reached
     * @throws \mindstellar\database\DbException
     */
    public function placeGuest(Buyer $guest, string $ip, array $lines, array $address, string $shippingMethod, string $gatewayId, string $note = '', ?string $coupon = null, array $fields = array(), string $requestId = ''): array
    {
        if (!$guest->isGuest() || !GuestOrders::enabled()) {
            throw new InvalidException('', 'guest_off', _m('Sign in to place an order.'));
        }
        if ($requestId !== '' && (strlen($requestId) < GuestOrders::REQUEST_ID_MIN || strlen($requestId) > GuestOrders::REQUEST_ID_MAX)) {
            throw new InvalidException('/request_id', strlen($requestId) < GuestOrders::REQUEST_ID_MIN ? 'minLength' : 'maxLength', _m('The order could not be read. Reload the page and try again.'));
        }
        $first = GuestOrders::once($requestId, $guest);
        if ($first !== null) {
            OrderLink::grant($first);

            return array('order' => $first, 'next' => self::nextFor($first));
        }
        GuestOrders::allow($guest, $ip);
        if (($address['id'] ?? null) !== null && $address['id'] !== '') {
            throw new InvalidException('/address/id', 'unknown', _m('Sign in to use a saved address.'));
        }
        if (($address['save'] ?? false) !== false) {
            throw new InvalidException('/address/save', 'unknown', _m('Sign in to save an address.'));
        }

        $placed = $this->placeFor($guest, $lines, $address, $shippingMethod, $gatewayId, $note, $coupon, $fields, $requestId, $ip);

        return array('order' => $placed['order'], 'next' => $placed['next']);
    }

    /**
     * A guest's order fields (the API's GuestOrderInput, or the web checkout's `order` JSON) read
     * into placeGuest()'s arguments, so both doors take the same shape.
     *
     * @param array<mixed> $order
     *
     * @return array{lines:list<array{variant:int,qty:int}>,address:array<string,mixed>,shipping_method:string,gateway:string,note:string,coupon:?string,fields:array<string,string>}
     * @throws InvalidException `/order` invalid when it is not an order
     */
    public static function readOrder(array $order): array
    {
        $lines   = $order['lines'] ?? null;
        $address = $order['address'] ?? [];
        $fields  = $order['fields'] ?? [];
        $texts   = [];
        foreach (['shipping_method', 'gateway', 'note', 'coupon'] as $name) {
            $texts[$name] = $order[$name] ?? '';
        }
        $read = [];
        foreach (is_array($lines) && array_is_list($lines) ? $lines : [null] as $line) {
            $read[] = is_array($line) && is_int($line['variant'] ?? null) && is_int($line['qty'] ?? null)
                ? ['variant' => $line['variant'], 'qty' => $line['qty']]
                : null;
        }
        if (in_array(null, $read, true) || !is_array($address) || !is_array($fields) || count(array_filter($texts, 'is_string')) !== count($texts)) {
            throw new InvalidException('/order', 'invalid', _m('The order could not be read. Reload the page and try again.'));
        }

        return [
            'lines'           => $read,
            'address'         => array_filter($address, static fn ($value): bool => is_scalar($value) || $value === null),
            'shipping_method' => $texts['shipping_method'],
            'gateway'         => $texts['gateway'],
            'note'            => $texts['note'],
            'coupon'          => $texts['coupon'] === '' ? null : $texts['coupon'],
            'fields'          => array_filter($fields, 'is_string'),
        ];
    }

    /**
     * How to go on with an order a repeated request placed before.
     */
    private static function nextFor(Order $order): CheckoutIntent
    {
        $next = $order->isPending() ? Billing::checkout($order) : null;

        return $next ?? CheckoutIntent::redirect(osc_billing_order_return_url($order->getId()));
    }

    /**
     * Place the order for $buyer, as place() describes.
     *
     * @param array<int,mixed>    $lines
     * @param array<string,mixed> $address
     * @param array<string,mixed> $fields
     *
     * @return array{order:Order,next:CheckoutIntent}
     * @throws InvalidException
     * @throws \mindstellar\database\DbException
     */
    private function placeFor(Buyer $buyer, array $lines, array $address, string $shippingMethod, string $gatewayId, string $note, ?string $coupon, array $fields, string $requestId = '', string $ip = ''): array
    {
        $userId = $buyer->userId;
        $guest  = $buyer->isGuest();
        if (!osc_billing_enabled()) {
            throw new InvalidException('/gateway', 'unavailable', _m('This payment method is not available.'));
        }
        [$raw, $save] = self::chosenAddress($userId, $address);
        $address      = self::address($raw, false);

        $quote  = $this->pricer->quote($lines, array(
            'address'         => $address,
            'shipping_method' => $shippingMethod,
            'gateway'         => $gatewayId,
            'user_id'         => $userId,
            'coupon'          => $coupon,
            'fields'          => $fields,
        ));
        $ships = $quote->needsShipping();
        if ($ships) {
            self::address($raw, true);
            if ($save) {
                AddressBook::check($raw, '/address');
            }
        }
        $errors = array();
        foreach ($quote->problems() as $problem) {
            $errors[] = $problem['pointer'] === null
                ? array('pointer' => '/lines/' . $problem['line'], 'code' => $problem['code'], 'message' => $problem['message'] ?? self::problemText($problem['code']))
                : array('pointer' => $problem['pointer'], 'code' => 'rejected', 'message' => (string) $problem['message']);
        }
        if ($errors === array() && $quote->lines() === array()) {
            $errors[] = array('pointer' => '/lines', 'code' => 'empty', 'message' => _m('Your cart is empty.'));
        }
        $chosen = $quote->shipping();
        if ($ships && ($quote->shippingMethods() === array() ? $shippingMethod !== '' : ($chosen === null || $chosen['id'] !== $shippingMethod))) {
            $errors[] = array('pointer' => '/shipping_method', 'code' => 'unknown', 'message' => _m('Choose a delivery method.'));
        }
        $free     = !$quote->needsPayment();
        if ($guest && $quote->needsAccount() !== null) {
            $errors[] = array('pointer' => '/lines', 'code' => 'account_needed', 'message' => $quote->needsAccount());
        }
        $gateways = $free ? array() : self::gateways($quote, $guest);
        if (!$free && $gatewayId === '') {
            $errors[] = array('pointer' => '/gateway', 'code' => 'required', 'message' => _m('Choose a payment method.'));
        } elseif (!$free && !isset($gateways[$gatewayId])) {
            $errors[] = array('pointer' => '/gateway', 'code' => 'unavailable', 'message' => _m('This payment method is not available.'));
        }
        if (isset($gateways[$gatewayId]) && $gatewayId === gateway\OfflineGateway::ID) {
            $open = $guest ? self::guestHold($buyer->email) : null;
            if ($open !== null) {
                $errors[] = $open;
            } elseif (!$guest && self::holdsTooMany($userId)) {
                $errors[] = array('pointer' => '/gateway', 'code' => 'too_many_open', 'message' => _m('Pay for or cancel your open bank transfer orders first.'));
            }
        }
        $given = $quote->cart()['fields'] ?? array();
        foreach ($quote->checkoutFields() as $field) {
            $problem = AddressBook::problem($field['id'], (string) ($given[$field['id']] ?? ''), $field['max'], $field['required']);
            if ($problem !== null) {
                $errors[] = array('pointer' => '/fields/' . $field['id'], 'code' => $problem[0], 'message' => $problem[1]);
            }
        }
        if ($errors !== array()) {
            throw InvalidException::all($errors);
        }

        $cart = $quote->cart();
        $events  = $this->events ??= CoreServices::dispatcher();
        $started = $events->dispatch(new CheckoutStarting($cart, $quote->checkoutFields()));
        if ($started->refusals() !== array()) {
            throw InvalidException::all($started->refusals());
        }
        $answers = array();
        foreach ($quote->checkoutFields() as $field) {
            $value = $started->field($field['id']);
            if ($value !== '') {
                $answers[$field['id']] = array('label' => $field['label'], 'value' => $value, 'invoice' => $field['invoice']);
            }
        }

        $meta = array(
            '_kind'     => Order::KIND_GOODS,
            '_label'    => self::label($quote->lines()),
            '_shipping' => array('method' => $chosen['id'] ?? null, 'label' => $chosen['label'] ?? null),
            '_buyer'    => $buyer->meta(),
        );
        if ($guest) {
            $meta['_buyer']['name']  = $meta['_buyer']['name'] !== '' ? $meta['_buyer']['name'] : $address['name'];
            $meta['_buyer']['phone'] = $meta['_buyer']['phone'] !== '' ? $meta['_buyer']['phone'] : $address['phone'];
        }
        if (!$ships) {
            $meta['_ships'] = false;
        }
        if ($ships) {
            $meta['_address'] = $address;
        } elseif ($address['country'] !== '' || $address['state'] !== '') {
            $meta['_address'] = array_filter(array_intersect_key($address, array('state' => 1, 'country' => 1)), static fn (string $v): bool => $v !== '');
        }
        if ($answers !== array()) {
            $meta['_fields'] = $answers;
        }
        $note = mb_substr(trim($note), 0, 500, 'UTF-8');
        if ($note !== '') {
            $meta['_note'] = $note;
        }
        $first = null;
        $order = Db::transaction(static function () use ($buyer, $requestId, $ip, $userId, $gatewayId, $quote, $meta, $free, $events, &$first): Order {
            // A guest's locks come first: a plain read before them would make a stock lock fail on MariaDB's snapshot isolation.
            if ($buyer->isGuest()) {
                $first = GuestOrders::keep($requestId, $buyer);
                if ($first !== null) {
                    return $first;
                }
                GuestOrders::lock($buyer->email, $ip);
            }
            if ($free) {
                self::limitFree($userId, $quote);
            }
            $order = OrderStore::create($userId, $free ? Order::NO_PAYMENT : $gatewayId, $quote->total(), $quote->currency(), 0, $meta);
            OrderLineStore::add($order->getId(), self::lines($quote));
            self::hold($order->getId(), $quote);
            if ($buyer->isGuest()) {
                $open = $gatewayId === gateway\OfflineGateway::ID ? self::guestHold($buyer->email) : null;
                if ($open !== null) {
                    throw InvalidException::all(array($open));
                }
                GuestOrders::take($buyer, $ip);
                GuestOrders::remember($order, $requestId);
            }
            if ($free) {
                Db::afterCommit(static fn () => $events->dispatch(new OrderPlaced($order->getId(), $userId)));
                if (!Billing::markPaid($order)) {
                    throw new \RuntimeException('free order not settled');
                }
            } elseif (!in_array($gatewayId, Billing::HOLDS_STOCK, true)) {
                Billing::queueCardHold($order->getId());
            }

            return $order;
        });

        if ($guest) {
            OrderLink::grant($first ?? $order);
        }
        if ($first !== null) {
            return array('order' => $first, 'next' => self::nextFor($first));
        }
        $intent = $free ? CheckoutIntent::redirect(osc_billing_order_return_url($order->getId())) : Billing::checkout($order);
        if ($intent === null) {
            // The buyer never saw this order placed, so no cancel mail goes for it.
            OrderStore::markMailSent($order->getId(), Receipts::MAIL_CANCELLED);
            OrderStore::cancel($order->getId());
            throw new InvalidException('/gateway', 'unavailable', _m('This payment method is not available right now. Try another.'));
        }
        if ($save && $ships) {
            try {
                (new AddressBook())->keep($userId, $raw);
            } catch (\mindstellar\database\DbException $e) {
                // The order is placed; a failed save must not report it as failed.
                trigger_error('Address book: ' . $e->getMessage(), E_USER_WARNING);
            }
        }
        if ($free) {
            return array('order' => OrderStore::find($order->getId()) ?? $order, 'next' => $intent);
        }
        CoreServices::dispatcher()->dispatch(new OrderPlaced($order->getId(), $userId));

        return array('order' => $order, 'next' => $intent);
    }

    /**
     * Refuse a buyer who placed FREE_PER_DAY free orders in the last 24 hours. The user row is
     * locked first, so orders sent at once are counted one after the other.
     *
     * @throws InvalidException with `/lines` too_many_free
     * @throws \mindstellar\database\DbException
     */
    private static function limitFree(int $userId, Quote $quote): void
    {
        EntitlementStore::lockSeller($userId);
        // The stock rows are locked before the count: a plain read before a lock fails on MariaDB's snapshot isolation.
        VariantStore::byIds(array_column($quote->lines(), 'variant'), true);
        if (OrderStore::countForUser($userId, Order::STATUSES, array(Order::NO_PAYMENT), date('Y-m-d H:i:s', time() - 86400)) >= self::FREE_PER_DAY) {
            throw new InvalidException('/lines', 'too_many_free', _m('You have placed too many free orders today. Try again tomorrow.'));
        }
    }

    /**
     * The address to deliver to, and whether to save it: a saved address by `id`, or the typed one.
     *
     * @param array<string,mixed> $address
     *
     * @return array{0:array<string,mixed>,1:bool}
     * @throws InvalidException `/address/id` unknown for an id that is not one of the buyer's
     * @throws \mindstellar\database\DbException
     */
    private static function chosenAddress(int $userId, array $address): array
    {
        $id = $address['id'] ?? null;
        if ($id === null || $id === '') {
            return array($address, ($address['save'] ?? false) === true);
        }
        $saved = is_string($id) ? (new AddressBook())->find($userId, $id) : null;
        if ($saved === null) {
            throw new InvalidException('/address/id', 'unknown', _m('That address is not in your address book any more.'));
        }

        return array(AddressBook::forOrder($saved), false);
    }

    /**
     * Whether the buyer already holds the most unpaid bank transfer orders. Cash on delivery and
     * card orders are not limited.
     */
    private static function holdsTooMany(int $userId): bool
    {
        $open = self::openOrders($userId);

        return $open['limit'] > 0 && $open['count'] >= $open['limit'];
    }

    /**
     * The buyer's unpaid bank transfer orders and the most they may hold; a limit of 0 means none.
     *
     * @return array{count:int,limit:int}
     */
    public static function openOrders(int $userId): array
    {
        return array(
            'count' => OrderStore::countForUser($userId, array(Order::STATUS_PENDING), array(gateway\OfflineGateway::ID)),
            'limit' => osc_billing_open_hold_orders(),
        );
    }

    /**
     * The payment methods a quote may pay through, by id. Cash on delivery needs something to
     * deliver, to an address inside the areas set for it.
     *
     * @param bool $guest for a buyer with no account: only the gateways that serve a guest (GuestGateway)
     *                    while guest checkout is on; with it off a guest must sign in first, so all are listed
     *
     * @return array<string,PaymentGateway>
     */
    public static function gateways(Quote $quote, bool $guest = false): array
    {
        $gateways = PaymentGatewayRegistry::getInstance()->available($quote->currency());
        if (!$quote->needsShipping() || !CodAreas::allows($quote->cart()['address'] ?? array())) {
            unset($gateways[gateway\CashOnDeliveryGateway::ID]);
        }

        return $guest && GuestOrders::enabled() ? array_filter($gateways, static fn (PaymentGateway $gateway): bool => $gateway instanceof GuestGateway) : $gateways;
    }

    /**
     * The refusal for a guest e-mail that already holds BANK_OPEN unpaid bank transfer orders, or null.
     *
     * @return array{pointer:string,code:string,message:string}|null
     */
    private static function guestHold(string $email): ?array
    {
        $open = GuestOrders::openHolds($email);
        if ($open['count'] < GuestOrders::BANK_OPEN) {
            return null;
        }
        $number = $open['order'] !== null ? Receipts::number($open['order']) : '';

        return array('pointer' => '/gateway', 'code' => 'too_many_open', 'message' => sprintf(_m('This e-mail already has an unpaid bank transfer order (%s). Pay for it or cancel it first. The link is in the e-mail we sent you.'), $number));
    }

    /**
     * Take the order's stock. A short line refuses the order, and the caller's transaction rolls
     * everything back.
     *
     * @throws InvalidException with `/lines/n` out_of_stock
     * @throws \mindstellar\database\DbException
     */
    private static function hold(int $orderId, Quote $quote): void
    {
        $short = OrderStock::take($orderId);
        if ($short === array()) {
            return;
        }
        $errors = array();
        $quoted = $quote->lines();
        foreach (OrderLineStore::itemLines($orderId) as $n => $line) {
            if (isset($short[$line['id']], $quoted[$n])) {
                $errors[] = array('pointer' => '/lines/' . $quoted[$n]['line'], 'code' => 'out_of_stock', 'message' => self::problemText('out_of_stock'));
            }
        }

        throw InvalidException::all($errors !== array() ? $errors : array(array('pointer' => '/lines', 'code' => 'out_of_stock', 'message' => self::problemText('out_of_stock'))));
    }

    /**
     * What an order is for, for a gateway's charge line: "Tee × 2 and 1 more".
     *
     * @param array<int,array<string,mixed>> $lines item lines
     */
    public static function label(array $lines): string
    {
        $first = $lines[0] ?? null;
        if ($first === null) {
            return '';
        }
        $label = (int) $first['qty'] > 1 ? sprintf(_m('%1$s × %2$d'), $first['title'], (int) $first['qty']) : (string) $first['title'];
        if (count($lines) > 1) {
            $label = sprintf(_m('%1$s and %2$d more'), $label, count($lines) - 1);
        }

        return mb_substr($label, 0, 200, 'UTF-8');
    }

    /**
     * The address trimmed to ADDRESS; with $required, the fields its country needs are filled (never line2).
     *
     * @param array<string,mixed> $address
     *
     * @return array<string,string>
     * @throws InvalidException
     */
    private static function address(array $address, bool $required): array
    {
        $out    = array();
        $errors = array();
        foreach (self::ADDRESS as $field => $max) {
            $value   = AddressBook::clean($field, $address[$field] ?? '');
            $problem = AddressBook::problem($field, $value, $max, false);
            if ($problem !== null) {
                $errors[$field] = array('pointer' => '/address/' . $field, 'code' => $problem[0], 'message' => $problem[1]);
            }
            $out[$field] = $value;
        }
        if ($required) {
            foreach (AddressFormat::problems($out, '/address', true) as $problem) {
                $errors += array(substr($problem['pointer'], 9) => $problem);
            }
        }
        $errors = array_values($errors);
        if ($errors !== array()) {
            throw InvalidException::all($errors);
        }

        return $out;
    }

    /**
     * The order's lines: the goods, then shipping, tax, discount and fee. A tax already in the
     * prices is stored with amount 0 and the tax as its unit, meta `included`, so the lines
     * still add up to the order's total. Only core writes meta `tax`: a line's checked line tax.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function lines(Quote $quote): array
    {
        $out = array();
        foreach ($quote->lines() as $line) {
            $tax   = $quote->lineTax(OrderLineStore::KIND_ITEM, (int) $line['line']);
            $out[] = array(
                'kind'       => OrderLineStore::KIND_ITEM,
                'item_id'    => $line['item_id'],
                'variant_id' => $line['variant'],
                'title'      => $line['title'],
                'options'    => $line['options'],
                'sku'        => $line['sku'],
                'qty'        => $line['qty'],
                'unit'       => $line['unit'],
                'amount'     => $line['amount'],
            ) + ($tax !== null ? array('meta' => array('tax' => $tax->toArray())) : array());
        }
        foreach (array(OrderLineStore::KIND_SHIPPING, OrderLineStore::KIND_TAX, OrderLineStore::KIND_DISCOUNT, OrderLineStore::KIND_FEE) as $kind) {
            foreach ($quote->extraLines($kind) as $line) {
                $included = ($line['included'] ?? false) === true;
                $tax      = $kind === OrderLineStore::KIND_SHIPPING ? $quote->lineTax($kind, $line['id']) : null;
                $out[]    = array(
                    'kind'   => $kind,
                    'title'  => $line['label'],
                    'qty'    => 1,
                    'unit'   => $line['amount'],
                    'amount' => $included ? 0 : $line['amount'],
                    'meta'   => ($tax !== null ? array('tax' => $tax->toArray()) : array()) + array('id' => $line['id']) + ($included ? array('included' => true) : array()) + array_diff_key($line['meta'], array('tax' => true)),
                );
            }
        }

        return $out;
    }

    private static function problemText(string $code): string
    {
        switch ($code) {
            case 'out_of_stock':
                return _m('Not enough left in stock.');
            case 'qty':
                return sprintf(_m('Choose 1 to %d of each item.'), CartPricer::MAX_QTY);
            default:
                return _m('This item is no longer for sale.');
        }
    }
}
