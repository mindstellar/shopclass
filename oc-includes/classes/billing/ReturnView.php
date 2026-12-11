<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\billing;

/**
 * The short date core's return parts print.
 */
final class ReturnView
{
    private function __construct()
    {
    }

    /**
     * A date as the return parts print it: day and short month, with the year when it is not this year.
     *
     * @param string|int $at A stored date or a Unix time
     */
    public static function date(string|int $at): string
    {
        $time = is_int($at) ? $at : (int) strtotime($at);
        if ($time <= 0) {
            return '';
        }

        return (string) osc_format_date(date('Y-m-d H:i:s', $time), date('Y', $time) === date('Y') ? 'j M' : 'j M Y');
    }
}
