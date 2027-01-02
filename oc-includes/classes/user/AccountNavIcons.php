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

namespace mindstellar\user;

/** The account menu's icon set and the hidden SVG sprite each icon points into. */
final class AccountNavIcons
{
    /** Icon name => SVG shapes on a 24-unit grid, drawn with the text colour. The set is closed: an unknown name draws no icon. */
    public const SHAPES = [
        'home'       => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/>',
        'message'    => '<path d="M21 12a8 8 0 0 1-11.8 7.05L3 21l1.95-6.2A8 8 0 1 1 21 12z"/>',
        'receipt'    => '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
        'bell'       => '<path d="M6 16v-5a6 6 0 0 1 12 0v5l2 2H4z"/><path d="M10 21h4"/>',
        'box'        => '<path d="M3 7.5 12 3l9 4.5v9L12 21l-9-4.5z"/><path d="M3 7.5 12 12l9-4.5M12 12v9"/>',
        'eye'        => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'card'       => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18"/>',
        'user'       => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'lock'       => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'pin'        => '<path d="M12 21s-7-6.2-7-12a7 7 0 0 1 14 0c0 5.8-7 12-7 12z"/><circle cx="12" cy="9" r="2.5"/>',
        'key'        => '<circle cx="8" cy="15" r="4"/><path d="m11 12 9-9M16 7l3 3"/>',
        'logout'     => '<path d="M9 4H5v16h4"/><path d="m14 8 4 4-4 4M18 12H9"/>',
        'calendar'   => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'graduation' => '<path d="m2 9 10-5 10 5-10 5z"/><path d="M6 11v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"/>',
        'heart'      => '<path d="M12 20s-8-4.7-8-10.5A4.5 4.5 0 0 1 12 7a4.5 4.5 0 0 1 8 2.5C20 15.3 12 20 12 20z"/>',
    ];

    public static function has(mixed $name): bool
    {
        return is_string($name) && isset(self::SHAPES[$name]);
    }

    /** One icon pointing into the sprite, or '' for an unknown name. */
    public static function icon(mixed $name): string
    {
        return self::has($name)
            ? '<svg class="oe-nav-icon" width="18" height="18" aria-hidden="true" focusable="false"><use href="#oe-i-' . $name . '"/></svg>'
            : '';
    }

    /** The hidden sprite holding every icon, printed once per page. */
    public static function sprite(): string
    {
        $symbols = '';
        foreach (self::SHAPES as $name => $shapes) {
            $symbols .= '<symbol id="oe-i-' . $name . '" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
                . ' stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">' . $shapes . '</symbol>';
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" width="0" height="0" aria-hidden="true"'
            . ' style="position:absolute;width:0;height:0;overflow:hidden">' . $symbols . '</svg>';
    }
}
