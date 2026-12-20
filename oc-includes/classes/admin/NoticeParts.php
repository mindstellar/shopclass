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

namespace mindstellar\admin;

use AdminThemes;

/**
 * Finds the notice template parts: the active admin theme first, then Modern.
 * The header and the AJAX refresh both use it, so a theme override shows on both.
 *
 * A theme's own header must print the BAND part inside an element with id oscNoticeBand.
 * Parts run in their own scope and read notices only through osc_admin_notices().
 */
final class NoticeParts
{
    public const PANEL = 'notices-panel.php';
    public const BAND  = 'notices-band.php';

    private static function path(string $part): ?string
    {
        $themes = array(AdminThemes::getInstance()->getCurrentThemePath(), osc_admin_base_path() . 'themes/' . AdminThemes::FALLBACK_THEME . '/');
        foreach ($themes as $dir) {
            if (is_string($dir) && is_file($dir . 'parts/' . $part)) {
                return $dir . 'parts/' . $part;
            }
        }

        return null;
    }

    /** The part's markup, or an empty string when it does not exist. */
    public static function render(string $part): string
    {
        $path = self::path($part);
        if ($path === null) {
            return '';
        }
        ob_start();
        try {
            require $path;
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }
}
