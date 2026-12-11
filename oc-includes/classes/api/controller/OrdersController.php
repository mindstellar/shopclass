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

namespace mindstellar\api\controller;

use mindstellar\api\ApiCall;
use mindstellar\api\ApiServices;
use mindstellar\api\Problem;
use mindstellar\api\ProblemException;
use mindstellar\api\read\ListSpec;
use mindstellar\api\read\Pager;
use mindstellar\api\Response;
use mindstellar\api\serializer\OrderSerializer;
use mindstellar\billing\CartPricer;
use mindstellar\billing\GoodsCheckout;
use mindstellar\billing\Order;
use mindstellar\billing\OrderAccess;
use mindstellar\billing\OrderActions;
use mindstellar\billing\OrderStore;
use mindstellar\billing\Returns;
use mindstellar\container\Container;
use mindstellar\currency\CurrencyService;

/**
 * The cart quote and the signed-in user's orders. A quote and a placement both go through
 * CartPricer and GoodsCheckout, as the web checkout does, so the request carries variant ids and
 * quantities only: every price, total and stock check is the server's. Every order route reads
 * and writes the caller's own orders; another user's order is a 404.
 */
final class OrdersController
{
    private CartPricer $pricer;

    private GoodsCheckout $checkout;

    private OrderSerializer $serializer;

    public function __construct(private ApiServices $api)
    {
        $this->pricer     = Container::root()->get(CartPricer::class);
        $this->checkout   = Container::root()->get(GoodsCheckout::class);
        $this->serializer = new OrderSerializer($api->links(), $api->listingSerializer(), CurrencyService::make());
    }

    /**
     * `GET cart/quote`: the cart priced from the database. Public, because a guest's cart is
     * priced too; a bad line is a problem in the answer, not an error. The country, state,
     * postcode and coupon reach the cart filters, so a plugin can price delivery, tax and
     * discounts before checkout; a malformed one is left out.
     */
    public function quote(ApiCall $call): Response
    {
        $request = $call->request();
        $lines   = array();
        $raw     = $request->queryString('lines');
        foreach ($raw === '' ? array() : explode(',', $raw) as $pair) {
            [$variant, $qty] = array_map('intval', explode(':', $pair, 2)) + array(0, 0);
            $lines[]         = array('variant' => $variant, 'qty' => $qty);
        }
        if (count($lines) > CartPricer::MAX_LINES) {
            throw ProblemException::field('/lines', 'maxItems', 'at most ' . CartPricer::MAX_LINES . ' lines', 'query');
        }
        $quote = $this->pricer->quote($lines, array(
            'shipping_method' => $request->queryString('shipping'),
            'gateway'         => $request->queryString('gateway'),
            'user_id'         => $call->userId(),
            'locale'          => $request->queryString('locale'),
            'address'         => CartPricer::quoteAddress($request->queryString('country'), $request->queryString('state'), $request->queryString('postcode'), $request->queryString('city')),
            'coupon'          => $request->queryString('coupon'),
        ));

        $gateways = array();
        if (osc_billing_enabled()) {
            foreach (GoodsCheckout::gateways($quote, $call->userId() <= 0) as $id => $gateway) {
                $gateways[] = array('id' => (string) $id, 'name' => $gateway->getName(), 'fee' => $this->pricer->feeFor($quote, (string) $id));
            }
        }

        return Response::ok($this->serializer->quote($quote, $gateways, $call->userId() > 0 ? GoodsCheckout::openOrders($call->userId()) : null));
    }

    public function index(ApiCall $call): Response
    {
        $userId = $call->userId();
        $pager  = Pager::fromRequest($call->request(), $this->api->cursor(), ListSpec::byId('desc'), 'account/orders');

        return $pager->respond(
            static fn (): array => array_map(
                static fn (Order $order): array => array('pk_i_id' => $order->getId(), 'order' => $order),
                OrderStore::forUser($userId, $pager->limit() + 1, 0, $pager->afterId())
            ),
            null,
            fn (array $page): array => $this->serializer->orders(array_map(static fn (array $row): Order => $row['order'], $page)),
            $this->api->links()
        );
    }

    public function show(ApiCall $call): Response
    {
        return Response::ok($this->serializer->orders(array($this->own($call)))[0]);
    }

    /**
     * `POST account/orders`: price the cart again, write the order and its lines, ask the
     * gateway how to pay. `next` says where the buyer goes. An order that costs 0 is already paid.
     */
    public function create(ApiCall $call): Response
    {
        $userId  = $call->userId();
        $input   = $call->input();
        $address = (array) ($input['address'] ?? array());
        // A saved address is read from the address book, and Save writes to it.
        $needs = array();
        if (isset($address['id']) && $address['id'] !== '') {
            $needs[] = 'addresses:read';
        }
        if (($address['save'] ?? false) === true) {
            $needs[] = 'addresses:write';
        }
        foreach ($needs as $scope) {
            if (!$call->credential()->has($scope)) {
                throw ProblemException::from(Problem::insufficientScope($scope));
            }
        }
        // A refused placement does not spend the hour: check the bucket first, count once the order is written.
        $bucket = $this->api->ratePolicy()->checkout($userId);
        $this->api->limiter()->refuseIfFull($bucket, 'Too many orders placed in an hour. Try again later.');

        $placed = $this->checkout->place(
            $userId,
            array_values((array) ($input['lines'] ?? array())),
            $address,
            (string) ($input['shipping_method'] ?? ''),
            (string) ($input['gateway'] ?? ''),
            (string) ($input['note'] ?? ''),
            is_string($input['coupon'] ?? null) ? $input['coupon'] : null,
            (array) ($input['fields'] ?? array())
        );
        $this->api->limiter()->hit($bucket);
        $next = $placed['next'];

        return $this->api->created(
            $call,
            $this->serializer->orders(array($placed['order']))[0],
            'account/orders/' . $placed['order']->getId(),
            array('next' => array('kind' => $next->getKind(), 'payload' => $next->getPayload()))
        );
    }

    /**
     * `POST account/orders/{id}/pay`: ask the gateway again how to pay a pending card order,
     * for a buyer who left its payment page. `next` says where the buyer goes.
     */
    public function pay(ApiCall $call): Response
    {
        $order = $this->own($call);
        OrderActions::mustBePayable($order);
        $this->api->limiter()->enforce($this->api->ratePolicy()->checkout($call->userId()), 'Too many payments started in an hour. Try again later.');
        $next = OrderActions::payAgain($order);

        return Response::ok(
            $this->serializer->orders(array(ProblemException::found(OrderStore::find($order->getId()), 'order')))[0],
            200,
            array('next' => array('kind' => $next->getKind(), 'payload' => $next->getPayload()))
        );
    }

    /**
     * `POST account/orders/{id}/cancel`: close a pending bank transfer or cash on delivery order.
     * Anything else is a 409.
     */
    public function cancel(ApiCall $call): Response
    {
        return Response::ok($this->serializer->orders(array(OrderActions::cancelByBuyer($this->own($call))))[0]);
    }

    /**
     * `POST account/orders/{id}/returns`: ask to return units of one of your shipped orders.
     */
    public function requestReturn(ApiCall $call): Response
    {
        $order = $this->own($call);
        Returns::requestFrom($order, $call->input());

        return $this->api->created($call, $this->serializer->orders(array(ProblemException::found(OrderStore::find($order->getId()), 'order')))[0], 'account/orders/' . $order->getId());
    }

    /**
     * `POST account/orders/{id}/returns/{n}/withdraw`: take back a return the shop has not answered.
     */
    public function withdrawReturn(ApiCall $call): Response
    {
        $order = $this->own($call);
        Returns::withdraw($order, $call->intArg('n'));

        return Response::ok($this->serializer->orders(array(ProblemException::found(OrderStore::find($order->getId()), 'order')))[0]);
    }

    /**
     * The caller's own order.
     *
     * @throws ProblemException 404 for one that does not exist or belongs to someone else
     */
    private function own(ApiCall $call): Order
    {
        $order = OrderStore::find($call->intArg());

        return ProblemException::found($order !== null && OrderAccess::of($order, $call->userId(), false)->canAct() ? $order : null, 'order');
    }
}
