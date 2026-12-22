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

use Closure;

/**
 * One daily count or money figure the dashboard can chart. A plugin registers its own on
 * `admin_stat_series`.
 *
 * `daily` gets two dates ('Y-m-d', both included) and returns date => whole number. A day left out
 * is 0, a day set to null has no data, and null or an exception means no data for the range.
 * Money is in micros.
 */
final readonly class StatSeries
{
    public const ID_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)?$/';

    /**
     * @param Closure(string,string):?array<string,?int> $daily
     * @param list<string>                               $modes `classifieds`, `shop`
     */
    public function __construct(
        public string $id,
        public string $label,
        public Closure $daily,
        public string $unit = 'count',
        public string $currency = '',
        public string $capability = 'administrator',
        public string $page = '',
        public array $modes = ['classifieds', 'shop'],
    ) {
    }

    /**
     * What is wrong with this series, or null when it can be used.
     */
    public function problem(): ?string
    {
        if (strlen($this->id) > 64 || !preg_match(self::ID_PATTERN, $this->id)) {
            return 'the id is not valid';
        }
        if (trim($this->label) === '') {
            return 'the label is empty';
        }
        if (!in_array($this->unit, ['count', 'money'], true)) {
            return 'the unit must be count or money';
        }
        if ($this->unit === 'money' && !preg_match('/^[A-Z]{3}$/', $this->currency)) {
            return 'a money series needs a currency code';
        }
        if (!in_array($this->capability, ['administrator', 'moderator'], true)) {
            return 'the capability must be administrator or moderator';
        }
        if ($this->modes === [] || array_diff($this->modes, ['classifieds', 'shop']) !== []) {
            return 'the modes must be classifieds, shop or both';
        }

        return null;
    }
}
