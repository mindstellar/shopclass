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

namespace mindstellar\billing\event;

use mindstellar\billing\Order;
use mindstellar\event\Bridged;
use mindstellar\event\Event;

/**
 * The admin order page asks for extra rows, such as a payment plugin's own references.
 * A listener adds label and value, both plain text. Old callbacks on `admin_billing_order_details`
 * get ($rows, $order) and return the list.
 */
final class OrderDetailsListing extends Event implements Bridged
{
    /** @var list<array{label:string,value:string}> */
    private array $rows = [];

    public function __construct(private Order $order)
    {
    }

    public function order(): Order
    {
        return $this->order;
    }

    /**
     * Add a row. A blank label or value, or a row already listed, is left out; long ones are cut.
     */
    public function add(string $label, string $value): void
    {
        $label = mb_substr(trim($label), 0, 100, 'UTF-8');
        $value = mb_substr(trim($value), 0, 500, 'UTF-8');
        if ($label === '' || $value === '') {
            return;
        }
        $row = ['label' => $label, 'value' => $value];
        if (!in_array($row, $this->rows, true)) {
            $this->rows[] = $row;
        }
    }

    /**
     * @return list<array{label:string,value:string}>
     */
    public function rows(): array
    {
        return $this->rows;
    }

    public static function legacyNames(): array
    {
        return ['admin_billing_order_details'];
    }

    public function applyLegacy(string $name, callable $fn): void
    {
        $found = $fn($this->rows, $this->order);
        if (!is_array($found)) {
            return;
        }
        $this->rows = [];
        foreach ($found as $row) {
            if (is_array($row) && isset($row['label'], $row['value']) && is_string($row['label']) && is_string($row['value'])) {
                $this->add($row['label'], $row['value']);
            }
        }
    }
}
