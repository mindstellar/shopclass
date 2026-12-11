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
use mindstellar\api\ProblemException;
use mindstellar\api\Response;
use mindstellar\api\serializer\OrderSerializer;
use mindstellar\billing\Buyer;
use mindstellar\billing\GoodsCheckout;
use mindstellar\billing\GuestOrders;
use mindstellar\billing\Order;
use mindstellar\billing\OrderAccess;
use mindstellar\billing\OrderActions;
use mindstellar\billing\OrderLink;
use mindstellar\billing\OrderStore;
use mindstellar\billing\Returns;
use mindstellar\container\Container;
use mindstellar\currency\CurrencyService;
use mindstellar\exception\InvalidException;

/**
 * Guest orders: place one with no account, then read it, pay it again, cancel it or ask to return
 * items by its key alone. A missing order, an account order and a wrong key all answer the same 404, and a
 * sign-in opens nothing here.
 */
final class GuestOrdersController
{
    private OrderSerializer $serializer;

    public function __construct(private ApiServices $api)
    {
        $this->serializer = new OrderSerializer($api->links(), $api->listingSerializer(), CurrencyService::make());
    }

    /**
     * `POST guest/orders`: place an order under the typed e-mail, guarded by the guest limits only.
     * The answer holds the order key, so it is never stored for replay. The same Idempotency-Key
     * (16 to 64 characters) and e-mail find the first order, and the answer is built again.
     */
    public function create(ApiCall $call): Response
    {
        if (!GuestOrders::enabled()) {
            throw ProblemException::of('feature_disabled', 'Guest checkout is switched off. Sign in to place an order.');
        }
        $input = $call->input();
        GuestOrders::attempt($call->request()->ip());
        try {
            $guest = Buyer::guest(is_string($input['email'] ?? null) ? $input['email'] : '');
        } catch (InvalidException $e) {
            throw ProblemException::field('/email', 'invalid', $e->getMessage());
        }
        $order = GoodsCheckout::readOrder($input);
        try {
            $placed = Container::root()->get(GoodsCheckout::class)->placeGuest(
                $guest,
                $call->request()->ip(),
                $order['lines'],
                $order['address'],
                $order['shipping_method'],
                $order['gateway'],
                $order['note'],
                $order['coupon'],
                $order['fields'],
                $call->request()->idempotencyKey()
            );
        } catch (InvalidException $e) {
            if (($e->errors()[0]['pointer'] ?? '') === '/request_id') {
                throw ProblemException::of('invalid_header', 'Idempotency-Key on this route must be 16 to 64 characters.');
            }
            throw $e;
        }
        $order = $placed['order'];

        return self::private($this->api->created(
            $call,
            $this->serializer->orders([$order])[0],
            'guest/orders/' . $order->getId(),
            [
                'next'      => ['kind' => $placed['next']->getKind(), 'payload' => $placed['next']->getPayload()],
                'key'       => OrderLink::held($order),
                'order_url' => OrderLink::page($order, OrderLink::held($order)),
            ]
        ));
    }

    /**
     * `GET guest/orders/{id}?key=`.
     */
    public function show(ApiCall $call): Response
    {
        return self::private(Response::ok($this->serializer->orders([$this->open($call, $call->request()->queryString('key'))])[0]));
    }

    /**
     * `POST guest/orders/{id}/pay`: start paying a pending card order again, at most
     * OrderActions::GUEST_PAYS_PER_HOUR times an hour per order, counted with the web page.
     */
    public function pay(ApiCall $call): Response
    {
        $order = $this->open($call, self::bodyKey($call));
        $next  = OrderActions::payAgainByLink($order);

        return self::private(Response::ok(
            $this->serializer->orders([ProblemException::found(OrderStore::find($order->getId()), 'order')])[0],
            200,
            ['next' => ['kind' => $next->getKind(), 'payload' => $next->getPayload()]]
        ));
    }

    /**
     * `POST guest/orders/{id}/cancel`: close a pending bank transfer or cash on delivery order.
     */
    public function cancel(ApiCall $call): Response
    {
        return self::private(Response::ok($this->serializer->orders([OrderActions::cancelByBuyer($this->open($call, self::bodyKey($call)))])[0]));
    }

    /**
     * `POST guest/orders/{id}/returns`: ask to return units of a shipped guest order, by its key.
     */
    public function requestReturn(ApiCall $call): Response
    {
        $order = $this->open($call, self::bodyKey($call));
        Returns::requestFrom($order, $call->input());

        return self::private($this->api->created($call, $this->serializer->orders([ProblemException::found(OrderStore::find($order->getId()), 'order')])[0], 'guest/orders/' . $order->getId()));
    }

    /**
     * `POST guest/orders/{id}/returns/{n}/withdraw`: take back a return the shop has not answered, by the key.
     */
    public function withdrawReturn(ApiCall $call): Response
    {
        $order = $this->open($call, self::bodyKey($call));
        Returns::withdraw($order, $call->intArg('n'));

        return self::private(Response::ok($this->serializer->orders([ProblemException::found(OrderStore::find($order->getId()), 'order')])[0]));
    }

    /**
     * The order the key opens; the key is held for the request, so the answer's links pass it on.
     *
     * @throws ProblemException 404 unless the key opens the order
     */
    private function open(ApiCall $call, string $key): Order
    {
        $order = OrderStore::find($call->intArg());
        $order = ProblemException::found($order !== null && OrderAccess::of($order, 0, false, $key)->byLink() ? $order : null, 'order');
        OrderLink::grant($order, $key);

        return $order;
    }

    private static function private(Response $response): Response
    {
        foreach (OrderLink::PRIVATE_HEADERS as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    private static function bodyKey(ApiCall $call): string
    {
        $key = $call->input()['key'] ?? '';

        return is_string($key) ? $key : '';
    }
}
