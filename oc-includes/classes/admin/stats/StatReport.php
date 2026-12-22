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

namespace mindstellar\admin\stats;

use mindstellar\currency\Money;

/**
 * What a series gave for one range: a value for every day, or null where there is no data.
 * `total` is null when no day has data; `complete` is false when any day is missing, and a change
 * against `previous` should be shown only when both reports are complete.
 */
final readonly class StatReport
{
    public ?int $total;
    public bool $complete;

    /**
     * @param array<string,?int> $days
     */
    public function __construct(
        public string $from,
        public string $to,
        public array $days,
        public string $unit = 'count',
        public string $currency = '',
        public ?StatReport $previous = null,
    ) {
        $known          = array_filter($this->days, static fn ($v): bool => $v !== null);
        $this->total    = $known === [] ? null : array_sum($known);
        $this->complete = $this->days !== [] && count($known) === count($this->days);
    }

    /**
     * A number as text: a count, or money in the series' currency. Empty for null.
     */
    public function format(?int $value): string
    {
        if ($value === null) {
            return '';
        }

        return $this->unit === 'money' ? Money::format($value, $this->currency) : number_format($value);
    }
}
