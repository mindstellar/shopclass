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

namespace mindstellar\api\schema;

use mindstellar\billing\Buyer;
use mindstellar\billing\CartPricer;
use mindstellar\billing\event\CartProblems;
use mindstellar\billing\GoodsCheckout;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\ReturnRequest;
use mindstellar\billing\Returns;

/**
 * The component schemas of the cart quote and the account's orders. Schema lists them with its
 * own.
 */
final class OrderSchema
{
    /** Every component name, known without building a schema. */
    public const NAMES = [
        'Amount', 'CheckoutField', 'OrderField', 'OrderAddress', 'OrderAddressInput', 'OrderLineInput', 'OrderInput', 'GuestOrderInput',
        'OrderLine', 'OrderShipment', 'OrderGateway', 'OrderInvoice', 'Order', 'OrderReturn', 'ReturnInput', 'GuestReturnInput', 'OrderNext',
        'OrderDocument', 'OrderPage', 'OrderPlaced', 'GuestOrderPlaced', 'GuestOrderKey',
        'QuoteLine', 'QuoteMethod', 'QuoteAdjustment', 'QuoteTax', 'QuoteTotals', 'QuoteGateway', 'QuoteProblem',
        'Quote', 'QuoteDocument',
    ];

    private function __construct()
    {
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    public static function components(): array
    {
        $text   = static fn (int $max, int $min = 0): array => ['type' => 'string', 'minLength' => $min, 'maxLength' => $max];
        $maybe  = static fn (array $schema, string $description = ''): array => ['type' => [$schema['type'], 'null']] + $schema + ($description === '' ? [] : ['description' => $description]);
        $amount = Schema::ref('Amount');
        $money  = Schema::object([
            'amount'    => ['type' => 'string'],
            'currency'  => ['type' => 'string'],
            'formatted' => ['type' => 'string'],
        ], ['amount', 'currency', 'formatted']);
        $returnLine  = Schema::object([
            'line_id' => ['type' => 'integer'],
            'title'   => ['type' => 'string'],
            'qty'     => ['type' => 'integer'],
        ], ['line_id', 'title', 'qty']);
        $returnInput = [
            'lines'  => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => Schema::object([
                'line_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'A line_id from the order\'s return_policy.lines.'],
                'qty'     => ['type' => 'integer', 'minimum' => 1],
            ], ['line_id', 'qty'])],
            'reason' => ['type' => 'string', 'enum' => ReturnRequest::REASONS],
            'note'   => $text(Returns::TEXT_MAX) + ['description' => 'Anything the shop should know; plain text.'],
        ];
        $lineTax = $maybe(Schema::object([
            'included'  => ['type' => 'boolean', 'description' => 'True when the tax is already in the price.'],
            'base'      => $amount,
            'amount'    => $amount,
            'rate_text' => ['type' => 'string', 'description' => 'Such as "18%" or "9% + 9%".'],
            'parts'     => ['type' => 'array', 'items' => Schema::object(['label' => ['type' => 'string'], 'amount' => $amount], ['label', 'amount'])],
        ], ['included', 'base', 'amount', 'rate_text', 'parts']), 'The line\'s own tax; null when the shop did not break the tax down by line.');
        $addr = [];
        foreach (GoodsCheckout::ADDRESS as $field => $max) {
            $addr[$field] = $text($max);
        }
        $photo = $maybe(Schema::object([
            'id'        => ['type' => 'integer'],
            'thumbnail' => ['type' => 'string'],
            'preview'   => ['type' => 'string'],
            'normal'    => ['type' => 'string'],
        ], ['id', 'thumbnail', 'preview', 'normal']), 'The listing\'s first photo.');
        $sold = $maybe(Schema::object([
            'id'    => ['type' => 'integer'],
            'url'   => ['type' => 'string'],
            'photo' => $photo,
        ], ['id', 'url', 'photo']), 'The listing the line sold, while it is live.');
        $shipping = $maybe(Schema::object([
            'method'       => Schema::nullable('string'),
            'label'        => Schema::nullable('string'),
            'address'      => $maybe(Schema::object($addr, array_keys($addr))),
            'carrier'      => Schema::nullable('string'),
            'tracking'     => Schema::nullable('string'),
            'tracking_url' => Schema::nullable('string', 'https only.'),
            'shipped_at'   => Schema::time(),
            'delivered_at' => Schema::time(),
        ], ['method', 'label', 'address', 'carrier', 'tracking', 'tracking_url', 'shipped_at', 'delivered_at']), 'Null for a credits order.');

        $orderInput = [
            'lines'           => ['type' => 'array', 'minItems' => 1, 'maxItems' => CartPricer::MAX_LINES, 'items' => Schema::ref('OrderLineInput')],
            'address'         => Schema::ref('OrderAddressInput'),
            'shipping_method' => $text(64) + ['description' => 'Required when the cart ships; left out or empty when it does not.'],
            'gateway'         => $text(64, 1) + ['description' => 'Required unless the quote says needs_payment false; then it is ignored.'],
            'note'            => $text(500),
            'coupon'          => $text(200) + ['description' => 'A coupon code, read as GET cart/quote reads it.'],
            'fields'          => ['type' => 'object', 'additionalProperties' => $text(100), 'description' => 'Answers to the quote\'s checkout_fields, by field id. An id the checkout does not ask for is ignored.'],
        ];

        return [
            'Amount' => $money + ['description' => 'An amount: a decimal string, its currency code and the site\'s formatting.'],

            'CheckoutField' => Schema::object([
                'id'           => ['type' => 'string', 'pattern' => '^[a-z0-9_]{1,32}$'],
                'label'        => ['type' => 'string'],
                'required'     => ['type' => 'boolean'],
                'max'          => ['type' => 'integer', 'description' => 'The longest value, in characters.'],
                'help'         => ['type' => 'string'],
                'autocomplete' => ['type' => 'string', 'description' => 'An HTML autocomplete token; empty for none.'],
            ], ['id', 'label', 'required', 'max', 'help', 'autocomplete']) + ['description' => 'An extra text field the checkout asks for, such as a tax number. Send its answer in the order\'s fields.'],
            'OrderField' => Schema::object([
                'id'    => ['type' => 'string'],
                'label' => ['type' => 'string'],
                'value' => ['type' => 'string'],
            ], ['id', 'label', 'value']),
            'OrderAddress'      => Schema::object($addr, array_keys($addr)),
            'OrderAddressInput' => Schema::object($addr + [
                'id'   => ['type' => 'string', 'maxLength' => 16, 'description' => 'One of your saved addresses (GET account/addresses); the other fields are then ignored.'],
                'save' => ['type' => 'boolean', 'description' => 'true: add this typed address to your address book once the order is placed, unless it is there or the book is full. It must then pass the address book\'s checks.'],
            ]) + ['description' => 'Send id, or the address with every field but line2 when the cart ships.'],
            'OrderLineInput'    => Schema::object([
                'variant' => ['type' => 'integer', 'minimum' => 1],
                'qty'     => ['type' => 'integer', 'minimum' => 1, 'maximum' => CartPricer::MAX_QTY],
            ], ['variant', 'qty']) + ['description' => 'A variant and a quantity. A price sent with it is ignored.'],
            'OrderInput' => Schema::object($orderInput, ['lines', 'address']) + ['description' => 'Prices, totals and stock are worked out on the server; an amount sent is ignored.'],
            'GuestOrderInput' => Schema::object(['email' => $text(Buyer::EMAIL_MAX, 3) + ['description' => 'The buyer\'s e-mail; the order\'s mails and its key go there.']] + $orderInput, ['email', 'lines', 'address'])
                + ['description' => 'As OrderInput, with no saved address: address.id and address.save are refused. A free cart needs an account.'],

            'OrderLine' => Schema::object([
                'kind'    => ['type' => 'string', 'enum' => OrderLineStore::KINDS],
                'title'   => ['type' => 'string'],
                'options' => Schema::nullable('object', 'Option name => value, for an item line.'),
                'sku'     => Schema::nullable('string'),
                'qty'     => ['type' => 'integer'],
                'unit'    => $amount,
                'amount'  => $amount,
                'listing' => $sold,
                'included' => ['type' => 'boolean', 'description' => 'True on a tax line for tax already in the prices: its amount is 0 and its unit is the tax.'],
                'tax'     => $lineTax,
            ], ['kind', 'title', 'options', 'sku', 'qty', 'unit', 'amount', 'listing', 'included', 'tax']) + ['description' => 'A discount line\'s amount is negative.'],
            'OrderShipment' => Schema::object([
                'n'            => ['type' => 'integer', 'description' => 'The parcel number, from 1.'],
                'shipped_at'   => Schema::time(),
                'carrier'      => Schema::nullable('string'),
                'tracking'     => Schema::nullable('string'),
                'tracking_url' => Schema::nullable('string', 'https only.'),
                'lines'        => ['type' => 'array', 'items' => Schema::object([
                    'line_id' => ['type' => 'integer'],
                    'title'   => ['type' => 'string'],
                    'qty'     => ['type' => 'integer'],
                ], ['line_id', 'title', 'qty'])],
            ], ['n', 'shipped_at', 'carrier', 'tracking', 'tracking_url', 'lines']) + ['description' => 'One parcel of an order.'],
            'OrderGateway' => Schema::object(['id' => ['type' => 'string'], 'name' => ['type' => 'string']], ['id', 'name']) + ['description' => 'How the order is paid. The id is "none" for an order that cost 0.'],
            'OrderInvoice' => Schema::object([
                'type'     => ['type' => 'string', 'enum' => ['invoice', 'credit_note']],
                'number'   => ['type' => 'string', 'description' => 'Such as INV-2026-00042 or CN-2026-00003.'],
                'date'     => Schema::time(),
                'total'    => $amount,
                'currency' => ['type' => 'string'],
                'url'      => ['type' => 'string', 'description' => 'The printable page; only the buyer and the admins can open it.'],
            ], ['type', 'number', 'date', 'total', 'currency', 'url']) + ['description' => 'An invoice or credit note issued for an order.'],
            'Order'        => Schema::object([
                'id'          => ['type' => 'integer'],
                'number'      => ['type' => 'string', 'description' => 'What the buyer sees: "#1042".'],
                'kind'        => ['type' => 'string', 'enum' => ['goods', 'credits']],
                'label'       => ['type' => 'string', 'description' => 'What the order is for: "Tee x 2 and 1 more".'],
                'status'      => ['type' => 'string', 'enum' => Order::STATUSES],
                'buyer'       => Schema::object([
                    'email' => ['type' => 'string'],
                    'name'  => ['type' => 'string'],
                    'guest' => ['type' => 'boolean', 'description' => 'True for an order placed without an account.'],
                ], ['email', 'name', 'guest']),
                'placed_at'   => Schema::time(),
                'paid_at'     => Schema::time(),
                'total'       => $amount,
                'lines'       => ['type' => 'array', 'items' => Schema::ref('OrderLine')],
                'shipping'    => $shipping,
                'shipments'   => ['type' => 'array', 'items' => Schema::ref('OrderShipment'), 'description' => 'Parcels sent so far, oldest first. Empty until the first one goes.'],
                'packed_at'   => Schema::time('When the seller marked it packed; null if not.'),
                'gateway'     => Schema::ref('OrderGateway'),
                'receipt_url' => Schema::nullable('string', 'The printable receipt, once the order is paid.'),
                'documents'   => ['type' => 'array', 'items' => Schema::ref('OrderInvoice'), 'description' => 'The order\'s invoice and credit notes, oldest first. Empty when none was issued.'],
                'fields'      => ['type' => 'array', 'items' => Schema::ref('OrderField'), 'description' => 'The buyer\'s answers to the checkout fields; empty answers are not kept.'],
                'refunded_total' => $amount + ['description' => 'The sum of the credit notes; zero when nothing was refunded through one.'],
                'can_cancel'  => ['type' => 'boolean', 'description' => 'True while the buyer may cancel it: a pending bank transfer or cash on delivery order.'],
                'pay_instructions' => Schema::nullable('string', 'How to pay a pending bank transfer order: the shop\'s instructions and the reference to quote.'),
                'can_pay'     => ['type' => 'boolean', 'description' => 'True while the buyer may start paying again: a pending card order.'],
                'return_policy' => Schema::object([
                    'allowed' => ['type' => 'boolean', 'description' => 'True while the buyer may ask to return items: a paid, shipped or delivered order with an invoice, inside the shop\'s return days, with no return open.'],
                    'until'   => Schema::time('The last moment to ask; null before the order ships or while returns are off.'),
                    'lines'   => ['type' => 'array', 'items' => $returnLine, 'description' => 'The units of each line that may be returned now: shipped and not refunded. Empty when not allowed.'],
                ], ['allowed', 'until', 'lines']),
                'returns'     => ['type' => 'array', 'items' => Schema::ref('OrderReturn'), 'description' => 'The order\'s returns, oldest first. Empty while returns are off.'],
            ], ['id', 'number', 'kind', 'label', 'status', 'buyer', 'placed_at', 'paid_at', 'total', 'lines', 'shipping', 'shipments', 'packed_at', 'gateway', 'receipt_url', 'documents', 'fields', 'refunded_total', 'can_cancel', 'pay_instructions', 'can_pay', 'return_policy', 'returns']),
            'OrderReturn' => Schema::object([
                'n'            => ['type' => 'integer', 'description' => 'The return number on this order, from 1.'],
                'state'        => ['type' => 'string', 'enum' => ReturnRequest::STATES],
                'reason'       => ['type' => 'string', 'enum' => ReturnRequest::REASONS],
                'reason_label' => ['type' => 'string'],
                'note'         => ['type' => 'string', 'description' => 'What the buyer wrote; plain text.'],
                'answer'       => Schema::nullable('string', 'The shop\'s answer to a refused return; plain text.'),
                'asked_at'     => Schema::time(),
                'decided_at'   => Schema::time('When the return last moved after it was asked; null while it waits.'),
                'lines'        => ['type' => 'array', 'items' => $returnLine],
                'instructions' => Schema::nullable('string', 'While accepted: what the shop asks the buyer to do, such as where to send the items; plain text.'),
                'refund'       => $maybe(Schema::object([
                    'amount' => $amount,
                    'number' => ['type' => 'string', 'description' => 'The credit note\'s number.'],
                    'url'    => ['type' => 'string', 'description' => 'The credit note\'s printable page.'],
                ], ['amount', 'number', 'url']), 'Set once the return is refunded through a credit note.'),
                'can_withdraw' => ['type' => 'boolean', 'description' => 'True while the shop has not answered.'],
            ], ['n', 'state', 'reason', 'reason_label', 'note', 'answer', 'asked_at', 'decided_at', 'lines', 'instructions', 'refund', 'can_withdraw']) + ['description' => 'A return the buyer asked for. Delivery is never refunded.'],
            'ReturnInput' => Schema::object($returnInput, ['lines', 'reason']),
            'GuestReturnInput' => Schema::object($returnInput + [
                'key' => $text(512) + ['description' => 'The order key from the order\'s e-mail link or the placing answer.'],
            ], ['lines', 'reason']) + ['description' => 'A guest order is opened by its key alone; a wrong or missing key is a 404.'],
            'OrderNext' => Schema::object([
                'kind'    => ['type' => 'string', 'enum' => ['redirect', 'html']],
                'payload' => ['type' => 'string', 'description' => 'redirect: the URL to send the buyer to; the order\'s own page when no payment was needed. html: the gateway\'s own markup, to print as it is.'],
            ], ['kind', 'payload']),
            'OrderDocument' => Schema::object(['data' => Schema::ref('Order')], ['data']),
            'OrderPage'     => Schema::wholeList('Order'),
            'OrderPlaced'   => Schema::object(['data' => Schema::ref('Order'), 'next' => Schema::ref('OrderNext')], ['data', 'next']),
            'GuestOrderPlaced' => Schema::object([
                'data'      => Schema::ref('Order'),
                'next'      => Schema::ref('OrderNext'),
                'key'       => ['type' => 'string', 'description' => 'Opens the order on GET guest/orders/{id} and its pay and cancel routes. Keep it secret.'],
                'order_url' => ['type' => 'string', 'description' => 'The order\'s page on the site, with its key.'],
            ], ['data', 'next', 'key', 'order_url']),
            'GuestOrderKey' => Schema::object([
                'key' => $text(512) + ['description' => 'The order key from the order\'s e-mail link or the placing answer.'],
            ]) + ['description' => 'A guest order is opened by its key alone; a wrong or missing key is a 404.'],

            'QuoteLine' => Schema::object([
                'variant'    => ['type' => 'integer'],
                'qty'        => ['type' => 'integer'],
                'listing'    => Schema::object([
                    'id'    => ['type' => 'integer'],
                    'title' => ['type' => 'string'],
                    'url'   => ['type' => 'string'],
                    'photo' => $photo,
                ], ['id', 'title', 'url', 'photo']),
                'options'    => Schema::nullable('object', 'Option name => value.'),
                'unit'       => $amount,
                'compare_at' => Schema::nullable('object', 'The old price of the whole line as an amount (old unit price times qty), set when the variant is on sale.'),
                'amount'     => $amount,
                'available'  => ['type' => 'boolean', 'description' => 'False when there is not enough in stock; the line then stays out of the totals.'],
                'stock_left' => Schema::nullable('integer', 'Set when stock is tracked and 5 or fewer are left, or fewer than asked for.'),
                'tax'        => $lineTax,
            ], ['variant', 'qty', 'listing', 'options', 'unit', 'amount', 'available', 'stock_left', 'tax']),
            'QuoteMethod' => Schema::object([
                'id'     => ['type' => 'string'],
                'label'  => ['type' => 'string'],
                'eta'    => Schema::nullable('string'),
                'amount' => $amount,
            ], ['id', 'label', 'eta', 'amount']),
            'QuoteAdjustment' => Schema::object([
                'id'     => ['type' => 'string'],
                'label'  => ['type' => 'string'],
                'amount' => $amount,
            ], ['id', 'label', 'amount']) + ['description' => 'A discount\'s amount is negative.'],
            'QuoteTax' => Schema::object([
                'id'       => ['type' => 'string'],
                'label'    => ['type' => 'string'],
                'amount'   => $amount,
                'included' => ['type' => 'boolean', 'description' => 'True when the tax is already in the prices: shown, not added to the total.'],
            ], ['id', 'label', 'amount', 'included']),
            'QuoteTotals' => Schema::object([
                'subtotal'     => $amount,
                'shipping'     => $amount,
                'discount'     => $amount + ['description' => 'What comes off, not negative.'],
                'tax'          => $amount + ['description' => 'Tax added on top of the prices.'],
                'tax_included' => $amount + ['description' => 'Tax already in the prices; the total does not add it again.'],
                'fee'          => $amount,
                'total'        => $amount + ['description' => 'What the gateway charges.'],
            ], ['subtotal', 'shipping', 'discount', 'tax', 'tax_included', 'fee', 'total']),
            'QuoteGateway' => Schema::object([
                'id'   => ['type' => 'string'],
                'name' => ['type' => 'string'],
                'fee'  => $maybe($money, 'What paying this way adds; null for none.'),
            ], ['id', 'name', 'fee']),
            'QuoteProblem' => Schema::object([
                'line'    => Schema::nullable('integer', 'The position in the request\'s lines; null for a problem with the address, coupon or delivery.'),
                'code'    => ['type' => 'string', 'pattern' => '^[a-z_]{1,32}$', 'description' => 'For a line: not_buyable, out_of_stock or qty. Plugins add their own, such as coupon_expired.'],
                'pointer' => ['type' => ['string', 'null'], 'enum' => array_merge(CartProblems::POINTERS, [null]), 'description' => 'The field a plugin\'s problem is about; null for a line problem.'],
                'message' => Schema::nullable('string', 'What to show the shopper, for a plugin\'s problem; null for a line problem.'),
            ], ['line', 'code', 'pointer', 'message']),
            'Quote' => Schema::object([
                'currency'         => ['type' => 'string'],
                'lines'            => ['type' => 'array', 'items' => Schema::ref('QuoteLine')],
                'needs_shipping'   => ['type' => 'boolean', 'description' => 'False when every line is a download: no address, delivery or cash on delivery.'],
                'needs_payment'    => ['type' => 'boolean', 'description' => 'False when the total is 0: the order takes no gateway and is paid as soon as it is placed.'],
                'needs_account'    => $maybe(Schema::object(['message' => ['type' => 'string']], ['message']), 'Set for a guest cart that cannot be ordered without an account (a free order, or a plugin\'s rule); null otherwise. The message tells the shopper to sign in or create one.'),
                'shipping_methods' => ['type' => 'array', 'items' => Schema::ref('QuoteMethod')],
                'shipping'         => $maybe(Schema::object(['method' => ['type' => 'string'], 'amount' => $amount], ['method', 'amount']), 'The chosen method: the one asked for, or the first one offered when it is not.'),
                'discounts'        => ['type' => 'array', 'items' => Schema::ref('QuoteAdjustment')],
                'taxes'            => ['type' => 'array', 'items' => Schema::ref('QuoteTax')],
                'fees'             => ['type' => 'array', 'items' => Schema::ref('QuoteAdjustment')],
                'totals'           => Schema::ref('QuoteTotals'),
                'free_over'        => $maybe(Schema::object(['amount' => $amount, 'remaining' => $amount], ['amount', 'remaining']), 'Free delivery from this subtotal, and how much is left to reach it.'),
                'gateways'         => ['type' => 'array', 'items' => Schema::ref('QuoteGateway')],
                'problems'         => ['type' => 'array', 'items' => Schema::ref('QuoteProblem')],
                'checkout_fields'  => ['type' => 'array', 'items' => Schema::ref('CheckoutField'), 'maxItems' => 8, 'description' => 'Extra text fields to ask the buyer for before placing the order.'],
                'open_orders'      => Schema::object(['count' => ['type' => 'integer'], 'limit' => ['type' => 'integer']], ['count', 'limit']) + ['description' => 'Only for a signed-in buyer: their unpaid bank transfer orders and the most they may hold. A limit of 0 means none.'],
            ], ['currency', 'lines', 'needs_shipping', 'needs_payment', 'needs_account', 'shipping_methods', 'shipping', 'discounts', 'taxes', 'fees', 'totals', 'free_over', 'gateways', 'problems', 'checkout_fields']),
            'QuoteDocument' => Schema::object(['data' => Schema::ref('Quote')], ['data']),
        ];
    }
}
