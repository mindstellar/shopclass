<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * For DB-free tests of the listing form: the listing slot row is built from $GLOBALS['modes']
 * (field => mode) and $GLOBALS['words'] (field => word => text, in en_US), so the real rules run.
 * Price and photos are on unless a mode says otherwise.
 *
 * Usage:  require_once __DIR__ . '/lib/listing-slot-stubs.php';
 */

if (!function_exists('osc_get_preference')) {
    function osc_get_preference($key, $section = 'osclass')
    {
        if ($key === 'form_slot_listing') {
            $fields = array();
            foreach ((array) ($GLOBALS['modes'] ?? array()) as $name => $mode) {
                $fields[$name]['mode'] = $mode;
            }
            foreach ((array) ($GLOBALS['words'] ?? array()) as $name => $words) {
                $fields[$name]['locale']['en_US'] = $words;
            }

            return (string) json_encode(array('v' => 1, 'fields' => $fields));
        }

        return in_array($key, array('enableField#f_price@items', 'enableField#images@items'), true) ? '1' : '';
    }
}
if (!function_exists('__')) {
    function __($key, $domain = 'core')
    {
        return $key;
    }
}
if (!function_exists('osc_language')) {
    function osc_language()
    {
        return 'en_US';
    }
}
if (!function_exists('osc_current_ui_locale')) {
    function osc_current_ui_locale()
    {
        return 'en_US';
    }
}
