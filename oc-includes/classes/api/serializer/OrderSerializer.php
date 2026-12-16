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

namespace mindstellar\api\serializer;

use mindstellar\billing\CartPricer;
use mindstellar\billing\Document;
use mindstellar\billing\DocumentPage;
use mindstellar\billing\DocumentStore;
use mindstellar\billing\event\CheckoutFields;
use mindstellar\billing\LineTax;
use mindstellar\billing\LineTaxView;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Quote;
use mindstellar\billing\Receipts;
use mindstellar\billing\ReturnPolicy;
use mindstellar\billing\ReturnRequest;
use mindstellar\billing\Returns;
use mindstellar\currency\CurrencyService;

/**
 * A priced cart and the account's orders as the API sends them. Every amount is
 * `{amount, currency, formatted}`; the stored micros never leave as numbers.
 */
final class OrderSerializer
{
    public function __construct(private Links $links, private ListingSerializer $listings, private CurrencyService $currencies)
    {
    }

    /**
     * An amount in micros. Only a zero delivery charge reads "Free"; a discount reads "-₹150".
     * With $fixed a whole amount keeps its decimals, as invoices show it.
     *
     * @return array{amount:string,currency:string,formatted:string}
     */
    public function amount(int $micros, string $currency, bool $delivery = false, bool $fixed = false): array
    {
        return array(
            'amount'    => (string) Format::amount($micros),
            'currency'  => strtoupper($currency),
            'formatted' => $this->currencies->money($micros, $currency, $delivery, $fixed),
        );
    }

    /**
     * What buyers call an order: the id with the shop's optional prefix, "#1042".
     */
    public static function number(int $orderId): string
    {
        return osc_billing_order_number($orderId);
    }

    /**
     * The quote as the cart shows it.
     *
     * @param array<int,array{id:string,name:string,fee:int}> $gateways the payment methods on offer, each with its fee in micros
     *
     * @param array{count:int,limit:int}|null                 $openOrders  the signed-in buyer's unpaid bank transfer orders; null for a guest
     *
     * @return array<string,mixed>
     */
    public function quote(Quote $quote, array $gateways, ?array $openOrders = null): array
    {
        $currency = $quote->currency();
        $money    = fn (int $micros): array => $this->amount($micros, $currency);
        $delivery = fn (int $micros): array => $this->amount($micros, $currency, true);
        $lines    = array();
        foreach ($quote->lines() as $line) {
            $listing = $line['listing'];
            $lines[] = array(
                'variant'    => (int) $line['variant'],
                'qty'        => (int) $line['qty'],
                'listing'    => array(
                    'id'    => (int) $listing['id'],
                    'title' => (string) $listing['title'],
                    'url'   => $this->links->listing($listing['item']),
                    'photo' => $this->photo($listing['photo']),
                ),
                'options'    => $line['options'],
                'unit'       => $money((int) $line['unit']),
                'compare_at' => isset($line['compare_at']) ? $money((int) $line['compare_at'] * (int) $line['qty']) : null,
                'amount'     => $money((int) $line['amount']),
                'available'  => (bool) $line['available'],
                'stock_left' => $line['stock_left'],
                'tax'        => $this->lineTax($quote->lineTax(OrderLineStore::KIND_ITEM, (int) $line['line']), $currency),
            );
        }
        $adjust = static fn (array $rows): array => array_map(static fn (array $row): array => array(
            'id'     => (string) $row['id'],
            'label'  => (string) $row['label'],
            'amount' => $row['amount'],
        ), $rows);
        $withAmount = static fn (array $rows) => array_map(static fn (array $row): array => array('amount' => $money((int) $row['amount'])) + $row, $rows);
        $totals     = $quote->totals();
        $chosen     = $quote->shipping();
        $freeOver   = $quote->freeOver();

        return ($openOrders === null ? array() : array('open_orders' => array('count' => $openOrders['count'], 'limit' => $openOrders['limit']))) + array(
            'currency'         => $currency,
            'lines'            => $lines,
            'needs_shipping'   => $quote->needsShipping(),
            'needs_payment'    => $quote->needsPayment(),
            'needs_account'    => $quote->needsAccount() === null ? null : array('message' => $quote->needsAccount()),
            'shipping_methods' => array_map(static fn (array $m): array => array(
                'id'     => (string) $m['id'],
                'label'  => (string) $m['label'],
                'eta'    => $m['eta'],
                'amount' => $delivery((int) $m['amount']),
            ), $quote->shippingMethods()),
            'shipping'         => $chosen === null ? null : array('method' => (string) $chosen['id'], 'amount' => $delivery((int) $chosen['amount'])),
            'discounts'        => $adjust($withAmount($quote->extraLines(OrderLineStore::KIND_DISCOUNT))),
            'taxes'            => array_map(static fn (array $row): array => array(
                'id'       => (string) $row['id'],
                'label'    => (string) $row['label'],
                'amount'   => $money((int) $row['amount']),
                'included' => ($row['included'] ?? false) === true,
            ), $quote->extraLines(OrderLineStore::KIND_TAX)),
            'fees'             => $adjust($withAmount($quote->extraLines(OrderLineStore::KIND_FEE))),
            'totals'           => array(
                'subtotal'     => $money($totals['subtotal']),
                'shipping'     => $delivery($totals['shipping']),
                'discount'     => $money($totals['discount']),
                'tax'          => $money($totals['tax']),
                'tax_included' => $money($totals['tax_included']),
                'fee'          => $money($totals['fee']),
                'total'        => $money($totals['total']),
            ),
            'free_over'        => $freeOver === null ? null : array('amount' => $money($freeOver['amount']), 'remaining' => $money($freeOver['remaining'])),
            'gateways'         => array_map(static fn (array $g): array => array(
                'id'   => $g['id'],
                'name' => $g['name'],
                'fee'  => $g['fee'] > 0 ? $money($g['fee']) : null,
            ), $gateways),
            'problems'         => array_map(static fn (array $p): array => array(
                'line'    => $p['line'],
                'code'    => $p['code'],
                'pointer' => $p['pointer'],
                'message' => $p['message'],
            ), array_values($quote->problems())),
            'checkout_fields'  => array_map(static fn (array $f): array => array(
                'id'           => $f['id'],
                'label'        => $f['label'],
                'required'     => $f['required'],
                'max'          => $f['max'],
                'help'         => $f['help'],
                'autocomplete' => $f['autocomplete'],
            ), $quote->checkoutFields()),
        );
    }

    /**
     * Orders as the API sends them, with their lines and the listings' current links in
     * three queries however many orders there are.
     *
     * @param Order[] $orders
     *
     * @return array<int,array<string,mixed>>
     * @throws \mindstellar\database\DbException
     */
    public function orders(array $orders): array
    {
        $goods = array();
        foreach ($orders as $order) {
            if ($order->isGoods()) {
                $goods[] = $order->getId();
            }
        }
        $lines = OrderLineStore::ofOrders($goods);
        $refs  = $this->listingRefs($lines);
        $docs  = DocumentStore::forOrders(array_map(static fn (Order $order): int => $order->getId(), $orders));

        return array_map(fn (Order $order): array => $this->order($order, $lines[$order->getId()] ?? array(), $refs, $docs[$order->getId()] ?? array()), $orders);
    }

    /**
     * @param array<int,array<string,mixed>>                          $lines the order's stored lines
     * @param array<int,array{id:int,url:string,photo:array|null}>    $refs  live listings by id
     * @param list<Document>                                          $docs  the order's invoice and credit notes
     *
     * @return array<string,mixed>
     */
    private function order(Order $order, array $lines, array $refs, array $docs): array
    {
        $currency = $order->getCurrency();
        $out      = array();
        foreach ($lines as $line) {
            $item  = $line['kind'] === OrderLineStore::KIND_ITEM;
            $ship  = $line['kind'] === OrderLineStore::KIND_SHIPPING;
            $meta  = is_array($line['meta'] ?? null) ? $line['meta'] : array();
            $out[] = array(
                'kind'    => (string) $line['kind'],
                'title'   => (string) $line['title'],
                'options' => $item && is_array($line['options'] ?? null) && $line['options'] !== array() ? $line['options'] : null,
                'sku'     => $item && ($line['sku'] ?? '') !== '' ? (string) $line['sku'] : null,
                'qty'     => (int) $line['qty'],
                'unit'    => $this->amount((int) $line['unit'], $currency, $ship),
                'amount'  => $this->amount((int) $line['amount'], $currency, $ship),
                'listing' => $item && !empty($line['item_id']) ? ($refs[(int) $line['item_id']] ?? null) : null,
                'included' => $line['kind'] === OrderLineStore::KIND_TAX && ($meta['included'] ?? false) === true,
                'tax'     => $this->lineTax(OrderLineStore::lineTax($line), $currency),
            );
        }
        $gateway = PaymentGatewayRegistry::getInstance()->get($order->getGateway());

        return array(
            'id'          => $order->getId(),
            'number'      => Receipts::number($order),
            'kind'        => $order->isGoods() ? 'goods' : 'credits',
            'label'       => $order->getLabel(),
            'status'      => $order->getStatus(),
            'buyer'       => array('email' => $order->buyerEmail(), 'name' => $order->buyerName(), 'guest' => $order->isGuest()),
            'placed_at'   => Format::time($order->getDate()),
            'paid_at'     => Format::time($order->getPaidDate()),
            'total'       => $this->amount($order->getAmount(), $currency),
            'lines'       => $out,
            'shipping'    => self::shipping($order),
            'shipments'   => self::shipments($order, $lines),
            'packed_at'   => Format::time($order->packed()['at'] ?? null),
            'gateway'     => array('id' => $order->getGateway(), 'name' => $gateway !== null ? $gateway->getName() : osc_billing_gateway_name($order->getGateway())),
            'receipt_url' => Receipts::available($order) ? Receipts::url($order->getId()) : null,
            'documents'   => array_map(fn (Document $doc): array => array(
                'type'     => $doc->type,
                'number'   => $doc->number,
                'date'     => Format::time($doc->date),
                'total'    => $this->amount($doc->total, $doc->currency, false, true),
                'currency' => strtoupper($doc->currency),
                'url'      => DocumentPage::url($doc, $order),
            ), $docs),
            'fields'      => self::fields($order),
            'refunded_total' => $this->amount(array_sum(array_map(static fn (Document $doc): int => $doc->isCreditNote() ? $doc->total : 0, $docs)), $currency),
            'can_cancel'  => $order->buyerMayCancel(),
            'pay_instructions' => PaymentGatewayRegistry::getInstance()->instructions($order),
            'can_pay'     => $order->canPayAgain() && $gateway !== null && $gateway->isConfigured(),
        ) + $this->returns($order, $lines, $docs);
    }

    /**
     * The order's returns and whether the buyer may ask for one now, from what is already loaded.
     * Both stay empty while returns are off.
     *
     * @param array<int,array<string,mixed>> $lines the order's stored lines
     * @param list<Document>                 $docs  the order's invoice and credit notes
     *
     * @return array{return_policy:array<string,mixed>,returns:list<array<string,mixed>>}
     */
    private function returns(Order $order, array $lines, array $docs): array
    {
        $titles = array();
        foreach ($lines as $line) {
            $titles[(int) $line['id']] = (string) $line['title'];
        }
        $units = static function (array $qty) use ($titles): array {
            $out = array();
            foreach ($qty as $lineId => $n) {
                $out[] = array('line_id' => (int) $lineId, 'title' => $titles[(int) $lineId] ?? '', 'qty' => (int) $n);
            }

            return $out;
        };
        if (!ReturnPolicy::shown($order)) {
            return array('return_policy' => array('allowed' => false, 'until' => null, 'lines' => array()), 'returns' => array());
        }
        $policy = ReturnPolicy::of($order, $docs);
        $notes  = array();
        foreach ($docs as $doc) {
            $notes[$doc->id] = $doc;
        }
        $returns = array();
        foreach ($order->returns() as $return) {
            $note      = $return->documentId === null ? null : ($notes[$return->documentId] ?? null);
            $returns[] = array(
                'n'            => $return->n,
                'state'        => $return->state,
                'reason'       => $return->reason,
                'reason_label' => $return->reasonLabel(),
                'note'         => $return->note,
                'answer'       => $return->answer !== '' ? $return->answer : null,
                'asked_at'     => Format::time($return->askedAt()),
                'decided_at'   => Format::time($return->decidedAt()),
                'lines'        => $units($return->lines),
                'instructions' => $return->state === ReturnRequest::ACCEPTED ? Returns::instructions() : null,
                'refund'       => $note === null ? null : array(
                    'amount' => $this->amount($note->total, $note->currency, false, true),
                    'number' => $note->number,
                    'url'    => DocumentPage::url($note, $order),
                ),
                'can_withdraw' => $return->state === ReturnRequest::REQUESTED,
            );
        }

        return array(
            'return_policy' => array(
                'allowed' => $policy->allowed(),
                'until'   => Format::timestamp($policy->until()),
                'lines'   => $units($policy->lines()),
            ),
            'returns' => $returns,
        );
    }

    /**
     * A line's own tax as the API shows it, or null.
     *
     * @return array<string,mixed>|null
     */
    private function lineTax(?LineTax $tax, string $currency): ?array
    {
        if ($tax === null) {
            return null;
        }
        return array(
            'included'  => $tax->included,
            'base'      => $this->amount($tax->base, $currency),
            'amount'    => $this->amount($tax->amount, $currency),
            'rate_text' => LineTaxView::rateText($tax->parts),
            'parts'     => array_map(fn (array $part): array => array('label' => $part['label'], 'amount' => $this->amount($part['amount'], $currency)), $tax->parts),
        );
    }

    /**
     * The buyer's answers to the checkout fields.
     *
     * @return list<array{id:string,label:string,value:string}>
     */
    private static function fields(Order $order): array
    {
        return CheckoutFields::answers($order);
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function shipping(Order $order): ?array
    {
        $f = $order->fulfilment();
        if ($f === null) {
            return null;
        }
        $address = null;
        if (is_array($f['address'])) {
            $address = array();
            foreach (array_keys(\mindstellar\billing\GoodsCheckout::ADDRESS) as $field) {
                $address[$field] = (string) ($f['address'][$field] ?? '');
            }
        }
        $url = $f['tracking_url'];

        return array(
            'method'       => $f['method'],
            'label'        => $f['label'],
            'address'      => $address,
            'carrier'      => $f['carrier'],
            'tracking'     => $f['tracking'],
            'tracking_url' => is_string($url) && str_starts_with(strtolower($url), 'https://') ? $url : null,
            'shipped_at'   => Format::time($f['shipped_at']),
            'delivered_at' => Format::time($f['delivered_at']),
        );
    }

    /**
     * The parcels sent so far, oldest first. A line no longer on the order is left out.
     *
     * @param array<int,array<string,mixed>> $lines the order's stored lines
     *
     * @return array<int,array<string,mixed>>
     */
    private static function shipments(Order $order, array $lines): array
    {
        $titles = array();
        foreach ($lines as $line) {
            $titles[(int) $line['id']] = (string) $line['title'];
        }
        $out = array();
        foreach ($order->shipments() as $shipment) {
            $parcel = array();
            foreach (is_array($shipment['lines'] ?? null) ? $shipment['lines'] : array() as $row) {
                $id = is_array($row) ? (int) ($row['line'] ?? 0) : 0;
                if (isset($titles[$id])) {
                    $parcel[] = array('line_id' => $id, 'title' => $titles[$id], 'qty' => (int) ($row['qty'] ?? 0));
                }
            }
            $url   = $shipment['url'] ?? null;
            $out[] = array(
                'n'            => (int) ($shipment['n'] ?? 0),
                'shipped_at'   => Format::time($shipment['at'] ?? null),
                'carrier'      => ($shipment['carrier'] ?? '') !== '' ? (string) $shipment['carrier'] : null,
                'tracking'     => ($shipment['tracking'] ?? '') !== '' ? (string) $shipment['tracking'] : null,
                'tracking_url' => is_string($url) && str_starts_with(strtolower($url), 'https://') ? $url : null,
                'lines'        => $parcel,
            );
        }

        return $out;
    }

    /**
     * The live listings these lines sold: id, current URL and first photo. A listing that is
     * gone or no longer live has no entry.
     *
     * @param array<int,array<int,array<string,mixed>>> $lines lines by order id
     *
     * @return array<int,array{id:int,url:string,photo:array<string,mixed>|null}>
     * @throws \mindstellar\database\DbException
     */
    private function listingRefs(array $lines): array
    {
        $ids = array();
        foreach ($lines as $set) {
            foreach ($set as $line) {
                if (!empty($line['item_id'])) {
                    $ids[(int) $line['item_id']] = true;
                }
            }
        }
        if ($ids === array()) {
            return array();
        }
        $rows   = CartPricer::listings(array_keys($ids), '');
        $photos = CartPricer::photos(array_keys($rows));
        $refs   = array();
        foreach ($rows as $id => $row) {
            $refs[$id] = array(
                'id'    => $id,
                'url'   => $this->links->listing(array(
                    'pk_i_id'          => $id,
                    's_title'          => $row['title'],
                    's_city'           => (string) ($row['s_city'] ?? ''),
                    'fk_i_category_id' => (int) $row['fk_i_category_id'],
                )),
                'photo' => $this->photo($photos[$id][0] ?? null),
            );
        }

        return $refs;
    }

    /**
     * @param array<string,mixed>|null $row a photo row
     *
     * @return array<string,mixed>|null
     */
    private function photo(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $photo = $this->listings->photos(array($row))[0];
        unset($photo['original']);
        $photo['sizes'] = array_values(array_filter($photo['sizes'], static fn (array $size): bool => $size['name'] !== 'original'));

        return $photo;
    }
}
