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

use Params;

/**
 * What core's return parts share: the order the visitor may act on, the short date they print,
 * and the form's small script.
 */
final class ReturnView
{
    private function __construct()
    {
    }

    /**
     * The order the visitor may ask returns on, or null: returns are on, and the visitor owns it or
     * holds its key (the `key` parameter), which is then held for the request's links.
     */
    public static function order(int $orderId): ?Order
    {
        $order = $orderId > 0 && ReturnPolicy::enabled() ? OrderStore::find($orderId) : null;
        if ($order === null) {
            return null;
        }
        $key    = (string) Params::getParamString('key', false, false, false);
        $access = OrderAccess::of($order, (int) osc_logged_user_id(), false, $key);
        if (!$access->canAct()) {
            return null;
        }
        if ($access->byLink()) {
            OrderLink::grant($order, $key);
        }

        return $order;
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

    /**
     * Print the form's script once a page: a line's count is on while its box is ticked, and the
     * note counts its characters.
     */
    public static function script(): void
    {
        static $printed = false;
        if ($printed) {
            return;
        }
        $printed = true;
        echo '<script>document.querySelectorAll(".osc-return").forEach(function(f){'
            . 'f.querySelectorAll(".ret-line").forEach(function(l){var c=l.querySelector("input[type=checkbox]"),s=l.querySelector("select");'
            . 'var sync=function(){s.disabled=!c.checked;};c.addEventListener("change",sync);sync();});'
            . 'var t=f.querySelector("textarea"),n=f.querySelector("[data-osc-return-count]");'
            . 'if(t&&n){var count=function(){n.textContent=t.value.length+" / "+t.maxLength;};n.hidden=false;t.addEventListener("input",count);count();}});</script>';
    }
}
