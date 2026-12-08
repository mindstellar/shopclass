<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\billing\CallbackResult;
use mindstellar\billing\CheckoutIntent;
use mindstellar\billing\Order;
use mindstellar\billing\PaymentGateway;

/** A gateway for USD that sends the buyer to a pay page, or fails to when told to. */
final class TestPayGateway implements PaymentGateway
{
    public bool $throws = false;

    /** How many checkouts were asked for. */
    public int $calls = 0;

    public function __construct(private string $id = 'fake', private string $name = 'Fake')
    {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getSupportedCurrencies(): array
    {
        return ['USD'];
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function createCheckout(Order $order): CheckoutIntent
    {
        $this->calls++;
        if ($this->throws) {
            throw new RuntimeException('provider down');
        }

        return CheckoutIntent::redirect('https://pay.example.test/' . $order->getId());
    }

    public function handleCallback(array $request): CallbackResult
    {
        return CallbackResult::ignored('none');
    }
}

/* file end: ./tests/lib/pay-gateway.php */
